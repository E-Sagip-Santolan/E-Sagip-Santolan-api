<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Crypt;

class FieldReport extends Model
{
    public const STATUS_PENDING_REVIEW = 'pending_review';

    public const STATUS_CONVERTED_TO_OPERATION = 'converted_to_operation';

    public const STATUS_REFERRED_LGU = 'referred_lgu';

    public const STATUS_OUT_OF_SCOPE = 'out_of_scope';

    public const STATUSES = [
        self::STATUS_PENDING_REVIEW,
        self::STATUS_CONVERTED_TO_OPERATION,
        self::STATUS_REFERRED_LGU,
        self::STATUS_OUT_OF_SCOPE,
    ];

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'user_id',
        'title',
        'description',
        'hazard_type',
        'zone_code',
        'location_detail',
        'photo_data',
        'photo_mime',
        'photo_size',
        'status',
        'admin_note',
        'reviewed_by',
        'reviewed_at',
        'converted_operation_id',
        'upvotes_count',
    ];

    /**
     * Never serialize encrypted photo payload in JSON responses.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'photo_data',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'photo_size' => 'integer',
            'upvotes_count' => 'integer',
            'reviewed_at' => 'datetime',
        ];
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function convertedOperation(): BelongsTo
    {
        return $this->belongsTo(Operation::class, 'converted_operation_id');
    }

    public function upvotes(): HasMany
    {
        return $this->hasMany(FieldReportUpvote::class);
    }

    /**
     * Resolve static Santolan zone metadata from config/zones.php.
     *
     * @return array{code: string, name: string, latitude: float, longitude: float}|null
     */
    public function zone(): ?array
    {
        foreach ((array) config('zones.santolan', []) as $zone) {
            if (($zone['code'] ?? null) === $this->zone_code) {
                return [
                    'code' => (string) $zone['code'],
                    'name' => (string) $zone['name'],
                    'latitude' => (float) $zone['latitude'],
                    'longitude' => (float) $zone['longitude'],
                ];
            }
        }

        return null;
    }

    public function decodePhotoBinary(): ?string
    {
        $raw = $this->photo_data;
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        if (VolunteerProfile::isEncryptedPayload($raw)) {
            try {
                $decrypted = Crypt::decryptString($raw);
            } catch (DecryptException) {
                return null;
            }

            $binary = base64_decode($decrypted, true);

            return $binary === false ? null : $binary;
        }

        $binary = base64_decode($raw, true);

        return $binary === false ? null : $binary;
    }
}
