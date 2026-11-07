<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DailyQuest;
use App\Services\QuestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class QuestController extends Controller
{
    public function __construct(private readonly QuestService $quests)
    {
    }

    /** Today's quests and the player's streak. */
    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->quests->overview($request->user())]);
    }

    public function claim(Request $request, DailyQuest $quest): JsonResponse
    {
        // 404, so other players' quest ids are not even confirmed to exist.
        abort_unless((int) $quest->user_id === (int) $request->user()->id, 404);

        $paid = $this->quests->claim($request->user(), $quest);

        return response()->json(['data' => $paid + ['overview' => $this->quests->overview($request->user()->fresh())]]);
    }
}
