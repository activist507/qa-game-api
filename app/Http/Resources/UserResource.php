<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin \App\Models\User */
class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'username' => $this->username,
            'email' => $this->email,
            'wallet_address' => $this->wallet_address,
            'is_guest' => (bool) $this->is_guest,
            'xp' => $this->xp,
            'level' => $this->level,
            'points' => $this->points,
            'balance' => (int) $this->balance,
            'is_admin' => (bool) $this->is_admin,
            'email_verified' => $this->email_verified_at !== null,
            'duel_rating' => (int) $this->duel_rating,
            'duels_won' => (int) $this->duels_won,
            'duels_lost' => (int) $this->duels_lost,
            'duels_drawn' => (int) $this->duels_drawn,
        ];
    }
}
