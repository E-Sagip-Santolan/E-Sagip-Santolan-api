<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class PreparednessTip extends Model
{
    public const CACHE_KEY = 'community:preparedness_tips';

    public const PHASE_BEFORE = 'before';

    public const PHASE_DURING = 'during';

    public const PHASE_AFTER = 'after';

    public const PHASES = [
        self::PHASE_BEFORE,
        self::PHASE_DURING,
        self::PHASE_AFTER,
    ];

    public const CREATED_AT = null;

    protected $fillable = [
        'title',
        'body',
        'keywords',
        'badge',
        'phase',
        'hazard',
        'checklist',
        'source',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'checklist' => 'array',
        ];
    }

    /**
     * Invalidate the cached preparedness tips list whenever records change.
     */
    protected static function booted(): void
    {
        static::saved(fn () => Cache::forget(self::CACHE_KEY));
        static::deleted(fn () => Cache::forget(self::CACHE_KEY));
    }
}
