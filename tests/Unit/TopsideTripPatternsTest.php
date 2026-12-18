<?php

namespace Tests\Unit;

use App\Support\TopsideTripPatterns;
use PHPUnit\Framework\TestCase;

class TopsideTripPatternsTest extends TestCase
{
    private function trip(string $date, array $over = []): array
    {
        return array_merge([
            'date' => $date, 'tripName' => 'Morning 2-Tank Reef', 'boatName' => 'Lady Go Diver',
            'departureTime' => '08:00', 'checkInTime' => '07:30', 'tripPrice' => 95,
            'tripType' => 'reef', 'tags' => 'reef',
        ], $over);
    }

    public function test_the_same_trip_on_many_dates_is_one_pattern(): void
    {
        // 2026-12-05 is a Saturday.
        $patterns = TopsideTripPatterns::group([
            $this->trip('2026-12-05'), $this->trip('2026-12-06'), $this->trip('2026-12-12'), $this->trip('2026-12-13'),
        ]);

        $this->assertCount(1, $patterns);
        $this->assertSame(4, $patterns[0]['occurrences']);
        $this->assertSame('2026-12-05', $patterns[0]['first_date']);
        $this->assertSame('2026-12-13', $patterns[0]['last_date']);
        $this->assertSame(2, $patterns[0]['weekdays']['sat']);
        $this->assertSame(2, $patterns[0]['weekdays']['sun']);
        $this->assertSame(0, $patterns[0]['weekdays']['mon']);
        $this->assertSame('07:30', $patterns[0]['check_in_time']);
    }

    public function test_a_different_time_boat_or_price_is_a_different_pattern(): void
    {
        $patterns = TopsideTripPatterns::group([
            $this->trip('2026-12-05'),
            $this->trip('2026-12-05', ['departureTime' => '13:00']),
            $this->trip('2026-12-06', ['boatName' => 'Other Boat']),
            $this->trip('2026-12-06', ['tripPrice' => 110]),
        ]);

        $this->assertCount(4, $patterns);
    }

    public function test_names_match_without_case_or_stray_spaces(): void
    {
        $patterns = TopsideTripPatterns::group([
            $this->trip('2026-12-05'),
            $this->trip('2026-12-06', ['tripName' => '  morning 2-tank reef ', 'boatName' => 'LADY GO DIVER']),
        ]);

        $this->assertCount(1, $patterns);
        $this->assertSame(2, $patterns[0]['occurrences']);
        $this->assertSame('Morning 2-Tank Reef', $patterns[0]['trip_name']);
    }

    public function test_a_trip_scraped_twice_for_one_date_counts_once(): void
    {
        $patterns = TopsideTripPatterns::group([$this->trip('2026-12-05'), $this->trip('2026-12-05')]);

        $this->assertSame(1, $patterns[0]['occurrences']);
    }

    public function test_most_frequent_pattern_comes_first_and_rows_without_a_name_or_date_are_skipped(): void
    {
        $patterns = TopsideTripPatterns::group([
            $this->trip('2026-12-05', ['tripName' => 'Night Dive', 'departureTime' => '18:00']),
            $this->trip('2026-12-05'), $this->trip('2026-12-06'),
            $this->trip('2026-12-07', ['tripName' => '   ']),
            $this->trip('', ['tripName' => 'No date']),
            $this->trip('not a date', ['tripName' => 'Bad date']),
        ]);

        $this->assertCount(2, $patterns);
        $this->assertSame('Morning 2-Tank Reef', $patterns[0]['trip_name']);
        $this->assertSame('Night Dive', $patterns[1]['trip_name']);
    }

    public function test_missing_price_and_boat_come_back_as_null(): void
    {
        $patterns = TopsideTripPatterns::group([$this->trip('2026-12-05', ['tripPrice' => null, 'boatName' => ''])]);

        $this->assertNull($patterns[0]['price']);
        $this->assertNull($patterns[0]['boat_name']);
    }

    public function test_no_trips_gives_no_patterns(): void
    {
        $this->assertSame([], TopsideTripPatterns::group([]));
    }
}
