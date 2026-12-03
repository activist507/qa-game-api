<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Exceptions\GameException;
use App\Models\Category;
use App\Models\Room;
use App\Services\GameEngine;
use App\Services\RoomService;
use App\Services\StakeCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RoomController extends Controller
{
    public function __construct(
        private readonly RoomService $rooms,
        private readonly GameEngine $games,
    ) {
    }

    /** The player's current room, rooms they can join, and how their last few ended. */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->rooms->tick();

        $mine = $this->rooms->activeRoomFor($user);
        $recent = Room::whereIn('status', ['settled', 'cancelled'])
            ->whereHas('players', fn ($q) => $q->where('user_id', $user->id))
            ->latest('id')->limit(5)->get();

        return response()->json(['data' => [
            'mine' => $mine ? $this->rooms->summary($mine, $user) : null,
            'open' => $this->rooms->joinable()->map(fn ($r) => $this->rooms->summary($r, $user))->values(),
            'recent' => $recent->map(fn ($r) => $this->rooms->summary($r, $user))->values(),
            'stakes' => app(StakeCatalog::class)->active('room'),
            'limits' => $this->rooms->limits(),
            'fee_percent' => (int) config('game.rooms.fee_percent'),
            'prize_shares' => config('game.rooms.prize_shares'),
        ]]);
    }

    public function join(Request $request): JsonResponse
    {
        $data = $request->validate([
            'stake' => ['required', 'integer', 'min:0'],
            'category' => ['required', 'string'],
        ]);

        $category = Category::where('slug', $data['category'])->where('is_active', true)->first();
        if (! $category) {
            throw new GameException('unknown_category', 'That category does not exist.', 422);
        }

        $room = $this->rooms->join($request->user(), (int) $data['stake'], $category);

        return response()->json(['data' => $this->rooms->summary($room, $request->user())], 201);
    }

    public function show(Request $request, Room $room): JsonResponse
    {
        $this->rooms->tick();

        return response()->json(['data' => $this->rooms->summary($room->refresh(), $request->user())]);
    }

    public function leave(Request $request, Room $room): JsonResponse
    {
        $this->rooms->leave($request->user(), $room);

        return response()->json(['data' => ['left' => true]]);
    }

    public function play(Request $request, Room $room): JsonResponse
    {
        $session = $this->rooms->play($request->user(), $room);

        return response()->json(['data' => $this->games->state($session)], 201);
    }
}
