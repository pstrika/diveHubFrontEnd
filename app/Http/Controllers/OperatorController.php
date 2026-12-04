<?php

namespace App\Http\Controllers;
use App\Models\Operator;
use App\Models\OperatorRating;
use App\Models\WeatherLocation;
use App\Models\Boat;
use App\Models\Trip;
use App\Models\Site;
use App\Models\User;
use App\Models\Photo;
use App\Support\OperatorBoard;
use Illuminate\Support\Facades\Log;

use Illuminate\Http\Request;
use Carbon\Carbon;
use Symfony\Component\Console\Input\Input;


class OperatorController extends Controller
{
    // Public (pk.) Mapbox token - safe client-side, shared with WeatherController's map.
    public const MAPBOX_TOKEN = 'pk.eyJ1IjoicHN0cmlrYSIsImEiOiJjbHZsc2p2bXcyY240MmtuMDcydHJzd2UxIn0.KBf79cvk47WseBc9rNu6gQ';
    //
    /**
     * /Operators (no id) renders the operators explorer; /OperatorDetails/{id}
     * renders one operator. Laravel injects $request and passes the route
     * parameter as $id, so one method serves both routes as it always has.
     */
    public function show(Request $request, $id = null) {

    if ($id != null) {
        $user = User::findorFail(auth()->user()->id);

        if (is_numeric($id)) {
            $operator = Operator::findOrFail(intval($id));

            // Canonicalize to the slug URL for SEO; old numeric links still work via this redirect.
            if (!empty($operator->slug)) {
                return redirect(route('OperatorDetails', ['id' => $operator->slug]), 301);
            }
        } else {
            $operator = Operator::where('slug', $id)->firstOrFail();
        }

        $id = $operator->id;

        $boats = \App\Support\HomeShop::overlayBoats(Boat::where("operatorId", $id)->get());
        $favOperators = explode(',', $user->favOperators);
        if(in_array($id, $favOperators)) {
            $fav = true;
        } else
            $fav = false;


        // Get most popular sites for operator
        $trips = Trip::where('operatorId', $id)
            ->where('siteIdStatus', 'confirmed')
            ->get();

        if(count($trips)) {
            // Initialize an empty array to store the counts
            $counts = [];

            // Loop through each trip
            foreach ($trips as $trip) {
                // Split the comma-separated siteId values
                $siteIds = explode(',', $trip->siteId);

                // Increment the count for each integer
                foreach ($siteIds as $siteId) {
                    $siteId = trim($siteId); // Remove any leading/trailing spaces
                    if (!empty($siteId)) {
                        $counts[$siteId] = isset($counts[$siteId]) ? $counts[$siteId] + 1 : 1;
                    }
                }
            }

            
            arsort($counts);

            // Now $counts contains the count of each integer
            foreach ($counts as $siteId => $count) {
                
                Log::debug( "Site ID $siteId: $count occurrences");
            }
            
            $topIds =array_slice( array_keys($counts), 0, 10);
            Log::debug("ids= " . implode('-', $topIds));
            $topSites = Site::whereIn('id', $topIds)
            ->orderByRaw('FIELD(id, ' . implode(',', $topIds) . ')')
            ->get();


        } else
            $topSites = null;     

        $trips = Trip::where('operatorId', $id)
            ->whereDate('date', '>=', Carbon::today())
            ->get()->sortBy("date");

        $ratedAlready = OperatorRating::where('userId', auth()->id())->where('operatorId', $id)->exists();

        // Cover photo (hero, else oldest) per top site so the detail page can show site cards.
        if ($topSites) {
            $covers = Photo::coversFor($topSites->pluck('id'));
            foreach ($topSites as $s) {
                $s->photoFile = $covers->get($s->id)?->file;
            }
        }
        $card = OperatorBoard::card($operator);

        /*Provide SEO metadata */
        // SEO audit 2026-09-28: was "X details - divers-hub.com" with a
        // generic "All details for X: location, popular dive sites, prices,
        // etc" on all operators, and the site wide default share image.
        $opCity = ucwords(strtolower(trim((string) ($operator->cityAddress ?: $operator->location))));
        // Stuart Scuba (Ben Hadfield, 2026-12-04): the storefront is in Stuart
        // but the main charters leave Riviera Beach, so the title and
        // description say West Palm Beach. The Stuart address stays on the page.
        static $charterCity = ['Stuart Scuba' => 'West Palm Beach'];
        $opCity = $charterCity[$operator->operatorName] ?? $opCity;
        $opTitle = $operator->operatorName . ($opCity !== '' ? ' – Dive Charters in ' . $opCity : ' – Dive Charters') . ' | Divers Hub';
        if (mb_strlen($opTitle) > 60) {
            $opTitle = mb_substr($opTitle, 0, mb_strlen($opTitle) - mb_strlen(' | Divers Hub'));
        }
        // 5 operator names (SEO audit, 2026-09-28 re-audit) are long enough
        // that even dropping the brand above still leaves the title over
        // 60 chars - e.g. "South Florida Diving HQ Pompano - Dive Charters
        // in Pompano Beach" (64). Pablo picked a shortened display name for
        // each of these five rather than a generic truncation.
        static $shortOperatorNames = [
            'South Florida Diving HQ Pompano'   => 'South FL Diving HQ Pompano',
            'South Florida Diving HQ Boynton'   => 'South FL Diving HQ Boynton',
            'Parrot Island Scuba Adventures'    => 'Parrot Island Scuba',
            'American Dream Dive Charter'       => 'American Dream Dive',
            "Captain Slate's Scuba Adventures"  => "Captain Slate's Scuba",
        ];
        if (mb_strlen($opTitle) > 60 && $opCity !== '') {
            $shortName = $shortOperatorNames[$operator->operatorName] ?? $operator->operatorName;
            $opTitle = $shortName . ' – ' . $opCity;
        }
        $SEO = array(
            "title" => $opTitle,
            "desc" => $operator->operatorName . ($opCity !== '' ? ' in ' . $opCity : '') . ": upcoming dive trips, boats, the dive sites they visit most and contact details, on Divers Hub.",
            "keywords" => $operator->operatorName . ", " . $operator->location . ", " . $operator->cityAddress,
            "canonical" => route("OperatorDetails", ['id' => $operator->slug ?? $operator->id]) ,
            // Logo as the share image; logos are small and square, so ask for
            // the compact card instead of a cropped large one.
            "image" => $operator->logoUrl ? asset('assets') . $operator->logoUrl : null,
            "twitterCard" => $operator->logoUrl ? "summary" : null,
        );

        // Links out to the operator's area (SEO audit, 2026-10-24): every
        // boat leaving the same area this week, and the area's group.
        $areaSlug = \App\Http\Controllers\DiveTripsController::areaForCode($operator->location);
        $area = $areaSlug ? ['slug' => $areaSlug] + \App\Http\Controllers\DiveTripsController::PAGES[$areaSlug] : null;
        $areaGroup = !empty($area['group']) ? \App\Models\Group::where('slug', $area['group'])->where('is_public', true)->first(['id', 'slug', 'name']) : null;

        // Shop portal (Zach, 2026-11-13): the shop's own locations, services
        // and contact details, and this viewer's home shop state. Done after
        // $SEO on purpose, so the page title and canonical stay as they were.
        $shop = \App\Support\HomeShop::pageData($operator, auth()->user());
        \App\Support\ShopEvents::record((int) $operator->id, \App\Support\ShopEvents::PAGE_VIEW);

        return view('pages.OperatorDetails', compact('operator', 'boats', 'fav', 'topSites', 'trips', 'ratedAlready', 'SEO', 'card', 'area', 'areaGroup', 'shop'));
    }


    // Explorer: filters, counts and cards come from OperatorBoard (query string driven).
    $user = User::find(auth()->user()->id);
    if (!$user) {
        $user = User::find(5);
    }
    $favOperatorIds = $user->favOperators
        ? array_values(array_filter(array_map('intval', explode(',', $user->favOperators))))
        : [];
    $board = OperatorBoard::build($request, $favOperatorIds);

    /*Provide SEO metadata */
    $operatorNames = Operator::pluck('operatorName')->toArray();
    $SEO = array(
        "title" => "South Florida Dive Shops & Charter Boats | Divers Hub",
        "desc" => "Every scuba diving operator from Stuart to Key West, including Miami, Fort Lauderdale, Palm Beach and the Keys: boats, schedules and the sites they run.",
        "keywords" => implode(', ', $operatorNames),
        "canonical" => route("Operators"),
    );

    return view('pages.Operators', ['board' => $board, 'SEO' => $SEO, 'mapboxToken' => 'pk.eyJ1IjoicHN0cmlrYSIsImEiOiJjbHZsc2p2bXcyY240MmtuMDcydHJzd2UxIn0.KBf79cvk47WseBc9rNu6gQ']);

    }

    public function toggleFav($id) {
        $user = User::findorFail(auth()->user()->id);
        $favOperators = explode(',', $user->favOperators);
        if(in_array($id, $favOperators)) {
            Log::debug("found fav operator in index: " . str(array_search($id, $favOperators)));
            unset($favOperators[array_search($id, $favOperators)]);
            $user->favOperators = implode(', ', $favOperators);
            \App\Support\ShopEvents::record((int) $id, \App\Support\ShopEvents::FAVORITE_OFF);
        } else {
            Log::debug("Operator not in favs");
            $user->favOperators .= ', ' . str($id);
            \App\Support\ShopEvents::record((int) $id, \App\Support\ShopEvents::FAVORITE_ON);
        }

        $user->save();

        return redirect()->back();
    }
    public function getWaivers() {

        $operators = Operator::all();

        /*Provide SEO metadata */
        $SEO = array(
            "title" => "Online Dive Waivers | Divers Hub",
            "desc" => "Sign your liability waiver online before you show up at the boat - direct links for every South Florida dive operator that offers one.",
            "canonical" => route("Waivers"),
        );

        return view('pages.Waivers', compact('operators', 'SEO'));

        }

    /**
     * A short, fixed-domain redirect to an operator's own waiver link
     * (route('waiver.redirect', $operator->id) -> /w/{id}). Exists so a
     * WhatsApp template's "Sign Waiver" button can point somewhere -
     * WhatsApp's dynamic URL buttons only allow a fixed base domain with a
     * variable suffix, and operator waiver links live on the operators'
     * own separate domains (see SendGroupDiveReminders' WhatsApp reminder
     * and its "trip_reminder_3_with_waiver" Content template), so the
     * button can't link straight to the operator's site. Also just a
     * clean short link in its own right.
     */
    public function redirectToWaiver($operatorId)
    {
        $operator = Operator::find($operatorId);

        // The shop's own waiver link, when it has set one in the shop portal.
        $ownWaiver = $operator ? \App\Support\HomeShop::profileValue((int) $operator->id, 'waiver_link') : null;
        if ($operator && $ownWaiver) {
            $operator->waiverLink = $ownWaiver;
        }

        if (!$operator || !$operator->waiverLink) {
            return redirect()->route('Waivers');
        }
        \App\Support\ShopEvents::record((int) $operator->id, \App\Support\ShopEvents::WAIVER_CLICK);

        return redirect()->away($operator->waiverLink);
    }

    public function showHealth() {
        $operators = Operator::whereNotNull('_ver')->get()->sortBy('operatorName');
        $notScrapping = Operator::whereNull('_ver')->get()->sortBy('operatorName');
        // Argentina locations are out of scope for this platform for now.
        $weatherLocations = WeatherLocation::whereNotIn('short', \App\Support\Coast::all()['argentina']['codes'])->get();

        // Top-of-page summary (2026-09-11): a glance at the whole crawler fleet
        // before scrolling into the per-operator tables below.
        $now = Carbon::now('UTC');
        $running = 0; $waiting = 0; $okRecent = 0; $errored = 0;
        $erroredOperators = [];
        foreach ($operators as $operator) {
            $status = \App\Support\OperatorHealth::status($operator->_status, $operator->_updatedCount);
            switch ($status['code']) {
                case -1:
                    $running++;
                    break;
                case -2:
                    $waiting++;
                    break;
                case 0:
                    if (Carbon::parse((string) $operator->_lastUpdate, 'UTC')->gte($now->copy()->subDay())) {
                        $okRecent++;
                    }
                    break;
                case 1:
                case 2:
                case 3:
                    $errored++;
                    $erroredOperators[] = $operator->operatorName;
                    break;
            }
        }

        $wxTotal = $weatherLocations->count();
        $wxOkRecent = $weatherLocations->filter(function ($loc) use ($now) {
            if ((string) $loc->_status !== '1') {
                return false;
            }
            return Carbon::parse((string) $loc->_lastUpdated, 'UTC')->gte($now->copy()->subHour());
        })->count();

        $summary = [
            'running'          => $running,
            'waiting'          => $waiting,
            'okRecent'         => $okRecent,
            'errored'          => $errored,
            'erroredOperators' => $erroredOperators,
            'notScrapping'     => $notScrapping->count(),
            'wxOkRecent'       => $wxOkRecent,
            'wxTotal'          => $wxTotal,
            'wxPercent'        => $wxTotal > 0 ? round($wxOkRecent / $wxTotal * 100) : 0,
        ];

        return view('pages.PlatformHealth', compact('operators', 'weatherLocations', 'notScrapping', 'summary'));
    }
}
