<?php

namespace App\Support;

use Illuminate\Contracts\Session\Session;

/**
 * Reads and checks the address Topside sends a diver to:
 * GET /topside/authorize?v=1&client=&operator=&hub_operator=&operator_name=&return=&state=&challenge=&ts=&sig=
 * (docs/app-api/TOPSIDE-SIGNIN.md, "1. Authorize").
 *
 * A request that passes is kept in the diver's Divers Hub session under its
 * state, so the ten-minute limit on ts applies to the first visit only: a
 * diver who has to sign in, or sign up and walk through the welcome steps,
 * is not timed out on the way back.
 */
final class TopsideAuthorizeRequest
{
    public const SESSION_KEY = 'topside_signin.requests';
    public const FIRST_VISIT_SECONDS = 600;
    public const FUTURE_SKEW_SECONDS = 120;
    private const KEEP_AT_MOST = 5;

    public const NAMES = ['v', 'client', 'operator', 'hub_operator', 'operator_name', 'return', 'state', 'challenge', 'ts', 'sig'];

    /**
     * The checked request, or null when it is not one Topside signed for
     * this Divers Hub. $why says which check failed, for the log only.
     *
     * @return array<string, string>|null
     */
    public static function check(string $queryString, Session $session, ?string &$why = null): ?array
    {
        $p = TopsideSignature::parseQuery($queryString);
        if ($p === null) {
            $why = 'unreadable';
            return null;
        }
        $names = array_keys($p);
        sort($names);
        $expected = self::NAMES;
        sort($expected);
        if ($names !== $expected) {
            $why = 'parameters';
            return null;
        }
        if (!self::wellFormed($p)) {
            $why = 'format';
            return null;
        }
        if (!TopsideSignature::verify(TopsideSignature::canonical($p), $p['sig'], TopsideSignInSettings::secret())) {
            $why = 'signature';
            return null;
        }
        // Checked after the signature, so these say nothing to someone guessing.
        if (!hash_equals(TopsideSignInSettings::client(), $p['client'])) {
            $why = 'client';
            return null;
        }
        if ($p['return'] !== TopsideSignInSettings::returnUrl()) {
            $why = 'return';
            return null;
        }

        $held = self::held($session, $p['state']);
        if ($held !== null && hash_equals($held['sig'], $p['sig'])) {
            return $p; // seen before in this session: no time limit now
        }

        $age = now()->getTimestamp() - (int) $p['ts'];
        if ($age > self::FIRST_VISIT_SECONDS || $age < -self::FUTURE_SKEW_SECONDS) {
            $why = 'old';
            return null;
        }

        self::hold($session, $p);
        return $p;
    }

    /** The request kept for this state, if any. */
    public static function held(Session $session, string $state): ?array
    {
        $all = $session->get(self::SESSION_KEY, []);
        return is_array($all) && isset($all[$state]) && is_array($all[$state]) ? $all[$state] : null;
    }

    public static function hold(Session $session, array $p): void
    {
        $all = $session->get(self::SESSION_KEY, []);
        $all = is_array($all) ? $all : [];
        unset($all[$p['state']]);
        $all[$p['state']] = $p;
        $session->put(self::SESSION_KEY, array_slice($all, -self::KEEP_AT_MOST, null, true));
    }

    public static function forget(Session $session, string $state): void
    {
        $all = $session->get(self::SESSION_KEY, []);
        if (is_array($all)) {
            unset($all[$state]);
            $session->put(self::SESSION_KEY, $all);
        }
    }

    /** The authorize address for a kept request, to come back to after signing in again. */
    public static function url(array $p): string
    {
        $q = [];
        foreach (self::NAMES as $name) {
            $q[$name] = (string) ($p[$name] ?? '');
        }
        return route('TopsideSignIn.authorize') . '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
    }

    /** The name the operator sent, trimmed. */
    public static function operatorName(array $p): string
    {
        return trim($p['operator_name']);
    }

    private static function wellFormed(array $p): bool
    {
        $name = trim($p['operator_name']);
        return $p['v'] === '1'
            && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $p['operator'])
            && preg_match('/^([1-9][0-9]{0,9})?$/', $p['hub_operator'])
            && mb_check_encoding($p['operator_name'], 'UTF-8')
            && $name !== '' && mb_strlen($name) <= 120
            && !preg_match('/[\x00-\x1F\x7F]/u', $p['operator_name'])
            && preg_match('/^[A-Za-z0-9_-]{16,128}$/', $p['state'])
            && preg_match('/^[A-Za-z0-9_-]{43}$/', $p['challenge'])
            && preg_match('/^[0-9]{1,12}$/', $p['ts'])
            && preg_match('/^[0-9a-f]{64}$/', $p['sig'])
            && strlen($p['client']) <= 20
            && strlen($p['return']) <= 300;
    }
}
