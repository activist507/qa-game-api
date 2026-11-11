<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds a Server-Timing header: how long the server took, how much of that was the database,
 * and how many queries ran. Open the browser's DevTools, Network tab, click a request and look
 * at Timing: this shows whether a slow answer is the database, the server or just distance.
 * Costs almost nothing. Turn off with SERVER_TIMING=false.
 */
class ServerTiming
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('game.server_timing', true)) {
            return $next($request);
        }

        $start = defined('LARAVEL_START') ? (float) LARAVEL_START : microtime(true);
        $queries = 0;
        $dbMs = 0.0;
        DB::listen(function ($query) use (&$queries, &$dbMs) {
            $queries++;
            $dbMs += $query->time;
        });

        $response = $next($request);

        $response->headers->set('Server-Timing', sprintf('total;dur=%.1f, db;dur=%.1f;desc="%d queries"', (microtime(true) - $start) * 1000, $dbMs, $queries));

        return $response;
    }
}
