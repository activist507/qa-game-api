<?php

namespace App\Services;

use App\Enums\EndReason;
use App\Enums\SessionStatus;
use App\Exceptions\GameException;
use App\Models\Category;
use App\Models\Duel;
use App\Models\GameSession;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Room;
use App\Models\SessionAnswer;
use App\Models\Tournament;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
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

    public function start(User $user, Category $category, ?Tournament $tournament = null): GameSession
    {
        // Checked before any locks are taken: duel code locks the duel and then the user.
        if (app(DuelEngine::class)->activeDuelFor($user)) {
            throw new GameException('duel_in_progress', 'Finish your duel before starting a solo round.', 409);
        }

        return DB::transaction(function () use ($user, $category, $tournament) {
            // Serialise concurrent "start" calls from the same player.
            User::whereKey($user->id)->lockForUpdate()->first();

            $active = GameSession::where('user_id', $user->id)
                ->whereNull('duel_id')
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

            if ($tournament) {
                // Uses up one of the player's attempts; throws if there are none left.
                app(TournamentService::class)->claimAttempt($user, $tournament);
            }

            $session = GameSession::create([
                'user_id' => $user->id,
                'category_id' => $category->id,
                'status' => SessionStatus::Active->value,
                'time_bank_ms' => config('game.initial_bank_ms'),
                'started_at' => now(),
                // A tournament round can never outlast the tournament.
                'tournament_id' => $tournament?->id,
                'deadline_ms' => $tournament ? (int) round($tournament->ends_at->getPreciseTimestamp(3)) : null,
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
                ->whereNull('duel_id')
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

            if ($session->duel_id && $this->nowMs() < (int) Duel::whereKey($session->duel_id)->value('starts_at_ms')) {
                throw new GameException('not_started', 'The duel has not started yet.', 409);
            }

            // The server's clock decides how long the player took.
            $elapsed = max(0, $this->nowMs() - (int) $session->question_issued_at_ms);
            $remaining = $this->remainingMs($session); // also honours a duel's hard deadline

            if ($remaining < -config('game.grace_ms')) {
                // Time ran out before this answer arrived. It does not count.
                $this->finish($session, EndReason::TimeUp);

                return ['result' => null, 'session' => $this->state($session)];
            }
            $remaining = max(0, $remaining);

            // Two queries (the question and all its options) instead of one per lookup:
            // every query is a round trip to the database, and that is where the time goes.
            $question = Question::findOrFail($questionId);
            $options = QuestionOption::where('question_id', $question->id)->get();
            $option = $options->firstWhere('id', $optionId)
                ?? throw new GameException('invalid_option', 'That option does not belong to this question.', 422);
            $correctOption = $options->firstWhere('is_correct', true)
                ?? throw new GameException('broken_question', 'This question has no correct answer.', 500);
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

        // In a duel the question stays hidden until the shared countdown ends.
        $startsIn = $session->duel_id
            ? max(0, (int) Duel::whereKey($session->duel_id)->value('starts_at_ms') - $this->nowMs())
            : null;

        if ($session->status === SessionStatus::Active && $session->current_question_id && ! $startsIn) {
            // Right after an answer the next question is already in hand: reuse it.
            if (isset($this->issued[$session]) && (int) $this->issued[$session][0]->id === (int) $session->current_question_id) {
                [$q, $loaded] = $this->issued[$session];
                $options = $loaded->keyBy('id');
            } else {
                $q = Question::findOrFail($session->current_question_id);
                $options = QuestionOption::whereIn('id', $session->current_option_order)->get()->keyBy('id');
            }

            $question = [
                'id' => $q->id,
                'body' => $q->body,
                'difficulty' => $q->difficulty->value,
                'options' => collect($session->current_option_order)
                    ->map(fn ($id) => ['id' => (int) $id, 'body' => $options[$id]->body])
                    ->values()
                    ->all(),
            ] + $this->answerKey($session, $q, $options);
        }

        $active = $session->status === SessionStatus::Active;

        return [
            'id' => $session->id,
            'status' => $session->status->value,
            'end_reason' => $session->end_reason?->value,
            'category' => Cache::remember('category-slug:'.$session->category_id, 3600, fn () => Category::whereKey($session->category_id)->value('slug')),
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
        ] + ($session->duel_id ? ['duel_id' => (int) $session->duel_id, 'starts_in_ms' => $startsIn] : [])
          + ($session->tournament_id ? ['tournament_id' => (int) $session->tournament_id] : [])
          // On the results screen, a prize-room round links back to its room instead of a tournament page.
          + ($session->tournament_id && ! $active ? ['room_id' => Room::where('tournament_id', $session->tournament_id)->value('id')] : []);
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /**
     * Lets the browser mark a pick right or wrong the moment it is tapped, without waiting for
     * the network. It gets a salt and a hash of "salt:question:correct option", hashes each option
     * the same way and compares. The server still checks and scores every answer as before.
     *
     * A player who reads the hash and hashes the options themselves could find the answer
     * before picking. INSTANT_FEEDBACK=free keeps the hash out of games with coins at stake,
     * and INSTANT_FEEDBACK=off turns it off everywhere.
     *
     * @param  \Illuminate\Support\Collection<int|string, QuestionOption>  $options
     * @return array{answer_salt?: string, answer_key?: string}
     */
    private function answerKey(GameSession $session, Question $question, $options): array
    {
        if (! $this->instantFeedbackFor($session)) {
            return [];
        }

        $correct = collect($options)->first(fn ($o) => (bool) $o->is_correct);
        if (! $correct) {
            return [];
        }

        // Different for every round and question, and unguessable without the app key.
        $salt = substr(hash_hmac('sha256', $session->id.':'.$question->id, (string) config('app.key')), 0, 16);

        return [
            'answer_salt' => $salt,
            'answer_key' => hash('sha256', $salt.':'.$question->id.':'.$correct->id),
        ];
    }

    private function instantFeedbackFor(GameSession $session): bool
    {
        return match (config('game.instant_feedback', 'all')) {
            'off' => false,
            'free' => ! $this->hasStake($session),
            default => true,
        };
    }

    /** True when coins ride on this round: a staked duel, prize room or staked tournament. */
    private function hasStake(GameSession $session): bool
    {
        if ($session->duel_id) {
            return (int) Duel::whereKey($session->duel_id)->value('stake') > 0;
        }
        if ($session->tournament_id) {
            return (int) Tournament::whereKey($session->tournament_id)->value('stake') > 0
                || (int) Room::where('tournament_id', $session->tournament_id)->value('stake') > 0;
        }

        return false;
    }

    /** Picks the next unseen question, shuffles its options and starts its clock. */
    public function issueNext(GameSession $session): bool
    {
        if ($session->duel_id) {
            return $this->issueNextInDuel($session);
        }
        if ($session->tournament_id) {
            return $this->issueNextInTournament($session);
        }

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

            $options = QuestionOption::where('question_id', $question->id)->get();
            $this->setIssued($session, $question, $options);

            $order = $options->pluck('id')->map(fn ($id) => (int) $id)->all();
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
     * Remembers the question just issued, with its options, on the session object (not in the
     * database), so building the response does not fetch the same rows a second time.
     *
     * @param  \Illuminate\Support\Collection<int, QuestionOption>  $options
     */
    private function setIssued(GameSession $session, Question $question, $options): void
    {
        $this->issued ??= new \WeakMap();
        $this->issued[$session] = [$question, $options];
    }

    /** @var \WeakMap<GameSession, array{0: Question, 1: \Illuminate\Support\Collection}>|null */
    private ?\WeakMap $issued = null;

    /** In a tournament everyone gets the same list: the Nth answer unlocks the Nth question. */
    private function issueNextInTournament(GameSession $session): bool
    {
        $ids = Tournament::findOrFail($session->tournament_id)->question_ids;
        $index = (int) $session->correct_count + (int) $session->wrong_count;

        if (! isset($ids[$index])) {
            return false;
        }

        $options = QuestionOption::where('question_id', $ids[$index])->get();
        $this->setIssued($session, Question::findOrFail($ids[$index]), $options);
        $order = $options->pluck('id')->map(fn ($id) => (int) $id)->all();
        shuffle($order);

        $session->current_question_id = $ids[$index];
        $session->current_option_order = $order;
        $session->question_issued_at_ms = $this->nowMs();
        $session->save();

        return true;
    }

    /** In a duel the questions are fixed: the Nth answer unlocks the Nth question of the shared list. */
    private function issueNextInDuel(GameSession $session): bool
    {
        $duel = Duel::findOrFail($session->duel_id);
        $ids = $duel->question_ids;
        $index = (int) $session->correct_count + (int) $session->wrong_count;

        if (! isset($ids[$index])) {
            return false;
        }

        $options = QuestionOption::where('question_id', $ids[$index])->get();
        $this->setIssued($session, Question::findOrFail($ids[$index]), $options);
        $order = $options->pluck('id')->map(fn ($id) => (int) $id)->all();
        shuffle($order); // each player sees their own option order

        $session->current_question_id = $ids[$index];
        $session->current_option_order = $order;
        // The first question's clock starts when the countdown ends, not when it was issued.
        $session->question_issued_at_ms = max($this->nowMs(), (int) $duel->starts_at_ms);
        $session->save();

        return true;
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
    public function finish(GameSession $session, EndReason $reason): void
    {
        if ($session->status === SessionStatus::Finished) {
            return;
        }

        // A duel pays out once, when both players are done and the result is known.
        $inDuel = $session->duel_id !== null;
        $xp = $inDuel ? 0 : (int) $session->score;
        // Tournament rounds earn XP; points come from the prize pool, so they cannot be farmed by replaying.
        $points = $session->tournament_id ? 0 : intdiv($xp, config('game.points_divisor'));

        $session->status = SessionStatus::Finished;
        $session->end_reason = $reason;
        $session->finished_at = now();
        $session->current_question_id = null;
        $session->current_option_order = null;
        $session->question_issued_at_ms = null;
        $session->xp_awarded = $xp;
        $session->points_awarded = $points;
        $session->save();

        if ($inDuel) {
            app(DuelEngine::class)->settleIfComplete((int) $session->duel_id);

            return;
        }

        $user = User::whereKey($session->user_id)->lockForUpdate()->firstOrFail();
        $user->xp += $xp;
        $user->points += $points;
        $user->level = $this->levelFor($user->xp);
        app(QuestService::class)->recordRound($user, $session); // quests and streak; may add milestone points
        app(AchievementService::class)->evaluate($user); // may add reward points
        $user->save();

        if ($session->tournament_id) {
            app(TournamentService::class)->recordAttempt($session);
        }
    }

    /** Level n needs 100 * (n-1)^2 XP: 0, 100, 400, 900, 1600... */
    public function levelFor(int $xp): int
    {
        return 1 + (int) floor(sqrt($xp / 100));
    }

    private function multiplierFor(int $streak): int
    {
        return min(config('game.max_multiplier'), 1 + intdiv($streak, config('game.combo_step')));
    }

    /** Milliseconds left on the player's clock. Before a duel starts this is the full bank. */
    public function remainingMs(GameSession $session): int
    {
        $now = $this->nowMs();
        $remaining = (int) $session->time_bank_ms - max(0, $now - (int) $session->question_issued_at_ms);

        if ($session->deadline_ms) {
            $remaining = min($remaining, (int) $session->deadline_ms - $now);
        }

        return $remaining;
    }

    /** Ends a run whose clock has run out. Used when a duel is polled and nobody has answered for a while. */
    public function expireIfOutOfTime(GameSession $session): void
    {
        if ($session->status === SessionStatus::Active && $this->remainingMs($session) <= 0) {
            $this->finish($session, EndReason::TimeUp);
        }
    }

    public function nowMs(): int
    {
        return (int) round(now()->getPreciseTimestamp(3));
    }
}
