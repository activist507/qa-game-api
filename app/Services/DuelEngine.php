<?php

namespace App\Services;

use App\Enums\DuelStatus;
use App\Enums\EndReason;
use App\Enums\SessionStatus;
use App\Events\DuelUpdated;
use App\Exceptions\GameException;
use App\Models\Category;
use App\Models\Duel;
use App\Models\DuelPlayer;
use App\Models\DuelQueueEntry;
use App\Models\GameSession;
use App\Models\Question;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * 1v1 duels. Two players get the same questions in the same order and each
 * plays their own Time Bank (rules live in GameEngine). When both are done the
 * higher score wins, ratings move, and rewards are paid once.
 *
 * Locking rule: every change to a duel takes the duel's row lock FIRST. That
 * serialises the two players, so "both finished" is always seen by exactly one
 * of them and settlement can never run twice or deadlock.
 */
class DuelEngine
{
    public function __construct(private readonly GameEngine $games)
    {
    }

    // ------------------------------------------------------------------
    // Matchmaking
    // ------------------------------------------------------------------

    /**
     * Join the queue for a category. Matches straight away if someone suitable is waiting.
     *
     * @return array{duel: ?Duel, entry: ?DuelQueueEntry}
     */
    public function join(User $user, Category $category, int $stake = 0): array
    {
        $this->releaseStale();

        if ($this->activeDuelFor($user)) {
            throw new GameException('duel_in_progress', 'You are already in a duel.', 409);
        }

        $solo = GameSession::where('user_id', $user->id)->whereNull('duel_id')
            ->where('status', SessionStatus::Active->value)->first();
        if ($solo && $this->games->remainingMs($solo) > 0) {
            throw new GameException('round_in_progress', 'Finish your solo round first.', 409);
        }

        $live = Question::published()->where('category_id', $category->id)->count();
        if ($live < config('game.duel.min_questions')) {
            throw new GameException('not_enough_questions', 'This category does not have enough questions for a duel yet.', 422);
        }

        $rating = (int) User::whereKey($user->id)->value('duel_rating');

        DB::transaction(function () use ($user, $category, $stake, $rating) {
            // Joining again replaces the old entry, so give back whatever it was holding first.
            $old = DuelQueueEntry::where('user_id', $user->id)->lockForUpdate()->first();
            if ($old) {
                $this->refundEntry($old);
            }

            // The stake is reserved while searching. Cancelling the search returns all of it. Nothing is charged
            // until the duel is played; the house fee is taken when it ends.
            app(Ledger::class)->debit($user->id, $stake, 'stake', 'duel', null, 'Duel queue');

            DuelQueueEntry::create([
                'user_id' => $user->id,
                'category_id' => $category->id,
                'stake' => $stake,
                'rating' => $rating,
                'queued_at' => now(),
                'last_seen_at' => now(),
            ]);
        });

        return $this->snapshotFor($user);
    }

    /** The player's current situation, and a fresh attempt at matching if they are still waiting. */
    public function snapshotFor(User $user): array
    {
        $duel = $this->activeDuelFor($user);
        if ($duel) {
            return ['duel' => $duel, 'entry' => null];
        }

        $entry = DuelQueueEntry::where('user_id', $user->id)->first();
        if (! $entry) {
            return ['duel' => null, 'entry' => null];
        }

        $entry->forceFill(['last_seen_at' => now()])->save();

        $duel = $this->tryMatch($user);

        return $duel
            ? ['duel' => $duel, 'entry' => null]
            : ['duel' => null, 'entry' => DuelQueueEntry::where('user_id', $user->id)->first()];
    }

    public function leaveQueue(User $user): void
    {
        DB::transaction(function () use ($user) {
            $entry = DuelQueueEntry::where('user_id', $user->id)->lockForUpdate()->first();
            if ($entry) {
                $this->refundEntry($entry);
            }
        });
    }

    /** Drops everyone who stopped polling and gives their held stakes back. Safe to call any time. */
    public function releaseStale(): void
    {
        $cutoff = now()->subSeconds((int) config('game.duel.stale_after_seconds'));

        DuelQueueEntry::where('last_seen_at', '<', $cutoff)->where('stake', '>', 0)->orderBy('id')->pluck('id')->each(function ($id) {
            DB::transaction(function () use ($id) {
                $entry = DuelQueueEntry::whereKey($id)->lockForUpdate()->first();
                if ($entry && $entry->last_seen_at < now()->subSeconds((int) config('game.duel.stale_after_seconds'))) {
                    $this->refundEntry($entry);
                }
            });
        });
    }

    /** Deletes a queue entry and returns the stake it was holding. Call inside a transaction. */
    private function refundEntry(DuelQueueEntry $entry): void
    {
        $stake = (int) $entry->stake;
        $entry->delete();
        app(Ledger::class)->credit($entry->user_id, $stake, 'refund', 'duel', null, 'Left the queue');
    }

    /** How far apart two ratings may be after the player has waited this long. */
    public function windowAfter(int $waitedSeconds): int
    {
        $steps = intdiv(max(0, $waitedSeconds), max(1, (int) config('game.duel.window_step_seconds')));

        return (int) config('game.duel.window_base') + $steps * (int) config('game.duel.window_step');
    }

    private function tryMatch(User $user): ?Duel
    {
        return DB::transaction(function () use ($user) {
            $mine = DuelQueueEntry::where('user_id', $user->id)->first();
            if (! $mine) {
                return null;
            }

            // Everyone in this category, locked in a fixed order so two simultaneous matchers cannot deadlock.
            // Only players with the same stake can meet.
            $entries = DuelQueueEntry::where('category_id', $mine->category_id)->where('stake', $mine->stake)->orderBy('id')->lockForUpdate()->get();

            $now = now()->timestamp;
            $freshAfter = $now - (int) config('game.duel.stale_after_seconds');

            $mine = $entries->firstWhere('user_id', $user->id);
            if (! $mine) {
                return null; // someone else matched us a moment ago
            }

            $myWindow = $this->windowAfter($now - $mine->queued_at->timestamp);
            $best = null;
            $bestGap = PHP_INT_MAX;

            foreach ($entries as $other) {
                if ($other->user_id === $mine->user_id) {
                    continue;
                }
                if ($other->last_seen_at->timestamp < $freshAfter) {
                    $this->refundEntry($other); // gone quiet: drop them and give their stake back
                    continue;
                }

                $gap = abs($other->rating - $mine->rating);
                $window = max($myWindow, $this->windowAfter($now - $other->queued_at->timestamp));

                if ($gap <= $window && $gap < $bestGap) {
                    $best = $other;
                    $bestGap = $gap;
                }
            }

            if (! $best) {
                return null;
            }

            $duel = $this->createDuel($mine, $best);
            DuelQueueEntry::whereIn('id', [$mine->id, $best->id])->delete();

            return $duel;
        });
    }

    private function createDuel(DuelQueueEntry $a, DuelQueueEntry $b): Duel
    {
        $ids = app(QuestionPicker::class)->pick($a->category_id, config('game.duel.sequence'));

        if (count($ids) < config('game.duel.min_questions')) {
            throw new GameException('not_enough_questions', 'This category does not have enough questions for a duel yet.', 422);
        }

        $startsAt = $this->games->nowMs() + (int) config('game.duel.countdown_ms');

        $duel = Duel::create([
            'category_id' => $a->category_id,
            'status' => DuelStatus::Active->value,
            'starts_at_ms' => $startsAt,
            'deadline_ms' => $startsAt + (int) config('game.duel.max_duration_ms'),
            'question_ids' => $ids,
            'stake' => (int) $a->stake,
            // Both stakes stay reserved. The house fee is taken when the duel ends, not before.
            'fee' => 0,
        ]);

        foreach ([$a, $b] as $entry) {
            $session = GameSession::create([
                'user_id' => $entry->user_id,
                'category_id' => $entry->category_id,
                'duel_id' => $duel->id,
                'status' => SessionStatus::Active->value,
                'time_bank_ms' => config('game.duel.initial_bank_ms'),
                'deadline_ms' => $duel->deadline_ms,
                'started_at' => now(),
            ]);
            $this->games->issueNext($session);

            DuelPlayer::create([
                'duel_id' => $duel->id,
                'user_id' => $entry->user_id,
                'game_session_id' => $session->id,
                'rating_before' => $entry->rating,
            ]);
        }

        return $duel;
    }

    // ------------------------------------------------------------------
    // Playing
    // ------------------------------------------------------------------

    /** The player's unfinished duel, if any. Settles it first if everyone's time has run out. */
    public function activeDuelFor(User $user): ?Duel
    {
        $duel = Duel::whereNull('settled_at')
            ->whereHas('players', fn ($q) => $q->where('user_id', $user->id))
            ->latest('id')
            ->first();

        if (! $duel) {
            return null;
        }

        $duel = $this->refresh($duel);

        return $duel->settled_at ? null : $duel;
    }

    /** Is this user one of the two players? */
    public function isPlayer(Duel $duel, User $user): bool
    {
        return DuelPlayer::where('duel_id', $duel->id)->where('user_id', $user->id)->exists();
    }

    /**
     * @return array{result: ?array<string, mixed>, duel: array<string, mixed>}
     */
    public function answer(User $user, Duel $duel, int $questionId, int $optionId): array
    {
        $arrivedMs = $this->games->nowMs();

        // inTurn outside the transaction: an answer that overtook the one before it waits for it
        // without holding the duel lock that answer needs.
        $result = $this->games->inTurn(fn () => DB::transaction(function () use ($user, $duel, $questionId, $optionId, $arrivedMs) {
            $this->lock($duel);
            $session = $this->sessionFor($duel, $user);

            if ($duel->fresh()->settled_at) {
                throw new GameException('round_over', 'This duel has already ended.', 409);
            }

            return $this->games->answer($session, $questionId, $optionId, $arrivedMs)['result'];
        }));

        // No second expiry pass: the answer just ran under the duel lock.
        return ['result' => $result, 'duel' => $this->stateFor($duel, $user, refresh: false)];
    }

    /** Walk away. Your score so far stands, your clock stops, and the opponent plays on. */
    public function leave(User $user, Duel $duel): void
    {
        DB::transaction(function () use ($user, $duel) {
            $this->lock($duel);
            $session = $this->sessionFor($duel, $user);
            $this->games->finish($session->fresh(), EndReason::Quit);
        });
    }

    /** Ends any run whose time is up, which may settle the duel. */
    public function refresh(Duel $duel): Duel
    {
        return DB::transaction(function () use ($duel) {
            $duel = $this->lock($duel);

            if (! $duel->settled_at) {
                $sessions = GameSession::where('duel_id', $duel->id)->get();
                foreach ($sessions as $session) {
                    $this->games->expireIfOutOfTime($session);
                }
            }

            return $duel->fresh();
        });
    }

    private function lock(Duel $duel): Duel
    {
        return Duel::whereKey($duel->id)->lockForUpdate()->firstOrFail();
    }

    private function sessionFor(Duel $duel, User $user): GameSession
    {
        $player = DuelPlayer::where('duel_id', $duel->id)->where('user_id', $user->id)->firstOrFail();

        return GameSession::whereKey($player->game_session_id)->firstOrFail();
    }

    // ------------------------------------------------------------------
    // Settling
    // ------------------------------------------------------------------

    /**
     * Called whenever a duel run ends. Does nothing until both runs are over,
     * then decides the winner, moves ratings and pays out, exactly once.
     */
    public function settleIfComplete(int $duelId): void
    {
        $duel = Duel::whereKey($duelId)->lockForUpdate()->firstOrFail();
        if ($duel->settled_at) {
            return;
        }

        $players = DuelPlayer::where('duel_id', $duelId)->orderBy('user_id')->get();
        $sessions = GameSession::whereIn('id', $players->pluck('game_session_id'))->get()->keyBy('id');

        if ($players->count() !== 2 || $sessions->contains(fn ($s) => $s->status !== SessionStatus::Finished)) {
            return;
        }

        [$p1, $p2] = [$players[0], $players[1]];
        [$s1, $s2] = [$sessions[$p1->game_session_id], $sessions[$p2->game_session_id]];

        // Walking away from a duel that has begun forfeits it: the other player wins whatever the scores say.
        $quit1 = $s1->end_reason === EndReason::Quit;
        $quit2 = $s2->end_reason === EndReason::Quit;
        $cmp = match (true) {
            $quit1 && ! $quit2 => -1,
            $quit2 && ! $quit1 => 1,
            default => [$s1->score, $s1->correct_count] <=> [$s2->score, $s2->correct_count],
        };
        $score1 = match (true) { $cmp > 0 => 1.0, $cmp < 0 => 0.0, default => 0.5 };

        // Lock the users in id order so no other flow can interleave and deadlock.
        $users = User::whereIn('id', [$p1->user_id, $p2->user_id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        [$u1, $u2] = [$users[$p1->user_id], $users[$p2->user_id]];

        $delta1 = self::eloDelta((int) $u1->duel_rating, (int) $u2->duel_rating, $score1);

        $this->payPlayer($p1, $s1, $u1, $score1, $delta1);
        $this->payPlayer($p2, $s2, $u2, 1.0 - $score1, -$delta1);

        $winnerId = $cmp === 0 ? null : ($cmp > 0 ? $p1->user_id : $p2->user_id);
        $fee = $this->payStakes($duel, [$p1->user_id, $p2->user_id], $winnerId);

        $duel->forceFill([
            'status' => DuelStatus::Finished->value,
            'winner_user_id' => $winnerId,
            'fee' => $fee,
            'settled_at' => now(),
        ])->save();
    }

    /**
     * Takes the fee (10% of both stakes) now that the duel is over and pays out the rest to the winner. A draw gives each player back their stake minus their share of the fee.
     *
     * @param int[] $userIds
     * @return int the fee that was taken
     */
    private function payStakes(Duel $duel, array $userIds, ?int $winnerId): int
    {
        $stake = (int) $duel->stake;
        if ($stake <= 0) {
            return 0;
        }

        // The duel is over, so the house fee is taken now: 10% of both stakes.
        $fee = Ledger::entryFee($stake, (int) config('game.duel_fee_percent')) * 2;
        $duel->fee = $fee;
        $ledger = app(Ledger::class);
        $ledger->fee($fee, 'duel', $duel->id);
        foreach ($userIds as $id) {
            app(ReferralService::class)->commission((int) $id, intdiv($fee, 2), 'duel', $duel->id);
        }

        if ($winnerId === null) {
            foreach ($userIds as $id) {
                $ledger->credit($id, $stake - intdiv($fee, 2), 'refund', 'duel', $duel->id, 'Duel drawn');
            }

            return $fee;
        }

        $ledger->credit($winnerId, $stake * count($userIds) - $fee, 'prize', 'duel', $duel->id, 'Duel won');

        return $fee;
    }

    private function payPlayer(DuelPlayer $player, GameSession $session, User $user, float $score, int $delta): void
    {
        $outcome = $score === 1.0 ? 'win' : ($score === 0.0 ? 'loss' : 'draw');
        $won = $outcome === 'win';

        $xp = (int) $session->score + ($won ? (int) config('game.duel.win_bonus_xp') : 0);
        $points = intdiv((int) $session->score, config('game.points_divisor')) + ($won ? (int) config('game.duel.win_bonus_points') : 0);

        $session->forceFill(['xp_awarded' => $xp, 'points_awarded' => $points])->save();

        $user->xp += $xp;
        $user->points += $points;
        $user->level = $this->games->levelFor($user->xp);
        $user->duel_rating = (int) $user->duel_rating + $delta;
        match ($outcome) {
            'win' => $user->duels_won++,
            'loss' => $user->duels_lost++,
            default => $user->duels_drawn++,
        };
        app(QuestService::class)->recordRound($user, $session, duel: true);
        app(AchievementService::class)->evaluate($user);
        $user->save();

        $player->forceFill([
            'outcome' => $outcome,
            'rating_before' => (int) $user->duel_rating - $delta,
            'rating_after' => (int) $user->duel_rating,
        ])->save();
    }

    /**
     * Standard Elo, rounded, for the first player. The second player's change is
     * the exact opposite, so rating is neither created nor destroyed by a duel.
     */
    public static function eloDelta(int $ratingA, int $ratingB, float $scoreA): int
    {
        $expected = 1 / (1 + 10 ** (($ratingB - $ratingA) / 400));

        return (int) round(config('game.duel.elo_k') * ($scoreA - $expected));
    }

    // ------------------------------------------------------------------
    // What each player is allowed to see
    // ------------------------------------------------------------------

    /**
     * The duel from one player's side: their own round, the opponent's progress
     * (never their question), and the result once it is settled.
     *
     * @return array<string, mixed>
     */
    public function stateFor(Duel $duel, User $user, bool $refresh = true): array
    {
        $duel = $refresh ? $this->refresh($duel) : $duel->fresh();

        $players = DuelPlayer::where('duel_id', $duel->id)->get();
        $mine = $players->firstWhere('user_id', $user->id);
        $theirs = $players->first(fn ($p) => $p->user_id !== $user->id);

        $mySession = GameSession::findOrFail($mine->game_session_id);
        $theirSession = GameSession::findOrFail($theirs->game_session_id);
        $opponent = User::findOrFail($theirs->user_id);

        $now = $this->games->nowMs();
        $status = $duel->settled_at ? 'finished' : ($now < (int) $duel->starts_at_ms ? 'countdown' : 'active');
        $theirActive = $theirSession->status === SessionStatus::Active;

        $result = null;
        if ($duel->settled_at) {
            $result = [
                'outcome' => $mine->outcome,
                'my_score' => (int) $mySession->score,
                'opponent_score' => (int) $theirSession->score,
                'rating_before' => (int) $mine->rating_before,
                'rating_after' => (int) $mine->rating_after,
                'rating_delta' => (int) $mine->rating_after - (int) $mine->rating_before,
                'xp_awarded' => (int) $mySession->xp_awarded,
                'points_awarded' => (int) $mySession->points_awarded,
                'stake' => (int) $duel->stake,
                // What was paid into the balance: the pool minus the fee for a win, the stake back for a draw.
                'payout' => match ($mine->outcome) {
                    'win' => (int) $duel->stake * 2 - (int) $duel->fee,
                    'draw' => (int) $duel->stake - intdiv((int) $duel->fee, 2),
                    default => 0,
                },
                'fee' => (int) $duel->fee,
            ];
        }

        return [
            'id' => $duel->id,
            'stake' => (int) $duel->stake,
            'fee_percent' => (int) config('game.duel_fee_percent'),
            'status' => $status,
            'category' => Category::whereKey($duel->category_id)->value('slug'),
            'starts_in_ms' => max(0, (int) $duel->starts_at_ms - $now),
            'me' => $this->games->state($mySession),
            'opponent' => [
                'username' => $opponent->username,
                'level' => (int) $opponent->level,
                'rating' => (int) $theirs->rating_before,
                'score' => (int) $theirSession->score,
                'streak' => (int) $theirSession->streak,
                'correct_count' => (int) $theirSession->correct_count,
                'wrong_count' => (int) $theirSession->wrong_count,
                'finished' => ! $theirActive,
                'time_remaining_ms' => $theirActive ? max(0, $this->games->remainingMs($theirSession)) : 0,
            ],
            'result' => $result,
        ];
    }

    /** Tell both players' browsers to refetch. Never lets a socket problem break the game. */
    public function broadcast(Duel $duel): void
    {
        // Nothing is listening unless a real broadcaster is configured, so skip the work (and any wait).
        if (in_array(config('broadcasting.default'), [null, 'null', 'log'], true)) {
            return;
        }

        try {
            event(new DuelUpdated($duel->id));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
