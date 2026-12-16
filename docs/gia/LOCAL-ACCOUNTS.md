<!-- Modified by GIA Consulting -->
# Local OS accounts

A global administrator can list and change a Windows device's local accounts from
the device **Manage** tab, instead of queueing a hand-written `script.run` job and
then scrubbing the password out of `mgmt_jobs` by hand.

macOS and Linux are not implemented. The panel is a separate provider
(`App\Services\Mgmt\LocalAccounts\AccountProvider`); only
`WindowsAccountProvider` exists today. On any other platform the tab explains that
and does not queue a job.

## Who can use it

Only `users.is_admin`. A client admin or a tenant-role user is refused with **403**
before a job is created:

- `POST /mgmt/devices/{device}/local-accounts/refresh`
- `POST /mgmt/devices/{device}/local-accounts/actions`

are not on `GiaTenantGate::ROUTES`, so the tenant gate answers 403. The Livewire
component `App\Livewire\Mgmt\LocalAccounts` is not on the tenant allowlist, and
`DeviceManage::setPanel('accounts')` aborts 403 for anyone else. The controller
and the service check `is_admin` again. The routes sit in the `web` group, so
production still checks the CSRF token (`PreventRequestForgery`). Pest skips that
check.

Each action is also limited per user and per device
(`config/mgmt.php` `local_accounts`, default 20/minute and 30/minute).

## What the operator sees

Refresh runs a read-only PowerShell script (`Get-LocalUser` plus the Administrators
group) and stores the parsed rows on `mgmt_local_account_snapshots` with
`fetched_at`. The table shows name, full name, enabled, is-admin, password
required, password last set, password expires or never, last logon, locked out,
and source (`Local`, `MicrosoftAccount`, `ActiveDirectory`, `AzureAD`).

Each account has a confirm dialog: reset password (masked, show/hide, optional
"must change at next logon"), remove password, set or clear "password never
expires", enable, disable, unlock. Password actions are disabled for a non-Local
account, with the note that a Microsoft account password is reset online.
Disabling the last enabled administrator is blocked. The panel polls while a job
is in progress and shows success or a short sanitised error, then refreshes the
list after a successful write.

## Where the password lives

The secret is never written into `mgmt_jobs` (params, payload, sig, output, result,
reason), an audit summary, a log line, or the Livewire snapshot after submit.

1. The stored script contains a random placeholder `GIA_LA_SLOT_<hex>`.
2. The password is stored only as `Crypt::encryptString` (the app key) on
   `mgmt_local_account_ops.ciphertext`.
3. When the heartbeat delivers the job, `LocalAccountVault::wireEnvelope` decrypts
   in memory, substitutes the base64 of the password into a copy of the script,
   re-hashes and re-signs that copy, and returns the envelope. The database row
   is not updated with those bytes. Ed25519 is deterministic, so every re-delivery
   before the job finishes is the same signature and still verifies. A uuid change
   re-signs the stored placeholder and builds a new in-memory envelope for the uuid
   the agent actually sent; the agent checks that envelope, not the stored one.
4. The script reads the slot into `GIA_LA_SECRET`, clears the env var, builds a
   `SecureString`, and calls `Set-LocalUser -Password $sec`. It deletes the temp
   file it created and tries to delete its own script file. The password is not
   passed on a process command line (`net user` is not used).
5. If the secret cannot be sealed, the placeholder script is not sent. Unsubstituted,
   it throws `secret_unavailable` and does not set the placeholder as the password.
6. On success, failure, timeout, cancel, expiry, or a sweeper pass, the ciphertext
   is set to null and any copy of the secret in that job's output, reason or result
   is replaced. A report that arrives after the wipe cannot put the secret back:
   free text is replaced with `[redacted]`. In-flight jobs are not wiped, so a
   heartbeat can still rebuild the same signed envelope.

`php artisan mgmt:redact-account-secrets` runs every minute from `MgmtServiceProvider`
(no container restart: the scheduler process picks up the new command on its next
start, and `apply.sh` already reloads php-fpm). It expires stale jobs and then
nulls any ciphertext whose job is already terminal. `JobService::expireFor` and
`cancel` call the same sweep, so a timeout or cancel does not wait for the clock.

Console audit action `mgmt.local_account` records the actor, device, account,
action and result (`queued`, then `succeeded` / `failed` / `timed_out` / …).
The summary never contains the secret.

## Tables

Create-table only. No upstream table is altered.

| Table | Purpose |
|---|---|
| `mgmt_local_account_snapshots` | Last listing for one device, plus `fetched_at` and a sanitised error |
| `mgmt_local_account_ops` | One row per local-account job: kind, account, placeholder, ciphertext, `wiped_at` |

Migration: `database/migrations/2026_12_07_000070_create_mgmt_local_account_tables.php`.
The name matches the patterns `apply.sh` already allows (`2026_12_07_*mgmt_*.php`),
so an older copy of `apply.sh` will still run it.

## Re-apply

No upstream hunks. On a newer tag, leave the six files in the table at the top of
`UPSTREAM-EDITS.md` as they are and keep this feature's files. The separately
managed hooks stay byte-identical: `FileHealthProbeLimiter.php`, the gia-enrol
provider, and GiaRecycleReenrol (not in this bundle).

Build the bundle from a commit on this branch (the manifest lists the new files;
`A` lines have no hash, edited GIA files are already listed):

```sh
gia/deploy/build-manifest.sh
gia/deploy/make-bundle.sh
```

`build-manifest.sh` rewrites `gia/deploy/MANIFEST.txt` from `v1.23.2` to `HEAD`.
Review that diff before shipping: do not let it start deploying
`FileHealthProbeLimiter.php` if production still patches that file from
`/opt/cortendesk/gia-hooks/health-limiter/`. The manifest committed with this
feature only adds the new local-account files and the migration line.

Apply on the server, still with no container restart:

```sh
gia/deploy/apply.sh cortendesk
```

That copies the files, runs `php artisan migrate --force --path=...000070_create_mgmt_local_account_tables.php`,
rebuilds the config and route caches, and reloads php-fpm. The app key must be
the same one the ciphertext was encrypted with; a rotated key cannot deliver an
in-flight reset (the script is not sent, and the sweeper still nulls the row when
the job ends).

## Tests

`tests/Feature/Mgmt/LocalAccountsTest.php` covers the listing parser, 403s for a
client admin, a tenant-role user and an ordinary user, the last-admin guard, the
signed delivery envelope and a stable in-flight re-delivery, and redaction after
success, failure, timeout, cancel and the sweeper. The secret string is asserted
absent from every table, from decoded job payloads, and from logs.
