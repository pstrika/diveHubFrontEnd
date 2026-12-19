# Sign in with Divers Hub on Topside booking pages

The Divers Hub half of "Sign in with Divers Hub" on an operator's Topside booking page. Written 2026-12-19 with the code on branch `dh-signin`.

A diver on a Topside booking page presses "Sign in with Divers Hub". Divers Hub has them sign in (password, Google or Apple, as today), shows one screen saying what will be shared with this operator for this booking, and sends them back. Topside's server then collects what they agreed to share with a one-time code. The diver never gets a Topside account. Booking never needs a Divers Hub account: a guest books exactly as before.

**Off by default.** Until the settings below are set, every route here answers 404, and nothing else in Divers Hub changes.

## What is in this change

| File | What |
|---|---|
| `routes/web.php` (one block after `POST sign-in`), `routes/api.php` (one block after the Topside read routes) | The four routes |
| `app/Http/Middleware/TopsideSignInGate.php` (alias `topside.signin`) | 404 while off; checks the signed address; sends anyone without a real account to sign in; checks the exchange signature |
| `app/Http/Controllers/TopsideSignInController.php` | The consent screen, Share, No thanks, "Not you?" |
| `app/Http/Controllers/Api/TopsideSignInApiController.php` | The exchange. Kept out of `Api\TopsideController`, whose routes only read |
| `app/Support/TopsideSignInSettings.php`, `TopsideSignature.php`, `TopsideAuthorizeRequest.php`, `TopsideSignInPages.php` | Settings, signatures, the held request, page headers |
| `app/Models/TopsideSignInCode.php`, `TopsideDiverRef.php`, `TopsideShare.php` | The three new tables |
| `app/Listeners/RecordSignInTime.php` (registered in `EventServiceProvider`) | Writes `login_at` into the session on every real sign-in |
| `database/migrations/2026_12_19_000000_create_topside_signin_tables.php` | Adds three tables. Changes nothing existing |
| `resources/views/topside/*.blade.php` | The consent screen and the "did not work" page |
| `app/Http/Controllers/Api/TopsideController.php` | `ping` adds `signin_client` |
| `app/Support/AccountDeleter.php` | Deleting an account deletes its rows in the three new tables |
| `app/Http/Middleware/LogSlowRequests.php` | Never logs the query of a `topside/*` address beside a user id |
| `config/services.php` | `topside_signin` block, read by tests only |
| `tests/Feature/TopsideSignInTest.php` | The tests for this feature |

## Settings

Read from the environment on every request (not from the config cache), like `TOPSIDE_API_TOKEN`. Removing `TOPSIDE_SIGNIN_SECRET` switches the feature off at once.

| Setting | Value | If wrong or unset |
|---|---|---|
| `TOPSIDE_SIGNIN_SECRET` | A random value of at least 32 characters, shared with the matching Topside site (`DiversHub:SignIn:Secret` there). **Different on the slot and on production.** | Off. A value shorter than 32 characters counts as unset |
| `TOPSIDE_SIGNIN_CLIENT` | `topside-test` on the redesign slot, `topside` on production | Off for anything else |
| `TOPSIDE_SIGNIN_RETURN_URL` | The one address divers go back to, compared exactly. Production: `https://topsidedive.com/divershub/return` (assumed, not confirmed). Must be `https`, except `http://localhost...` or `http://127.0.0.1...` for development. No query, no fragment | Off |
| `TOPSIDE_SIGNIN_ALLOWED_USER_IDS` | Divers Hub user ids, separated by commas or spaces | **Required with `topside-test`**: unset means off. A list with no usable id allows nobody. With `topside` it is optional; unset means every account |

### Switching it on per slot

1. Run the migration by hand (the deploy does not run migrations): `php artisan migrate --force`. It only adds three tables and is safe to run twice. Because the slot and production share one database, running it once covers both.
2. On the **redesign slot**, set `TOPSIDE_SIGNIN_SECRET` (new random value), `TOPSIDE_SIGNIN_CLIENT=topside-test`, `TOPSIDE_SIGNIN_RETURN_URL` (the Topside test site's return address) and `TOPSIDE_SIGNIN_ALLOWED_USER_IDS` (the team's own Divers Hub user ids).
3. In Azure, tick **"Deployment slot setting"** on every `TOPSIDE_SIGNIN_*` setting and on `TOPSIDE_API_TOKEN`, on both the slot and production, so a swap never carries them across.
4. Put the same secret into the Topside test site's host setting `DiversHub:SignIn:Secret`.
5. Check: `GET /api/topside/ping` (with the read token) now answers `"signin_client": "topside-test"`.
6. Production later (not now): its own secret, `TOPSIDE_SIGNIN_CLIENT=topside`, its own return address. See "Before production" below.

To switch off: remove `TOPSIDE_SIGNIN_SECRET`.

To remove the test data: `DELETE FROM topside_signin_codes WHERE client = 'topside-test';` and the same for `topside_diver_refs` and `topside_shares`.

## The contract

Version 1. All four routes answer 404 while the feature is off.

### Signatures

Both are HMAC-SHA256 with `TOPSIDE_SIGNIN_SECRET`, written as 64 lower-case hex characters.

- **The authorize address.** Signed text: `v1` and a line break (`\n`), then every query parameter except `sig`, sorted by name (byte order), each name and value percent-encoded by RFC 3986 (PHP `rawurlencode`, .NET `Uri.EscapeDataString`: everything except `A-Z a-z 0-9 - . _ ~` is encoded, a space is `%20`), written `name=value` and joined with `&`. Empty values are included (`hub_operator=`). Example: for `v=1`, `state=a b`, `operator_name=Ann~é`, `hub_operator=` the text is `v1\nhub_operator=&operator_name=Ann~%C3%A9&state=a%20b&v=1`. Divers Hub decodes the query as it arrives and encodes it again this way, so how a browser or redirect re-encodes the address does not matter. A literal `+` in a value must be sent as `%2B`.
- **The exchange.** Signed text: `v1\n` followed by the raw request body, byte for byte. Sent in the header `X-Topside-Signature`.

### 1. Authorize (browser)

`GET /topside/authorize` on Divers Hub. Topside sends the diver's browser here. Limited to 20 a minute.

| Parameter | Value |
|---|---|
| `v` | `1` |
| `client` | `topside-test` or `topside`; must equal this Divers Hub's `TOPSIDE_SIGNIN_CLIENT` |
| `operator` | The Topside operator's public id, a lower-case GUID (36 characters) |
| `hub_operator` | The operator's Divers Hub listing id when Topside has one (digits), else empty. Always present |
| `operator_name` | The operator's name, 1 to 120 characters, no line breaks |
| `return` | Must equal `TOPSIDE_SIGNIN_RETURN_URL` exactly |
| `state` | 16 to 128 characters of `A-Z a-z 0-9 _ -`, random per attempt |
| `challenge` | Base64url (no padding, 43 characters) of SHA-256 of the PKCE verifier |
| `ts` | Unix seconds when Topside made the address |
| `sig` | The signature above |

Every parameter must be present exactly once and no other parameter is accepted.

Checks, in order: all parameters present and well formed; signature; `client`; `return`; then `ts` no more than 10 minutes old (and no more than 2 minutes in the future) **on the first visit only**. A request that passes is held in the diver's Divers Hub session under its `state` (at most 5 at a time), so a diver who has to sign in or sign up first is not timed out on the way back.

Answers:

| Case | What happens |
|---|---|
| Off | 404 |
| Any check fails | 400, a Divers Hub page: "This link from the booking page did not work." Nothing is sent back to Topside, because the address cannot be trusted. Only the name of the failed check is logged |
| Signed out, or the shared guest account | Sent to `/sign-in` and back to this address afterwards |
| Last real sign-in more than 30 minutes ago, never recorded, or the session came back through "Keep me signed in" | Sent to `/sign-in` with "To share your details with (operator), please sign in again.", and back afterwards |
| Account not on the allow list | Redirect to `return?error=unavailable&state=...` |
| Otherwise | The consent screen |

### 2. The consent screen, Share, No thanks

The screen is sent with `Content-Security-Policy: frame-ancestors 'none'`, `X-Frame-Options: DENY`, `Cache-Control: no-store` and `Referrer-Policy: no-referrer`. It shows:

- On the slot only: "TEST: shares go to the Topside test site, not to a real operator."
- "Signed in as (name). Not you? Sign out"
- "Share your details with (operator) for this booking?" The operator's name is Divers Hub's own name for the listing when `hub_operator` names a listing that exists (the name the operator set in the shop portal, else the listed name); otherwise the name Topside sent followed by "(not a Divers Hub listed operator)".
- Name and email, always shared and the only item ticked.
- Phone (only when the profile has one), not ticked. It never says "checked" until design step A ships (review finding H1).
- Dive level (only when the profile has one), not ticked.
- "Last time you also shared: ..." from the diver's last share with this operator. Shown, never pre-ticked.
- "Share and continue" and "No thanks, I'll type it".

`POST /topside/authorize` (CSRF), fields `state`, `choice` (`share` or anything else for No thanks), `share[]` (`phone`, `level`).

| Case | What happens |
|---|---|
| No request held for this `state` | 400 page "This sharing request has run out." |
| No thanks | Redirect to `return?error=declined&state=...`. Nothing is written, nothing is logged |
| Share, account not on the allow list | Redirect to `return?error=unavailable&state=...` |
| Share, sign-in older than 30 minutes | Sent to sign in again, as above |
| Share | Writes a one-time code and the diver's per-operator row (with the boxes ticked, for next time). Redirect to `return?code=...&state=...` |

Only items the screen offered are kept from `share[]`; anything else posted is ignored.

`POST /topside/authorize/switch` (CSRF), field `state`: signs the person out, ends the session, keeps the held request and sends the next person to sign in and back to the screen.

**What Topside must do at its return address:** check `state` against its own state cookie in every case (code or error). Treat `error=declined` as "the diver chose to type", and any other `error` value as "not available: book as a guest".

### 3. Exchange (server to server)

`POST /api/topside-signin/exchange`. A correctly signed call counts against this server's client, 600 a minute, because every exchange comes from Topside's one server; any other call is limited to 60 a minute per internet address (`throttle:topside-signin`, `RouteServiceProvider`). The shared read token (`TOPSIDE_API_TOKEN`) is not accepted here.

Headers: `Content-Type: application/json`, `X-Topside-Signature: <hex>`.

Body (at most 2000 bytes):

```json
{"code": "<43 characters>", "verifier": "<PKCE verifier, 43 to 128 characters>", "operator": "<the same operator GUID>", "ts": 1797710400}
```

`ts` must be within 5 minutes of Divers Hub's clock.

What Divers Hub does:

1. Marks the code used in one statement (`UPDATE ... SET used_at = now() WHERE code_hash = ? AND used_at IS NULL AND expires_at > now() AND client = ?`) and goes on only if one row changed. Codes live 60 seconds and work only on the server whose client made them.
2. Checks base64url(SHA-256(verifier)) equals the challenge, and `operator` equals the one the diver agreed to. A failure here still uses up the code.
3. Checks the account still exists, is not the guest account and is still allowed.
4. Writes the sharing-history row and answers, in the same transaction.

Success, `200`:

```json
{
  "v": 1,
  "diver_ref": "k3j9x0q2m8w7e5r1t6y4u2i9o0p3a7s5",
  "operator": "3f2b8c1e-7d4a-4e9b-a1c2-0d5e6f708192",
  "name": "Maria Lopez",
  "email": "maria@example.com",
  "email_confirmed": false,
  "phone": "5551234567",
  "level": {"value": 1, "code": "AOW", "name": "Advanced Open Water"},
  "shared": ["name", "email", "phone", "level"]
}
```

- `diver_ref`: 32 lower-case letters and digits. The same for one diver at one operator every time; different at every other operator. Divers Hub's own user number is never sent.
- `name` is the one profile name; Divers Hub has no separate first and last name.
- `email_confirmed`: **always `false` on this branch.** Once design step A ships it will mean `email_verified_at` is set for the address on the account now. `phone_checked`: **not sent on this branch**; once step A ships it will mean `phone_verified_at` is set for the number on the account now. Both are held back by one constant, `TopsideSignInApiController::CONFIRMATIONS_TRUSTED`, which also hides "checked by Divers Hub" on the screen. See "Not trustworthy yet" below.
- `phone` appears only when the diver ticked phone and the profile still has one. `level` appears only when ticked and set. `level.value` is Divers Hub's own 0 to 4 scale (`App\Support\DiveLevel`), not a certification card.
- `shared` lists exactly what was sent.

Errors (always JSON, `Cache-Control: no-store`):

| Status | Body | When |
|---|---|---|
| 404 | `{"error":"not_found"}` | Off |
| 401 | `{"error":"unauthorized"}` | Signature missing or wrong, body too long, `ts` missing or more than 5 minutes off |
| 400 | `{"error":"bad_request"}` | Body not JSON, or `code`, `verifier` or `operator` malformed |
| 400 | `{"error":"invalid_code"}` | Unknown, used, expired or another server's code; wrong verifier; wrong operator; account gone or no longer allowed. One answer for all of these |
| 429 | | Over the limit. Topside logs the status of every answer that is not 200 |

### 4. Ping

`GET /api/topside/ping` (read token, unchanged otherwise) now includes `"signin_client": "topside-test"`, `"topside"`, or `null` while sign-in is off. A Topside test site should refuse to start its sign-in unless this says `topside-test`, and production unless it says `topside`.

## What is stored

| Table | Columns | Written when |
|---|---|---|
| `topside_signin_codes` | `code_hash` (SHA-256, the code itself is never stored), `user_id`, `client`, `operator_ref`, `hub_operator_id`, `operator_name`, `challenge`, `fields`, `expires_at`, `used_at`, `created_at` | Share |
| `topside_diver_refs` | `user_id`, `client`, `operator_ref`, `ref` (the `diver_ref`), `last_fields`, timestamps. Unique on (`user_id`, `client`, `operator_ref`) | Share (made on the first share with an operator) |
| `topside_shares` | `user_id`, `client`, `operator_ref`, `operator_name`, `fields`, `shared_at` | Exchange only, so a share that never reached Topside is not listed |

All three cascade on user delete; `AccountDeleter` (which keeps the user row) deletes them explicitly. Nothing in `users` or any other existing table is written by this feature. The only other write on these pages is Divers Hub's usual `users.last_seen_at` stamp, which every page makes. Topside writes nothing to Divers Hub.

Used codes are not cleaned up yet; each row is small. A periodic `DELETE FROM topside_signin_codes WHERE expires_at < now() - INTERVAL 1 DAY` would do.

## The sign-in time

Every sign-in fires Laravel's `Login` event. `RecordSignInTime` writes the time into the session as `login_at`, and removes it when the session was brought back by the "Keep me signed in" cookie. The consent screen and Share both refuse a `login_at` older than 30 minutes or missing. Sessions that started before this code was deployed have no `login_at`, so those divers are asked to sign in once more.

## Not trustworthy yet (blockers before production)

The design (step A) asks for Divers Hub fixes before sign-in goes to production. On this branch:

- **`email_confirmed` cannot be trusted yet.** The profile page (`UserController::update`) still lets a signed-in user change their email without clearing `email_verified_at`, and Google and Apple still attach to an existing account by email without checking it. So the exchange sends `email_confirmed: false` whatever the account says, and Topside's linking by email (rules 2 and 3) can never happen, even with its own switch on.
- **`phone_checked` cannot be trusted yet.** The same page changes the phone without clearing `phone_verified_at`. So it is not sent, and the screen does not say "checked".
- The profile fix in `830ddbc` (only the form's fields are saved) is on this branch; the rest of step A (email change check, provider attach rule, Laravel 9.52.17, `composer audit`) is not.

On the slot this is contained by the allow list: only team accounts can share.

## Security review (2026-12-19) and the state of each finding

An independent review of both halves found no way to take over an account as built. What it found, and what was done:

| # | Finding | State |
|---|---|---|
| H1 | The exchange sent `email_confirmed` and `phone_checked`, and the screen said "checked by Divers Hub", for an email or phone changed on the profile page without a check (the page does not clear `email_verified_at` or `phone_verified_at`). With linking switched on in Topside, someone could set their email to another person's and be linked to that person's customer record | **Fixed here.** `email_confirmed` is always `false`, `phone_checked` is not sent and the screen never says "checked", behind `TopsideSignInApiController::CONFIRMATIONS_TRUSTED`. Turn it on only once design step A ships (clear each stamp on every change, the Google and Apple attach rule) |
| H2 | The screen shows a listing's own name as a listed operator when Topside names it, and a Topside manager can link an operator to any listing without proof they run it | **Fixed in Topside.** Topside now always sends `hub_operator` empty, so this screen shows Topside's name marked "(not a Divers Hub listed operator)". Nothing changed here. A blocker for operator sign-up |
| H3 | The exchange was limited to 60 a minute per internet address, and every sign-in comes from Topside's one server | **Fixed here.** A correctly signed call counts against this server's client, 600 a minute; anything else stays at 60 a minute per address |
| H4 | Two bookings by one diver at once could fail on Topside's unique index | **Fixed in Topside.** Nothing here |
| H5 | A link started by someone else and finished by the diver lands its code in the diver's browser; for 60 seconds, anyone who can read that address could finish the sign-in in the starter's browser | **Not changed in code.** It comes with this kind of sign-in; the screen naming the operator is the defence. The step 3 hand checklist must confirm "Web server logging" is off on Divers Hub and on both Topside sites |

## Before production

- Step A above.
- Pablo reviews this code and the migration.
- Divers Hub's privacy policy covers per-booking sharing (and EU and UK consent).
- Production settings with their own secret, marked as slot settings.

## Defaults chosen by the builder, not yet agreed

- 60-second codes; 10-minute first-visit limit on `ts`; 30-minute fresh sign-in; 5-minute clock limit on the exchange.
- A secret shorter than 32 characters counts as unset.
- Unknown query parameters on authorize are refused rather than signed and ignored.
- A diver not on the allow list is sent back with `error=unavailable` (Topside then offers guest booking), rather than shown a Divers Hub page.
- The consent screen shows the full email and phone being shared, so the diver sees exactly what goes.
- The consent screen uses a plain page without the app's menus, chat button or install prompts.
- Sign-in requirement done inside `topside.signin` instead of `auth`: Laravel runs `auth` ahead of route middleware that is not on its priority list, which would send a signed-out diver to sign in before the request was held.

## What was not tried

- No real browser, no real Topside, no real Google or Apple sign-in. The tests run the routes in-process with in-memory databases standing in for the users and listings databases.
- Two exchanges at the very same moment were not run in parallel. The test checks that the code is used up by a single conditional `UPDATE`; on MySQL (local container, MySQL 8.0) the claim was run by hand: wrong client refused, first claim won, second claim refused.
- The migration was run, rolled back and run again on a local MySQL 8.0 only, never on the production database.
- A brand new diver signing up on the way. Whether every sign-up path brings them back to the consent screen was not checked; if one does not, pressing "Sign in with Divers Hub" on the booking page again starts a new request.
- The consent screen's look was not checked on a phone or in a browser.
- `AccountDeleter`'s new lines were not run by a test.
