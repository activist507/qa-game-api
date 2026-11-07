<?php

namespace App\Services;

use App\Exceptions\GameException;
use App\Models\Category;
use App\Models\GameSession;
use App\Models\Question;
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

        $sequence = config('game.tournament.sequence');
        ksort($sequence);
        $ids = [];
        foreach ($sequence as $difficulty => $count) {
            $ids = array_merge($ids, Question::published()
                ->where('category_id', $category->id)
                ->where('difficulty', $difficulty)
                ->inRandomOrder()
                ->limit($count)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all());
        }

        if (count($ids) < $min) {
            return null;
        }

        $tz = config('app.timezone');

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
        $due = Tournament::whereNull('settled_at')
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
        $this->tick();
        $tournament->refresh();

        if ($tournament->settled_at || now() < $tournament->starts_at || now() >= $tournament->ends_at) {
            throw new GameException('tournament_not_open', 'This tournament is not open.', 409);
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
            'entrants' => $this->standings($t)->count(),
            'me' => $entry ? [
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
            ])
            ->all();
    }
}
