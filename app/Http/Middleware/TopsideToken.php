<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Guards the read-only /api/topside routes (docs/app-api/TOPSIDE.md).
 *
 * One machine token, held only by Topside's server and sent as
 * "Authorization: Bearer <token>". It is not a user login and grants
 * nothing outside these routes.
 *
 * Off by default: with TOPSIDE_API_TOKEN unset the routes answer 404, so
 * deploying this code somewhere changes nothing until the token is set.
 */
class TopsideToken
{
    public function handle(Request $request, Closure $next)
    {
        $expected = (string) config('services.topside.token');
        if ($expected === '') {
            abort(404);
        }

        $given = (string) $request->bearerToken();
        if ($given === '' || !hash_equals($expected, $given)) {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        return $next($request);
    }
}
