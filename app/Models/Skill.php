<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\Cache;

class Skill extends Model
{
    public const CACHE_KEY = 'skills:all';

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'category',
    ];

    /**
     * Invalidate the cached skills list whenever skills are seeded or modified.
     */
    protected static function booted(): void
    {
        static::saved(fn () => Cache::forget(self::CACHE_KEY));
        static::deleted(fn () => Cache::forget(self::CACHE_KEY));
    }

    /**
     * Volunteers who have this skill.
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'volunteer_skills', 'skill_id', 'user_id');
    }
}
