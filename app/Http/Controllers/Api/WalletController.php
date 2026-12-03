<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LedgerEntry;
use App\Services\RoomService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WalletController extends Controller
{
    /** What the lobby should offer right now, so the app can show the right tiles. */
    public function settings(RoomService $rooms): JsonResponse
    {
        return response()->json(['data' => [
            'wallet_live' => app(\App\Services\WalletMode::class)->live(),
            'competition_mode' => $rooms->mode(),
            'rooms' => $rooms->limits(),
            // Shown on the public pages, so what they promise always matches what the server does.
            'fees' => [
                'duel_percent' => (int) config('game.duel_fee_percent'),
                'room_percent' => (int) config('game.rooms.fee_percent'),
                'tournament_percent' => (int) config('game.tournament.fee_percent'),
            ],
            'prize_shares' => (array) config('game.rooms.prize_shares'),
            'referral_percent' => app(\App\Services\WalletMode::class)->live() ? app(\App\Services\ReferralService::class)->percent() : 0,
        ]]);
    }

    /** The player's in-app balance, the stakes on offer and their recent money history. */
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        $history = LedgerEntry::where('user_id', $user->id)->orderByDesc('id')->limit(30)->get()
            ->map(fn ($e) => [
                'id' => $e->id,
                'type' => $e->type,
                'amount' => (int) $e->amount,
                'balance_after' => $e->balance_after === null ? null : (int) $e->balance_after,
                'note' => $e->note,
                'at' => $e->created_at?->toIso8601String(),
            ]);

        return response()->json(['data' => [
            'balance' => (int) $user->fresh()->balance,
            'symbol' => config('game.coin.symbol'),
            'stakes' => ['duel' => app(\App\Services\StakeCatalog::class)->active('duel'), 'room' => app(\App\Services\StakeCatalog::class)->active('room')],
            'fees' => ['duel_percent' => (int) config('game.duel_fee_percent'), 'room_percent' => (int) config('game.rooms.fee_percent')],
            'history' => $history,
        ]]);
    }
}
