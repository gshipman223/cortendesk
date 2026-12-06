<?php

// Modified by GIA Consulting: STAGING-ONLY demo data for GIA RD remote management.
// Run: docker exec gia-mgmt-stg php artisan tinker --execute="require '/app/gia-seed.php';"
// Idempotent-ish: re-running refreshes the demo rows. Never run against production.

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\MgmtAlertEvent;
use App\Models\MgmtAlertRule;
use App\Models\MgmtCatalogEntry;
use App\Models\MgmtDeviceToken;
use App\Models\MgmtJob;
use App\Models\MgmtPackage;
use App\Models\MgmtRolePermission;
use App\Models\MgmtScript;
use App\Models\MgmtTelemetryHistory;
use App\Models\MgmtTelemetryLatest;
use App\Models\Role;
use App\Models\User;
use App\Services\Mgmt\JobService;
use App\Services\Mgmt\TelemetryService;

if (app()->environment('production') && ! str_contains((string) config('app.url'), '127.0.0.1:18480')) {
    throw new RuntimeException('staging seed refuses to run here');
}

$admin = User::where('username', 'admin')->firstOrFail();
$admin->forceFill(['email' => 'admin@example.test', 'name' => 'Gavin (staging)'])->save();

$group = DeviceGroup::firstOrCreate(['name' => 'GIA Office']);

$specs = [
    ['100200301', 'R0lBLVdJTi0wMQ==', 'GIA-WIN-01', 'windows / Windows 11 Pro - 10 (26100)', 'windows', 'x86_64', '192.168.50.21', 'aa:bb:cc:00:00:01', 'Front desk PC'],
    ['100200302', 'R0lBLU1BQy0wMg==', 'gia-mbp-02', 'Mac OS / macOS 26.1', 'macos', 'aarch64', '192.168.50.22', 'aa:bb:cc:00:00:02', 'Gavin MacBook'],
    ['100200303', 'R0lBLUxOWC0wMw==', 'gia-nas-03', 'linux / Ubuntu 24.04.3 LTS', 'linux', 'x86_64', '192.168.50.30', 'aa:bb:cc:00:00:03', 'Backup server'],
];

$devices = [];
foreach ($specs as $i => [$id, $uuid, $host, $os, $plat, $arch, $ip, $mac, $alias]) {
    $d = Device::withTrashed()->firstOrNew(['rustdesk_id' => $id]);
    $d->forceFill([
        'uuid' => $uuid, 'hostname' => $host, 'os' => $os, 'alias' => $alias, 'status' => 'active',
        'cpu' => $plat === 'macos' ? 'Apple M3, 8 cores' : 'Intel Core i5-12400, 6/12 cores', 'memory' => '16GB',
        'username' => $plat === 'linux' ? 'root' : 'gavin', 'version' => '1.4.4', 'device_group_id' => $group->id,
        // The Linux box is offline for the "offline" alert and the Wake-on-LAN demo.
        'last_online_at' => $i === 2 ? now()->subMinutes(42) : now(), 'last_online_ip' => '203.0.113.10', 'deleted_at' => null,
    ])->save();
    $devices[$i] = $d;

    MgmtDeviceToken::where('device_id', $d->id)->delete();
    MgmtDeviceToken::create([
        'device_id' => $d->id, 'token_hash' => hash('sha256', 'staging-token-'.$id), 'agent_version' => '1.0.0',
        'os' => $plat, 'arch' => $arch, 'enrolled_ip' => '203.0.113.10', 'last_used_at' => now(),
    ]);

    app(TelemetryService::class)->ingest($d, [
        'ts' => time(), 'agent_version' => '1.0.0', 'os' => $plat, 'os_version' => explode(' / ', $os)[1], 'arch' => $arch,
        'hostname' => $host, 'uptime' => 86400 * ($i + 1) + 3725, 'boot_time' => time() - 86400 * ($i + 1),
        'cpu_pct' => [23.5, 8.1, 71.0][$i], 'cpu_count' => [12, 8, 12][$i],
        'mem_total' => 17179869184, 'mem_used' => [9663676416, 11811160064, 6442450944][$i],
        'disks' => $plat === 'windows'
            ? [['mount' => 'C:\\', 'fs' => 'NTFS', 'total' => 511101108224, 'free' => 41101108224], ['mount' => 'D:\\', 'fs' => 'NTFS', 'total' => 1000204886016, 'free' => 700204886016]]
            : [['mount' => '/', 'fs' => $plat === 'macos' ? 'apfs' : 'ext4', 'total' => 494384795648, 'free' => [0, 210000000000, 120000000000][$i]]],
        'users' => $plat === 'linux' ? [] : [['name' => 'gavin', 'session' => 'console', 'since' => time() - 7200]],
        'nics' => [['name' => $plat === 'windows' ? 'Ethernet' : ($plat === 'macos' ? 'en0' : 'eno1'), 'mac' => $mac, 'ipv4' => [$ip], 'ipv6' => ['fe80::1']]],
        'gateway' => '192.168.50.1', 'dns' => ['1.1.1.1', '192.168.50.1'],
        'elevated' => true, 'agent_user' => $plat === 'windows' ? 'SYSTEM' : 'root', 'pending_reboot' => $i === 0, 'mgmt_paused' => false,
    ], '203.0.113.10');

    MgmtTelemetryHistory::where('device_id', $d->id)->delete();
    for ($k = 288; $k >= 0; $k--) {
        $t = now()->subMinutes($k * 5);
        $wave = sin($k / 18 + $i) * 15;
        MgmtTelemetryHistory::create([
            'device_id' => $d->id, 'recorded_at' => $t,
            'cpu_pct' => max(1, min(99, [25, 10, 60][$i] + $wave + ($k % 7))),
            'mem_pct' => max(5, min(95, [56, 68, 37][$i] + $wave / 3)),
            'disk_min_free_pct' => [8.0, 42.5, 24.3][$i] - $k / 500,
        ]);
    }
    if ($i === 2) {
        MgmtTelemetryLatest::where('device_id', $d->id)->update(['received_at' => now()->subMinutes(42)]);
    }
}

// Jobs with results, as an agent would report them.
MgmtJob::whereIn('device_id', collect($devices)->pluck('id'))->delete();
$jobs = app(JobService::class);
$win = $devices[0];
auth()->login($admin);
$mk = function (Device $d, string $action, array $params, string $state, array $result = [], ?int $exit = null, string $output = '') use ($jobs, $admin) {
    $j = $jobs->create($d, $action, $params, $admin);
    if ($state !== 'queued') {
        $j->update(['state' => 'sent', 'sent_at' => now(), 'deliveries' => 1]);
        $jobs->applyReport($j, ['state' => 'received']);
        $jobs->applyReport($j, ['state' => $state, 'exit_code' => $exit, 'output' => $output, 'result' => $result ?: null]);
    }

    return $j;
};
$mk($win, 'proc.list', [], 'succeeded', ['processes' => [
    ['pid' => 4, 'name' => 'System', 'user' => 'SYSTEM', 'cpu' => 0.4, 'mem' => 151552],
    ['pid' => 1240, 'name' => 'explorer.exe', 'user' => 'gavin', 'cpu' => 1.2, 'mem' => 182452224],
    ['pid' => 4410, 'name' => 'msedge.exe', 'user' => 'gavin', 'cpu' => 12.7, 'mem' => 512000000],
    ['pid' => 5120, 'name' => 'Teams.exe', 'user' => 'gavin', 'cpu' => 6.3, 'mem' => 402653184],
    ['pid' => 2288, 'name' => 'GIA RD.exe', 'user' => 'SYSTEM', 'cpu' => 0.8, 'mem' => 64000000],
    ['pid' => 912, 'name' => 'svchost.exe', 'user' => 'SYSTEM', 'cpu' => 0.1, 'mem' => 23000000],
]]);
$mk($win, 'svc.list', [], 'succeeded', ['services' => [
    ['name' => 'Spooler', 'display' => 'Print Spooler', 'state' => 'running', 'start' => 'auto'],
    ['name' => 'wuauserv', 'display' => 'Windows Update', 'state' => 'stopped', 'start' => 'manual'],
    ['name' => 'WinDefend', 'display' => 'Microsoft Defender Antivirus Service', 'state' => 'running', 'start' => 'auto'],
    ['name' => 'VeeamEndpointBackupSvc', 'display' => 'Veeam Agent for Microsoft Windows', 'state' => 'stopped', 'start' => 'auto'],
    ['name' => 'GIARD', 'display' => 'GIA RD Service', 'state' => 'running', 'start' => 'auto'],
]]);
$mk($win, 'logs.query', ['source' => 'system', 'level' => 'error', 'since_minutes' => 60, 'limit' => 100], 'succeeded', ['entries' => [
    ['time' => time() - 600, 'level' => 'error', 'source' => 'Disk', 'message' => 'The device, \\Device\\Harddisk1\\DR1, has a bad block.'],
    ['time' => time() - 1800, 'level' => 'warning', 'source' => 'Microsoft-Windows-Time-Service', 'message' => 'Time Provider NtpClient: no valid response from manually configured peer.'],
    ['time' => time() - 2400, 'level' => 'error', 'source' => 'Service Control Manager', 'message' => 'The Veeam Agent for Microsoft Windows service terminated unexpectedly.'],
]]);
$mk($win, 'software.list', [], 'succeeded', ['software' => [
    ['name' => 'Microsoft 365 Apps for business - en-us', 'version' => '16.0.18227.20162', 'publisher' => 'Microsoft Corporation', 'source' => 'registry'],
    ['name' => 'Google Chrome', 'version' => '143.0.7499.41', 'publisher' => 'Google LLC', 'source' => 'registry'],
    ['name' => '7-Zip 24.09 (x64)', 'version' => '24.09', 'publisher' => 'Igor Pavlov', 'source' => 'registry'],
    ['name' => 'GIA RD', 'version' => '1.4.4', 'publisher' => 'GIA Consulting', 'source' => 'registry'],
]]);
$mk($win, 'net.info', [], 'succeeded', [
    'nics' => [['name' => 'Ethernet', 'mac' => 'aa:bb:cc:00:00:01', 'ipv4' => ['192.168.50.21/24'], 'ipv6' => ['fe80::1c2a:5ff:fe00:1/64']]],
    'routes' => [['dest' => '0.0.0.0/0', 'gateway' => '192.168.50.1', 'iface' => 'Ethernet'], ['dest' => '192.168.50.0/24', 'gateway' => '', 'iface' => 'Ethernet']],
    'dns' => ['1.1.1.1', '192.168.50.1'],
]);
$mk($win, 'script.run', \App\Livewire\Mgmt\DeviceManage::scriptParams('powershell', "Get-PSDrive C | Select Used,Free\n", 120, "system"), 'succeeded', ['exit' => 0], 0, "Used          Free\n----          ----\n470000000000  41101108224\n");
$mk($win, 'software.uninstall', ['kind' => 'msi', 'product_code' => '{23170F69-40C1-2702-2409-000001000000}'], 'failed', [], 1603, 'MSI (s) (A4:2C): Product: 7-Zip -- Removal failed.');
$mk($devices[1], 'agent.ping', [], 'succeeded', ['version' => '1.0.0', 'elevated' => true]);
$mk($devices[1], 'user.message', ['title' => 'GIA Consulting', 'message' => 'Updates will install tonight at 9pm.'], 'succeeded');
$mk($win, 'power.restart', ['delay' => 300, 'message' => 'Restarting for Windows updates in 5 minutes.'], 'queued');

// Libraries.
MgmtScript::updateOrCreate(['name' => 'Disk usage (Windows)'], ['description' => 'Used/free on every drive', 'interpreter' => 'powershell',
    'content' => $c = "Get-PSDrive -PSProvider FileSystem | Select Name,Used,Free\n", 'sha256' => hash('sha256', $c), 'min_level' => 'operator', 'operator_safe' => true, 'timeout' => 120, 'run_as' => 'system', 'created_by' => $admin->id]);
MgmtScript::updateOrCreate(['name' => 'Flush DNS'], ['description' => 'ipconfig /flushdns', 'interpreter' => 'cmd',
    'content' => $c = "ipconfig /flushdns\n", 'sha256' => hash('sha256', $c), 'min_level' => 'operator', 'operator_safe' => true, 'timeout' => 60, 'run_as' => 'system', 'created_by' => $admin->id]);
MgmtScript::updateOrCreate(['name' => 'apt upgrade (Linux)'], ['description' => 'Unattended upgrade', 'interpreter' => 'bash',
    'content' => $c = "export DEBIAN_FRONTEND=noninteractive\napt-get update && apt-get -y upgrade\n", 'sha256' => hash('sha256', $c), 'min_level' => 'admin', 'operator_safe' => false, 'timeout' => 1800, 'run_as' => 'system', 'created_by' => $admin->id]);

$pkgDir = rtrim((string) config('mgmt.package_path'), '/');
@mkdir($pkgDir, 0750, true);
foreach ([['7-Zip', '24.09', 'windows', 'x86_64', 'msi', '7z2409-x64.msi', '/qn /norestart', ['product_code' => '{23170F69-40C1-2702-2409-000001000000}']],
          ['Google Chrome', '143.0', 'windows', 'x86_64', 'msi', 'googlechromestandaloneenterprise64.msi', '/qn', null],
          ['Firefox', '146.0', 'macos', 'any', 'dmg', 'Firefox 146.0.dmg', null, ['app_path' => '/Applications/Firefox.app']]] as [$n, $v, $p, $a, $k, $f, $args, $un]) {
    $path = $pkgDir.'/demo-'.md5($f).'.bin';
    file_put_contents($path, str_repeat("GIA demo package {$f}\n", 2000));
    MgmtPackage::updateOrCreate(['name' => $n, 'version' => $v], ['platform' => $p, 'arch' => $a, 'kind' => $k, 'filename' => $f,
        'size' => filesize($path), 'sha256' => hash_file('sha256', $path), 'storage_path' => $path, 'silent_args' => $args,
        'uninstall' => $un, 'detect' => ['display_name' => $n], 'uploaded_by' => $admin->id]);
}
foreach ([['Notepad++', 'winget', 'Notepad++.Notepad++'], ['VLC', 'choco', 'vlc'], ['htop', 'apt', 'htop'], ['iTerm2', 'brew', 'iterm2']] as [$n, $m, $r]) {
    MgmtCatalogEntry::updateOrCreate(['manager' => $m, 'package_ref' => $r], ['name' => $n, 'created_by' => $admin->id]);
}

// Alert rules and some history.
MgmtAlertEvent::query()->delete();
MgmtAlertRule::query()->delete();
$rules = [
    MgmtAlertRule::create(['name' => 'Office device offline 10 min', 'type' => 'offline', 'scope' => 'group', 'device_group_id' => $group->id, 'params' => ['minutes' => 10], 'recipients' => 'alerts@example.test', 'created_by' => $admin->id]),
    MgmtAlertRule::create(['name' => 'Disk under 10%', 'type' => 'disk_low', 'scope' => 'global', 'params' => ['free_pct' => 10], 'recipients' => 'alerts@example.test', 'quiet_start' => '22:00', 'quiet_end' => '07:00', 'created_by' => $admin->id]),
    MgmtAlertRule::create(['name' => 'Any job failed', 'type' => 'job_failed', 'scope' => 'global', 'recipients' => 'alerts@example.test', 'notify_recovery' => false, 'created_by' => $admin->id]),
    MgmtAlertRule::create(['name' => 'Security: enrolment & admin actions', 'type' => 'device_enrolled', 'scope' => 'global', 'recipients' => 'alerts@example.test', 'notify_recovery' => false, 'created_by' => $admin->id]),
    MgmtAlertRule::create(['name' => 'Reboot required (daily digest)', 'type' => 'reboot_required', 'scope' => 'global', 'digest' => true, 'recipients' => 'alerts@example.test', 'created_by' => $admin->id]),
    MgmtAlertRule::create(['name' => 'Backup service stopped', 'type' => 'service_stopped', 'scope' => 'device', 'device_id' => $win->id, 'params' => ['services' => ['VeeamEndpointBackupSvc']], 'recipients' => 'alerts@example.test', 'created_by' => $admin->id]),
];

// A delegated "Helpdesk" role: devices + management operator, scripts operator.
$role = Role::firstOrCreate(['name' => 'Helpdesk'], ['description' => 'Front-line support', 'permissions' => Role::normalizePermissions(['device' => 'rw', 'audit' => 'r'])]);
foreach (['manage' => 'operator', 'scripts' => 'operator', 'software' => 'viewer'] as $res => $lvl) {
    MgmtRolePermission::updateOrCreate(['role_id' => $role->id, 'resource' => $res], ['level' => $lvl]);
}
User::updateOrCreate(['username' => 'helpdesk'], ['name' => 'Helpdesk Tech', 'email' => 'helpdesk@example.test', 'password' => 'helpdesk-staging', 'is_active' => true, 'role_id' => $role->id]);

echo "seeded: ".count($devices)." devices, ".MgmtJob::count()." jobs\n";
