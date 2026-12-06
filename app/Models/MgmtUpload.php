<?php

// Modified by GIA Consulting: GIA RD remote management (docs/gia/mgmt-protocol.md).

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An in-progress chunked browser upload. */
class MgmtUpload extends Model
{
    protected $table = 'mgmt_uploads';

    protected $guarded = ['id'];
}
