<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class EvacuationCenter extends Model
{
    public const CACHE_KEY = 'community:evacuation_centers';

    public const STATUS_OPEN = 'open';

    public const STATUS_STANDBY = 'standby';

    public const STATUS_FULL = 'full';

    public const STATUS_CLOSED = 'closed';

    public const STATUSES = [
        self::STATUS_OPEN,
        self::STATUS_STANDBY,
        self::STATUS_FULL,
        self::STATUS_CLOSED,
    ];

    public const CREATED_AT = null;

    protected $fillable = [
        'name',
        'address',
        'status',
        'capacity_summary',
        'phone_number',
        'notes',
    ];

    /**
     * Invalidate the cached evacuation centers list whenever records change.
     */
    protected static function booted(): void
    {
        static::saved(fn () => Cache::forget(self::CACHE_KEY));
        static::deleted(fn () => Cache::forget(self::CACHE_KEY));
    }
}
