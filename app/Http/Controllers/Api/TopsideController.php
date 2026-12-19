<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Boat;
use App\Models\Operator;
use App\Models\OperatorLocation;
use App\Models\OperatorProfile;
use App\Models\Photo;
use App\Models\ReferralCode;
use App\Models\Site;
use App\Models\Trip;
use App\Models\WeatherLocation;
use App\Support\DiveLevel;
use App\Support\HomeShop;
use App\Support\SiteLocations;
use App\Support\TopsideDepartures;
use App\Support\TopsidePhotoFolders;
use App\Support\TopsideSettings;
use App\Support\TopsideUrls;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Read-only data for Topside, the back office for dive operators
 * (docs/app-api/TOPSIDE.md, version 2).
 *
 * An operator setting up Topside starts from what Divers Hub already
 * lists for it: its details, boats, regular departures and listed trips,
 * plus the dive sites those trips go to. Every route here is a GET.
 * Nothing in this controller writes.
 *
 * Guarded by the TopsideToken middleware. Only what the public operator,
 * trip and site pages already show is returned: no users, no admins, no
 * divers' uploads or reviews, no scrape bookkeeping.
 *
 * Every address sent is built by TopsideUrls from the public address,
 * never from the host the request arrived on.
 */
class TopsideController extends Controller
{
    private const SEARCH_LIMIT = 20;
    private const SITE_IDS_LIMIT = 50;
    private const SUMMARY_PHOTOS = 4;
    private const DETAIL_PHOTOS = 12;
    private const SUMMARY_TEXT = 400;
    private const DETAIL_TEXT = 4000;
    private const OPERATOR_TEXT = 1500;
    private const TRIPS_MAX_DAYS = 120;
    private const TRIPS_MAX_ROWS = 1500;

    /** The lines resources/views/pages/new-site.blade.php puts in its four text boxes before anything is typed. */
    private const EDITOR_PLACEHOLDER = '/^Type (description|typical route|typical conditions|history) of dive site here\.?$/iu';

    /** GET /api/topside/ping - tells "connected" from "wrong address" from "not switched on". */
    public function ping()
    {
        return response()->json([
            'ok' => true,
            'service' => 'divers-hub',
            'api' => 2,
            'public_url' => TopsideUrls::base(),
            // Which client "Sign in with Divers Hub" answers to here
            // ('topside-test' on the slot, 'topside' on production), or null
            // while it is off. A Topside site checks it matches its own kind.
            'signin_client' => \App\Support\TopsideSignInSettings::enabled() ? \App\Support\TopsideSignInSettings::client() : null,
        ]);
    }

    /** GET /api/topside/operators?search= - operators by name, for "which operator are you". */
    public function operators(Request $request)
    {
        $search = self::asked($request, 'search');
        if (mb_strlen($search) < 2) {
            return response()->json(['operators' => []]);
        }
        $like = '%' . self::escapeLike($search) . '%';

        // The name an operator set for itself in the shop portal counts too.
        try {
            $renamed = OperatorProfile::whereRaw("display_name LIKE ? ESCAPE '!'", [$like])->pluck('operator_id')->all();
        } catch (\Throwable $e) {
            $renamed = []; // table not there yet on this database
        }

        $allowed = TopsideSettings::allowedOperatorIds();
        $found = Operator::where(function ($q) use ($like, $renamed) {
                $q->whereRaw("operatorName LIKE ? ESCAPE '!'", [$like]);
                if ($renamed) {
                    $q->orWhereIn('id', $renamed);
                }
            })
            ->when($allowed !== null, fn ($q) => $q->whereIn('id', $allowed))
            ->orderBy('operatorName')
            ->take(self::SEARCH_LIMIT)
            ->get(['id', 'operatorName', 'slug', 'cityAddress', 'stateAddress', 'logoUrl']);

        try {
            $ownNames = OperatorProfile::whereIn('operator_id', $found->pluck('id'))->pluck('display_name', 'operator_id');
        } catch (\Throwable $e) {
            $ownNames = collect();
        }

        $operators = $found->map(fn (Operator $o) => [
                'id' => (int) $o->id,
                'name' => self::text($ownNames->get($o->id)) ?? self::text($o->operatorName),
                'city' => self::text($o->cityAddress),
                'state' => self::text($o->stateAddress),
                'logo_url' => TopsideUrls::asset($o->logoUrl),
                'url' => TopsideUrls::operatorPage($o),
            ])
            ->sortBy(fn ($row) => mb_strtolower((string) $row['name']))
            ->values();

        return response()->json(['operators' => $operators]);
    }

    /** GET /api/topside/operators/{id} - one operator's public details. */
    public function operator(int $id)
    {
        $o = $this->findOperator($id);
        if (!$o) {
            return self::notFound();
        }
        $own = $this->overlayOperatorsOwnDetails($o);

        return response()->json(['operator' => [
            'id' => (int) $o->id,
            'name' => self::text($o->operatorName),
            'description' => self::plain($own['description'] ?? self::withoutTags($o->desc), self::OPERATOR_TEXT, true),
            'street' => self::text($o->streetAddress),
            'city' => self::text($o->cityAddress),
            'state' => self::text($o->stateAddress),
            'zip' => self::text($o->zipAddress),
            'country' => self::text($o->coutryAddress), // the column really is spelled this way
            'area' => $this->placeNames([$o->location])[self::placeKey($o->location)] ?? null,
            'phone' => self::text($o->phone),
            'email' => self::text($o->email),
            'website' => self::text($o->webSite),
            'waiver_link' => self::text($o->waiverLink),
            'marina_address' => self::text($o->marinaAddress),
            'marina_address_alt' => self::text($o->marinaAddressAlt),
            'hours' => self::text($o->hourOfOperation),
            'logo_url' => TopsideUrls::asset($o->logoUrl),
            'url' => TopsideUrls::operatorPage($o),
            'fills' => [
                'air' => self::flag($o->onSiteFillAir),
                'nitrox' => self::flag($o->onSiteFillNitrox),
                'trimix' => self::flag($o->onSiteFillTrimix),
                'o2' => self::flag($o->onSiteFillO2),
            ],
            'technical' => self::flag($o->tec),
            'trip_prices' => self::tripPrices($own['trip_prices'] ?? $o->tripPrice),
            'home_shop_code' => $this->homeShopCode((int) $o->id),
        ]]);
    }

    /** GET /api/topside/operators/{id}/boats - with the operator's own corrections laid over. */
    public function boats(int $id)
    {
        if (!$this->findOperator($id)) {
            return self::notFound();
        }

        $boats = HomeShop::overlayBoats(Boat::where('operatorId', $id)->orderBy('name')->get())
            ->map(fn ($b) => [
                'id' => (int) $b->id,
                'name' => self::text($b->name),
                'type' => self::text($b->type),
                'capacity' => self::whole($b->capacity),
                'tec_capacity' => self::whole($b->tec_capacity),
                'manufacturer' => self::text($b->manufacturer),
                'length_ft' => self::whole($b->length),
                'beam_ft' => self::whole($b->beam),
                'photo_url' => TopsideUrls::asset($b->pic),
            ])
            ->sortBy(fn ($row) => mb_strtolower((string) $row['name']))
            ->values();

        return response()->json(['boats' => $boats]);
    }

    /**
     * GET /api/topside/operators/{id}/departures?days=60
     *
     * The operator's regular departures, one per time and boat, worked out
     * from its listed trips from `days` back to `days` ahead. Trips are
     * scraped and reloaded by date, so a departure is a suggestion for a
     * person to confirm, never a booking.
     */
    public function departures(Request $request, int $id)
    {
        if (!$this->findOperator($id)) {
            return self::notFound();
        }

        $asked = self::asked($request, 'days');
        $days = max(7, min(180, is_numeric($asked) ? (int) $asked : 60));
        $from = now()->subDays($days)->toDateString();
        $to = now()->addDays($days)->toDateString();

        $rows = $this->tripRows($id, $from, $to, null);

        return response()->json([
            'from' => $from,
            'to' => $to,
            'trips_read' => count($rows),
            'departures' => TopsideDepartures::group($rows),
        ]);
    }

    /**
     * GET /api/topside/operators/{id}/trips?from=2026-12-18&to=2027-02-16
     *
     * The operator's listed trips one by one, each with the ids of the
     * dive sites Divers Hub has linked it to, plus one summary of every
     * site named. Trip ids are not sent: the crawlers reload trips and
     * their ids change.
     */
    public function trips(Request $request, int $id)
    {
        if (!$this->findOperator($id)) {
            return self::notFound();
        }

        $from = self::dateOr(self::asked($request, 'from'), now()->startOfDay());
        $to = self::dateOr(self::asked($request, 'to'), $from->copy()->addDays(60));
        if ($to->lt($from)) {
            $to = $from->copy();
        }
        if ($to->gt($from->copy()->addDays(self::TRIPS_MAX_DAYS))) {
            $to = $from->copy()->addDays(self::TRIPS_MAX_DAYS);
        }

        // One more than the limit, so "there are more" is known without a second query.
        $rows = $this->tripRows($id, $from->toDateString(), $to->toDateString(), self::TRIPS_MAX_ROWS + 1);
        $truncated = count($rows) > self::TRIPS_MAX_ROWS;
        $rows = array_slice($rows, 0, self::TRIPS_MAX_ROWS);

        // A trip names its sites as a comma list of ids. Hidden or deleted
        // sites are dropped here, so every id sent has a summary below.
        $siteIds = [];
        foreach ($rows as $i => $row) {
            $rows[$i]['_siteIds'] = self::idList($row['siteId'] ?? null);
            foreach ($rows[$i]['_siteIds'] as $siteId) {
                $siteIds[$siteId] = true;
            }
        }
        $sites = $siteIds ? self::visibleSites()->whereIn('id', array_keys($siteIds))->orderBy('name')->get() : collect();
        $known = $sites->pluck('id')->map(fn ($v) => (int) $v)->flip();

        $trips = [];
        $seen = [];
        foreach ($rows as $row) {
            $time = TopsideDepartures::time($row['departureTime']);
            $name = self::text($row['tripName']);
            // The same trip listed twice (same date, time, boat and name) is
            // sent once. Only when the boat is known: one boat cannot leave
            // twice at one time, but two rows that name no boat may be two boats.
            if ($row['boat_id'] !== null || $row['boat_name'] !== null) {
                $key = implode('|', [$row['date'], $time, $row['boat_id'], mb_strtolower((string) $row['boat_name']), mb_strtolower((string) $name)]);
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
            }

            $ids = array_values(array_filter($row['_siteIds'], fn ($siteId) => $known->has($siteId)));
            $trips[] = [
                'date' => $row['date'],
                'departure_time' => $time,
                'check_in_time' => TopsideDepartures::time($row['checkInTime']),
                'name' => $name,
                'boat_id' => $row['boat_id'],
                'boat_name' => $row['boat_name'],
                'price' => TopsideDepartures::price($row['tripPrice']),
                'trip_type' => self::text($row['tripType']),
                'tags' => self::text($row['tags']),
                'free_spots' => self::freeSpots($row['tripFreeSpots']),
                'site_ids' => $ids,
                'sites_confirmed' => $ids !== [] && self::text($row['siteIdStatus']) === 'confirmed',
            ];
        }

        return response()->json([
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'count' => count($trips),
            'truncated' => $truncated,
            'trips' => $trips,
            'sites' => $this->siteSummaries($sites),
        ]);
    }

    /**
     * GET /api/topside/sites?search=captain  and  GET /api/topside/sites?ids=311,87
     *
     * Site summaries: visible sites by name or other name (names that start
     * with the text first), or the visible sites with the given ids.
     * A search also takes type= (wreck, reef, ...) and offset= for the next page.
     */
    public function sites(Request $request)
    {
        if ($request->has('ids')) {
            $ids = array_slice(self::idList(self::asked($request, 'ids')), 0, self::SITE_IDS_LIMIT);
            $order = array_flip($ids);
            $sites = $ids
                ? self::visibleSites()->whereIn('id', $ids)->get()->sortBy(fn (Site $s) => $order[(int) $s->id] ?? PHP_INT_MAX)->values()
                : collect();

            return response()->json(['sites' => $this->siteSummaries($sites), 'more' => false]);
        }

        $search = self::asked($request, 'search');
        if (mb_strlen($search) < 2) {
            return response()->json(['sites' => [], 'more' => false]);
        }
        $like = '%' . self::escapeLike($search) . '%';
        $startsWith = self::escapeLike($search) . '%';
        $type = self::text(mb_strtolower(self::asked($request, 'type')));
        $offset = max(0, min(100000, (int) self::asked($request, 'offset')));

        $sites = self::visibleSites()
            ->where(fn ($q) => $q->whereRaw("name LIKE ? ESCAPE '!'", [$like])->orWhereRaw("aka LIKE ? ESCAPE '!'", [$like]))
            ->when($type !== null, fn ($q) => $q->where('type', $type))
            ->orderByRaw("CASE WHEN name LIKE ? ESCAPE '!' THEN 0 ELSE 1 END", [$startsWith])
            ->orderBy('name')
            ->orderBy('id')
            ->skip($offset)
            ->take(self::SEARCH_LIMIT + 1)
            ->get();
        $more = $sites->count() > self::SEARCH_LIMIT;

        return response()->json(['sites' => $this->siteSummaries($sites->take(self::SEARCH_LIMIT)), 'more' => $more]);
    }

    /** GET /api/topside/sites/{id} - one site in full. 404 when it does not exist or is hidden. */
    public function site(int $id)
    {
        $site = self::visibleSites()->whereKey($id)->first();
        if (!$site) {
            return self::notFound();
        }

        $summary = $this->siteSummaries(collect([$site]), self::DETAIL_PHOTOS)[0];
        $summary['description'] = self::siteText($site, 'desc', self::DETAIL_TEXT, true);
        $votes = self::whole($site->votes) ?? 0;

        return response()->json(['site' => $summary + [
            'route' => self::siteText($site, 'route', self::DETAIL_TEXT, true),
            'conditions' => self::siteText($site, 'typicalConditions', self::DETAIL_TEXT, true),
            // The site page prints a history for wrecks only, so that is all that is sent.
            'history' => self::isWreck($site) ? self::siteText($site, 'history', self::DETAIL_TEXT, true) : null,
            'wreck' => self::wreck($site),
            'rating' => $votes > 0 && is_numeric($site->rate) ? round((float) $site->rate, 2) : null,
            'votes' => $votes,
            'latitude' => self::coordinate($site->decimalLatitude()),
            'longitude' => self::coordinate($site->decimalLongitude()),
        ]]);
    }

    // ----------------------------------------------------------------------

    /** The operator, or null when there is none or the allow-list leaves it out. */
    private function findOperator(int $id): ?Operator
    {
        return TopsideSettings::operatorAllowed($id) ? Operator::find($id) : null;
    }

    private static function notFound()
    {
        return response()->json(['message' => 'Not found.'], 404);
    }

    private static function visibleSites()
    {
        return Site::query()->where(fn ($q) => $q->where('_hidden', 0)->orWhereNull('_hidden'));
    }

    /**
     * One operator's trips between two dates as plain rows, oldest first,
     * each with its boat worked out (boat_id, boat_name).
     *
     * @return array<int, array<string, mixed>>
     */
    private function tripRows(int $operatorId, string $from, string $to, ?int $limit): array
    {
        $rows = Trip::where('operatorId', $operatorId)
            ->whereBetween('date', [$from, $to])
            ->orderBy('date')->orderBy('departureTime')->orderBy('id')
            ->when($limit !== null, fn ($q) => $q->take($limit))
            ->get(['id', 'date', 'tripName', 'boatId', 'boatName', 'tripFreeSpots', 'departureTime', 'checkInTime',
                'tripPrice', 'tripType', 'tags', 'siteId', 'siteIdStatus'])
            ->map(fn ($t) => $t->getAttributes())
            ->all();

        $boatFor = $this->boatResolver($operatorId, $rows);
        foreach ($rows as $i => $row) {
            $rows[$i]['date'] = TopsideDepartures::date($row['date']);
            [$rows[$i]['boat_id'], $rows[$i]['boat_name']] = $boatFor($row);
        }

        return $rows;
    }

    /**
     * How a trip's boat is found. Divers Hub links a trip to its boat by id
     * (trips.boatId, text), the way the trip page does; trips.boatName is
     * what the crawler read and can be cut short or out of date. So: the
     * boats row when boatId is a number that exists, else one of this
     * operator's boats with exactly that name, else just the name as read.
     * The name sent is the boat's current one, with the operator's own
     * renaming applied.
     *
     * @return \Closure(array): array{0: ?int, 1: ?string}
     */
    private function boatResolver(int $operatorId, array $rows): \Closure
    {
        $own = Boat::where('operatorId', $operatorId)->get(['id', 'name']);
        $byName = [];
        $remember = function ($boats) use (&$byName) {
            foreach ($boats as $boat) {
                $name = mb_strtolower(trim((string) $boat->name));
                if ($name !== '') {
                    // Two boats with one name: the name alone cannot say which.
                    $byName[$name] = isset($byName[$name]) && $byName[$name] !== (int) $boat->id ? 0 : (int) $boat->id;
                }
            }
        };
        $remember($own);                 // as listed
        $own = HomeShop::overlayBoats($own);
        $remember($own);                 // as the operator renamed them

        $current = $own->mapWithKeys(fn ($b) => [(int) $b->id => self::text($b->name)])->all();

        $others = [];
        foreach ($rows as $row) {
            $boatId = trim((string) ($row['boatId'] ?? ''));
            if (ctype_digit($boatId) && (int) $boatId > 0 && !array_key_exists((int) $boatId, $current)) {
                $others[(int) $boatId] = true;
            }
        }
        if ($others) {
            foreach (HomeShop::overlayBoats(Boat::whereIn('id', array_keys($others))->get(['id', 'name'])) as $b) {
                $current[(int) $b->id] = self::text($b->name);
            }
        }

        return function (array $row) use ($current, $byName): array {
            $boatId = trim((string) ($row['boatId'] ?? ''));
            if (ctype_digit($boatId) && array_key_exists((int) $boatId, $current)) {
                return [(int) $boatId, $current[(int) $boatId]];
            }
            $name = self::text($row['boatName'] ?? null);
            $match = $name !== null ? ($byName[mb_strtolower($name)] ?? 0) : 0;
            if ($match > 0) {
                return [$match, $current[$match]];
            }
            return [null, $name];
        };
    }

    /**
     * @param Collection<int, Site> $sites
     * @return array<int, array<string, mixed>>
     */
    private function siteSummaries(Collection $sites, int $photoLimit = self::SUMMARY_PHOTOS): array
    {
        $photos = $this->photosFor($sites, $photoLimit);
        $places = $this->placeNames($sites->pluck('location')->all());

        return $sites->map(fn (Site $s) => [
            'id' => (int) $s->id,
            'name' => self::text($s->name),
            'also_known_as' => self::text($s->aka),
            'type' => self::text(mb_strtolower((string) $s->type)),
            'city' => $places[self::placeKey($s->location)] ?? null,
            'max_depth_ft' => self::whole($s->maxDepth),
            'avg_depth_ft' => self::whole($s->avgDepth),
            // 0 to 4, the same scale as a diver's level (App\Support\DiveLevel).
            'level' => DiveLevel::isValid($s->level) ? (int) $s->level : null,
            'level_name' => DiveLevel::isValid($s->level) ? DiveLevel::name($s->level) : null,
            'access' => self::text($s->access),
            'description' => self::siteText($s, 'desc', self::SUMMARY_TEXT, false),
            'url' => TopsideUrls::sitePage($s),
            'photos' => $photos[(int) $s->id] ?? [],
        ])->values()->all();
    }

    /**
     * sites.location and operators.location hold a short coast code ("POM").
     * The site page prints the full name kept in weatherlocations ("Pompano
     * Beach"), so that is sent when there is one; otherwise the name in
     * SiteLocations, or the value itself when it is not a known code.
     *
     * @return array<string, string> code in capitals => name
     */
    private function placeNames(array $codes): array
    {
        $codes = array_values(array_unique(array_filter(array_map([self::class, 'placeKey'], $codes))));
        if (!$codes) {
            return [];
        }
        try {
            $long = WeatherLocation::whereIn('short', $codes)->pluck('location', 'short')
                ->mapWithKeys(fn ($name, $short) => [self::placeKey($short) => self::text($name)])->all();
        } catch (\Throwable $e) {
            $long = []; // no such table on this database
        }
        $out = [];
        foreach ($codes as $code) {
            $name = !empty($long[$code]) ? ucwords(mb_strtolower($long[$code])) : self::text(SiteLocations::name($code));
            if ($name !== null) {
                $out[$code] = $name;
            }
        }
        return $out;
    }

    private static function placeKey($code): string
    {
        return strtoupper(trim((string) $code));
    }

    /**
     * The curated gallery of each site (the photos table, never divers'
     * uploads), the site's chosen photo first, then oldest first: the order
     * the site page uses. A photo with no web-size copy on disk is left
     * out, so a camera original is never sent. A caller that shows a photo
     * must show its credit with it.
     *
     * One TopsidePhotoFolders serves the whole answer, so a trips answer
     * with hundreds of photos does not ask the disk about each file.
     *
     * @param Collection<int, Site> $sites
     * @return array<int, array<int, array<string, mixed>>> keyed by site id
     */
    private function photosFor(Collection $sites, int $limit): array
    {
        if ($sites->isEmpty()) {
            return [];
        }
        $heroes = $sites->mapWithKeys(fn (Site $s) => [(int) $s->id => (int) $s->heroPhotoId])->all();
        $folders = app(TopsidePhotoFolders::class);   // a new one for each answer

        $out = [];
        foreach (Photo::query()->heroFirst()->whereIn('photos.siteId', array_keys($heroes))->get() as $photo) {
            $siteId = (int) $photo->siteId;
            if (count($out[$siteId] ?? []) >= $limit) {
                continue;
            }
            // Divers' uploads live in their own table, but their files share
            // this folder under a "diver_" name. Belt and braces.
            if (str_starts_with((string) $photo->file, 'diver_')) {
                continue;
            }
            $web = TopsideUrls::sitePhotoWeb($photo->file, $folders);
            if ($web === null) {
                continue;
            }
            $out[$siteId][] = [
                'id' => (int) $photo->id,
                'url' => $web,
                'thumb_url' => TopsideUrls::sitePhotoThumb($photo->file, $folders),
                'credit' => self::text($photo->credit),
                'caption' => self::text($photo->desc),
                'is_hero' => $heroes[$siteId] > 0 && $heroes[$siteId] === (int) $photo->id,
            ];
        }
        return $out;
    }

    /**
     * desc, route, typicalConditions and history hold a Quill Delta (rich
     * text as JSON). The model's own helpers turn each into plain text.
     * A row that was saved as plain words rather than a Delta is sent as it is.
     */
    private static function siteText(Site $site, string $column, int $max, bool $keepParagraphs): ?string
    {
        $helper = [
            'desc' => 'getPlainTextDesc', 'route' => 'getPlainTextRoute',
            'typicalConditions' => 'getPlainTextTypicalConditions', 'history' => 'getPlainTextHistory',
        ][$column];
        $text = (string) $site->{$helper}();
        $raw = trim((string) $site->{$column});
        if (trim($text) === '' && $raw !== '' && !in_array($raw[0], ['{', '['], true)) {
            $text = $raw;
        }
        // The "new site" form starts each box with a line such as "Type
        // history of dive site here", and many sites were saved with it still
        // there (every reef we looked at, for history). That is not text.
        if (preg_match(self::EDITOR_PLACEHOLDER, (string) preg_replace('/\s+/u', ' ', trim(mb_scrub($text))))) {
            return null;
        }
        return self::plain($text, $max, $keepParagraphs);
    }

    private static function isWreck(Site $site): bool
    {
        return mb_strtolower(trim((string) $site->type)) === 'wreck';
    }

    /**
     * What we hold about the ship, for a wreck. sites.wreckData is JSON
     * text {type, length, beam, sunkDate} and is written for every site,
     * reefs included, with empty values, so empty means no answer.
     */
    private static function wreck(Site $site): ?array
    {
        if (!self::isWreck($site)) {
            return null;
        }
        $data = json_decode((string) $site->wreckData, true);
        if (!is_array($data)) {
            return null;
        }
        $wreck = [
            'ship_type' => self::text(is_scalar($data['type'] ?? null) ? $data['type'] : null),
            'length_ft' => self::whole($data['length'] ?? null),
            'beam_ft' => self::whole($data['beam'] ?? null),
            'sunk' => self::text(is_scalar($data['sunkDate'] ?? null) ? $data['sunkDate'] : null),
        ];
        return array_filter($wreck, fn ($v) => $v !== null) ? $wreck : null;
    }

    /**
     * What the operator has corrected about itself in the shop portal wins
     * over what we scraped, the same as on its public page
     * (HomeShop::pageData). In memory only: syncOriginal() marks the model
     * clean, and nothing here saves.
     *
     * @return array{description?: string, trip_prices?: array} the operator's own description and prices, when it has set them
     */
    private function overlayOperatorsOwnDetails(Operator $o): array
    {
        $own = [];
        try {
            $profile = OperatorProfile::where('operator_id', $o->id)->first();
        } catch (\Throwable $e) {
            $profile = null; // table not there yet on this database
        }
        if ($profile) {
            foreach ([
                'display_name' => 'operatorName', 'phone' => 'phone', 'email' => 'email', 'website' => 'webSite',
                'marina_address' => 'marinaAddress', 'marina_address_alt' => 'marinaAddressAlt', 'waiver_link' => 'waiverLink',
            ] as $from => $to) {
                if (!empty($profile->{$from})) {
                    $o->setAttribute($to, $profile->{$from});
                }
            }
            // The four fills fall back only when the operator has never
            // answered (NULL), so its "no" is kept.
            foreach (['fill_air' => 'onSiteFillAir', 'fill_nitrox' => 'onSiteFillNitrox', 'fill_trimix' => 'onSiteFillTrimix', 'fill_o2' => 'onSiteFillO2'] as $from => $to) {
                if ($profile->{$from} !== null) {
                    $o->setAttribute($to, (int) $profile->{$from});
                }
            }
            if (!empty($profile->description)) {
                $own['description'] = (string) $profile->description;
            }
            if (is_array($profile->trip_prices) && $profile->trip_prices) {
                $own['trip_prices'] = $profile->trip_prices;
            }
        }

        // Once the operator has entered its storefront, that is its address
        // and its hours on the public page, so it is here too.
        try {
            $storefront = OperatorLocation::where('operator_id', $o->id)->where('is_active', true)
                ->where('type', 'storefront')->orderBy('id')->get()->first(fn ($l) => $l->addressLine() !== '');
        } catch (\Throwable $e) {
            $storefront = null;
        }
        if ($storefront) {
            $o->setAttribute('streetAddress', trim($storefront->address_line1 . ' ' . $storefront->address_line2));
            $o->setAttribute('cityAddress', $storefront->city);
            $o->setAttribute('stateAddress', $storefront->state);
            $o->setAttribute('zipAddress', $storefront->postal_code);
            if (!empty($storefront->country)) {
                $o->setAttribute('coutryAddress', $storefront->country);
            }
            if (!empty($storefront->hours)) {
                $o->setAttribute('hourOfOperation', json_encode($storefront->hours));
            }
        }
        $o->syncOriginal();

        return $own;
    }

    /**
     * operators.tripPrice is JSON text, [{"type":"Recreational - 2 Tank","price":"95"}];
     * the operator's own list in the shop portal has the same shape.
     * Sent as a list of type and whole price. A row with no type or no
     * number is left out.
     *
     * @param array|string|null $stored
     * @return array<int, array{type: string, price: int}>
     */
    private static function tripPrices($stored): array
    {
        $rows = is_array($stored) ? $stored : json_decode((string) $stored, true);
        if (!is_array($rows)) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $type = is_array($row) ? self::text(is_scalar($row['type'] ?? null) ? $row['type'] : null) : null;
            $price = is_array($row) ? TopsideDepartures::price($row['price'] ?? null) : null;
            if ($type !== null && $price !== null) {
                $out[] = ['type' => $type, 'price' => $price];
            }
        }
        return $out;
    }

    /**
     * The operator's active /go/{code}, if it has one. A diver who signs up
     * through it gets this operator as home shop. The code made for the
     * operator's website is the right one for a booking page, so it is
     * preferred; failing that, the oldest active code.
     */
    private function homeShopCode(int $operatorId): ?string
    {
        try {
            $codes = ReferralCode::where('operator_id', $operatorId)->where('is_active', true)->orderBy('id')->get(['code', 'placement']);
        } catch (\Throwable $e) {
            return null;
        }
        $pick = $codes->firstWhere('placement', 'website') ?? $codes->first();
        return $pick ? self::text($pick->code) : null;
    }

    /** trips.tripFreeSpots is text. The crawler stores 1000 for "available, no number given", which is sent as null. */
    private static function freeSpots($value): ?int
    {
        $value = trim((string) $value);
        if (!is_numeric($value)) {
            return null;
        }
        $spots = (int) $value;
        return $spots >= 1000 ? null : max(0, $spots);
    }

    /**
     * "311, 87,87" => [311, 87]. Order kept, repeats and anything that is not a positive number dropped.
     *
     * @return array<int, int>
     */
    private static function idList($value): array
    {
        $ids = [];
        foreach (explode(',', is_array($value) ? implode(',', $value) : (string) $value) as $part) {
            $part = trim($part);
            if (ctype_digit($part) && (int) $part > 0) {
                $ids[(int) $part] = (int) $part;
            }
        }
        return array_values($ids);
    }

    /** One query string value as trimmed text. "?search[]=x" and the like read as nothing, not as an error. */
    private static function asked(Request $request, string $name): string
    {
        $value = $request->query($name);
        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * A date given as YYYY-MM-DD, or the default when it is missing, is not
     * a real date (2026-02-31) or is nowhere near now (the year 9999).
     */
    private static function dateOr(string $value, Carbon $default): Carbon
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            && (int) $m[1] >= 2000 && (int) $m[1] <= 2100) {
            return Carbon::create((int) $m[1], (int) $m[2], (int) $m[3], 0, 0, 0);
        }
        return $default->copy()->startOfDay();
    }

    /** Trimmed text, or null when there is none. An empty string is never sent. */
    private static function text($value): ?string
    {
        if ($value === null || !is_scalar($value)) {
            return null;
        }
        $value = trim(mb_scrub((string) $value));
        return $value === '' ? null : $value;
    }

    /** A whole number, or null. Lengths and capacities are stored as text or decimals in places. */
    private static function whole($value): ?int
    {
        return is_numeric($value) ? (int) round((float) $value) : null;
    }

    private static function coordinate(?float $value): ?float
    {
        return $value === null ? null : round($value, 6);
    }

    private static function flag($value): ?bool
    {
        return $value === null ? null : (bool) $value;
    }

    /** Scraped operator text can carry markup. Tags out, entities back to characters. */
    private static function withoutTags(?string $text): string
    {
        return html_entity_decode(strip_tags((string) $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Plain text of at most $max characters, cut at a word and ended with
     * "..." when it was longer. Null when there is nothing. Either one
     * paragraph (lists and cards) or with its paragraph breaks kept.
     */
    private static function plain(?string $text, int $max, bool $keepParagraphs): ?string
    {
        $text = str_replace(["\r\n", "\r"], "\n", mb_scrub((string) $text));
        if ($keepParagraphs) {
            $text = (string) preg_replace('/[^\S\n]+/u', ' ', $text);
            $text = (string) preg_replace('/ ?\n ?/u', "\n", $text);
            $text = (string) preg_replace('/\n{3,}/u', "\n\n", $text);
        } else {
            $text = (string) preg_replace('/\s+/u', ' ', $text);
        }
        $text = trim($text);
        if ($text === '') {
            return null;
        }
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max - 3);
        $break = max((int) mb_strrpos($cut, ' '), (int) mb_strrpos($cut, "\n"));
        if ($break > intdiv($max, 2)) {
            $cut = mb_substr($cut, 0, $break);
        }
        return rtrim($cut, " \n,.;:") . '...';
    }

    /**
     * Makes % and _ in what was typed match themselves. "!" is the escape
     * character, named in each query, so it reads the same on any database.
     */
    private static function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
