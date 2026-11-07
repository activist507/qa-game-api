<?php

namespace App\Services;

use App\Exceptions\GameException;
use App\Models\DailyQuest;
use App\Models\GameSession;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Daily quests and the play streak.
 *
 * Nothing runs on a schedule: a player's quests for today are created the first
 * time anything asks for them. Progress is added once, when a round ends (see
 * GameEngine::finish and DuelEngine), so answering questions stays as fast as ever.
 */
class QuestService
{
    // ------------------------------------------------------------------
    // The day
    // ------------------------------------------------------------------

    private function tz(): string
    {
        return config('game.quests.timezone');
    }

    private function today(): string
    {
        return Carbon::now($this->tz())->toDateString();
    }

    private function yesterday(): string
    {
        return Carbon::now($this->tz())->subDay()->toDateString();
    }

    // ------------------------------------------------------------------
    // Quests
    // ------------------------------------------------------------------

    /** @return Collection<int, DailyQuest> today's quests, created on first use */
    public function ensureToday(User $user): Collection
    {
        $date = $this->today();

        $existing = DailyQuest::where('user_id', $user->id)->where('quest_date', $date)->orderBy('slot')->get();
        if ($existing->isNotEmpty()) {
            return $existing;
        }

        $pool = config('game.quests.pool');
        $types = array_keys($pool);

        // A stable shuffle: the same player gets the same set all day, a different one tomorrow.
        usort($types, fn ($a, $b) => crc32("{$user->id}|{$date}|{$a}") <=> crc32("{$user->id}|{$date}|{$b}"));

        $rows = [];
        foreach (array_slice($types, 0, (int) config('game.quests.per_day')) as $slot => $type) {
            $rows[] = [
                'user_id' => $user->id,
                'quest_date' => $date,
                'slot' => $slot,
                'type' => $type,
                'target' => $pool[$type]['target'],
                'reward_points' => $pool[$type]['reward'],
                'progress' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        // Two requests may race here; whichever loses simply reads what the winner wrote.
        DailyQuest::insertOrIgnore($rows);

        return DailyQuest::where('user_id', $user->id)->where('quest_date', $date)->orderBy('slot')->get();
    }

    /**
     * Counts a finished round towards today's quests and the streak. The caller saves $user,
     * which is why this takes the model instead of loading its own copy.
     */
    public function recordRound(User $user, GameSession $session, bool $duel = false): void
    {
        $answers = (int) $session->correct_count + (int) $session->wrong_count;
        if ($answers < (int) config('game.quests.min_answers')) {
            return;
        }

        $this->advanceStreak($user);

        $metrics = [
            'answers' => $answers,
            'correct' => (int) $session->correct_count,
            'rounds' => 1,
            'combo' => (int) $session->best_streak,
            'score' => (int) $session->score,
            'duels' => $duel ? 1 : 0,
            'tournaments' => $session->tournament_id ? 1 : 0,
        ];

        foreach ($this->ensureToday($user) as $quest) {
            if ($quest->completed_at) {
                continue;
            }

            $metric = config("game.quests.pool.{$quest->type}.metric");
            $gain = $metrics[$metric] ?? 0;
            if ($gain <= 0) {
                continue;
            }

            $progress = in_array($metric, ['combo', 'score'], true)
                ? max((int) $quest->progress, $gain)
                : (int) $quest->progress + $gain;

            $quest->progress = $progress;
            if ($progress >= $quest->target) {
                $quest->completed_at = now();
            }
            $quest->save();
        }
    }

    /** Pays a finished quest. Claiming the last one of the day also pays the completion bonus. */
    public function claim(User $user, DailyQuest $quest): array
    {
        return DB::transaction(function () use ($user, $quest) {
            $locked = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $quest = DailyQuest::whereKey($quest->id)->lockForUpdate()->firstOrFail();

            if ($quest->quest_date !== $this->today()) {
                throw new GameException('quest_expired', 'That quest has expired. New ones arrive every day.', 409);
            }
            if ($quest->claimed_at) {
                throw new GameException('already_claimed', 'You already claimed this reward.', 409);
            }
            if (! $quest->completed_at) {
                throw new GameException('quest_not_complete', 'Finish the quest first.', 409);
            }

            $quest->forceFill(['claimed_at' => now()])->save();

            $bonus = 0;
            $all = DailyQuest::where('user_id', $user->id)->where('quest_date', $quest->quest_date)->get();
            if ($all->every(fn ($q) => $q->claimed_at !== null)) {
                $bonus = (int) config('game.quests.complete_bonus');
            }

            $locked->increment('points', (int) $quest->reward_points + $bonus);

            $locked->refresh();
            if (app(AchievementService::class)->evaluate($locked)) { // claimed-quest badges
                $locked->save();
            }

            return [
                'reward_points' => (int) $quest->reward_points,
                'bonus_points' => $bonus,
                'points' => (int) $locked->fresh()->points,
            ];
        });
    }

    // ------------------------------------------------------------------
    // Streak
    // ------------------------------------------------------------------

    private function lastActive(User $user): ?string
    {
        return $user->last_active_on ? substr((string) $user->last_active_on, 0, 10) : null;
    }

    private function advanceStreak(User $user): void
    {
        $today = $this->today();
        $last = $this->lastActive($user);

        if ($last === $today) {
            return; // already counted today
        }

        $days = $last === $this->yesterday() ? (int) $user->streak_days + 1 : 1;

        $user->streak_days = $days;
        $user->best_streak_days = max((int) $user->best_streak_days, $days);
        $user->last_active_on = $today;
        $user->points += $this->milestoneBonus($days);
    }

    public function milestoneBonus(int $days): int
    {
        $milestones = config('game.quests.streak_milestones');
        if (isset($milestones[$days])) {
            return (int) $milestones[$days];
        }

        $every = (int) config('game.quests.streak_repeat_every');
        if ($every > 0 && $days > max(array_keys($milestones)) && $days % $every === 0) {
            return (int) config('game.quests.streak_repeat_bonus');
        }

        return 0;
    }

    /** @return array{days: int, bonus: int} */
    private function nextMilestone(int $days): array
    {
        $milestones = config('game.quests.streak_milestones');
        ksort($milestones);

        foreach ($milestones as $at => $bonus) {
            if ($at > $days) {
                return ['days' => (int) $at, 'bonus' => (int) $bonus];
            }
        }

        $every = max(1, (int) config('game.quests.streak_repeat_every'));

        return ['days' => (intdiv($days, $every) + 1) * $every, 'bonus' => (int) config('game.quests.streak_repeat_bonus')];
    }

    // ------------------------------------------------------------------
    // What the player sees
    // ------------------------------------------------------------------

    /** @return array<string, mixed> */
    public function overview(User $user): array
    {
        $quests = $this->ensureToday($user);

        $last = $this->lastActive($user);
        $activeToday = $last === $this->today();
        $alive = $activeToday || $last === $this->yesterday();
        $days = $alive ? (int) $user->streak_days : 0;

        $nowMs = (int) round(now()->getPreciseTimestamp(3));
        $midnight = Carbon::now($this->tz())->addDay()->startOfDay();

        return [
            'date' => $this->today(),
            'resets_in_ms' => max(0, (int) round($midnight->getPreciseTimestamp(3)) - $nowMs),
            'complete_bonus' => (int) config('game.quests.complete_bonus'),
            'quests' => $quests->map(fn (DailyQuest $q) => [
                'id' => $q->id,
                'type' => $q->type,
                'title' => str_replace('{target}', number_format($q->target), config("game.quests.pool.{$q->type}.title", $q->type)),
                'progress' => min((int) $q->progress, (int) $q->target),
                'target' => (int) $q->target,
                'reward_points' => (int) $q->reward_points,
                'completed' => $q->completed_at !== null,
                'claimed' => $q->claimed_at !== null,
            ])->values()->all(),
            'streak' => [
                'days' => $days,
                'best' => (int) $user->best_streak_days,
                'active_today' => $activeToday,
                // Alive but not yet played today: playing a round keeps it.
                'at_risk' => $days > 0 && ! $activeToday,
                'next_milestone' => $this->nextMilestone($days),
            ],
        ];
    }
}
