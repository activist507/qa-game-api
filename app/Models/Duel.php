<?php

namespace App\Models;

use App\Enums\DuelStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Duel extends Model
{
    // Only ever created and changed by DuelEngine.
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => DuelStatus::class,
            'question_ids' => 'array',
            'settled_at' => 'datetime',
        ];
    }

    public function players(): HasMany
    {
        return $this->hasMany(DuelPlayer::class);
    }
}
