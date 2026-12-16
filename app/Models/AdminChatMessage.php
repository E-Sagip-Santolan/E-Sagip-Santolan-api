<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdminChatMessage extends Model
{
    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'user_id',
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
}
