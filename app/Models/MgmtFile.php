<?php

// Modified by GIA Consulting: GIA RD remote management (docs/gia/mgmt-protocol.md).

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A file pushed to (file.push) or pulled from (file.pull) a device. */
class MgmtFile extends Model
{
    protected $table = 'mgmt_files';

    protected $guarded = ['id'];

    protected $hidden = ['storage_path'];
}
