<?php

// Modified by GIA Consulting: GIA RD remote management (docs/gia/mgmt-protocol.md §5).

namespace App\Services\Mgmt;

use App\Models\Device;
use App\Models\MgmtTelemetryHistory;
use App\Models\MgmtTelemetryLatest;

/**
 * Telemetry ingest: latest snapshot per device, plus one history sample per
 * 5 minutes kept for 24 h. The stored snapshot is a whitelisted, size-capped
 * copy of the body; nothing from the agent is rendered unescaped.
 */
class TelemetryService
{
    private const KEYS = [
        'ts', 'agent_version', 'os', 'os_version', 'arch', 'hostname', 'uptime', 'boot_time',
        'cpu_pct', 'cpu_count', 'mem_total', 'mem_used', 'disks', 'users', 'nics', 'gateway', 'dns',
        'elevated', 'agent_user', 'pending_reboot', 'mgmt_paused',
    ];

    public function ingest(Device $device, array $body, string $ip): MgmtTelemetryLatest
    {
        $data = array_intersect_key($body, array_flip(self::KEYS));
        foreach (['disks', 'users', 'nics', 'dns'] as $list) {
            $data[$list] = is_array($data[$list] ?? null) ? array_slice(array_values($data[$list]), 0, 64) : [];
        }
        $data['disks'] = array_values(array_filter(array_map(fn ($d) => is_array($d) ? [
            'mount' => self::s($d['mount'] ?? ''), 'fs' => self::s($d['fs'] ?? ''),
            'total' => self::n($d['total'] ?? 0), 'free' => self::n($d['free'] ?? 0),
        ] : null, $data['disks'])));
        $data['users'] = array_values(array_filter(array_map(fn ($u) => is_array($u) ? [
            'name' => self::s($u['name'] ?? ''), 'session' => self::s($u['session'] ?? ''), // null = login time unknown (the agent sends null); never coerce to 0 / 1970.
            'since' => is_numeric($u['since'] ?? null) && (int) $u['since'] > 0 ? (int) $u['since'] : null,
        ] : null, $data['users'])));
        $data['nics'] = array_values(array_filter(array_map(fn ($n) => is_array($n) ? [
            'name' => self::s($n['name'] ?? ''), 'mac' => strtolower(self::s($n['mac'] ?? '')),
            'ipv4' => array_map([self::class, 's'], array_slice((array) ($n['ipv4'] ?? []), 0, 16)),
            'ipv6' => array_map([self::class, 's'], array_slice((array) ($n['ipv6'] ?? []), 0, 16)),
        ] : null, $data['nics'])));
        $data['dns'] = array_map([self::class, 's'], $data['dns']);
        foreach (['agent_version', 'os', 'os_version', 'arch', 'hostname', 'gateway', 'agent_user'] as $k) {
            if (isset($data[$k])) {
                $data[$k] = self::s($data[$k]);
            }
        }

        $minFree = null;
        foreach ($data['disks'] as $d) {
            if ($d['total'] > 0) {
                $pct = round($d['free'] / $d['total'] * 100, 1);
                $minFree = $minFree === null ? $pct : min($minFree, $pct);
            }
        }

        $memTotal = self::n($data['mem_total'] ?? 0);
        $memUsed = self::n($data['mem_used'] ?? 0);
        $cpu = is_numeric($data['cpu_pct'] ?? null) ? max(0.0, min(100.0, (float) $data['cpu_pct'])) : null;

        $latest = MgmtTelemetryLatest::updateOrCreate(['device_id' => $device->id], [
            'ts' => self::n($data['ts'] ?? time()),
            'agent_version' => $data['agent_version'] ?? null,
            'os' => mb_substr((string) ($data['os'] ?? ''), 0, 32) ?: null,
            'os_version' => mb_substr((string) ($data['os_version'] ?? ''), 0, 128) ?: null,
            'arch' => mb_substr((string) ($data['arch'] ?? ''), 0, 32) ?: null,
            'hostname' => mb_substr((string) ($data['hostname'] ?? ''), 0, 255) ?: null,
            'uptime' => self::n($data['uptime'] ?? 0),
            'cpu_pct' => $cpu,
            'cpu_count' => min(65535, self::n($data['cpu_count'] ?? 0)),
            'mem_total' => $memTotal,
            'mem_used' => $memUsed,
            'disk_min_free_pct' => $minFree,
            'elevated' => (bool) ($data['elevated'] ?? false),
            'pending_reboot' => (bool) ($data['pending_reboot'] ?? false),
            'mgmt_paused' => (bool) ($data['mgmt_paused'] ?? false),
            'data' => $data,
            'public_ip' => mb_substr($ip, 0, 64),
            'received_at' => now(),
        ]);

        $interval = (int) config('mgmt.telemetry.history_interval_seconds', 300);
        $last = MgmtTelemetryHistory::where('device_id', $device->id)->max('recorded_at');
        if ($last === null || now()->diffInSeconds($last, true) >= $interval - 5) {
            MgmtTelemetryHistory::create([
                'device_id' => $device->id,
                'recorded_at' => now(),
                'cpu_pct' => $cpu,
                'mem_pct' => $memTotal > 0 ? round($memUsed / $memTotal * 100, 1) : null,
                'disk_min_free_pct' => $minFree,
            ]);
        }

        return $latest;
    }

    public function prune(): int
    {
        $hours = (int) config('mgmt.telemetry.history_retention_hours', 24);

        return MgmtTelemetryHistory::where('recorded_at', '<', now()->subHours(max(1, $hours)))->delete();
    }

    private static function s(mixed $v): string
    {
        return is_scalar($v) ? mb_substr(mb_convert_encoding((string) $v, 'UTF-8', 'UTF-8'), 0, 255) : '';
    }

    private static function n(mixed $v): int
    {
        return is_numeric($v) ? max(0, (int) $v) : 0;
    }
}
