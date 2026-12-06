<?php

// Modified by GIA Consulting: GIA RD remote management (docs/gia/mgmt-protocol.md).

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A scheduled job (P3): run an action on devices once, daily or weekly. */
class MgmtSchedule extends Model
{
    protected $table = 'mgmt_schedules';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'params' => 'array',
            'device_ids' => 'array',
            'enabled' => 'boolean',
            'next_run_at' => 'datetime',
            'last_run_at' => 'datetime',
        ];
    }
}
