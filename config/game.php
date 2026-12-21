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

    // Adds a Server-Timing header to signed-in API responses (visible in the browser's DevTools).
    'server_timing' => env('SERVER_TIMING', true),

    // A player counts as "online" if they made any request in the last few minutes.
    'presence_window_minutes' => 5,

    // Where messages from the contact page are emailed. Leave empty to only save them
    // (admins read them in the app). Needs working mail settings to send.
    'contact_to' => env('CONTACT_TO_ADDRESS'),

    // Require a confirmed email address to join duels and tournaments. Turn on in production
    // once the app can send email (see the README).
    'require_verified_email' => (bool) env('REQUIRE_VERIFIED_EMAIL', false),

    // Duels and tournaments need a connected wallet; guests can only play solo.
    // How long a sign-in lasts without the player coming back. Every visit pushes it forward, so someone who
    // plays now and then stays signed in until they log out. Set SESSION_DAYS to change it.
    // Referrals: a friend's staked games earn the person who invited them a share of the house fee.
    // The friend pays nothing extra. Admins can change the percent (0 turns it off, never above max_percent).
    'referral' => [
        'percent' => (int) env('REFERRAL_PERCENT', 20),
        'max_percent' => 50,
    ],

    'session_days' => (int) env('SESSION_DAYS', 30),

    'require_wallet' => (bool) env('REQUIRE_WALLET', true),

    // The starting value of the admin's wallet switch. Live means wallets and real stakes; off is practice play.
    'wallet_live' => (bool) env('WALLET_LIVE', true),

    // Wallet addresses (comma separated) that are admins, e.g. ADMIN_WALLETS=addr1,addr2
    'admin_wallets' => array_values(array_filter(array_map('trim', explode(',', (string) env('ADMIN_WALLETS', ''))))),

    // Email and password sign-up/sign-in are switched off; wallet login replaces them.
    'password_auth' => (bool) env('PASSWORD_AUTH', false),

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

    // Instant feedback: the browser marks a pick right or wrong the moment it is tapped, instead of
    // waiting for the server's reply. The server still checks and scores every answer.
    // 'all'  = every game (fastest; a technical player could read the answer from the page data).
    // 'free' = only games with no coins at stake; staked duels, rooms and tournaments wait for the server.
    // 'off'  = always wait for the server.
    'instant_feedback' => env('INSTANT_FEEDBACK', 'all'),

    // Next question in advance: every answer's reply also carries the question after the current one,
    // so the browser shows it the instant an answer is tapped instead of waiting for the server.
    // That question's clock starts when the answer reaches the server, so the trip back is not
    // charged to the player. Same choices as instant_feedback: 'all', 'free' or 'off'. ('free' and
    // 'off' let a staked round's next question be read only once it is on screen.)
    'prefetch' => env('PREFETCH_NEXT', 'all'),

    // Answers can overtake each other on the way to the server when a player taps fast. One that
    // arrives before the answer it follows waits up to this long for it instead of being refused.
    'out_of_order_wait_ms' => 2_000,

    // Where questions, the "players online" marks and the category names are cached. Local files by
    // default: the database cache store costs a database round trip per read.
    'cache_store' => env('GAME_CACHE_STORE', 'file'),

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
    | Stakes and prize rooms
    |--------------------------------------------------------------------------
    | Money is an in-app balance in whole coin units (see the README for how deposits
    | and withdrawals will plug in). Fees are a share of the total stake of all players.
    */
    'coin' => ['symbol' => env('COIN_SYMBOL', 'coins')],

    // Stakes a player can pick. 0 is a free duel.
    'stakes' => [
        'duel' => [0, 100, 500, 1_000, 5_000],
        'room' => [100, 500, 1_000, 5_000],
    ],

    'duel_fee_percent' => 10,

    // What the lobby offers: 'rooms' (staked prize rooms), 'tournaments' (free events) or 'both'. Admins can change it.
    'competition_mode' => env('COMPETITION_MODE', 'both'),

    'rooms' => [
        // Players per room. Admins change these from the dashboard; these are the defaults.
        'min_players' => 5,
        'max_players' => 10,

        // A room opens when its first player joins, then starts when it is full or this timer ends (with enough players).
        'fill_seconds' => 120,

        // Once started, everyone has this long to play their one round.
        'play_seconds' => 600,

        // Taken from each player's stake the moment they join, and never returned (not even if the room is cancelled).
        // For equal stakes this is the same as this share of the whole pool. The rest is shared by rank.
        'fee_percent' => 5,

        // Percent of what is left after the fee for 1st, 2nd and 3rd.
        'prize_shares' => [50, 30, 20],

        // If fewer players than this actually scored, nobody is charged: everyone is refunded.
        'min_scorers' => 2,

        'settle_delay_seconds' => 5,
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

        // Staked tournaments: admins set the stake and the players needed per type (Room settings page).
        // Entry fee, taken from each stake as the player joins and never returned.
        'fee_percent' => 5,
        // Percent of the pool (all stakes minus fees) for 1st, 2nd and 3rd.
        'stake_prize_shares' => [50, 30, 20],
        // Starting value for "players needed" until an admin changes it.
        'stake_min_players' => 5,
        // If fewer players than this actually scored, everyone is refunded.
        'stake_min_scorers' => 2,

        // Wait this long after the end before settling, so last answers still in flight are counted.
        'settle_delay_seconds' => 5,

        'leaderboard_size' => 25,
    ],

    /*
    |--------------------------------------------------------------------------
    | Daily quests and streaks
    |--------------------------------------------------------------------------
    | Every player gets a few small goals each day and a streak for playing on
    | consecutive days. Rewards are points. Progress is added when a round ends.
    */
    'quests' => [
        // The day rolls over at midnight in this time zone.
        'timezone' => env('GAME_TIMEZONE', env('TOURNAMENT_TIMEZONE', 'Africa/Lagos')),

        // How many quests a player gets each day, drawn from the pool below.
        'per_day' => 3,

        // A round only counts (for quests and the streak) if the player answered at least this many
        // questions, so opening and instantly quitting a round earns nothing.
        'min_answers' => 3,

        // Extra points for claiming every quest of the day.
        'complete_bonus' => 25,

        // metric: answers, correct, rounds, duels and tournaments add up over the day;
        //         combo (best run of right answers) and score (best single round) keep the best.
        'pool' => [
            'answers' => ['metric' => 'answers', 'target' => 20, 'reward' => 10, 'title' => 'Answer {target} questions'],
            'correct' => ['metric' => 'correct', 'target' => 15, 'reward' => 15, 'title' => 'Get {target} answers right'],
            'rounds' => ['metric' => 'rounds', 'target' => 3, 'reward' => 10, 'title' => 'Finish {target} rounds'],
            'combo' => ['metric' => 'combo', 'target' => 6, 'reward' => 20, 'title' => 'Get {target} right in a row'],
            'score' => ['metric' => 'score', 'target' => 250, 'reward' => 25, 'title' => 'Score {target} in one round'],
            'duel' => ['metric' => 'duels', 'target' => 1, 'reward' => 25, 'title' => 'Play a 1v1 duel'],
            'tournament' => ['metric' => 'tournaments', 'target' => 1, 'reward' => 15, 'title' => 'Play a tournament attempt'],
        ],

        // One-off bonus points the day the streak reaches this many days, and again every
        // `streak_repeat_every` days after the last milestone.
        'streak_milestones' => [3 => 15, 7 => 50, 14 => 120, 30 => 300],
        'streak_repeat_every' => 30,
        'streak_repeat_bonus' => 300,
    ],

    /*
    |--------------------------------------------------------------------------
    | Achievements
    |--------------------------------------------------------------------------
    | Badges with a one-time points reward, unlocked when a player's number for
    | the metric reaches the target. Change a title, target or reward here;
    | never rename a key once players hold it. Metrics: rounds (finished rounds
    | with at least quests.min_answers answers), correct (all-time right answers),
    | best_score and best_combo (best single round), level, streak (best daily
    | streak), duels_won, tournaments (tournament rounds played), quests (claimed).
    */
    'achievements' => [
        'first_round'    => ['title' => 'First steps',      'description' => 'Finish your first round.',               'metric' => 'rounds',       'target' => 1,    'reward' => 5,   'icon' => 'play'],
        'rounds_10'      => ['title' => 'Warming up',       'description' => 'Finish 10 rounds.',                      'metric' => 'rounds',       'target' => 10,   'reward' => 10,  'icon' => 'play'],
        'rounds_50'      => ['title' => 'Regular',          'description' => 'Finish 50 rounds.',                      'metric' => 'rounds',       'target' => 50,   'reward' => 25,  'icon' => 'play'],
        'rounds_250'     => ['title' => 'Veteran',          'description' => 'Finish 250 rounds.',                     'metric' => 'rounds',       'target' => 250,  'reward' => 75,  'icon' => 'play'],
        'correct_100'    => ['title' => 'Sharp mind',       'description' => 'Give 100 right answers.',                'metric' => 'correct',      'target' => 100,  'reward' => 15,  'icon' => 'target'],
        'correct_1000'   => ['title' => 'Walking encyclopedia', 'description' => 'Give 1,000 right answers.',          'metric' => 'correct',      'target' => 1000, 'reward' => 60,  'icon' => 'target'],
        'score_300'      => ['title' => 'On a roll',        'description' => 'Score 300 in one round.',                'metric' => 'best_score',   'target' => 300,  'reward' => 10,  'icon' => 'zap'],
        'score_600'      => ['title' => 'High scorer',      'description' => 'Score 600 in one round.',                'metric' => 'best_score',   'target' => 600,  'reward' => 25,  'icon' => 'zap'],
        'score_1000'     => ['title' => 'Off the charts',   'description' => 'Score 1,000 in one round.',              'metric' => 'best_score',   'target' => 1000, 'reward' => 60,  'icon' => 'zap'],
        'combo_10'       => ['title' => 'Hot hands',        'description' => 'Answer 10 in a row correctly.',          'metric' => 'best_combo',   'target' => 10,   'reward' => 10,  'icon' => 'flame'],
        'combo_25'       => ['title' => 'Untouchable',      'description' => 'Answer 25 in a row correctly.',          'metric' => 'best_combo',   'target' => 25,   'reward' => 30,  'icon' => 'flame'],
        'level_5'        => ['title' => 'Rising',           'description' => 'Reach level 5.',                         'metric' => 'level',        'target' => 5,    'reward' => 15,  'icon' => 'trending-up'],
        'level_10'       => ['title' => 'Seasoned',         'description' => 'Reach level 10.',                        'metric' => 'level',        'target' => 10,   'reward' => 40,  'icon' => 'trending-up'],
        'streak_3'       => ['title' => 'Habit forming',    'description' => 'Play 3 days in a row.',                  'metric' => 'streak',       'target' => 3,    'reward' => 10,  'icon' => 'calendar'],
        'streak_7'       => ['title' => 'Week warrior',     'description' => 'Play 7 days in a row.',                  'metric' => 'streak',       'target' => 7,    'reward' => 25,  'icon' => 'calendar'],
        'streak_30'      => ['title' => 'Unstoppable',      'description' => 'Play 30 days in a row.',                 'metric' => 'streak',       'target' => 30,   'reward' => 100, 'icon' => 'calendar'],
        'duel_win_1'     => ['title' => 'First blood',      'description' => 'Win a 1v1 duel.',                        'metric' => 'duels_won',    'target' => 1,    'reward' => 10,  'icon' => 'swords'],
        'duel_win_10'    => ['title' => 'Duelist',          'description' => 'Win 10 duels.',                          'metric' => 'duels_won',    'target' => 10,   'reward' => 40,  'icon' => 'swords'],
        'tournament_1'   => ['title' => 'Contender',        'description' => 'Play a tournament round.',               'metric' => 'tournaments',  'target' => 1,    'reward' => 10,  'icon' => 'trophy'],
        'quests_10'      => ['title' => 'Quest taker',      'description' => 'Claim 10 daily quests.',                 'metric' => 'quests',       'target' => 10,   'reward' => 20,  'icon' => 'check'],
        'quests_50'      => ['title' => 'Quest master',     'description' => 'Claim 50 daily quests.',                 'metric' => 'quests',       'target' => 50,   'reward' => 60,  'icon' => 'check'],
    ],
];
