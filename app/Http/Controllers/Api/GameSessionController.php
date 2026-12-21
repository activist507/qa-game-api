<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\GameException;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\GameSession;
use App\Services\GameEngine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GameSessionController extends Controller
{
    public function __construct(private readonly GameEngine $engine)
    {
    }

    /** Start a round in a category the player picked. */
    public function start(Request $request): JsonResponse
    {
        $data = $request->validate(['category' => ['required', 'string']]);

        $category = Category::where('slug', $data['category'])->where('is_active', true)->first();
        if (! $category) {
            throw new GameException('unknown_category', 'That category does not exist.', 422);
        }

        $session = $this->engine->start($request->user(), $category);

        return response()->json(['data' => $this->engine->state($session)], 201);
    }

    /** The round in progress (or just-ended, if time ran out while away). Null if there is none. */
    public function active(Request $request): JsonResponse
    {
        $session = $this->engine->activeFor($request->user());

        return response()->json(['data' => $session ? $this->engine->state($session) : null]);
    }

    public function answer(Request $request, GameSession $session): JsonResponse
    {
        // Noted first: the player is timed up to the moment the answer got here, not however long
        // it then waits for the database.
        $arrivedMs = $this->engine->nowMs();

        $this->authorizeOwner($request, $session);

        $data = $request->validate([
            'question_id' => ['required', 'integer'],
            'option_id' => ['required', 'integer'],
        ]);

        return response()->json([
            'data' => $this->engine->inTurn(fn () => $this->engine->answer($session, (int) $data['question_id'], (int) $data['option_id'], $arrivedMs)),
        ]);
    }

    /** Leave a round early. The score earned so far is kept. */
    public function finish(Request $request, GameSession $session): JsonResponse
    {
        $this->authorizeOwner($request, $session);

        return response()->json(['data' => $this->engine->state($this->engine->quit($session))]);
    }

    private function authorizeOwner(Request $request, GameSession $session): void
    {
        // 404 rather than 403, so other players' round ids are not even confirmed to exist.
        abort_unless((int) $session->user_id === (int) $request->user()->id, 404);
        // Duel runs are played through /api/duels, never the solo endpoints.
        abort_if($session->duel_id !== null, 404);
    }
}
