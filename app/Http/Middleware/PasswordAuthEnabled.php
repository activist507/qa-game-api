<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Email/password sign-up and sign-in are retired in favour of wallet login. */
class PasswordAuthEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('game.password_auth')) {
            return response()->json([
                'error' => 'password_auth_disabled',
                'message' => 'Email sign-in is turned off. Connect a wallet to sign in.',
            ], 404);
        }

        return $next($request);
    }
}
