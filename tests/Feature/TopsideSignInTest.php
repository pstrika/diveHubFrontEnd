<?php

namespace Tests\Feature;

use App\Listeners\RecordSignInTime;
use App\Models\TopsideDiverRef;
use App\Models\TopsideShare;
use App\Models\TopsideSignInCode;
use App\Models\User;
use App\Support\TopsideSignature;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * "Sign in with Divers Hub" on Topside booking pages, the Divers Hub side
 * (docs/app-api/TOPSIDE-SIGNIN.md). Runs against in-memory databases that
 * stand in for the users database and the listings database, with this
 * feature's real migration. Nothing here touches MySQL.
 */
class TopsideSignInTest extends TestCase
{
    private const SECRET = 'test-signing-secret-0123456789-abcdefghij';
    private const RETURN_URL = 'https://topside.test/divershub/return';
    private const OPERATOR = '3f2b8c1e-7d4a-4e9b-a1c2-0d5e6f708192';
    private const OTHER_OPERATOR = '9a8b7c6d-5e4f-4a3b-8c2d-1e0f9a8b7c6d';

    private User $maria;
    private User $outsider;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.mysql' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]);
        config(['database.connections.mysql_trips' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('mysql');
        DB::purge('mysql_trips');
        config([
            'services.topside_signin.secret' => self::SECRET,
            'services.topside_signin.client' => 'topside-test',
            'services.topside_signin.return_url' => self::RETURN_URL,
            'services.topside_signin.allowed_user_ids' => '1, 2',
            'services.topside.token' => 'read-token',
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-19 15:00:00'));

        $this->createTables();
        $this->maria = $this->makeUser(1, 'Maria Lopez', 'maria@example.com', [
            'phone' => '5551234567', 'phone_verified_at' => '2026-11-01 10:00:00',
            'email_verified_at' => '2026-10-01 10:00:00', 'certLevel' => 1,
        ]);
        $this->makeUser(2, 'Sam Diver', 'sam@example.com');
        $this->outsider = $this->makeUser(3, 'Not Listed', 'nobody@example.com', ['phone' => '5559999999']);
        $this->makeUser(5, 'Guest', 'guest@example.com', ['role_id' => 4]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ------------------------------------------------------------------
    // Off unless every setting is usable

    public function test_everything_is_off_until_the_settings_are_set(): void
    {
        $cases = [
            ['services.topside_signin.secret' => null],
            ['services.topside_signin.secret' => 'too-short'],
            ['services.topside_signin.client' => 'topside-staging'],
            ['services.topside_signin.client' => null],
            ['services.topside_signin.return_url' => null],
            ['services.topside_signin.return_url' => 'http://topside.test/divershub/return'],
            ['services.topside_signin.return_url' => 'https://topside.test/divershub/return?x=1'],
            ['services.topside_signin.allowed_user_ids' => null], // test client without its list
        ];
        foreach ($cases as $settings) {
            Carbon::setTestNow(now()->addMinutes(2)); // past the request limit of the case before
            $this->refreshApplicationWithSettings($settings);
            $this->signedIn($this->maria)->get($this->authorizeUrl())->assertNotFound();
            $this->signedIn($this->maria)->post('/topside/authorize', ['state' => 'x'])->assertNotFound();
            $this->postJson('/api/topside-signin/exchange', [])->assertNotFound()->assertExactJson(['error' => 'not_found']);
        }
    }

    public function test_production_client_works_without_an_allow_list_and_http_is_allowed_for_this_computer_only(): void
    {
        config(['services.topside_signin.client' => 'topside', 'services.topside_signin.allowed_user_ids' => null]);
        $this->signedIn($this->outsider)->get($this->authorizeUrl(['client' => 'topside']))->assertOk();

        config(['services.topside_signin.return_url' => 'http://localhost:5000/divershub/return']);
        $this->signedIn($this->outsider)
            ->get($this->authorizeUrl(['client' => 'topside', 'return' => 'http://localhost:5000/divershub/return']))
            ->assertOk();
    }

    public function test_an_allow_list_with_nothing_usable_allows_nobody(): void
    {
        config(['services.topside_signin.allowed_user_ids' => 'maria, ;']);
        $state = $this->state();
        $this->signedIn($this->maria)->get($this->authorizeUrl(['state' => $state]))
            ->assertRedirect(self::RETURN_URL . '?error=unavailable&state=' . $state);
    }

    public function test_ping_names_the_client_only_while_sign_in_is_on(): void
    {
        $this->withHeader('Authorization', 'Bearer read-token')->getJson('/api/topside/ping')
            ->assertOk()->assertJsonPath('signin_client', 'topside-test');

        config(['services.topside_signin.secret' => null]);
        $this->withHeader('Authorization', 'Bearer read-token')->getJson('/api/topside/ping')
            ->assertOk()->assertJsonPath('signin_client', null);
    }

    // ------------------------------------------------------------------
    // The signed address

    public function test_a_bad_altered_or_unsigned_address_is_refused_and_nothing_is_held(): void
    {
        $good = $this->params();
        $bad = [
            'wrong signature' => array_merge($good, ['sig' => str_repeat('a', 64)]),
            'altered after signing' => array_merge($good, ['operator_name' => 'Somebody Else']),
            'missing parameter' => array_diff_key($good, ['hub_operator' => 1]),
        ];
        foreach ($bad as $why => $params) {
            $this->signedIn($this->maria)->get('/topside/authorize?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986))
                ->assertStatus(400)->assertSee('This link from the booking page did not work.');
        }
        // An extra parameter, even one signed with the rest.
        $this->signedIn($this->maria)->get($this->authorizeUrl(['extra' => '1']))->assertStatus(400);
        // A repeated name.
        $this->signedIn($this->maria)->get($this->authorizeUrl() . '&state=' . $this->state())->assertStatus(400);
        // Malformed values, signed correctly.
        foreach ([['v' => '2'], ['operator' => 'not-a-guid'], ['operator' => strtoupper(self::OPERATOR)], ['hub_operator' => 'abc'],
                  ['challenge' => 'short'], ['state' => 'short'], ['operator_name' => '   '], ['operator_name' => "Line\nbreak"],
                  ['operator_name' => str_repeat('x', 121)]] as $over) {
            $this->signedIn($this->maria)->get($this->authorizeUrl($over))->assertStatus(400);
        }
        $this->assertSame(0, TopsideSignInCode::count());
    }

    public function test_the_signature_does_not_depend_on_how_the_address_is_encoded(): void
    {
        // Spaces as + (form encoding) instead of %20, and names in another order.
        $p = $this->params(['operator_name' => "Dixie Divers & Co's"]);
        $query = [];
        foreach (array_reverse($p, true) as $k => $v) {
            $query[] = $k . '=' . urlencode($v);
        }
        $this->signedIn($this->maria)->get('/topside/authorize?' . implode('&', $query))
            ->assertOk()->assertSee('Dixie Divers &amp; Co&#039;s', false);
    }

    public function test_the_signed_text_is_the_documented_one(): void
    {
        $text = TopsideSignature::canonical(['state' => 'a b', 'v' => '1', 'operator_name' => 'Ann~é', 'sig' => 'ignored', 'hub_operator' => '']);
        $this->assertSame("v1\nhub_operator=&operator_name=Ann~%C3%A9&state=a%20b&v=1", $text);
    }

    public function test_an_address_older_than_ten_minutes_is_refused_on_the_first_visit(): void
    {
        $this->signedIn($this->maria)->get($this->authorizeUrl(['ts' => (string) (now()->getTimestamp() - 601)]))->assertStatus(400);
        $this->signedIn($this->maria)->get($this->authorizeUrl(['ts' => (string) (now()->getTimestamp() + 121)]))->assertStatus(400);
        $this->signedIn($this->maria)->get($this->authorizeUrl(['ts' => (string) (now()->getTimestamp() - 599)]))->assertOk();
    }

    public function test_a_client_other_than_this_servers_own_is_refused(): void
    {
        // Signed correctly, but for production while this is the slot.
        $this->signedIn($this->maria)->get($this->authorizeUrl(['client' => 'topside']))->assertStatus(400);
    }

    public function test_a_return_address_other_than_the_configured_one_is_refused(): void
    {
        foreach (['https://evil.test/divershub/return', self::RETURN_URL . '/', 'https://topside.test/divershub/return?next=x'] as $return) {
            $this->signedIn($this->maria)->get($this->authorizeUrl(['return' => $return]))->assertStatus(400);
        }
    }

    // ------------------------------------------------------------------
    // Who may see the screen

    public function test_a_signed_out_visitor_is_sent_to_sign_in_and_comes_back_after_the_ten_minutes(): void
    {
        $url = $this->authorizeUrl();
        $this->get($url)->assertRedirect(route('login'));
        $this->assertSameQuery($url, session('url.intended'));

        // Signing up and walking through the welcome steps took 25 minutes.
        Carbon::setTestNow(now()->addMinutes(25));
        $this->actingAs($this->maria)->withSession(array_merge(session()->all(), [RecordSignInTime::SESSION_KEY => now()->getTimestamp()]))
            ->get(session('url.intended'))->assertOk()->assertSee('Share your details with Dixie Divers');
    }

    public function test_the_shared_guest_account_never_sees_the_screen(): void
    {
        $guest = User::find(5);
        $this->signedIn($guest)->get($this->authorizeUrl())->assertRedirect(route('login'));
    }

    public function test_a_sign_in_older_than_thirty_minutes_or_never_recorded_must_be_repeated(): void
    {
        $url = $this->authorizeUrl();
        $this->actingAs($this->maria)->withSession([RecordSignInTime::SESSION_KEY => now()->getTimestamp() - 1801])
            ->get($url)->assertRedirect(route('login'))->assertSessionHas('status');
        $this->assertSameQuery($url, session('url.intended'));

        $this->actingAs($this->maria)->withSession([])->get($this->authorizeUrl())->assertRedirect(route('login'));

        // Share is checked again: the screen was left open past the limit.
        $state = $this->state();
        $this->signedIn($this->maria)->get($this->authorizeUrl(['state' => $state]))->assertOk();
        Carbon::setTestNow(now()->addMinutes(31));
        $this->post('/topside/authorize', ['state' => $state, 'choice' => 'share'])->assertRedirect(route('login'));
        $this->assertSame(0, TopsideSignInCode::count());
    }

    public function test_a_real_sign_in_records_its_time_and_a_keep_me_signed_in_cookie_does_not(): void
    {
        $this->app['session']->setId(str_repeat('a', 40));
        $this->app['session']->start();
        Auth::login($this->maria);
        $this->assertSame(now()->getTimestamp(), $this->app['session']->get(RecordSignInTime::SESSION_KEY));

        // Brought back by the remember cookie: the time is dropped.
        $this->maria->forceFill(['remember_token' => 'remember-me-token'])->save();
        $guard = Auth::guard('web');
        $recaller = $this->maria->id . '|remember-me-token|' . $this->maria->getAuthPassword();
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->withSession([RecordSignInTime::SESSION_KEY => now()->getTimestamp()])
            ->withCookie($guard->getRecallerName(), $recaller)
            ->get($this->authorizeUrl())
            ->assertRedirect(route('login'));
        $this->assertNull(session(RecordSignInTime::SESSION_KEY));
    }

    public function test_someone_off_the_allow_list_is_sent_back_with_unavailable(): void
    {
        $state = $this->state();
        $this->signedIn($this->outsider)->get($this->authorizeUrl(['state' => $state]))
            ->assertRedirect(self::RETURN_URL . '?error=unavailable&state=' . $state);
        $this->assertSame(0, TopsideDiverRef::count());
    }

    public function test_not_you_signs_out_and_keeps_the_booking_request_for_the_next_person(): void
    {
        $state = $this->state();
        $this->signedIn($this->maria)->get($this->authorizeUrl(['state' => $state]))->assertOk()->assertSee('Not you?');

        Carbon::setTestNow(now()->addMinutes(20)); // past the ten minutes
        $this->post('/topside/authorize/switch', ['state' => $state])->assertRedirect(route('login'));
        $this->assertGuest();
        $intended = session('url.intended');
        $this->assertStringContainsString('state=' . $state, $intended);

        $this->actingAs(User::find(2))->withSession(array_merge(session()->all(), [RecordSignInTime::SESSION_KEY => now()->getTimestamp()]))
            ->get($intended)->assertOk()->assertSee('Signed in as Sam Diver');
    }

    // ------------------------------------------------------------------
    // The screen

    public function test_the_screen_shows_what_will_be_shared_and_cannot_be_framed(): void
    {
        $this->signedIn($this->maria)->get($this->authorizeUrl())
            ->assertOk()
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'")
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('TEST: shares go to the Topside test site')
            ->assertSee('Signed in as Maria Lopez.')
            ->assertSee('Share your details with Dixie Divers (not a Divers Hub listed operator) for this booking?')
            ->assertSee('maria@example.com')
            ->assertSee('5551234567')
            ->assertDontSee('checked by Divers Hub')
            ->assertSee('Advanced Open Water')
            ->assertSee('Share and continue')
            ->assertSee("No thanks, I'll type it", false)
            ->assertDontSee('Last time you also shared');

        // Only name and email are ticked to start with.
        $html = $this->signedIn($this->maria)->get($this->authorizeUrl())->getContent();
        $this->assertSame(1, preg_match_all('/\schecked[\s>]/', $html));
        $this->assertSame(1, substr_count($html, 'checked disabled'));
    }

    public function test_the_production_screen_has_no_test_band_and_a_bare_profile_offers_only_name_and_email(): void
    {
        config(['services.topside_signin.client' => 'topside', 'services.topside_signin.allowed_user_ids' => null]);
        $sam = User::find(2);
        $this->signedIn($sam)->get($this->authorizeUrl(['client' => 'topside']))
            ->assertOk()->assertDontSee('TEST:')->assertDontSee('name="share[]"', false);
    }

    public function test_divers_hub_shows_its_own_name_for_a_listed_operator(): void
    {
        DB::connection('mysql_trips')->table('operators')->insert(['id' => 42, 'operatorName' => 'Dixie Divers Deerfield']);
        $this->signedIn($this->maria)->get($this->authorizeUrl(['hub_operator' => '42', 'operator_name' => 'Totally Real Divers']))
            ->assertOk()->assertSee('Share your details with Dixie Divers Deerfield for this booking?')
            ->assertDontSee('Totally Real Divers')->assertDontSee('not a Divers Hub listed operator');

        DB::connection('mysql_trips')->table('operator_profiles')->insert(['operator_id' => 42, 'display_name' => 'Dixie Divers']);
        $this->signedIn($this->maria)->get($this->authorizeUrl(['hub_operator' => '42']))
            ->assertOk()->assertSee('Share your details with Dixie Divers for this booking?');

        // A listing number that does not exist shows the sent name, marked.
        $this->signedIn($this->maria)->get($this->authorizeUrl(['hub_operator' => '999', 'operator_name' => 'Totally Real Divers']))
            ->assertOk()->assertSee('Totally Real Divers (not a Divers Hub listed operator)');
    }

    public function test_last_time_shows_what_else_was_shared_but_does_not_tick_it(): void
    {
        $this->shareAndExchange($this->maria, ['phone', 'level']);
        $html = $this->signedIn($this->maria)->get($this->authorizeUrl())->assertOk()
            ->assertSee('Last time you also shared: phone, dive level.')->getContent();
        $this->assertSame(1, preg_match_all('/\schecked[\s>]/', $html), 'only name and email are ticked');
    }

    // ------------------------------------------------------------------
    // Share and No thanks

    public function test_no_thanks_goes_back_and_writes_nothing(): void
    {
        $state = $this->state();
        $this->signedIn($this->maria)->get($this->authorizeUrl(['state' => $state]))->assertOk();
        $this->post('/topside/authorize', ['state' => $state, 'choice' => 'decline'])
            ->assertRedirect(self::RETURN_URL . '?error=declined&state=' . $state);

        $this->assertSame(0, TopsideSignInCode::count());
        $this->assertSame(0, TopsideDiverRef::count());
        $this->assertSame(0, TopsideShare::count());
        // The request is used up: pressing again does nothing.
        $this->post('/topside/authorize', ['state' => $state, 'choice' => 'share'])->assertStatus(400);
    }

    public function test_share_sends_a_one_time_code_and_writes_no_history_yet(): void
    {
        $state = $this->state();
        $this->signedIn($this->maria)->get($this->authorizeUrl(['state' => $state]))->assertOk();
        $response = $this->post('/topside/authorize', ['state' => $state, 'choice' => 'share', 'share' => ['phone']]);

        $location = $response->headers->get('Location');
        $this->assertMatchesRegularExpression('#^' . preg_quote(self::RETURN_URL, '#') . '\?code=[A-Za-z0-9_-]{43}&state=' . $state . '$#', $location);
        $this->assertSame("frame-ancestors 'none'", $response->headers->get('Content-Security-Policy'));

        $row = TopsideSignInCode::first();
        parse_str(parse_url($location, PHP_URL_QUERY), $q);
        $this->assertSame(hash('sha256', $q['code']), $row->code_hash, 'only the hash is kept');
        $this->assertSame('topside-test', $row->client);
        $this->assertSame(['name', 'email', 'phone'], $row->fields);
        $this->assertSame(0, TopsideShare::count(), 'history is written when Topside collects the code');
        $this->assertSame(['name', 'email', 'phone'], TopsideDiverRef::first()->last_fields);
    }

    public function test_only_what_the_screen_offered_can_be_ticked(): void
    {
        $sam = User::find(2); // no phone, no level
        $state = $this->state();
        $this->signedIn($sam)->get($this->authorizeUrl(['state' => $state]))->assertOk();
        $this->post('/topside/authorize', ['state' => $state, 'choice' => 'share', 'share' => ['phone', 'level', 'date_of_birth', 'password']]);
        $this->assertSame(['name', 'email'], TopsideSignInCode::first()->fields);
    }

    // ------------------------------------------------------------------
    // The exchange

    public function test_the_exchange_answers_only_what_was_ticked_with_a_per_operator_id(): void
    {
        [$code, $verifier] = $this->share($this->maria, ['phone']);
        $answer = $this->exchange($code, $verifier)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();

        $this->assertSame([
            'v' => 1,
            'diver_ref' => TopsideDiverRef::first()->ref,
            'operator' => self::OPERATOR,
            'name' => 'Maria Lopez',
            'email' => 'maria@example.com',
            'email_confirmed' => false, // not passed on until design step A (finding H1)
            'phone' => '5551234567',
            'shared' => ['name', 'email', 'phone'],
        ], $answer);
        $this->assertArrayNotHasKey('level', $answer, 'no level unless ticked');
        $this->assertMatchesRegularExpression('/^[a-z0-9]{32}$/', $answer['diver_ref']);
        $this->assertNotSame((string) $this->maria->id, $answer['diver_ref']);
    }

    public function test_the_level_is_sent_only_when_ticked_and_confirmations_are_false_when_unknown(): void
    {
        $this->maria->forceFill(['email_verified_at' => null, 'phone_verified_at' => null])->save();
        [$code, $verifier] = $this->share($this->maria, ['level']);
        $answer = $this->exchange($code, $verifier)->assertOk()->json();
        $this->assertSame(['value' => 1, 'code' => 'AOW', 'name' => 'Advanced Open Water'], $answer['level']);
        $this->assertFalse($answer['email_confirmed']);
        $this->assertArrayNotHasKey('phone', $answer);
        $this->assertArrayNotHasKey('phone_checked', $answer);
        $this->assertSame(['name', 'email', 'level'], $answer['shared']);

        [$code, $verifier] = $this->share($this->maria, ['phone']);
        $this->assertArrayNotHasKey('phone_checked', $this->exchange($code, $verifier)->json());
    }

    /**
     * Review finding H1. The profile page changes the email and phone without clearing
     * email_verified_at or phone_verified_at (design step A is not built), so neither stamp
     * says anything about the address or number on the account now. Until step A ships the
     * exchange always says email_confirmed false, never sends phone_checked, and the screen
     * never calls a phone checked.
     */
    public function test_confirmations_are_never_passed_on_while_the_profile_can_change_them_unchecked(): void
    {
        $this->signedIn($this->maria)->post('/user-profile', [
            'name' => 'Maria Lopez', 'email' => 'victim@example.com', 'phone' => '5550000000', 'location' => 'Key Largo',
        ]);
        $this->maria->refresh();
        $this->assertSame('victim@example.com', $this->maria->email);
        $this->assertNotNull($this->maria->email_verified_at, 'the profile page still keeps the old stamp');

        $this->signedIn($this->maria)->get($this->authorizeUrl())
            ->assertOk()->assertSee('5550000000')->assertDontSee('checked by Divers Hub');

        $answer = $this->shareAndExchange($this->maria, ['phone']);
        $this->assertSame('victim@example.com', $answer['email']);
        $this->assertFalse($answer['email_confirmed']);
        $this->assertSame('5550000000', $answer['phone']);
        $this->assertArrayNotHasKey('phone_checked', $answer);
    }

    public function test_the_history_row_is_written_by_the_exchange(): void
    {
        [$code, $verifier] = $this->share($this->maria, ['phone']);
        $this->assertSame(0, TopsideShare::count());
        $this->exchange($code, $verifier)->assertOk();

        $row = TopsideShare::sole();
        $this->assertSame(1, (int) $row->user_id);
        $this->assertSame('topside-test', $row->client);
        $this->assertSame(self::OPERATOR, $row->operator_ref);
        $this->assertSame('Dixie Divers', $row->operator_name);
        $this->assertSame(['name', 'email', 'phone'], $row->fields);
    }

    public function test_a_code_works_once(): void
    {
        [$code, $verifier] = $this->share($this->maria, []);
        $this->exchange($code, $verifier)->assertOk();
        $this->exchange($code, $verifier)->assertStatus(400)->assertExactJson(['error' => 'invalid_code']);
        $this->assertSame(1, TopsideShare::count());
    }

    public function test_the_code_is_used_up_by_one_update_so_two_calls_at_once_cannot_both_win(): void
    {
        [$code] = $this->share($this->maria, []);
        $statements = [];
        DB::listen(function ($q) use (&$statements) {
            if (stripos($q->sql, 'topside_signin_codes') !== false) {
                $statements[] = strtolower($q->sql);
            }
        });
        $this->assertNotNull(TopsideSignInCode::claim($code, 'topside-test'));
        $this->assertNull(TopsideSignInCode::claim($code, 'topside-test'));

        $update = $statements[0];
        $this->assertStringStartsWith('update', $update);
        foreach (['"used_at" is null', '"expires_at" >', '"client" =', '"code_hash" ='] as $part) {
            $this->assertStringContainsString($part, $update);
        }
    }

    public function test_unknown_used_expired_and_other_clients_codes_get_one_answer(): void
    {
        [$expired, $v1] = $this->share($this->maria, []);
        [$production, $v2] = $this->share($this->maria, []);
        TopsideSignInCode::where('code_hash', hash('sha256', $production))->update(['client' => 'topside']);
        Carbon::setTestNow(now()->addSeconds(61));

        foreach ([[$expired, $v1], [$production, $v2], [TopsideSignInCode::base64url(random_bytes(32)), $v1]] as [$code, $verifier]) {
            $this->exchange($code, $verifier)->assertStatus(400)->assertExactJson(['error' => 'invalid_code']);
        }
    }

    public function test_a_wrong_verifier_or_operator_burns_the_code(): void
    {
        [$code, $verifier] = $this->share($this->maria, []);
        $this->exchange($code, str_repeat('x', 43))->assertStatus(400)->assertExactJson(['error' => 'invalid_code']);
        $this->exchange($code, $verifier)->assertStatus(400);

        [$code, $verifier] = $this->share($this->maria, []);
        $this->exchange($code, $verifier, self::OTHER_OPERATOR)->assertStatus(400)->assertExactJson(['error' => 'invalid_code']);
        $this->exchange($code, $verifier)->assertStatus(400);
        $this->assertSame(0, TopsideShare::count());
    }

    public function test_someone_taken_off_the_allow_list_after_sharing_gets_nothing(): void
    {
        [$code, $verifier] = $this->share($this->maria, []);
        config(['services.topside_signin.allowed_user_ids' => '2']);
        $this->exchange($code, $verifier)->assertStatus(400)->assertExactJson(['error' => 'invalid_code']);
    }

    public function test_an_unsigned_badly_signed_or_stale_exchange_is_refused(): void
    {
        [$code, $verifier] = $this->share($this->maria, []);
        $body = json_encode(['code' => $code, 'verifier' => $verifier, 'operator' => self::OPERATOR, 'ts' => now()->getTimestamp()]);

        $this->postRaw($body, null)->assertStatus(401)->assertExactJson(['error' => 'unauthorized']);
        $this->postRaw($body, str_repeat('0', 64))->assertStatus(401);
        $this->postRaw($body, TopsideSignature::sign("v1\n" . $body, 'another-secret-another-secret-another'))->assertStatus(401);
        // The read token is not a way in.
        $this->withHeader('Authorization', 'Bearer read-token')->postRaw($body, null)->assertStatus(401);

        $stale = json_encode(['code' => $code, 'verifier' => $verifier, 'operator' => self::OPERATOR, 'ts' => now()->getTimestamp() - 301]);
        $this->postRaw($stale, TopsideSignature::sign("v1\n" . $stale, self::SECRET))->assertStatus(401);

        // None of those touched the code.
        $this->exchange($code, $verifier)->assertOk();
    }

    /**
     * Review finding H3. Every exchange comes from Topside's one server, so a limit per internet
     * address would make all operators' sign-ins share 60 a minute. A correctly signed call counts
     * against this server's client, 600 a minute; anything else stays at 60 a minute per address.
     */
    public function test_signed_exchanges_are_not_held_to_sixty_a_minute_but_unsigned_ones_are(): void
    {
        for ($i = 0; $i < 61; $i++) {
            $body = json_encode(['code' => str_repeat('a', 43), 'verifier' => str_repeat('b', 43), 'operator' => self::OPERATOR, 'ts' => now()->getTimestamp()]);
            $this->postRaw($body, TopsideSignature::sign("v1\n" . $body, self::SECRET))->assertStatus(400)->assertJson(['error' => 'invalid_code']);
        }
        for ($i = 0; $i < 60; $i++) {
            $this->postRaw('{}', str_repeat('0', 64))->assertStatus(401);
        }
        $this->postRaw('{}', str_repeat('0', 64))->assertStatus(429);
    }

    public function test_a_malformed_exchange_body_is_a_bad_request(): void
    {
        $body = json_encode(['code' => 'short', 'verifier' => 'x', 'operator' => self::OPERATOR, 'ts' => now()->getTimestamp()]);
        $this->postRaw($body, TopsideSignature::sign("v1\n" . $body, self::SECRET))->assertStatus(400)->assertExactJson(['error' => 'bad_request']);
    }

    public function test_the_diver_ref_is_the_same_each_time_for_one_operator_and_different_for_another(): void
    {
        [$c1, $v1] = $this->share($this->maria, []);
        $first = $this->exchange($c1, $v1)->json('diver_ref');
        [$c2, $v2] = $this->share($this->maria, []);
        $second = $this->exchange($c2, $v2)->json('diver_ref');
        [$c3, $v3] = $this->share($this->maria, [], self::OTHER_OPERATOR);
        $other = $this->exchange($c3, $v3, self::OTHER_OPERATOR)->json('diver_ref');

        $this->assertSame($first, $second);
        $this->assertNotSame($first, $other);
        $this->assertSame(2, TopsideDiverRef::count());
    }

    public function test_the_whole_flow_writes_nothing_about_the_diver_outside_its_own_tables(): void
    {
        $writes = [];
        DB::listen(function ($q) use (&$writes) {
            if (preg_match('/^\s*(insert|update|delete|replace|alter|create|drop)\b/i', $q->sql)) {
                $writes[] = $q->sql;
            }
        });
        [$code, $verifier] = $this->share($this->maria, ['phone', 'level']);
        $this->exchange($code, $verifier)->assertOk();

        foreach ($writes as $sql) {
            $this->assertMatchesRegularExpression(
                '/"(topside_signin_codes|topside_diver_refs|topside_shares)"|^update "users" set "last_seen_at" = \? where "id" = \?$/i',
                $sql,
                'Only Divers Hub\'s own sign-in tables (and its usual "last seen" stamp) may be written: ' . $sql
            );
        }
        $this->assertSame('Maria Lopez', User::find(1)->name);
    }

    // ------------------------------------------------------------------
    // Helpers

    private function refreshApplicationWithSettings(array $settings): void
    {
        config([
            'services.topside_signin.secret' => self::SECRET,
            'services.topside_signin.client' => 'topside-test',
            'services.topside_signin.return_url' => self::RETURN_URL,
            'services.topside_signin.allowed_user_ids' => '1, 2',
        ]);
        config($settings);
    }

    /** The same address, whatever order the query was put back in. */
    private function assertSameQuery(string $expected, ?string $actual): void
    {
        $this->assertNotNull($actual);
        $this->assertSame(parse_url(url($expected), PHP_URL_PATH), parse_url($actual, PHP_URL_PATH));
        parse_str((string) parse_url($expected, PHP_URL_QUERY), $a);
        parse_str((string) parse_url($actual, PHP_URL_QUERY), $b);
        ksort($a);
        ksort($b);
        $this->assertSame($a, $b, 'the whole address, query included, is kept for after sign in');
    }

    private function signedIn(User $user): self
    {
        return $this->actingAs($user)->withSession([RecordSignInTime::SESSION_KEY => now()->getTimestamp()]);
    }

    private function state(): string
    {
        return TopsideSignInCode::base64url(random_bytes(24));
    }

    private function params(array $over = [], ?string $verifier = null): array
    {
        $verifier = $verifier ?? str_repeat('v', 43);
        $p = array_merge([
            'v' => '1',
            'client' => 'topside-test',
            'operator' => self::OPERATOR,
            'hub_operator' => '',
            'operator_name' => 'Dixie Divers',
            'return' => self::RETURN_URL,
            'state' => $this->state(),
            'challenge' => TopsideSignInCode::base64url(hash('sha256', $verifier, true)),
            'ts' => (string) now()->getTimestamp(),
        ], $over);
        unset($p['sig']);
        $p['sig'] = TopsideSignature::sign(TopsideSignature::canonical($p), self::SECRET);
        return $p;
    }

    private function authorizeUrl(array $over = [], ?string $verifier = null): string
    {
        return '/topside/authorize?' . http_build_query($this->params($over, $verifier), '', '&', PHP_QUERY_RFC3986);
    }

    /** Runs the screen and Share; returns [code, verifier]. */
    private function share(User $user, array $ticks, string $operator = self::OPERATOR): array
    {
        $verifier = TopsideSignInCode::base64url(random_bytes(32));
        $state = $this->state();
        $this->signedIn($user)->get($this->authorizeUrl(['state' => $state, 'operator' => $operator], $verifier))->assertOk();
        $location = $this->post('/topside/authorize', ['state' => $state, 'choice' => 'share', 'share' => $ticks])->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $q);
        $this->assertArrayHasKey('code', $q, 'Share should send a code back: ' . $location);
        return [$q['code'], $verifier];
    }

    private function shareAndExchange(User $user, array $ticks): array
    {
        [$code, $verifier] = $this->share($user, $ticks);
        return $this->exchange($code, $verifier)->assertOk()->json();
    }

    private function exchange(string $code, string $verifier, string $operator = self::OPERATOR)
    {
        $body = json_encode(['code' => $code, 'verifier' => $verifier, 'operator' => $operator, 'ts' => now()->getTimestamp()]);
        return $this->postRaw($body, TopsideSignature::sign("v1\n" . $body, self::SECRET));
    }

    private function postRaw(string $body, ?string $signature)
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        if ($signature !== null) {
            $server['HTTP_X_TOPSIDE_SIGNATURE'] = $signature;
        }
        return $this->call('POST', '/api/topside-signin/exchange', [], [], [], $this->transformHeadersToServerVars($this->defaultHeaders) + $server, $body);
    }

    private function makeUser(int $id, string $name, string $email, array $extra = []): User
    {
        DB::connection('mysql')->table('users')->insert(array_merge([
            'id' => $id, 'name' => $name, 'email' => $email, 'role_id' => 3, 'password' => bcrypt('secret-password'),
        ], $extra));
        return User::find($id);
    }

    private function createTables(): void
    {
        Schema::connection('mysql')->create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email')->unique();
            $t->unsignedBigInteger('role_id');
            $t->timestamp('email_verified_at')->nullable();
            $t->string('password');
            $t->string('phone')->nullable();
            $t->timestamp('phone_verified_at')->nullable();
            $t->integer('certLevel')->nullable();
            $t->string('location')->nullable();
            $t->string('picture')->nullable();
            $t->string('remember_token')->nullable();
            $t->timestamp('last_seen_at')->nullable();
            $t->boolean('pinch_zoom_enabled')->default(false);
            $t->timestamps();
        });
        $migration = require base_path('database/migrations/2026_12_19_000000_create_topside_signin_tables.php');
        $migration->up();
        $migration->up(); // safe to run twice

        Schema::connection('mysql_trips')->create('operators', function (Blueprint $t) {
            $t->id();
            $t->string('operatorName')->nullable();
        });
        Schema::connection('mysql_trips')->create('operator_profiles', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('operator_id');
            $t->string('display_name')->nullable();
        });
    }
}
