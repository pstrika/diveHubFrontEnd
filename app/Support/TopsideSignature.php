<?php

namespace App\Support;

/**
 * The two signatures "Sign in with Divers Hub" checks
 * (docs/app-api/TOPSIDE-SIGNIN.md, "Signatures").
 *
 * Both are HMAC-SHA256 with TOPSIDE_SIGNIN_SECRET, written as 64 lower-case
 * hex characters and compared with hash_equals.
 *
 * 1. The authorize address. The signed text is "v1\n" followed by every
 *    query parameter except sig, sorted by name, each name and value
 *    encoded with RFC 3986 percent-encoding (PHP rawurlencode, .NET
 *    Uri.EscapeDataString), as name=value pairs joined with "&". Values
 *    are read from the raw query string and decoded first, so however the
 *    browser or a redirect re-encodes the address, the text is the same.
 *
 * 2. The exchange call. The signed text is "v1\n" followed by the raw
 *    request body, exactly as sent.
 */
final class TopsideSignature
{
    public static function canonical(array $params): string
    {
        unset($params['sig']);
        ksort($params, SORT_STRING);
        $pairs = [];
        foreach ($params as $name => $value) {
            $pairs[] = rawurlencode((string) $name) . '=' . rawurlencode((string) $value);
        }
        return "v1\n" . implode('&', $pairs);
    }

    public static function sign(string $text, string $secret): string
    {
        return hash_hmac('sha256', $text, $secret);
    }

    public static function verify(string $text, string $given, string $secret): bool
    {
        if ($secret === '' || !preg_match('/^[0-9a-f]{64}$/', $given)) {
            return false;
        }
        return hash_equals(self::sign($text, $secret), $given);
    }

    /**
     * The query string as name => value, decoded, with nothing trimmed or
     * turned into null (Laravel's input does both). Null when a name is
     * repeated, a name is not plain, or the string is far too long: such an
     * address was not made by Topside.
     *
     * @return array<string, string>|null
     */
    public static function parseQuery(string $query): ?array
    {
        if (strlen($query) > 4000) {
            return null;
        }
        $out = [];
        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $name = urldecode($name);
            if (!preg_match('/^[a-z_]{1,32}$/', $name) || array_key_exists($name, $out)) {
                return null;
            }
            $out[$name] = urldecode($value);
        }
        return $out;
    }
}
