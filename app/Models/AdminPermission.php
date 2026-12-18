<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdminPermission extends Model
{
    public const VOLUNTEER_APPROVALS = 'volunteer_approvals';

    public const OPERATION_MANAGEMENT = 'operation_management';

    public const ATTENDANCE_CONFIRMATION = 'attendance_confirmation';

    public const COMMUNITY_PUBLISHING = 'community_publishing';

    public const REPORTS_EXPORTS = 'reports_exports';

    public const ACTIVITY_LOGS = 'activity_logs';

    public const ALL = [
        self::VOLUNTEER_APPROVALS,
        self::OPERATION_MANAGEMENT,
        self::ATTENDANCE_CONFIRMATION,
        self::COMMUNITY_PUBLISHING,
        self::REPORTS_EXPORTS,
        self::ACTIVITY_LOGS,
    ];

    public const PRESET_VOLUNTEER_APPROVALS_OFFICER = 'volunteer_approvals_officer';

    public const PRESET_OPERATIONS_COORDINATOR = 'operations_coordinator';

    public const PRESET_ATTENDANCE_OFFICER = 'attendance_officer';

    public const PRESET_CONTENT_OFFICER = 'content_officer';

    public const PRESET_REPORTS_AUDITOR = 'reports_auditor';

    public const PRESET_FULL_ADMIN = 'full_admin';

    public const PRESET_CUSTOM = 'custom';

    /**
     * Fixed permission sets for named RBAC presets; null indicates custom selection.
     *
     * @var array<string, array<int, string>|null>
     */
    public const PRESETS = [
        self::PRESET_VOLUNTEER_APPROVALS_OFFICER => [self::VOLUNTEER_APPROVALS],
        self::PRESET_OPERATIONS_COORDINATOR => [self::OPERATION_MANAGEMENT],
        self::PRESET_ATTENDANCE_OFFICER => [self::ATTENDANCE_CONFIRMATION],
        self::PRESET_CONTENT_OFFICER => [self::COMMUNITY_PUBLISHING],
        self::PRESET_REPORTS_AUDITOR => [self::REPORTS_EXPORTS, self::ACTIVITY_LOGS],
        self::PRESET_FULL_ADMIN => self::ALL,
        self::PRESET_CUSTOM => null,
    ];

    public const PRESET_KEYS = [
        self::PRESET_VOLUNTEER_APPROVALS_OFFICER,
        self::PRESET_OPERATIONS_COORDINATOR,
        self::PRESET_ATTENDANCE_OFFICER,
        self::PRESET_CONTENT_OFFICER,
        self::PRESET_REPORTS_AUDITOR,
        self::PRESET_FULL_ADMIN,
        self::PRESET_CUSTOM,
    ];

    public $timestamps = false;

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'user_id',
        'permission',
    ];

    /**
     * Admin user who holds this permission.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
