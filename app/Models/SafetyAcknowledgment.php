<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SafetyAcknowledgment extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'signup_id',
        'reminder_version',
        'acknowledged_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'acknowledged_at' => 'datetime',
        ];
    }

    public function signup(): BelongsTo
    {
        return $this->belongsTo(Signup::class);
    }
}
