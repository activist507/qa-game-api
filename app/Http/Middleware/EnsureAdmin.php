<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Lets only admins through. Used by class name on the admin routes, so no bootstrap changes are needed. */
class EnsureAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->is_admin) {
            return response()->json(['error' => 'forbidden', 'message' => 'Admins only.'], 403);
        }

        return $next($request);
    }
}
