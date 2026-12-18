<?php

namespace App\Support;

/**
 * The two settings that decide who may read the Topside routes
 * (docs/app-api/TOPSIDE.md): the token, and the optional list of
 * operators the token may read.
 *
 * Both are read straight from the environment on every request, the way
 * CronController reads CRON_SECRET, and not from config(). Production
 * caches its config at deploy time, so a config() value is whatever the
 * setting was when the cache was built: changing or removing the App
 * Service setting would do nothing until the next rebuild. For the switch
 * that cuts Topside off, that is not good enough.
 *
 * Automated tests are the one exception. They set the values through
 * config(['services.topside.*' => ...]) and never see the environment, so
 * a TOPSIDE_API_TOKEN in a developer's .env cannot make a test pass.
 */
final class TopsideSettings
{
    /** The shared token. Empty means the routes are off. */
    public static function token(): string
    {
        return trim((string) self::read('TOPSIDE_API_TOKEN', 'services.topside.token'));
    }

    /**
     * The operators the token may read, or null when every operator may be
     * read. A list that is set but holds no usable id allows nobody, so a
     * typing mistake never opens everything.
     *
     * @return array<int, int>|null
     */
    public static function allowedOperatorIds(): ?array
    {
        $raw = self::read('TOPSIDE_ALLOWED_OPERATOR_IDS', 'services.topside.allowed_operator_ids');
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

    public static function operatorAllowed(int $operatorId): bool
    {
        $allowed = self::allowedOperatorIds();
        return $allowed === null || in_array($operatorId, $allowed, true);
    }

    private static function read(string $envName, string $configKey)
    {
        return app()->runningUnitTests() ? config($configKey) : env($envName);
    }
}
