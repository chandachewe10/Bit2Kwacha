<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ServiceIncident extends Model
{
    protected $fillable = [
        'title',
        'status',
        'impact',
        'affected_services',
        'message',
        'started_at',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'affected_services' => 'array',
            'started_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }
}
