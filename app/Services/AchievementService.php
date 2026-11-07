<?php

namespace App\Services;

use App\Models\DailyQuest;
use App\Models\User;
use App\Models\UserAchievement;
use Illuminate\Support\Facades\DB;

/**
 * Badges. Nothing is counted separately: each badge compares a number the game already
 * keeps (rounds, answers, level, streak...) with its target in config('game.achievements'),
 * so a new badge needs a config line and no migration.
 */
class AchievementService
{
    /**
     * Unlocks every badge the player has now earned and adds the reward points to $user.
     * The caller saves $user, as with QuestService::recordRound.
     *
     * @return list<string> keys unlocked just now
     */
    public function evaluate(User $user): array
    {
        $defs = config('game.achievements');
        $have = UserAchievement::where('user_id', $user->id)->pluck('key')->all();
        $locked = array_diff_key($defs, array_flip($have));
        if (! $locked) {
            return [];
        }

        $metrics = $this->metrics($user, array_unique(array_column($locked, 'metric')));

        $unlocked = [];
        foreach ($locked as $key => $def) {
            if (($metrics[$def['metric']] ?? 0) < $def['target']) {
                continue;
            }
            // insertOrIgnore: if two requests race, only the one that inserts pays the reward.
            $now = now();
            $new = UserAchievement::insertOrIgnore([
                'user_id' => $user->id, 'key' => $key, 'unlocked_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
            if ($new) {
                $user->points += (int) $def['reward'];
                $unlocked[] = $key;
            }
        }

        return $unlocked;
    }

    /**
     * @param  list<string>  $needed
     * @return array<string, int>
     */
    private function metrics(User $user, array $needed): array
    {
        $m = [
            'level' => (int) $user->level,
            'streak' => (int) $user->best_streak_days,
            'duels_won' => (int) $user->duels_won,
        ];

        if (array_intersect($needed, ['rounds', 'correct', 'best_score', 'best_combo', 'tournaments'])) {
            $min = (int) config('game.quests.min_answers');
            $row = DB::table('game_sessions')->where('user_id', $user->id)->where('status', 'finished')
                ->selectRaw('COALESCE(SUM(CASE WHEN (correct_count + wrong_count) >= ? THEN 1 ELSE 0 END),0) as rounds', [$min])
                ->selectRaw('COALESCE(SUM(correct_count),0) as correct')
                ->selectRaw('COALESCE(MAX(score),0) as best_score')
                ->selectRaw('COALESCE(MAX(best_streak),0) as best_combo')
                ->selectRaw('COUNT(tournament_id) as tournaments')
                ->first();
            foreach (['rounds', 'correct', 'best_score', 'best_combo', 'tournaments'] as $k) {
                $m[$k] = (int) $row->{$k};
            }
        }

        if (in_array('quests', $needed, true)) {
            $m['quests'] = DailyQuest::where('user_id', $user->id)->whereNotNull('claimed_at')->count();
        }

        return $m;
    }

    /**
     * Every badge with the player's progress, for the badges page.
     *
     * @return array<string, mixed>
     */
    public function overview(User $user): array
    {
        $defs = config('game.achievements');
        $rows = UserAchievement::where('user_id', $user->id)->get()->keyBy('key');
        $metrics = $this->metrics($user, array_unique(array_column($defs, 'metric')));

        $items = [];
        foreach ($defs as $key => $def) {
            $row = $rows->get($key);
            $items[] = [
                'key' => $key,
                'title' => $def['title'],
                'description' => $def['description'],
                'icon' => $def['icon'],
                'reward_points' => (int) $def['reward'],
                'target' => (int) $def['target'],
                'progress' => min((int) $def['target'], (int) ($metrics[$def['metric']] ?? 0)),
                'unlocked' => $row !== null,
                'unlocked_at' => $row?->unlocked_at?->toIso8601String(),
                'is_new' => $row !== null && $row->seen_at === null,
            ];
        }

        return [
            'unlocked' => $rows->count(),
            'total' => count($defs),
            'items' => $items,
        ];
    }

    /** The player has been shown their new badges. */
    public function markSeen(User $user): void
    {
        UserAchievement::where('user_id', $user->id)->whereNull('seen_at')->update(['seen_at' => now()]);
    }

    /**
     * Badges a player holds, newest first, for the public profile.
     *
     * @return array{unlocked: int, total: int, items: list<array<string, string>>}
     */
    public function badgesFor(User $user): array
    {
        $defs = config('game.achievements');
        $items = UserAchievement::where('user_id', $user->id)->orderByDesc('unlocked_at')->orderByDesc('id')->get()
            ->filter(fn ($r) => isset($defs[$r->key]))
            ->map(fn ($r) => ['key' => $r->key, 'title' => $defs[$r->key]['title'], 'icon' => $defs[$r->key]['icon']])
            ->values()->all();

        return ['unlocked' => count($items), 'total' => count($defs), 'items' => $items];
    }
}
