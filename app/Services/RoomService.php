<?php

namespace App\Services;

use App\Exceptions\GameException;
use App\Models\Category;
use App\Models\Question;
use App\Models\Room;
use App\Models\RoomPlayer;
use App\Models\Setting;
use App\Models\Tournament;
use App\Models\TournamentEntry;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Prize rooms: a small room of players who each stake the same amount and play the
 * same questions once. A room opens when its first player joins and starts when it
 * is full, or when its timer ends with at least the minimum number of players. With
 * fewer, everyone is refunded. The top three share the pool after the house fee.
 *
 * Like tournaments, nothing needs a scheduler: tick() is safe to call from any
 * request, and `tournaments:tick` runs it when nobody is online.
 *
 * Each started room is backed by a Tournament row (type "room-<id>") so rounds are
 * played through GameEngine exactly like tournament rounds, with one attempt each.
 */
class RoomService
{
    public function __construct(
        private readonly GameEngine $games,
        private readonly TournamentService $tournaments,
        private readonly Ledger $ledger,
    ) {
    }

    // ------------------------------------------------------------------
    // Admin-adjustable limits
    // ------------------------------------------------------------------

    /** @return array{min_players: int, max_players: int} */
    public function limits(): array
    {
        $saved = Setting::read('rooms', []);

        return [
            'min_players' => (int) ($saved['min_players'] ?? config('game.rooms.min_players')),
            'max_players' => (int) ($saved['max_players'] ?? config('game.rooms.max_players')),
        ];
    }

    /** Applies to rooms opened from now on; rooms already open keep the numbers they started with. */
    public function setLimits(int $min, int $max): void
    {
        Setting::write('rooms', ['min_players' => $min, 'max_players' => $max]);
    }

    /** What the lobby offers: 'rooms' (staked rooms), 'tournaments' (free events) or 'both'. */
    public function mode(): string
    {
        $mode = (string) Setting::read('competition_mode', config('game.competition_mode'));

        return in_array($mode, ['rooms', 'tournaments', 'both'], true) ? $mode : 'both';
    }

    public function setMode(string $mode): void
    {
        Setting::write('competition_mode', $mode);
    }

    // ------------------------------------------------------------------
    // Time moves rooms along
    // ------------------------------------------------------------------

    public function tick(): void
    {
        Room::where('status', 'open')->where('fill_deadline_at', '<=', now())->orderBy('id')->pluck('id')
            ->each(fn ($id) => $this->closeFilling((int) $id));

        Room::where('status', 'running')->orderBy('id')->get()->each(function (Room $room) {
            $t = Tournament::find($room->tournament_id);
            if ($t && now() >= $t->ends_at->copy()->addSeconds((int) config('game.rooms.settle_delay_seconds'))) {
                $this->settle($room->id);
            }
        });
    }

    private function closeFilling(int $roomId): void
    {
        DB::transaction(function () use ($roomId) {
            $room = Room::whereKey($roomId)->lockForUpdate()->first();
            if (! $room || $room->status !== 'open') {
                return;
            }

            $room->players()->count() >= $room->min_players ? $this->start($room) : $this->cancel($room, 'Not enough players');
        });
    }

    // ------------------------------------------------------------------
    // Joining and leaving
    // ------------------------------------------------------------------

    public function join(User $user, int $stake, Category $category): Room
    {
        if (! app(StakeCatalog::class)->allows('room', $stake)) {
            throw new GameException('invalid_stake', 'Pick one of the available stakes.', 422);
        }

        if ($this->mode() === 'tournaments') {
            throw new GameException('rooms_off', 'Prize rooms are switched off right now.', 409);
        }

        $this->tick();

        return DB::transaction(function () use ($user, $stake, $category) {
            // Lock the player first, so two taps cannot put one person in two rooms.
            User::whereKey($user->id)->lockForUpdate()->first();

            if ($this->activeRoomFor($user)) {
                throw new GameException('already_in_room', 'You are already in a room. Finish it before joining another.', 409);
            }

            // Only players with the same stake and the same category share a room.
            $room = Room::where('status', 'open')->where('stake', $stake)->where('category_id', $category->id)->where('fill_deadline_at', '>', now())
                ->orderBy('id')->lockForUpdate()->get()
                ->first(fn (Room $r) => $r->players()->count() < $r->max_players)
                ?? $this->open($stake, $category);

            // The stake is only reserved here. No fee is taken until the room has played and closed, so leaving
            // before it starts, or a room that never starts, costs nothing.
            $this->ledger->debit($user->id, $stake, 'stake', 'room', $room->id, 'Joined a room (reserved)');
            RoomPlayer::create(['room_id' => $room->id, 'user_id' => $user->id]);

            if ($room->players()->count() >= $room->max_players) {
                $this->start($room);
            }

            return $room->fresh();
        });
    }

    private function open(int $stake, Category $category): Room
    {
        $min = (int) config('game.tournament.min_questions');

        if (! $category->is_active || Question::published()->where('category_id', $category->id)->count() < $min) {
            throw new GameException('not_enough_questions', 'There are not enough questions in that category to open a room yet.', 422);
        }

        $limits = $this->limits();

        return Room::create([
            'category_id' => $category->id,
            'stake' => $stake,
            'min_players' => $limits['min_players'],
            'max_players' => $limits['max_players'],
            'status' => 'open',
            'fill_deadline_at' => now()->addSeconds((int) config('game.rooms.fill_seconds')),
        ]);
    }

    /** Leave a room that has not started yet and get the stake back. */
    public function leave(User $user, Room $room): void
    {
        DB::transaction(function () use ($user, $room) {
            $room = Room::whereKey($room->id)->lockForUpdate()->firstOrFail();

            if ($room->status !== 'open') {
                throw new GameException('room_started', 'This room has already started, so the stake cannot be returned.', 409);
            }

            $player = RoomPlayer::where('room_id', $room->id)->where('user_id', $user->id)->first();
            if (! $player) {
                return;
            }

            $player->delete();
            $this->ledger->credit($user->id, $this->held($room), 'refund', 'room', $room->id, 'Left the room');

            if ($room->players()->count() === 0) {
                $room->forceFill(['status' => 'cancelled', 'settled_at' => now()])->save();
            }
        });
    }

    private function entryFee(Room $room): int
    {
        return Ledger::entryFee((int) $room->stake, (int) config('game.rooms.fee_percent'));
    }

    /** What a player gets back when the room is cancelled or they leave in time: the whole stake. */
    private function held(Room $room): int
    {
        return (int) $room->stake;
    }

    public function activeRoomFor(User $user): ?Room
    {
        return Room::whereIn('status', ['open', 'running'])
            ->whereHas('players', fn ($q) => $q->where('user_id', $user->id))
            ->latest('id')
            ->first();
    }

    public function isMember(Room $room, User $user): bool
    {
        return RoomPlayer::where('room_id', $room->id)->where('user_id', $user->id)->exists();
    }

    // ------------------------------------------------------------------
    // Starting, cancelling, settling
    // ------------------------------------------------------------------

    /** Call with the room row locked, inside a transaction. */
    private function start(Room $room): void
    {
        $count = $room->players()->count();
        $ids = app(QuestionPicker::class)->pick($room->category_id, config('game.tournament.sequence'));

        if (count($ids) < (int) config('game.tournament.min_questions')) {
            $this->cancel($room, 'Not enough questions');

            return;
        }

        $tournament = Tournament::create([
            'type' => 'room-'.$room->id,
            'name' => 'Prize room #'.$room->id,
            'category_id' => $room->category_id,
            'starts_at' => now(),
            'ends_at' => now()->addSeconds((int) config('game.rooms.play_seconds')),
            'question_ids' => $ids,
            'max_attempts' => 1,
            'prize_pool' => 0,
        ]);

        foreach ($room->players()->pluck('user_id') as $userId) {
            TournamentEntry::create(['tournament_id' => $tournament->id, 'user_id' => $userId]);
        }

        $room->forceFill([
            'status' => 'running',
            'tournament_id' => $tournament->id,
            'pool' => ($this->held($room) - $this->entryFee($room)) * $count,
        ])->save();
    }

    /** Refunds every player in full. Call with the room row locked, inside a transaction. */
    private function cancel(Room $room, string $why): void
    {
        foreach ($room->players()->pluck('user_id') as $userId) {
            $this->ledger->credit($userId, $this->held($room), 'refund', 'room', $room->id, $why);
        }

        $room->forceFill(['status' => 'cancelled', 'settled_at' => now()])->save();
    }

    public function settle(int $roomId): void
    {
        DB::transaction(function () use ($roomId) {
            $room = Room::whereKey($roomId)->lockForUpdate()->first();
            if (! $room || $room->status !== 'running') {
                return;
            }

            $tournament = Tournament::whereKey($room->tournament_id)->lockForUpdate()->firstOrFail();
            $memberIds = $room->players()->pluck('user_id')->all();

            // Rounds still open have hit the deadline, so they are closed and their score counts.
            $ranked = $this->tournaments->closeAndRank($tournament)
                ->filter(fn ($e) => in_array((int) $e->user_id, array_map("intval", $memberIds), true))
                ->values();

            $tournament->forceFill(['settled_at' => now()])->save();

            // Too few people actually played: everyone gets their whole stake back and no fee is taken.
            if ($ranked->count() < (int) config('game.rooms.min_scorers')) {
                $this->cancel($room, 'Not enough players finished a round');

                return;
            }

            // The room played out, so the house fee is taken now, as the room closes.
            $fee = $this->entryFee($room) * count($memberIds);
            $this->ledger->fee($fee, 'room', $room->id);
            foreach ($memberIds as $memberId) {
                app(ReferralService::class)->commission((int) $memberId, $this->entryFee($room), 'room', $room->id);
            }
            $pool = $this->held($room) * count($memberIds) - $fee;
            $shares = array_slice(config('game.rooms.prize_shares'), 0, $ranked->count());
            $prizes = Ledger::split($pool, $shares);

            foreach ($ranked as $i => $entry) {
                $prize = $prizes[$i] ?? 0;
                RoomPlayer::where('room_id', $room->id)->where('user_id', $entry->user_id)
                    ->update(['final_rank' => $i + 1, 'payout' => $prize]);
                $this->ledger->credit($entry->user_id, $prize, 'prize', 'room', $room->id, 'Room prize, rank '.($i + 1));
            }

            $room->forceFill(['status' => 'settled', 'pool' => $pool, 'fee' => $fee, 'settled_at' => now()])->save();
        });
    }

    // ------------------------------------------------------------------
    // Playing
    // ------------------------------------------------------------------

    public function play(User $user, Room $room)
    {
        $this->tick();
        $room->refresh();

        if (! $this->isMember($room, $user)) {
            throw new GameException('not_in_room', 'You are not in this room.', 403);
        }

        $tournament = $room->tournament_id ? Tournament::find($room->tournament_id) : null;
        if ($room->status !== 'running' || ! $tournament || now() >= $tournament->ends_at) {
            throw new GameException('room_not_running', 'This room is not running.', 409);
        }

        return $this->games->start($user, Category::findOrFail($room->category_id), $tournament);
    }

    // ------------------------------------------------------------------
    // What players see
    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    public function summary(Room $room, ?User $user = null): array
    {
        $nowMs = (int) round(now()->getPreciseTimestamp(3));
        $players = $room->players()->with('user:id,username,level')->orderBy('id')->get();
        $tournament = $room->tournament_id ? Tournament::find($room->tournament_id) : null;
        $category = Category::find($room->category_id);

        $entries = $tournament ? TournamentEntry::where('tournament_id', $tournament->id)->get()->keyBy('user_id') : collect();
        $mine = $user ? $players->firstWhere('user_id', $user->id) : null;
        $myEntry = $user ? $entries->get($user->id) : null;

        $count = $players->count();
        // Preview: what 1st to 3rd would win if the room stays as it is now.
        $pool = ($this->held($room) - $this->entryFee($room)) * $count;
        $prizes = Ledger::split($pool, array_slice(config('game.rooms.prize_shares'), 0, max(1, min(3, $count))));

        return [
            'id' => $room->id,
            'status' => $room->status,
            'stake' => (int) $room->stake,
            'category' => ['slug' => $category?->slug, 'name' => $category?->name],
            'min_players' => (int) $room->min_players,
            'max_players' => (int) $room->max_players,
            'player_count' => $count,
            'fee_percent' => (int) config('game.rooms.fee_percent'),
            'pool' => $room->status === 'open' ? $pool : (int) $room->pool,
            'fee' => (int) $room->fee,
            'entry_fee' => $this->entryFee($room),
            'prizes' => $prizes,
            'fill_ends_in_ms' => $room->status === 'open' ? max(0, (int) round($room->fill_deadline_at->getPreciseTimestamp(3)) - $nowMs) : 0,
            'play_ends_in_ms' => $tournament && $room->status === 'running' ? max(0, (int) round($tournament->ends_at->getPreciseTimestamp(3)) - $nowMs) : 0,
            'players' => $players->map(fn (RoomPlayer $p) => [
                'username' => $p->user->username,
                'level' => (int) $p->user->level,
                'you' => $user && (int) $p->user_id === (int) $user->id,
                'played' => (bool) ($entries->get($p->user_id)?->attempts_used > 0),
                'score' => $room->status === 'settled' || ($user && (int) $p->user_id === (int) $user->id) ? (int) ($entries->get($p->user_id)?->best_score ?? 0) : null,
                'rank' => $p->final_rank,
                'payout' => $room->status === 'settled' ? (int) $p->payout : null,
            ])->sortBy(fn ($p) => $p['rank'] ?? PHP_INT_MAX)->values()->all(),
            'me' => $mine ? [
                'joined' => true,
                'can_play' => $room->status === 'running' && $myEntry && (int) $myEntry->attempts_used === 0
                    && $tournament && now() < $tournament->ends_at,
                'played' => (bool) ($myEntry && $myEntry->attempts_used > 0),
                'score' => (int) ($myEntry->best_score ?? 0),
                'rank' => $mine->final_rank,
                'payout' => (int) $mine->payout,
            ] : null,
        ];
    }

    /** @return Collection<int, Room> rooms anyone can still join */
    public function joinable(): Collection
    {
        return Room::where('status', 'open')->where('fill_deadline_at', '>', now())->orderBy('fill_deadline_at')->limit(20)->get();
    }
}
