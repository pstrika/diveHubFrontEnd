<?php

namespace App\Http\Middleware;

use App\Support\TopsideAuthorizeRequest;
use App\Support\TopsideSignature;
use App\Support\TopsideSignInPages;
use App\Support\TopsideSignInSettings;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Guards the two kinds of "Sign in with Divers Hub" route
 * (docs/app-api/TOPSIDE-SIGNIN.md).
 *
 * Both answer 404 while the feature is off (TopsideSignInSettings::enabled),
 * so deploying this code changes nothing until its settings are set.
 *
 * With the argument "authorize" it checks Topside's signed address before
 * the diver is asked to sign in (TopsideAuthorizeRequest).
 *
 * With the argument "exchange" it also checks Topside's signature on the
 * server-to-server call: the header X-Topside-Signature holds the HMAC of
 * "v1\n" plus the raw body, and the body's ts must be within five minutes.
 * The shared read token (TOPSIDE_API_TOKEN) is deliberately not accepted
 * here: it guards public listings only, never a diver's details.
 */
class TopsideSignInGate
{
    public const SIGNATURE_HEADER = 'X-Topside-Signature';
    public const EXCHANGE_CLOCK_SKEW = 300;

    public function handle(Request $request, Closure $next, string $kind = 'page')
    {
        if (!TopsideSignInSettings::enabled()) {
            return $kind === 'exchange'
                ? response()->json(['error' => 'not_found'], 404)
                : abort(404);
        }

        if ($kind === 'exchange' && !self::exchangeSigned($request)) {
            return response()->json(['error' => 'unauthorized'], 401);
        }

        // Checked before `auth`, so a diver who is sent to sign in first
        // comes back to a request already held in their session.
        if ($kind === 'authorize') {
            $why = null;
            $checked = TopsideAuthorizeRequest::check((string) $request->server('QUERY_STRING', ''), $request->session(), $why);
            if ($checked === null) {
                // The reason only: never the address or who is asking.
                Log::info('Topside sign-in request refused', ['why' => $why]);
                return TopsideSignInPages::problem(
                    'This link from the booking page did not work.',
                    'Go back to the booking page and press "Sign in with Divers Hub" again, or book as a guest.',
                    400
                );
            }
        }

        // The pages need a real Divers Hub account. Done here rather than by
        // the `auth` middleware because Laravel runs `auth` ahead of every
        // middleware not on its priority list, which would send a signed-out
        // diver to sign in before the request above was held.
        if ($kind !== 'exchange') {
            $user = $request->user();
            if ($user === null || !$user->isNotGuest()) {
                if ($request->isMethod('GET')) {
                    $request->session()->put('url.intended', $request->fullUrl());
                }
                return redirect()->route('login');
            }
        }

        return $next($request);
    }

    /** True when sign-in is on and the exchange body carries a good signature and a fresh ts. */
    public static function exchangeSigned(Request $request): bool
    {
        $body = (string) $request->getContent();
        $given = strtolower(trim((string) $request->header(self::SIGNATURE_HEADER)));
        if (strlen($body) > 2000 || !TopsideSignature::verify("v1\n" . $body, $given, TopsideSignInSettings::secret())) {
            return false;
        }
        $data = json_decode($body, true);
        $ts = is_array($data) ? ($data['ts'] ?? null) : null;
        if (!is_int($ts) && !(is_string($ts) && ctype_digit($ts))) {
            return false;
        }
        return abs(now()->getTimestamp() - (int) $ts) <= self::EXCHANGE_CLOCK_SKEW;
    }
}
