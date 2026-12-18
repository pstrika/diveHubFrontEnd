<?php

namespace App\Http\Middleware;

use App\Support\TopsideSettings;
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
 * The token is read from the environment on every request (see
 * TopsideSettings), so changing the setting takes effect at once.
 */
class TopsideToken
{
    public function handle(Request $request, Closure $next)
    {
        if (TopsideSettings::token() === '') {
            // Not abort(404): that renders the whole public "page not found"
            // page for a caller that did not ask for JSON.
            return response()->json(['message' => 'Not found.'], 404);
        }
        if (!self::accepts($request)) {
            return response()->json(['message' => 'Unauthorized.'], 401);
        }

        return $next($request);
    }

    /** True when the request carries the configured token. Never true while no token is configured. */
    public static function accepts(Request $request): bool
    {
        $expected = TopsideSettings::token();
        $given = (string) $request->bearerToken();

        return $expected !== '' && $given !== '' && hash_equals($expected, $given);
    }
}
