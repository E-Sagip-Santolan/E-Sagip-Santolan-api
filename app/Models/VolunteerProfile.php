<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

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
        'training',
        'id_document_data',
        'id_document_mime',
        'id_document_size',
        'id_document_uploaded_at',
    ];

    /**
     * Never serialize raw ID document payloads in JSON responses.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'id_document_data',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'birthdate' => 'date',
            'is_resident' => 'boolean',
            'id_document_size' => 'integer',
            'id_document_uploaded_at' => 'datetime',
        ];
    }

    /**
     * User that owns this volunteer profile.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
