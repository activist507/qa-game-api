<?php

namespace App\Services;

use App\Models\ReferralCommission;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Players invite friends with a link. When a friend plays a staked game, the referrer earns a share of the
 * house fee that the friend's stake produced. The friend pays nothing extra: the commission comes out of the
 * house's fee, not the friend's winnings.
 */
class ReferralService
{
    // No 0/O/1/I, so a code read aloud or typed from a screenshot is not mistaken.
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(private Ledger $ledger) {}

    /** Percent of the friend's fee share the referrer earns. 0 switches referrals off. */
    public function percent(): int
    {
        return max(0, min($this->maxPercent(), (int) Setting::read('referral_percent', config('game.referral.percent'))));
    }

    public function maxPercent(): int
    {
        return (int) config('game.referral.max_percent');
    }

    public function setPercent(int $percent): void
    {
        Setting::write('referral_percent', max(0, min($this->maxPercent(), $percent)));
    }

    public function codeFor(User $user): string
    {
        if ($user->referral_code) {
            return $user->referral_code;
        }

        do {
            $code = '';
            for ($i = 0; $i < 8; $i++) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
        } while (User::where('referral_code', $code)->exists());

        $user->forceFill(['referral_code' => $code])->save();

        return $code;
    }

    /**
     * Links a brand-new wallet account to whoever invited it. Silently does nothing for anything that should
     * not count: no code, an unknown code, your own code, an account that already has a referrer, or a
     * referrer who is only a guest.
     */
    public function attach(User $user, ?string $code): void
    {
        $code = strtoupper(trim((string) $code));
        if ($code === '' || $user->referred_by || $this->percent() === 0 || ! app(WalletMode::class)->live()) {
            return;
        }

        $referrer = User::where('referral_code', $code)->first();
        if (! $referrer || $referrer->id === $user->id || $referrer->is_guest || ! $referrer->wallet_address) {
            return;
        }

        $user->forceFill(['referred_by' => $referrer->id, 'referred_at' => now()])->save();
    }

    /**
     * Pays the referrer of $userId their share of $feeShare, once per game. Call it inside the same transaction
     * that takes the house fee, for each player the fee was taken from.
     */
    public function commission(int $userId, int $feeShare, string $refType, int $refId): int
    {
        $percent = $this->percent();
        $referrerId = (int) User::whereKey($userId)->value('referred_by');
        $amount = intdiv($feeShare * $percent, 100);

        if ($percent === 0 || ! $referrerId || $amount < 1) {
            return 0;
        }

        try {
            // A savepoint, so a duplicate does not poison the surrounding transaction on Postgres.
            DB::transaction(fn () => ReferralCommission::create([
                'referrer_id' => $referrerId, 'referred_id' => $userId, 'ref_type' => $refType, 'ref_id' => $refId,
                'fee_share' => $feeShare, 'amount' => $amount, 'percent' => $percent,
            ]));
        } catch (QueryException) {
            return 0; // already paid for this game
        }

        $this->ledger->credit($referrerId, $amount, 'referral', $refType, $refId, 'Referral commission');
        $this->ledger->referralCost($amount, $refType, $refId);

        return $amount;
    }

    /** @return array<string, mixed> everything the referrals page shows */
    public function overview(User $user): array
    {
        $friends = User::where('referred_by', $user->id)->orderByDesc('referred_at')->limit(100)
            ->get(['id', 'username', 'referred_at']);

        $earned = ReferralCommission::where('referrer_id', $user->id)
            ->selectRaw('referred_id, COUNT(*) as games, SUM(amount) as total')->groupBy('referred_id')->get()->keyBy('referred_id');

        $recent = ReferralCommission::where('referrer_id', $user->id)->latest('id')->limit(15)->get();
        $names = User::whereIn('id', $recent->pluck('referred_id'))->pluck('username', 'id');

        return [
            'code' => $this->codeFor($user),
            'percent' => $this->percent(),
            'enabled' => $this->percent() > 0,
            'stats' => [
                'friends' => User::where('referred_by', $user->id)->count(),
                'earned' => (int) ReferralCommission::where('referrer_id', $user->id)->sum('amount'),
                'games' => ReferralCommission::where('referrer_id', $user->id)->count(),
            ],
            'friends' => $friends->map(fn ($f) => [
                'username' => $f->username,
                'joined_at' => $f->referred_at?->toIso8601String(),
                'games' => (int) ($earned[$f->id]->games ?? 0),
                'earned' => (int) ($earned[$f->id]->total ?? 0),
            ])->values(),
            'recent' => $recent->map(fn ($c) => [
                'amount' => (int) $c->amount,
                'source' => $c->ref_type,
                'friend' => $names[$c->referred_id] ?? 'A friend',
                'created_at' => $c->created_at?->toIso8601String(),
            ])->values(),
        ];
    }
}
