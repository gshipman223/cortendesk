<?php

// Modified by GIA Consulting: GIA RD remote management (docs/gia/mgmt-protocol.md).

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A per-device bearer token from TOFU enrolment (spec §4). Only hashes are stored. */
class MgmtDeviceToken extends Model
{
    protected $table = 'mgmt_device_tokens';

    protected $guarded = ['id'];

    protected $hidden = ['token_hash', 'nonce_hash'];

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at');
    }
}
