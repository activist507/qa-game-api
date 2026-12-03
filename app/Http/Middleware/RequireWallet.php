<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Duels and tournaments are for players who connected a wallet. Guests can only play solo. */
class RequireWallet
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (config('game.require_wallet') && app(\App\Services\WalletMode::class)->live() && $user && ($user->is_guest || ! $user->wallet_address)) {
            return response()->json([
                'error' => 'wallet_required',
                'message' => 'Connect your wallet to play duels and tournaments.',
            ], 403);
        }

        return $next($request);
    }
}
