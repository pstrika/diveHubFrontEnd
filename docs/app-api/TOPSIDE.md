# Read-only routes for Topside

For Pablo. Written 2026-12-18 on branch `ccr-0dc60e52-ct96hm`, which is `main` at 12.39.3 plus this.

Topside is the dive shop back office. When a shop sets it up, Topside asks Divers Hub what we already list for that shop, so the shop confirms its boats and weekly trips instead of typing them. These five routes are what it asks.

## What this adds

- Five `GET` routes under `/api/topside`. Nothing writes.
- No migration. No change to any existing page or route.
- **Off until a token is set.** With `TOPSIDE_API_TOKEN` unset, every route answers 404, so deploying this changes nothing.

Files: `app/Http/Controllers/Api/TopsideController.php`, `app/Http/Middleware/TopsideToken.php`, `app/Support/TopsideTripPatterns.php`, the route group at the end of `routes/api.php`, one entry in `config/services.php`, one alias in `app/Http/Kernel.php`.

## Turning it on

Set one app setting on the slot (and later on production):

```
TOPSIDE_API_TOKEN=<a long random string>
```

Generate it once, for example with `openssl rand -hex 32`. Give the same value to Topside as `DiversHub:Token`. It is a secret: not in the repository, not in chat. To turn the routes off again, remove the setting. To cut Topside off, change it.

The deploy clears the cached config, so the setting is read fresh.

## Who can call it

Only a caller that sends `Authorization: Bearer <the token>`. It is one machine token held by Topside's server. It is not a user login, and it opens nothing outside these routes. The routes sit in the `api` group, so the usual 60 requests a minute applies.

## The routes

| Route | Returns |
|---|---|
| `GET /api/topside/operators?search=heron` | Up to 20 shops whose name contains the text: id, name, city, state, logo, page address. Needs two characters. |
| `GET /api/topside/operators/{id}` | One shop: name, address, phone, email, website, waiver link, marina addresses, hours, logo, which gases it fills, and its active `/go/` code if it has one. |
| `GET /api/topside/operators/{id}/boats` | The shop's boats: name, type, capacity, technical capacity. |
| `GET /api/topside/operators/{id}/trip-patterns?days=60` | The shop's trips from `days` back to `days` ahead (7 to 180), grouped into patterns. |
| `GET /api/topside/sites?search=wreck` | Up to 20 visible dive sites by name or other name: type, depths in feet, level (0 to 4, the same scale as a diver's level) with its name, a plain description of up to 400 characters, position, page address, and up to four photos each with its credit. |

What a shop corrected about itself in the shop portal wins over the scraped row, the same as on its public page (`operator_profiles`, `operator_boat_overrides`). That is laid over in memory and never saved.

A trip pattern is the same trip name, departure time, boat, price and type. Each comes back with how many dates it was seen on, the first and last date, and a count per weekday:

```json
{
  "from": "2026-10-19", "to": "2027-02-16", "trips_read": 212,
  "patterns": [
    {
      "trip_name": "Morning 2-Tank Reef", "departure_time": "08:00", "check_in_time": "07:30",
      "boat_name": "Lady Go Diver", "price": 95, "trip_type": "reef", "tags": "reef",
      "occurrences": 34, "first_date": "2026-10-22", "last_date": "2027-02-14",
      "weekdays": {"mon": 0, "tue": 0, "wed": 0, "thu": 8, "fri": 8, "sat": 9, "sun": 9}
    }
  ]
}
```

Names are compared trimmed and without case. The same trip scraped twice for one date counts once.

## What it does not return

Users, shop admins, emails of divers, anything from the logbook, and the scrape bookkeeping columns on `operators` (`_status`, `_cron` and the rest). Only what the public shop and site pages already show.

## Limits to know about

- **It does not prove who is asking for which shop.** Any holder of the token can read any shop's public listing. That is acceptable while Topside has one shop. Before a second shop joins Topside, linking a shop has to require being that shop's admin here, which needs a sign-in handoff that does not exist yet.
- **Trips are reloaded by date by the crawlers,** so a pattern is a suggestion for a person at the shop to confirm. Topside never treats it as a booking.
- **The redesign slot reads the production database.** These routes only read, so running them there is safe.
- **Photos carry a credit.** Topside is expected to show the credit wherever it shows the photo. Whether the photos we hold may be shown on a shop's own booking page is a question for Pablo: I do not know what terms they were collected under.
- **Site search has no "near me" yet.** Positions are stored as text, so distance would have to be worked out in PHP. Search by name only for now.

## Tests

- `tests/Unit/TopsideTripPatternsTest.php`: the grouping, 7 tests.
- `tests/Feature/TopsideApiTest.php`: the routes, 14 tests, against an in-memory database that stands in for the trips database. Covers: off without a token, wrong token refused, POST and DELETE refused, search, `%` treated as a plain character, the shop's own corrections winning and never being written back, another shop's boats and trips never leaking, the `days` limits, hidden sites never returned.

Run with `php vendor/bin/phpunit tests/Unit/TopsideTripPatternsTest.php` and `php vendor/bin/phpunit tests/Feature/TopsideApiTest.php` (an `APP_KEY` must be set).

They were run on SQLite, not MySQL. The queries are plain Eloquent plus one `LIKE ? ESCAPE '!'`, which is standard, but the first call on the slot is the real check.

## Not done

- No version number or release note. This branch does not touch `config/divehub.php`. Say if you want it numbered.
- Nothing is deployed. The branch has not been merged into `redesign` or `main`.
