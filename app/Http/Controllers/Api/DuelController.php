<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\GameException;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Duel;
use App\Models\DuelQueueEntry;
use App\Models\User;
use App\Services\DuelEngine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DuelController extends Controller
{
    public function __construct(private readonly DuelEngine $engine)
    {
    }

    /** Join the queue for a category. */
    public function join(Request $request): JsonResponse
    {
        $data = $request->validate([
            'category' => ['required', 'string'],
            'stake' => ['nullable', 'integer', 'min:0'],
        ]);
        $stake = (int) ($data['stake'] ?? 0);
        if (! app(\App\Services\StakeCatalog::class)->allows('duel', $stake)) {
            throw new GameException('invalid_stake', 'Pick one of the available stakes.', 422);
        }

        $category = Category::where('slug', $data['category'])->where('is_active', true)->first();
        if (! $category) {
            throw new GameException('unknown_category', 'That category does not exist.', 422);
        }

        return $this->snapshot($request->user(), $this->engine->join($request->user(), $category, $stake));
    }

    public function leaveQueue(Request $request): JsonResponse
    {
        $this->engine->leaveQueue($request->user());

        return response()->json(['data' => ['queue' => null, 'duel' => null]]);
    }

    /** Where the player stands: waiting in the queue, in a duel, or neither. Polling this also keeps matchmaking moving. */
    public function active(Request $request): JsonResponse
    {
        return $this->snapshot($request->user(), $this->engine->snapshotFor($request->user()));
    }

    public function show(Request $request, Duel $duel): JsonResponse
    {
        $this->authorizePlayer($request, $duel);

        return response()->json(['data' => $this->engine->stateFor($duel, $request->user())]);
    }

    public function answer(Request $request, Duel $duel): JsonResponse
    {
        $this->authorizePlayer($request, $duel);

        $data = $request->validate([
            'question_id' => ['required', 'integer'],
            'option_id' => ['required', 'integer'],
        ]);

        $out = $this->engine->answer($request->user(), $duel, (int) $data['question_id'], (int) $data['option_id']);
        $this->engine->broadcast($duel);

        return response()->json(['data' => $out]);
    }

    public function leave(Request $request, Duel $duel): JsonResponse
    {
        $this->authorizePlayer($request, $duel);

        $this->engine->leave($request->user(), $duel);
        $this->engine->broadcast($duel);

        return response()->json(['data' => $this->engine->stateFor($duel, $request->user())]);
    }

    /** @param array{duel: ?Duel, entry: ?DuelQueueEntry} $snap */
    private function snapshot(User $user, array $snap): JsonResponse
    {
        $queue = null;
        if ($snap['entry']) {
            $waited = max(0, now()->timestamp - $snap['entry']->queued_at->timestamp);
            $queue = [
                'category' => Category::whereKey($snap['entry']->category_id)->value('slug'),
                'stake' => (int) $snap['entry']->stake,
                'waited_seconds' => $waited,
                'rating' => (int) $snap['entry']->rating,
                'rating_window' => $this->engine->windowAfter($waited),
            ];
        }

        return response()->json(['data' => [
            'queue' => $queue,
            // activeDuelFor/snapshotFor already settled anything that timed out.
            'duel' => $snap['duel'] ? $this->engine->stateFor($snap['duel'], $user, refresh: false) : null,
        ]]);
    }

    private function authorizePlayer(Request $request, Duel $duel): void
    {
        // 404, so other people's duel ids are not even confirmed to exist.
        abort_unless($this->engine->isPlayer($duel, $request->user()), 404);
    }
}
