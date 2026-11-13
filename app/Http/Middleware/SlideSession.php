<?php

namespace App\Http\Middleware;

use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps a player signed in while they keep coming back: each visit pushes the token's expiry forward.
 * Only a token that has gone `game.session_days` without a single request expires.
 */
class SlideSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();

        // Only a token saved in the database has an expiry. Test doubles (Sanctum::actingAs) and
        // transient tokens do not, so leave those alone.
        if ($token instanceof PersonalAccessToken && $token->exists) {
            $days = (int) config('game.session_days');
            $expires = $token->expires_at;

            // To avoid a database write on every request, only extend once less than half the time is left.
            if (! $expires instanceof Carbon || $expires->lessThan(now()->addDays($days / 2))) {
                $token->forceFill(['expires_at' => now()->addDays($days)])->save();
            }
        }

        return $next($request);
    }
}
