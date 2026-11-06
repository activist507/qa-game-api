<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DuelQueueEntry extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'queued_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }
}
