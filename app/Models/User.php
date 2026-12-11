<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

#[Fillable([
    'name',
    'last_name',
    'first_name',
    'middle_name',
    'name_extension',
    'email',
    'email_verified_at',
    'google_id',
    'auth_provider',
    'password',
    'role',
    'rbac_preset',
    'status',
    'rejection_reason',
    'rejection_reasons',
    'approved_by',
    'approved_at',
    'is_active',
    'must_change_password',
    'last_login_at',
    'archived_at',
    'archive_reason',
    'deleted_at',
    'deletion_requested_at',
    'anonymized_at',
])]
#[Hidden(['password', 'remember_token', 'google_id'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    public const AUTH_PROVIDER_LOCAL = 'local';

    public const AUTH_PROVIDER_GOOGLE = 'google';

    public const ROLE_VOLUNTEER = 'volunteer';

    public const ROLE_ADMIN = 'admin';

    public const ROLE_SUPERADMIN = 'superadmin';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const SOFT_DELETE_RECOVERY_DAYS = 60;

    /**
     * Attribute casts for the model.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'approved_at' => 'datetime',
            'rejection_reasons' => 'array',
            'is_active' => 'boolean',
            'must_change_password' => 'boolean',
            'last_login_at' => 'datetime',
            'archived_at' => 'datetime',
            'deleted_at' => 'datetime',
            'deletion_requested_at' => 'datetime',
            'anonymized_at' => 'datetime',
        ];
    }

    /**
     * Volunteer profile details (null for admin accounts).
     */
    public function volunteerProfile(): HasOne
    {
        return $this->hasOne(VolunteerProfile::class);
    }

    /**
     * Skills linked to this volunteer through volunteer_skills.
     */
    public function skills(): BelongsToMany
    {
        return $this->belongsToMany(Skill::class, 'volunteer_skills', 'user_id', 'skill_id');
    }

    /**
     * Assigned permission rows for an admin account.
     */
    public function adminPermissions(): HasMany
    {
        return $this->hasMany(AdminPermission::class);
    }

    /**
     * Privacy consent records accepted by this user.
     */
    public function consentRecords(): HasMany
    {
        return $this->hasMany(ConsentRecord::class);
    }

    /**
     * Activity log entries triggered by this user.
     */
    public function activityLogs(): HasMany
    {
        return $this->hasMany(ActivityLog::class);
    }

    /**
     * Operations created by this admin.
     */
    public function createdOperations(): HasMany
    {
        return $this->hasMany(Operation::class, 'created_by');
    }

    /**
     * Operation sign-ups made by this user.
     */
    public function signups(): HasMany
    {
        return $this->hasMany(Signup::class);
    }

    /**
     * Admin who approved this volunteer.
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * Check if the user is a superadmin.
     */
    public function isSuperadmin(): bool
    {
        return $this->role === self::ROLE_SUPERADMIN;
    }

    /**
     * Check if the user is an admin (or superadmin when $includeSuperadmin is true).
     */
    public function isAdmin(bool $includeSuperadmin = false): bool
    {
        if ($includeSuperadmin && $this->isSuperadmin()) {
            return true;
        }

        return $this->role === self::ROLE_ADMIN;
    }

    /**
     * Check if the user is a volunteer.
     */
    public function isVolunteer(): bool
    {
        return $this->role === self::ROLE_VOLUNTEER;
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    public function isSoftDeleted(): bool
    {
        return $this->deleted_at !== null;
    }

    public function isAnonymized(): bool
    {
        return $this->anonymized_at !== null;
    }

    public function hasGoogleLinked(): bool
    {
        return is_string($this->google_id) && $this->google_id !== '';
    }

    public function canBeRestored(): bool
    {
        return $this->isSoftDeleted()
            && ! $this->isAnonymized()
            && $this->deleted_at->gt(now()->subDays(self::SOFT_DELETE_RECOVERY_DAYS));
    }

    /**
     * Permanently erase personal data under RA 10173 while preserving anonymized attendance history.
     */
    public function anonymizePersonalData(): void
    {
        $this->tokens()->delete();
        $this->skills()->detach();
        $this->volunteerProfile()->delete();

        $this->forceFill([
            'name' => "Deleted Volunteer #{$this->id}",
            'email' => "deleted_{$this->id}@anon.esagip.local",
            'email_verified_at' => null,
            'google_id' => null,
            'auth_provider' => self::AUTH_PROVIDER_LOCAL,
            'password' => Str::random(64),
            'rejection_reason' => null,
            'is_active' => false,
            'deleted_at' => $this->deleted_at ?? now(),
            'anonymized_at' => now(),
        ])->save();
    }

    public function isApprovedVolunteer(): bool
    {
        return $this->is_active
            && ! $this->isArchived()
            && ! $this->isSoftDeleted()
            && $this->isVolunteer()
            && $this->status === self::STATUS_APPROVED;
    }

    /**
     * Return an error payload when the account is ineligible for volunteer mobile login.
     *
     * @return array{message: string, status: int}|null
     */
    public function volunteerSignInRejection(): ?array
    {
        if (! $this->isVolunteer()) {
            return ['message' => 'Please use the admin portal to log in.', 'status' => 403];
        }

        if ($this->isAnonymized()) {
            return ['message' => 'This account has been permanently deleted.', 'status' => 403];
        }

        if ($this->isSoftDeleted()) {
            return [
                'message' => 'This account is scheduled for deletion. Please contact BDRRMC within 60 days to restore it.',
                'status' => 403,
            ];
        }

        if ($this->isArchived()) {
            return ['message' => 'This account is archived. Please contact BDRRMC to reactivate.', 'status' => 403];
        }

        if (! $this->is_active) {
            return ['message' => 'This account is disabled.', 'status' => 403];
        }

        return null;
    }

    public function syncOperationAvailability(): void
    {
        $hasActiveOperation = $this->signups()
            ->where('status', Signup::STATUS_SIGNED_UP)
            ->whereHas('operation', function ($query) {
                $query->where('status', Operation::STATUS_SCHEDULED)
                    ->where('ends_at', '>', now());
            })
            // Exclude signups where the volunteer's check-out has already been confirmed.
            ->whereDoesntHave('attendance', function ($query) {
                $query->where('status', Attendance::STATUS_CONFIRMED)
                    ->whereNotNull('checkout_at');
            })
            ->exists();

        $profile = $this->volunteerProfile;

        if (! $profile) {
            return;
        }

        if ($hasActiveOperation) {
            if ($profile->availability !== VolunteerProfile::AVAILABILITY_ON_OPERATION) {
                $profile->forceFill(['availability' => VolunteerProfile::AVAILABILITY_ON_OPERATION])->save();
            }

            return;
        }

        // Only restore 'available' from 'on_operation' so manual 'unavailable' status is preserved.
        if ($profile->availability === VolunteerProfile::AVAILABILITY_ON_OPERATION) {
            $profile->forceFill(['availability' => VolunteerProfile::AVAILABILITY_AVAILABLE])->save();
        }
    }

    /**
     * Compose display full name from structured name parts.
     */
    public static function composeFullName(
        string $firstName,
        ?string $middleName,
        string $lastName,
        ?string $extension = null,
    ): string {
        $parts = array_filter([
            trim($firstName),
            $middleName !== null ? trim($middleName) : '',
            trim($lastName),
            $extension !== null ? trim($extension) : '',
        ], static fn (string $part): bool => $part !== '');

        return implode(' ', $parts);
    }

    /**
     * Resolve structured name columns and composed display name from validated input.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, ?string>
     */
    public static function resolveNameAttributes(array $data, ?self $existing = null): array
    {
        $hasStructured = array_key_exists('first_name', $data)
            || array_key_exists('last_name', $data)
            || array_key_exists('middle_name', $data)
            || array_key_exists('name_extension', $data);

        if (! $hasStructured) {
            if (array_key_exists('name', $data) && is_string($data['name'])) {
                return ['name' => trim($data['name'])];
            }

            return [];
        }

        $firstName = array_key_exists('first_name', $data)
            ? trim((string) $data['first_name'])
            : (string) ($existing?->first_name ?? '');
        $lastName = array_key_exists('last_name', $data)
            ? trim((string) $data['last_name'])
            : (string) ($existing?->last_name ?? '');
        $middleName = array_key_exists('middle_name', $data)
            ? (trim((string) $data['middle_name']) !== '' ? trim((string) $data['middle_name']) : null)
            : $existing?->middle_name;
        $extension = array_key_exists('name_extension', $data)
            ? (trim((string) $data['name_extension']) !== '' ? trim((string) $data['name_extension']) : null)
            : $existing?->name_extension;

        $composed = self::composeFullName($firstName, $middleName, $lastName, $extension);

        return array_filter([
            'first_name' => $firstName !== '' ? $firstName : null,
            'last_name' => $lastName !== '' ? $lastName : null,
            'middle_name' => $middleName,
            'name_extension' => $extension,
            'name' => $composed !== '' ? $composed : ($existing?->name ?? ''),
        ], static fn (mixed $v, string $k): bool => in_array($k, ['middle_name', 'name_extension'], true) || $v !== null, ARRAY_FILTER_USE_BOTH);
    }

    public function userNotifications(): HasMany
    {
        return $this->hasMany(UserNotification::class);
    }

    /**
     * Check if the user holds a specific admin permission.
     */
    public function hasPermission(string $permission): bool
    {
        if (! $this->is_active) {
            return false;
        }

        if ($this->isSuperadmin()) {
            return true;
        }

        if (! $this->isAdmin()) {
            return false;
        }

        // Use already-loaded permissions when available to avoid extra queries.
        if ($this->relationLoaded('adminPermissions')) {
            return $this->adminPermissions->contains('permission', $permission);
        }

        return $this->adminPermissions()->where('permission', $permission)->exists();
    }

    /**
     * Return the list of permission names for API responses.
     *
     * @return array<int, string>
     */
    public function permissionNames(): array
    {
        if ($this->isSuperadmin()) {
            return AdminPermission::ALL;
        }

        if (! $this->isAdmin()) {
            return [];
        }

        if ($this->relationLoaded('adminPermissions')) {
            return $this->adminPermissions->pluck('permission')->sort()->values()->all();
        }

        return $this->adminPermissions()->orderBy('permission')->pluck('permission')->values()->all();
    }
}
