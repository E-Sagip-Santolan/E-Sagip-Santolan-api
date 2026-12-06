<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class PreparednessTip extends Model
{
    public const CACHE_KEY = 'community:preparedness_tips';

    public const CREATED_AT = null;

    protected $fillable = [
        'title',
        'body',
        'keywords',
        'source',
    ];

    /**
     * Invalidate the cached preparedness tips list whenever records change.
     */
    protected static function booted(): void
    {
        static::saved(fn () => Cache::forget(self::CACHE_KEY));
        static::deleted(fn () => Cache::forget(self::CACHE_KEY));
    }
}
