<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Room extends Model
{
    // Only ever created and changed by RoomService.
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'fill_deadline_at' => 'datetime',
            'settled_at' => 'datetime',
        ];
    }

    public function players(): HasMany
    {
        return $this->hasMany(RoomPlayer::class);
    }
}
