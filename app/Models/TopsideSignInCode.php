<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * A one-time code for "Sign in with Divers Hub" (docs/app-api/TOPSIDE-SIGNIN.md).
 *
 * Only the SHA-256 of the code is stored. The code itself exists in memory
 * while the diver is sent back to Topside, and nowhere else.
 */
class TopsideSignInCode extends Model
{
    public const LIFETIME_SECONDS = 60;

    protected $table = 'topside_signin_codes';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'fields' => 'array',
        'expires_at' => 'datetime',
        'used_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    /**
     * Makes a code and stores its hash. Returns the plain code: 32 random
     * bytes as base64url, 43 characters.
     *
     * @param array<int, string> $fields what the diver ticked
     */
    public static function issue(int $userId, string $client, string $operatorRef, ?int $hubOperatorId,
        string $operatorName, string $challenge, array $fields): string
    {
        $code = self::base64url(random_bytes(32));
        static::create([
            'code_hash' => hash('sha256', $code),
            'user_id' => $userId,
            'client' => $client,
            'operator_ref' => $operatorRef,
            'hub_operator_id' => $hubOperatorId,
            'operator_name' => $operatorName,
            'challenge' => $challenge,
            'fields' => array_values($fields),
            'expires_at' => now()->addSeconds(self::LIFETIME_SECONDS),
            'created_at' => now(),
        ]);
        return $code;
    }

    /**
     * Marks the code used in one statement and returns its row, or null when
     * the code is unknown, used, expired or another client's. Two calls at
     * the same moment cannot both get the row: only one UPDATE changes it.
     * The row stays used whatever the caller finds wrong with it afterwards.
     */
    public static function claim(string $code, string $client): ?self
    {
        $hash = hash('sha256', $code);
        $changed = DB::connection((new static)->getConnectionName())
            ->table('topside_signin_codes')
            ->where('code_hash', $hash)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->where('client', $client)
            ->update(['used_at' => now()]);

        return $changed === 1 ? static::where('code_hash', $hash)->first() : null;
    }

    public static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
