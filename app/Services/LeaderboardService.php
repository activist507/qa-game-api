<?php

namespace App\Services;

use App\Models\Category;
use App\Models\GameSession;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Global rankings and public player profiles. Nothing here is stored: the weekly and
 * monthly boards add up the XP of rounds finished inside the window, so there is no
 * ledger to keep in step and nothing to reset.
 */
class LeaderboardService
{
    public const PERIODS = ['week', 'month', 'all', 'duels'];
    public const LIMIT = 50;

    private function tz(): string
    {
        return (string) config('game.quests.timezone', 'Africa/Lagos');
    }

    /** Weeks start on Monday, months on the 1st, both in the game's timezone. */
    private function since(string $period): ?Carbon
    {
        $now = Carbon::now($this->tz());

        return match ($period) {
            'week' => $now->copy()->startOfWeek(Carbon::MONDAY),
            'month' => $now->copy()->startOfMonth(),
            default => null,
        };
    }

    /** One row per ranked player: user_id and score. Higher score ranks first, ties go to the older account. */
    private function scores(string $period): Builder
    {
        if ($period === 'all') {
            return DB::table('users')->where('xp', '>', 0)->select('id as user_id', 'xp as score');
        }

        if ($period === 'duels') {
            return DB::table('users')
                ->whereRaw('(duels_won + duels_lost + duels_drawn) > 0')
                ->select('id as user_id', 'duel_rating as score');
        }

        return DB::table('game_sessions')
            ->where('status', 'finished')
            ->where('finished_at', '>=', $this->since($period)->copy()->utc())
            ->groupBy('user_id')
            ->havingRaw('SUM(xp_awarded) > 0')
            ->select('user_id', DB::raw('SUM(xp_awarded) as score'));
    }

    /** @return array<string, mixed> */
    public function board(string $period, ?User $me): array
    {
        $rows = DB::query()->fromSub($this->scores($period), 's')
            ->join('users', 'users.id', '=', 's.user_id')
            ->orderByDesc('s.score')
            ->orderBy('users.id')
            ->limit(self::LIMIT)
            ->get(['users.id', 'users.username', 'users.level', 's.score']);

        $entries = $rows->values()->map(fn ($r, $i) => [
            'rank' => $i + 1,
            'user_id' => (int) $r->id,
            'username' => $r->username,
            'level' => (int) $r->level,
            'score' => (int) $r->score,
        ])->all();

        return [
            'period' => $period,
            'metric' => $period === 'duels' ? 'rating' : 'xp',
            'resets_at' => $this->resetsAt($period),
            'entries' => $entries,
            'me' => $me ? $this->standing($period, $me) : null,
        ];
    }

    /** Where one player stands, or null if they have no score in this period yet. */
    public function standing(string $period, User $user): ?array
    {
        $mine = $this->scores($period)->where($period === 'all' || $period === 'duels' ? 'id' : 'user_id', $user->id)->first();
        if (! $mine) {
            return null;
        }

        $score = (int) $mine->score;
        $ahead = DB::query()->fromSub($this->scores($period), 's')
            ->where(fn ($q) => $q->where('s.score', '>', $score)
                ->orWhere(fn ($q2) => $q2->where('s.score', $score)->where('s.user_id', '<', $user->id)))
            ->count();

        return ['rank' => $ahead + 1, 'score' => $score];
    }

    private function resetsAt(string $period): ?string
    {
        $now = Carbon::now($this->tz());

        return match ($period) {
            'week' => $now->copy()->startOfWeek(Carbon::MONDAY)->addWeek()->toIso8601String(),
            'month' => $now->copy()->startOfMonth()->addMonth()->toIso8601String(),
            default => null,
        };
    }

    // ------------------------------------------------------------------
    // Public profile
    // ------------------------------------------------------------------

    /** What anyone may see about a player. Never email, real name or points balance. */
    public function profile(User $user): array
    {
        $finished = GameSession::where('user_id', $user->id)->where('status', 'finished');

        $totals = (clone $finished)->selectRaw(
            'COUNT(*) as rounds, COALESCE(SUM(correct_count),0) as correct, COALESCE(SUM(wrong_count),0) as wrong, '
            .'COALESCE(MAX(score),0) as best_score, COALESCE(MAX(best_streak),0) as best_combo'
        )->first();

        $answers = (int) $totals->correct + (int) $totals->wrong;

        $favourite = (clone $finished)->whereNull('duel_id')
            ->select('category_id', DB::raw('COUNT(*) as n'))
            ->groupBy('category_id')->orderByDesc('n')->orderBy('category_id')->first();

        $played = (int) $user->duels_won + (int) $user->duels_lost + (int) $user->duels_drawn;

        return [
            'username' => $user->username,
            'level' => (int) $user->level,
            'xp' => (int) $user->xp,
            'joined_at' => $user->created_at?->toDateString(),
            'rank_all_time' => $this->standing('all', $user)['rank'] ?? null,
            'rank_this_week' => $this->standing('week', $user)['rank'] ?? null,
            'rounds_played' => (int) $totals->rounds,
            'answers' => $answers,
            'accuracy' => $answers > 0 ? (int) round(100 * (int) $totals->correct / $answers) : null,
            'best_score' => (int) $totals->best_score,
            'best_combo' => (int) $totals->best_combo,
            'favourite_category' => $favourite ? Category::whereKey($favourite->category_id)->value('name') : null,
            'best_streak_days' => (int) $user->best_streak_days,
            'badges' => app(AchievementService::class)->badgesFor($user),
            'duels' => [
                'rating' => (int) $user->duel_rating,
                'played' => $played,
                'won' => (int) $user->duels_won,
                'lost' => (int) $user->duels_lost,
                'drawn' => (int) $user->duels_drawn,
                'win_rate' => $played > 0 ? (int) round(100 * (int) $user->duels_won / $played) : null,
            ],
        ];
    }
}
