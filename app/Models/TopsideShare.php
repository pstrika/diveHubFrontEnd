<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One line of a diver's sharing history: what went to which operator, when
 * (docs/app-api/TOPSIDE-SIGNIN.md). Written when Topside collects the code,
 * so a share that never arrived is never listed.
 */
class TopsideShare extends Model
{
    protected $table = 'topside_shares';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = [
        'fields' => 'array',
        'shared_at' => 'datetime',
    ];
}
