<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PreparednessTip extends Model
{
    public const CREATED_AT = null;

    protected $fillable = [
        'title',
        'body',
        'keywords',
        'source',
    ];
}
