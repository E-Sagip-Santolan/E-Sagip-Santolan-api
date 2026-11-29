<?php

namespace App\Http\Middleware;

use App\Models\AdminPermission;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureOperationsViewer
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if (! $user->is_active) {
            return response()->json(['message' => 'You do not have access to this action.'], 403);
        }

        if (
            $user->isSuperadmin()
            || ($user->isAdmin() && $user->hasPermission(AdminPermission::OPERATION_MANAGEMENT))
            || $user->isApprovedVolunteer()
        ) {
            return $next($request);
        }

        return response()->json(['message' => 'You do not have access to this action.'], 403);
    }
}
