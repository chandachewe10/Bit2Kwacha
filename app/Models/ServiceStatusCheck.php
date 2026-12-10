<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ServiceStatusCheck extends Model
{
    protected $fillable = [
        'service_key',
        'status',
        'checked_at',
    ];

    protected function casts(): array
    {
        return [
            'checked_at' => 'datetime',
        ];
    }
}
