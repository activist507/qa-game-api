<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AchievementController;
use App\Http\Controllers\Api\AdminMessageController;
use App\Http\Controllers\Api\AdminQuestionController;
use App\Http\Controllers\Api\AdminEarningsController;
use App\Http\Controllers\Api\ReferralController;
use App\Http\Controllers\Api\AdminSettingsController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\ContactController;
use App\Http\Controllers\Api\DuelController;
use App\Http\Controllers\Api\GameSessionController;
use App\Http\Controllers\Api\LeaderboardController;
use App\Http\Controllers\Api\PublicStatsController;
use App\Http\Controllers\Api\QuestController;
use App\Http\Controllers\Api\RoomController;
use App\Http\Controllers\Api\WalletController;
use App\Http\Controllers\Api\TournamentController;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Controllers\Api\WalletAuthController;
use App\Http\Middleware\PasswordAuthEnabled;
use App\Http\Middleware\RequireVerifiedEmail;
use App\Http\Middleware\RequireWallet;
use App\Http\Middleware\ServerTiming;
use App\Http\Middleware\SlideSession;
use App\Http\Middleware\TrackPresence;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function () {
    // Wallet login. Guests get a solo-only account; signing a message with a wallet upgrades it.
    Route::post('guest', [WalletAuthController::class, 'guest'])->middleware('throttle:20,1');
    Route::post('wallet/nonce', [WalletAuthController::class, 'nonce'])->middleware('throttle:30,1');
    Route::post('wallet/verify', [WalletAuthController::class, 'verify'])->middleware('throttle:20,1');

    // Email and password are off by default (PASSWORD_AUTH=true brings them back).
    Route::post('register', [AuthController::class, 'register'])->middleware([PasswordAuthEnabled::class, 'throttle:10,1']);
    Route::post('login', [AuthController::class, 'login'])->middleware([PasswordAuthEnabled::class, 'throttle:10,1']);
    Route::post('logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');

    Route::post('forgot-password', [AccountController::class, 'forgotPassword'])->middleware('throttle:5,1,forgot');
    Route::post('reset-password', [AccountController::class, 'resetPassword'])->middleware('throttle:10,1,reset');
    Route::post('email/resend', [AccountController::class, 'resendVerification'])->middleware(['auth:sanctum', 'throttle:3,1,resend']);
    // The link in the confirmation email. Signed, so it cannot be forged; the name is what Laravel's email uses.
    Route::get('verify-email/{id}/{hash}', [AccountController::class, 'verifyEmail'])
        ->middleware(['signed', 'throttle:20,1'])
        ->whereNumber('id')
        ->name('verification.verify');
});

Route::get('categories', [CategoryController::class, 'index']);

// Public pages: the live numbers on the home page and the contact form.
Route::get('stats', [PublicStatsController::class, 'index'])->middleware('throttle:60,1');
Route::post('contact', [ContactController::class, 'store'])->middleware('throttle:5,1,contact');

Route::middleware([ServerTiming::class, 'auth:sanctum', SlideSession::class, TrackPresence::class])->group(function () {
    Route::get('me', [AuthController::class, 'me']);
    // The third value gives a limit its own counter. Without it, every limit for a player shares one.
    Route::patch('me', [AccountController::class, 'updateProfile'])->middleware('throttle:10,1,rename');

    Route::prefix('leaderboard')->middleware('throttle:60,1')->group(function () {
        Route::get('/', [LeaderboardController::class, 'index']);
    });
    Route::get('players/{username}', [LeaderboardController::class, 'player'])->where('username', '[A-Za-z0-9_.\-]+')->middleware('throttle:60,1');

    Route::prefix('achievements')->middleware('throttle:60,1')->group(function () {
        Route::get('/', [AchievementController::class, 'index']);
        Route::post('seen', [AchievementController::class, 'seen']);
    });

    Route::prefix('quests')->middleware('throttle:60,1')->group(function () {
        Route::get('/', [QuestController::class, 'index']);
        Route::post('{quest}/claim', [QuestController::class, 'claim'])->whereNumber('quest');
    });

    Route::prefix('sessions')->middleware('throttle:120,1')->group(function () {
        Route::post('start', [GameSessionController::class, 'start']);
        Route::get('active', [GameSessionController::class, 'active']);
        Route::post('{session}/answer', [GameSessionController::class, 'answer']);
        Route::post('{session}/finish', [GameSessionController::class, 'finish']);
    });

    Route::prefix('tournaments')->middleware('throttle:120,1')->group(function () {
        Route::get('/', [TournamentController::class, 'index']);
        Route::get('{tournament}', [TournamentController::class, 'show'])->whereNumber('tournament');
        Route::post('{tournament}/join', [TournamentController::class, 'join'])->whereNumber('tournament')->middleware([RequireWallet::class, RequireVerifiedEmail::class]);
        Route::post('{tournament}/leave', [TournamentController::class, 'leave'])->whereNumber('tournament')->middleware(RequireWallet::class);
        Route::post('{tournament}/play', [TournamentController::class, 'play'])->whereNumber('tournament')->middleware([RequireWallet::class, RequireVerifiedEmail::class]);
    });

    Route::get('referrals', [ReferralController::class, 'show'])->middleware(RequireWallet::class);
    Route::get('wallet', [WalletController::class, 'show'])->middleware('throttle:60,1');
    Route::get('settings', [WalletController::class, 'settings'])->middleware('throttle:60,1');

    // Prize rooms: staked, 5 to 10 players (admin-adjustable). Viewing is open to everyone signed in; joining needs a wallet.
    Route::prefix('rooms')->middleware('throttle:240,1')->group(function () {
        Route::get('/', [RoomController::class, 'index']);
        Route::post('join', [RoomController::class, 'join'])->middleware([RequireWallet::class, RequireVerifiedEmail::class]);
        Route::get('{room}', [RoomController::class, 'show'])->whereNumber('room');
        Route::post('{room}/leave', [RoomController::class, 'leave'])->whereNumber('room')->middleware(RequireWallet::class);
        Route::post('{room}/play', [RoomController::class, 'play'])->whereNumber('room')->middleware(RequireWallet::class);
    });

    Route::prefix('duels')->middleware('throttle:240,1')->group(function () {
        Route::post('queue', [DuelController::class, 'join'])->middleware([RequireWallet::class, RequireVerifiedEmail::class]);
        Route::delete('queue', [DuelController::class, 'leaveQueue']);
        Route::get('active', [DuelController::class, 'active']);
        Route::get('{duel}', [DuelController::class, 'show'])->whereNumber('duel');
        Route::post('{duel}/answer', [DuelController::class, 'answer'])->whereNumber('duel');
        Route::post('{duel}/leave', [DuelController::class, 'leave'])->whereNumber('duel');
    });
});

// Question review: admins only.
Route::middleware(['auth:sanctum', EnsureAdmin::class])->prefix('admin')->group(function () {
    Route::get('stats', [AdminQuestionController::class, 'stats']);
    Route::get('settings', [AdminSettingsController::class, 'show']);
    Route::put('settings/rooms', [AdminSettingsController::class, 'updateRooms']);
    Route::put('settings/wallet', [AdminSettingsController::class, 'updateWallet']);
    Route::put('settings/mode', [AdminSettingsController::class, 'updateMode']);
    Route::put('settings/stakes', [AdminSettingsController::class, 'updateStakes']);
    Route::put('settings/referral', [AdminSettingsController::class, 'updateReferral']);
    Route::get('earnings', [AdminEarningsController::class, 'show']);
    Route::get('earnings/export', [AdminEarningsController::class, 'csv']);
    Route::put('settings/tournaments', [AdminSettingsController::class, 'updateTournaments']);
    Route::get('messages', [AdminMessageController::class, 'index']);
    Route::post('messages/{message}/read', [AdminMessageController::class, 'read'])->whereNumber('message');
    Route::get('questions', [AdminQuestionController::class, 'index']);
    Route::patch('questions/{question}', [AdminQuestionController::class, 'update']);
    Route::post('questions/bulk-status', [AdminQuestionController::class, 'bulkStatus']);
});
