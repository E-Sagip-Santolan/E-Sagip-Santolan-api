<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;

class VolunteerProfile extends Model
{
    public const AVAILABILITY_AVAILABLE = 'available';

    public const AVAILABILITY_UNAVAILABLE = 'unavailable';

    public const AVAILABILITY_ON_OPERATION = 'on_operation';

    public const AVAILABILITIES = [
        self::AVAILABILITY_AVAILABLE,
        self::AVAILABILITY_UNAVAILABLE,
        self::AVAILABILITY_ON_OPERATION,
    ];

    public const TIER_BASIC = 'basic';

    public const TIER_FIELD_READY = 'field_ready';

    public const TIER_RAPID_RESPONDER = 'rapid_responder';

    public const READINESS_TIERS = [
        self::TIER_BASIC,
        self::TIER_FIELD_READY,
        self::TIER_RAPID_RESPONDER,
    ];

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'user_id',
        'contact_number',
        'address_area',
        'birthdate',
        'is_resident',
        'availability',
        'standby_enabled',
        'training',
        'go_bag_checked_items',
        'go_bag_updated_at',
        'readiness_tier',
        'id_document_data',
        'id_document_mime',
        'id_document_size',
        'id_document_uploaded_at',
        'selfie_data',
        'selfie_mime',
        'selfie_size',
        'selfie_uploaded_at',
    ];

    /**
     * Never serialize raw ID document or selfie payloads in JSON responses.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'id_document_data',
        'selfie_data',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'birthdate' => 'date',
            'is_resident' => 'boolean',
            'standby_enabled' => 'boolean',
            'go_bag_checked_items' => 'array',
            'go_bag_updated_at' => 'datetime',
            'id_document_size' => 'integer',
            'id_document_uploaded_at' => 'datetime',
            'selfie_size' => 'integer',
            'selfie_uploaded_at' => 'datetime',
        ];
    }

    /**
     * User that owns this volunteer profile.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Base64-encode and AES-256 encrypt valid ID bytes before database storage.
     */
    public static function encryptDocumentBinary(string $binary): string
    {
        return Crypt::encryptString(base64_encode($binary));
    }

    /**
     * Determine whether a stored id_document_data value is a Laravel encrypted payload.
     */
    public static function isEncryptedPayload(string $value): bool
    {
        $decoded = base64_decode($value, true);

        if (! is_string($decoded) || $decoded === '') {
            return false;
        }

        $json = json_decode($decoded, true);

        return is_array($json)
            && isset($json['iv'], $json['value'], $json['mac'])
            && is_string($json['iv'])
            && is_string($json['value'])
            && is_string($json['mac']);
    }

    /**
     * Decode an encrypted (or legacy base64) valid ID document into raw image bytes.
     */
    public function decodeIdDocumentBinary(): ?string
    {
        return $this->decodeStoredBinary($this->id_document_data);
    }

    /**
     * Decode an encrypted selfie image into raw image bytes.
     */
    public function decodeSelfieBinary(): ?string
    {
        return $this->decodeStoredBinary($this->selfie_data);
    }

    private function decodeStoredBinary(mixed $raw): ?string
    {
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        if (self::isEncryptedPayload($raw)) {
            try {
                $decrypted = Crypt::decryptString($raw);
            } catch (DecryptException) {
                return null;
            }

            $binary = base64_decode($decrypted, true);

            return $binary === false ? null : $binary;
        }

        // Legacy fallback for unencrypted base64 rows created prior to E-Sagip 1.4.
        $binary = base64_decode($raw, true);

        return $binary === false ? null : $binary;
    }
}
