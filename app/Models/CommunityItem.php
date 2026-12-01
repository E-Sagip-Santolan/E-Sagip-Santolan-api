<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CommunityItem extends Model
{
    public const TYPE_ANNOUNCEMENT = 'announcement';

    public const TYPE_ADVISORY = 'advisory';

    public const TYPE_EMERGENCY_ALERT = 'emergency_alert';

    public const TYPES = [
        self::TYPE_ANNOUNCEMENT,
        self::TYPE_ADVISORY,
        self::TYPE_EMERGENCY_ALERT,
    ];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_PUBLISHED,
        self::STATUS_ARCHIVED,
    ];

    protected $fillable = [
        'type',
        'title',
        'body',
        'status',
        'published_by',
        'published_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'published_at' => 'datetime',
        ];
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }
}
