<?php

// Modified by GIA Consulting: GIA RD remote management (docs/gia/mgmt-protocol.md).
// Licence: AGPL-3.0, same as CortenDesk.

return [

    /*
    | Console-side kill switch. false = the heartbeat carries nothing, every
    | /api/mgmt endpoint answers 503 and no job can be created. A second,
    | runtime switch (mgmt_settings `paused_all`) lives on the Management
    | settings page so an administrator can stop everything without a restart.
    */
    'enabled' => (bool) env('MGMT_ENABLED', true),

    /*
    | Ed25519 signing key: base64 of the 64-byte sodium secret key, mode 0600.
    | Created by `php artisan mgmt:keygen` (refuses to overwrite). Never commit.
    */
    'signing_key_path' => env('MGMT_SIGNING_KEY_PATH', '/data/mgmt/signing.key'),

    /* Package library storage root (spec §8). */
    'package_path' => env('MGMT_PACKAGE_PATH', '/data/mgmt/packages'),

    /* Files pushed with file.push and files pulled from devices (file.pull). */
    'files_path' => env('MGMT_FILES_PATH', '/data/mgmt/files'),

    /* Chunk size for the browser package upload, bytes (stays under nginx's 32 MB body limit). */
    'upload_chunk_bytes' => (int) env('MGMT_UPLOAD_CHUNK_BYTES', 8 * 1024 * 1024),

    /* Largest package accepted, MB. */
    'package_max_mb' => (int) env('MGMT_PACKAGE_MAX_MB', 4096),

    /* Heartbeat delivery (spec §2). */
    'heartbeat' => [
        'max_jobs' => 10,
        // Send `enroll: 1` to approved devices with no active token. Stock
        // RustDesk clients ignore the key; set false to keep their heartbeat
        // replies byte-identical until you start rolling out the GIA RD agent.
        'enroll_hint' => (bool) env('MGMT_ENROLL_HINT', true),
        // Optional hint the agent may use to poll faster while jobs are queued (P3).
        'fast_poll_seconds' => (int) env('MGMT_FAST_POLL_SECONDS', 5),
    ],

    /* Default job lifetimes, seconds (spec §2). */
    'expiry' => [
        'power' => 120,
        'info' => 600,
        'long' => 86400,
    ],

    /* A job delivered but never reported is timed out this long after its expiry. */
    'report_grace_seconds' => 86400,

    /* Jobs and their output are kept this many days (0 = forever). */
    'job_retention_days' => (int) env('MGMT_JOB_RETENTION_DAYS', 90),

    /* Telemetry (spec §5). */
    'telemetry' => [
        'history_interval_seconds' => 300,
        'history_retention_hours' => (int) env('MGMT_TELEMETRY_RETENTION_HOURS', 24),
        // Telemetry older than this counts as stale on the Manage tab.
        'stale_seconds' => 180,
    ],

    /* Package downloads: how many times one job may fetch its file. */
    'download_max_per_job' => 5,

    /* Step-up (password, plus TOTP when enrolled) stays valid this long. */
    'step_up_seconds' => 600,

    /* Rate limits, requests per minute (per device / per IP). */
    'rate' => [
        'enroll_per_ip' => 30,
        'agent_per_device' => 120,
        'agent_per_ip' => 2000,
    ],

    'alerts' => [
        'offline_minutes' => 10,
        'disk_free_pct' => 10,
        'cpu_pct' => 90,
        'mem_pct' => 90,
        'sustained_minutes' => 15,
        'timezone' => env('MGMT_ALERT_TIMEZONE', 'Australia/Melbourne'),
        'digest_time' => '07:30',
    ],

    /*
    | Local OS account actions (super-admins). Counted per user and per device.
    */
    'local_accounts' => [
        'per_user_per_minute' => (int) env('MGMT_LA_PER_USER', 20),
        'per_device_per_minute' => (int) env('MGMT_LA_PER_DEVICE', 30),
    ],

    /*
    | Mail. Alerts go through the console's own SMTP settings (Settings →
    | Email) when they are switched on, otherwise NOT sent unless
    | MGMT_MAIL_ENV_FALLBACK=true (then the .env mailer, log on staging). An empty from address falls back to Settings → Email.
    */
    'mail' => [
        'from_address' => env('MGMT_MAIL_FROM_ADDRESS', 'rd@giaconsulting.com.au'),
        'from_name' => env('MGMT_MAIL_FROM_NAME', 'GIA RD'),
        'subject_prefix' => env('MGMT_MAIL_SUBJECT_PREFIX', '[GIA RD]'),
        'use_env_mailer_when_smtp_off' => (bool) env('MGMT_MAIL_ENV_FALLBACK', false),
    ],
];
