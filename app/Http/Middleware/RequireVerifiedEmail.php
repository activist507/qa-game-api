<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Competitive play (duels, tournaments) can require a confirmed email address, which
 * makes throwaway accounts much less useful for farming prizes. Off by default; turn it
 * on in production with REQUIRE_VERIFIED_EMAIL=true once the app can send email.
 */
class RequireVerifiedEmail
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (config('game.require_verified_email') && $user && ! $user->hasVerifiedEmail()) {
            return response()->json([
                'error' => 'email_not_verified',
                'message' => 'Confirm your email address to play duels and tournaments. Check your inbox for the link.',
            ], 403);
        }

        return $next($request);
    }
}
