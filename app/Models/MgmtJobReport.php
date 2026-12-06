<?php

// Modified by GIA Consulting: GIA RD remote management (docs/gia/mgmt-protocol.md).

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Idempotency record: one row per accepted (job, state) report (spec §3). */
class MgmtJobReport extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'mgmt_job_reports';

    protected $guarded = ['id'];
}
