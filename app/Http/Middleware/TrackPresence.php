<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Notes that a signed-in player is around, for the "players online" count.
 * Any request counts (the game polls constantly), but the database is written to at most once a
 * minute per player so this adds no real load. Used by class name on the routes, so no bootstrap changes.
 */
class TrackPresence
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // Local cache (config game.cache_store): checking it costs no database round trip.
        if ($user && Cache::store(config('game.cache_store'))->add('seen:'.$user->id, 1, 60)) {
            // toBase(): a plain column update, so updated_at is not touched.
            User::whereKey($user->id)->toBase()->update(['last_seen_at' => now()]);
        }

        return $next($request);
    }
}
