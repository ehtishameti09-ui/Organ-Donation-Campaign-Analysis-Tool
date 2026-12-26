<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\AccountStatus;
use App\Support\CaseScope;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The clinical modules are for hospitals the super admin has approved.
 *
 * Only the pages were hidden from a hospital still waiting for review: calling
 * the API directly it could add staff, register organs and run allocations.
 * Covers the hospital's staff too, so a hospital that is banned later stops as
 * a whole. Actors with no hospital are left to each controller's own rules.
 */
class EnsureHospitalApproved
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $hospitalId = $user ? CaseScope::hospitalIdFor($user) : null;

        if ($hospitalId) {
            $hospital = $user->id === $hospitalId ? $user : User::find($hospitalId);
            if (!$hospital || !AccountStatus::inGoodStanding($hospital)) {
                return response()->json(['message' => 'This is available once the hospital\'s registration is approved.'], 403);
            }
        }

        return $next($request);
    }
}
