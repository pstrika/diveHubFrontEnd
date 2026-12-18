<?php

namespace App\Support;

/**
 * Turns a shop's listed trips into repeating patterns for Topside's import
 * (docs/app-api/TOPSIDE.md): "Morning 2-tank reef, 8:00, Lady Go Diver,
 * $95, mostly Sat and Sun".
 *
 * Pure: takes plain rows, touches no database, so it is unit tested as is.
 * The rows are scraped, so names are trimmed and compared without case,
 * and the same trip listed twice on one date counts once.
 */
class TopsideTripPatterns
{
    public const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    /**
     * @param iterable $rows each with date (Y-m-d), tripName, boatName,
     *                       departureTime, checkInTime, tripPrice, tripType, tags
     * @return array<int, array<string, mixed>> most frequent first
     */
    public static function group(iterable $rows): array
    {
        $patterns = [];

        foreach ($rows as $row) {
            $row = (array) $row;
            $name = self::clean($row['tripName'] ?? null);
            $date = self::clean($row['date'] ?? null);
            if ($name === null || $date === null) {
                continue;
            }
            $stamp = strtotime($date);
            if ($stamp === false) {
                continue;
            }
            $date = date('Y-m-d', $stamp);

            $time = self::clean($row['departureTime'] ?? null);
            $boat = self::clean($row['boatName'] ?? null);
            $price = isset($row['tripPrice']) && $row['tripPrice'] !== '' ? (int) $row['tripPrice'] : null;
            $type = self::clean($row['tripType'] ?? null);

            $key = implode('|', [mb_strtolower($name), $time, mb_strtolower((string) $boat), $price, mb_strtolower((string) $type)]);

            if (!isset($patterns[$key])) {
                $patterns[$key] = [
                    'trip_name' => $name,
                    'departure_time' => $time,
                    'check_in_time' => null,
                    'boat_name' => $boat,
                    'price' => $price,
                    'trip_type' => $type,
                    'tags' => null,
                    'occurrences' => 0,
                    'first_date' => $date,
                    'last_date' => $date,
                    'weekdays' => array_fill_keys(self::DAYS, 0),
                    '_dates' => [],
                    '_checkIn' => [],
                    '_tags' => [],
                ];
            }

            $p = &$patterns[$key];
            if (isset($p['_dates'][$date])) {
                unset($p);
                continue; // duplicate scrape row for this date
            }
            $p['_dates'][$date] = true;
            $p['occurrences']++;
            $p['first_date'] = min($p['first_date'], $date);
            $p['last_date'] = max($p['last_date'], $date);
            $p['weekdays'][self::DAYS[(int) date('N', $stamp) - 1]]++;
            foreach (['_checkIn' => 'checkInTime', '_tags' => 'tags'] as $bag => $column) {
                $value = self::clean($row[$column] ?? null);
                if ($value !== null) {
                    $p[$bag][$value] = ($p[$bag][$value] ?? 0) + 1;
                }
            }
            unset($p);
        }

        $out = [];
        foreach ($patterns as $p) {
            $p['check_in_time'] = self::mostCommon($p['_checkIn']);
            $p['tags'] = self::mostCommon($p['_tags']);
            unset($p['_dates'], $p['_checkIn'], $p['_tags']);
            $out[] = $p;
        }

        usort($out, fn ($a, $b) => [$b['occurrences'], $a['trip_name'], (string) $a['departure_time']]
            <=> [$a['occurrences'], $b['trip_name'], (string) $b['departure_time']]);

        return $out;
    }

    private static function clean($value): ?string
    {
        $value = trim((string) $value);
        return $value === '' ? null : $value;
    }

    private static function mostCommon(array $counts): ?string
    {
        if (!$counts) {
            return null;
        }
        arsort($counts);
        return (string) array_key_first($counts);
    }
}
