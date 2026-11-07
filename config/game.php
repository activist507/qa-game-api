<?php

/*
|--------------------------------------------------------------------------
| Time Bank game rules
|--------------------------------------------------------------------------
| Every number that shapes how the game feels lives here, so balancing the
| game never needs a code change. Times are in milliseconds. Arrays keyed
| 1/2/3 are easy/medium/hard.
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Accounts
    |--------------------------------------------------------------------------
    */
    // The web app's address. Password reset emails link here, and confirming an email returns here.
    'frontend_url' => env('FRONTEND_URL', 'http://localhost:5173'),

    // Require a confirmed email address to join duels and tournaments. Turn on in production
    // once the app can send email (see the README).
    'require_verified_email' => (bool) env('REQUIRE_VERIFIED_EMAIL', false),

    // A round starts with this much time and ends when the bank hits zero.
    'initial_bank_ms' => 60_000,

    // Banked time can never exceed this, so a round cannot run forever.
    'max_bank_ms' => 90_000,

    // Time added for a correct answer, by difficulty.
    'bonus_ms' => [1 => 2_000, 2 => 3_500, 3 => 5_000],

    // Time lost for a wrong answer.
    'penalty_ms' => 3_000,

    // Base points for a correct answer, by difficulty.
    'points' => [1 => 10, 2 => 20, 3 => 30],

    // Combo: the multiplier goes up by 1 for every `combo_step` correct answers in a row, to a cap.
    'combo_step' => 3,
    'max_multiplier' => 5,

    // Final stretch: if the bank is at or below this when a correct answer lands, points are doubled.
    'sudden_death_ms' => 10_000,

    // Network allowance: an answer arriving this late after time-up is still accepted.
    'grace_ms' => 500,

    // Answers faster than this are flagged for review (not rejected).
    'min_human_response_ms' => 400,

    // Difficulty ramps with the number of correct answers in the round.
    'medium_from' => 5,
    'hard_from' => 12,

    // Hard cap on questions per round.
    'max_questions' => 150,

    // Points awarded to the player's balance = round score / this. XP awarded = round score.
    'points_divisor' => 10,

    /*
    |--------------------------------------------------------------------------
    | 1v1 duels
    |--------------------------------------------------------------------------
    */
    'duel' => [
        // Each player's own Time Bank in a duel.
        'initial_bank_ms' => 45_000,

        // Pause between the match being made and both clocks starting.
        'countdown_ms' => 5_000,

        // Nobody can stall: the whole duel ends this long after it starts.
        'max_duration_ms' => 120_000,

        // Questions per difficulty (1/2/3), asked easy to hard, same for both players.
        'sequence' => [1 => 12, 2 => 24, 3 => 24],

        // A category needs at least this many live questions to host a duel.
        'min_questions' => 10,

        // Rating: everyone starts at start_rating; K controls how far one result moves it.
        'start_rating' => 1000,
        'elo_k' => 32,

        // Matchmaking: players match when their ratings are within a window that
        // starts at window_base and widens by window_step every window_step_seconds waited.
        'window_base' => 150,
        'window_step' => 50,
        'window_step_seconds' => 5,

        // A queued player who has not polled for this long is assumed gone.
        'stale_after_seconds' => 8,

        // Extra reward for winning, on top of the score-based XP and points.
        'win_bonus_xp' => 25,
        'win_bonus_points' => 5,
    ],

    /*
    |--------------------------------------------------------------------------
    | Tournaments
    |--------------------------------------------------------------------------
    | One daily, one weekly and one monthly tournament are open at any time. Each
    | uses one category (rotating every period) and one fixed question list, so
    | everyone faces exactly the same questions. A player's best attempt counts.
    */
    'tournament' => [
        // Periods start and end at midnight in this time zone (weeks start on Monday).
        'timezone' => env('TOURNAMENT_TIMEZONE', 'Africa/Lagos'),

        'types' => [
            'daily' => ['name' => 'Daily Rush', 'max_attempts' => 3, 'prize_pool' => 500, 'offset' => 0],
            'weekly' => ['name' => 'Weekly Showdown', 'max_attempts' => 5, 'prize_pool' => 3_000, 'offset' => 1],
            'monthly' => ['name' => 'Monthly Championship', 'max_attempts' => 10, 'prize_pool' => 10_000, 'offset' => 2],
        ],

        // Questions per difficulty (1/2/3), asked easy to hard.
        'sequence' => [1 => 15, 2 => 20, 3 => 20],

        // A category needs at least this many live questions to host a tournament.
        'min_questions' => 20,

        // Percent of the prize pool for 1st, 2nd, 3rd... If fewer players placed than there
        // are shares, the shares of those who did are scaled up to use the whole pool.
        'prize_shares' => [30, 20, 12, 8, 6, 5, 5, 5, 5, 4],

        // Fewer scoring players than this and no prizes are paid (stops one person farming a pool).
        'min_entrants' => 3,

        // Wait this long after the end before settling, so last answers still in flight are counted.
        'settle_delay_seconds' => 5,

        'leaderboard_size' => 25,
    ],
];
