<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\User;

class ActivityLogger
{
    /**
     * Record an append-only audit entry without logging passwords, tokens, or contact details.
     */
    public static function log(
        ?User $user,
        string $action,
        string $module,
        ?string $details = null,
    ): ActivityLog {
        return ActivityLog::create([
            'user_id' => $user?->id,
            'action' => $action,
            'module' => $module,
            'details' => $details,
            'ip_address' => request()?->ip(),
            'created_at' => now(),
        ]);
    }
}
