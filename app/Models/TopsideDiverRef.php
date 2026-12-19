<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * The id one operator knows a diver by (docs/app-api/TOPSIDE-SIGNIN.md).
 *
 * A random 32-character value per (user, client, operator), made the first
 * time the diver shares with that operator. Each operator gets a different
 * value for the same diver, so two operators cannot match a diver between
 * them, and Divers Hub's own user number never leaves Divers Hub. Also keeps
 * the boxes the diver ticked last time, for "last time you also shared".
 */
class TopsideDiverRef extends Model
{
    protected $table = 'topside_diver_refs';

    protected $guarded = ['id'];

    protected $casts = ['last_fields' => 'array'];

    public static function findFor(int $userId, string $client, string $operatorRef): ?self
    {
        return static::where('user_id', $userId)->where('client', $client)->where('operator_ref', $operatorRef)->first();
    }

    /** The row for this diver and operator, made now if there is none. */
    public static function forOperator(int $userId, string $client, string $operatorRef): self
    {
        $row = self::findFor($userId, $client, $operatorRef);
        if ($row) {
            return $row;
        }
        try {
            return static::create([
                'user_id' => $userId,
                'client' => $client,
                'operator_ref' => $operatorRef,
                'ref' => Str::lower(Str::random(32)),
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            // Made by a request at the same moment: use that one.
            $row = self::findFor($userId, $client, $operatorRef);
            if ($row) {
                return $row;
            }
            throw $e;
        }
    }
}
