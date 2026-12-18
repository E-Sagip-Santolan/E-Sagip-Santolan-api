<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;

class Attendance extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_ABSENT = 'absent';

    public const SOURCE_APP = 'app';

    public const SOURCE_MANUAL = 'manual';

    protected $table = 'attendance';

    protected $fillable = [
        'signup_id',
        'checkin_at',
        'checkout_at',
        'status',
        'source',
        'confirmed_by',
        'confirmed_at',
        'recorded_offline',
        'client_recorded_at',
        'client_checkout_at',
        'synced_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'checkin_at' => 'datetime',
            'checkout_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'recorded_offline' => 'boolean',
            'client_recorded_at' => 'datetime',
            'client_checkout_at' => 'datetime',
            'synced_at' => 'datetime',
        ];
    }

    public function signup(): BelongsTo
    {
        return $this->belongsTo(Signup::class);
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function volunteer(): HasOneThrough
    {
        return $this->hasOneThrough(
            User::class,
            Signup::class,
            'id',
            'id',
            'signup_id',
            'user_id',
        );
    }

    public function operation(): HasOneThrough
    {
        return $this->hasOneThrough(
            Operation::class,
            Signup::class,
            'id',
            'id',
            'signup_id',
            'operation_id',
        );
    }

    public function hours(): float
    {
        $checkin = $this->checkin_at;
        $checkout = $this->checkout_at;

        if ($this->status !== self::STATUS_CONFIRMED
            || ! $checkin
            || ! $checkout
            || ! $checkout->greaterThan($checkin)) {
            return 0.0;
        }

        return round($checkin->diffInSeconds($checkout) / 3600, 2);
    }

    /**
     * Return offline sync metadata for volunteer and admin API responses.
     *
     * @return array<string, mixed>
     */
    public function offlineMetadata(): array
    {
        return [
            'recorded_offline' => (bool) $this->recorded_offline,
            'client_recorded_at' => $this->client_recorded_at?->setTimezone('Asia/Manila')->toIso8601String(),
            'client_checkout_at' => $this->client_checkout_at?->setTimezone('Asia/Manila')->toIso8601String(),
            'synced_at' => $this->synced_at?->setTimezone('Asia/Manila')->toIso8601String(),
        ];
    }
}
