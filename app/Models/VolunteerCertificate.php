<?php

namespace App\Models;

use App\Services\CertificateSigner;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VolunteerCertificate extends Model
{
    public $timestamps = false;

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'user_id',
        'code',
        'total_hours',
        'operations_count',
        'issued_at',
        'hmac_signature',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'total_hours' => 'decimal:2',
            'operations_count' => 'integer',
            'issued_at' => 'datetime',
        ];
    }

    /**
     * Volunteer who owns this certificate.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Determine whether the stored signature still matches the certificate contents.
     */
    public function hasValidSignature(): bool
    {
        return app(CertificateSigner::class)->verify($this);
    }
}
