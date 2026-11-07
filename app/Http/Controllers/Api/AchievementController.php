<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AchievementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AchievementController extends Controller
{
    public function __construct(private AchievementService $service)
    {
    }

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->service->overview($request->user())]);
    }

    /** Called once the badges page or results screen has shown the new unlocks. */
    public function seen(Request $request): JsonResponse
    {
        $this->service->markSeen($request->user());

        return response()->json(['data' => ['ok' => true]]);
    }
}
