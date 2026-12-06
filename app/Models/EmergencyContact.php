<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class EmergencyContact extends Model
{
    public const CACHE_KEY = 'community:emergency_contacts';

    public const CREATED_AT = null;

    protected $fillable = [
        'name',
        'phone_number',
        'category',
    ];

    /**
     * Invalidate the cached emergency contacts list whenever records change.
     */
    protected static function booted(): void
    {
        static::saved(fn () => Cache::forget(self::CACHE_KEY));
        static::deleted(fn () => Cache::forget(self::CACHE_KEY));
    }
}
