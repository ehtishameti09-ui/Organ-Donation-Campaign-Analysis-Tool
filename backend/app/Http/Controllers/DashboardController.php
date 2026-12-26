<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\DataCache;
use App\Models\Document;
use App\Models\Activity;
use App\Models\DonorProfile;
use App\Models\Organ;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class DashboardController extends Controller
{
    /** GET /api/dashboard/summary — ONE consolidated call replacing 6 parallel ones.
     *  Cached briefly (5s) so the same user hammering the dashboard doesn't run all the
     *  count queries every render — but short enough that registrations & status changes
     *  appear in near real-time. */
    public function summary(Request $request): JsonResponse
    {
        $user = $request->user();
        $cacheKey = "dashboard:summary:{$user->id}:{$user->role}";

        $payload = Cache::remember(DataCache::key($cacheKey), 5, function () use ($user) {
            $hospitalScope = $user->isHospital() ? $user->id : ($user->linked_hospital_id ?? null);

            // Reuse existing metrics builder
            $metrics = $this->computeMetrics($user, $hospitalScope);

            // Recent activities — scoped to the user's hospital when applicable so each hospital sees its own audit feed
            $actQuery = Activity::with(['user:id,name,role', 'actor:id,name,role'])->orderByDesc('created_at');
            ActivityController::scopeFeed($actQuery, $user);
            $activities = $actQuery->limit(20)->get([
                'id', 'type', 'icon', 'title', 'description',
                'user_id', 'actor_id', 'scope_hospital_id', 'metadata',
                'created_at',
            ]);

            // Recent users — lightweight (no profile data)
            $recentUsersQ = User::orderByDesc('created_at');
            if ($hospitalScope) {
                $recentUsersQ->where(function ($q) use ($hospitalScope) {
                    $q->where('preferred_hospital_id', $hospitalScope)
                      ->orWhere('linked_hospital_id', $hospitalScope);
                });
            } elseif ($user->isAdmin()) {
                $recentUsersQ->whereNotIn('role', ['donor', 'recipient']);
            } else {
                // Donors, recipients and staff with no hospital used to be shown
                // the names and addresses of the newest accounts in the network.
                $recentUsersQ->whereKey($user->id);
            }
            $recentUsers = $recentUsersQ->limit(10)
                ->get(['id', 'name', 'email', 'role', 'status', 'created_at']);

            // Approved hospitals — small list
            $approvedHospitals = User::where('role', 'hospital')
                ->where('status', 'approved')
                ->limit(50)
                ->get(['id', 'name']);

            return [
                'metrics'           => $metrics,
                'recent_activities' => $activities,
                'recent_users'      => $recentUsers,
                'approved_hospitals'=> $approvedHospitals,
                'computed_at'       => now()->toIso8601String(),
            ];
        });

        return response()->json($payload);
    }

    private function documentCount(?int $hospitalScope): int
    {
        return Document::when($hospitalScope, fn ($q) => $q->whereHas('user', fn ($u) => $u
            ->where('preferred_hospital_id', $hospitalScope)
            ->orWhere('linked_hospital_id', $hospitalScope)
            ->orWhere('users.id', $hospitalScope)))->count();
    }

    private function recentActivities(User $user)
    {
        $query = Activity::orderByDesc('created_at');
        ActivityController::scopeFeed($query, $user);

        return $query->limit(10)->get();
    }

    private function computeMetrics(User $user, ?int $hospitalScope): array
    {
        if (in_array($user->role, ['donor', 'recipient'], true)) {
            return [
                'totalUsers' => 0,
                'totalDonors' => User::where('role', 'donor')->count(),
                'totalRecipients' => User::where('role', 'recipient')->count(),
                'totalHospitals' => User::where('role', 'hospital')->where('status', 'approved')->count(),
                'pendingHospitals' => 0,
                'pendingCases' => 0,
                'approvedDonors' => 0,
                'approvedRecipients' => 0,
                'totalDocuments' => 0,
            ];
        }

        $donorQuery = User::where('role', 'donor');
        $recipientQuery = User::where('role', 'recipient');
        if ($hospitalScope) {
            $donorQuery->where('preferred_hospital_id', $hospitalScope);
            $recipientQuery->where('preferred_hospital_id', $hospitalScope);
        }

        // Scope "Total Users" to the hospital when applicable so the count actually reflects
        // who belongs to this hospital (donors + recipients + employees + the hospital user
        // itself), instead of leaking the system-wide total.
        if ($hospitalScope) {
            $totalUsers = User::where(function ($q) use ($hospitalScope) {
                $q->where('preferred_hospital_id', $hospitalScope)
                  ->orWhere('linked_hospital_id', $hospitalScope)
                  ->orWhere('id', $hospitalScope); // the hospital user itself
            })->count();

            // Role-by-role breakdown of the users tied to this hospital
            $staffCount = User::whereIn('role', ['doctor', 'data_entry', 'auditor', 'admin'])
                ->where('linked_hospital_id', $hospitalScope)
                ->count();
            $breakdown = [
                ['key' => 'donors',     'label' => 'Donors',     'count' => $donorQuery->count()],
                ['key' => 'recipients', 'label' => 'Recipients', 'count' => $recipientQuery->count()],
                ['key' => 'staff',      'label' => 'Staff',      'count' => $staffCount],
                ['key' => 'hospital',   'label' => 'Hospital',   'count' => 1],
            ];
        } else {
            $totalUsers = User::count();
            // System-wide breakdown for super admin
            $breakdown = [
                ['key' => 'donors',      'label' => 'Donors',      'count' => User::where('role', 'donor')->count()],
                ['key' => 'recipients',  'label' => 'Recipients',  'count' => User::where('role', 'recipient')->count()],
                ['key' => 'hospitals',   'label' => 'Hospitals',   'count' => User::where('role', 'hospital')->count()],
                ['key' => 'admins',      'label' => 'Admins',      'count' => User::where('role', 'admin')->count()],
                ['key' => 'staff',       'label' => 'Staff',       'count' => User::whereIn('role', ['doctor', 'data_entry', 'auditor'])->count()],
                ['key' => 'super_admin', 'label' => 'Super Admin', 'count' => User::where('role', 'super_admin')->count()],
            ];
        }

        return [
            'totalUsers' => $totalUsers,
            'totalDonors' => $donorQuery->count(),
            'totalRecipients' => $recipientQuery->count(),
            'totalHospitals' => User::where('role', 'hospital')->where('status', 'approved')->count(),
            'pendingHospitals' => User::where('role', 'hospital')->where('status', 'pending')->count(),
            'pendingCases' => (clone $donorQuery)->where('status', 'submitted')->count() + (clone $recipientQuery)->where('status', 'submitted')->count(),
            'approvedDonors' => (clone $donorQuery)->where('status', 'approved')->count(),
            'approvedRecipients' => (clone $recipientQuery)->where('status', 'approved')->count(),
            'totalDocuments' => $this->documentCount($hospitalScope),
            'breakdown' => $breakdown,
        ];
    }
    /** GET /api/dashboard/chart-data — cached 60s */
    public function chartData(Request $request): JsonResponse
    {
        $user = $request->user();
        $hospitalScope = $user->isHospital() ? $user->id : ($user->linked_hospital_id ?? null);
        $cacheKey = "dashboard:chart:{$user->id}:{$hospitalScope}";

        $payload = Cache::remember(DataCache::key($cacheKey), 60, function () use ($hospitalScope) {
            return $this->buildChartData($hospitalScope);
        });

        return response()->json($payload);
    }

    private function buildChartData(?int $hospitalScope): array
    {
        $months = [];
        $donorCounts = [];
        $transplantCounts = [];

        for ($i = 5; $i >= 0; $i--) {
            // From the first of the month: the 31st minus a month is not last month.
            $date = now()->startOfMonth()->subMonths($i);
            $months[] = $date->format('M Y');
            $start = $date->copy()->startOfMonth();
            $end   = $date->copy()->endOfMonth();

            $donorQ = User::where('role', 'donor')->whereBetween('created_at', [$start, $end]);
            if ($hospitalScope) $donorQ->where('preferred_hospital_id', $hospitalScope);
            $donorCounts[] = $donorQ->count();

            // Organs actually transplanted. This used to count approved donors by
            // when their row was last touched.
            $txQ = Organ::where('status', 'transplanted')->whereBetween('transplanted_at', [$start, $end]);
            if ($hospitalScope) {
                $txQ->where(fn ($q) => $q->where('hospital_id', $hospitalScope)
                    ->orWhereHas('approval', fn ($a) => $a->where('recipient_hospital_id', $hospitalScope)));
            }
            $transplantCounts[] = $txQ->count();
        }

        $organCounts = ['Kidney' => 0, 'Liver' => 0, 'Heart' => 0, 'Lung' => 0, 'Others' => 0];
        $profileQ = DonorProfile::whereNotNull('pledged_organs');
        if ($hospitalScope) {
            $profileQ->whereHas('user', fn($q) => $q->where('preferred_hospital_id', $hospitalScope));
        }
        foreach ($profileQ->pluck('pledged_organs') as $organs) {
            foreach ((array) $organs as $organ) {
                $key = ucfirst(strtolower(trim($organ)));
                if (isset($organCounts[$key])) {
                    $organCounts[$key]++;
                } else {
                    $organCounts['Others']++;
                }
            }
        }

        return [
            'months'           => $months,
            'donors'           => $donorCounts,
            'transplants'      => $transplantCounts,
            'organDistribution' => $organCounts,
        ];
    }

    /** GET /api/dashboard/metrics */
    public function metrics(Request $request): JsonResponse
    {
        $user = $request->user();

        // Donors and recipients only see their own summary
        if (in_array($user->role, ['donor', 'recipient'], true)) {
            return response()->json([
                'totalUsers' => 0,
                'totalDonors' => User::where('role', 'donor')->count(),
                'totalRecipients' => User::where('role', 'recipient')->count(),
                'totalHospitals' => User::where('role', 'hospital')->where('status', 'approved')->count(),
                'pendingHospitals' => 0,
                'pendingCases' => 0,
                'approvedDonors' => 0,
                'approvedRecipients' => 0,
                'totalDocuments' => 0,
                'recentActivities' => [],
            ]);
        }

        $hospitalScope = $user->isHospital() ? $user->id : ($user->linked_hospital_id ?? null);

        $donorQuery = User::where('role', 'donor');
        $recipientQuery = User::where('role', 'recipient');
        if ($hospitalScope) {
            $donorQuery->where('preferred_hospital_id', $hospitalScope);
            $recipientQuery->where('preferred_hospital_id', $hospitalScope);
        }

        if ($hospitalScope) {
            $totalUsers = User::where(function ($q) use ($hospitalScope) {
                $q->where('preferred_hospital_id', $hospitalScope)
                  ->orWhere('linked_hospital_id', $hospitalScope)
                  ->orWhere('id', $hospitalScope);
            })->count();
        } else {
            $totalUsers = User::count();
        }

        return response()->json([
            'totalUsers' => $totalUsers,
            'totalDonors' => $donorQuery->count(),
            'totalRecipients' => $recipientQuery->count(),
            'totalHospitals' => User::where('role', 'hospital')->where('status', 'approved')->count(),
            'pendingHospitals' => User::where('role', 'hospital')->where('status', 'pending')->count(),
            'pendingCases' => (clone $donorQuery)->where('status', 'submitted')->count() + (clone $recipientQuery)->where('status', 'submitted')->count(),
            'approvedDonors' => (clone $donorQuery)->where('status', 'approved')->count(),
            'approvedRecipients' => (clone $recipientQuery)->where('status', 'approved')->count(),
            'totalDocuments' => $this->documentCount($hospitalScope),
            'recentActivities' => $this->recentActivities($user),
        ]);
    }
}
