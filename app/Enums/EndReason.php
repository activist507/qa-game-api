<?php

namespace App\Enums;

enum EndReason: string
{
    case TimeUp = 'time_up';
    case Quit = 'quit';
    case PoolExhausted = 'pool_exhausted'; // player answered every question in the category
    case RoundCap = 'round_cap';           // hit game.max_questions
}
