<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ReferralService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReferralController extends Controller
{
    /** The player's invite code, who they have brought in, and what it has earned them. */
    public function show(Request $request, ReferralService $referrals): JsonResponse
    {
        return response()->json(['data' => $referrals->overview($request->user())]);
    }
}
