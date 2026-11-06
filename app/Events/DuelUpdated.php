<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A nudge, not a payload: "something changed in this duel, fetch it". The
 * state differs per player (you never see the opponent's question), so each
 * client asks the API for its own view instead of trusting the socket.
 */
class DuelUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public readonly int $duelId)
    {
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel("duel.{$this->duelId}")];
    }

    public function broadcastAs(): string
    {
        return 'duel.updated';
    }

    public function broadcastWith(): array
    {
        return ['id' => $this->duelId];
    }
}
