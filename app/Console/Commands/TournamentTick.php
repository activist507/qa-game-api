<?php

namespace App\Console\Commands;

use App\Services\DuelEngine;
use App\Services\RoomService;
use App\Services\TournamentService;
use Illuminate\Console\Command;

class TournamentTick extends Command
{
    protected $signature = 'tournaments:tick';

    protected $description = 'Open the current daily, weekly and monthly tournaments, pay out any that have ended, move prize rooms along and release stakes held by players who left the duel queue';

    public function handle(TournamentService $tournaments, RoomService $rooms, DuelEngine $duels): int
    {
        $tournaments->tick();
        $rooms->tick();
        $duels->releaseStale();
        $this->info('Tournaments up to date.');

        return self::SUCCESS;
    }
}
