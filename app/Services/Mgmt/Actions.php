<?php

// Modified by GIA Consulting: GIA RD remote management (docs/gia/mgmt-protocol.md §6).

namespace App\Services\Mgmt;

/**
 * The action table of spec §6: parameter validation (identical rules to the
 * agent's), default lifetimes and the permission each action needs.
 *
 * validate() returns the params exactly as they will be signed and throws
 * InvalidParams with a short operator-facing reason otherwise. Unknown keys
 * are refused rather than dropped, so nothing unsigned-by-intent ever ships.
 */
final class Actions
{
    public const MAC_RE = '/^[0-9a-f]{2}(:[0-9a-f]{2}){5}$/';

    public const SVC_RE = '/^[A-Za-z0-9_.@-]{1,128}$/';

    public const PKG_ID_RE = '/^[A-Za-z0-9._+@\/-]{1,128}$/';

    public const UNIT_RE = '/^[A-Za-z0-9_.@:-]{1,128}$/';

    public const GUID_RE = '/^\{?[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12}\}?$/';

    public const MAX_PULL = 104857600; // 100 MiB

    /**
     * action => [ttl class, resource, level, phase]
     * ttl class: power (120 s) | info (10 min) | long (24 h).
     */
    public const TABLE = [
        'agent.ping' => ['info', 'manage', 'operator', 1],
        'status.refresh' => ['info', 'manage', 'operator', 1],
        'power.restart' => ['power', 'manage', 'operator', 1],
        'power.shutdown' => ['power', 'manage', 'operator', 1],
        'session.lock' => ['power', 'manage', 'operator', 1],
        'session.logoff' => ['power', 'manage', 'operator', 1],
        'user.message' => ['power', 'manage', 'operator', 1],
        'wol.send' => ['power', 'manage', 'operator', 1],
        'agent.pause' => ['info', 'manage', 'admin', 1],
        'logs.query' => ['info', 'manage', 'operator', 2],
        'proc.list' => ['info', 'manage', 'operator', 2],
        'proc.kill' => ['power', 'manage', 'operator', 2],
        'svc.list' => ['info', 'manage', 'operator', 2],
        'svc.control' => ['power', 'manage', 'operator', 2],
        'software.list' => ['info', 'manage', 'operator', 2],
        'net.info' => ['info', 'manage', 'operator', 2],
        'script.run' => ['long', 'scripts', 'operator', 2],
        'file.push' => ['long', 'manage', 'admin', 2],
        'file.pull' => ['long', 'manage', 'admin', 2],
        'software.install' => ['long', 'software', 'operator', 2],
        'software.uninstall' => ['long', 'software', 'admin', 3],
        'pkgmgr.install' => ['long', 'software', 'operator', 3],
        'pkgmgr.uninstall' => ['long', 'software', 'admin', 3],
    ];

    /** Actions that interrupt the person at the machine: user-visible notice. */
    public const POWER = ['power.restart', 'power.shutdown', 'session.logoff', 'session.lock'];

    /** Actions that need the step-up (password / 2FA) re-confirmation. */
    public const STEP_UP = ['software.uninstall', 'pkgmgr.uninstall'];

    /** Actions whose url_path the console fills in itself. */
    public const DOWNLOADS = ['file.push', 'software.install'];

    public static function known(string $action): bool
    {
        return isset(self::TABLE[$action]);
    }

    public static function ttl(string $action): int
    {
        $class = self::TABLE[$action][0] ?? 'info';

        return (int) config('mgmt.expiry.'.$class, match ($class) {
            'power' => 120,
            'long' => 86400,
            default => 600,
        });
    }

    /** @return array{0:string,1:string} [resource, level] */
    public static function permission(string $action): array
    {
        return [self::TABLE[$action][1] ?? 'manage', self::TABLE[$action][2] ?? 'admin'];
    }

    public static function urlPath(string $jobUlid): string
    {
        return '/api/mgmt/download/'.$jobUlid;
    }

    /**
     * @param  array<string,mixed>  $p
     * @return array<string,mixed>
     *
     * @throws InvalidParams
     */
    public static function validate(string $action, array $p): array
    {
        if (! self::known($action)) {
            throw new InvalidParams('unsupported_action');
        }

        return match ($action) {
            'agent.ping', 'status.refresh', 'session.lock', 'proc.list', 'svc.list', 'software.list', 'net.info' => self::only($p, []),
            'power.restart', 'power.shutdown' => self::power($p),
            'session.logoff' => self::logoff($p),
            'user.message' => self::message($p),
            'wol.send' => self::wol($p),
            'agent.pause' => self::pause($p),
            'logs.query' => self::logs($p),
            'proc.kill' => self::procKill($p),
            'svc.control' => self::svcControl($p),
            'script.run' => self::script($p),
            'file.push' => self::filePush($p),
            'file.pull' => self::filePull($p),
            'software.install' => self::install($p),
            'software.uninstall' => self::uninstall($p),
            'pkgmgr.install', 'pkgmgr.uninstall' => self::pkgmgr($p),
        };
    }

    // ------------------------------------------------------------------ rules

    private static function power(array $p): array
    {
        self::only($p, ['delay', 'message', 'force']);
        $out = ['delay' => self::int($p, 'delay', 0, 3600, required: true)];
        if (array_key_exists('message', $p) && $p['message'] !== null && $p['message'] !== '') {
            $out['message'] = self::str($p, 'message', 256, multiline: true);
        }
        if (array_key_exists('force', $p)) {
            $out['force'] = self::bool($p, 'force');
        }

        return $out;
    }

    private static function logoff(array $p): array
    {
        self::only($p, ['user', 'delay', 'message']);
        $out = [];
        if (isset($p['user']) && $p['user'] !== '') {
            $out['user'] = self::str($p, 'user', 128);
        }
        if (array_key_exists('delay', $p)) {
            $out['delay'] = self::int($p, 'delay', 0, 600, required: true);
        }
        if (isset($p['message']) && $p['message'] !== '') {
            $out['message'] = self::str($p, 'message', 256, multiline: true);
        }

        return $out;
    }

    private static function message(array $p): array
    {
        self::only($p, ['title', 'message']);
        $out = [];
        if (isset($p['title']) && $p['title'] !== '') {
            $out['title'] = self::str($p, 'title', 64);
        }
        $out['message'] = self::str($p, 'message', 1024, multiline: true, required: true);

        return $out;
    }

    private static function wol(array $p): array
    {
        self::only($p, ['macs', 'broadcast', 'port']);
        $macs = $p['macs'] ?? null;
        if (! is_array($macs) || $macs === [] || count($macs) > 32 || ! array_is_list($macs)) {
            throw new InvalidParams('macs: 1 to 32 MAC addresses');
        }
        $norm = [];
        foreach ($macs as $mac) {
            $mac = is_string($mac) ? strtolower(str_replace('-', ':', trim($mac))) : '';
            if (! preg_match(self::MAC_RE, $mac)) {
                throw new InvalidParams('macs: invalid MAC address');
            }
            $norm[] = $mac;
        }
        $out = ['macs' => array_values(array_unique($norm))];
        if (isset($p['broadcast']) && $p['broadcast'] !== '') {
            if (! is_string($p['broadcast']) || filter_var($p['broadcast'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                throw new InvalidParams('broadcast: IPv4 address');
            }
            $out['broadcast'] = $p['broadcast'];
        }
        if (array_key_exists('port', $p)) {
            $out['port'] = self::int($p, 'port', 1, 65535, required: true);
        }

        return $out;
    }

    private static function pause(array $p): array
    {
        self::only($p, ['paused']);
        if (! array_key_exists('paused', $p)) {
            throw new InvalidParams('paused: required');
        }

        return ['paused' => self::bool($p, 'paused')];
    }

    private static function logs(array $p): array
    {
        self::only($p, ['source', 'level', 'since_minutes', 'limit', 'unit']);
        $out = ['source' => self::enum($p, 'source', ['system', 'application', 'security', 'journal', 'unified'], required: true)];
        if (isset($p['level']) && $p['level'] !== '') {
            $out['level'] = self::enum($p, 'level', ['critical', 'error', 'warning', 'info']);
        }
        $out['since_minutes'] = array_key_exists('since_minutes', $p) ? self::int($p, 'since_minutes', 1, 1440, required: true) : 60;
        $out['limit'] = array_key_exists('limit', $p) ? self::int($p, 'limit', 1, 500, required: true) : 100;
        if (isset($p['unit']) && $p['unit'] !== '') {
            $out['unit'] = self::regex($p, 'unit', self::UNIT_RE);
        }

        return $out;
    }

    private static function procKill(array $p): array
    {
        self::only($p, ['pid', 'name']);

        return [
            'pid' => self::int($p, 'pid', 1, PHP_INT_MAX, required: true),
            'name' => self::str($p, 'name', 256, required: true),
        ];
    }

    private static function svcControl(array $p): array
    {
        self::only($p, ['name', 'op']);

        return [
            'name' => self::regex($p, 'name', self::SVC_RE),
            'op' => self::enum($p, 'op', ['start', 'stop', 'restart'], required: true),
        ];
    }

    private static function script(array $p): array
    {
        self::only($p, ['interpreter', 'content_b64', 'sha256', 'timeout', 'run_as']);
        $out = ['interpreter' => self::enum($p, 'interpreter', ['powershell', 'cmd', 'bash', 'zsh', 'sh'], required: true)];
        $b64 = $p['content_b64'] ?? null;
        $content = is_string($b64) ? base64_decode($b64, true) : false;
        if ($content === false || $content === '') {
            throw new InvalidParams('content_b64: base64 script content');
        }
        if (strlen($content) > 1024 * 1024) {
            throw new InvalidParams('content_b64: script larger than 1 MiB');
        }
        $sha = self::sha($p, 'sha256');
        if (! hash_equals(hash('sha256', $content), $sha)) {
            throw new InvalidParams('sha256: does not match content');
        }
        $out['content_b64'] = $b64;
        $out['sha256'] = $sha;
        $out['timeout'] = self::int($p, 'timeout', 1, 3600, required: true);
        if (isset($p['run_as']) && $p['run_as'] !== '') {
            $out['run_as'] = self::enum($p, 'run_as', ['system', 'user']);
        }

        return $out;
    }

    private static function filePush(array $p): array
    {
        self::only($p, ['url_path', 'sha256', 'size', 'dest_path']);

        return [
            'url_path' => self::urlPathParam($p),
            'sha256' => self::sha($p, 'sha256'),
            'size' => self::int($p, 'size', 0, PHP_INT_MAX, required: true),
            'dest_path' => self::path($p, 'dest_path'),
        ];
    }

    private static function filePull(array $p): array
    {
        self::only($p, ['path', 'max_bytes']);

        return [
            'path' => self::path($p, 'path'),
            'max_bytes' => self::int($p, 'max_bytes', 1, self::MAX_PULL, required: true),
        ];
    }

    private static function install(array $p): array
    {
        self::only($p, ['package_id', 'url_path', 'sha256', 'size', 'kind', 'args', 'filename']);
        $out = [
            'package_id' => self::int($p, 'package_id', 1, PHP_INT_MAX, required: true),
            'url_path' => self::urlPathParam($p),
            'sha256' => self::sha($p, 'sha256'),
            'size' => self::int($p, 'size', 1, PHP_INT_MAX, required: true),
            'kind' => self::enum($p, 'kind', ['msi', 'exe', 'pkg', 'deb', 'rpm', 'dmg'], required: true),
        ];
        if (isset($p['args']) && $p['args'] !== '') {
            $out['args'] = self::str($p, 'args', 1024);
        }
        $out['filename'] = self::filename($p, 'filename');

        return $out;
    }

    private static function uninstall(array $p): array
    {
        self::only($p, ['kind', 'product_code', 'uninstall_cmd', 'pkg_id', 'app_path']);
        $out = ['kind' => self::enum($p, 'kind', ['msi', 'exe', 'pkg', 'deb', 'rpm', 'dmg'], required: true)];
        $given = 0;
        if (isset($p['product_code']) && $p['product_code'] !== '') {
            $out['product_code'] = self::regex($p, 'product_code', self::GUID_RE);
            $given++;
        }
        if (isset($p['uninstall_cmd']) && $p['uninstall_cmd'] !== '') {
            $out['uninstall_cmd'] = self::str($p, 'uninstall_cmd', 1024);
            $given++;
        }
        if (isset($p['pkg_id']) && $p['pkg_id'] !== '') {
            $out['pkg_id'] = self::regex($p, 'pkg_id', self::PKG_ID_RE);
            $given++;
        }
        if (isset($p['app_path']) && $p['app_path'] !== '') {
            $out['app_path'] = self::path($p, 'app_path');
            $given++;
        }
        if ($given === 0) {
            throw new InvalidParams('one of product_code, uninstall_cmd, pkg_id, app_path is required');
        }

        return $out;
    }

    private static function pkgmgr(array $p): array
    {
        self::only($p, ['manager', 'id']);

        return [
            'manager' => self::enum($p, 'manager', ['winget', 'choco', 'brew', 'apt', 'dnf'], required: true),
            'id' => self::regex($p, 'id', self::PKG_ID_RE),
        ];
    }

    // ---------------------------------------------------------------- helpers

    /** Refuse keys the action does not define. */
    private static function only(array $p, array $allowed): array
    {
        $extra = array_diff(array_keys($p), $allowed);
        if ($extra !== []) {
            throw new InvalidParams('unknown parameter: '.implode(', ', $extra));
        }

        return [];
    }

    private static function int(array $p, string $key, int $min, int $max, bool $required = false): int
    {
        $v = $p[$key] ?? null;
        if (is_string($v) && preg_match('/^-?\d+$/', $v)) {
            $v = (int) $v;
        }
        if (! is_int($v) || $v < $min || $v > $max) {
            throw new InvalidParams("{$key}: integer {$min}..{$max}");
        }

        return $v;
    }

    private static function bool(array $p, string $key): bool
    {
        $v = $p[$key] ?? null;
        if (! is_bool($v)) {
            throw new InvalidParams("{$key}: true or false");
        }

        return $v;
    }

    private static function str(array $p, string $key, int $max, bool $multiline = false, bool $required = false): string
    {
        $v = $p[$key] ?? null;
        if (! is_string($v) || ! mb_check_encoding($v, 'UTF-8')) {
            throw new InvalidParams("{$key}: text");
        }
        if ($required && trim($v) === '') {
            throw new InvalidParams("{$key}: required");
        }
        if (mb_strlen($v) > $max) {
            throw new InvalidParams("{$key}: at most {$max} characters");
        }
        $ctrl = $multiline ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/';
        if (preg_match($ctrl, $v)) {
            throw new InvalidParams("{$key}: control characters are not allowed");
        }

        return $v;
    }

    private static function enum(array $p, string $key, array $allowed, bool $required = false): string
    {
        $v = $p[$key] ?? null;
        if (! is_string($v) || ! in_array($v, $allowed, true)) {
            throw new InvalidParams("{$key}: one of ".implode('|', $allowed));
        }

        return $v;
    }

    private static function regex(array $p, string $key, string $re): string
    {
        $v = $p[$key] ?? null;
        if (! is_string($v) || ! preg_match($re, $v)) {
            throw new InvalidParams("{$key}: invalid format");
        }

        return $v;
    }

    private static function sha(array $p, string $key): string
    {
        $v = $p[$key] ?? null;
        if (! is_string($v) || ! preg_match('/^[0-9a-f]{64}$/', $v)) {
            throw new InvalidParams("{$key}: 64 lowercase hex characters");
        }

        return $v;
    }

    private static function urlPathParam(array $p): string
    {
        $v = $p['url_path'] ?? null;
        if (! is_string($v) || ! preg_match('#^/api/mgmt/download/[0-9A-HJKMNP-TV-Z]{26}$#', $v)) {
            throw new InvalidParams('url_path: /api/mgmt/download/{job_id}');
        }

        return $v;
    }

    private static function path(array $p, string $key): string
    {
        $v = self::str($p, $key, 1024, required: true);
        // Absolute paths only: C:\..., \\server\share, or /...
        if (! preg_match('#^([A-Za-z]:[\\\\/]|\\\\\\\\|/)#', $v)) {
            throw new InvalidParams("{$key}: absolute path");
        }

        return $v;
    }

    private static function filename(array $p, string $key): string
    {
        $v = self::str($p, $key, 255, required: true);
        if (preg_match('#[\\\\/:*?"<>|]#', $v) || $v === '.' || $v === '..') {
            throw new InvalidParams("{$key}: plain file name");
        }

        return $v;
    }
}
