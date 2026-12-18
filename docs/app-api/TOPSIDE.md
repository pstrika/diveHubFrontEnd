# Read-only routes for Topside, version 2

For Pablo. Written 2026-12-18 on branch `ccr-0dc60e52-ct96hm`, which is `main` at 12.39.3 plus this. It replaces the first version of this page (five routes, the same day).

Topside is the booking and back office software for dive operators (shops, and charter boats with no shop). When an operator sets it up, Topside asks Divers Hub what we already list for that operator, so its staff confirm boats, departures and dive sites instead of typing them. These routes are what it asks. They only read.

The contract both sides are built to is `docs/divers-hub-api.md` in the Topside repository. This page says the same thing from our side, plus how it is built here.

## What changed from version 1, and why

Version 1 grouped an operator's trips by name. Reading real public pages showed that does not work: a trip's name here is the day's destination ("Crab Cove Reef 60' / Sand Remo Reef 60'"), so Dixie Divers had 65 names across 92 trips and almost every trip looked like a one-off. What repeats is the departure: a time on a boat.

| | Version 1 | Version 2 |
|---|---|---|
| Regular trips | `trip-patterns`, grouped by name | `departures`, grouped by time and boat. `trip-patterns` is removed |
| Listed trips | not sent | `trips`, one by one, each with the dive sites we have linked it to |
| Dive sites | search by name only | search, by ids, and one site in full |
| Addresses in answers | the host that answered (a test slot handed out test slot addresses) | always the public address |
| Photos | oldest first, camera original when no copy existed | the site's chosen photo first, never the original |
| Trip to boat | by the name the crawler read | by `trips.boatId`, then by name |
| Unknown time (`00:00`) | sent as midnight | sent as `null` |
| Token | from cached config | read from the environment on every request |
| Request limit | the shared 60 a minute | its own, 600 a minute per token |
| Operators it may read | all | all, or only the ids on an optional list |

## What this adds

- Eight `GET` routes under `/api/topside`. Nothing writes. A test runs every route and fails if anything other than a `select` reaches the database.
- No migration. No change to any existing page or route.
- **Off until a token is set.** With `TOPSIDE_API_TOKEN` unset every route answers 404, so deploying this changes nothing.

Files:

| File | What it is |
|---|---|
| `app/Http/Controllers/Api/TopsideController.php` | The eight routes |
| `app/Http/Middleware/TopsideToken.php` | The token check |
| `app/Support/TopsideSettings.php` | Reads the token and the allow list |
| `app/Support/TopsideUrls.php` | Builds every address that is sent |
| `app/Support/TopsidePhotoFolders.php` | Says which web-size copies of site photos are on disk, without asking about every file |
| `app/Support/TopsideDepartures.php` | Works out departures from trips. No database, so it is unit tested as is |
| `routes/api.php` (end of file) | The route group |
| `app/Providers/RouteServiceProvider.php` | The `topside` request limit |
| `config/services.php` | The `topside` entry |
| `app/Http/Kernel.php` | The `topside` middleware name (unchanged from version 1) |

`app/Support/TopsideTripPatterns.php` and its test are gone.

## Turning it on

Set these as **App Service application settings** (on the slot, later on production):

| Setting | Purpose |
|---|---|
| `TOPSIDE_API_TOKEN` | The shared token. Unset means every route answers 404 |
| `TOPSIDE_PUBLIC_URL` | Optional. The address put in every answer. Default `https://divers-hub.com` |
| `TOPSIDE_ALLOWED_OPERATOR_IDS` | Optional. A comma list of operator ids, for example `12,44`. When set, the operator routes answer 404 for any other operator |

Generate the token once, for example with `openssl rand -hex 32`, and give the same value to Topside as `DiversHub:Token`. It is a secret: not in the repository, not in chat.

### How the settings are read, exactly

- **`TOPSIDE_API_TOKEN` and `TOPSIDE_ALLOWED_OPERATOR_IDS` are read with `env()` on every request**, the same way `CronController` reads `CRON_SECRET`. They are not read from `config()`. Production caches its config when it deploys (`/cron/optimize-cache`), so a `config()` value would stay whatever the setting was at that moment, and changing or removing the setting would do nothing until the next rebuild. Read this way, a change takes effect on the next request. To cut Topside off, change or remove the token. No rebuild is needed.
- **This means the two settings must be real application settings.** With config cached, Laravel does not read the `.env` file at all, so a token that exists only in a `.env` file on the server is not seen and the routes stay off. That is deliberate: the safe failure is "off".
- **`TOPSIDE_PUBLIC_URL` is read through `config('services.topside.public_url')`**, so on production a change to it needs the usual cache rebuild. It is not a secret and should never need to change. A value that is not an `http` or `https` address is ignored and the default is used.
- **Automated tests are the one exception.** When the app runs under PHPUnit the token and the allow list come from `config('services.topside.token')` and `config('services.topside.allowed_operator_ids')`, and the environment is ignored. That is why those two keys are still in `config/services.php`. It also means a `TOPSIDE_API_TOKEN` in a developer's `.env` cannot make the "off until a token is set" test pass by accident.

What was checked: on a local server with config cached, the token frozen in the cache was refused (401), a different token given in the environment was accepted (200), and with the environment value removed every route answered 404. What was not checked: the slot and production themselves. The cron routes already rely on application settings reaching PHP as environment values, so I expect the same here, but the first call on the slot is the real check.

## Who can call it

Only a caller that sends `Authorization: Bearer <the token>`. It is one machine token held by Topside's server. It is not a user login and opens nothing outside these routes.

- No token set here: 404 on every route (a short JSON answer, not the public "page not found" page).
- Missing or wrong token: 401.
- Anything but `GET`: 405.

### Request limit

The routes are taken out of the shared `throttle:api` limit (60 a minute per address) and have their own, `throttle:topside`:

- A call with the right token counts against that token: **600 a minute**. Every operator using Topside reaches us from Topside's one server, so a limit per address would have them slow each other down.
- Any other call (no token, wrong token) counts against its address: **60 a minute**, in a separate count. Refused calls can never use up Topside's allowance, and guessing a token is slow.

## The routes

Every answer is JSON with snake_case names. A missing value is `null`, never an empty string.

| Route | Returns |
|---|---|
| `GET /api/topside/ping` | `{ "ok": true, "service": "divers-hub", "api": 2, "public_url": "https://divers-hub.com" }`. Lets Topside tell "connected" from "wrong address" from "not switched on" |
| `GET /api/topside/operators?search=dixie` | Up to 20 operators whose listed name, or the name they set for themselves in the shop portal, contains the text. At least two characters. Each: `id`, `name`, `city`, `state`, `logo_url`, `url` |
| `GET /api/topside/operators/{id}` | One operator in full, see below |
| `GET /api/topside/operators/{id}/boats` | Its boats: `id`, `name`, `type`, `capacity`, `tec_capacity`, `manufacturer`, `length_ft`, `beam_ft`, `photo_url` |
| `GET /api/topside/operators/{id}/departures?days=60` | Its regular departures, worked out from its trips from `days` back to `days` ahead (7 to 180, default 60) |
| `GET /api/topside/operators/{id}/trips?from=2026-12-18&to=2027-02-16` | Its listed trips one by one. Default today to 60 days ahead. At most 120 days and 1500 trips |
| `GET /api/topside/sites?search=captain` | Up to 20 visible sites by name or other name, names that start with the text first. Site summaries |
| `GET /api/topside/sites?ids=311,87` | The visible sites with those ids, in the order asked, at most 50. Site summaries |
| `GET /api/topside/sites/{id}` | One site in full, as `{ "site": { ... } }`. 404 when it does not exist or is hidden |

### Operator

```json
{ "operator": {
  "id": 12, "name": "Dixie Divers", "description": "plain text, at most 1500 characters",
  "street": "455 S Federal Hwy", "city": "Deerfield Beach", "state": "FL", "zip": "33441", "country": "USA",
  "area": "Deerfield Beach",
  "phone": "(954) 420-0009", "email": "...", "website": "https://...", "waiver_link": "https://...",
  "marina_address": null, "marina_address_alt": null, "hours": "[{\"day\":\"Mon\",\"hours\":\"8 - 18:30\"}]",
  "logo_url": "https://divers-hub.com/assets/img/operators/...png", "url": "https://divers-hub.com/OperatorDetails/dixie-divers",
  "fills": { "air": true, "nitrox": true, "trimix": false, "o2": false },
  "technical": true,
  "trip_prices": [ { "type": "Recreational - 2 Tank", "price": 85 } ],
  "home_shop_code": "ABC12345"
} }
```

- What the operator corrected about itself in the shop portal wins over the scraped row, the same as on its public page: name, phone, email, website, marina addresses, waiver link, fills, description and trip prices from `operator_profiles`, and the address and hours of its storefront from `operator_locations`. This is laid over in memory and never saved. A test checks the scraped row is untouched afterwards.
- `description` is `operator_profiles.description` when set, else `operators.desc` with any markup removed.
- `area` is the full name of the operator's coast code (`operators.location`) from `weatherlocations`, the name the site pages print. When that table has no row for the code it falls back to `App\Support\SiteLocations::name`.
- `hours` is the stored text as it is (a JSON list of day and hours). Topside decides how to show it.
- `trip_prices` is `operators.tripPrice` (or the operator's own list) turned into a list of type and whole price. A row with no type or no number is left out.
- `home_shop_code` is the operator's active `/go/` code. The code made for its website is preferred, since a booking page is a website. Failing that, its oldest active code.

### Departures

```json
{ "from": "2026-10-19", "to": "2027-02-16", "trips_read": 212,
  "departures": [ {
    "departure_time": "08:30", "check_in_time": "07:45",
    "boat_id": 105, "boat_name": "Lady Go Diver",
    "price": 85, "trip_type": "Recreational - 2 Tanks",
    "occurrences": 20, "first_date": "2026-12-19", "last_date": "2027-02-21",
    "weekdays": { "mon": 0, "tue": 0, "wed": 0, "thu": 0, "fri": 0, "sat": 10, "sun": 10 },
    "names_distinct": 17,
    "sample_names": [ { "name": "Double Reef Dives 60'-80'", "count": 3 } ]
  } ] }
```

- One entry per time and boat, most frequent first.
- `price`, `trip_type` and `check_in_time` are the most common values in the group. A tie goes to the value that sorts first, so the answer never flips between calls.
- The same trip listed twice for one date, time and boat counts once, when the boat is known. Names are compared trimmed and without case. Alike trips that name no boat are all counted, because they may be two boats. The trips route follows the same rule, so over the same days the two routes count the same trips.
- `sample_names` holds up to five of the group's trip names, most used first.

### Trips

```json
{ "from": "2026-12-18", "to": "2027-02-16", "count": 92, "truncated": false,
  "trips": [ {
    "date": "2026-12-19", "departure_time": "08:30", "check_in_time": "07:45",
    "name": "Dixie Devil Reef 60' / Razzle Dazzle Reef 60'",
    "boat_id": 105, "boat_name": "Lady Go Diver",
    "price": 85, "trip_type": "Recreational - 2 Tanks", "tags": null, "free_spots": 27,
    "site_ids": [ 311, 87 ], "sites_confirmed": true
  } ],
  "sites": [ { "one site summary for every id in site_ids": "see below" } ] }
```

- Trip ids are not sent. The crawlers reload trips and their ids change.
- `site_ids` comes from `trips.siteId` (the comma list). `sites_confirmed` is true when `trips.siteIdStatus` is `confirmed`, false when it is `suggested` or there are no sites.
- A hidden or deleted site is dropped from `site_ids`, so every id sent has a summary in `sites`.
- `free_spots` is `trips.tripFreeSpots` as a number. The crawler's `1000` ("available, no number given") is sent as `null`.
- A price of 0 is sent as `null`, as the trip page hides it.
- Two rows alike (same date, time, boat and name) are sent once when the boat is known. Two rows alike that name no boat are both sent, because they may be two boats.
- Dates that are missing, not real (`2026-02-31`) or nowhere near now fall back to the defaults. A window longer than 120 days is cut to 120. The answer always says which `from` and `to` it used. `truncated` is true when more than 1500 trips were in the window.

### Site summary and site detail

```json
{ "id": 87, "name": "Captain Dan", "also_known_as": "cap dan,capt dan", "type": "wreck", "city": "Pompano Beach",
  "max_depth_ft": 110, "avg_depth_ft": 85, "level": 1, "level_name": "Advanced Open Water", "access": "Hot Drop",
  "description": "plain text, at most 400 characters", "url": "https://divers-hub.com/SiteDetails/captain-dan",
  "photos": [ { "id": 901, "url": "https://divers-hub.com/assets/img/sites/web/x.webp",
                "thumb_url": "https://divers-hub.com/assets/img/sites/web/thumb/x.webp",
                "credit": "Pablo Strika", "caption": "The wheelhouse", "is_hero": true } ] }
```

The detail is the summary with the full description (at most 4000 characters, paragraphs kept), up to 12 photos, and:

```json
{ "route": "plain text or null", "conditions": "plain text or null", "history": "plain text or null",
  "wreck": { "ship_type": "Buoy Tender", "length_ft": 170, "beam_ft": 32, "sunk": "February 20, 1990" },
  "rating": 4.5, "votes": 2, "latitude": 26.218867, "longitude": -80.066133 }
```

- `level` is 0 to 4, the same scale as a diver's level (`App\Support\DiveLevel`).
- `city` is the full name of the site's coast code, found the same way as an operator's `area`.
- `description`, `route`, `conditions` and `history` are the Quill Delta columns turned into plain text by the model's own `getPlainText*` helpers, then cut at a word and ended with `...` when too long. `route`, `conditions` and `history` are cut at 4000 characters too.
- `history` is sent for wrecks only, as the site page prints it for wrecks only.
- `wreck` is sent for wrecks that have at least one of the four facts. `sites.wreckData` is written for reefs too, with empty values, and that is sent as `null`.
- `rating` is `null` when nobody has rated the site.
- A site search also takes `type=` (wreck, reef and so on) and `offset=` for the next 20, and both site list answers carry `"more": true` when a search has more to give. These three are additions the contract does not have. Topside can ignore them.

## Rules that hold on every route

**Addresses.** Every address in an answer is built by `App\Support\TopsideUrls` from `services.topside.public_url`, never from `asset()` or `route()`, which use the host of the request. Topside stores these addresses and shows them to an operator's customers, so a call to the test slot must still hand out `https://divers-hub.com/...`. A logo or boat photo stored with a host in front keeps only its path. Spaces in a file name are written as `%20`.

**Photos.** Only the curated `photos` table, never divers' uploads (`diver_photos`). The order is the one the site page uses: the site's chosen photo first (`sites.heroPhotoId`, through `Photo::scopeHeroFirst`), then oldest first. Each has `id`, `url` (the copy up to 1600 px wide), `thumb_url` (up to 480 px), `credit`, `caption` (the `photos.desc` column) and `is_hero`. The file names follow `App\Support\SitePhoto` (same folders, same stem rule). The one difference is that **a photo with no web-size copy on this server's disk is left out**. `SitePhoto::web()` falls back to the camera original, many of which are over 10 MB, and Topside would put that on a booking page.

How the disk is asked (`App\Support\TopsidePhotoFolders`, one for each answer): the first 24 questions ask about one file each, which covers one site's detail (12 photos in two sizes). After that the `web` and `web/thumb` folders are each read once and every later question is answered from that list. A trips answer for an operator that visits many sites used to ask the disk twice for every photo. Now it costs 24 single questions and two folder reads, however many photos it has. Nothing is kept between requests, so a new upload shows on the next call.

**Broken text.** Bytes that are not valid UTF-8 in a trip name, kind of trip or boat name are replaced with `?` on the departures route, the way the controller already cleaned text for the trips route. Such a name can no longer make departures answer with a server error.

**Unknown time.** The crawlers store `00:00` when an operator publishes no time (`App\Support\TripBoard`). `departure_time` and `check_in_time` are sent as `null` in that case, and such trips form one departure with no time.

**Boats.** A trip's boat is found by `trips.boatId` when it is a number with a `boats` row behind it, the way the trip page does. Otherwise by `trips.boatName`, when exactly one of the operator's boats has that name (as listed, or as the operator renamed it). Otherwise `boat_id` is `null` and `boat_name` is the text the crawler read. The name sent is the boat's current one with the operator's own renaming applied (`HomeShop::overlayBoats`).

**Hidden sites.** A site with `_hidden` set is never sent: not by search, not by ids, not as a detail, and not through a trip that names it.

**The allow list.** With `TOPSIDE_ALLOWED_OPERATOR_IDS` set, `operators/{id}`, `boats`, `departures` and `trips` answer 404 for any other id, and the operator search only offers the ids on the list. Sites are not restricted: they are public guide pages. A list that is set but has no usable id in it allows nobody, so a typing mistake never opens everything.

## What it does not return

Users, shop admins, invites and claims, divers' emails, anything from the logbook, divers' photos, videos and reviews, visited and wishlist rows, the "operators that dive here" list on a site (it would name an operator's competitors on its own booking page), the 3D model, best gas and Wreck Trek figures, the internal site tag, and the scrape bookkeeping columns on `operators` (`_status`, `_cron` and the rest). Only what the public operator, trip and site pages already show.

## Limits to know about

- **It does not prove who is asking for which operator.** One token reads every operator's public listing (or every operator on the allow list). Before a second operator joins Topside, linking has to require being that operator's admin here. That needs a sign-in handoff that does not exist yet. The allow list is the stopgap.
- **Photos live on each server's own disk.** A host that does not have a photo's web-size copy leaves that photo out. In the local run below, 6 of 154 photos on the public pages were not in the repository (they were uploaded on production later) and so were not sent. The test slot will behave the same for anything uploaded only on production. This is one more reason to use the slot for read tests only and point real operators at production.
- **Photo rights are not settled.** We store a free-text credit and nothing else about where a photo came from. Each photo is sent with its credit and Topside shows it. Whether the curated photos may be shown on an operator's own booking page is yours to confirm.
- **Trips are reloaded by date by the crawlers,** so a departure is a suggestion for a person at the operator to confirm. Topside never treats it as a booking.
- **Boat length and beam are sent as whole feet.** The contract's example shows whole numbers, so a beam of 14.4 ft is sent as 14. If Topside should have the decimal, both sides need to agree first.
- **The redesign slot reads the production database.** These routes only read, so running them there is safe.
- **Site search has no "near me".** Positions are stored as text, so distance would have to be worked out in PHP. Search by name only for now. The detail carries decimal latitude and longitude.
- **The guide covers South Florida.** An operator elsewhere will find few or no sites. Topside lets an operator write its own site when we have none.

## Tests

- `tests/Unit/TopsideDeparturesTest.php`: the grouping, 14 tests.
- `tests/Feature/TopsideApiTest.php`: the routes, 57 tests, against an in-memory SQLite database that stands in for the trips database, with photo files made in a temporary folder.

They cover: off without a token (even when one sits in the environment), wrong token refused on every route, only `GET`, the token and allow list read from the environment outside tests, the request limits, search by listed name and by the operator's own name, `%` treated as a plain character, the operator's corrections winning and never written back, nulls instead of empty strings, the allow list, boats found by id then name, departures by time and boat, `00:00` sent as `null`, the same trip listed twice counted once, trips with their sites, the 120 day and 1500 trip limits, hidden sites never returned by search, ids, detail or a trip, the chosen photo first, at most 4 and 12 photos, a photo with no web-size copy left out, public addresses whatever host the request came in on, the editor's starting lines not sent as text, and nothing writing. Added after the second review: trips with no boat counted the same on both routes, broken text in a trip not stopping an answer, and the photo folders read once for a large answer with the same photos sent as before.

Run with (an `APP_KEY` must be set):

```
APP_KEY=base64:$(head -c 32 /dev/urandom | base64) php vendor/bin/phpunit tests/Feature/TopsideApiTest.php
APP_KEY=base64:$(head -c 32 /dev/urandom | base64) php vendor/bin/phpunit tests/Unit/TopsideDeparturesTest.php
```

### Run on real MySQL with real data

The first version was only ever run on SQLite. This one was also run on MySQL 8.0 with the real table definitions (`database/divehub-schema.sql` plus the migrations for these tables), filled with what the public pages show for three operators on 2026-12-18: Dixie Divers, South Florida Diving HQ Pompano and Squalo Divers. That is 5 boats, 989 upcoming trips, 56 dive sites and 154 photos. The long texts were loaded exactly as the site pages carry them (the Delta JSON).

Every route was called for all three operators and all 56 sites, 130 calls, and the answers were compared with the public pages field by field: names, addresses, boats, trip counts and times, which sites each trip names, depths, levels, positions, photo order, credits and captions. A handful of the photo, logo and page addresses were then loaded from `https://divers-hub.com` and all answered 200.

What it showed:

- **The queries themselves needed no change for MySQL.** `LIKE ? ESCAPE '!'`, the "starts with" ordering, the hero-first photo join, the JSON `trip_prices` and `hours` columns and the mixed table collations all worked as written. Route caching and config caching work with these routes.
- **Every reef and "other" site still holds the new-site form's starting line as its history** ("Type history of dive site here"): 36 of the 56 sites. It would have gone to booking pages as text. The four starting lines of `new-site.blade.php` are now treated as empty, and history is sent for wrecks only.
- **An id too long to be a number answered 500.** It now answers 404.
- **Dixie Divers came out as expected:** 92 trips on one boat, departing 09:00 (48), 13:30 (23) and 08:30 (20), plus one evening cruise.
- **No call took longer than 0.08 seconds,** including 757 trips with their sites. The real `trips` table is far larger than this sample, so that number says little about production. The trips query filters on the two columns of the existing `(date, operatorId)` index. On a sample this small MySQL chose to read the whole table instead, so the index was not exercised.

Not checked on MySQL: the production data itself. The sample has no operator that renamed itself, no boat correction, no hidden site and no `00:00` trip, so rows for each were added by hand, checked, and removed again.

## Changed after the second review, 2026-12-18

Three small fixes, each with tests. No route, field name or setting changed.

- **Departures count trips with no boat the way the trips route does.** Two alike rows that name no boat may be two boats, so both are counted. Before, the second was dropped from `occurrences` and the weekday counts. On the local copy this moved one departure of South Florida Diving HQ Pompano (18:30, no boat) from 46 to 92, and its departures now add up to the 462 trips listed. Dixie Divers and Squalo Divers came out the same as before.
- **Broken text in a trip name, kind of trip or boat name no longer gives a server error on departures.** It is cleaned the same way as on the other routes.
- **The trips answer no longer asks the disk about every photo.** See "Photos" above. On the local disk the three operators' trips answers are byte for byte the same as before and take the same time, about 0.05 seconds. The disk part of that is tiny either way and is in fact a little larger now: about 0.1 to 0.5 thousandths of a second for 32 to 128 single questions before, about 1 thousandth for 24 questions and two reads of folders holding about 950 files now. So this is not a gain on a local disk. It is a limit on how many times a shared disk is asked, where each question can take milliseconds. Whether the production disk is that slow has not been measured, on the slot or on production.

Topside's contract (`docs/divers-hub-api.md` in the Topside repository) still says "listed twice counts once" without "when the boat is known". It needs that one sentence.

## What a diver's profile needs next

This is a proposal for the sign-in step. **None of it is built, here or in Topside,** and nothing in the routes above sends anything about a diver.

What was decided: on 2026-12-18 Zach decided that Topside's booking form will ask for the certification a diver actually holds, from a fuller list than our five levels, and that a Divers Hub profile should be able to fill a booking form on later trips so a diver does not type it all again. It is D-105 in `docs/decisions.md` in the Topside repository, where it is marked as work in your codebase. Topside works out our level number (0 to 4) from the certification.

What we hold today: one level number per diver, `users.certLevel`, 0 to 4, the same scale as a site's level (`App\Support\DiveLevel`). It places a diver on our five steps from Open Water to Technical Hypoxic Trimix. It does not say which card they hold or who issued it.

What a profile would need to hold for a booking form to fill itself:

| What | Held today | Needed |
|---|---|---|
| Certification held | Only the level number | The certification as the card names it, for example "Advanced Open Water Diver" |
| Agency | No | Who issued it, for example PADI, SSI, NAUI or SDI/TDI |
| Card number | No | The number on the card |
| Date of birth | No | The date. Topside's booking form asks for it for each person when the operator has switched that question on |
| Phone | Yes, `users.phone`, checked by text message for US numbers | Nothing new to store. It only needs the diver's permission to be sent |

Things to settle before anyone builds it:

- **Permission.** Anything sent to an operator needs the diver's permission first. A card number and a date of birth identify a person, so the diver should see what will be sent and to which operator, be able to say no to any part, and be able to take the permission back later. Topside's side of this rule is C-2 in the same decisions file: a diver's details cross between the two systems only with their say-so, part by part.
- **One certification or several.** A diver often holds more than one card (Open Water, then Advanced, then Nitrox). The decision speaks of "the certification a diver actually holds". Whether a profile keeps one or a list is open.
- **Where it is kept.** New columns on `users` or a table of its own is yours to choose. `certLevel` should stay, since other code here reads it (`App\Support\SiteRank` and the dashboard, for example).
- **What the diver typed is not a card that was seen.** Topside's rule (D-20 in the same file) is that a screen says "card seen by" a named staff member on a date, never a bare "verified". A number a diver typed into a profile is not that.
- **Finding the diver.** Zach also said on 2026-12-18 that the booking form should find a returning diver from the email or phone number they type first. How Topside would ask us for that diver, and how we stop it being used to test whether someone has an account, is not designed.

## Not done

- No version number or release note. This branch does not touch `config/divehub.php`. Say if you want it numbered.
- Nothing is deployed and nothing is pushed. The branch has not been merged into `redesign` or `main`. The slot still runs version 1, which Topside's version 2 does not call.
- No rights marker on photos. If you want only photos you have cleared to reach booking pages, the simplest way is a yes or no column on `photos` that these routes filter on.
- No operator locations or offerings route (docks, rental and class prices from the shop portal). The contract does not ask for it yet.
