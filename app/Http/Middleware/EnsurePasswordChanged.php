<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsurePasswordChanged
{
    /**
     * Block API access until a temporary password has been rotated via /api/me/change-password.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if ($user->must_change_password) {
            return response()->json([
                'message' => 'You must change your temporary password before continuing.',
            ], 403);
        }

        return $next($request);
    }
}
