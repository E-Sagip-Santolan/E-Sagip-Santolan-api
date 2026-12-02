<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AppHelpEntry extends Model
{
    protected $fillable = [
        'title',
        'body',
        'keywords',
    ];
}
