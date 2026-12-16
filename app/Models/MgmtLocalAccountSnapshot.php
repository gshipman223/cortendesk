<?php

// Modified by GIA Consulting: last local-account listing for one device.

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** The last parsed local-account listing for a device. Never holds a secret. */
class MgmtLocalAccountSnapshot extends Model
{
    protected $table = 'mgmt_local_account_snapshots';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'accounts' => 'array',
            'fetched_at' => 'datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
