<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\LeaderboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LeaderboardController extends Controller
{
    public function __construct(private LeaderboardService $service)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $period = (string) $request->query('period', 'week');
        if (! in_array($period, LeaderboardService::PERIODS, true)) {
            return response()->json(['message' => 'Unknown leaderboard.'], 422);
        }

        return response()->json(['data' => $this->service->board($period, $request->user())]);
    }

    public function player(string $username): JsonResponse
    {
        $user = User::whereRaw('LOWER(username) = ?', [strtolower($username)])->first();
        abort_if(! $user, 404, 'That player does not exist.');

        return response()->json(['data' => $this->service->profile($user)]);
    }
}
