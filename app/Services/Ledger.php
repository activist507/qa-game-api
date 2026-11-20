<?php

namespace App\Services;

use App\Exceptions\GameException;
use App\Models\LedgerEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The only place that changes a balance. Every change is one ledger row, so the
 * balance can always be rebuilt from the history. Call inside a transaction.
 */
class Ledger
{
    /** Takes money out of a player's balance. Fails, changing nothing, if they cannot afford it. */
    public function debit(int $userId, int $amount, string $type, ?string $refType = null, ?int $refId = null, ?string $note = null): void
    {
        if ($amount <= 0) {
            return;
        }

        DB::transaction(function () use ($userId, $amount, $type, $refType, $refId, $note) {
            $balance = (int) User::whereKey($userId)->lockForUpdate()->value('balance');

            if ($balance < $amount) {
                throw new GameException('insufficient_balance', 'Your balance is too low for this stake.', 402, ['balance' => $balance, 'needed' => $amount]);
            }

            User::whereKey($userId)->update(['balance' => $balance - $amount]);
            $this->record($userId, -$amount, $type, $balance - $amount, $refType, $refId, $note);
        });
    }

    public function credit(int $userId, int $amount, string $type, ?string $refType = null, ?int $refId = null, ?string $note = null): void
    {
        if ($amount <= 0) {
            return;
        }

        DB::transaction(function () use ($userId, $amount, $type, $refType, $refId, $note) {
            $balance = (int) User::whereKey($userId)->lockForUpdate()->value('balance');

            User::whereKey($userId)->update(['balance' => $balance + $amount]);
            $this->record($userId, $amount, $type, $balance + $amount, $refType, $refId, $note);
        });
    }

    /** The developer's cut. Recorded against no player. */
    public function fee(int $amount, string $refType, ?int $refId): void
    {
        if ($amount > 0) {
            $this->record(null, $amount, 'fee', null, $refType, $refId, null);
        }
    }

    /** What the house paid out to referrers. Recorded against no player, so the Earnings page can show net income. */
    public function referralCost(int $amount, string $refType, ?int $refId): void
    {
        if ($amount > 0) {
            $this->record(null, $amount, 'referral_cost', null, $refType, $refId, null);
        }
    }

    private function record(?int $userId, int $amount, string $type, ?int $balanceAfter, ?string $refType, ?int $refId, ?string $note): void
    {
        LedgerEntry::create([
            'user_id' => $userId,
            'type' => $type,
            'amount' => $amount,
            'balance_after' => $balanceAfter,
            'ref_type' => $refType,
            'ref_id' => $refId,
            'note' => $note,
        ]);
    }

    /** The house cut of one player's stake, taken the moment they enter. */
    public static function entryFee(int $stake, int $percent): int
    {
        return intdiv($stake * $percent, 100);
    }

    /** Whole-number split with the rounding remainder going to the first share. @return int[] */
    public static function split(int $total, array $shares): array
    {
        $sum = array_sum($shares) ?: 1;
        $parts = array_map(fn ($s) => intdiv($total * $s, $sum), $shares);
        if ($parts) {
            $parts[0] += $total - array_sum($parts);
        }

        return $parts;
    }
}
