<?php

// Modified by GIA Consulting: GIA RD remote management (docs/gia/mgmt-protocol.md).

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Rolling breach start for sustained-threshold rules. */
class MgmtAlertState extends Model
{
    protected $table = 'mgmt_alert_state';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['breach_since' => 'datetime'];
    }
}
