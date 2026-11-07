<?php

namespace App\Console\Commands;

use App\Services\TournamentService;
use Illuminate\Console\Command;

class TournamentTick extends Command
{
    protected $signature = 'tournaments:tick';

    protected $description = 'Open the current daily, weekly and monthly tournaments and pay out any that have ended';

    public function handle(TournamentService $tournaments): int
    {
        $tournaments->tick();
        $this->info('Tournaments up to date.');

        return self::SUCCESS;
    }
}
