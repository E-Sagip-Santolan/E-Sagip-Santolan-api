<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdminChatMessage extends Model
{
    public const CHANNEL_GENERAL = 'general';

    public const CHANNEL_DM = 'dm';

    public const CHANNEL_ANNOUNCEMENT = 'announcement';

    public const CHANNELS = [
        self::CHANNEL_GENERAL,
        self::CHANNEL_DM,
        self::CHANNEL_ANNOUNCEMENT,
    ];

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'user_id',
        'channel',
        'recipient_id',
        'message',
    ];

    /**
     * The administrator or superadmin who posted this message.
     *
     * @return BelongsTo<User, $this>
     */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * The target administrator for direct messages (PMs).
     *
     * @return BelongsTo<User, $this>
     */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_id');
    }
}
