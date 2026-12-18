<?php

namespace Tests\Unit;

use App\Support\TopsideDepartures;
use PHPUnit\Framework\TestCase;

class TopsideDeparturesTest extends TestCase
{
    private function trip(string $date, array $over = []): array
    {
        return array_merge([
            'date' => $date, 'tripName' => "Crab Cove Reef 60' / Sand Remo Reef 60'",
            'boat_id' => 105, 'boat_name' => 'Lady Go Diver',
            'departureTime' => '08:30', 'checkInTime' => '07:45', 'tripPrice' => 85,
            'tripType' => 'Recreational - 2 Tanks',
        ], $over);
    }

    public function test_trips_with_different_names_at_one_time_on_one_boat_are_one_departure(): void
    {
        // 2026-12-05 is a Saturday.
        $out = TopsideDepartures::group([
            $this->trip('2026-12-05', ['tripName' => 'Captain Dan']),
            $this->trip('2026-12-06', ['tripName' => 'Lady Luck']),
            $this->trip('2026-12-12', ['tripName' => 'Captain Dan']),
            $this->trip('2026-12-13', ['tripName' => 'Nursery']),
        ]);

        $this->assertCount(1, $out);
        $this->assertSame('08:30', $out[0]['departure_time']);
        $this->assertSame(105, $out[0]['boat_id']);
        $this->assertSame('Lady Go Diver', $out[0]['boat_name']);
        $this->assertSame(4, $out[0]['occurrences']);
        $this->assertSame('2026-12-05', $out[0]['first_date']);
        $this->assertSame('2026-12-13', $out[0]['last_date']);
        $this->assertSame(['mon' => 0, 'tue' => 0, 'wed' => 0, 'thu' => 0, 'fri' => 0, 'sat' => 2, 'sun' => 2], $out[0]['weekdays']);
        $this->assertSame(3, $out[0]['names_distinct']);
        $this->assertSame(['name' => 'Captain Dan', 'count' => 2], $out[0]['sample_names'][0]);
    }

    public function test_a_different_time_or_a_different_boat_is_a_different_departure(): void
    {
        $out = TopsideDepartures::group([
            $this->trip('2026-12-05'),
            $this->trip('2026-12-05', ['departureTime' => '13:30']),
            $this->trip('2026-12-05', ['boat_id' => 64018, 'boat_name' => 'AquaView']),
            // A price or a kind of trip does not split a departure.
            $this->trip('2026-12-06', ['tripPrice' => 110, 'tripType' => 'Technical']),
        ]);

        $this->assertCount(3, $out);
        $this->assertSame(2, $out[0]['occurrences']);
    }

    public function test_midnight_means_time_unknown_and_such_trips_are_grouped_together(): void
    {
        $out = TopsideDepartures::group([
            $this->trip('2026-12-05', ['departureTime' => '00:00', 'checkInTime' => '00:00', 'tripName' => 'A']),
            $this->trip('2026-12-06', ['departureTime' => '00:00', 'checkInTime' => '00:00', 'tripName' => 'B']),
            $this->trip('2026-12-07', ['departureTime' => null, 'checkInTime' => '', 'tripName' => 'C']),
            $this->trip('2026-12-08', ['departureTime' => 'TBD', 'tripName' => 'D']),
        ]);

        $this->assertCount(1, $out);
        $this->assertNull($out[0]['departure_time']);
        $this->assertSame(4, $out[0]['occurrences']);

        $this->assertNull(TopsideDepartures::time('00:00'));
        $this->assertNull(TopsideDepartures::time('00:00:00'));
        $this->assertSame('00:30', TopsideDepartures::time('00:30'));
        $this->assertSame('08:30', TopsideDepartures::time('8:30'));
        $this->assertSame('13:30', TopsideDepartures::time('13:30:00'));
        $this->assertNull(TopsideDepartures::time('25:00'));
    }

    public function test_the_same_trip_listed_twice_for_one_date_time_and_boat_counts_once(): void
    {
        $out = TopsideDepartures::group([
            $this->trip('2026-12-05'),
            $this->trip('2026-12-05'),
            $this->trip('2026-12-05', ['tripName' => "  crab cove reef 60' / sand remo reef 60' "]),
        ]);

        $this->assertSame(1, $out[0]['occurrences']);
        $this->assertSame(1, $out[0]['weekdays']['sat']);
        $this->assertSame(1, $out[0]['sample_names'][0]['count']);
    }

    public function test_alike_trips_that_name_no_boat_are_all_counted_because_they_may_be_two_boats(): void
    {
        // The trips route sends every one of these, so the departure must count every one.
        $noBoat = ['boat_id' => null, 'boat_name' => null, 'tripName' => 'Night Dive', 'departureTime' => '18:30'];
        $out = TopsideDepartures::group([
            $this->trip('2026-12-05', $noBoat),
            $this->trip('2026-12-05', $noBoat),
            $this->trip('2026-12-05', ['boat_id' => 0, 'boat_name' => '  '] + $noBoat),   // no boat written another way
            $this->trip('2026-12-06', $noBoat),
        ]);

        $this->assertCount(1, $out);
        $this->assertNull($out[0]['boat_id']);
        $this->assertNull($out[0]['boat_name']);
        $this->assertSame(4, $out[0]['occurrences']);
        $this->assertSame(3, $out[0]['weekdays']['sat']);
        $this->assertSame(1, $out[0]['weekdays']['sun']);
        $this->assertSame(1, $out[0]['names_distinct']);
        $this->assertSame(['name' => 'Night Dive', 'count' => 4], $out[0]['sample_names'][0]);
    }

    public function test_a_boat_known_only_by_name_still_counts_a_trip_listed_twice_once(): void
    {
        $named = ['boat_id' => null, 'boat_name' => 'Sea Mi Amor'];
        $out = TopsideDepartures::group([
            $this->trip('2026-12-05', $named),
            $this->trip('2026-12-05', ['boat_name' => 'SEA MI AMOR '] + $named),
        ]);

        $this->assertCount(1, $out);
        $this->assertSame(1, $out[0]['occurrences']);
    }

    public function test_broken_text_in_a_name_kind_of_trip_or_boat_is_cleaned_so_the_answer_can_be_written_as_json(): void
    {
        $broken = "Night \xC3\x28 Dive \xFF";   // bytes that are not valid UTF-8
        $out = TopsideDepartures::group([
            $this->trip('2026-12-05', ['tripName' => $broken, 'tripType' => "Rec \xE2\x82", 'boat_id' => null, 'boat_name' => "Peli\xF0can"]),
            $this->trip('2026-12-06', ['tripName' => $broken, 'tripType' => "Rec \xE2\x82", 'boat_id' => null, 'boat_name' => "Peli\xF0can"]),
        ]);

        $this->assertCount(1, $out);
        $this->assertSame(2, $out[0]['occurrences']);
        foreach ([$out[0]['boat_name'], $out[0]['trip_type'], $out[0]['sample_names'][0]['name']] as $text) {
            $this->assertTrue(mb_check_encoding($text, 'UTF-8'), 'still broken: ' . bin2hex((string) $text));
        }
        $this->assertStringStartsWith('Night ', $out[0]['sample_names'][0]['name']);
        $this->assertStringStartsWith('Peli', $out[0]['boat_name']);
        $this->assertStringStartsWith('Rec', $out[0]['trip_type']);
        // The real proof: this is what the route does with it.
        $this->assertIsString(json_encode($out, JSON_THROW_ON_ERROR));
    }

    public function test_text_is_trimmed_and_nothing_readable_is_null(): void
    {
        $this->assertSame('Pelican', TopsideDepartures::text('  Pelican '));
        $this->assertNull(TopsideDepartures::text('   '));
        $this->assertNull(TopsideDepartures::text(null));
        $this->assertNull(TopsideDepartures::text(['not', 'text']));
        $this->assertSame('105', TopsideDepartures::text(105));
    }

    public function test_price_kind_of_trip_and_check_in_are_the_most_common_in_the_group(): void
    {
        $out = TopsideDepartures::group([
            $this->trip('2026-12-05'),
            $this->trip('2026-12-06'),
            $this->trip('2026-12-07', ['tripPrice' => 110, 'tripType' => 'Technical', 'checkInTime' => '07:30']),
            $this->trip('2026-12-08', ['tripPrice' => null, 'tripType' => '', 'checkInTime' => null]),
            $this->trip('2026-12-09', ['tripPrice' => 0]),
        ]);

        $this->assertSame(85, $out[0]['price']);
        $this->assertSame('Recreational - 2 Tanks', $out[0]['trip_type']);
        $this->assertSame('07:45', $out[0]['check_in_time']);
    }

    public function test_a_tie_is_settled_the_same_way_every_time(): void
    {
        $rows = [$this->trip('2026-12-05', ['tripPrice' => 90]), $this->trip('2026-12-06', ['tripPrice' => 85])];

        $this->assertSame(85, TopsideDepartures::group($rows)[0]['price']);
        $this->assertSame(85, TopsideDepartures::group(array_reverse($rows))[0]['price']);
    }

    public function test_a_boat_known_only_by_name_is_grouped_by_that_name_without_case(): void
    {
        $out = TopsideDepartures::group([
            $this->trip('2026-12-05', ['boat_id' => null, 'boat_name' => 'Sea Mi Amor']),
            $this->trip('2026-12-06', ['boat_id' => null, 'boat_name' => 'SEA MI AMOR ']),
            $this->trip('2026-12-07', ['boat_id' => null, 'boat_name' => null]),
        ]);

        $this->assertCount(2, $out);
        $this->assertNull($out[0]['boat_id']);
        $this->assertSame('Sea Mi Amor', $out[0]['boat_name']);
        $this->assertSame(2, $out[0]['occurrences']);
        $this->assertNull($out[1]['boat_name']);
    }

    public function test_most_frequent_departure_comes_first(): void
    {
        $out = TopsideDepartures::group([
            $this->trip('2026-12-05', ['departureTime' => '18:00']),
            $this->trip('2026-12-05'), $this->trip('2026-12-06'), $this->trip('2026-12-07'),
            $this->trip('2026-12-05', ['departureTime' => '13:30']), $this->trip('2026-12-06', ['departureTime' => '13:30']),
        ]);

        $this->assertSame(['08:30', '13:30', '18:00'], array_column($out, 'departure_time'));
    }

    public function test_at_most_five_example_names_are_sent_and_a_trip_with_no_name_still_counts(): void
    {
        $rows = [];
        foreach (range(1, 8) as $n) {
            $rows[] = $this->trip('2026-12-0' . $n, ['tripName' => 'Site ' . $n]);
        }
        $rows[] = $this->trip('2026-12-09', ['tripName' => '  ']);
        $out = TopsideDepartures::group($rows);

        $this->assertSame(9, $out[0]['occurrences']);
        $this->assertSame(8, $out[0]['names_distinct']);
        $this->assertCount(5, $out[0]['sample_names']);
    }

    public function test_rows_without_a_readable_date_are_skipped_and_no_trips_gives_nothing(): void
    {
        $this->assertSame([], TopsideDepartures::group([]));
        $this->assertSame([], TopsideDepartures::group([$this->trip(''), $this->trip('not a date')]));
    }
}
