<?php

namespace App\Services;

use App\Models\Setting;

/**
 * The master switch for real-value play.
 *
 * Live: wallets are required for duels, rooms and tournaments, stakes move coins, fees and referral rewards apply.
 * Practice: nobody needs a wallet, every new game is free, and no coins, fees or referral rewards change hands.
 * Games that already hold stakes when the switch is flipped still settle the way they were started.
 */
class WalletMode
{
    public function live(): bool
    {
        return (bool) Setting::read('wallet_live', (bool) config('game.wallet_live', true));
    }

    public function set(bool $live): void
    {
        Setting::write('wallet_live', $live);
    }
}
