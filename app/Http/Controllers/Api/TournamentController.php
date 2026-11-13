<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tournament;
use App\Services\GameEngine;
use App\Services\RoomService;
use App\Services\TournamentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TournamentController extends Controller
{
    public function __construct(
        private readonly TournamentService $tournaments,
        private readonly GameEngine $games,
    ) {
    }

    /** What is open now, plus the most recent finished one of each type (with the player's result). */
    public function index(Request $request): JsonResponse
    {
        // When an admin has switched tournaments off, nothing is listed (finished results are hidden too).
        if (app(RoomService::class)->mode() === 'rooms') {
            return response()->json(['data' => ['open' => [], 'closed' => []]]);
        }

        $this->tournaments->tick();

        $open = Tournament::whereNull('settled_at')->where('type', 'not like', 'room-%')->orderBy('ends_at')->get();
        $closed = Tournament::whereNotNull('settled_at')->where('type', 'not like', 'room-%')->orderByDesc('id')->limit(12)->get()->unique('type')->values();

        return response()->json(['data' => [
            'open' => $open->map(fn ($t) => $this->tournaments->summary($t, $request->user()))->values(),
            'closed' => $closed->map(fn ($t) => $this->tournaments->summary($t, $request->user()))->values(),
        ]]);
    }

    public function show(Request $request, Tournament $tournament): JsonResponse
    {
        $this->tournaments->tick();
        $tournament->refresh();

        $summary = $this->tournaments->summary($tournament, $request->user());

        return response()->json(['data' => $summary + ['leaderboard' => $this->tournaments->leaderboard($tournament)]]);
    }

    /** Pay the stake and join a staked tournament. */
    public function join(Request $request, Tournament $tournament): JsonResponse
    {
        $this->tournaments->join($request->user(), $tournament);

        return response()->json(['data' => $this->tournaments->summary($tournament->refresh(), $request->user())], 201);
    }

    /** Leave a staked tournament that has not started yet. */
    public function leave(Request $request, Tournament $tournament): JsonResponse
    {
        $this->tournaments->leave($request->user(), $tournament);

        return response()->json(['data' => $this->tournaments->summary($tournament->refresh(), $request->user())]);
    }

    /** Start one attempt. The first attempt enters the player automatically. */
    public function play(Request $request, Tournament $tournament): JsonResponse
    {
        $session = $this->tournaments->play($request->user(), $tournament);

        return response()->json(['data' => $this->games->state($session)], 201);
    }
}
