<?php

// Modified by GIA Consulting: rebuild Laravel's config + route caches inside a running CortenDesk
// container with the SAME environment the entrypoint used (PID 1's), not the bare `docker exec` one.
//
// Why: /entrypoint.sh exports APP_KEY (possibly generated into /data/.app_key), DB_*, CORTENDESK_* ...
// and then runs config:cache / route:cache. Those variables exist only in PID 1 (supervisord, exec'd
// by the entrypoint) and its children. `artisan config:clear` would drop the baked config, and a
// plain `docker exec ... artisan config:cache` would bake one WITHOUT APP_KEY.
//
// Usage (as root, which is required to read /proc/1/environ):
//   docker cp gia/deploy/rebuild-caches.php <c>:/tmp/gia-rebuild-caches.php
//   docker exec <c> php /tmp/gia-rebuild-caches.php
//
// Never prints any environment value. Exit 0 only if config + route caches were rebuilt and the
// cached config has a non-empty app.key.

$fail = function (string $msg): never {
    fwrite(STDERR, "rebuild-caches: ERROR: $msg\n");
    exit(1);
};

$raw = @file_get_contents('/proc/1/environ');
if ($raw === false || $raw === '') {
    $fail('cannot read /proc/1/environ (run as root inside the container)');
}

$env = [];
foreach (explode("\0", $raw) as $pair) {
    $eq = strpos($pair, '=');
    if ($eq === false || $eq === 0) {
        continue;
    }
    $env[substr($pair, 0, $eq)] = substr($pair, $eq + 1);
}
if (($env['APP_KEY'] ?? '') === '') {
    // The entrypoint exports APP_KEY from the env or /data/.app_key before exec'ing supervisord.
    $fail('PID 1 has no APP_KEY; refusing to bake a config cache without one');
}
// artisan drops to www-data on its own unless this is set; the caches must be www-data's.
unset($env['CORTENDESK_AS_ROOT']);

$exec = function (array $cmd, bool $muteErrors = false) use ($env, $fail): int {
    $p = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => STDOUT, 2 => $muteErrors ? ['file', '/dev/null', 'w'] : STDERR], $pipes, '/app', $env);
    if (! is_resource($p)) {
        $fail('cannot start '.implode(' ', $cmd));
    }

    return proc_close($p);
};
$run = function (array $cmd) use ($exec, $fail): void {
    $code = $exec($cmd);
    if ($code !== 0) {
        $fail(implode(' ', $cmd)." exited $code");
    }
    echo 'rebuild-caches: ok '.implode(' ', array_slice($cmd, 2, 1))."\n";
};

// config:cache boots the app first. If the CACHED config names a provider whose class is gone
// (e.g. right after files were removed), artisan cannot boot at all: set that cache aside once,
// rebuild from the source config, and put it back if the rebuild still fails.
$cfgFile = '/app/bootstrap/cache/config.php';
$cmd = ['php', 'artisan', 'config:cache', '--no-interaction', '-q'];
if ($exec($cmd, muteErrors: is_file($cfgFile)) !== 0) {
    if (! is_file($cfgFile)) {
        $fail('config:cache failed');
    }
    $aside = $cfgFile.'.gia-stale';
    rename($cfgFile, $aside);
    echo "rebuild-caches: cached config could not boot; rebuilding from source config\n";
    if ($exec($cmd) !== 0) {
        rename($aside, $cfgFile);
        $fail('config:cache failed even without the stale cache (old cache restored)');
    }
    unlink($aside);
}
echo "rebuild-caches: ok config:cache\n";
$run(['php', 'artisan', 'route:cache', '--no-interaction', '-q']);

// bootstrap/cache must stay www-data's (php-fpm rewrites packages/services manifests there).
foreach (glob('/app/bootstrap/cache/*') ?: [] as $f) {
    @chown($f, 'www-data');
    @chgrp($f, 'www-data');
}
@chown('/app/bootstrap/cache', 'www-data');
@chgrp('/app/bootstrap/cache', 'www-data');

// Verify without printing the key.
$cfg = @include '/app/bootstrap/cache/config.php';
if (! is_array($cfg) || ! is_string($cfg['app']['key'] ?? null) || $cfg['app']['key'] === '') {
    $fail('cached config has an EMPTY app.key');
}
if (! is_file('/app/bootstrap/cache/routes-v7.php') && glob('/app/bootstrap/cache/routes*.php') === []) {
    $fail('no route cache written');
}
echo "rebuild-caches: cached config has app.key set; route cache present\n";
