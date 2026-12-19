<?php

namespace App\Support;

/**
 * The settings for "Sign in with Divers Hub" on an operator's Topside
 * booking page (docs/app-api/TOPSIDE-SIGNIN.md).
 *
 * Off unless every setting is usable. Like TopsideSettings, each value is
 * read from the environment on every request and not from config(), so
 * removing TOPSIDE_SIGNIN_SECRET in the App Service settings switches the
 * feature off at once, whatever the config cache holds. Automated tests
 * read config('services.topside_signin.*') instead, so a value sitting in a
 * developer's .env can never make a test pass.
 */
final class TopsideSignInSettings
{
    /** The two clients this code knows. The redesign slot uses the first, production the second. */
    public const TEST_CLIENT = 'topside-test';
    public const LIVE_CLIENT = 'topside';

    /** A shorter secret is treated as no secret, so a placeholder never switches this on. */
    public const MIN_SECRET_LENGTH = 32;

    public static function enabled(): bool
    {
        if (self::secret() === '' || self::client() === '' || self::returnUrl() === '') {
            return false;
        }
        // The test client only ever works for the people on its list.
        if (self::client() === self::TEST_CLIENT && self::allowedUserIds() === null) {
            return false;
        }
        return true;
    }

    /** The shared signing secret, or '' when unset or too short to be real. */
    public static function secret(): string
    {
        $secret = trim((string) self::read('TOPSIDE_SIGNIN_SECRET', 'secret'));
        return strlen($secret) >= self::MIN_SECRET_LENGTH ? $secret : '';
    }

    /** 'topside-test' or 'topside'; '' for anything else. */
    public static function client(): string
    {
        $client = trim((string) self::read('TOPSIDE_SIGNIN_CLIENT', 'client'));
        return in_array($client, [self::TEST_CLIENT, self::LIVE_CLIENT], true) ? $client : '';
    }

    public static function isTestClient(): bool
    {
        return self::client() === self::TEST_CLIENT;
    }

    /**
     * The one address a diver may be sent back to, compared exactly. Must be
     * https, except http on this computer (localhost or 127.0.0.1) for
     * development. '' when unset or not a usable address.
     */
    public static function returnUrl(): string
    {
        $url = trim((string) self::read('TOPSIDE_SIGNIN_RETURN_URL', 'return_url'));
        if ($url === '' || strlen($url) > 300) {
            return '';
        }
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['host']) || empty($parts['scheme'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            return '';
        }
        $scheme = strtolower($parts['scheme']);
        $local = in_array(strtolower($parts['host']), ['localhost', '127.0.0.1'], true);
        if ($scheme !== 'https' && !($scheme === 'http' && $local)) {
            return '';
        }
        return $url;
    }

    /**
     * The Divers Hub accounts that may share, or null when anyone may. A list
     * that is set but holds no usable id allows nobody, so a typing mistake
     * never opens it to everyone.
     *
     * @return array<int, int>|null
     */
    public static function allowedUserIds(): ?array
    {
        $raw = self::read('TOPSIDE_SIGNIN_ALLOWED_USER_IDS', 'allowed_user_ids');
        if (is_array($raw)) {
            $raw = implode(',', $raw);
        }
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }
        $ids = [];
        foreach (preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) as $part) {
            if (ctype_digit($part) && (int) $part > 0) {
                $ids[(int) $part] = (int) $part;
            }
        }
        return array_values($ids);
    }

    public static function userAllowed(int $userId): bool
    {
        $allowed = self::allowedUserIds();
        return $allowed === null || in_array($userId, $allowed, true);
    }

    private static function read(string $envName, string $key)
    {
        return app()->runningUnitTests() ? config('services.topside_signin.' . $key) : env($envName);
    }
}
