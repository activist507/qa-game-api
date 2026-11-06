<?php

use App\Models\DuelPlayer;
use Illuminate\Support\Facades\Broadcast;

// Only the two players in a duel may listen to it.
Broadcast::channel('duel.{id}', function ($user, $id) {
    return DuelPlayer::where('duel_id', (int) $id)->where('user_id', $user->id)->exists();
});
