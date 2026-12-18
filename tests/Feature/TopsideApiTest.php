<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The read-only Topside routes, run against an in-memory database that
 * stands in for the trips database. Nothing here touches MySQL.
 */
class TopsideApiTest extends TestCase
{
    private const TOKEN = 'test-topside-token';

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.mysql_trips' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('mysql_trips');
        config(['services.topside.token' => self::TOKEN]);

        $schema = Schema::connection('mysql_trips');
        $schema->create('operators', function (Blueprint $t) {
            $t->integer('id')->primary();
            foreach (['operatorName', 'slug', 'streetAddress', 'cityAddress', 'stateAddress', 'zipAddress', 'phone', 'email',
                'webSite', 'waiverLink', 'marinaAddress', 'marinaAddressAlt', 'hourOfOperation', 'logoUrl', '_status'] as $c) {
                $t->string($c)->nullable();
            }
            foreach (['onSiteFillAir', 'onSiteFillNitrox', 'onSiteFillTrimix', 'onSiteFillO2'] as $c) {
                $t->tinyInteger($c)->nullable();
            }
        });
        $schema->create('operator_profiles', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('operator_id');
            foreach (['display_name', 'phone', 'email', 'website', 'marina_address', 'marina_address_alt', 'waiver_link', 'trip_prices', 'google_review_url'] as $c) {
                $t->string($c)->nullable();
            }
            foreach (['fill_air', 'fill_nitrox', 'fill_trimix', 'fill_o2'] as $c) {
                $t->tinyInteger($c)->nullable();
            }
            $t->boolean('google_review_ask')->default(false);
            $t->timestamps();
        });
        $schema->create('boats', function (Blueprint $t) {
            $t->integer('id')->primary();
            $t->string('name')->nullable();
            $t->string('type')->nullable();
            $t->integer('capacity')->nullable();
            $t->integer('tec_capacity')->nullable();
            $t->integer('operatorId')->nullable();
            foreach (['manufacturer', 'power', 'pic'] as $c) {
                $t->string($c)->nullable();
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
            foreach (['tags', 'tripName', 'boatName', 'departureTime', 'checkInTime', 'tripType', 'linkToBook'] as $c) {
                $t->string($c)->nullable();
            }
        });
        $schema->create('sites', function (Blueprint $t) {
            $t->increments('id');
            foreach (['name', 'aka', 'slug', 'type', 'gpsLat', 'gpsLon', 'location'] as $c) {
                $t->string($c)->nullable();
            }
            $t->text('desc')->nullable();
            $t->integer('level')->nullable();
            $t->integer('maxDepth')->nullable();
            $t->integer('avgDepth')->nullable();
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

        $db = DB::connection('mysql_trips');
        $db->table('operators')->insert([
            ['id' => 7, 'operatorName' => 'Blue Heron Divers', 'slug' => 'blue-heron-divers', 'cityAddress' => 'Deerfield Beach', 'stateAddress' => 'FL',
                'phone' => '555-0100', 'webSite' => 'https://scraped.example', 'logoUrl' => '/img/operators/bh.png', 'onSiteFillAir' => 1, '_status' => 'internal-scrape-state'],
            ['id' => 8, 'operatorName' => 'Other Shop 100%', 'slug' => 'other-shop', 'cityAddress' => 'Miami', 'stateAddress' => 'FL',
                'phone' => null, 'webSite' => null, 'logoUrl' => null, 'onSiteFillAir' => null, '_status' => null],
        ]);
        $db->table('boats')->insert([
            ['id' => 1, 'name' => 'Pelican', 'type' => 'Dive boat', 'capacity' => 20, 'operatorId' => 7],
            ['id' => 2, 'name' => 'Someone Elses Boat', 'type' => 'Dive boat', 'capacity' => 6, 'operatorId' => 8],
        ]);
        $db->table('sites')->insert([
            ['name' => 'Captain Dan Wreck', 'aka' => 'The Dan', 'slug' => 'captain-dan', 'type' => 'wreck', 'maxDepth' => 110, 'avgDepth' => 90, '_hidden' => 0,
                'level' => 1, 'desc' => json_encode(['ops' => [['insert' => "A 175 foot tender sunk as a reef.\n\n" . str_repeat('Lots of life on the deck. ', 40)]]])],
            ['name' => 'Secret Wreck', 'aka' => null, 'slug' => 'secret', 'type' => 'wreck', 'maxDepth' => 60, 'avgDepth' => 50, '_hidden' => 1, 'level' => 9, 'desc' => null],
        ]);
    }

    private function asTopside(): self
    {
        return $this->withHeader('Authorization', 'Bearer ' . self::TOKEN);
    }

    public function test_routes_are_off_until_a_token_is_configured(): void
    {
        config(['services.topside.token' => null]);

        $this->asTopside()->getJson('/api/topside/operators?search=blue')->assertStatus(404);
    }

    public function test_a_missing_or_wrong_token_is_refused(): void
    {
        $this->getJson('/api/topside/operators?search=blue')->assertStatus(401);
        $this->withHeader('Authorization', 'Bearer wrong')->getJson('/api/topside/operators/7')->assertStatus(401);
        $this->withHeader('Authorization', 'Bearer wrong')->getJson('/api/topside/sites?search=dan')->assertStatus(401);
    }

    public function test_only_get_is_allowed(): void
    {
        $this->asTopside()->postJson('/api/topside/operators')->assertStatus(405);
        $this->asTopside()->deleteJson('/api/topside/operators/7')->assertStatus(405);
    }

    public function test_search_finds_a_shop_by_part_of_its_name(): void
    {
        $this->asTopside()->getJson('/api/topside/operators?search=heron')
            ->assertOk()
            ->assertJsonCount(1, 'operators')
            ->assertJsonPath('operators.0.id', 7)
            ->assertJsonPath('operators.0.city', 'Deerfield Beach');
    }

    public function test_search_needs_two_letters_and_treats_percent_as_a_plain_character(): void
    {
        $this->asTopside()->getJson('/api/topside/operators?search=b')->assertOk()->assertJsonCount(0, 'operators');
        // "%%" must not match every shop.
        $this->asTopside()->getJson('/api/topside/operators?search=%25%25')->assertOk()->assertJsonCount(0, 'operators');
        $this->asTopside()->getJson('/api/topside/operators?search=100%25')->assertOk()->assertJsonCount(1, 'operators');
    }

    public function test_shop_details_come_back_without_scrape_internals(): void
    {
        $response = $this->asTopside()->getJson('/api/topside/operators/7')->assertOk();

        $response->assertJsonPath('operator.name', 'Blue Heron Divers')
            ->assertJsonPath('operator.fills.air', true)
            ->assertJsonPath('operator.fills.nitrox', null)
            ->assertJsonPath('operator.home_shop_code', null);
        $this->assertStringNotContainsString('internal-scrape-state', $response->getContent());
        $this->assertStringEndsWith('/img/operators/bh.png', $response->json('operator.logo_url'));
    }

    public function test_what_the_shop_corrected_in_the_portal_wins(): void
    {
        DB::connection('mysql_trips')->table('operator_profiles')->insert([
            'operator_id' => 7, 'display_name' => 'Blue Heron Dive Co.', 'website' => 'https://blueheron.example', 'fill_air' => 0,
        ]);
        DB::connection('mysql_trips')->table('referral_codes')->insert([
            ['code' => 'OLDCODE1', 'operator_id' => 7, 'is_active' => false],
            ['code' => 'BLUE1234', 'operator_id' => 7, 'is_active' => true],
        ]);

        $this->asTopside()->getJson('/api/topside/operators/7')->assertOk()
            ->assertJsonPath('operator.name', 'Blue Heron Dive Co.')
            ->assertJsonPath('operator.website', 'https://blueheron.example')
            ->assertJsonPath('operator.phone', '555-0100')
            ->assertJsonPath('operator.fills.air', false)
            ->assertJsonPath('operator.home_shop_code', 'BLUE1234');

        // Reading must never write the overlay back to the scraped row.
        $this->assertSame('Blue Heron Divers', DB::connection('mysql_trips')->table('operators')->where('id', 7)->value('operatorName'));
    }

    public function test_an_unknown_shop_is_404_everywhere(): void
    {
        $this->asTopside()->getJson('/api/topside/operators/999')->assertStatus(404);
        $this->asTopside()->getJson('/api/topside/operators/999/boats')->assertStatus(404);
        $this->asTopside()->getJson('/api/topside/operators/999/trip-patterns')->assertStatus(404);
    }

    public function test_boats_are_only_that_shops_and_carry_its_corrections(): void
    {
        DB::connection('mysql_trips')->table('operator_boat_overrides')->insert(['boat_id' => 1, 'capacity' => 12]);

        $this->asTopside()->getJson('/api/topside/operators/7/boats')->assertOk()
            ->assertJsonCount(1, 'boats')
            ->assertJsonPath('boats.0.name', 'Pelican')
            ->assertJsonPath('boats.0.capacity', 12);
    }

    public function test_trip_patterns_group_this_shops_trips_inside_the_window(): void
    {
        $db = DB::connection('mysql_trips');
        $row = fn (string $date, int $op = 7, string $name = 'Morning Reef') => [
            'date' => $date, 'operatorId' => $op, 'tripName' => $name, 'boatName' => 'Pelican',
            'departureTime' => '08:00', 'checkInTime' => '07:30', 'tripPrice' => 95, 'tripType' => 'reef', 'tags' => 'reef',
        ];
        $db->table('trips')->insert([
            $row(now()->addDays(1)->toDateString()),
            $row(now()->addDays(2)->toDateString()),
            $row(now()->subDays(3)->toDateString()),
            $row(now()->addDays(400)->toDateString()),          // outside the window
            $row(now()->addDays(1)->toDateString(), 8, 'Theirs'), // another shop
        ]);

        $this->asTopside()->getJson('/api/topside/operators/7/trip-patterns?days=60')->assertOk()
            ->assertJsonPath('trips_read', 3)
            ->assertJsonCount(1, 'patterns')
            ->assertJsonPath('patterns.0.trip_name', 'Morning Reef')
            ->assertJsonPath('patterns.0.occurrences', 3)
            ->assertJsonPath('patterns.0.price', 95);
    }

    public function test_the_days_window_is_kept_within_limits(): void
    {
        $this->asTopside()->getJson('/api/topside/operators/7/trip-patterns?days=100000')->assertOk()
            ->assertJsonPath('to', now()->addDays(180)->toDateString());
        $this->asTopside()->getJson('/api/topside/operators/7/trip-patterns?days=-5')->assertOk()
            ->assertJsonPath('to', now()->addDays(7)->toDateString());
    }

    public function test_sites_search_by_name_or_other_name_and_never_show_hidden_ones(): void
    {
        $this->asTopside()->getJson('/api/topside/sites?search=the dan')->assertOk()
            ->assertJsonCount(1, 'sites')
            ->assertJsonPath('sites.0.name', 'Captain Dan Wreck')
            ->assertJsonPath('sites.0.max_depth_ft', 110);

        $this->asTopside()->getJson('/api/topside/sites?search=wreck')->assertOk()->assertJsonCount(1, 'sites');
        $this->asTopside()->getJson('/api/topside/sites?search=w')->assertOk()->assertJsonCount(0, 'sites');
    }

    public function test_site_photos_come_with_their_credit_and_only_for_their_own_site(): void
    {
        $db = DB::connection('mysql_trips');
        $danId = $db->table('sites')->where('slug', 'captain-dan')->value('id');
        $rows = [];
        foreach (range(1, 6) as $n) {
            $rows[] = ['siteId' => $danId, 'file' => "dan-$n.jpg", 'desc' => null, 'credit' => $n === 1 ? 'Jane Diver' : null];
        }
        $rows[] = ['siteId' => 9999, 'file' => 'elsewhere.jpg', 'desc' => null, 'credit' => 'Someone Else'];
        $db->table('photos')->insert($rows);

        $response = $this->asTopside()->getJson('/api/topside/sites?search=captain')->assertOk()
            ->assertJsonCount(4, 'sites.0.photos')
            ->assertJsonPath('sites.0.photos.0.credit', 'Jane Diver')
            ->assertJsonPath('sites.0.photos.1.credit', null);

        $this->assertStringContainsString('dan-1', $response->json('sites.0.photos.0.url'));
        $this->assertStringNotContainsString('elsewhere', $response->getContent());
    }

    public function test_a_site_carries_its_level_and_a_short_plain_description(): void
    {
        $site = $this->asTopside()->getJson('/api/topside/sites?search=captain')->assertOk()
            ->assertJsonPath('sites.0.level', 1)
            ->assertJsonPath('sites.0.level_name', 'Advanced Open Water')
            ->json('sites.0');

        $this->assertStringStartsWith('A 175 foot tender sunk as a reef. Lots of life', $site['description']);
        $this->assertLessThanOrEqual(403, mb_strlen($site['description']));
        $this->assertStringEndsWith('...', $site['description']);
        $this->assertStringNotContainsString('ops', $site['description']);
    }
}
