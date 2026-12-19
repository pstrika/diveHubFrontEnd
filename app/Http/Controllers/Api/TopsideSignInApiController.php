<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TopsideDiverRef;
use App\Models\TopsideShare;
use App\Models\TopsideSignInCode;
use App\Models\User;
use App\Support\DiveLevel;
use App\Support\TopsideSignInSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * POST /api/topside-signin/exchange - Topside's server swaps a one-time code
 * for what the diver agreed to share (docs/app-api/TOPSIDE-SIGNIN.md,
 * "3. Exchange").
 *
 * Kept apart from Api\TopsideController, whose routes only ever read.
 * Behind `topside.signin:exchange`: 404 while off, 401 unless the body is
 * signed with the signing secret.
 *
 * Unknown, used, expired and another server's codes, a wrong verifier and a
 * wrong operator all get the same answer. The code is used up by the first
 * call whatever happens after.
 */
class TopsideSignInApiController extends Controller
{
    /**
     * Whether email_verified_at and phone_verified_at can be passed on as
     * "confirmed" and "checked". Not yet: the profile page changes the email
     * and phone without clearing them, and Google and Apple attach by email
     * without checking it (design step A, review finding H1). Until step A
     * ships, email_confirmed is always false and phone_checked is not sent.
     */
    public const CONFIRMATIONS_TRUSTED = false;

    public function exchange(Request $request)
    {
        $data = json_decode((string) $request->getContent(), true);
        if (!is_array($data)
            || !is_string($data['code'] ?? null) || !preg_match('/^[A-Za-z0-9_-]{43}$/', $data['code'])
            || !is_string($data['verifier'] ?? null) || !preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $data['verifier'])
            || !is_string($data['operator'] ?? null)
            || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $data['operator'])) {
            return self::refused('bad_request', 400);
        }

        $client = TopsideSignInSettings::client();
        $answer = DB::transaction(function () use ($data, $client) {
            $row = TopsideSignInCode::claim($data['code'], $client);
            if (!$row) {
                return null;
            }
            $challenge = TopsideSignInCode::base64url(hash('sha256', $data['verifier'], true));
            if (!hash_equals($row->challenge, $challenge) || !hash_equals($row->operator_ref, $data['operator'])) {
                return null; // the code stays used
            }
            $user = User::find($row->user_id);
            if (!$user || !$user->isNotGuest() || !TopsideSignInSettings::userAllowed((int) $user->id)) {
                return null;
            }

            $fields = (array) $row->fields;
            $body = [
                'v' => 1,
                'diver_ref' => TopsideDiverRef::forOperator((int) $user->id, $client, $row->operator_ref)->ref,
                'operator' => $row->operator_ref,
                'name' => trim((string) $user->name),
                'email' => trim((string) $user->email),
                'email_confirmed' => self::CONFIRMATIONS_TRUSTED && $user->email_verified_at !== null,
            ];
            $shared = ['name', 'email'];

            $phone = trim((string) $user->phone);
            if (in_array('phone', $fields, true) && $phone !== '') {
                $body['phone'] = $phone;
                if (self::CONFIRMATIONS_TRUSTED) {
                    $body['phone_checked'] = $user->phone_verified_at !== null;
                }
                $shared[] = 'phone';
            }
            if (in_array('level', $fields, true) && $user->certLevel !== null && DiveLevel::isValid($user->certLevel)) {
                $level = DiveLevel::get($user->certLevel);
                $body['level'] = ['value' => $level['value'], 'code' => $level['code'], 'name' => $level['name']];
                $shared[] = 'level';
            }
            $body['shared'] = $shared;

            TopsideShare::create([
                'user_id' => $user->id,
                'client' => $client,
                'operator_ref' => $row->operator_ref,
                'operator_name' => $row->operator_name,
                'fields' => $shared,
                'shared_at' => now(),
            ]);

            return $body;
        });

        if ($answer === null) {
            return self::refused('invalid_code', 400);
        }
        return response()->json($answer)->header('Cache-Control', 'no-store');
    }

    private static function refused(string $error, int $status)
    {
        return response()->json(['error' => $error], $status)->header('Cache-Control', 'no-store');
    }
}
