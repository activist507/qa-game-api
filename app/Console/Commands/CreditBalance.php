<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Ledger;
use Illuminate\Console\Command;

class CreditBalance extends Command
{
    protected $signature = 'wallet:credit {who : Wallet address or email of the player} {amount : Whole coin units to add}';

    protected $description = 'Add coins to a player\'s in-app balance (for testing, until deposits are connected)';

    public function handle(Ledger $ledger): int
    {
        $amount = (int) $this->argument('amount');
        $who = (string) $this->argument('who');
        $user = User::where('wallet_address', $who)->orWhere('email', $who)->first();

        if (! $user || $amount <= 0) {
            $this->error('Need an existing player and a positive amount.');

            return self::FAILURE;
        }

        $ledger->credit($user->id, $amount, 'credit', null, null, 'Added by an admin');
        $this->info("Added {$amount}. Balance is now ".User::whereKey($user->id)->value('balance').'.');

        return self::SUCCESS;
    }
}
