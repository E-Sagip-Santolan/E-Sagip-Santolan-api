<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use LogicException;

class Operation extends Model
{
    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    public const DISPLAY_ONGOING = 'ongoing';

    public const HAZARD_FLOOD = 'flood';

    public const HAZARD_FIRE = 'fire';

    public const HAZARD_TYPES = [
        self::HAZARD_FLOOD,
        self::HAZARD_FIRE,
    ];

    public const CATEGORY_POST_FLOOD_DEBRIS = 'post_flood_debris';

    public const CATEGORY_POST_FLOOD_DRAINAGE = 'post_flood_drainage';

    public const CATEGORY_RELIEF_DISTRIBUTION = 'relief_distribution';

    public const CATEGORY_EVACUATION_SUPPORT = 'evacuation_support';

    public const CATEGORY_POST_FIRE_CLEANUP = 'post_fire_cleanup';

    public const CATEGORIES_BY_HAZARD = [
        self::HAZARD_FLOOD => [
            self::CATEGORY_POST_FLOOD_DEBRIS,
            self::CATEGORY_POST_FLOOD_DRAINAGE,
            self::CATEGORY_RELIEF_DISTRIBUTION,
            self::CATEGORY_EVACUATION_SUPPORT,
        ],
        self::HAZARD_FIRE => [
            self::CATEGORY_POST_FIRE_CLEANUP,
            self::CATEGORY_RELIEF_DISTRIBUTION,
            self::CATEGORY_EVACUATION_SUPPORT,
        ],
    ];

    public const CATEGORIES = [
        self::CATEGORY_POST_FLOOD_DEBRIS,
        self::CATEGORY_POST_FLOOD_DRAINAGE,
        self::CATEGORY_RELIEF_DISTRIBUTION,
        self::CATEGORY_EVACUATION_SUPPORT,
        self::CATEGORY_POST_FIRE_CLEANUP,
    ];

    protected $fillable = [
        'title',
        'description',
        'location',
        'hazard_type',
        'category',
        'zone_code',
        'starts_at',
        'ends_at',
        'volunteer_slots',
        'safety_reminder',
        'safety_reminder_version',
        'status',
        'checkin_code',
        'created_by',
        'archived_at',
        'archived_by',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'volunteer_slots' => 'integer',
            'archived_at' => 'datetime',
            'archived_by' => 'integer',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function archiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'archived_by');
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    public function skills(): BelongsToMany
    {
        return $this->belongsToMany(Skill::class, 'operation_skills');
    }

    public function signups(): HasMany
    {
        return $this->hasMany(Signup::class);
    }

    public function activeSignups(): HasMany
    {
        return $this->signups()->where('status', Signup::STATUS_SIGNED_UP);
    }

    public function attendance(): HasManyThrough
    {
        return $this->hasManyThrough(Attendance::class, Signup::class, 'operation_id', 'signup_id');
    }

    public static function generateCheckinCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }

    public function displayStatus(): string
    {
        $now = now();

        if ($this->status === self::STATUS_CANCELLED) {
            return self::STATUS_CANCELLED;
        }

        if ($this->status === self::STATUS_COMPLETED || $this->ends_at->lte($now)) {
            return self::STATUS_COMPLETED;
        }

        if ($this->starts_at->lte($now) && $this->ends_at->gt($now)) {
            return self::DISPLAY_ONGOING;
        }

        return self::STATUS_SCHEDULED;
    }

    public function isVisibleToVolunteers(): bool
    {
        return ! $this->isArchived()
            && in_array($this->displayStatus(), [self::STATUS_SCHEDULED, self::DISPLAY_ONGOING], true);
    }

    public function bumpSafetyReminderVersion(): string
    {
        if (! preg_match('/^(\d+)\.(\d+)$/', $this->safety_reminder_version, $matches)) {
            throw new LogicException('Safety reminder version must use major.minor format.');
        }

        $this->safety_reminder_version = $matches[1].'.'.((int) $matches[2] + 1);

        return $this->safety_reminder_version;
    }

    /**
     * @return array<int, string>
     */
    public static function allowedCategoriesForHazard(string $hazardType): array
    {
        return self::CATEGORIES_BY_HAZARD[$hazardType] ?? [];
    }

    /**
     * @return array<int, string>
     */
    public static function validZoneCodes(): array
    {
        return array_values(array_map(
            static fn (array $zone): string => (string) $zone['code'],
            (array) config('zones.santolan', []),
        ));
    }

    /**
     * @return array{code: string, name: string, latitude: float, longitude: float}|null
     */
    public function zone(): ?array
    {
        if ($this->zone_code === null) {
            return null;
        }

        foreach ((array) config('zones.santolan', []) as $zone) {
            if (($zone['code'] ?? null) === $this->zone_code) {
                return [
                    'code' => (string) $zone['code'],
                    'name' => (string) $zone['name'],
                    'latitude' => (float) $zone['latitude'],
                    'longitude' => (float) $zone['longitude'],
                ];
            }
        }

        return null;
    }

    public function updates(): HasMany
    {
        return $this->hasMany(OperationUpdate::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(OperationMessage::class);
    }

    /**
     * Operation team chat locks read-only once completed, cancelled, archived, or past ends_at.
     */
    public function isCommunicationLocked(): bool
    {
        if ($this->isArchived()) {
            return true;
        }

        if ($this->status !== self::STATUS_SCHEDULED) {
            return true;
        }

        return $this->ends_at !== null && $this->ends_at->lte(now());
    }
}
