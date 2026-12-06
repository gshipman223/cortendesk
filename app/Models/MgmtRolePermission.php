<?php

// Modified by GIA Consulting: GIA RD remote management (docs/gia/mgmt-protocol.md).

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Management level of a delegated role for one area (manage | scripts | software). */
class MgmtRolePermission extends Model
{
    protected $table = 'mgmt_role_permissions';

    protected $guarded = ['id'];
}
