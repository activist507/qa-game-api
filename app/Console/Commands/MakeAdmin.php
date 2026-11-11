<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class MakeAdmin extends Command
{
    protected $signature = 'admin:make {email : Wallet address (or email) of an existing player} {--revoke : Remove admin rights instead}';

    protected $description = 'Give a player (or take away) access to the question review screen';

    public function handle(): int
    {
        $who = (string) $this->argument('email');
        $user = User::where('wallet_address', $who)->orWhere('email', $who)->first();

        if (! $user) {
            $this->error('No player with that wallet or email. They must connect once first, then run this again.');

            return self::FAILURE;
        }

        $user->is_admin = ! $this->option('revoke');
        $user->save();

        $this->info($user->is_admin
            ? "{$who} is now an admin."
            : "{$who} is no longer an admin.");

        return self::SUCCESS;
    }
}
