<?php

// Modified by GIA Consulting: a fake GIA RD agent for STAGING end-to-end checks only.
//
// Speaks the console half of docs/gia/mgmt-protocol.md exactly as a real agent
// would: stock heartbeat → enrol on hint → verify every envelope (kid, Ed25519
// signature over the raw payload bytes, v, device id/uuid, window, replay) →
// report received/running/terminal → telemetry. Results are canned.
//
//   php /gia-staging/fake-agent.php --id=100200301 --uuid=R0lBLVdJTi0wMQ== \
//       --pubkey=<b64 from `php artisan mgmt:pubkey`> [--token=...] [--loop=15] [--base=http://127.0.0.1:8080]
//
// No Laravel, no secrets: it only ever holds the PUBLIC key and its own token.

$o = getopt('', ['id:', 'uuid:', 'pubkey:', 'token::', 'loop::', 'base::', 'quiet']);
foreach (['id', 'uuid', 'pubkey'] as $k) {
    if (empty($o[$k])) {
        fwrite(STDERR, "missing --$k\n");
        exit(2);
    }
}
$base = rtrim($o['base'] ?? 'http://127.0.0.1:8080', '/');
$id = $o['id'];
$uuid = $o['uuid'];
$pub = base64_decode($o['pubkey'], true);
$kid = substr(hash('sha256', $pub), 0, 8);
$stateFile = sys_get_temp_dir()."/fake-agent-$id.json";
$state = is_file($stateFile) ? json_decode(file_get_contents($stateFile), true) : [];
$state['token'] = $o['token'] ?? ($state['token'] ?? null);
$state['seen'] ??= [];
$quiet = isset($o['quiet']);
$log = function (string $m) use ($id, $quiet) {
    if (! $quiet) {
        echo date('H:i:s')." [$id] $m\n";
    }
};
$save = function () use (&$state, $stateFile) {
    $state['seen'] = array_slice($state['seen'], -500, null, true);
    file_put_contents($stateFile, json_encode($state));
};

function http(string $method, string $url, $body = null, ?string $token = null, bool $raw = false): array
{
    $ch = curl_init($url);
    $headers = ['Accept: application/json'];
    if ($token) {
        $headers[] = 'Authorization: Bearer '.$token;
    }
    if ($body !== null) {
        $headers[] = $raw ? 'Content-Type: application/octet-stream' : 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, $raw ? $body : json_encode($body));
    }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30, CURLOPT_USERAGENT => 'gia-rd-fake-agent/1.0']);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $hsize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $hdrs = [];
    foreach (explode("\r\n", substr((string) $resp, 0, $hsize)) as $line) {
        if (str_contains($line, ':')) {
            [$k, $v] = explode(':', $line, 2);
            $hdrs[strtolower(trim($k))] = trim($v);
        }
    }

    return [$code, substr((string) $resp, $hsize), $hdrs];
}

$platform = str_starts_with($uuid, 'R0lBLU1BQ') ? 'macos' : (str_starts_with($uuid, 'R0lBLUxOW') ? 'linux' : 'windows');

$telemetry = function () use ($platform, $id): array {
    $i = (int) substr($id, -1);
    $wave = sin(time() / 600 + $i) * 12;

    return [
        'ts' => time(), 'agent_version' => '1.0.0-fake', 'os' => $platform,
        'os_version' => ['windows' => 'Windows 11 Pro 24H2 (26100)', 'macos' => 'macOS 26.1', 'linux' => 'Ubuntu 24.04.3 LTS'][$platform],
        'arch' => $platform === 'macos' ? 'aarch64' : 'x86_64', 'hostname' => ['windows' => 'GIA-WIN-01', 'macos' => 'gia-mbp-02', 'linux' => 'gia-nas-03'][$platform],
        'uptime' => 90000 + time() % 86400, 'boot_time' => time() - 90000,
        'cpu_pct' => round(max(1, min(99, 22 + $wave + mt_rand(0, 8))), 1), 'cpu_count' => $platform === 'macos' ? 8 : 12,
        'mem_total' => 17179869184, 'mem_used' => (int) (17179869184 * (0.55 + $wave / 200)),
        'disks' => $platform === 'windows'
            ? [['mount' => 'C:\\', 'fs' => 'NTFS', 'total' => 511101108224, 'free' => 41101108224], ['mount' => 'D:\\', 'fs' => 'NTFS', 'total' => 1000204886016, 'free' => 700204886016]]
            : [['mount' => '/', 'fs' => $platform === 'macos' ? 'apfs' : 'ext4', 'total' => 494384795648, 'free' => 210000000000]],
        'users' => [['name' => 'gavin', 'session' => 'console', 'since' => time() - 7200]],
        'nics' => [['name' => $platform === 'windows' ? 'Ethernet' : 'en0', 'mac' => 'aa:bb:cc:00:00:0'.$i, 'ipv4' => ['192.168.50.2'.$i.'/24'], 'ipv6' => []]],
        'gateway' => '192.168.50.1', 'dns' => ['1.1.1.1'], 'elevated' => true,
        'agent_user' => $platform === 'windows' ? 'SYSTEM' : 'root', 'pending_reboot' => $platform === 'windows', 'mgmt_paused' => false,
    ];
};

/** Agent-side verification, spec §2 + §9 (reference: App\Services\Mgmt\Verifier). */
$verify = function (array $env) use ($kid, $pub, $id, $uuid, &$state): array {
    if (($env['kid'] ?? null) !== $kid) {
        return ['unknown_kid', null];
    }
    $bytes = base64_decode((string) ($env['payload'] ?? ''), true);
    $sig = base64_decode((string) ($env['sig'] ?? ''), true);
    if ($bytes === false || $sig === false || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES
        || ! sodium_crypto_sign_verify_detached($sig, $bytes, $pub)) {
        return ['bad_signature', null];
    }
    $p = json_decode($bytes, true);
    if (! is_array($p) || ($p['v'] ?? null) !== 1) {
        return ['bad_version', $p];
    }
    if (($p['device_id'] ?? null) !== $id || ($p['device_uuid'] ?? null) !== $uuid) {
        return ['wrong_device', $p];
    }
    $now = time();
    if (($p['expires_at'] ?? 0) <= $now) {
        return ['expired', $p];
    }
    if (($p['issued_at'] ?? PHP_INT_MAX) > $now + 300) {
        return ['not_yet_valid', $p];
    }
    if (isset($state['seen'][$p['job_id'] ?? ''])) {
        return ['replay', $p];
    }

    return ['ok', $p];
};

$report = function (string $job, string $st, array $extra = []) use ($base, $id, $uuid, &$state, $log) {
    [$code, $body] = http('POST', "$base/api/mgmt/report", ['id' => $id, 'uuid' => $uuid, 'job_id' => $job, 'state' => $st] + $extra, $state['token']);
    if ($code !== 200) {
        $log("report $st for $job -> HTTP $code $body");
    }
};

$run = function (array $p) use ($base, $platform, $report, $telemetry, $id, $uuid, &$state): void {
    $job = $p['job_id'];
    $a = $p['action'];
    $params = $p['params'] ?? [];
    $report($job, 'received');
    $report($job, 'running', ['started_at' => time()]);
    $done = fn (array $result = [], string $output = '', int $exit = 0, string $st = 'succeeded') => $report($job, $st, array_filter([
        'exit_code' => $exit, 'output' => $output ?: null, 'result' => $result ?: null, 'finished_at' => time(),
    ], fn ($v) => $v !== null));

    switch ($a) {
        case 'agent.ping':
            $done(['version' => '1.0.0-fake', 'elevated' => true]);
            break;
        case 'status.refresh':
            http('POST', "$base/api/mgmt/telemetry", ['id' => $id, 'uuid' => $uuid] + $telemetry(), $state['token']);
            $done();
            break;
        case 'proc.list':
            $done(['processes' => [
                ['pid' => 4, 'name' => 'System', 'user' => 'SYSTEM', 'cpu' => 0.3, 'mem' => 151552],
                ['pid' => 1240, 'name' => $platform === 'windows' ? 'explorer.exe' : 'Finder', 'user' => 'gavin', 'cpu' => 1.1, 'mem' => 182452224],
                ['pid' => 4410, 'name' => 'msedge.exe', 'user' => 'gavin', 'cpu' => round(mt_rand(10, 300) / 10, 1), 'mem' => 512000000],
                ['pid' => 2288, 'name' => 'GIA RD', 'user' => 'SYSTEM', 'cpu' => 0.8, 'mem' => 64000000],
            ]]);
            break;
        case 'svc.list':
            $done(['services' => [
                ['name' => 'Spooler', 'display' => 'Print Spooler', 'state' => 'running', 'start' => 'auto'],
                ['name' => 'wuauserv', 'display' => 'Windows Update', 'state' => 'stopped', 'start' => 'manual'],
                ['name' => 'VeeamEndpointBackupSvc', 'display' => 'Veeam Agent for Microsoft Windows', 'state' => 'stopped', 'start' => 'auto'],
                ['name' => 'GIARD', 'display' => 'GIA RD Service', 'state' => 'running', 'start' => 'auto'],
            ]]);
            break;
        case 'software.list':
            $done(['software' => [
                ['name' => 'Google Chrome', 'version' => '143.0.7499.41', 'publisher' => 'Google LLC', 'source' => 'registry'],
                ['name' => '7-Zip 24.09 (x64)', 'version' => '24.09', 'publisher' => 'Igor Pavlov', 'source' => 'registry'],
                ['name' => 'GIA RD', 'version' => '1.4.4', 'publisher' => 'GIA Consulting', 'source' => 'registry'],
            ]]);
            break;
        case 'net.info':
            $done(['nics' => $telemetry()['nics'], 'routes' => [['dest' => '0.0.0.0/0', 'gateway' => '192.168.50.1', 'iface' => 'Ethernet']], 'dns' => ['1.1.1.1']]);
            break;
        case 'logs.query':
            $done(['entries' => [['time' => time() - 120, 'level' => 'error', 'source' => 'Disk', 'message' => 'The device, \\Device\\Harddisk1\\DR1, has a bad block.']]]);
            break;
        case 'script.run':
            $content = base64_decode($params['content_b64'] ?? '', true);
            if ($content === false || hash('sha256', $content) !== ($params['sha256'] ?? '')) {
                $report($job, 'rejected', ['reason' => 'script_hash_mismatch']);
                break;
            }
            if (str_contains($content, 'GIA_LA_LIST')) {
                $done(['exit' => 0], "GIA_LA_LIST_BEGIN\n".json_encode([
                    ['name' => 'Administrator', 'full_name' => '', 'enabled' => true, 'is_admin' => true, 'password_required' => true, 'password_last_set' => '2026-01-02T03:04:05+00:00', 'password_expires' => null, 'password_never_expires' => true, 'last_logon' => '2026-06-01T00:00:00+00:00', 'locked_out' => false, 'source' => 'Local'],
                    ['name' => 'gavin', 'full_name' => 'Gavin', 'enabled' => true, 'is_admin' => true, 'password_required' => true, 'password_last_set' => '2026-02-02T00:00:00+00:00', 'password_expires' => '2026-08-02T00:00:00+00:00', 'password_never_expires' => false, 'last_logon' => '2026-12-01T08:30:00+00:00', 'locked_out' => false, 'source' => 'Local'],
                    ['name' => 'Guest', 'full_name' => 'Guest', 'enabled' => false, 'is_admin' => false, 'password_required' => false, 'password_last_set' => null, 'password_expires' => null, 'password_never_expires' => true, 'last_logon' => null, 'locked_out' => false, 'source' => 'Local'],
                    ['name' => 'localuser', 'full_name' => 'Local User', 'enabled' => true, 'is_admin' => false, 'password_required' => true, 'password_last_set' => '2026-03-03T00:00:00+00:00', 'password_expires' => null, 'password_never_expires' => true, 'last_logon' => null, 'locked_out' => true, 'source' => 'Local'],
                    ['name' => 'msuser', 'full_name' => 'MS User', 'enabled' => true, 'is_admin' => false, 'password_required' => true, 'password_last_set' => null, 'password_expires' => null, 'password_never_expires' => false, 'last_logon' => '2026-11-11T00:00:00+00:00', 'locked_out' => false, 'source' => 'MicrosoftAccount'],
                ])."\nGIA_LA_LIST_END\n");
                break;
            }
            if (str_contains($content, 'GIA_LA_ACTION')) {
                // Never echo the script: a reset carries the sealed secret in the file.
                $done(['exit' => 0], "GIA_LA_OK\n");
                break;
            }
            $done(['exit' => 0], 'fake agent: would run '.strlen($content)." bytes of {$params['interpreter']}\nOK\n");
            break;
        case 'software.install':
        case 'file.push':
            $report($job, 'downloading', ['progress' => ['done' => 0, 'total' => (int) ($params['size'] ?? 0)]]);
            [$code, $bytes, $hdrs] = http('GET', $base.$params['url_path'], null, $state['token']);
            if ($code !== 200) {
                $done([], "download HTTP $code", 1, 'failed');
                break;
            }
            $report($job, 'verifying', ['progress' => ['done' => strlen($bytes), 'total' => (int) ($params['size'] ?? 0)]]);
            if (hash('sha256', $bytes) !== ($params['sha256'] ?? '') || ($hdrs['x-content-sha256'] ?? '') !== ($params['sha256'] ?? '')) {
                $done([], 'sha256 mismatch', 1, 'failed');
                break;
            }
            if ($a === 'software.install') {
                $report($job, 'installing');
                $done([], 'installed '.($params['filename'] ?? 'package').' (fake)', $params['kind'] === 'msi' ? 3010 : 0);
            } else {
                $done([], 'wrote '.strlen($bytes).' bytes to '.($params['dest_path'] ?? '?'));
            }
            break;
        case 'file.pull':
            $data = "fake agent log for {$params['path']}\n".str_repeat("line\n", 20);
            [$code, $body] = http('POST', "$base/api/mgmt/upload/$job", $data, $state['token'], true);
            $code === 200 ? $done(json_decode($body, true) ?: []) : $done([], "upload HTTP $code", 1, 'failed');
            break;
        default:
            // power.*, session.*, user.message, wol.send, svc.control, proc.kill, pkgmgr.*, agent.pause...
            $done([], "fake agent: $a accepted");
    }
};

do {
    [$code, $body] = http('POST', "$base/api/heartbeat", ['id' => $id, 'uuid' => $uuid, 'ver' => 1004004, 'conns' => []]);
    $hb = json_decode($body, true) ?: [];
    $mgmt = $hb['gia_mgmt'] ?? null;

    if (($mgmt['enroll'] ?? 0) === 1 || ! $state['token']) {
        $nonce = $state['nonce'] ??= bin2hex(random_bytes(16));
        [$c, $b] = http('POST', "$base/api/mgmt/enroll", ['id' => $id, 'uuid' => $uuid, 'nonce' => $nonce, 'agent_version' => '1.0.0-fake', 'os' => $platform, 'arch' => 'x86_64']);
        $log("enroll -> HTTP $c");
        if ($c === 200) {
            $state['token'] = json_decode($b, true)['token'];
            unset($state['nonce']);
        }
        $save();
    }

    foreach ($mgmt['jobs'] ?? [] as $env) {
        [$verdict, $p] = $verify($env);
        $jobId = (string) ($p['job_id'] ?? '');
        if ($verdict === 'replay') {
            continue; // already handled: the console re-delivers until a report lands
        }
        $state['seen'][$jobId ?: bin2hex(random_bytes(4))] = time();
        $save();
        if ($verdict !== 'ok') {
            $log("REJECT $jobId: $verdict");
            if ($jobId !== '') {
                $report($jobId, 'rejected', ['reason' => $verdict]);
            }

            continue;
        }
        $log("run {$p['action']} $jobId");
        $run($p);
    }

    if ($state['token']) {
        [$c] = http('POST', "$base/api/mgmt/telemetry", ['id' => $id, 'uuid' => $uuid] + $telemetry(), $state['token']);
        if ($c === 401) {
            $log('telemetry 401: token revoked, will re-enrol');
            $state['token'] = null;
            $save();
        }
    }

    if (isset($o['loop'])) {
        sleep(max(2, (int) $o['loop']));
    }
} while (isset($o['loop']));
