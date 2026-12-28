# wikkiRush API

The Laravel backend for the Q&A game. It owns everything that must not be trusted to a browser: the question bank, the clock, scoring, XP and points. The React app lives in the [web repo](../qa-game-web).

Players pick a category and race a **time bank**: each right answer adds time and builds a combo, each wrong one costs time, and the round ends when the bank hits zero. Launch is points-only; there is no wallet or payment code.

## Requirements

- PHP 8.4 or newer and Composer
- SQLite (default, nothing to install) or MySQL / PostgreSQL

## Quick start

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed       # tables, 4 categories, 15 starter questions and 40 history questions
php artisan serve                # http://localhost:8000
```

Run the tests with `php artisan test`. GitHub Actions runs them on every push and pull request.

To open the question review screen, register a player in the app, then:

```bash
php artisan admin:make you@example.com
```

## Questions

The bank lives in the database. Import files with:

```bash
php artisan questions:import database/question-bank/crypto.json --source=own --draft
php artisan questions:import opentdb.json --category=general-knowledge --source=import --draft
```

- `--draft` imports questions unpublished, so nothing reaches players until an admin approves it on the review screen (`/admin` in the web app).
- Two file shapes are accepted: our own (`category`, `difficulty`, `question`, `correct`, `incorrect[]`, optional `explanation`) and the Open Trivia DB format.
- Duplicate questions are skipped, and bad rows are reported without stopping the rest.
- Drafts and rejected questions are never served. Only published ones are.

Put your question files in `database/question-bank/` and import them from there. Category must be one of `general-knowledge`, `crypto`, `football` or `history`, and difficulty one of `easy`, `medium` or `hard`.

Questions imported from Open Trivia DB are under [CC BY-SA 4.0](https://creativecommons.org/licenses/by-sa/4.0/). Credit them somewhere players can see, and keep them tagged `import` (the importer does this) so they can be told apart from your own.

## API

Send the token as `Authorization: Bearer <token>`. Errors are JSON: validation failures use Laravel's `errors` object; game errors use `{ "error": "<code>", "message": "..." }`.

| Endpoint | Auth | Purpose |
|---|---|---|
| `POST /api/auth/register` | none | Create a player, returns a token |
| `POST /api/auth/login` | none (10 per minute) | Returns a token |
| `POST /api/auth/logout` | token | Revoke the current token |
| `GET /api/me` | token | Current player: xp, level, points, is_admin |
| `PATCH /api/me` | token (10 per minute) | Change your `username`: 3 to 20 letters, numbers, `-` or `_`, saved in lowercase |
| `GET /api/categories` | none | Categories with live question counts |
| `POST /api/sessions/start` | token | Begin a round in a category |
| `GET /api/sessions/active` | token | Resume the round in progress, or `null` |
| `POST /api/sessions/{id}/answer` | token | Submit an answer, get the result and next question |
| `POST /api/sessions/{id}/finish` | token | Leave early; score so far is kept |
| `GET /api/admin/stats` | admin | Question counts per category and status |
| `GET /api/admin/questions` | admin | List and filter (`status`, `category`, `difficulty`, `search`, `page`) |
| `PATCH /api/admin/questions/{id}` | admin | Edit text, difficulty, explanation, options, status |
| `POST /api/admin/questions/bulk-status` | admin | Approve, reject or restore many at once |

## Game rules

Every number is in `config/game.php`, so balancing needs no code change.

- A round starts with a 60s bank and ends at zero.
- Correct: +2s, +3.5s or +5s by difficulty, and 10, 20 or 30 base points. Wrong: -3s and the combo resets.
- Combo: the multiplier rises by 1 for every 3 correct in a row, up to x5.
- In the final 10 seconds, correct answers score double.
- Difficulty rises with correct answers: medium from 5, hard from 12.
- A round ends on time-up, quitting, answering every question in the category, or 150 questions.
- On finish: XP equals the score, points equal the score divided by 10, and level n needs 100 x (n-1)^2 XP.

How it is protected:

- The response never says which option is right until after answering (with instant feedback on, it carries a hash the browser can check a pick against; see `INSTANT_FEEDBACK`).
- The next question is sent ahead so the browser can show it the instant an answer is tapped (`PREFETCH_NEXT`). Its clock starts when that answer reaches the server.
- The server owns the clock and ignores client time: each question is timed from when the previous answer arrived to when this one arrives. A 500ms allowance covers network delay.
- A question can be answered once per round; replays and options from other questions are rejected.
- Answers faster than 400ms are flagged in `session_answers.flagged` for review.
- One active round per player, and payout happens exactly once inside a locked transaction.

## Configuration

Standard Laravel `.env` settings, plus:

| Variable | Purpose |
|---|---|
| `CORS_ALLOWED_ORIGINS` | Addresses allowed to call the API from a browser, comma separated, no trailing slash. Default `http://localhost:5173`. Required in production. |
| `PREFETCH_NEXT` | Send the next question ahead: `all` (default), `free` (not in staked games) or `off`. |
| `INSTANT_FEEDBACK` | Let the browser mark a pick right or wrong on the tap: `all` (default), `free` or `off`. Without it, the time gained or lost still waits for the server. |
| `GAME_CACHE_STORE` | Where questions, category names and "online" marks are cached. Default `file` (local, no database round trip). |
| `CACHE_LIMITER_STORE` | Where request throttle counters live. Default `file`. |
| `SANCTUM_TRACK_LAST_USED` | Write the token's `last_used_at` on every request. Default `false` (saves a database write per request). |

### Speed: keep the server next to its database

Each answer makes about 7 database round trips (it used to be about 20). If the API and the database are in different regions, each one crosses that distance, so put them together: for example a Render service in Ohio for a Neon database in `us-east-2`, or move both to Frankfurt to be closer to players in West Africa. Use Neon's pooled connection host (the one with `-pooler` in its name).

To check, open the browser's DevTools, Network tab, click an `answer` request and look at Timing: the `Server-Timing` entry shows the server's total time, the database time and the number of queries.

## Deploying

On any host (for example Laravel Cloud):

```bash
composer install --no-dev --optimize-autoloader
php artisan migrate --force
```

Set `APP_ENV=production`, `APP_DEBUG=false`, a real `APP_KEY`, the database settings, and `CORS_ALLOWED_ORIGINS` to the web app's address.

**Seed carefully.** `php artisan migrate --seed` also loads starter questions. In production, create only the categories:

```bash
php artisan db:seed --class=CategorySeeder --force
```

then import and approve your real questions.

**History** adds itself: on a database that already has categories, `php artisan migrate --force` creates the category and publishes its 40 questions.

## 1v1 duels

Players pick a category and join a queue. The server pairs players with similar ratings (a window that starts at 150 points and widens by 50 every 5 seconds of waiting), gives both the same questions in the same order, and runs a separate Time Bank for each. Higher score wins, correct answers break ties. Elo ratings move (K=32) and the winner gets a bonus. All numbers are in the `duel` section of `config/game.php`.

Endpoints (all need a token): `POST /api/duels/queue`, `DELETE /api/duels/queue`, `GET /api/duels/active`, `GET /api/duels/{id}`, `POST /api/duels/{id}/answer`, `POST /api/duels/{id}/leave`.

**Duels work with no extra setup.** The web app polls `GET /api/duels/active` and `GET /api/duels/{id}` about every 1.2 seconds, which also keeps matchmaking moving. Run the migrations and you are done.

### Optional: instant updates with Reverb

WebSockets only make duels feel faster (the opponent's score appears immediately instead of within a second). If they are not set up, nothing breaks.

```bash
php artisan install:broadcasting      # choose Reverb; this creates config/broadcasting.php and config/reverb.php
php artisan reverb:start              # run this as a long-lived process on the server
```

1. `install:broadcasting` may overwrite `routes/channels.php`. Keep the `duel.{id}` channel from this repo (it only lets the two players listen).
2. Players log in with bearer tokens, so the channel auth route must accept them. In `bootstrap/app.php`, register broadcasting like this:

```php
->withBroadcasting(
    __DIR__.'/../routes/channels.php',
    ['prefix' => 'api', 'middleware' => ['api', 'auth:sanctum']],
)
```

3. Set `BROADCAST_CONNECTION=reverb` and the `REVERB_*` values in `.env`.
4. In the web app set `VITE_REVERB_APP_KEY`, `VITE_REVERB_HOST`, `VITE_REVERB_PORT` and `VITE_REVERB_SCHEME` (see its `.env.example`) and rebuild.

The socket carries no game data, only a "something changed" nudge; the web app then fetches its own view from the API, so a player can never receive the opponent's question through it.

## Tournaments

A daily, a weekly and a monthly tournament are open at all times. Each runs on one category that rotates every period (so each board has the whole player base on it), with one fixed list of questions that everyone gets in the same order. Players have a limited number of attempts (3, 5 and 10), the best attempt counts, and ties go to whoever reached the score first. When a tournament ends, the prize pool (in points) is split by rank among the top 10. Nothing is paid unless at least 3 players scored, which stops one person farming a pool. Tournament rounds earn XP but no points of their own. Periods start at midnight in `TOURNAMENT_TIMEZONE` (default `Africa/Lagos`, weeks start Monday). Pools, attempts and shares are in the `tournament` section of `config/game.php`.

Endpoints (token needed): `GET /api/tournaments`, `GET /api/tournaments/{id}` (with leaderboard), `POST /api/tournaments/{id}/play` (starts an attempt; the round is then played through the normal `/api/sessions/{id}/answer` endpoints).

**No scheduler is required.** Opening and closing happen the first time anyone loads the tournaments, so everything works after `php artisan migrate`. To also pay prizes on time when nobody is online, add this to `routes/console.php` and run the Laravel scheduler (`* * * * * php artisan schedule:run`, or `php artisan schedule:work` locally):

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('tournaments:tick')->everyMinute();
```

A category needs at least 20 live questions to host a tournament.

## Daily quests and streaks

Each player gets 3 quests a day, drawn from a pool in `config/game.php` (answer 20 questions, get 15 right, finish 3 rounds, a 6-answer combo, score 250 in one round, play a duel, play a tournament attempt). The set is stable for the day and changes at midnight in `GAME_TIMEZONE` (defaults to `TOURNAMENT_TIMEZONE`, then `Africa/Lagos`). Rewards are points, claimed by the player, and claiming all three adds a completion bonus. Unclaimed quests expire at midnight.

The **streak** counts consecutive days with at least one finished round. A round only counts if the player answered at least 3 questions (`quests.min_answers`), so opening and instantly quitting earns nothing. Bonus points are paid at 3, 7, 14 and 30 days, then every 30 days. Missing a day resets the streak; the best streak is kept.

Progress is added once when a round ends (solo, tournament attempt or duel), not on every answer, so answering stays fast. Nothing needs a scheduler: a player's quests are created the first time they are asked for.

Endpoints (token needed): `GET /api/quests` (today's quests and the streak), `POST /api/quests/{id}/claim`.

## Layout

```
app/Services/GameEngine.php          all round rules
app/Services/DuelEngine.php          matchmaking, duels, ratings
app/Services/TournamentService.php   tournaments, ranking, prizes
app/Services/QuestService.php        daily quests, streaks
app/Services/QuestionImporter.php    question file import
app/Http/Controllers/Api/            auth, categories, sessions, duels, tournaments, quests, admin
app/Http/Middleware/EnsureAdmin.php  admin-only guard
config/game.php                      every game number
config/cors.php                      cross-origin settings
database/question-bank/              your question files to import
tests/Feature/                       auth, accounts, importer, game, duels, tournaments, quests, admin
```

## Going live: accounts and email

**Password reset and email confirmation need working email.** Locally, `MAIL_MAILER=log` writes emails to `storage/logs/laravel.log`, which is enough to test. In production use a real provider (Resend, Postmark, Mailgun or any SMTP) and set the `MAIL_*` values in `.env`, plus `MAIL_FROM_ADDRESS`.

Settings to add to the production `.env`:

```
APP_URL=https://api.example.com            # the API's own address; confirmation links are built from it
FRONTEND_URL=https://play.example.com      # the web app; reset and confirmation links return here
CORS_ALLOWED_ORIGINS=https://play.example.com
REQUIRE_VERIFIED_EMAIL=true                # only after email sending works
TOURNAMENT_TIMEZONE=Africa/Lagos
```

- **Forgot password:** `POST /api/auth/forgot-password`, then `POST /api/auth/reset-password`. The email links to `FRONTEND_URL/reset-password?token=...&email=...`. A reset signs the player out everywhere. The forgot endpoint answers the same whether or not the email has an account.
- **Email confirmation:** a link is sent on sign-up. `POST /api/auth/email/resend` sends it again. With `REQUIRE_VERIFIED_EMAIL=true`, unconfirmed players can play solo and browse, but cannot join duels or tournaments, which keeps throwaway accounts away from prizes.
- **Behind a proxy or load balancer** (Laravel Cloud and most hosts), confirmation links are signed for the public address. If a link says "invalid signature", make sure the app trusts the proxy (`->trustProxies(at: '*')` in `bootstrap/app.php`) and that `APP_URL` is the exact public address with `https`.
- **Rate limits:** sign-in and sign-up 10 per minute, reset request 5, confirmation resend 3, per address.

## Leaderboard and player profiles

`GET /api/leaderboard?period=week|month|all|duels` returns the top 50 and your own standing (`me`). Week and month add up the XP of rounds finished since Monday or the 1st (in `GAME_TIMEZONE`); all time is total XP; duels is the rating, for players with at least one duel. Ties go to the older account. `GET /api/players/{username}` returns a public profile (no email or points balance). Both need a token.

## Achievements and badges

Badges live in `config('game.achievements')`: a key, title, description, icon, metric, target and one-time points reward. Add or tune one by editing that list; no migration is needed. Never rename a key players already hold. They are checked when a round ends, a duel ends and a quest is claimed, and the reward is added to the player's points once (the table has a unique key on player and badge).

`GET /api/achievements` lists every badge with progress; `POST /api/achievements/seen` clears the "new" flag. Public profiles (`GET /api/players/{username}`) include the badges a player holds.

## Public pages: players online and the contact form

`GET /api/stats` (no login) returns players online, total players, live questions and finished rounds, cached for 30 seconds. A player counts as online if they made any request in the last `game.presence_window_minutes` (5); the `TrackPresence` middleware records that at most once a minute per player. `POST /api/contact` (no login, 5 per minute per address) saves a message; admins read them with `GET /api/admin/messages`. Set `CONTACT_TO_ADDRESS` to also email each message to your team (needs working `MAIL_*` settings; a mail failure never loses the message).

## Wallet login (no email or password)

Players are never asked to sign up. Everyone starts as a **guest** (`POST /api/auth/guest`) who can play solo.
Connecting a Solana wallet (`POST /api/auth/wallet/nonce`, then `POST /api/auth/wallet/verify` with the base64 ed25519
signature of the returned message) turns the guest into a full player and keeps their solo progress. Duels and
tournament play need a wallet (`wallet_required` 403 otherwise).

Environment variables:

- `ADMIN_WALLETS=addr1,addr2` makes those wallets admins when they connect. `php artisan admin:make <wallet> --revoke` removes one.
- `REQUIRE_WALLET=true` (default) gates duels and tournaments. `PASSWORD_AUTH=false` (default) keeps email sign-in off.
- Needs PHP's `sodium` extension (bundled with PHP 8.4 in the Docker image) and a migration: `php artisan migrate`.

## Stakes, prize rooms and fees

Money is an **in-app balance** (`users.balance`, whole coin units) with a full history in `ledger_entries`.
Only `App\Services\Ledger` changes a balance. Deposits and withdrawals are not connected yet: until they are,
add test coins with `php artisan wallet:credit <wallet> <amount>`. Set `COIN_SYMBOL` (and `VITE_COIN_SYMBOL` on Vercel) to your coin's ticker.

- **1v1 duels:** both players stake the same amount. The stake is only **held** while searching, and leaving the queue returns all of it. Once an opponent is found, walking away forfeits the stake to the other player. The **10% fee is taken from each stake when the duel ends** (win, loss, forfeit or draw), and the winner takes the rest. A draw returns each stake minus its fee.
- **Prize rooms** (`/api/rooms`): 5 to 10 players, same stake, one round each on the same questions. The stake is **held** on joining and **nothing is charged** until the room has been played. Leaving before it starts, or a room that never starts, returns the whole stake with no fee. Once it has started, leaving forfeits the stake. A room starts when it is full, or when its timer ends (120 s) with at least the minimum. When the room closes, the **5% fee** is taken and the rest of the pool is shared **50% / 30% / 20%** to 1st / 2nd / 3rd (rounding left-overs go to 1st). If fewer than 2 players actually scored, everyone gets their whole stake back and no fee is taken.
- **Admin:** `/admin/settings` in the app changes the minimum and maximum players. New rooms use the new numbers; rooms already open keep theirs.
- Fees, stakes, timers and shares live in `config/game.php` (`stakes`, `duel_fee_percent`, `rooms`).
- `php artisan tournaments:tick` (already in the README for tournaments) now also moves rooms along and releases stakes held by players who left the duel queue. Rooms also advance on any request, so no scheduler is strictly needed.
- The free daily/weekly/monthly tournaments are unchanged (points prizes, no stake).

Real coins: the plan is a treasury wallet first (players deposit your Solana token to it, the server credits balances; withdrawals are sent from it), then an on-chain escrow program later. Until then nothing here moves real tokens.

## Tournaments or rooms

Free tournaments (daily, weekly, monthly, points prizes) and staked prize rooms are separate things. In **Competition settings** (`/admin/settings`) an admin picks what the lobby offers: *Prize rooms*, *Tournaments* or *Both* (default; `COMPETITION_MODE` sets the starting value). The off one disappears from the lobby and its endpoints answer `tournaments_off` / `rooms_off`. Rooms already running still finish and pay out.
