<?php

namespace App\Http\Controllers\Api;

use App\Enums\QuestionStatus;
use App\Http\Controllers\Controller;
use App\Models\GameSession;
use App\Models\Question;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class PublicStatsController extends Controller
{
    /** Numbers for the home page. Public, so only totals: nothing about any one player. */
    public function index(): JsonResponse
    {
        $data = Cache::remember('public-stats', 30, function () {
            $window = (int) config('game.presence_window_minutes', 5);

            return [
                'players_online' => User::where('last_seen_at', '>=', now()->subMinutes($window))->count(),
                'players_total' => User::count(),
                'questions_total' => Question::where('status', QuestionStatus::Published->value)->count(),
                'rounds_played' => GameSession::where('status', 'finished')->count(),
            ];
        });

        return response()->json(['data' => $data]);
    }
}
