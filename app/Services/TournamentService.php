<?php

namespace App\Services;

use App\Exceptions\GameException;
use App\Models\Category;
use App\Models\GameSession;
use App\Models\Question;
use App\Models\Setting;
use App\Models\Tournament;
use App\Models\TournamentEntry;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Daily, weekly and monthly tournaments.
 *
 * Nothing here needs a scheduler: tick() is cheap and safe to call from any
 * request, so tournaments open and close as soon as anyone looks at them. The
 * `tournaments:tick` command (see README) just makes sure it also happens when
 * nobody is online, so prizes are paid on time.
 *
 * Rounds are played through GameEngine like solo rounds, but draw their
 * questions from the tournament's fixed list and stop at the tournament's end.
 */
class TournamentService
{
    public function __construct(private readonly GameEngine $games)
    {
    }

    // ------------------------------------------------------------------
    // Opening and closing
    // ------------------------------------------------------------------

    /** Makes sure each type has a tournament for the current period, and settles any that have ended. */
    public function tick(): void
    {
        $this->openCurrent();
        $this->settleEnded();
    }

    private function openCurrent(): void
    {
        $types = array_keys(config('game.tournament.types'));
        $open = Tournament::whereIn('type', $types)
            ->where('starts_at', '<=', now())
            ->where('ends_at', '>', now())
            ->pluck('type')
            ->all();

        foreach (array_diff($types, $open) as $type) {
            $this->create($type);
        }
    }

    private function create(string $type): ?Tournament
    {
        [$start, $end, $index] = $this->window($type);
        $cfg = config("game.tournament.types.{$type}");
        $min = (int) config('game.tournament.min_questions');

        $eligible = Category::where('is_active', true)->orderBy('id')->get()
            ->filter(fn ($c) => Question::published()->where('category_id', $c->id)->count() >= $min)
            ->values();

        if ($eligible->isEmpty()) {
            return null;
        }

        // The category changes every period, so each leaderboard has the whole player base on it.
        $category = $eligible[($index + (int) $cfg['offset']) % $eligible->count()];

        $ids = app(QuestionPicker::class)->pick($category->id, config('game.tournament.sequence'));

        if (count($ids) < $min) {
            return null;
        }

        $tz = config('app.timezone');
        $entry = $this->stakeSettings()[$type];
        if (! app(WalletMode::class)->live()) {
            $entry['stake'] = 0; // practice mode: new tournaments are free
        }

        try {
            return Tournament::create([
                'type' => $type,
                'name' => $cfg['name'],
                'category_id' => $category->id,
                'starts_at' => $start->copy()->setTimezone($tz),
                'ends_at' => $end->copy()->setTimezone($tz),
                'question_ids' => $ids,
                'max_attempts' => $cfg['max_attempts'],
                'prize_pool' => $cfg['prize_pool'],
                'stake' => $entry['stake'],
                'min_players' => $entry['stake'] > 0 ? $entry['min_players'] : 0,
                'max_players' => $entry['stake'] > 0 ? $entry['max_players'] : 0,
            ]);
        } catch (QueryException) {
            // Another request opened it a moment ago. That one wins.
            return null;
        }
    }

    /** @return array{0: Carbon, 1: Carbon, 2: int} start, end and a number that changes every period */
    private function window(string $type): array
    {
        $now = Carbon::now(config('game.tournament.timezone'));

        return match ($type) {
            'weekly' => [
                $s = $now->copy()->startOfWeek(Carbon::MONDAY),
                $s->copy()->addWeek(),
                intdiv($s->timestamp, 604_800),
            ],
            'monthly' => [
                $s = $now->copy()->startOfMonth(),
                $s->copy()->addMonthNoOverflow()->startOfMonth(),
                $s->year * 12 + $s->month,
            ],
            default => [
                $s = $now->copy()->startOfDay(),
                $s->copy()->addDay()->startOfDay(),
                intdiv($s->timestamp, 86_400),
            ],
        };
    }

    private function settleEnded(): void
    {
        // Prize rooms (type "room-<id>") are settled by RoomService, which pays from the balance.
        $due = Tournament::whereNull('settled_at')->where('type', 'not like', 'room-%')
            ->where('ends_at', '<=', now()->subSeconds((int) config('game.tournament.settle_delay_seconds')))
            ->get();

        foreach ($due as $tournament) {
            $this->settle($tournament);
        }
    }

    /** Fixes the final ranking and pays the prizes. Runs once per tournament. */
    public function settle(Tournament $tournament): void
    {
        DB::transaction(function () use ($tournament) {
            $t = Tournament::whereKey($tournament->id)->lockForUpdate()->firstOrFail();
            if ($t->settled_at) {
                return;
            }

            // Any round still open has hit its deadline: close it so its score counts.
            GameSession::where('tournament_id', $t->id)->where('status', 'active')->get()
                ->each(fn ($s) => $this->games->expireIfOutOfTime($s));

            if ((int) $t->stake > 0) {
                $this->settleStaked($t);
                $t->forceFill(['settled_at' => now()])->save();

                return;
            }

            $ranked = $this->standings($t)->lockForUpdate()->get();
            $min = (int) config('game.tournament.min_entrants');
            $prizes = $ranked->count() >= $min ? $this->prizes((int) $t->prize_pool, $ranked->count()) : [];

            $users = User::whereIn('id', $ranked->pluck('user_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            foreach ($ranked as $i => $entry) {
                $prize = $prizes[$i] ?? 0;
                $entry->forceFill(['final_rank' => $i + 1, 'prize_points' => $prize])->save();

                if ($prize > 0) {
                    $users[$entry->user_id]->increment('points', $prize);
                }
            }

            $t->forceFill(['settled_at' => now()])->save();
        });
    }


    // ------------------------------------------------------------------
    // Staked tournaments
    // ------------------------------------------------------------------

    /**
     * What each type costs to enter and how many players it needs. Admins change these;
     * 0 stake keeps a type free (points prizes). Applies to tournaments opened from now on.
     *
     * @return array<string, array{stake: int, min_players: int, max_players: int}>
     */
    public function stakeSettings(): array
    {
        $saved = Setting::read('tournament_entry', []);
        $out = [];

        foreach (array_keys(config('game.tournament.types')) as $type) {
            $s = $saved[$type] ?? [];
            $out[$type] = [
                'stake' => (int) ($s['stake'] ?? config("game.tournament.types.{$type}.stake", 0)),
                'min_players' => (int) ($s['min_players'] ?? config('game.tournament.stake_min_players')),
                'max_players' => (int) ($s['max_players'] ?? 0),
            ];
        }

        return $out;
    }

    /** @param array<string, array{stake: int, min_players: int, max_players: int}> $settings */
    public function saveStakeSettings(array $settings): void
    {
        Setting::write('tournament_entry', $settings);

        // A tournament that is already open but has no entrants yet picks up the new numbers straight away.
        foreach ($settings as $type => $s) {
            Tournament::whereNull('settled_at')->where('type', $type)->where('ends_at', '>', now())
                ->whereDoesntHave('entries')
                ->update([
                    'stake' => $s['stake'],
                    'min_players' => $s['stake'] > 0 ? $s['min_players'] : 0,
                    'max_players' => $s['stake'] > 0 ? $s['max_players'] : 0,
                ]);
        }
    }

    /**
     * Called when the admin flips the wallet switch. Tournaments nobody has joined yet change at once: free in
     * practice mode, back to the admin's stake settings when live. Ones with entrants keep their stake and settle as usual.
     */
    public function applyWalletMode(): void
    {
        if (app(WalletMode::class)->live()) {
            $this->saveStakeSettings($this->stakeSettings());

            return;
        }

        Tournament::whereNull('settled_at')->whereIn('type', array_keys(config('game.tournament.types')))
            ->where('ends_at', '>', now())->whereDoesntHave('entries')
            ->update(['stake' => 0, 'min_players' => 0, 'max_players' => 0]);
    }

    private function entryFee(Tournament $t): int
    {
        return Ledger::entryFee((int) $t->stake, (int) config('game.tournament.fee_percent'));
    }

    /** What an entrant gets back if the tournament is cancelled or they leave in time: the whole stake. */
    private function held(Tournament $t): int
    {
        return (int) $t->stake;
    }

    /** What one entrant adds to the prize pool once the fee is taken. */
    private function inPool(Tournament $t): int
    {
        return (int) $t->stake - $this->entryFee($t);
    }

    private function entrantCount(Tournament $t): int
    {
        return TournamentEntry::where('tournament_id', $t->id)->count();
    }

    private function assertOpenForEntry(Tournament $t): void
    {
        if (str_starts_with($t->type, 'room-')) {
            throw new GameException('tournament_not_open', 'Play prize rooms from the Rooms page.', 409);
        }

        if (app(RoomService::class)->mode() === 'rooms') {
            throw new GameException('tournaments_off', 'Tournaments are switched off right now. Try a prize room.', 409);
        }

        if ($t->settled_at || now() < $t->starts_at || now() >= $t->ends_at) {
            throw new GameException('tournament_not_open', 'This tournament is not open.', 409);
        }
    }

    /**
     * Reserves the entry stake. No fee is taken yet: it comes off when the tournament closes, and only if it
     * was played. Nobody can play until enough players have joined.
     */
    public function join(User $user, Tournament $tournament): void
    {
        $this->tick();

        DB::transaction(function () use ($user, $tournament) {
            $t = Tournament::whereKey($tournament->id)->lockForUpdate()->firstOrFail();
            $this->assertOpenForEntry($t);

            if (! app(WalletMode::class)->live()) {
                throw new GameException('practice_mode', 'Real-stake play is switched off right now.', 409);
            }

            if ((int) $t->stake <= 0) {
                throw new GameException('free_tournament', 'This tournament is free. Just play.', 409);
            }

            User::whereKey($user->id)->lockForUpdate()->first();

            if (TournamentEntry::where('tournament_id', $t->id)->where('user_id', $user->id)->exists()) {
                throw new GameException('already_joined', 'You have already joined this tournament.', 409);
            }

            if ($t->max_players > 0 && $this->entrantCount($t) >= (int) $t->max_players) {
                throw new GameException('tournament_full', 'This tournament is full.', 409);
            }

            $ledger = app(Ledger::class);
            $ledger->debit($user->id, (int) $t->stake, 'stake', 'tournament', $t->id, 'Joined '.$t->name.' (reserved)');
            TournamentEntry::create(['tournament_id' => $t->id, 'user_id' => $user->id]);
        });
    }

    /** Leave before the tournament has enough players to start. The whole stake comes back. */
    public function leave(User $user, Tournament $tournament): void
    {
        DB::transaction(function () use ($user, $tournament) {
            $t = Tournament::whereKey($tournament->id)->lockForUpdate()->firstOrFail();
            $entry = TournamentEntry::where('tournament_id', $t->id)->where('user_id', $user->id)->lockForUpdate()->first();

            if (! $entry || (int) $t->stake <= 0) {
                return;
            }

            if ($t->settled_at || $this->started($t) || $entry->attempts_used > 0) {
                throw new GameException('tournament_started', 'This tournament has started, so the stake cannot be returned.', 409);
            }

            $entry->delete();
            app(Ledger::class)->credit($user->id, $this->held($t), 'refund', 'tournament', $t->id, 'Left '.$t->name);
        });
    }

    /** A staked tournament starts once enough players have joined. Free ones are always started. */
    private function started(Tournament $t): bool
    {
        return (int) $t->stake <= 0 || $this->entrantCount($t) >= (int) $t->min_players;
    }

    /**
     * Pays a staked tournament out of the balances. Too few joined, or too few actually scored:
     * everyone is refunded in full and no fee is taken. Otherwise 1st, 2nd and 3rd share the pool.
     */
    private function settleStaked(Tournament $t): void
    {
        $entries = TournamentEntry::where('tournament_id', $t->id)->orderBy('id')->lockForUpdate()->get();
        $ledger = app(Ledger::class);
        $held = $this->held($t);

        $refundAll = function (string $why) use ($entries, $ledger, $t, $held) {
            foreach ($entries as $e) {
                $ledger->credit($e->user_id, $held, 'refund', 'tournament', $t->id, $why);
            }
        };

        if ($entries->count() < (int) $t->min_players) {
            $refundAll('Not enough players joined');

            return;
        }

        $ranked = $this->standings($t)->lockForUpdate()->get();

        if ($ranked->count() < (int) config('game.tournament.stake_min_scorers')) {
            $refundAll('Not enough players finished a round');

            return;
        }

        // It was played, so the house fee is taken now, as the tournament closes.
        $fee = $this->entryFee($t) * $entries->count();
        $ledger->fee($fee, 'tournament', $t->id);
        Tournament::whereKey($t->id)->update(['fee' => $fee]);
        foreach ($entries as $entry) {
            app(ReferralService::class)->commission((int) $entry->user_id, $this->entryFee($t), 'tournament', $t->id);
        }
        $pool = $held * $entries->count() - $fee;
        $prizes = Ledger::split($pool, array_slice(config('game.tournament.stake_prize_shares'), 0, $ranked->count()));

        foreach ($ranked as $i => $entry) {
            $prize = $prizes[$i] ?? 0;
            $entry->forceFill(['final_rank' => $i + 1, 'prize_coins' => $prize])->save();
            $ledger->credit($entry->user_id, $prize, 'prize', 'tournament', $t->id, $t->name.', rank '.($i + 1));
        }
    }

    /**
     * Splits the pool by rank. Shares are scaled to the number of players who placed, so a
     * small field still shares the whole pool; any rounding remainder goes to 1st place.
     *
     * @return array<int, int> prize per rank, index 0 = 1st
     */
    public function prizes(int $pool, int $placed): array
    {
        $shares = array_slice(config('game.tournament.prize_shares'), 0, $placed);
        $total = array_sum($shares) ?: 1;

        $prizes = array_map(fn ($share) => intdiv($pool * $share, $total), $shares);
        $prizes[0] += $pool - array_sum($prizes);

        return $prizes;
    }

    /** Closes any round still open at the deadline and returns the scoring entries, best first. Used by RoomService. */
    public function closeAndRank(Tournament $t)
    {
        GameSession::where('tournament_id', $t->id)->where('status', 'active')->get()
            ->each(fn ($s) => $this->games->expireIfOutOfTime($s));

        return $this->standings($t)->lockForUpdate()->get();
    }

    /** Entries that scored, best first. Ties go to whoever got there first. */
    private function standings(Tournament $t)
    {
        return TournamentEntry::where('tournament_id', $t->id)
            ->whereNotNull('best_session_id')
            ->where('best_score', '>', 0)
            ->orderByDesc('best_score')
            ->orderByDesc('best_correct')
            ->orderBy('best_at')
            ->orderBy('id');
    }

    // ------------------------------------------------------------------
    // Playing
    // ------------------------------------------------------------------

    public function play(User $user, Tournament $tournament): GameSession
    {
        if (str_starts_with($tournament->type, 'room-')) {
            throw new GameException('tournament_not_open', 'Play prize rooms from the Rooms page.', 409);
        }

        if (app(RoomService::class)->mode() === 'rooms') {
            throw new GameException('tournaments_off', 'Tournaments are switched off right now. Try a prize room.', 409);
        }

        $this->tick();
        $tournament->refresh();

        if ($tournament->settled_at || now() < $tournament->starts_at || now() >= $tournament->ends_at) {
            throw new GameException('tournament_not_open', 'This tournament is not open.', 409);
        }

        if ((int) $tournament->stake > 0) {
            if (! app(WalletMode::class)->live() && ! TournamentEntry::where('tournament_id', $tournament->id)->where('user_id', $user->id)->exists()) {
                throw new GameException('practice_mode', 'This event was opened with real stakes. A free one opens next period.', 409);
            }

            if (! TournamentEntry::where('tournament_id', $tournament->id)->where('user_id', $user->id)->exists()) {
                throw new GameException('join_first', 'Join this tournament first to play it.', 403);
            }

            if (! $this->started($tournament)) {
                throw new GameException('waiting_for_players', 'Waiting for more players to join before the tournament starts.', 409);
            }
        }

        return $this->games->start($user, Category::findOrFail($tournament->category_id), $tournament);
    }

    /** Called by GameEngine when a tournament round ends: keeps the player's best attempt. */
    public function recordAttempt(GameSession $session): void
    {
        $tournament = Tournament::find($session->tournament_id);
        if (! $tournament || $tournament->settled_at) {
            return;
        }

        $entry = TournamentEntry::where('tournament_id', $tournament->id)
            ->where('user_id', $session->user_id)
            ->lockForUpdate()
            ->first();
        if (! $entry) {
            return;
        }

        $better = $entry->best_session_id === null
            || ([(int) $session->score, (int) $session->correct_count] <=> [(int) $entry->best_score, (int) $entry->best_correct]) > 0;

        if ($better) {
            $entry->forceFill([
                'best_score' => (int) $session->score,
                'best_correct' => (int) $session->correct_count,
                'best_session_id' => $session->id,
                'best_at' => now(),
            ])->save();
        }
    }

    /** Called by GameEngine when it creates an attempt: checks and uses up one of the player's tries. */
    public function claimAttempt(User $user, Tournament $tournament): void
    {
        $entry = TournamentEntry::where('tournament_id', $tournament->id)->where('user_id', $user->id)->lockForUpdate()->first()
            ?? TournamentEntry::create(['tournament_id' => $tournament->id, 'user_id' => $user->id]);

        if ($entry->attempts_used >= $tournament->max_attempts) {
            throw new GameException('no_attempts_left', 'You have used all your attempts in this tournament.', 409);
        }

        $entry->increment('attempts_used');
    }

    // ------------------------------------------------------------------
    // What players see
    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    public function summary(Tournament $t, ?User $user = null): array
    {
        $nowMs = (int) round(now()->getPreciseTimestamp(3));
        $entry = $user ? TournamentEntry::where('tournament_id', $t->id)->where('user_id', $user->id)->first() : null;
        $category = Category::find($t->category_id);

        return [
            'id' => $t->id,
            'type' => $t->type,
            'name' => $t->name,
            'category' => ['slug' => $category?->slug, 'name' => $category?->name],
            'starts_at' => $t->starts_at->toIso8601String(),
            'ends_at' => $t->ends_at->toIso8601String(),
            'status' => $t->settled_at ? 'closed' : (now() >= $t->ends_at ? 'closing' : 'open'),
            'ends_in_ms' => max(0, (int) round($t->ends_at->getPreciseTimestamp(3)) - $nowMs),
            'max_attempts' => (int) $t->max_attempts,
            'prize_pool' => (int) $t->prize_pool,
            'prizes' => collect($this->prizesPreview((int) $t->prize_pool))->take(3)->values()->all(),
            'stake' => (int) $t->stake,
            'entry_fee' => (int) $t->stake > 0 ? $this->entryFee($t) : 0,
            'min_players' => (int) $t->min_players,
            'max_players' => (int) $t->max_players,
            'joined' => $joined = (int) $t->stake > 0 ? $this->entrantCount($t) : null,
            'started' => $this->started($t),
            // Staked tournaments pay coins: this is what 1st to 3rd would win with the players who have joined so far.
            'coin_prizes' => (int) $t->stake > 0
                ? Ledger::split($this->inPool($t) * max(1, $joined), array_slice(config('game.tournament.stake_prize_shares'), 0, 3))
                : [],
            'entrants' => $this->standings($t)->count(),
            'me' => $entry ? [
                'joined' => true,
                'prize_coins' => (int) $entry->prize_coins,
                'attempts_used' => (int) $entry->attempts_used,
                'attempts_left' => max(0, (int) $t->max_attempts - (int) $entry->attempts_used),
                'best_score' => (int) $entry->best_score,
                'rank' => $t->settled_at ? $entry->final_rank : $this->liveRank($t, $entry),
                'prize_points' => (int) $entry->prize_points,
            ] : null,
        ];
    }

    /** What 1st, 2nd, 3rd... would get if the full set of places is filled. */
    private function prizesPreview(int $pool): array
    {
        return array_map(fn ($share) => intdiv($pool * $share, 100), config('game.tournament.prize_shares'));
    }

    private function liveRank(Tournament $t, TournamentEntry $e): ?int
    {
        if (! $e->best_session_id || $e->best_score <= 0) {
            return null;
        }

        $ahead = TournamentEntry::where('tournament_id', $t->id)->whereNotNull('best_session_id')->where(function ($q) use ($e) {
            $q->where('best_score', '>', $e->best_score)
                ->orWhere(fn ($q) => $q->where('best_score', $e->best_score)->where('best_correct', '>', $e->best_correct))
                ->orWhere(fn ($q) => $q->where('best_score', $e->best_score)->where('best_correct', $e->best_correct)->where('best_at', '<', $e->best_at))
                ->orWhere(fn ($q) => $q->where('best_score', $e->best_score)->where('best_correct', $e->best_correct)->where('best_at', $e->best_at)->where('id', '<', $e->id));
        })->count();

        return $ahead + 1;
    }

    /** @return array<int, array<string, mixed>> the top of the board */
    public function leaderboard(Tournament $t): array
    {
        return $this->standings($t)
            ->with('user:id,username,level')
            ->limit((int) config('game.tournament.leaderboard_size'))
            ->get()
            ->values()
            ->map(fn ($e, $i) => [
                'rank' => $t->settled_at ? $e->final_rank : $i + 1,
                'user_id' => $e->user_id,
                'username' => $e->user->username,
                'level' => (int) $e->user->level,
                'best_score' => (int) $e->best_score,
                'best_correct' => (int) $e->best_correct,
                'prize_points' => (int) $e->prize_points,
                'prize_coins' => (int) $e->prize_coins,
            ])
            ->all();
    }
}
