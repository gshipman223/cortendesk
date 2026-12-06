<?php

// Modified by GIA Consulting: GIA RD remote management (docs/gia/mgmt-protocol.md).

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A saved script (spec §6 script.run). */
class MgmtScript extends Model
{
    public const INTERPRETERS = ['powershell', 'cmd', 'bash', 'zsh', 'sh'];

    protected $table = 'mgmt_scripts';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['operator_safe' => 'boolean'];
    }
}
