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
    public function __construct(private readonly QuestionBank $bank)
    {
    }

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
                'asked_question_ids' => [],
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
     * Scores one answer. `$arrivedMs` is when the answer reached the server (now, if not given):
     * the time the player took is measured up to then, and when questions are sent in advance the
     * next question's clock starts then too, because the player already has it on screen.
     *
     * One attempt only. An answer that overtook the one before it throws `out_of_order`; callers
     * wrap this in inTurn() so it waits for its turn instead.
     *
     * @return array{result: ?array<string, mixed>, session: array<string, mixed>}
     */
    public function answer(GameSession $session, int $questionId, int $optionId, ?int $arrivedMs = null): array
    {
        $arrivedMs ??= $this->nowMs();

        return DB::transaction(function () use ($session, $questionId, $optionId, $arrivedMs) {
            // Lock the round so two quick submissions cannot both be scored.
            $session = GameSession::whereKey($session->id)->lockForUpdate()->firstOrFail();

            if ($session->status !== SessionStatus::Active) {
                throw new GameException('round_over', 'This round has already ended.', 409);
            }
            if ((int) $session->current_question_id !== $questionId) {
                // The question after the current one: its answer got here before the current one's.
                if ($session->next_question_id && (int) $session->next_question_id === $questionId) {
                    throw new GameException('out_of_order', 'The answer before this one has not arrived yet.', 409);
                }
                throw new GameException('stale_question', 'That is not the current question.', 409);
            }
            if (! in_array($optionId, $session->current_option_order ?? [])) {
                throw new GameException('invalid_option', 'That option does not belong to this question.', 422);
            }

            if ($session->duel_id && $this->nowMs() < $this->duelInfo((int) $session->duel_id)['starts_at_ms']) {
                throw new GameException('not_started', 'The duel has not started yet.', 409);
            }

            // The server's clock decides how long the player took: up to when the answer arrived.
            $elapsed = max(0, $arrivedMs - (int) $session->question_issued_at_ms);
            $remaining = $this->remainingMs($session, $arrivedMs); // also honours a duel's hard deadline

            if ($remaining < -config('game.grace_ms')) {
                // Time ran out before this answer arrived. It does not count.
                $this->finish($session, EndReason::TimeUp);

                return ['result' => null, 'session' => $this->state($session)];
            }
            $remaining = max(0, $remaining);

            // From the cache: no database round trip for the question or its options.
            [$question, $options] = $this->bank->get($questionId)
                ?? throw new GameException('broken_question', 'This question no longer exists.', 500);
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

            $session->asked_question_ids = array_values(array_unique([...$this->askedIds($session), $question->id]));
            $session->time_bank_ms = max(0, $newBank);

            if ($newBank <= 0) {
                $this->finish($session, EndReason::TimeUp);
            } elseif ($session->correct_count + $session->wrong_count >= config('game.max_questions')) {
                $this->finish($session, EndReason::RoundCap);
            } elseif (! $this->issueNext($session, $arrivedMs)) {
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

    /**
     * Runs an answer attempt, and if it overtook the answer before it (a fast player's answers can
     * reach the server in either order), tries again until that one has been scored. Gives up with
     * the `out_of_order` error after `game.out_of_order_wait_ms`, for example when the earlier
     * answer never arrives. Keep the whole transaction inside `$attempt`, so no lock is held while
     * waiting.
     *
     * @template T
     *
     * @param  callable(): T  $attempt
     * @return T
     */
    public function inTurn(callable $attempt): mixed
    {
        $giveUpAt = hrtime(true) + (int) config('game.out_of_order_wait_ms', 2000) * 1_000_000;

        while (true) {
            try {
                return $attempt();
            } catch (GameException $e) {
                if ($e->errorCode !== 'out_of_order' || hrtime(true) >= $giveUpAt) {
                    throw $e;
                }
                usleep(30_000);
            }
        }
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
     * The round as the client sees it. Never contains which option is correct (only, when instant
     * feedback is on, a hash the browser can check a pick against).
     *
     * @return array<string, mixed>
     */
    public function state(GameSession $session): array
    {
        $question = null;
        $next = null;

        // In a duel the question stays hidden until the shared countdown ends.
        $startsIn = $session->duel_id
            ? max(0, $this->duelInfo((int) $session->duel_id)['starts_at_ms'] - $this->nowMs())
            : null;

        $active = $session->status === SessionStatus::Active;

        if ($active && $session->current_question_id && ! $startsIn) {
            $question = $this->present($session, (int) $session->current_question_id, $session->current_option_order ?? []);

            if ($session->next_question_id && $this->prefetchFor($session)) {
                $next = $this->present($session, (int) $session->next_question_id, $session->next_option_order ?? []);
            }
        }

        return [
            'id' => $session->id,
            'status' => $session->status->value,
            'end_reason' => $session->end_reason?->value,
            'category' => $this->cache()->remember('category-slug:'.$session->category_id, 3600, fn () => Category::whereKey($session->category_id)->value('slug')),
            'score' => (int) $session->score,
            'streak' => (int) $session->streak,
            'best_streak' => (int) $session->best_streak,
            'multiplier' => $this->multiplierFor((int) $session->streak),
            'correct_count' => (int) $session->correct_count,
            'wrong_count' => (int) $session->wrong_count,
            'time_remaining_ms' => $active ? max(0, $this->remainingMs($session)) : 0,
            // How long the current question has been on the clock. With time_remaining_ms this gives
            // the bank when its clock started, so a browser that showed it early can count from there.
            'question_elapsed_ms' => $active && $session->question_issued_at_ms ? max(0, $this->nowMs() - (int) $session->question_issued_at_ms) : 0,
            'question' => $question,
            // The question after this one, for showing the moment an answer is tapped. Null when
            // config('game.prefetch') keeps it back, or there is none.
            'next_question' => $next,
            'xp_awarded' => (int) $session->xp_awarded,
            'points_awarded' => (int) $session->points_awarded,
            // The scoring rules, so the browser can show the result of a tap before the server confirms it.
            'rules' => $this->rules(),
        ] + ($session->duel_id ? ['duel_id' => (int) $session->duel_id, 'starts_in_ms' => $startsIn] : [])
          + ($session->tournament_id ? ['tournament_id' => (int) $session->tournament_id] : [])
          // On the results screen, a prize-room round links back to its room instead of a tournament page.
          + ($session->tournament_id && ! $active ? ['room_id' => Room::where('tournament_id', $session->tournament_id)->value('id')] : []);
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /**
     * One question as the player sees it: options in their shuffled order, no correct flag.
     *
     * @param  array<int, int|string>  $order
     * @return array<string, mixed>|null
     */
    private function present(GameSession $session, int $questionId, array $order): ?array
    {
        $found = $this->bank->get($questionId);
        if (! $found) {
            return null;
        }
        [$q, $loaded] = $found;
        $options = $loaded->keyBy('id');

        return [
            'id' => $q->id,
            'body' => $q->body,
            'difficulty' => $q->difficulty->value,
            'options' => collect($order)
                ->filter(fn ($id) => isset($options[(int) $id]))
                ->map(fn ($id) => ['id' => (int) $id, 'body' => $options[(int) $id]->body])
                ->values()
                ->all(),
        ] + $this->answerKey($session, $q, $loaded);
    }

    /** @return array<string, mixed> */
    private function rules(): array
    {
        return [
            'max_bank_ms' => (int) config('game.max_bank_ms'),
            'bonus_ms' => array_map('intval', config('game.bonus_ms')),
            'penalty_ms' => (int) config('game.penalty_ms'),
            'points' => array_map('intval', config('game.points')),
            'combo_step' => (int) config('game.combo_step'),
            'max_multiplier' => (int) config('game.max_multiplier'),
            'sudden_death_ms' => (int) config('game.sudden_death_ms'),
        ];
    }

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
        return $this->allowedFor($session, config('game.instant_feedback', 'all'));
    }

    /** Whether the next question is sent in advance in this round. */
    private function prefetchFor(GameSession $session): bool
    {
        return $this->allowedFor($session, config('game.prefetch', 'all'));
    }

    /** Reads an 'all' / 'free' / 'off' setting for this round. */
    private function allowedFor(GameSession $session, mixed $setting): bool
    {
        return match ($setting) {
            'off', false => false,
            'free' => ! $this->hasStake($session),
            default => true,
        };
    }

    /** @var array<int, bool> */
    private array $stakes = [];

    /** True when coins ride on this round: a staked duel, prize room or staked tournament. */
    private function hasStake(GameSession $session): bool
    {
        return $this->stakes[(int) $session->id] ??= (function () use ($session) {
            if ($session->duel_id) {
                return $this->duelInfo((int) $session->duel_id)['stake'] > 0;
            }
            if ($session->tournament_id) {
                return (int) Tournament::whereKey($session->tournament_id)->value('stake') > 0
                    || (int) Room::where('tournament_id', $session->tournament_id)->value('stake') > 0;
            }

            return false;
        })();
    }

    /**
     * Moves the round on to its next question: the one already sent ahead when there is one, or a
     * fresh pick. When questions are sent ahead, it also picks the one after, and the new question's
     * clock starts at `$startMs` (when the answer arrived: the player already has it on screen).
     * Otherwise its clock starts now, as the reply leaves.
     */
    public function issueNext(GameSession $session, ?int $startMs = null): bool
    {
        $prefetch = $this->prefetchFor($session);
        $list = $this->fixedList($session);
        $index = (int) $session->correct_count + (int) $session->wrong_count;

        // The current question: the Nth of a fixed list, or for solo rounds the one sent ahead.
        $currentId = null;
        $order = null;
        if ($list !== null) {
            $currentId = $list[$index] ?? null;
            if ($currentId !== null && (int) $session->next_question_id === (int) $currentId) {
                $order = $session->next_option_order; // keep the order the player already saw
            }
        } elseif ($session->next_question_id && $this->bank->get((int) $session->next_question_id)) {
            $currentId = (int) $session->next_question_id;
            $order = $session->next_option_order;
        }

        $asked = $list === null ? $this->askedIds($session) : [];
        if ($currentId === null && $list === null) {
            $currentId = $this->pickSolo($session, $asked);
        }
        if ($currentId === null || ! $this->bank->get((int) $currentId)) {
            return false;
        }
        $order ??= $this->shuffledOptions((int) $currentId);

        // The question after it, to send ahead.
        $nextId = null;
        if ($prefetch) {
            $nextId = $list !== null
                ? ($list[$index + 1] ?? null)
                // Shown after the current question is answered. Its difficulty assumes that answer is
                // right, which keeps the ramp on schedule; a miss right at a step just brings it one
                // question early.
                : $this->pickSolo($session, [...$asked, (int) $currentId], (int) $session->correct_count + 1);
        }

        $session->current_question_id = (int) $currentId;
        $session->current_option_order = $order;
        $session->next_question_id = $nextId !== null ? (int) $nextId : null;
        $session->next_option_order = $nextId !== null ? $this->shuffledOptions((int) $nextId) : null;

        $issuedAt = $prefetch && $startMs !== null ? $startMs : $this->nowMs();
        if ($session->duel_id) {
            // The first question's clock starts when the countdown ends, not when it was issued.
            $issuedAt = max($issuedAt, $this->duelInfo((int) $session->duel_id)['starts_at_ms']);
        }
        $session->question_issued_at_ms = $issuedAt;
        $session->save();

        return true;
    }

    /** A random unused question for a solo round, at the difficulty its progress calls for. */
    private function pickSolo(GameSession $session, array $exclude, ?int $correctCount = null): ?int
    {
        $exclude = array_map('intval', $exclude);

        foreach ($this->difficultyPreference($correctCount ?? (int) $session->correct_count) as $difficulty) {
            $ids = array_values(array_diff($this->bank->publishedIds((int) $session->category_id, $difficulty), $exclude));

            while ($ids) {
                $i = array_rand($ids);
                if ($this->bank->get($ids[$i])) {
                    return $ids[$i];
                }
                array_splice($ids, $i, 1); // deleted since the list was cached
            }
        }

        return null;
    }

    /** @return array<int, int> option ids of a question in a fresh random order */
    private function shuffledOptions(int $questionId): array
    {
        $order = $this->bank->get($questionId)[1]->pluck('id')->map(fn ($id) => (int) $id)->all();
        shuffle($order); // each player sees their own option order

        return $order;
    }

    /**
     * The question list everyone shares in a duel or tournament (the Nth answer unlocks the Nth
     * question), or null for a solo round.
     *
     * @return array<int, int>|null
     */
    private function fixedList(GameSession $session): ?array
    {
        if ($session->duel_id) {
            return $this->duelInfo((int) $session->duel_id)['ids'];
        }
        if ($session->tournament_id) {
            return $this->tournamentIds[(int) $session->tournament_id] ??= array_map('intval', Tournament::findOrFail($session->tournament_id)->question_ids ?? []);
        }

        return null;
    }

    /** @var array<int, array<int, int>> */
    private array $tournamentIds = [];

    /** @var array<int, array{ids: array<int, int>, starts_at_ms: int, stake: int}> */
    private array $duels = [];

    /**
     * A duel's fixed details, read once per request. They never change after the duel is made.
     *
     * @return array{ids: array<int, int>, starts_at_ms: int, stake: int}
     */
    private function duelInfo(int $duelId): array
    {
        return $this->duels[$duelId] ??= (function () use ($duelId) {
            $duel = Duel::findOrFail($duelId);

            return [
                'ids' => array_map('intval', $duel->question_ids ?? []),
                'starts_at_ms' => (int) $duel->starts_at_ms,
                'stake' => (int) $duel->stake,
            ];
        })();
    }

    /** @return array<int, int> questions already answered in this round */
    private function askedIds(GameSession $session): array
    {
        // Rounds started before asked_question_ids existed have no list: read the answers instead.
        return $session->asked_question_ids
            ?? SessionAnswer::where('game_session_id', $session->id)->pluck('question_id')->map(fn ($id) => (int) $id)->all();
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

    private function cache(): \Illuminate\Contracts\Cache\Repository
    {
        return Cache::store(config('game.cache_store'));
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
        $session->next_question_id = null;
        $session->next_option_order = null;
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

    /** Milliseconds left on the player's clock (now, or at `$at`). Before a duel starts this is the full bank. */
    public function remainingMs(GameSession $session, ?int $at = null): int
    {
        $now = $at ?? $this->nowMs();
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
