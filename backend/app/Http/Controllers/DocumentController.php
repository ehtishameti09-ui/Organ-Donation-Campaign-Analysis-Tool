<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\Notification;
use App\Models\User;
use App\Support\CaseScope;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use App\Rules\MeaningfulText;
use App\Rules\PersonName;

class DocumentController extends Controller
{
    private const MAX_DOCUMENTS = 40;

    /**
     * POST /api/documents/upload — multi-file upload
     * Accepts: files[] + document_type (CSV) + optional user_id (admin uploading on behalf)
     */
    public function upload(Request $request): JsonResponse
    {
        $data = $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:10'],
            'files.*' => ['required', 'file', 'max:'.config('filesystems.document_max_kb', 10240), 'mimes:jpg,jpeg,png,webp,gif,pdf'],
            'document_type' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9 _\-]+$/D'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
        ], [
            'files.*.max' => 'Each file must be '.round(config('filesystems.document_max_kb', 10240) / 1024, 1).' MB or smaller.',
            'files.*.mimes' => 'Only JPG, PNG, WEBP, GIF or PDF files can be uploaded.',
        ]);

        $authUser = $request->user();
        $targetUserId = $data['user_id'] ?? $authUser->id;

        // Uploading on someone else's behalf is a staff action, and it has to be
        // scoped: a blanket admin/hospital check let anyone with those roles
        // attach documents to any patient in the system.
        if ((int) $targetUserId !== (int) $authUser->id) {
            $owner = User::find($targetUserId);
            if (!$owner || ($denied = CaseScope::denyReview($authUser, $owner))) {
                return response()->json(['message' => $denied ?? 'Cannot upload documents for another user.'], 403);
            }
        }

        // A real set of papers is about a dozen files. The cap stops one account
        // from filling the shared storage.
        $kept = Document::where('user_id', $targetUserId)->where('document_type', '!=', $data['document_type'])->count();
        if ($kept + count($data['files']) > self::MAX_DOCUMENTS) {
            return response()->json(['message' => 'There is a limit of '.self::MAX_DOCUMENTS.' documents per account. Please delete one you no longer need first.'], 422);
        }

        // A document type is single-slot: re-uploading a "Healthcare License"
        // replaces the previous one rather than stacking duplicates. The old
        // ones go only once the new ones are safely stored, so a failed upload
        // never leaves the person with nothing.
        $previous = Document::where('user_id', $targetUserId)
            ->where('document_type', $data['document_type'])
            ->get();
        $saved = [];
        foreach ($data['files'] as $file) {
            $path = $file->store('documents/'.$targetUserId, $this->diskName()); // private disk
            if (!$path) return response()->json(['message' => 'The file could not be stored. Please try again.'], 500);
            $doc = Document::create([
                'user_id' => $targetUserId,
                'document_type' => $data['document_type'],
                'original_name' => mb_substr($file->getClientOriginalName(), -180),
                'file_path' => $path,
                'mime_type' => $file->getMimeType(),
                'size' => $file->getSize(),
                'status' => 'pending',
            ]);
            $saved[] = $doc;
        }
        foreach ($previous as $old) {
            $this->disk()->delete($old->file_path);
            $old->delete();
        }

        ActivityLogger::logAction($targetUserId, 'documents_uploaded', count($saved).' document(s) uploaded', [
            'document_type' => $data['document_type'],
            'count' => count($saved),
        ]);

        // If a hospital (re)uploaded its registration documents, invalidate the
        // cached hospitals overview so the super admin sees the new files at once
        // (otherwise they stay hidden for up to the 30s cache TTL).
        $targetUser = $targetUserId === $authUser->id ? $authUser : User::find($targetUserId);
        if ($targetUser && $targetUser->role === 'hospital') {
            Cache::forget('hospitals:overview:v1');
        }

        return response()->json([
            'message' => count($saved).' document(s) uploaded.',
            'documents' => $saved,
        ], 201);
    }

    /** GET /api/documents — list documents (own, or scoped) */
    public function index(Request $request): JsonResponse
    {
        $authUser = $request->user();
        $query = Document::query();

        if ($userId = $request->query('user_id')) {
            $this->authorizeAccess($authUser, (int) $userId);
            $query->where('user_id', $userId);
        } else {
            $query->where('user_id', $authUser->id);
        }
        if ($type = $request->query('document_type')) {
            $query->where('document_type', $type);
        }

        return response()->json(['documents' => $query->orderByDesc('created_at')->get()]);
    }

    /** GET /api/documents/{document}/download — secure download */
    public function download(Request $request, Document $document)
    {
        $this->authorizeAccess($request->user(), $document->user_id);

        if (!$this->disk()->exists($document->file_path)) {
            return response()->json(['message' => 'File missing on server.'], 404);
        }

        return $this->disk()->download($document->file_path, $document->original_name);
    }

    /** DELETE /api/documents/{document} */
    public function destroy(Request $request, Document $document): JsonResponse
    {
        $authUser = $request->user();
        if ((int) $document->user_id !== (int) $authUser->id) {
            $owner = User::find($document->user_id);
            if (!$owner || ($denied = CaseScope::denyReview($authUser, $owner))) {
                return response()->json(['message' => $denied ?? 'Cannot delete this document.'], 403);
            }
        }

        $this->disk()->delete($document->file_path);
        $document->delete();
        return response()->json(['message' => 'Document deleted.']);
    }

    /** POST /api/documents/{document}/review — approve/reject a document */
    public function review(Request $request, Document $document): JsonResponse
    {
        $authUser = $request->user();

        // Checked the actor's ROLE but never whose document it was, so any
        // hospital could approve or reject another hospital's patients' papers.
        $owner = User::find($document->user_id);
        // A hospital's own registration papers are the network's to review; every
        // attempt by the super admin used to be refused by the patient rule.
        $oversees = $authUser->role === 'super_admin' || ($authUser->role === 'admin' && !$authUser->linked_hospital_id);
        $denied = match (true) {
            !$owner => 'Document owner not found.',
            $owner->role === 'hospital' && $owner->id !== $authUser->id => $oversees ? null : 'Only the super admin reviews hospital documents.',
            default => CaseScope::denyReview($authUser, $owner),
        };
        if ($denied) return response()->json(['message' => $denied], 403);

        $data = $request->validate([
            'status' => ['required', 'in:approved,rejected'],
            'notes' => ['nullable', 'string', 'max:2000', MeaningfulText::freeText()],
        ]);
        $document->update([
            'status' => $data['status'],
            'reviewed_by' => $authUser->id,
            'reviewed_at' => now(),
            'review_notes' => $data['notes'] ?? null,
        ]);

        // Notify the document owner of the review outcome so they can act on it.
        $label = ucwords(trim(preg_replace('/(?<!^)[A-Z]/', ' $0', (string) $document->document_type)));
        $label = $label !== '' ? $label : 'document';
        if ($data['status'] === 'rejected') {
            Notification::create([
                'user_id' => $document->user_id,
                'type' => 'warning',
                'title' => 'Document rejected: '.$label,
                'message' => 'Your "'.$label.'" was rejected'
                    .(!empty($data['notes']) ? ' — '.$data['notes'] : '')
                    .'. Please upload a corrected copy from Account Settings → Documents for re-review.',
                'data' => ['document_id' => $document->id, 'document_type' => $document->document_type, 'reason' => $data['notes'] ?? null],
            ]);
            ActivityLogger::logAction($document->user_id, 'document_rejected', 'Document rejected: '.$label, ['document_id' => $document->id, 'reason' => $data['notes'] ?? null], $authUser->id);
        } else {
            Notification::create([
                'user_id' => $document->user_id,
                'type' => 'info',
                'title' => 'Document approved: '.$label,
                'message' => 'Your "'.$label.'" was approved.',
                'data' => ['document_id' => $document->id, 'document_type' => $document->document_type],
            ]);
        }

        // Owner's overview/dashboard caches may show document status — refresh them.
        Cache::forget('hospitals:overview:v1');

        return response()->json(['message' => 'Document '.$data['status'].'.']);
    }

    /** The disk documents live on: local in development, the database on the live site. */
    private function diskName(): string
    {
        return (string) config('filesystems.documents_disk', 'local');
    }

    private function disk(): \Illuminate\Contracts\Filesystem\Filesystem
    {
        return Storage::disk($this->diskName());
    }

    private function authorizeAccess(User $user, int $ownerId): void
    {
        if ($user->id === $ownerId) return;

        // `if ($user->isAdmin()) return;` used to sit here, which let every
        // admin - including one linked to a single hospital - download any
        // patient's CNIC, medical certificate and blood report in the country.
        // Identity documents are the most sensitive thing this system stores,
        // so they get the same hospital scoping as the case itself.
        $owner = User::find($ownerId);
        if (!$owner) abort(403, 'You do not have access to this document.');

        // Supervision reads hospitals' papers, never a patient's: those are
        // identity cards and blood reports.
        $isPatient = in_array($owner->role, ['donor', 'recipient'], true);
        if ($user->role === 'super_admin' && $isPatient) {
            abort(403, 'Patient documents can only be opened by the patient and their hospital.');
        }
        if ($owner->role === 'hospital' && $user->role === 'admin' && !$user->linked_hospital_id) return;

        if ($denied = CaseScope::denyRead($user, $owner)) {
            abort(403, $denied);
        }
    }
}
