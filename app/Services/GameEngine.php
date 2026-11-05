<?php

namespace App\Services;

use App\Enums\EndReason;
use App\Enums\SessionStatus;
use App\Exceptions\GameException;
use App\Models\Category;
use App\Models\GameSession;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\SessionAnswer;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * All the rules of a solo Time Bank round. The server is the only source of
 * truth: it picks the questions, owns the clock, checks the answers and works
 * out the score. The client just displays what it is told.
 */
class GameEngine
{
    // ------------------------------------------------------------------
    // Starting and resuming
    // ------------------------------------------------------------------

    public function start(User $user, Category $category): GameSession
    {
        return DB::transaction(function () use ($user, $category) {
            // Serialise concurrent "start" calls from the same player.
            User::whereKey($user->id)->lockForUpdate()->first();

            $active = GameSession::where('user_id', $user->id)
                ->where('status', SessionStatus::Active->value)
                ->lockForUpdate()
                ->first();

            if ($active) {
                if ($this->remainingMs($active) > 0) {
                    throw new GameException(
                        'round_in_progress',
                        'You already have a round in progress.',
                        409,
                        ['session' => $this->state($active)]
                    );
                }

                // Abandoned and out of time: close it out (and pay it) first.
                $this->finish($active, EndReason::TimeUp);
            }

            $session = GameSession::create([
                'user_id' => $user->id,
                'category_id' => $category->id,
                'status' => SessionStatus::Active->value,
                'time_bank_ms' => config('game.initial_bank_ms'),
                'started_at' => now(),
            ]);

            if (! $this->issueNext($session)) {
                // Rolls the whole transaction back, so no empty round is left behind.
                throw new GameException('no_questions', 'This category has no questions yet.', 422);
            }

            return $session;
        });
    }

    /** The player's current round, so a page refresh can pick up where it left off. */
    public function activeFor(User $user): ?GameSession
    {
        return DB::transaction(function () use ($user) {
            $session = GameSession::where('user_id', $user->id)
                ->where('status', SessionStatus::Active->value)
                ->lockForUpdate()
                ->first();

            if ($session && $this->remainingMs($session) <= 0) {
                $this->finish($session, EndReason::TimeUp); // returned as finished so the client can show results
            }

            return $session;
        });
    }

    // ------------------------------------------------------------------
    // Answering
    // ------------------------------------------------------------------

    /**
     * @return array{result: ?array<string, mixed>, session: array<string, mixed>}
     */
    public function answer(GameSession $session, int $questionId, int $optionId): array
    {
        return DB::transaction(function () use ($session, $questionId, $optionId) {
            // Lock the round so two quick submissions cannot both be scored.
            $session = GameSession::whereKey($session->id)->lockForUpdate()->firstOrFail();

            if ($session->status !== SessionStatus::Active) {
                throw new GameException('round_over', 'This round has already ended.', 409);
            }
            if ((int) $session->current_question_id !== $questionId) {
                throw new GameException('stale_question', 'That is not the current question.', 409);
            }
            if (! in_array($optionId, $session->current_option_order ?? [])) {
                throw new GameException('invalid_option', 'That option does not belong to this question.', 422);
            }

            // The server's clock decides how long the player took.
            $elapsed = max(0, $this->nowMs() - (int) $session->question_issued_at_ms);
            $remaining = (int) $session->time_bank_ms - $elapsed;

            if ($remaining < -config('game.grace_ms')) {
                // Time ran out before this answer arrived. It does not count.
                $this->finish($session, EndReason::TimeUp);

                return ['result' => null, 'session' => $this->state($session)];
            }
            $remaining = max(0, $remaining);

            $question = Question::findOrFail($questionId);
            $option = QuestionOption::where('question_id', $question->id)->whereKey($optionId)->firstOrFail();
            $correctOption = QuestionOption::where('question_id', $question->id)->where('is_correct', true)->firstOrFail();
            $correct = (bool) $option->is_correct;
            $difficulty = $question->difficulty->value;

            $multiplier = $this->multiplierFor((int) $session->streak);
            $suddenDeath = false;
            $points = 0;

            if ($correct) {
                $suddenDeath = $remaining <= config('game.sudden_death_ms');
                $points = config("game.points.{$difficulty}") * $multiplier * ($suddenDeath ? 2 : 1);
                $delta = config("game.bonus_ms.{$difficulty}");

                $session->streak++;
                $session->best_streak = max($session->best_streak, $session->streak);
                $session->correct_count++;
                $session->score += $points;
            } else {
                $multiplier = 1;
                $delta = -config('game.penalty_ms');

                $session->streak = 0;
                $session->wrong_count++;
            }

            $newBank = min(config('game.max_bank_ms'), $remaining + $delta);

            SessionAnswer::create([
                'game_session_id' => $session->id,
                'question_id' => $question->id,
                'chosen_option_id' => $option->id,
                'is_correct' => $correct,
                'response_ms' => $elapsed,
                'points_awarded' => $points,
                'multiplier' => $multiplier,
                'time_delta_ms' => $delta,
                'bank_after_ms' => max(0, $newBank),
                'flagged' => $elapsed < config('game.min_human_response_ms'),
            ]);

            $session->time_bank_ms = max(0, $newBank);

            if ($newBank <= 0) {
                $this->finish($session, EndReason::TimeUp);
            } elseif ($session->correct_count + $session->wrong_count >= config('game.max_questions')) {
                $this->finish($session, EndReason::RoundCap);
            } elseif (! $this->issueNext($session)) {
                $this->finish($session, EndReason::PoolExhausted);
            }

            return [
                'result' => [
                    'correct' => $correct,
                    'correct_option_id' => $correctOption->id,
                    'explanation' => $question->explanation,
                    'points_awarded' => $points,
                    'multiplier' => $multiplier,
                    'sudden_death' => $suddenDeath,
                    'time_delta_ms' => $delta,
                ],
                'session' => $this->state($session),
            ];
        });
    }

    public function quit(GameSession $session): GameSession
    {
        return DB::transaction(function () use ($session) {
            $session = GameSession::whereKey($session->id)->lockForUpdate()->firstOrFail();
            $this->finish($session, EndReason::Quit);

            return $session;
        });
    }

    // ------------------------------------------------------------------
    // What the client is allowed to see
    // ------------------------------------------------------------------

    /**
     * The round as the client sees it. Never contains which option is correct.
     *
     * @return array<string, mixed>
     */
    public function state(GameSession $session): array
    {
        $question = null;

        if ($session->status === SessionStatus::Active && $session->current_question_id) {
            $q = Question::findOrFail($session->current_question_id);
            $options = QuestionOption::whereIn('id', $session->current_option_order)->get()->keyBy('id');

            $question = [
                'id' => $q->id,
                'body' => $q->body,
                'difficulty' => $q->difficulty->value,
                'options' => collect($session->current_option_order)
                    ->map(fn ($id) => ['id' => (int) $id, 'body' => $options[$id]->body])
                    ->values()
                    ->all(),
            ];
        }

        $active = $session->status === SessionStatus::Active;

        return [
            'id' => $session->id,
            'status' => $session->status->value,
            'end_reason' => $session->end_reason?->value,
            'category' => Category::whereKey($session->category_id)->value('slug'),
            'score' => (int) $session->score,
            'streak' => (int) $session->streak,
            'best_streak' => (int) $session->best_streak,
            'multiplier' => $this->multiplierFor((int) $session->streak),
            'correct_count' => (int) $session->correct_count,
            'wrong_count' => (int) $session->wrong_count,
            'time_remaining_ms' => $active ? max(0, $this->remainingMs($session)) : 0,
            'question' => $question,
            'xp_awarded' => (int) $session->xp_awarded,
            'points_awarded' => (int) $session->points_awarded,
        ];
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /** Picks the next unseen question, shuffles its options and starts its clock. */
    private function issueNext(GameSession $session): bool
    {
        $asked = SessionAnswer::where('game_session_id', $session->id)->pluck('question_id');

        foreach ($this->difficultyPreference((int) $session->correct_count) as $difficulty) {
            $question = Question::published()
                ->where('category_id', $session->category_id)
                ->where('difficulty', $difficulty)
                ->whereNotIn('id', $asked)
                ->inRandomOrder()
                ->first();

            if (! $question) {
                continue;
            }

            $order = QuestionOption::where('question_id', $question->id)->pluck('id')->map(fn ($id) => (int) $id)->all();
            shuffle($order);

            $session->current_question_id = $question->id;
            $session->current_option_order = $order;
            $session->question_issued_at_ms = $this->nowMs();
            $session->save();

            return true;
        }

        return false;
    }

    /**
     * Difficulties to try, best fit first. The target rises with correct answers;
     * if the category has run out at that level we fall back to the nearest one.
     *
     * @return array<int, int>
     */
    private function difficultyPreference(int $correctCount): array
    {
        $target = match (true) {
            $correctCount >= config('game.hard_from') => 3,
            $correctCount >= config('game.medium_from') => 2,
            default => 1,
        };

        return match ($target) {
            3 => [3, 2, 1],
            2 => [2, 1, 3],
            default => [1, 2, 3],
        };
    }

    /** Closes a round and pays out. Safe to call twice: it only ever pays once. */
    private function finish(GameSession $session, EndReason $reason): void
    {
        if ($session->status === SessionStatus::Finished) {
            return;
        }

        $xp = (int) $session->score;
        $points = intdiv($xp, config('game.points_divisor'));

        $session->status = SessionStatus::Finished;
        $session->end_reason = $reason;
        $session->finished_at = now();
        $session->current_question_id = null;
        $session->current_option_order = null;
        $session->question_issued_at_ms = null;
        $session->xp_awarded = $xp;
        $session->points_awarded = $points;
        $session->save();

        $user = User::whereKey($session->user_id)->lockForUpdate()->firstOrFail();
        $user->xp += $xp;
        $user->points += $points;
        $user->level = $this->levelFor($user->xp);
        $user->save();
    }

    /** Level n needs 100 * (n-1)^2 XP: 0, 100, 400, 900, 1600... */
    private function levelFor(int $xp): int
    {
        return 1 + (int) floor(sqrt($xp / 100));
    }

    private function multiplierFor(int $streak): int
    {
        return min(config('game.max_multiplier'), 1 + intdiv($streak, config('game.combo_step')));
    }

    private function remainingMs(GameSession $session): int
    {
        return (int) $session->time_bank_ms - ($this->nowMs() - (int) $session->question_issued_at_ms);
    }

    private function nowMs(): int
    {
        return (int) round(now()->getPreciseTimestamp(3));
    }
}
