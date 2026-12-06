<?php

// Modified by GIA Consulting: GIA RD remote management (docs/gia/mgmt-protocol.md).

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Latest telemetry snapshot per device (spec §5). */
class MgmtTelemetryLatest extends Model
{
    protected $table = 'mgmt_telemetry_latest';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'elevated' => 'boolean',
            'pending_reboot' => 'boolean',
            'mgmt_paused' => 'boolean',
            'received_at' => 'datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function memPct(): ?float
    {
        return $this->mem_total > 0 ? round($this->mem_used / $this->mem_total * 100, 1) : null;
    }

    public function isStale(): bool
    {
        return $this->received_at === null
            || $this->received_at->lt(now()->subSeconds((int) config('mgmt.telemetry.stale_seconds', 180)));
    }
}
