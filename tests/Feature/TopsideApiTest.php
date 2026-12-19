<?php

namespace Tests\Feature;

use App\Support\SitePhoto;
use App\Support\TopsidePhotoFolders;
use App\Support\TopsideSettings;
use App\Support\TopsideUrls;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The read-only Topside routes, version 2 (docs/app-api/TOPSIDE.md), run
 * against an in-memory database that stands in for the trips database.
 * Nothing here touches MySQL. Photo files are made in a temporary folder
 * that stands in for public/.
 */
class TopsideApiTest extends TestCase
{
    private const TOKEN = 'test-topside-token';

    /** A host that is neither APP_URL nor the public address: what a call to the test slot looks like. */
    private const SLOT = 'https://beta-slot.example.test';

    private string $publicDir;

    /** @var array<string, array{0: mixed, 1: mixed, 2: string|false}> environment values to put back */
    private array $envBefore = [];

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.mysql_trips' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('mysql_trips');
        config([
            'services.topside.token' => self::TOKEN,
            'services.topside.allowed_operator_ids' => null,
            'services.topside.public_url' => 'https://divers-hub.com',
        ]);

        $this->publicDir = sys_get_temp_dir() . '/topside-test-public-' . getmypid() . '-' . uniqid();
        File::makeDirectory($this->publicDir . '/assets/img/sites/web/thumb', 0775, true);
        $this->app->instance('path.public', $this->publicDir);

        $this->createTables();
        $this->seedRows();
    }

    protected function tearDown(): void
    {
        foreach ($this->envBefore as $name => [$server, $env, $process]) {
            $this->writeEnv($name, $server, $env, $process);
        }
        File::deleteDirectory($this->publicDir);
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Who may call

    public function test_routes_are_off_until_a_token_is_configured(): void
    {
        config(['services.topside.token' => null]);
        // A token sitting in the environment (a developer's .env) must not
        // switch the routes on inside a test: only config counts here.
        $this->setEnv('TOPSIDE_API_TOKEN', self::TOKEN);

        foreach (['/ping', '/operators?search=blue', '/operators/7', '/operators/7/boats', '/operators/7/departures',
            '/operators/7/trips', '/sites?search=dan', '/sites?ids=1', '/sites/1'] as $path) {
            $this->asTopside()->getJson('/api/topside' . $path)->assertStatus(404);
        }
        // A short JSON answer even for a caller that did not ask for JSON, not the public "page not found" page.
        $this->asTopside()->get('/api/topside/ping')->assertStatus(404)->assertExactJson(['message' => 'Not found.']);
    }

    public function test_a_missing_or_wrong_token_is_refused_on_every_route(): void
    {
        foreach (['/ping', '/operators?search=blue', '/operators/7', '/operators/7/boats', '/operators/7/departures',
            '/operators/7/trips', '/sites?search=dan', '/sites?ids=1', '/sites/1'] as $path) {
            $this->getJson('/api/topside' . $path)->assertStatus(401);
            $this->withHeader('Authorization', 'Bearer wrong')->getJson('/api/topside' . $path)->assertStatus(401);
        }
    }

    public function test_only_get_is_allowed(): void
    {
        $this->asTopside()->postJson('/api/topside/operators')->assertStatus(405);
        $this->asTopside()->deleteJson('/api/topside/operators/7')->assertStatus(405);
        $this->asTopside()->putJson('/api/topside/sites/1')->assertStatus(405);
        $this->asTopside()->postJson('/api/topside/operators/7/trips')->assertStatus(405);
    }

    public function test_the_old_trip_patterns_route_is_gone(): void
    {
        $this->asTopside()->getJson('/api/topside/operators/7/trip-patterns')->assertStatus(404);
    }

    public function test_ping_says_connected_and_names_the_public_address(): void
    {
        $this->asTopside()->getJson(self::SLOT . '/api/topside/ping')->assertOk()
            ->assertExactJson(['ok' => true, 'service' => 'divers-hub', 'api' => 2, 'public_url' => 'https://divers-hub.com', 'signin_client' => null]);
    }

    public function test_outside_tests_the_token_and_the_allow_list_come_from_the_environment_not_from_cached_config(): void
    {
        // What production looks like: config was cached with an old token.
        config(['services.topside.token' => 'old-token-frozen-in-the-config-cache', 'services.topside.allowed_operator_ids' => '99']);
        $this->app['env'] = 'production';

        $this->setEnv('TOPSIDE_API_TOKEN', 'the-setting-as-it-is-now');
        $this->setEnv('TOPSIDE_ALLOWED_OPERATOR_IDS', '7, 12');
        $this->assertSame('the-setting-as-it-is-now', TopsideSettings::token());
        $this->assertSame([7, 12], TopsideSettings::allowedOperatorIds());

        // Removing the setting turns the routes off at once, whatever the cache holds.
        $this->setEnv('TOPSIDE_API_TOKEN', null);
        $this->setEnv('TOPSIDE_ALLOWED_OPERATOR_IDS', null);
        $this->assertSame('', TopsideSettings::token());
        $this->assertNull(TopsideSettings::allowedOperatorIds());

        $this->app['env'] = 'testing';
        $this->assertSame('old-token-frozen-in-the-config-cache', TopsideSettings::token());
    }

    public function test_outside_tests_a_call_is_checked_against_the_environment_token(): void
    {
        config(['services.topside.token' => 'old-token-frozen-in-the-config-cache', 'app.url' => 'https://divers-hub.com']);
        $this->app['env'] = 'production';
        $this->setEnv('TOPSIDE_API_TOKEN', 'the-setting-as-it-is-now');
        $this->setEnv('TOPSIDE_ALLOWED_OPERATOR_IDS', null);

        $this->withHeader('Authorization', 'Bearer old-token-frozen-in-the-config-cache')
            ->getJson('https://divers-hub.com/api/topside/ping')->assertStatus(401);
        $this->withHeader('Authorization', 'Bearer the-setting-as-it-is-now')
            ->getJson('https://divers-hub.com/api/topside/ping')->assertOk();

        $this->setEnv('TOPSIDE_API_TOKEN', null);
        $this->withHeader('Authorization', 'Bearer the-setting-as-it-is-now')
            ->getJson('https://divers-hub.com/api/topside/ping')->assertStatus(404);
    }

    public function test_the_routes_have_their_own_request_limit_counted_per_token(): void
    {
        foreach (Route::getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/topside/')) {
                $middleware = $route->gatherMiddleware();
                $this->assertContains('throttle:topside', $middleware, $route->uri());
                $this->assertNotContains('throttle:api', $middleware, $route->uri());
                $this->assertSame(['GET', 'HEAD'], $route->methods(), $route->uri());
            }
        }

        // Refused calls count against the caller's address, 60 a minute...
        foreach (range(1, 3) as $n) {
            $this->withHeader('Authorization', 'Bearer wrong')->getJson('/api/topside/ping')
                ->assertStatus(401)->assertHeader('X-RateLimit-Limit', 60);
        }
        // ...and never against Topside's own allowance of 600 a minute.
        $this->asTopside()->getJson('/api/topside/ping')->assertOk()
            ->assertHeader('X-RateLimit-Limit', 600)->assertHeader('X-RateLimit-Remaining', 599);
        $this->asTopside()->getJson('/api/topside/sites?search=dan')->assertOk()
            ->assertHeader('X-RateLimit-Remaining', 598);
    }

    public function test_refused_calls_are_cut_off_after_sixty_a_minute_while_the_real_token_still_gets_through(): void
    {
        foreach (range(1, 60) as $n) {
            $this->withHeader('Authorization', 'Bearer guess-' . $n)->getJson('/api/topside/ping')->assertStatus(401);
        }
        $this->withHeader('Authorization', 'Bearer guess-61')->getJson('/api/topside/ping')->assertStatus(429);
        $this->asTopside()->getJson('/api/topside/ping')->assertOk();
    }

    // ------------------------------------------------------------------
    // Operators

    public function test_search_finds_an_operator_by_part_of_its_name(): void
    {
        $this->asTopside()->getJson('/api/topside/operators?search=heron')
            ->assertOk()
            ->assertJsonCount(1, 'operators')
            ->assertJsonPath('operators.0.id', 7)
            ->assertJsonPath('operators.0.name', 'Blue Heron Divers')
            ->assertJsonPath('operators.0.city', 'Deerfield Beach')
            ->assertJsonPath('operators.0.state', 'FL')
            ->assertJsonPath('operators.0.logo_url', 'https://divers-hub.com/assets/img/operators/bh.png')
            ->assertJsonPath('operators.0.url', 'https://divers-hub.com/OperatorDetails/blue-heron-divers');
    }

    public function test_search_also_finds_an_operator_by_the_name_it_set_for_itself(): void
    {
        $this->db()->table('operator_profiles')->insert(['operator_id' => 7, 'display_name' => 'Deerfield Dive Company']);

        $this->asTopside()->getJson('/api/topside/operators?search=dive company')->assertOk()
            ->assertJsonCount(1, 'operators')
            ->assertJsonPath('operators.0.id', 7)
            ->assertJsonPath('operators.0.name', 'Deerfield Dive Company');

        // Still found by the name Divers Hub listed it under, and shown under its own.
        $this->asTopside()->getJson('/api/topside/operators?search=heron')->assertOk()
            ->assertJsonPath('operators.0.name', 'Deerfield Dive Company');
    }

    public function test_search_needs_two_letters_and_treats_percent_as_a_plain_character(): void
    {
        $this->asTopside()->getJson('/api/topside/operators?search=b')->assertOk()->assertJsonCount(0, 'operators');
        $this->asTopside()->getJson('/api/topside/operators')->assertOk()->assertJsonCount(0, 'operators');
        $this->asTopside()->getJson('/api/topside/operators?search[]=blue')->assertOk()->assertJsonCount(0, 'operators');
        // "%%" must not match every operator.
        $this->asTopside()->getJson('/api/topside/operators?search=%25%25')->assertOk()->assertJsonCount(0, 'operators');
        $this->asTopside()->getJson('/api/topside/operators?search=100%25')->assertOk()->assertJsonCount(1, 'operators');
    }

    public function test_operator_details_come_back_in_full_without_scrape_bookkeeping(): void
    {
        $response = $this->asTopside()->getJson(self::SLOT . '/api/topside/operators/7')->assertOk();

        $response->assertJsonPath('operator.id', 7)
            ->assertJsonPath('operator.name', 'Blue Heron Divers')
            ->assertJsonPath('operator.description', 'Family run since 1999. Two boats & a full shop.')
            ->assertJsonPath('operator.street', '455 S Federal Hwy')
            ->assertJsonPath('operator.city', 'Deerfield Beach')
            ->assertJsonPath('operator.state', 'FL')
            ->assertJsonPath('operator.zip', '33441')
            ->assertJsonPath('operator.country', 'USA')
            ->assertJsonPath('operator.area', 'Deerfield')
            ->assertJsonPath('operator.phone', '555-0100')
            ->assertJsonPath('operator.email', null)
            ->assertJsonPath('operator.website', 'https://scraped.example')
            ->assertJsonPath('operator.waiver_link', null)
            ->assertJsonPath('operator.marina_address', null)
            ->assertJsonPath('operator.hours', '[{"day":"Mon","hours":"8-17"}]')
            ->assertJsonPath('operator.logo_url', 'https://divers-hub.com/assets/img/operators/bh.png')
            ->assertJsonPath('operator.url', 'https://divers-hub.com/OperatorDetails/blue-heron-divers')
            ->assertJsonPath('operator.fills.air', true)
            ->assertJsonPath('operator.fills.nitrox', null)
            ->assertJsonPath('operator.technical', true)
            ->assertJsonPath('operator.trip_prices', [
                ['type' => 'Recreational - 2 Tank', 'price' => 85],
                ['type' => 'Technical', 'price' => 120],
            ])
            ->assertJsonPath('operator.home_shop_code', null);

        $this->assertStringNotContainsString('internal-scrape-state', $response->getContent());
        $this->assertStringNotContainsString('beta-slot', $response->getContent());
        $this->assertSame([
            'id', 'name', 'description', 'street', 'city', 'state', 'zip', 'country', 'area', 'phone', 'email', 'website',
            'waiver_link', 'marina_address', 'marina_address_alt', 'hours', 'logo_url', 'url', 'fills', 'technical',
            'trip_prices', 'home_shop_code',
        ], array_keys($response->json('operator')));
    }

    public function test_an_operator_with_nothing_filled_in_sends_nulls_never_empty_strings(): void
    {
        $operator = $this->asTopside()->getJson('/api/topside/operators/8')->assertOk()->json('operator');

        $this->assertSame('Other Shop 100%', $operator['name']);
        foreach (['description', 'street', 'zip', 'country', 'area', 'phone', 'email', 'website', 'waiver_link', 'hours', 'logo_url', 'home_shop_code'] as $field) {
            $this->assertNull($operator[$field], $field);
        }
        $this->assertSame([], $operator['trip_prices']);
        $this->assertSame('https://divers-hub.com/OperatorDetails/other-shop', $operator['url']);
    }

    public function test_what_the_operator_corrected_in_the_portal_wins_and_is_never_written_back(): void
    {
        $this->db()->table('operator_profiles')->insert([
            'operator_id' => 7, 'display_name' => 'Blue Heron Dive Co.', 'website' => 'https://blueheron.example', 'fill_air' => 0,
            'description' => "Our own words.\n\nSecond paragraph.", 'trip_prices' => json_encode([['type' => 'Two tank', 'price' => '95']]),
        ]);
        $this->db()->table('operator_locations')->insert([
            ['operator_id' => 7, 'type' => 'dock', 'name' => 'Dock', 'address_line1' => '1 Marina Way', 'city' => 'Pompano Beach',
                'state' => 'FL', 'postal_code' => '33062', 'country' => null, 'hours' => null, 'is_active' => 1],
            ['operator_id' => 7, 'type' => 'storefront', 'name' => 'Shop', 'address_line1' => '500 New St', 'city' => 'Boca Raton',
                'state' => 'FL', 'postal_code' => '33432', 'country' => 'United States', 'hours' => json_encode([['day' => 'Sat', 'hours' => '7-18']]), 'is_active' => 1],
        ]);
        $this->db()->table('referral_codes')->insert([
            ['code' => 'OLDCODE1', 'operator_id' => 7, 'placement' => 'website', 'is_active' => false],
            ['code' => 'BOAT1234', 'operator_id' => 7, 'placement' => 'boat', 'is_active' => true],
            ['code' => 'WEB12345', 'operator_id' => 7, 'placement' => 'website', 'is_active' => true],
            ['code' => 'THEIRS11', 'operator_id' => 8, 'placement' => 'website', 'is_active' => true],
        ]);

        $this->asTopside()->getJson('/api/topside/operators/7')->assertOk()
            ->assertJsonPath('operator.name', 'Blue Heron Dive Co.')
            ->assertJsonPath('operator.description', "Our own words.\n\nSecond paragraph.")
            ->assertJsonPath('operator.website', 'https://blueheron.example')
            ->assertJsonPath('operator.phone', '555-0100')
            ->assertJsonPath('operator.street', '500 New St')
            ->assertJsonPath('operator.city', 'Boca Raton')
            ->assertJsonPath('operator.zip', '33432')
            ->assertJsonPath('operator.country', 'United States')
            ->assertJsonPath('operator.hours', '[{"day":"Sat","hours":"7-18"}]')
            ->assertJsonPath('operator.fills.air', false)
            ->assertJsonPath('operator.trip_prices', [['type' => 'Two tank', 'price' => 95]])
            // The code made for the website, not the older one made for the boat.
            ->assertJsonPath('operator.home_shop_code', 'WEB12345');

        // Reading must never write the overlay back to the scraped row.
        $row = $this->db()->table('operators')->where('id', 7)->first();
        $this->assertSame('Blue Heron Divers', $row->operatorName);
        $this->assertSame('455 S Federal Hwy', $row->streetAddress);
    }

    public function test_a_long_operator_description_is_cut_at_a_word_within_1500_characters(): void
    {
        $this->db()->table('operators')->where('id', 7)->update(['desc' => str_repeat('Great diving every day. ', 120)]);

        $description = $this->asTopside()->getJson('/api/topside/operators/7')->assertOk()->json('operator.description');

        $this->assertLessThanOrEqual(1500, mb_strlen($description));
        $this->assertGreaterThan(1400, mb_strlen($description));
        $this->assertStringEndsWith('...', $description);
        $this->assertMatchesRegularExpression('/(day|every|diving|Great)\.\.\.$/', $description);
    }

    public function test_an_unknown_operator_is_404_everywhere(): void
    {
        foreach (['', '/boats', '/departures', '/trips'] as $tail) {
            $this->asTopside()->getJson('/api/topside/operators/999' . $tail)->assertStatus(404);
        }
    }

    public function test_the_allow_list_hides_every_other_operator_but_not_sites(): void
    {
        config(['services.topside.allowed_operator_ids' => '8, 12']);

        foreach (['', '/boats', '/departures', '/trips'] as $tail) {
            $this->asTopside()->getJson('/api/topside/operators/7' . $tail)->assertStatus(404);
            $this->asTopside()->getJson('/api/topside/operators/8' . $tail)->assertOk();
        }
        // Search only offers what can then be read.
        $this->asTopside()->getJson('/api/topside/operators?search=heron')->assertOk()->assertJsonCount(0, 'operators');
        $this->asTopside()->getJson('/api/topside/operators?search=other')->assertOk()->assertJsonCount(1, 'operators');
        // Sites are public guide pages and are not restricted.
        $this->asTopside()->getJson('/api/topside/sites?search=captain')->assertOk()->assertJsonCount(1, 'sites');
        $this->asTopside()->getJson('/api/topside/sites/1')->assertOk();
        $this->asTopside()->getJson('/api/topside/ping')->assertOk();
    }

    public function test_an_allow_list_with_nothing_usable_in_it_allows_nobody(): void
    {
        config(['services.topside.allowed_operator_ids' => 'seven']);

        $this->asTopside()->getJson('/api/topside/operators/7')->assertStatus(404);
        $this->asTopside()->getJson('/api/topside/operators?search=heron')->assertOk()->assertJsonCount(0, 'operators');
    }

    // ------------------------------------------------------------------
    // Boats

    public function test_boats_are_only_that_operators_and_carry_size_photo_and_its_corrections(): void
    {
        $this->db()->table('operator_boat_overrides')->insert(['boat_id' => 1, 'capacity' => 12, 'name' => 'Pelican II']);

        $response = $this->asTopside()->getJson(self::SLOT . '/api/topside/operators/7/boats')->assertOk()
            ->assertJsonCount(2, 'boats')
            ->assertJsonPath('boats.0', [
                'id' => 3, 'name' => 'Heron Two', 'type' => null, 'capacity' => null, 'tec_capacity' => null,
                'manufacturer' => null, 'length_ft' => null, 'beam_ft' => null, 'photo_url' => null,
            ])
            ->assertJsonPath('boats.1', [
                'id' => 1, 'name' => 'Pelican II', 'type' => 'Dive Special', 'capacity' => 12, 'tec_capacity' => 10,
                'manufacturer' => 'Newton', 'length_ft' => 46, 'beam_ft' => 16,
                'photo_url' => 'https://divers-hub.com/assets/img/illustrations/boats/1.jpeg',
            ]);

        $this->assertStringNotContainsString('Someone Elses Boat', $response->getContent());
        $this->assertSame('Pelican', $this->db()->table('boats')->where('id', 1)->value('name'));
    }

    // ------------------------------------------------------------------
    // Departures

    public function test_departures_group_by_time_and_boat_whatever_the_trip_is_called(): void
    {
        $day = fn (int $n) => now()->addDays($n)->toDateString();
        $this->db()->table('trips')->insert([
            $this->tripRow($day(1), ['tripName' => 'Captain Dan']),
            $this->tripRow($day(2), ['tripName' => 'Lady Luck', 'checkInTime' => '07:30']),
            $this->tripRow($day(3), ['tripName' => 'Nursery']),
            $this->tripRow($day(3), ['tripName' => 'Nursery']),                              // listed twice: counts once
            $this->tripRow(now()->subDays(3)->toDateString(), ['tripName' => 'Captain Dan']),
            $this->tripRow($day(1), ['departureTime' => '13:30', 'tripName' => 'Afternoon reef']),
            $this->tripRow($day(400)),                                                        // outside the window
            $this->tripRow($day(1), ['operatorId' => 8, 'tripName' => 'Theirs', 'boatId' => '2']), // another operator
        ]);

        $response = $this->asTopside()->getJson('/api/topside/operators/7/departures?days=60')->assertOk()
            ->assertJsonPath('from', now()->subDays(60)->toDateString())
            ->assertJsonPath('to', now()->addDays(60)->toDateString())
            ->assertJsonPath('trips_read', 6)
            ->assertJsonCount(2, 'departures')
            ->assertJsonPath('departures.0.departure_time', '08:30')
            ->assertJsonPath('departures.0.check_in_time', '07:45')
            ->assertJsonPath('departures.0.boat_id', 1)
            ->assertJsonPath('departures.0.boat_name', 'Pelican')
            ->assertJsonPath('departures.0.price', 85)
            ->assertJsonPath('departures.0.trip_type', 'Recreational - 2 Tanks')
            ->assertJsonPath('departures.0.occurrences', 4)
            ->assertJsonPath('departures.0.first_date', now()->subDays(3)->toDateString())
            ->assertJsonPath('departures.0.last_date', $day(3))
            ->assertJsonPath('departures.0.names_distinct', 3)
            ->assertJsonPath('departures.0.sample_names.0', ['name' => 'Captain Dan', 'count' => 2])
            ->assertJsonPath('departures.1.departure_time', '13:30')
            ->assertJsonPath('departures.1.occurrences', 1);

        $this->assertSame(4, array_sum($response->json('departures.0.weekdays')));
        $this->assertSame(['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'], array_keys($response->json('departures.0.weekdays')));
        $this->assertStringNotContainsString('Theirs', $response->getContent());
    }

    public function test_a_departure_time_of_midnight_is_sent_as_unknown(): void
    {
        $this->db()->table('trips')->insert([
            $this->tripRow(now()->addDays(1)->toDateString(), ['departureTime' => '00:00', 'checkInTime' => '00:00']),
            $this->tripRow(now()->addDays(2)->toDateString(), ['departureTime' => '00:00', 'checkInTime' => '00:00']),
        ]);

        $this->asTopside()->getJson('/api/topside/operators/7/departures')->assertOk()
            ->assertJsonCount(1, 'departures')
            ->assertJsonPath('departures.0.departure_time', null)
            ->assertJsonPath('departures.0.check_in_time', null)
            ->assertJsonPath('departures.0.occurrences', 2);

        $this->asTopside()->getJson('/api/topside/operators/7/trips')->assertOk()
            ->assertJsonPath('trips.0.departure_time', null)
            ->assertJsonPath('trips.0.check_in_time', null);
    }

    public function test_a_trips_boat_is_found_by_id_then_by_name_and_carries_the_operators_renaming(): void
    {
        $this->db()->table('operator_boat_overrides')->insert(['boat_id' => 1, 'name' => 'Pelican II']);
        $day = fn (int $n) => now()->addDays($n)->toDateString();
        $this->db()->table('trips')->insert([
            // The crawler's text is stale and cut short; the id is what links the trip.
            $this->tripRow($day(1), ['boatId' => '1', 'boatName' => 'Pelic']),
            // No id: the name as Divers Hub lists the boat still finds it.
            $this->tripRow($day(2), ['boatId' => null, 'boatName' => 'pelican']),
            // No id: the operator's own new name finds it too.
            $this->tripRow($day(3), ['boatId' => '', 'boatName' => 'Pelican II']),
            // Not a number and not a boat we know: the text as read, no id.
            $this->tripRow($day(4), ['boatId' => 'n/a', 'boatName' => 'Chartered RIB']),
            // An id with no boats row behind it.
            $this->tripRow($day(5), ['boatId' => '4444', 'boatName' => null]),
        ]);

        $this->asTopside()->getJson('/api/topside/operators/7/departures')->assertOk()
            ->assertJsonCount(3, 'departures')
            ->assertJsonPath('departures.0.boat_id', 1)
            ->assertJsonPath('departures.0.boat_name', 'Pelican II')
            ->assertJsonPath('departures.0.occurrences', 3);

        $trips = $this->asTopside()->getJson('/api/topside/operators/7/trips')->assertOk()->json('trips');
        $this->assertSame([1, 1, 1, null, null], array_column($trips, 'boat_id'));
        $this->assertSame(['Pelican II', 'Pelican II', 'Pelican II', 'Chartered RIB', null], array_column($trips, 'boat_name'));
    }

    public function test_the_days_window_is_kept_within_limits(): void
    {
        $this->asTopside()->getJson('/api/topside/operators/7/departures?days=100000')->assertOk()
            ->assertJsonPath('to', now()->addDays(180)->toDateString());
        $this->asTopside()->getJson('/api/topside/operators/7/departures?days=-5')->assertOk()
            ->assertJsonPath('to', now()->addDays(7)->toDateString());
        foreach (['', '?days=', '?days=abc', '?days[]=30'] as $query) {
            $this->asTopside()->getJson('/api/topside/operators/7/departures' . $query)->assertOk()
                ->assertJsonPath('to', now()->addDays(60)->toDateString());
        }
        $this->asTopside()->getJson('/api/topside/operators/7/departures')->assertOk()
            ->assertJsonPath('trips_read', 0)
            ->assertJsonPath('departures', []);
    }

    // ------------------------------------------------------------------
    // Trips

    public function test_trips_come_back_one_by_one_with_their_sites(): void
    {
        $day = fn (int $n) => now()->addDays($n)->toDateString();
        $this->db()->table('trips')->insert([
            $this->tripRow($day(2), ['tripName' => 'Captain Dan / Dania Ledge', 'siteId' => '1, 3,1', 'siteIdStatus' => 'confirmed', 'tripFreeSpots' => '27', 'tags' => 'WRE']),
            $this->tripRow($day(1), ['tripName' => 'Mystery reef', 'siteId' => '3', 'siteIdStatus' => 'suggested', 'tripFreeSpots' => '1000', 'tripPrice' => null]),
            // Hidden site 2 and a site that does not exist are dropped from the trip.
            $this->tripRow($day(3), ['tripName' => 'Secret spot', 'siteId' => '2,9999', 'siteIdStatus' => 'confirmed', 'tripFreeSpots' => '0']),
            $this->tripRow($day(4), ['tripName' => 'No sites yet', 'siteId' => null, 'siteIdStatus' => null, 'tripFreeSpots' => '']),
            $this->tripRow($day(1), ['operatorId' => 8, 'tripName' => 'Theirs', 'boatId' => '2', 'siteId' => '4']),
            $this->tripRow($day(90), ['tripName' => 'Too far ahead']),
            $this->tripRow(now()->subDays(1)->toDateString(), ['tripName' => 'Yesterday']),
        ]);

        $response = $this->asTopside()->getJson(self::SLOT . '/api/topside/operators/7/trips')->assertOk()
            ->assertJsonPath('from', now()->toDateString())
            ->assertJsonPath('to', now()->addDays(60)->toDateString())
            ->assertJsonPath('count', 4)
            ->assertJsonPath('truncated', false)
            ->assertJsonCount(4, 'trips')
            ->assertJsonPath('trips.0', [
                'date' => $day(1), 'departure_time' => '08:30', 'check_in_time' => '07:45', 'name' => 'Mystery reef',
                'boat_id' => 1, 'boat_name' => 'Pelican', 'price' => null, 'trip_type' => 'Recreational - 2 Tanks',
                'tags' => null, 'free_spots' => null, 'site_ids' => [3], 'sites_confirmed' => false,
            ])
            ->assertJsonPath('trips.1.name', 'Captain Dan / Dania Ledge')
            ->assertJsonPath('trips.1.price', 85)
            ->assertJsonPath('trips.1.tags', 'WRE')
            ->assertJsonPath('trips.1.free_spots', 27)
            ->assertJsonPath('trips.1.site_ids', [1, 3])
            ->assertJsonPath('trips.1.sites_confirmed', true)
            ->assertJsonPath('trips.2.site_ids', [])
            ->assertJsonPath('trips.2.sites_confirmed', false)
            ->assertJsonPath('trips.2.free_spots', 0)
            ->assertJsonPath('trips.3.site_ids', [])
            ->assertJsonPath('trips.3.free_spots', null)
            // One summary for every site named, and only those.
            ->assertJsonCount(2, 'sites')
            ->assertJsonPath('sites.0.id', 1)
            ->assertJsonPath('sites.0.name', 'Captain Dan Wreck')
            ->assertJsonPath('sites.1.id', 3);

        $content = $response->getContent();
        foreach (['Secret Wreck', 'Theirs', 'Too far ahead', 'Yesterday', 'Another Reef', 'beta-slot'] as $never) {
            $this->assertStringNotContainsString($never, $content);
        }
        // Trip ids are not sent: the crawlers reload trips and ids change.
        $this->assertArrayNotHasKey('id', $response->json('trips.0'));
    }

    public function test_the_same_trip_listed_twice_is_sent_once(): void
    {
        $date = now()->addDays(1)->toDateString();
        $this->db()->table('trips')->insert([
            $this->tripRow($date, ['tripName' => 'Captain Dan']),
            $this->tripRow($date, ['tripName' => ' captain dan ']),
            $this->tripRow($date, ['tripName' => 'Captain Dan', 'boatId' => null]),   // found by its name: the same boat
            $this->tripRow($date, ['tripName' => 'Captain Dan', 'departureTime' => '13:30']),
        ]);

        $this->asTopside()->getJson('/api/topside/operators/7/trips')->assertOk()
            ->assertJsonPath('count', 2)
            ->assertJsonCount(2, 'trips');
    }

    public function test_two_rows_alike_that_name_no_boat_are_both_sent_because_they_may_be_two_boats(): void
    {
        $date = now()->addDays(1)->toDateString();
        $this->db()->table('trips')->insert([
            $this->tripRow($date, ['tripName' => 'Nursery', 'boatId' => null, 'boatName' => null]),
            $this->tripRow($date, ['tripName' => 'Nursery', 'boatId' => '', 'boatName' => '  ']),
        ]);

        $this->asTopside()->getJson('/api/topside/operators/7/trips')->assertOk()
            ->assertJsonPath('count', 2)
            ->assertJsonPath('trips.0.boat_id', null)
            ->assertJsonPath('trips.0.boat_name', null);
        // As a departure they are one time with no boat, and both are counted there too.
        $this->asTopside()->getJson('/api/topside/operators/7/departures')->assertOk()
            ->assertJsonCount(1, 'departures')
            ->assertJsonPath('departures.0.boat_id', null)
            ->assertJsonPath('departures.0.boat_name', null)
            ->assertJsonPath('departures.0.occurrences', 2);
    }

    public function test_departures_and_trips_count_the_same_trips_with_and_without_a_boat(): void
    {
        $noBoat = ['boatId' => null, 'boatName' => null, 'tripName' => 'Night Dive', 'departureTime' => '18:30'];
        $rows = [];
        foreach ([1, 2, 3] as $n) {
            $date = now()->addDays($n)->toDateString();
            $rows[] = $this->tripRow($date, $noBoat);
            $rows[] = $this->tripRow($date, $noBoat);                       // no boat, listed twice: may be two boats
            $rows[] = $this->tripRow($date, ['tripName' => 'Captain Dan']);
            $rows[] = $this->tripRow($date, ['tripName' => 'Captain Dan']); // one boat, listed twice: once
        }
        $this->db()->table('trips')->insert($rows);

        $from = now()->toDateString();
        $to = now()->addDays(60)->toDateString();
        $trips = $this->asTopside()->getJson("/api/topside/operators/7/trips?from=$from&to=$to")->assertOk()
            ->assertJsonPath('count', 9)
            ->json('trips');
        $departures = $this->asTopside()->getJson('/api/topside/operators/7/departures?days=60')->assertOk()
            ->assertJsonPath('trips_read', 12)
            ->assertJsonCount(2, 'departures')
            ->json('departures');

        $listed = ['none' => 0, 'boat' => 0];
        foreach ($trips as $trip) {
            $listed[$trip['boat_id'] === null && $trip['boat_name'] === null ? 'none' : 'boat']++;
        }
        $seen = ['none' => 0, 'boat' => 0];
        foreach ($departures as $departure) {
            $seen[$departure['boat_id'] === null && $departure['boat_name'] === null ? 'none' : 'boat'] += $departure['occurrences'];
            $this->assertSame($departure['occurrences'], array_sum($departure['weekdays']));
        }
        $this->assertSame(['none' => 6, 'boat' => 3], $listed);
        $this->assertSame($listed, $seen);
    }

    public function test_broken_text_in_a_trip_does_not_stop_departures_or_trips_from_answering(): void
    {
        $date = now()->addDays(1)->toDateString();
        $this->db()->table('trips')->insert([
            $this->tripRow($date, ['tripName' => "Night \xC3\x28 Dive", 'tripType' => "Rec \xE2\x82", 'boatId' => null, 'boatName' => "Sea \xFF Mi Amor"]),
            $this->tripRow($date, ['tripName' => "Wreck \xF0\x9F", 'tripType' => "\xFF"]),
        ]);

        $departures = $this->asTopside()->getJson('/api/topside/operators/7/departures')->assertOk()
            ->assertJsonPath('trips_read', 2)
            ->assertJsonCount(2, 'departures')
            ->json('departures');
        $byBoat = collect($departures)->keyBy(fn ($d) => $d['boat_id'] ?? 'none');
        $this->assertSame('Pelican', $byBoat[1]['boat_name']);
        $this->assertStringStartsWith('Wreck', $byBoat[1]['sample_names'][0]['name']);
        $this->assertStringStartsWith('Sea ', $byBoat['none']['boat_name']);
        $this->assertStringEndsWith(' Mi Amor', $byBoat['none']['boat_name']);
        $this->assertStringStartsWith('Rec', $byBoat['none']['trip_type']);
        $this->assertStringStartsWith('Night ', $byBoat['none']['sample_names'][0]['name']);

        $this->asTopside()->getJson('/api/topside/operators/7/trips')->assertOk()->assertJsonPath('count', 2);
    }

    public function test_the_trips_window_is_at_most_120_days_and_bad_dates_fall_back_to_the_defaults(): void
    {
        $this->asTopside()->getJson('/api/topside/operators/7/trips?from=2026-01-01&to=2027-01-01')->assertOk()
            ->assertJsonPath('from', '2026-01-01')->assertJsonPath('to', '2026-05-01');
        $this->asTopside()->getJson('/api/topside/operators/7/trips?from=2026-03-10&to=2026-03-01')->assertOk()
            ->assertJsonPath('from', '2026-03-10')->assertJsonPath('to', '2026-03-10');
        $this->asTopside()->getJson('/api/topside/operators/7/trips?from=tomorrow&to[]=x')->assertOk()
            ->assertJsonPath('from', now()->toDateString())->assertJsonPath('to', now()->addDays(60)->toDateString());
        foreach (['2026-02-31', '0000-00-00', '9999-12-31', '1000-01-01', '2026-1-5', '20260105'] as $bad) {
            $this->asTopside()->getJson('/api/topside/operators/7/trips?from=' . $bad)->assertOk()
                ->assertJsonPath('from', now()->toDateString())->assertJsonPath('to', now()->addDays(60)->toDateString());
        }
    }

    public function test_an_id_too_long_to_be_one_is_not_found_rather_than_an_error(): void
    {
        foreach (['/operators/%s', '/operators/%s/boats', '/operators/%s/departures', '/operators/%s/trips', '/sites/%s'] as $path) {
            $this->asTopside()->getJson('/api/topside' . sprintf($path, '99999999999999999999'))->assertStatus(404);
            $this->asTopside()->getJson('/api/topside' . sprintf($path, 'abc'))->assertStatus(404);
        }
        $this->asTopside()->getJson('/api/topside/sites?ids=99999999999999999999,1')->assertOk()->assertJsonCount(1, 'sites');
        $this->asTopside()->getJson('/api/topside/sites?search=dan&offset=-5')->assertOk()->assertJsonCount(2, 'sites');
        $this->asTopside()->getJson('/api/topside/sites?search=dan&offset=99999999999999999999')->assertOk()->assertJsonCount(0, 'sites');
        // Bytes that are not text read as a search that finds nothing.
        $this->asTopside()->getJson('/api/topside/sites?search=%FF%FE%FA')->assertOk()->assertJsonCount(0, 'sites');
        $this->asTopside()->getJson('/api/topside/operators?search=%FF%FE%FA')->assertOk()->assertJsonCount(0, 'operators');
    }

    public function test_more_than_1500_trips_are_cut_off_and_say_so(): void
    {
        $rows = [];
        foreach (range(1, 1510) as $n) {
            $rows[] = $this->tripRow(now()->addDays($n % 50)->toDateString(), ['tripName' => 'Trip ' . $n]);
        }
        foreach (array_chunk($rows, 50) as $chunk) {
            $this->db()->table('trips')->insert($chunk);
        }

        $this->asTopside()->getJson('/api/topside/operators/7/trips')->assertOk()
            ->assertJsonPath('truncated', true)
            ->assertJsonPath('count', 1500)
            ->assertJsonCount(1500, 'trips');
    }

    // ------------------------------------------------------------------
    // Sites

    public function test_sites_search_by_name_or_other_name_names_that_start_with_the_text_first(): void
    {
        $this->asTopside()->getJson('/api/topside/sites?search=dan')->assertOk()
            ->assertJsonCount(2, 'sites')
            ->assertJsonPath('sites.0.name', 'Dania Ledge')          // starts with the text
            ->assertJsonPath('sites.1.name', 'Captain Dan Wreck')    // only contains it
            ->assertJsonPath('more', false);

        $this->asTopside()->getJson('/api/topside/sites?search=the dan')->assertOk()
            ->assertJsonCount(1, 'sites')->assertJsonPath('sites.0.id', 1);

        $this->asTopside()->getJson('/api/topside/sites?search=w')->assertOk()->assertJsonCount(0, 'sites');
        $this->asTopside()->getJson('/api/topside/sites')->assertOk()->assertJsonCount(0, 'sites');
        $this->asTopside()->getJson('/api/topside/sites?search=%25%25')->assertOk()->assertJsonCount(0, 'sites');
    }

    public function test_a_site_summary_carries_what_a_card_needs(): void
    {
        $site = $this->asTopside()->getJson(self::SLOT . '/api/topside/sites?search=captain')->assertOk()->json('sites.0');

        $this->assertSame([
            'id', 'name', 'also_known_as', 'type', 'city', 'max_depth_ft', 'avg_depth_ft', 'level', 'level_name', 'access',
            'description', 'url', 'photos',
        ], array_keys($site));
        $this->assertSame(1, $site['id']);
        $this->assertSame('The Dan', $site['also_known_as']);
        $this->assertSame('wreck', $site['type']);
        $this->assertSame('Pompano Beach', $site['city']);   // the full name the site page prints, not the coast code
        $this->assertSame(110, $site['max_depth_ft']);
        $this->assertSame(90, $site['avg_depth_ft']);
        $this->assertSame(1, $site['level']);
        $this->assertSame('Advanced Open Water', $site['level_name']);
        $this->assertSame('Hot Drop', $site['access']);
        $this->assertSame('https://divers-hub.com/SiteDetails/captain-dan', $site['url']);
        $this->assertSame([], $site['photos']);

        // Quill Delta in, one plain paragraph out, at most 400 characters, cut at a word.
        $this->assertStringStartsWith('A 175 foot tender sunk as a reef. Lots of life', $site['description']);
        $this->assertLessThanOrEqual(400, mb_strlen($site['description']));
        $this->assertStringEndsWith('...', $site['description']);
        $this->assertStringNotContainsString('ops', $site['description']);
        $this->assertStringNotContainsString("\n", $site['description']);
    }

    public function test_a_site_with_little_filled_in_sends_nulls(): void
    {
        $site = $this->asTopside()->getJson('/api/topside/sites?ids=4')->assertOk()->json('sites.0');

        foreach (['also_known_as', 'city', 'max_depth_ft', 'avg_depth_ft', 'level', 'level_name', 'access', 'description'] as $field) {
            $this->assertNull($site[$field], $field);
        }
        // No slug: the page address falls back to the id.
        $this->assertSame('https://divers-hub.com/SiteDetails/4', $site['url']);
    }

    public function test_sites_by_ids_come_back_in_the_order_asked_at_most_fifty(): void
    {
        $this->asTopside()->getJson('/api/topside/sites?ids=3,1,3,abc,-4,9999')->assertOk()
            ->assertJsonCount(2, 'sites')
            ->assertJsonPath('sites.0.id', 3)
            ->assertJsonPath('sites.1.id', 1);

        $this->asTopside()->getJson('/api/topside/sites?ids=')->assertOk()->assertJsonCount(0, 'sites');

        $rows = [];
        foreach (range(100, 160) as $id) {
            $rows[] = ['id' => $id, 'name' => 'Reef ' . $id, '_hidden' => 0];
        }
        $this->db()->table('sites')->insert($rows);
        $this->asTopside()->getJson('/api/topside/sites?ids=' . implode(',', range(100, 160)))->assertOk()
            ->assertJsonCount(50, 'sites')
            ->assertJsonPath('sites.49.id', 149);
    }

    public function test_site_search_can_be_narrowed_by_type_and_paged(): void
    {
        $rows = [];
        foreach (range(1, 25) as $n) {
            $rows[] = ['name' => sprintf('Paging Reef %02d', $n), 'type' => 'reef', '_hidden' => 0];
        }
        $this->db()->table('sites')->insert($rows);

        $this->asTopside()->getJson('/api/topside/sites?search=paging')->assertOk()
            ->assertJsonCount(20, 'sites')->assertJsonPath('more', true)
            ->assertJsonPath('sites.0.name', 'Paging Reef 01');
        $this->asTopside()->getJson('/api/topside/sites?search=paging&offset=20')->assertOk()
            ->assertJsonCount(5, 'sites')->assertJsonPath('more', false)
            ->assertJsonPath('sites.0.name', 'Paging Reef 21');

        $this->asTopside()->getJson('/api/topside/sites?search=dan&type=wreck')->assertOk()
            ->assertJsonCount(1, 'sites')->assertJsonPath('sites.0.name', 'Captain Dan Wreck');
        $this->asTopside()->getJson('/api/topside/sites?search=dan&type=REEF')->assertOk()
            ->assertJsonCount(1, 'sites')->assertJsonPath('sites.0.name', 'Dania Ledge');
    }

    public function test_hidden_sites_are_never_returned_by_search_ids_detail_or_a_trip(): void
    {
        $this->db()->table('photos')->insert(['id' => 50, 'siteId' => 2, 'file' => 'secret.jpg', 'credit' => 'Nobody']);
        $this->makePhotoFiles('secret');
        $this->db()->table('trips')->insert($this->tripRow(now()->addDays(1)->toDateString(), ['siteId' => '2', 'siteIdStatus' => 'confirmed']));

        $this->asTopside()->getJson('/api/topside/sites?search=secret')->assertOk()->assertJsonCount(0, 'sites');
        $this->asTopside()->getJson('/api/topside/sites?search=wreck')->assertOk()->assertJsonCount(1, 'sites');
        $this->asTopside()->getJson('/api/topside/sites?search=hush')->assertOk()->assertJsonCount(0, 'sites');   // its other name
        $this->asTopside()->getJson('/api/topside/sites?ids=2')->assertOk()->assertJsonCount(0, 'sites');
        $this->asTopside()->getJson('/api/topside/sites?ids=1,2')->assertOk()->assertJsonCount(1, 'sites');
        $this->asTopside()->getJson('/api/topside/sites/2')->assertStatus(404);
        $this->asTopside()->getJson('/api/topside/sites/9999')->assertStatus(404);

        $trips = $this->asTopside()->getJson('/api/topside/operators/7/trips')->assertOk();
        $trips->assertJsonPath('trips.0.site_ids', [])->assertJsonCount(0, 'sites');
        $this->assertStringNotContainsString('secret', strtolower($trips->getContent()));
    }

    public function test_site_detail_is_the_summary_plus_the_long_texts_wreck_facts_rating_and_position(): void
    {
        $response = $this->asTopside()->getJson(self::SLOT . '/api/topside/sites/1')->assertOk();
        $site = $response->json('site');

        $this->assertSame([
            'id', 'name', 'also_known_as', 'type', 'city', 'max_depth_ft', 'avg_depth_ft', 'level', 'level_name', 'access',
            'description', 'url', 'photos', 'route', 'conditions', 'history', 'wreck', 'rating', 'votes', 'latitude', 'longitude',
        ], array_keys($site));

        // The full description, paragraphs kept, where the summary stops at 400 characters.
        $this->assertStringStartsWith("A 175 foot tender sunk as a reef.\n\nLots of life on the deck.", $site['description']);
        $this->assertGreaterThan(900, mb_strlen($site['description']));
        $this->assertStringEndsNotWith('...', $site['description']);
        $this->assertSame('Drop on the bow and work aft.', $site['route']);
        $this->assertSame('Mild current, 50 ft of visibility on a good day.', $site['conditions']);
        $this->assertSame('Built in 1939. Sunk in 2004.', $site['history']);
        $this->assertSame(['ship_type' => 'Tender', 'length_ft' => 175, 'beam_ft' => 30, 'sunk' => '2004'], $site['wreck']);
        $this->assertSame(4.5, $site['rating']);
        $this->assertSame(2, $site['votes']);
        $this->assertEqualsWithDelta(26.218933, $site['latitude'], 0.000001);
        $this->assertEqualsWithDelta(-80.066117, $site['longitude'], 0.000001);
        $this->assertSame('https://divers-hub.com/SiteDetails/captain-dan', $site['url']);

        // Never sent: other operators that dive here, the internal tag, the 3D model, the admin token.
        foreach (['visitingOperators', 'W123', 'model.glb', 'internal-site-token', 'beta-slot'] as $never) {
            $this->assertStringNotContainsString($never, $response->getContent());
        }
    }

    public function test_a_reef_has_no_wreck_facts_and_a_site_nobody_rated_has_no_rating(): void
    {
        $this->asTopside()->getJson('/api/topside/sites/3')->assertOk()
            ->assertJsonPath('site.wreck', null)          // wreckData is written for reefs too, with empty values
            ->assertJsonPath('site.rating', null)
            ->assertJsonPath('site.votes', 0)
            ->assertJsonPath('site.route', null)
            ->assertJsonPath('site.history', null)
            ->assertJsonPath('site.latitude', null)
            // Saved as plain words, not as a Delta: sent as it is.
            ->assertJsonPath('site.description', 'A long ledge with plenty of lobster. Depth < 60 ft all the way.');
    }

    public function test_the_lines_the_new_site_form_starts_with_are_not_sent_as_text(): void
    {
        // Exactly what the form saves when nobody types over its starting line.
        $placeholder = fn (string $what) => json_encode(['ops' => [
            ['insert' => "Type $what of "], ['attributes' => ['bold' => true], 'insert' => 'dive site'], ['insert' => " here\n"],
        ]]);
        $this->db()->table('sites')->where('id', 1)->update([
            'desc' => $placeholder('description'), 'route' => $placeholder('typical route'),
            'typicalConditions' => $placeholder('typical conditions'), 'history' => $placeholder('history'),
        ]);

        $this->asTopside()->getJson('/api/topside/sites/1')->assertOk()
            ->assertJsonPath('site.description', null)
            ->assertJsonPath('site.route', null)
            ->assertJsonPath('site.conditions', null)
            ->assertJsonPath('site.history', null);
        $this->asTopside()->getJson('/api/topside/sites?ids=1')->assertOk()->assertJsonPath('sites.0.description', null);
    }

    public function test_history_is_sent_for_wrecks_only_as_on_the_site_page(): void
    {
        $this->db()->table('sites')->where('id', 3)->update(['history' => json_encode(['ops' => [['insert' => "Named after a town.\n"]]])]);

        $this->asTopside()->getJson('/api/topside/sites/3')->assertOk()->assertJsonPath('site.history', null);
        $this->asTopside()->getJson('/api/topside/sites/1')->assertOk()->assertJsonPath('site.history', 'Built in 1939. Sunk in 2004.');
    }

    public function test_a_very_long_description_is_cut_at_4000_characters_in_the_detail(): void
    {
        $long = json_encode(['ops' => [['insert' => str_repeat('Plenty to see along the ledge. ', 300)]]]);
        $this->db()->table('sites')->where('id', 3)->update(['desc' => $long]);

        $description = $this->asTopside()->getJson('/api/topside/sites/3')->assertOk()->json('site.description');

        $this->assertLessThanOrEqual(4000, mb_strlen($description));
        $this->assertGreaterThan(3900, mb_strlen($description));
        $this->assertStringEndsWith('...', $description);
    }

    // ------------------------------------------------------------------
    // Photos

    public function test_photos_are_the_curated_gallery_with_the_sites_chosen_photo_first(): void
    {
        $rows = [];
        foreach (range(1, 6) as $n) {
            $rows[] = ['id' => 10 + $n, 'siteId' => 1, 'file' => "17153685{$n}_dan-$n.JPG", 'desc' => $n === 5 ? 'The wheelhouse' : null, 'credit' => $n === 1 ? 'Jane Diver' : null];
            $this->makePhotoFiles("17153685{$n}_dan-$n");
        }
        $rows[] = ['id' => 30, 'siteId' => 3, 'file' => 'elsewhere.jpg', 'desc' => null, 'credit' => 'Someone Else'];
        $this->makePhotoFiles('elsewhere');
        $this->db()->table('photos')->insert($rows);
        $this->db()->table('sites')->where('id', 1)->update(['heroPhotoId' => 15]);

        $response = $this->asTopside()->getJson(self::SLOT . '/api/topside/sites?search=captain')->assertOk()
            ->assertJsonCount(4, 'sites.0.photos')   // at most four in a summary
            ->assertJsonPath('sites.0.photos.0', [
                'id' => 15,
                'url' => 'https://divers-hub.com/assets/img/sites/web/171536855_dan-5.webp',
                'thumb_url' => 'https://divers-hub.com/assets/img/sites/web/thumb/171536855_dan-5.webp',
                'credit' => null,
                'caption' => 'The wheelhouse',
                'is_hero' => true,
            ])
            ->assertJsonPath('sites.0.photos.1.id', 11)
            ->assertJsonPath('sites.0.photos.1.credit', 'Jane Diver')
            ->assertJsonPath('sites.0.photos.1.is_hero', false)
            ->assertJsonPath('sites.0.photos.2.id', 12)
            ->assertJsonPath('sites.0.photos.3.id', 13);
        $this->assertStringNotContainsString('elsewhere', $response->getContent());

        // The detail carries the whole gallery (up to twelve), same order.
        $this->asTopside()->getJson('/api/topside/sites/1')->assertOk()
            ->assertJsonCount(6, 'site.photos')
            ->assertJsonPath('site.photos.0.id', 15)
            ->assertJsonPath('site.photos.5.id', 16);

        // With no photo chosen, oldest first and none marked.
        $this->db()->table('sites')->where('id', 1)->update(['heroPhotoId' => null]);
        $photos = $this->asTopside()->getJson('/api/topside/sites?ids=1')->assertOk()->json('sites.0.photos');
        $this->assertSame([11, 12, 13, 14], array_column($photos, 'id'));
        $this->assertSame([false, false, false, false], array_column($photos, 'is_hero'));
    }

    public function test_the_detail_sends_at_most_twelve_photos(): void
    {
        $rows = [];
        foreach (range(1, 15) as $n) {
            $rows[] = ['id' => 200 + $n, 'siteId' => 1, 'file' => "many-$n.jpg"];
            $this->makePhotoFiles("many-$n");
        }
        $this->db()->table('photos')->insert($rows);

        $this->asTopside()->getJson('/api/topside/sites/1')->assertOk()->assertJsonCount(12, 'site.photos');
    }

    public function test_a_photo_with_no_web_size_copy_is_left_out_so_the_camera_original_is_never_sent(): void
    {
        File::put($this->publicDir . '/assets/img/sites/original-only.jpg', 'a 12 MB camera original');
        $this->makePhotoFiles('web-but-no-thumb', false);
        $this->makePhotoFiles('diver_1700000000_upload');
        $this->makePhotoFiles('has both');
        $this->db()->table('photos')->insert([
            ['id' => 40, 'siteId' => 1, 'file' => 'original-only.jpg', 'credit' => 'A'],
            ['id' => 41, 'siteId' => 1, 'file' => 'web-but-no-thumb.png', 'credit' => 'B'],
            ['id' => 42, 'siteId' => 1, 'file' => 'diver_1700000000_upload.webp', 'credit' => 'A diver'],
            ['id' => 43, 'siteId' => 1, 'file' => 'has both.jpeg', 'credit' => 'C'],
            ['id' => 44, 'siteId' => 1, 'file' => '', 'credit' => 'D'],
            ['id' => 45, 'siteId' => 1, 'file' => null, 'credit' => 'E'],
        ]);
        // The chosen photo has no copy: it is left out like any other, and nothing is marked.
        $this->db()->table('sites')->where('id', 1)->update(['heroPhotoId' => 40]);

        $response = $this->asTopside()->getJson('/api/topside/sites/1')->assertOk()
            ->assertJsonCount(2, 'site.photos')
            ->assertJsonPath('site.photos.0', [
                'id' => 41, 'url' => 'https://divers-hub.com/assets/img/sites/web/web-but-no-thumb.webp',
                'thumb_url' => null, 'credit' => 'B', 'caption' => null, 'is_hero' => false,
            ])
            // A space in a file name must not break the address.
            ->assertJsonPath('site.photos.1.url', 'https://divers-hub.com/assets/img/sites/web/has%20both.webp')
            ->assertJsonPath('site.photos.1.thumb_url', 'https://divers-hub.com/assets/img/sites/web/thumb/has%20both.webp');

        $this->assertStringNotContainsString('original-only', $response->getContent());
        $this->assertStringNotContainsString('diver_', $response->getContent());
    }

    public function test_a_trips_answer_with_many_photos_lists_each_photo_folder_once_instead_of_asking_about_every_file(): void
    {
        // 40 sites with five photos each. In every site: one photo has no
        // web-size copy, one has no thumbnail, three have both.
        $blank = (array) $this->db()->table('sites')->where('id', 4)->first();
        $sites = $photos = $siteIds = [];
        foreach (range(1, 40) as $n) {
            $siteId = 100 + $n;
            $siteIds[] = $siteId;
            $sites[] = ['id' => $siteId, 'name' => sprintf('Reef %03d', $n), 'aka' => null, 'desc' => null, 'level' => null] + $blank;
            foreach (range(1, 5) as $k) {
                $stem = "reef-$n-$k";
                $photos[] = ['id' => $siteId * 10 + $k, 'siteId' => $siteId, 'file' => $stem . '.jpg', 'credit' => 'Jane Diver'];
                if ($k === 1) {
                    File::put($this->publicDir . '/assets/img/sites/' . $stem . '.jpg', 'camera original only');
                } else {
                    $this->makePhotoFiles($stem, $k !== 2);
                }
            }
        }
        $this->db()->table('sites')->insert($sites);
        foreach (array_chunk($photos, 50) as $chunk) {
            $this->db()->table('photos')->insert($chunk);
        }
        $this->db()->table('trips')->insert([
            $this->tripRow(now()->addDays(1)->toDateString(), ['siteId' => implode(',', array_slice($siteIds, 0, 20))]),
            $this->tripRow(now()->addDays(2)->toDateString(), ['siteId' => implode(',', array_slice($siteIds, 20))]),
        ]);
        $made = $this->countPhotoFolderUse();

        $response = $this->asTopside()->getJson('/api/topside/operators/7/trips')->assertOk()->assertJsonCount(40, 'sites');

        // One helper for the whole answer. Each site costs nine questions
        // (one photo with no copy, then four photos in two sizes), 360 in
        // all. Only the first few go to the disk one by one, then each
        // folder is read once.
        $this->assertCount(1, $made);
        $this->assertCount(TopsidePhotoFolders::CHECKS_BEFORE_LISTING, $made[0]->asked);
        $listed = $made[0]->listedFolders;
        sort($listed);
        $this->assertSame([$this->publicDir . '/assets/img/sites/web', $this->publicDir . '/assets/img/sites/web/thumb'], $listed);

        // And the answer is exactly what asking about every file gives.
        foreach ($response->json('sites') as $i => $site) {
            $n = $i + 1;
            $this->assertSame(sprintf('Reef %03d', $n), $site['name']);
            $this->assertSame(
                [
                    ["https://divers-hub.com/assets/img/sites/web/reef-$n-2.webp", null],
                    ["https://divers-hub.com/assets/img/sites/web/reef-$n-3.webp", "https://divers-hub.com/assets/img/sites/web/thumb/reef-$n-3.webp"],
                    ["https://divers-hub.com/assets/img/sites/web/reef-$n-4.webp", "https://divers-hub.com/assets/img/sites/web/thumb/reef-$n-4.webp"],
                    ["https://divers-hub.com/assets/img/sites/web/reef-$n-5.webp", "https://divers-hub.com/assets/img/sites/web/thumb/reef-$n-5.webp"],
                ],
                array_map(fn ($photo) => [$photo['url'], $photo['thumb_url']], $site['photos'])
            );
        }
        $this->assertStringNotContainsString('-1.', implode(' ', array_column(array_merge(...array_column($response->json('sites'), 'photos')), 'url')));
    }

    public function test_one_sites_detail_asks_about_its_own_files_only_and_never_reads_a_whole_folder(): void
    {
        $rows = [];
        foreach (range(1, 12) as $n) {
            $rows[] = ['id' => 300 + $n, 'siteId' => 1, 'file' => "detail-$n.jpg"];
            $this->makePhotoFiles("detail-$n");
        }
        $this->db()->table('photos')->insert($rows);
        $made = $this->countPhotoFolderUse();

        $this->asTopside()->getJson('/api/topside/sites/1')->assertOk()->assertJsonCount(12, 'site.photos');

        $this->assertCount(1, $made);
        $this->assertCount(24, $made[0]->asked);
        $this->assertSame([], $made[0]->listedFolders);
    }

    public function test_each_answer_reads_the_photo_folders_afresh_so_a_new_upload_shows_on_the_next_call(): void
    {
        // Twenty photos of one site. 1 to 6 never get a copy, so they use up
        // six single questions; 7 to 15 use the other eighteen. Whatever is
        // sent from 16 on was found in the folder lists.
        $rows = [];
        foreach (range(1, 20) as $n) {
            $rows[] = ['id' => 400 + $n, 'siteId' => 1, 'file' => sprintf('fresh-%02d.jpg', $n)];
        }
        $this->db()->table('photos')->insert($rows);
        foreach ([7, 8, 9, 10, 11, 12, 13, 14, 15, 19, 20] as $n) {
            $this->makePhotoFiles(sprintf('fresh-%02d', $n));
        }
        $made = $this->countPhotoFolderUse();
        $sent = fn () => array_column($this->asTopside()->getJson('/api/topside/sites/1')->assertOk()->json('site.photos'), 'id');

        $this->assertSame([407, 408, 409, 410, 411, 412, 413, 414, 415, 419, 420], $sent());
        $this->assertCount(2, $made[0]->listedFolders);

        // Three more copies arrive, as after an upload.
        foreach ([16, 17, 18] as $n) {
            $this->makePhotoFiles(sprintf('fresh-%02d', $n));
        }

        $this->assertSame([407, 408, 409, 410, 411, 412, 413, 414, 415, 416, 417, 418], $sent());
        $this->assertCount(2, $made);
        $this->assertCount(2, $made[1]->listedFolders);
    }

    public function test_the_folder_list_gives_the_same_answers_as_asking_about_each_file(): void
    {
        $this->makePhotoFiles('both');
        $this->makePhotoFiles('web only', false);
        File::put($this->publicDir . '/assets/img/sites/web/thumb/thumb-only.webp', 'thumb');
        File::put($this->publicDir . '/assets/img/sites/original.jpg', 'camera original');
        File::put($this->publicDir . '/assets/img/sites/web/notes.txt', 'a file, but not a copy of a photo');
        File::makeDirectory($this->publicDir . '/assets/img/sites/web/share');
        File::put($this->publicDir . '/assets/img/sites/web/share/both.jpg', 'link preview copy');

        $oneByOne = new TopsidePhotoFolders(PHP_INT_MAX);
        $fromLists = new TopsidePhotoFolders(0);
        $both = new CountingPhotoFolders(3);
        $yes = 0;
        foreach (['web', 'web/thumb', 'web/share', '', '../web', 'nowhere'] as $variant) {
            foreach (['both.webp', 'web only.webp', 'thumb-only.webp', 'original.webp', 'original.jpg', 'BOTH.webp', 'both.WEBP',
                'both', '', 'thumb', 'share', 'notes.txt', '.', '..'] as $name) {
                $expected = isset(SitePhoto::SIZES[$variant]) && str_ends_with($name, '.webp')
                    && is_file($this->publicDir . '/assets/img/sites/' . $variant . '/' . $name);
                $yes += (int) $expected;
                $label = "[$variant] [$name]";
                $this->assertSame($expected, $oneByOne->has($variant, $name), 'asked one by one ' . $label);
                $this->assertSame($expected, $fromLists->has($variant, $name), 'from the list ' . $label);
                $this->assertSame($expected, $both->has($variant, $name), 'some of each ' . $label);
            }
        }
        $this->assertSame(4, $yes); // "both" in two sizes, "web only", "thumb-only"
        $this->assertCount(3, $both->asked);
        $this->assertCount(2, $both->listedFolders);
    }

    public function test_once_the_folders_are_listed_no_single_file_is_asked_about_again(): void
    {
        // No files on disk at all: every "yes" below can only come from the list.
        $folders = new class(3) extends CountingPhotoFolders {
            protected function namesIn(string $folder): array
            {
                $this->listedFolders[] = $folder;
                return str_ends_with($folder, '/thumb') ? ['.', '..', 'a.webp'] : ['.', '..', 'thumb', 'a.webp', 'b.webp', '123.webp'];
            }
        };

        foreach (range(1, 3) as $n) {
            $this->assertFalse($folders->has('web', 'a.webp'));        // asked one by one: not on disk
        }
        foreach (range(1, 50) as $n) {
            $this->assertTrue($folders->has('web', 'a.webp'));
            $this->assertTrue($folders->has('web', 'b.webp'));
            $this->assertTrue($folders->has('web', '123.webp'));
            $this->assertFalse($folders->has('web', 'c.webp'));
            $this->assertFalse($folders->has('web', 'thumb'));
            $this->assertTrue($folders->has('web/thumb', 'a.webp'));
            $this->assertFalse($folders->has('web/thumb', 'b.webp'));
        }
        $this->assertCount(3, $folders->asked);
        $this->assertCount(2, $folders->listedFolders);

        // The address helper uses the same answers.
        $this->assertSame('https://divers-hub.com/assets/img/sites/web/b.webp', TopsideUrls::sitePhotoWeb('b.JPG', $folders));
        $this->assertNull(TopsideUrls::sitePhotoThumb('b.JPG', $folders));
        $this->assertNull(TopsideUrls::sitePhotoWeb('  ', $folders));
        $this->assertNull(TopsideUrls::sitePhotoWeb(null, $folders));
        $this->assertCount(3, $folders->asked);
        $this->assertCount(2, $folders->listedFolders);
    }

    public function test_without_a_helper_the_address_of_one_photo_still_asks_the_disk_about_that_file(): void
    {
        $this->makePhotoFiles('single', false);

        $this->assertSame('https://divers-hub.com/assets/img/sites/web/single.webp', TopsideUrls::sitePhotoWeb('single.jpg'));
        $this->assertNull(TopsideUrls::sitePhotoThumb('single.jpg'));
        $this->assertNull(TopsideUrls::sitePhotoWeb('missing.jpg'));
    }

    public function test_a_photo_folder_that_is_not_there_means_no_photos_not_an_error(): void
    {
        File::deleteDirectory($this->publicDir . '/assets/img/sites');
        $rows = [];
        foreach (range(1, 30) as $n) {
            $rows[] = ['id' => 500 + $n, 'siteId' => 1, 'file' => "gone-$n.jpg"];
        }
        $this->db()->table('photos')->insert($rows);
        $made = $this->countPhotoFolderUse();

        $this->asTopside()->getJson('/api/topside/sites/1')->assertOk()->assertJsonCount(0, 'site.photos');
        $this->assertCount(1, $made[0]->listedFolders);
    }

    // ------------------------------------------------------------------
    // Addresses

    public function test_every_address_is_on_the_public_address_whatever_host_the_request_came_in_on(): void
    {
        $this->seedSomethingOnEveryRoute();

        foreach (['https://beta-slot.example.test', 'http://localhost', 'http://10.0.0.5:8000'] as $host) {
            $addresses = [];
            foreach ($this->everyRoute() as $path) {
                $response = $this->asTopside()->getJson($host . '/api/topside' . $path)->assertOk();
                $body = $response->json();
                array_walk_recursive($body, function ($value, $key) use (&$addresses) {
                    // ping's public_url is the bare address itself, checked in its own test.
                    if (is_string($key) && $key !== 'public_url' && ($key === 'url' || str_ends_with($key, '_url')) && $value !== null) {
                        $addresses[] = $value;
                    }
                });
                foreach (['beta-slot', 'localhost', '10.0.0.5', '127.0.0.1'] as $never) {
                    $this->assertStringNotContainsString($never, $response->getContent(), $host . $path);
                }
            }
            // Logo, operator page, boat photo, site page, photo and thumbnail were all seen.
            $this->assertGreaterThanOrEqual(12, count($addresses));
            foreach ($addresses as $address) {
                $this->assertStringStartsWith('https://divers-hub.com/', $address);
            }
        }
    }

    public function test_the_public_address_can_be_set_and_a_broken_setting_falls_back_to_the_real_site(): void
    {
        config(['services.topside.public_url' => 'https://www.example-divers.test/']);
        $this->asTopside()->getJson('/api/topside/ping')->assertOk()->assertJsonPath('public_url', 'https://www.example-divers.test');
        $this->asTopside()->getJson('/api/topside/operators/7')->assertOk()
            ->assertJsonPath('operator.logo_url', 'https://www.example-divers.test/assets/img/operators/bh.png')
            ->assertJsonPath('operator.url', 'https://www.example-divers.test/OperatorDetails/blue-heron-divers');

        foreach (['', null, 'not an address', 'ftp://x'] as $broken) {
            config(['services.topside.public_url' => $broken]);
            $this->asTopside()->getJson('/api/topside/ping')->assertOk()->assertJsonPath('public_url', 'https://divers-hub.com');
        }
    }

    public function test_a_logo_stored_with_a_host_or_without_its_slash_still_comes_out_on_the_public_address(): void
    {
        $this->db()->table('operators')->where('id', 7)->update(['logoUrl' => 'http://localhost:8000/assets/img/operators/bh.png']);
        $this->asTopside()->getJson('/api/topside/operators/7')->assertOk()
            ->assertJsonPath('operator.logo_url', 'https://divers-hub.com/assets/img/operators/bh.png');

        $this->db()->table('operators')->where('id', 7)->update(['logoUrl' => 'img/operators/bh.png']);
        $this->asTopside()->getJson('/api/topside/operators/7')->assertOk()
            ->assertJsonPath('operator.logo_url', 'https://divers-hub.com/assets/img/operators/bh.png');

        $this->db()->table('operators')->where('id', 7)->update(['logoUrl' => '/../../.env']);
        $this->asTopside()->getJson('/api/topside/operators/7')->assertOk()->assertJsonPath('operator.logo_url', null);
    }

    // ------------------------------------------------------------------
    // Read only

    public function test_nothing_writes(): void
    {
        $this->seedSomethingOnEveryRoute();
        $before = $this->everyRow();

        $statements = [];
        $this->db()->listen(function ($query) use (&$statements) {
            $statements[] = $query->sql;
        });
        foreach ($this->everyRoute() as $path) {
            $this->asTopside()->getJson('/api/topside' . $path)->assertOk();
        }

        $this->assertNotEmpty($statements);
        foreach ($statements as $sql) {
            $this->assertMatchesRegularExpression('/^\s*select\b/i', $sql, 'A Topside route ran something other than a read: ' . $sql);
        }
        $this->assertSame($before, $this->everyRow());
    }

    // ------------------------------------------------------------------
    // Helpers

    private function asTopside(): self
    {
        return $this->withHeader('Authorization', 'Bearer ' . self::TOKEN);
    }

    private function db()
    {
        return DB::connection('mysql_trips');
    }

    /** @return array<int, string> one call to every route, each with data behind it */
    private function everyRoute(): array
    {
        return ['/ping', '/operators?search=heron', '/operators/7', '/operators/7/boats', '/operators/7/departures?days=30',
            '/operators/7/trips', '/sites?search=dan', '/sites?ids=1,3', '/sites/1'];
    }

    private function seedSomethingOnEveryRoute(): void
    {
        $this->db()->table('operator_profiles')->insert(['operator_id' => 7, 'display_name' => 'Blue Heron Dive Co.']);
        $this->db()->table('operator_boat_overrides')->insert(['boat_id' => 1, 'capacity' => 12]);
        $this->db()->table('referral_codes')->insert(['code' => 'WEB12345', 'operator_id' => 7, 'placement' => 'website', 'is_active' => true]);
        $this->db()->table('trips')->insert($this->tripRow(now()->addDays(1)->toDateString(), ['siteId' => '1,3', 'siteIdStatus' => 'confirmed']));
        $this->db()->table('photos')->insert([
            ['id' => 60, 'siteId' => 1, 'file' => 'everywhere-1.jpg', 'credit' => 'Jane Diver'],
            ['id' => 61, 'siteId' => 3, 'file' => 'everywhere-2.jpg', 'credit' => null],
        ]);
        $this->makePhotoFiles('everywhere-1');
        $this->makePhotoFiles('everywhere-2');
        $this->db()->table('sites')->where('id', 1)->update(['heroPhotoId' => 60]);
    }

    /** @return array<string, array> every row of every table, to prove a read left them alone */
    private function everyRow(): array
    {
        $all = [];
        foreach (['operators', 'operator_profiles', 'operator_locations', 'boats', 'operator_boat_overrides', 'trips', 'sites',
            'photos', 'referral_codes', 'weatherlocations'] as $table) {
            $all[$table] = $this->db()->table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }
        return $all;
    }

    private function tripRow(string $date, array $over = []): array
    {
        return array_merge([
            'date' => $date, 'operatorId' => 7, 'tripName' => 'Morning reef', 'boatId' => '1', 'boatName' => 'Pelican',
            'departureTime' => '08:30', 'checkInTime' => '07:45', 'tripPrice' => 85, 'tripType' => 'Recreational - 2 Tanks',
            'tags' => null, 'tripFreeSpots' => null, 'siteId' => null, 'siteIdStatus' => null,
        ], $over);
    }

    /**
     * From here on every answer gets a photo folder helper that writes down
     * what it asked the disk. Returns the list they are added to, one per answer.
     *
     * @return \ArrayObject<int, CountingPhotoFolders>
     */
    private function countPhotoFolderUse(): \ArrayObject
    {
        $made = new \ArrayObject();
        $this->app->bind(TopsidePhotoFolders::class, function () use ($made) {
            $made[] = $folders = new CountingPhotoFolders();
            return $folders;
        });
        return $made;
    }

    /** The web-size copy of a photo, and its thumbnail unless told otherwise, where SitePhoto keeps them. */
    private function makePhotoFiles(string $stem, bool $thumb = true): void
    {
        File::put($this->publicDir . '/assets/img/sites/web/' . $stem . '.webp', 'web');
        if ($thumb) {
            File::put($this->publicDir . '/assets/img/sites/web/thumb/' . $stem . '.webp', 'thumb');
        }
    }

    /** Sets, or with null removes, an environment value everywhere env() looks. Put back in tearDown. */
    private function setEnv(string $name, ?string $value): void
    {
        if (!array_key_exists($name, $this->envBefore)) {
            $this->envBefore[$name] = [$_SERVER[$name] ?? null, $_ENV[$name] ?? null, getenv($name)];
        }
        $this->writeEnv($name, $value, $value, $value ?? false);
    }

    private function writeEnv(string $name, $server, $env, $process): void
    {
        if ($server === null) {
            unset($_SERVER[$name]);
        } else {
            $_SERVER[$name] = $server;
        }
        if ($env === null) {
            unset($_ENV[$name]);
        } else {
            $_ENV[$name] = $env;
        }
        putenv($process === false ? $name : $name . '=' . $process);
    }

    private function createTables(): void
    {
        $schema = Schema::connection('mysql_trips');
        $schema->create('operators', function (Blueprint $t) {
            $t->integer('id')->primary();
            foreach (['operatorName', 'slug', 'location', 'streetAddress', 'cityAddress', 'stateAddress', 'zipAddress', 'coutryAddress',
                'phone', 'email', 'webSite', 'waiverLink', 'marinaAddress', 'marinaAddressAlt', 'hourOfOperation', 'tripPrice',
                'logoUrl', '_status'] as $c) {
                $t->string($c)->nullable();
            }
            $t->text('desc')->nullable();
            foreach (['onSiteFillAir', 'onSiteFillNitrox', 'onSiteFillTrimix', 'onSiteFillO2', 'tec', 'private'] as $c) {
                $t->tinyInteger($c)->nullable();
            }
        });
        $schema->create('operator_profiles', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('operator_id');
            foreach (['display_name', 'phone', 'email', 'website', 'marina_address', 'marina_address_alt', 'waiver_link', 'google_review_url'] as $c) {
                $t->string($c)->nullable();
            }
            $t->text('description')->nullable();
            $t->text('trip_prices')->nullable();
            foreach (['fill_air', 'fill_nitrox', 'fill_trimix', 'fill_o2'] as $c) {
                $t->tinyInteger($c)->nullable();
            }
            $t->boolean('google_review_ask')->default(false);
            $t->timestamps();
        });
        $schema->create('operator_locations', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('operator_id');
            foreach (['type', 'name', 'address_line1', 'address_line2', 'city', 'state', 'postal_code', 'country'] as $c) {
                $t->string($c)->nullable();
            }
            $t->text('hours')->nullable();
            $t->boolean('is_home_eligible')->default(false);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        $schema->create('boats', function (Blueprint $t) {
            $t->integer('id')->primary();
            foreach (['name', 'type', 'manufacturer', 'power', 'pic'] as $c) {
                $t->string($c)->nullable();
            }
            foreach (['capacity', 'tec_capacity', 'operatorId'] as $c) {
                $t->integer($c)->nullable();
            }
            foreach (['length', 'beam', 'speed'] as $c) {
                $t->float($c)->nullable();
            }
        });
        $schema->create('operator_boat_overrides', function (Blueprint $t) {
            $t->id();
            $t->integer('boat_id');
            foreach (['name', 'type', 'manufacturer', 'power'] as $c) {
                $t->string($c)->nullable();
            }
            foreach (['capacity', 'tec_capacity'] as $c) {
                $t->integer($c)->nullable();
            }
            foreach (['length', 'beam', 'speed'] as $c) {
                $t->float($c)->nullable();
            }
            $t->timestamps();
        });
        $schema->create('trips', function (Blueprint $t) {
            $t->increments('id');
            $t->date('date')->nullable();
            $t->integer('operatorId')->nullable();
            $t->integer('tripPrice')->nullable();
            foreach (['tags', 'tripName', 'boatId', 'boatName', 'departureTime', 'checkInTime', 'tripType', 'linkToBook',
                'tripFreeSpots', 'siteId', 'siteIdStatus'] as $c) {
                $t->string($c)->nullable();
            }
        });
        $schema->create('sites', function (Blueprint $t) {
            $t->increments('id');
            foreach (['name', 'aka', 'slug', 'type', 'tag', 'gpsLat', 'gpsLon', 'location', 'access', 'wreckData', 'visitingOperators',
                'dModel', 'historicImg', '_token'] as $c) {
                $t->string($c)->nullable();
            }
            foreach (['desc', 'route', 'typicalConditions', 'history'] as $c) {
                $t->text($c)->nullable();
            }
            foreach (['level', 'maxDepth', 'avgDepth', 'votes', 'heroPhotoId'] as $c) {
                $t->integer($c)->nullable();
            }
            $t->float('rate')->nullable();
            $t->tinyInteger('_hidden')->nullable()->default(0);
            $t->timestamps();
        });
        $schema->create('photos', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('siteId')->nullable();
            foreach (['file', 'desc', 'credit'] as $c) {
                $t->string($c)->nullable();
            }
            $t->timestamps();
        });
        $schema->create('referral_codes', function (Blueprint $t) {
            $t->id();
            $t->string('code', 12);
            $t->unsignedInteger('operator_id');
            $t->string('placement', 40)->nullable();
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        $schema->create('weatherlocations', function (Blueprint $t) {
            $t->increments('id');
            $t->string('location')->nullable();
            $t->string('short')->nullable();
        });
    }

    private function seedRows(): void
    {
        $delta = fn (string $text) => json_encode(['ops' => [['insert' => $text], ['insert' => ['image' => 'x.png']], ['insert' => "\n"]]]);

        $this->db()->table('operators')->insert([
            ['id' => 7, 'operatorName' => 'Blue Heron Divers', 'slug' => 'blue-heron-divers', 'location' => 'DEB',
                'streetAddress' => '455 S Federal Hwy', 'cityAddress' => 'Deerfield Beach', 'stateAddress' => 'FL', 'zipAddress' => '33441',
                'coutryAddress' => 'USA', 'phone' => '555-0100', 'email' => '', 'webSite' => 'https://scraped.example',
                'hourOfOperation' => '[{"day":"Mon","hours":"8-17"}]',
                'tripPrice' => '[{"type":"Recreational - 2 Tank","price":"85"},{"type":"Technical","price":120},{"type":"","price":"50"},{"type":"Call us","price":"ask"}]',
                'logoUrl' => '/img/operators/bh.png', 'desc' => '<p>Family run since 1999.</p>  Two boats &amp; a full shop.',
                'onSiteFillAir' => 1, 'tec' => 1, '_status' => 'internal-scrape-state'],
            ['id' => 8, 'operatorName' => 'Other Shop 100%', 'slug' => 'other-shop', 'location' => null,
                'streetAddress' => '  ', 'cityAddress' => 'Miami', 'stateAddress' => 'FL', 'zipAddress' => null,
                'coutryAddress' => null, 'phone' => null, 'email' => null, 'webSite' => null, 'hourOfOperation' => null, 'tripPrice' => 'not json',
                'logoUrl' => null, 'desc' => null, 'onSiteFillAir' => null, 'tec' => 0, '_status' => null],
        ]);
        $this->db()->table('boats')->insert([
            ['id' => 1, 'name' => 'Pelican', 'type' => 'Dive Special', 'capacity' => 20, 'tec_capacity' => 10, 'operatorId' => 7,
                'manufacturer' => 'Newton', 'length' => 46.0, 'beam' => 15.6, 'pic' => '/img/illustrations/boats/1.jpeg'],
            ['id' => 2, 'name' => 'Someone Elses Boat', 'type' => 'Dive boat', 'capacity' => 6, 'tec_capacity' => null, 'operatorId' => 8,
                'manufacturer' => null, 'length' => null, 'beam' => null, 'pic' => null],
            ['id' => 3, 'name' => 'Heron Two', 'type' => null, 'capacity' => null, 'tec_capacity' => null, 'operatorId' => 7,
                'manufacturer' => '', 'length' => null, 'beam' => null, 'pic' => ''],
        ]);
        $this->db()->table('weatherlocations')->insert(['location' => 'pompano beach', 'short' => 'POM']);

        $blank = ['aka' => null, 'slug' => null, 'type' => null, 'tag' => null, 'gpsLat' => null, 'gpsLon' => null, 'location' => null,
            'access' => null, 'wreckData' => null, 'visitingOperators' => null, 'dModel' => null, '_token' => null, 'desc' => null,
            'route' => null, 'typicalConditions' => null, 'history' => null, 'level' => null, 'maxDepth' => null, 'avgDepth' => null,
            'votes' => null, 'rate' => null, 'heroPhotoId' => null, '_hidden' => 0];
        $this->db()->table('sites')->insert([
            ['id' => 1, 'name' => 'Captain Dan Wreck', 'aka' => 'The Dan', 'slug' => 'captain-dan', 'type' => 'wreck', 'tag' => 'W123',
                'gpsLat' => "26° 13.136' N", 'gpsLon' => "80° 03.967' W", 'location' => 'POM', 'access' => 'Hot Drop',
                'wreckData' => '{"type":"Tender","length":"175","beam":30,"sunkDate":"2004"}', 'visitingOperators' => '7,8',
                'dModel' => 'https://third-party.example/model.glb', '_token' => 'internal-site-token',
                'desc' => $delta("A 175 foot tender sunk as a reef.\n\n" . str_repeat('Lots of life on the deck. ', 40)),
                'route' => $delta('Drop on the bow and work aft.'),
                'typicalConditions' => $delta('Mild current, 50 ft of visibility on a good day.'),
                'history' => $delta('Built in 1939. Sunk in 2004.'),
                'level' => 1, 'maxDepth' => 110, 'avgDepth' => 90, 'votes' => 2, 'rate' => 4.5] + $blank,
            ['id' => 2, 'name' => 'Secret Wreck', 'aka' => 'Hush Hush', 'slug' => 'secret', 'type' => 'wreck', 'maxDepth' => 60, 'avgDepth' => 50,
                '_hidden' => 1, 'level' => 9] + $blank,
            ['id' => 3, 'name' => 'Dania Ledge', 'slug' => 'dania-ledge', 'type' => 'reef', 'location' => 'FLL', 'level' => 0, 'maxDepth' => 60,
                'wreckData' => '{"type":null,"length":null,"beam":null,"sunkDate":null}', 'rate' => 5, 'votes' => 0,
                'desc' => 'A long ledge with plenty of lobster.  Depth < 60 ft all the way.'] + $blank,
            ['id' => 4, 'name' => 'Another Reef', 'aka' => '', '_hidden' => null, 'level' => 9, 'desc' => '{"ops":[]}'] + $blank,
        ]);
    }
}

/** A photo folder helper that writes down every question it puts to the disk. */
class CountingPhotoFolders extends TopsidePhotoFolders
{
    /** @var array<int, string> files asked about one by one */
    public array $asked = [];

    /** @var array<int, string> folders read whole */
    public array $listedFolders = [];

    protected function isFile(string $path): bool
    {
        $this->asked[] = $path;
        return parent::isFile($path);
    }

    protected function namesIn(string $folder): array
    {
        $this->listedFolders[] = $folder;
        return parent::namesIn($folder);
    }
}
