<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NotOpenNoticeSetting extends Model
{
    protected $fillable = ['id', 'settings'];

    protected function casts(): array
    {
        return ['settings' => 'array'];
    }
}
