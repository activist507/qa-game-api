<?php

namespace App\Models;

use App\Enums\EndReason;
use App\Enums\SessionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GameSession extends Model
{
    // Only ever created and changed by GameEngine, never from request input.
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => SessionStatus::class,
            'end_reason' => EndReason::class,
            'current_option_order' => 'array',
            'next_option_order' => 'array',
            'asked_question_ids' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function answers(): HasMany
    {
        return $this->hasMany(SessionAnswer::class);
    }
}
