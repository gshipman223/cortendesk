<?php

// Modified by GIA Consulting: GIA RD remote management (docs/gia/mgmt-protocol.md).

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One signed management job for one device (spec §2, §3).
 */
class MgmtJob extends Model
{
    public const QUEUED = 'queued';

    public const SENT = 'sent';

    /** Agent-reported, non-terminal (spec §3). */
    public const PROGRESS_STATES = ['received', 'running', 'downloading', 'verifying', 'installing'];

    /** Terminal states. expired is console-only and never delivered. */
    public const TERMINAL_STATES = ['succeeded', 'failed', 'timed_out', 'rejected', 'reboot_required', 'expired', 'cancelled'];

    /** States an agent may report. */
    public const REPORTABLE_STATES = ['received', 'running', 'downloading', 'verifying', 'installing', 'succeeded', 'failed', 'timed_out', 'rejected', 'reboot_required'];

    protected $table = 'mgmt_jobs';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'params' => 'array',
            'result' => 'array',
            'progress' => 'array',
            'canary' => 'boolean',
            'not_before' => 'datetime',
            'issued_at' => 'datetime',
            'expires_at' => 'datetime',
            'sent_at' => 'datetime',
            'received_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'last_report_at' => 'datetime',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class)->withTrashed();
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(MgmtJobBatch::class, 'batch_id');
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issuer_id');
    }

    public function reports(): HasMany
    {
        return $this->hasMany(MgmtJobReport::class, 'job_id');
    }

    public function isTerminal(): bool
    {
        return in_array($this->state, self::TERMINAL_STATES, true);
    }

    public static function isTerminalState(string $state): bool
    {
        return in_array($state, self::TERMINAL_STATES, true);
    }

    public function isSuccess(): bool
    {
        return in_array($this->state, ['succeeded', 'reboot_required'], true);
    }

    /** Last 4 KiB of output, for the history table. */
    public function outputTail(int $bytes = 4096): string
    {
        $out = (string) $this->output;

        return strlen($out) > $bytes ? '…'.mb_strcut($out, -$bytes) : $out;
    }
}
