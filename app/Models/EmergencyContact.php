<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EmergencyContact extends Model
{
    public const CREATED_AT = null;

    protected $fillable = [
        'name',
        'phone_number',
        'category',
    ];
}
