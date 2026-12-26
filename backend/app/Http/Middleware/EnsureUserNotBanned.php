<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserNotBanned
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->banned) {
            return response()->json([
                'message' => 'Your account has been banned.',
                'banned' => true,
                'ban_details' => $user->ban_details,
            ], 403);
        }

        // Restoring is done from the sign-in page, so no session outlives a deletion.
        if ($user && $user->is_deleted && !$request->routeIs('users.restore-self', 'logout')) {
            return response()->json([
                'message' => 'This account has been deleted.',
                'deleted' => true,
            ], 403);
        }

        return $next($request);
    }
}
