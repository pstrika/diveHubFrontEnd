<?php

namespace App\Support;

/**
 * Works out an operator's regular departures from its listed trips, for
 * Topside (docs/app-api/TOPSIDE.md).
 *
 * On Divers Hub a trip's name is the day's destination ("Crab Cove Reef
 * 60' / Sand Remo Reef 60'"), different almost every day, so grouping by
 * name says nothing. What repeats is the departure: a time on a boat.
 * One entry comes back per time and boat, with how often it runs, on
 * which weekdays, and the usual price, kind of trip and check-in time.
 *
 * Pure: takes plain rows, touches no database, so it is unit tested as is.
 * The controller resolves each trip's boat before calling this.
 */
class TopsideDepartures
{
    public const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    /** How many of a group's trip names are sent as examples. */
    public const SAMPLE_NAMES = 5;

    /**
     * @param iterable $rows each with date (Y-m-d), tripName, departureTime,
     *                       checkInTime, tripPrice, tripType, and the
     *                       resolved boat_id (int or null) and boat_name
     * @return array<int, array<string, mixed>> most frequent first
     */
    public static function group(iterable $rows): array
    {
        $groups = [];

        foreach ($rows as $row) {
            $row = (array) $row;
            $date = self::date($row['date'] ?? null);
            if ($date === null) {
                continue;
            }
            $time = self::time($row['departureTime'] ?? null);
            $boatId = isset($row['boat_id']) && (int) $row['boat_id'] > 0 ? (int) $row['boat_id'] : null;
            $boatName = self::text($row['boat_name'] ?? null);
            $name = self::text($row['tripName'] ?? null);

            $boatKey = $boatId !== null ? 'id:' . $boatId : 'name:' . mb_strtolower((string) $boatName);
            $key = ($time ?? 'unknown') . '|' . $boatKey;

            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'departure_time' => $time,
                    'check_in_time' => null,
                    'boat_id' => $boatId,
                    'boat_name' => $boatName,
                    'price' => null,
                    'trip_type' => null,
                    'occurrences' => 0,
                    'first_date' => $date,
                    'last_date' => $date,
                    'weekdays' => array_fill_keys(self::DAYS, 0),
                    'names_distinct' => 0,
                    'sample_names' => [],
                    '_seen' => [],
                    '_names' => [],
                    '_checkIn' => [],
                    '_price' => [],
                    '_type' => [],
                ];
            }

            $g = &$groups[$key];
            // The same trip listed twice for one date, time and boat counts
            // once. Only when the boat is known: one boat cannot leave twice
            // at one time, but two rows that name no boat may be two boats.
            // The trips route follows the same rule, so the two agree.
            if ($boatId !== null || $boatName !== null) {
                $seen = $date . '|' . mb_strtolower((string) $name);
                if (isset($g['_seen'][$seen])) {
                    unset($g);
                    continue;
                }
                $g['_seen'][$seen] = true;
            }
            $g['occurrences']++;
            $g['first_date'] = min($g['first_date'], $date);
            $g['last_date'] = max($g['last_date'], $date);
            $g['weekdays'][self::DAYS[(int) date('N', strtotime($date)) - 1]]++;

            if ($name !== null) {
                $nameKey = mb_strtolower($name);
                $g['_names'][$nameKey] ??= ['name' => $name, 'count' => 0];
                $g['_names'][$nameKey]['count']++;
            }
            self::tally($g['_checkIn'], self::time($row['checkInTime'] ?? null));
            self::tally($g['_price'], self::price($row['tripPrice'] ?? null));
            self::tally($g['_type'], self::text($row['tripType'] ?? null));
            unset($g);
        }

        $out = [];
        foreach ($groups as $g) {
            $g['check_in_time'] = self::mostCommon($g['_checkIn']);
            $price = self::mostCommon($g['_price']);
            $g['price'] = $price === null ? null : (int) $price;
            $g['trip_type'] = self::mostCommon($g['_type']);

            $names = array_values($g['_names']);
            usort($names, fn ($a, $b) => [$b['count'], $a['name']] <=> [$a['count'], $b['name']]);
            $g['names_distinct'] = count($names);
            $g['sample_names'] = array_slice($names, 0, self::SAMPLE_NAMES);

            unset($g['_seen'], $g['_names'], $g['_checkIn'], $g['_price'], $g['_type']);
            $out[] = $g;
        }

        usort($out, fn ($a, $b) => [$b['occurrences'], $a['departure_time'] ?? '99:99', (string) $a['boat_name']]
            <=> [$a['occurrences'], $b['departure_time'] ?? '99:99', (string) $b['boat_name']]);

        return $out;
    }

    /**
     * A clock time as "HH:MM", or null when it is not known.
     *
     * The crawlers store 00:00 when an operator publishes no time
     * (App\Support\TripBoard), so 00:00 is "unknown" here, never midnight.
     */
    public static function time($value): ?string
    {
        if (!preg_match('/^\s*(\d{1,2}):(\d{2})/', (string) $value, $m)) {
            return null;
        }
        $hour = (int) $m[1];
        $minute = (int) $m[2];
        if ($hour > 23 || $minute > 59 || ($hour === 0 && $minute === 0)) {
            return null;
        }
        return sprintf('%02d:%02d', $hour, $minute);
    }

    /** A date as Y-m-d, or null when it cannot be read. */
    public static function date($value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        $stamp = strtotime($value);
        return $stamp === false ? null : date('Y-m-d', $stamp);
    }

    /**
     * Trimmed text, or null when empty. Bytes that are not valid UTF-8 are
     * replaced, as the controller does for every other route: a broken
     * name would otherwise fail the whole answer when it is written as JSON.
     */
    public static function text($value): ?string
    {
        if ($value === null || !is_scalar($value)) {
            return null;
        }
        $value = trim(mb_scrub((string) $value));
        return $value === '' ? null : $value;
    }

    /** A whole price, or null when none is listed. The pages treat 0 as "no price", so this does too. */
    public static function price($value): ?int
    {
        return is_numeric($value) && (float) $value > 0 ? (int) round((float) $value) : null;
    }

    private static function tally(array &$counts, $value): void
    {
        if ($value !== null) {
            $counts[(string) $value] = ($counts[(string) $value] ?? 0) + 1;
        }
    }

    /** The value seen most often. A tie goes to the one that sorts first, so the answer never flips between calls. */
    private static function mostCommon(array $counts): ?string
    {
        if (!$counts) {
            return null;
        }
        $best = null;
        foreach ($counts as $value => $count) {
            $value = (string) $value;
            if ($best === null || $count > $counts[$best] || ($count === $counts[$best] && strcmp($value, $best) < 0)) {
                $best = $value;
            }
        }
        return $best;
    }
}
