<?php

// Modified by GIA Consulting: GIA RD remote management (docs/gia/mgmt-protocol.md).

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An email alert rule, global or scoped to a device group or one device. */
class MgmtAlertRule extends Model
{
    public const TYPES = [
        'offline', 'disk_low', 'job_failed', 'device_enrolled', 'admin_action',
        'cpu_high', 'mem_high', 'reboot_required', 'service_stopped', 'event_log_match',
    ];

    protected $table = 'mgmt_alert_rules';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'params' => 'array',
            'enabled' => 'boolean',
            'notify_recovery' => 'boolean',
            'digest' => 'boolean',
        ];
    }

    public function events(): HasMany
    {
        return $this->hasMany(MgmtAlertEvent::class, 'rule_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(DeviceGroup::class, 'device_group_id');
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function param(string $key, mixed $default = null): mixed
    {
        return ($this->params ?? [])[$key] ?? $default;
    }

    /** Does this rule cover the device? */
    public function covers(Device $device): bool
    {
        return match ($this->scope) {
            'device' => (int) $this->device_id === (int) $device->id,
            'group' => (int) $this->device_group_id === (int) $device->device_group_id,
            default => true,
        };
    }

    /** @return array<int,string> */
    public function recipientList(): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[,;\s]+/', (string) $this->recipients) ?: []),
            fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL) !== false));
    }
}
