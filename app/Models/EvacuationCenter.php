<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EvacuationCenter extends Model
{
    public const CREATED_AT = null;

    protected $fillable = [
        'name',
        'address',
        'notes',
    ];
}
