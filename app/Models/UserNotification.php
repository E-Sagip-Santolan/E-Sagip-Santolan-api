<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserNotification extends Model
{
    public const TYPE_VOLUNTEER_APPROVED = 'volunteer_approved';

    public const TYPE_VOLUNTEER_REJECTED = 'volunteer_rejected';

    public const TYPE_OPERATION_UPDATE = 'operation_update';

    public const TYPE_OPERATION_INVITATION = 'operation_invitation';

    public const TYPE_READINESS_PRE_ALERT = 'readiness_pre_alert';

    public const UPDATED_AT = null;

    protected $table = 'notifications';

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'user_id',
        'type',
        'title',
        'body',
        'bullets',
        'read_at',
        'created_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'bullets' => 'array',
            'read_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
