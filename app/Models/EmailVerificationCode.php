<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'user_id',
    'code_hash',
    'expires_at',
    'attempts',
    'used_at',
    'created_at',
])]
#[Hidden(['code_hash'])]
class EmailVerificationCode extends Model
{
    public const EXPIRES_MINUTES = 15;

    public const MAX_ATTEMPTS = 5;

    public $timestamps = false;

    /**
     * Attribute casts for the OTP verification record.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'attempts' => 'integer',
            'used_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    /**
     * User who requested this verification code.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
