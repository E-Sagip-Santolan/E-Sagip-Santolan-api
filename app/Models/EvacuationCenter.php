<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class EvacuationCenter extends Model
{
    public const CACHE_KEY = 'community:evacuation_centers';

    public const CREATED_AT = null;

    protected $fillable = [
        'name',
        'address',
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
