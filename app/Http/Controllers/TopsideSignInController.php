<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\TopsideSignInApiController;
use App\Listeners\RecordSignInTime;
use App\Models\Operator;
use App\Models\OperatorProfile;
use App\Models\TopsideDiverRef;
use App\Models\TopsideSignInCode;
use App\Support\DiveLevel;
use App\Support\TopsideAuthorizeRequest;
use App\Support\TopsideSignInPages;
use App\Support\TopsideSignInSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * "Sign in with Divers Hub" on an operator's Topside booking page, the
 * Divers Hub side (docs/app-api/TOPSIDE-SIGNIN.md).
 *
 * GET  /topside/authorize         the consent screen
 * POST /topside/authorize         Share or No thanks
 * POST /topside/authorize/switch  "Not you? Sign out"
 *
 * The routes run behind `topside.signin`, which answers 404 while off,
 * checks and holds the signed address, and sends anyone without a real
 * account (signed out, or the shared guest account) to sign in first;
 * `logbook` stays behind it as a second check.
 *
 * Writes nothing on No thanks. On Share it writes only Divers Hub's own
 * rows: the one-time code and the diver's per-operator id with the boxes
 * ticked. Nothing about a diver changes because Topside asked.
 */
class TopsideSignInController extends Controller
{
    /** How old the last real sign-in may be before a diver's details are shown to an operator. */
    public const FRESH_SIGN_IN_SECONDS = 1800;

    /** What a diver may tick, on top of name and email, in the order shown. */
    public const OPTIONAL_FIELDS = ['phone', 'level'];

    private const LABELS = ['phone' => 'phone', 'level' => 'dive level'];

    public function show(Request $request)
    {
        $p = TopsideAuthorizeRequest::held($request->session(), (string) $request->query('state', ''));
        if ($p === null) {
            return $this->expired();
        }
        $user = $request->user();

        if (!TopsideSignInSettings::userAllowed((int) $user->id)) {
            TopsideAuthorizeRequest::forget($request->session(), $p['state']);
            return $this->backToTopside($p, ['error' => 'unavailable']);
        }
        if (!$this->signedInRecently($request)) {
            return $this->signInAgain($request, $p);
        }

        [$operatorName, $listed] = $this->operatorName($p);
        $offer = $this->offer($user);
        $last = TopsideDiverRef::findFor((int) $user->id, TopsideSignInSettings::client(), $p['operator']);
        $lastAlso = [];
        foreach (self::OPTIONAL_FIELDS as $key) {
            if ($last && in_array($key, (array) $last->last_fields, true)) {
                $lastAlso[] = self::LABELS[$key];
            }
        }

        return TopsideSignInPages::view('topside.consent', [
            'state' => $p['state'],
            'operatorName' => $operatorName,
            'listed' => $listed,
            'user' => $user,
            'offer' => $offer,
            'lastAlso' => $lastAlso,
            'test' => TopsideSignInSettings::isTestClient(),
        ]);
    }

    public function decide(Request $request)
    {
        $state = (string) $request->input('state', '');
        $p = TopsideAuthorizeRequest::held($request->session(), $state);
        if ($p === null) {
            return $this->expired();
        }

        if ($request->input('choice') !== 'share') {
            // No thanks: nothing is written and nothing is logged.
            TopsideAuthorizeRequest::forget($request->session(), $state);
            return $this->backToTopside($p, ['error' => 'declined']);
        }

        $user = $request->user();
        if (!TopsideSignInSettings::userAllowed((int) $user->id)) {
            TopsideAuthorizeRequest::forget($request->session(), $state);
            return $this->backToTopside($p, ['error' => 'unavailable']);
        }
        if (!$this->signedInRecently($request)) {
            return $this->signInAgain($request, $p);
        }

        // Only what was offered on the screen can be ticked.
        $ticked = array_map('strval', (array) $request->input('share', []));
        $fields = ['name', 'email'];
        foreach (array_keys($this->offer($user)) as $key) {
            if (in_array($key, $ticked, true)) {
                $fields[] = $key;
            }
        }

        [$operatorName] = $this->operatorName($p);
        $client = TopsideSignInSettings::client();
        $code = DB::transaction(function () use ($user, $client, $p, $operatorName, $fields) {
            $ref = TopsideDiverRef::forOperator((int) $user->id, $client, $p['operator']);
            $ref->last_fields = $fields;
            $ref->save();

            return TopsideSignInCode::issue(
                (int) $user->id, $client, $p['operator'],
                $p['hub_operator'] === '' ? null : (int) $p['hub_operator'],
                $operatorName, $p['challenge'], $fields
            );
        });

        TopsideAuthorizeRequest::forget($request->session(), $state);
        return $this->backToTopside($p, ['code' => $code]);
    }

    /** "Not you? Sign out": signs this person out and asks the next one to sign in, keeping the booking's request. */
    public function switchUser(Request $request)
    {
        $session = $request->session();
        $p = TopsideAuthorizeRequest::held($session, (string) $request->input('state', ''));

        auth()->logout();
        $session->invalidate();
        $session->regenerateToken();

        if ($p === null) {
            return redirect()->route('login');
        }
        TopsideAuthorizeRequest::hold($session, $p);
        $session->put('url.intended', TopsideAuthorizeRequest::url($p));
        return redirect()->route('login')->with('status', 'Sign in to share your details with ' . $this->operatorName($p)[0] . '.');
    }

    private function signedInRecently(Request $request): bool
    {
        $at = $request->session()->get(RecordSignInTime::SESSION_KEY);
        if (!is_int($at) && !(is_string($at) && ctype_digit($at))) {
            return false; // never recorded, or brought back by "keep me signed in"
        }
        $age = now()->getTimestamp() - (int) $at;
        return $age >= 0 && $age <= self::FRESH_SIGN_IN_SECONDS;
    }

    private function signInAgain(Request $request, array $p)
    {
        $request->session()->put('url.intended', TopsideAuthorizeRequest::url($p));
        return redirect()->route('login')->with('status',
            'To share your details with ' . $this->operatorName($p)[0] . ', please sign in again.');
    }

    /**
     * The name to show: Divers Hub's own name for its listing when Topside
     * named one that exists, else the name Topside sent, marked as not
     * listed.
     *
     * @return array{0: string, 1: bool}
     */
    private function operatorName(array $p): array
    {
        if ($p['hub_operator'] !== '') {
            try {
                $id = (int) $p['hub_operator'];
                $listing = Operator::find($id);
                if ($listing) {
                    try {
                        $own = OperatorProfile::where('operator_id', $id)->value('display_name');
                    } catch (\Throwable $e) {
                        $own = null; // table not there yet on this database
                    }
                    $name = trim((string) ($own ?: $listing->operatorName));
                    if ($name !== '') {
                        return [$name, true];
                    }
                }
            } catch (\Throwable $e) {
                // The listings database is out of reach: fall through to the name Topside sent.
            }
        }
        return [TopsideAuthorizeRequest::operatorName($p), false];
    }

    /** @return array<string, array{label: string, detail: string}> what this diver's profile can offer */
    private function offer($user): array
    {
        $offer = [];
        $phone = trim((string) $user->phone);
        if ($phone !== '') {
            $offer['phone'] = [
                'label' => 'Phone',
                'detail' => $phone . (TopsideSignInApiController::CONFIRMATIONS_TRUSTED && $user->phone_verified_at ? ' (checked by Divers Hub)' : ''),
            ];
        }
        if ($user->certLevel !== null && DiveLevel::isValid($user->certLevel)) {
            $offer['level'] = ['label' => 'Dive level', 'detail' => DiveLevel::name($user->certLevel)];
        }
        return $offer;
    }

    private function backToTopside(array $p, array $answer)
    {
        $query = http_build_query($answer + ['state' => $p['state']], '', '&', PHP_QUERY_RFC3986);
        return TopsideSignInPages::guard(redirect()->away(TopsideSignInSettings::returnUrl() . '?' . $query));
    }

    private function expired()
    {
        return TopsideSignInPages::problem(
            'This sharing request has run out.',
            'Go back to the booking page and press "Sign in with Divers Hub" again, or book as a guest.',
            400
        );
    }
}
