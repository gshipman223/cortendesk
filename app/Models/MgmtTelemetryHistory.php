<?php

// Modified by GIA Consulting: GIA RD remote management (docs/gia/mgmt-protocol.md).

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** 5-minute telemetry samples kept for 24 h (spec §5). */
class MgmtTelemetryHistory extends Model
{
    public $timestamps = false;

    protected $table = 'mgmt_telemetry_history';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['recorded_at' => 'datetime'];
    }
}
