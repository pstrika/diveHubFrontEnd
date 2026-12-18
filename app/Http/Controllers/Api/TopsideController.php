<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Boat;
use App\Models\Operator;
use App\Models\OperatorProfile;
use App\Models\Photo;
use App\Models\ReferralCode;
use App\Models\Site;
use App\Models\Trip;
use App\Support\DiveLevel;
use App\Support\HomeShop;
use App\Support\SitePhoto;
use App\Support\TopsideTripPatterns;
use Illuminate\Http\Request;

/**
 * Read-only data for Topside, the dive shop back office (docs/app-api/TOPSIDE.md).
 *
 * Lets a shop setting up Topside start from what Divers Hub already lists
 * for it: its details, boats and repeating trips, plus dive sites to pick
 * from. Every route here is a GET. Nothing in this controller writes.
 *
 * Guarded by the TopsideToken middleware. Only what the public shop and
 * site pages already show is returned: no users, no admins, no scrape
 * internals.
 */
class TopsideController extends Controller
{
    /** GET /api/topside/operators?search= - shops by name, for "which shop are you". */
    public function operators(Request $request)
    {
        $search = trim((string) $request->query('search'));
        if (mb_strlen($search) < 2) {
            return response()->json(['operators' => []]);
        }

        $operators = Operator::whereRaw("operatorName LIKE ? ESCAPE '!'", ['%' . self::escapeLike($search) . '%'])
            ->orderBy('operatorName')
            ->take(20)
            ->get(['id', 'operatorName', 'slug', 'cityAddress', 'stateAddress', 'logoUrl'])
            ->map(fn (Operator $o) => [
                'id' => (int) $o->id,
                'name' => $o->operatorName,
                'city' => $o->cityAddress,
                'state' => $o->stateAddress,
                'logo_url' => self::assetUrl($o->logoUrl),
                'url' => self::operatorUrl($o),
            ])->values();

        return response()->json(['operators' => $operators]);
    }

    /** GET /api/topside/operators/{id} - one shop's public details. */
    public function operator(int $id)
    {
        $o = Operator::find($id);
        if (!$o) {
            return response()->json(['message' => 'Not found.'], 404);
        }
        $this->overlayShopsOwnDetails($o);

        return response()->json(['operator' => [
            'id' => (int) $o->id,
            'name' => $o->operatorName,
            'street' => $o->streetAddress,
            'city' => $o->cityAddress,
            'state' => $o->stateAddress,
            'zip' => $o->zipAddress,
            'phone' => $o->phone,
            'email' => $o->email,
            'website' => $o->webSite,
            'waiver_link' => $o->waiverLink,
            'marina_address' => $o->marinaAddress,
            'marina_address_alt' => $o->marinaAddressAlt,
            'hours' => $o->hourOfOperation,
            'logo_url' => self::assetUrl($o->logoUrl),
            'url' => self::operatorUrl($o),
            'fills' => [
                'air' => self::flag($o->onSiteFillAir),
                'nitrox' => self::flag($o->onSiteFillNitrox),
                'trimix' => self::flag($o->onSiteFillTrimix),
                'o2' => self::flag($o->onSiteFillO2),
            ],
            'home_shop_code' => $this->homeShopCode((int) $o->id),
        ]]);
    }

    /** GET /api/topside/operators/{id}/boats - with the shop's own corrections laid over. */
    public function boats(int $id)
    {
        if (!Operator::whereKey($id)->exists()) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $boats = HomeShop::overlayBoats(Boat::where('operatorId', $id)->orderBy('name')->get())
            ->map(fn ($b) => [
                'id' => (int) $b->id,
                'name' => $b->name,
                'type' => $b->type,
                'capacity' => $b->capacity !== null ? (int) $b->capacity : null,
                'tec_capacity' => $b->tec_capacity !== null ? (int) $b->tec_capacity : null,
            ])->values();

        return response()->json(['boats' => $boats]);
    }

    /**
     * GET /api/topside/operators/{id}/trip-patterns?days=60
     *
     * The shop's listed trips from `days` back to `days` ahead, grouped
     * into repeating patterns. Trips are scraped and reloaded by date, so
     * a pattern is a suggestion for a person to confirm, never a booking.
     */
    public function tripPatterns(Request $request, int $id)
    {
        if (!Operator::whereKey($id)->exists()) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $days = max(7, min(180, (int) $request->query('days', 60)));
        $from = now()->subDays($days)->toDateString();
        $to = now()->addDays($days)->toDateString();

        $rows = Trip::where('operatorId', $id)
            ->whereBetween('date', [$from, $to])
            ->get(['date', 'tripName', 'boatName', 'departureTime', 'checkInTime', 'tripPrice', 'tripType', 'tags'])
            ->map(fn ($t) => $t->getAttributes())
            ->all();

        return response()->json([
            'from' => $from,
            'to' => $to,
            'trips_read' => count($rows),
            'patterns' => TopsideTripPatterns::group($rows),
        ]);
    }

    /** GET /api/topside/sites?search= - dive sites by name, depths in feet. */
    public function sites(Request $request)
    {
        $search = trim((string) $request->query('search'));
        if (mb_strlen($search) < 2) {
            return response()->json(['sites' => []]);
        }
        $like = '%' . self::escapeLike($search) . '%';

        $sites = Site::where(fn ($q) => $q->where('_hidden', 0)->orWhereNull('_hidden'))
            ->where(fn ($q) => $q->whereRaw("name LIKE ? ESCAPE '!'", [$like])->orWhereRaw("aka LIKE ? ESCAPE '!'", [$like]))
            ->orderBy('name')
            ->take(20)
            ->get();
        $photos = $this->photosFor($sites->pluck('id')->all());

        $sites = $sites->map(fn (Site $s) => [
                'id' => (int) $s->id,
                'name' => $s->name,
                'also_known_as' => $s->aka ?: null,
                'type' => $s->type,
                'max_depth_ft' => $s->maxDepth !== null ? (int) $s->maxDepth : null,
                'avg_depth_ft' => $s->avgDepth !== null ? (int) $s->avgDepth : null,
                // 0 to 4, the same scale as a diver's level (App\Support\DiveLevel).
                'level' => DiveLevel::isValid($s->level) ? (int) $s->level : null,
                'level_name' => DiveLevel::isValid($s->level) ? DiveLevel::name($s->level) : null,
                'description' => self::shortText($s->getPlainTextDesc()),
                'latitude' => $s->decimalLatitude(),
                'longitude' => $s->decimalLongitude(),
                'url' => $s->publicUrl(),
                'photos' => $photos[(int) $s->id] ?? [],
            ])->values();

        return response()->json(['sites' => $sites]);
    }

    /**
     * Up to four photos per site, each with the credit we hold for it.
     * A caller that shows a photo must show its credit with it.
     *
     * @return array<int, array<int, array<string, ?string>>> keyed by site id
     */
    private function photosFor(array $siteIds): array
    {
        if (!$siteIds) {
            return [];
        }
        try {
            $rows = Photo::whereIn('siteId', $siteIds)->orderBy('id')->get(['siteId', 'file', 'desc', 'credit']);
        } catch (\Throwable $e) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            $siteId = (int) $row->siteId;
            if (!$row->file || count($out[$siteId] ?? []) >= 4) {
                continue;
            }
            $out[$siteId][] = [
                'url' => SitePhoto::web($row->file),
                'thumb_url' => SitePhoto::thumb($row->file),
                'credit' => $row->credit ?: null,
                'description' => $row->desc ?: null,
            ];
        }
        return $out;
    }

    /**
     * What the shop has corrected about itself in the shop portal wins over
     * what we scraped, the same as on its public page. In memory only.
     */
    private function overlayShopsOwnDetails(Operator $o): void
    {
        try {
            $profile = OperatorProfile::where('operator_id', $o->id)->first();
        } catch (\Throwable $e) {
            $profile = null; // table not there yet on this database
        }
        if (!$profile) {
            return;
        }
        foreach ([
            'display_name' => 'operatorName', 'phone' => 'phone', 'email' => 'email', 'website' => 'webSite',
            'marina_address' => 'marinaAddress', 'marina_address_alt' => 'marinaAddressAlt', 'waiver_link' => 'waiverLink',
        ] as $from => $to) {
            if (!empty($profile->{$from})) {
                $o->setAttribute($to, $profile->{$from});
            }
        }
        foreach (['fill_air' => 'onSiteFillAir', 'fill_nitrox' => 'onSiteFillNitrox', 'fill_trimix' => 'onSiteFillTrimix', 'fill_o2' => 'onSiteFillO2'] as $from => $to) {
            if ($profile->{$from} !== null) {
                $o->setAttribute($to, (int) $profile->{$from});
            }
        }
        $o->syncOriginal();
    }

    /** The shop's active /go/{code}, if it has one. A diver who signs up through it gets this shop as home shop. */
    private function homeShopCode(int $operatorId): ?string
    {
        try {
            return ReferralCode::where('operator_id', $operatorId)->where('is_active', true)->orderBy('id')->value('code');
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function operatorUrl(Operator $o): string
    {
        return route('OperatorDetails', ['id' => $o->slug ?: $o->id]);
    }

    private static function assetUrl(?string $path): ?string
    {
        return $path ? asset('assets') . $path : null;
    }

    /** Plain text, one paragraph, at most 400 characters, cut at a word. Null when there is nothing. */
    private static function shortText(?string $text): ?string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) $text)));
        if ($text === '') {
            return null;
        }
        if (mb_strlen($text) <= 400) {
            return $text;
        }
        $cut = mb_substr($text, 0, 400);
        $space = mb_strrpos($cut, ' ');
        return rtrim($space > 200 ? mb_substr($cut, 0, $space) : $cut, " ,.;:") . '...';
    }

    private static function flag($value): ?bool
    {
        return $value === null ? null : (bool) $value;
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
