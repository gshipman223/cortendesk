<?php

// Modified by GIA Consulting: GIA RD remote management (docs/gia/mgmt-protocol.md).

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One alert occurrence; at most one open per (rule, device). */
class MgmtAlertEvent extends Model
{
    protected $table = 'mgmt_alert_events';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime',
            'resolved_at' => 'datetime',
            'notified_at' => 'datetime',
            'recovery_notified_at' => 'datetime',
            'digest_sent_at' => 'datetime',
            'acknowledged_at' => 'datetime',
            'snoozed_until' => 'datetime',
            'notify_pending' => 'boolean',
        ];
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(MgmtAlertRule::class, 'rule_id');
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class)->withTrashed();
    }
}
