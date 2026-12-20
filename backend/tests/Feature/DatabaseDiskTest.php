<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\User;
use App\Support\Filesystem\DatabaseFilesystemAdapter;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The "database" filesystem disk, which keeps uploads in the database on hosts
 * with no lasting disk (the live site on Vercel), and DocumentController's use
 * of whichever disk DOCUMENTS_DISK names.
 */
class DatabaseDiskTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    // ------------------------------------------------------------- the disk

    public function test_files_round_trip_byte_for_byte_across_many_chunks(): void
    {
        $disk = Storage::disk('database');
        $bytes = random_bytes(DatabaseFilesystemAdapter::CHUNK_BYTES * 9 + 1234); // 10 chunks, 2 inserts

        $this->assertTrue($disk->put('documents/7/scan.pdf', $bytes));

        $this->assertTrue($disk->exists('documents/7/scan.pdf'));
        $this->assertSame($bytes, $disk->get('documents/7/scan.pdf'));
        $this->assertSame(strlen($bytes), $disk->size('documents/7/scan.pdf'));
        $this->assertSame(10, DB::table('stored_file_chunks')->count());
    }

    public function test_overwriting_replaces_the_old_chunks(): void
    {
        $disk = Storage::disk('database');
        $disk->put('a.txt', str_repeat('x', DatabaseFilesystemAdapter::CHUNK_BYTES * 3));
        $disk->put('a.txt', 'short');

        $this->assertSame('short', $disk->get('a.txt'));
        $this->assertSame(1, DB::table('stored_files')->count());
        $this->assertSame(1, DB::table('stored_file_chunks')->count());
    }

    public function test_empty_files_and_missing_files(): void
    {
        $disk = Storage::disk('database');
        $disk->put('empty.txt', '');

        $this->assertTrue($disk->exists('empty.txt'));
        $this->assertSame('', $disk->get('empty.txt'));
        $this->assertFalse($disk->exists('nope.txt'));
        $this->assertNull($disk->get('nope.txt'));
    }

    public function test_mime_type_is_detected_from_the_content(): void
    {
        $disk = Storage::disk('database');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        $disk->put('documents/1/photo', $png);

        $this->assertSame('image/png', $disk->mimeType('documents/1/photo'));
    }

    public function test_directories_listing_and_deletion(): void
    {
        $disk = Storage::disk('database');
        $disk->put('documents/1/a.txt', 'a');
        $disk->put('documents/1/b.txt', 'b');
        $disk->put('documents/2/c.txt', 'c');
        $disk->put('documents/10/d.txt', 'd'); // must not match the "documents/1/" prefix

        $this->assertEqualsCanonicalizing(['documents/1/a.txt', 'documents/1/b.txt'], $disk->files('documents/1'));
        $this->assertEqualsCanonicalizing(['documents/1', 'documents/2', 'documents/10'], $disk->directories('documents'));
        $this->assertCount(4, $disk->allFiles('documents'));
        $this->assertTrue($disk->directoryExists('documents/2'));

        $disk->deleteDirectory('documents/1');

        $this->assertEqualsCanonicalizing(['documents/10/d.txt', 'documents/2/c.txt'], $disk->allFiles());
        $this->assertSame(2, DB::table('stored_file_chunks')->count());
    }

    public function test_move_copy_and_delete(): void
    {
        $disk = Storage::disk('database');
        $disk->put('one.txt', 'hello');

        $disk->copy('one.txt', 'two.txt');
        $disk->move('one.txt', 'three.txt');

        $this->assertFalse($disk->exists('one.txt'));
        $this->assertSame('hello', $disk->get('two.txt'));
        $this->assertSame('hello', $disk->get('three.txt'));

        $disk->delete(['two.txt', 'three.txt']);
        $this->assertSame(0, DB::table('stored_files')->count());
        $this->assertSame(0, DB::table('stored_file_chunks')->count());
    }

    // ------------------------------------------- documents on the database disk

    public function test_documents_upload_download_and_delete_through_the_database_disk(): void
    {
        config(['filesystems.documents_disk' => 'database']);
        $donor = $this->makeDonor();
        $content = random_bytes(150 * 1024);
        $file = UploadedFile::fake()->createWithContent('cnic.pdf', $content);

        $upload = $this->actingAs($donor, 'sanctum')
            ->post('/api/documents/upload', ['files' => [$file], 'document_type' => 'cnic_front'], ['Accept' => 'application/json'])
            ->assertCreated();

        $document = Document::findOrFail($upload->json('documents.0.id'));
        $this->assertTrue(Storage::disk('database')->exists($document->file_path));
        $this->assertFileDoesNotExist(storage_path('app/private/'.$document->file_path));

        $download = $this->actingAs($donor, 'sanctum')->get("/api/documents/{$document->id}/download");
        $download->assertOk();
        $this->assertSame($content, $download->streamedContent());
        $this->assertStringContainsString('cnic.pdf', (string) $download->headers->get('content-disposition'));

        $this->actingAs($donor, 'sanctum')->deleteJson("/api/documents/{$document->id}")->assertOk();
        $this->assertFalse(Storage::disk('database')->exists($document->file_path));
    }

    public function test_reuploading_a_document_type_removes_the_old_file_from_the_database(): void
    {
        config(['filesystems.documents_disk' => 'database']);
        $donor = $this->makeDonor();

        foreach (['first.pdf', 'second.pdf'] as $name) {
            $this->actingAs($donor, 'sanctum')
                ->post('/api/documents/upload', [
                    'files' => [UploadedFile::fake()->createWithContent($name, "%PDF-1.4 {$name}")],
                    'document_type' => 'medical_certificate',
                ], ['Accept' => 'application/json'])
                ->assertCreated();
        }

        $this->assertSame(1, Document::where('user_id', $donor->id)->count());
        $this->assertSame(1, DB::table('stored_files')->count());
    }

    public function test_the_upload_size_limit_follows_the_configured_maximum(): void
    {
        config(['filesystems.documents_disk' => 'database', 'filesystems.document_max_kb' => 4096]);
        $donor = $this->makeDonor();

        $this->actingAs($donor, 'sanctum')
            ->post('/api/documents/upload', [
                'files' => [UploadedFile::fake()->create('big.pdf', 5000, 'application/pdf')],
                'document_type' => 'cnic_front',
            ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['files.0' => 'Each file must be 4 MB or smaller.']);

        $this->assertSame(0, DB::table('stored_files')->count());
    }

    private function makeDonor(): User
    {
        $donor = User::create([
            'name' => 'Ayesha Malik',
            'email' => 'donor'.fake()->unique()->randomNumber(6).'@test.local',
            'password' => 'Password@123',
            'role' => 'donor',
            'status' => 'registered',
            'email_verified_at' => now(),
        ]);
        $donor->syncRoles(['donor']);

        return $donor;
    }
}
