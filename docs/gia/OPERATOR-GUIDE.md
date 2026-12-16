<!-- Modified by GIA Consulting -->
# GIA RD remote management: operator guide

Remote management lets the console send **signed jobs** to the GIA RD agent on
each device: restart, message, scripts, installs, file transfer and more.
The agent picks jobs up from the normal heartbeat, verifies the signature,
runs the job and reports back. The console also shows live status (CPU,
memory, disks, users, network), 24-hour charts, and emails alerts.

Protocol: `docs/gia/mgmt-protocol.md`. Security: `SECURITY-REVIEW.md`.
Installation and rollback: section 9 below.

## 1. First-time setup

1. **Deploy** with `gia/deploy/apply.sh` (section 9). The tables are created and the feature is live.
   Nothing is sent to any device yet: without a signing key the console creates no jobs, and the
   heartbeat stays exactly as stock.
2. **Create the signing key** (once):
   `docker exec -u www-data <container> php /app/artisan mgmt:keygen`
   It prints the **public** key and the key id (kid) only. Give both to the agent build/config.
   Back up `/data/mgmt/signing.key` offline. It never leaves the server and is never shown again.
   `php artisan mgmt:pubkey` re-prints the public key at any time.
3. **Agents enrol themselves.** After step 2, a device without a management token sees
   `enroll: 1` in its heartbeat and enrols once. Each enrolment is audited and raises the
   "Device enrolled for management" alert.
4. **Permissions:** under **Remote management → Settings** (`/mgmt/settings`), give delegated roles
   their levels (section 2). Super-admins already have everything. Everyone else has **nothing**
   until you grant it.
5. **Alerts:** under **Alerts** (`/mgmt/alerts`), check the recipients. With no recipients a rule mails
   every active super-admin who has an email address. Alerts go out only through
   **Settings → Outbound Email (SMTP)**. While that is disabled, alerts are still recorded but nobody is
   emailed: the Alerts page shows a yellow "Alert emails are not being sent" banner, history rows say
   "not sent (mail off)", and the log gets one warning a day. (Using the server's `.env` mailer instead
   is opt-in only: `MGMT_MAIL_ENV_FALLBACK=true`. Production leaves it off.) The sender
   is `GIA RD <rd@giaconsulting.com.au>`, the subject is `[GIA RD] <device> - <alert>`, and times are
   Australia/Melbourne.

Until the branded sidebar gets its links (OVERLAY-CHANGES.md), use the device page's **Manage** tab,
the **⋮** menu on the Devices list, or go to `/mgmt/jobs` directly. Every `/mgmt` page has a tab bar
linking the others.

## 2. Permissions

There are three areas, each with a level: **none < viewer < operator < admin**.

| Area | viewer | operator | admin |
|---|---|---|---|
| **manage** | see Manage tab, status, history | refresh/ping, restart, shut down, lock, log off, message, Wake-on-LAN, processes (list/kill), services (list/start/stop/restart), logs, software list, network | pause/resume agent, reset token, file push/pull, kill switch, settings page |
| **scripts** | see library | run scripts marked *operator-safe* | run any saved script, **ad-hoc scripts** (step-up), edit library |
| **software** | see packages | install packages, package-manager install | upload/delete packages, catalogue, **uninstall** (step-up), group-wide deploys (step-up) |

- Devices are always limited to what the user can already see in the Devices list. Management
  never widens visibility.
- Only super-admins can change the permission matrix.
- **Step-up** re-asks the password, plus the 2FA code if the user has 2FA. It is valid for 10 minutes
  and allows 5 attempts per 5 minutes. It is needed for uninstalls, ad-hoc scripts, deploys to a
  whole group, and deploys to more than 10 devices.

## 3. The Manage tab (device page)

**Action bar:** Restart · Shut down · Lock · Log off · Message user · Wake-on-LAN · Refresh status ·
Terminal/Files (open the web client) · Remote control · Pause management · Reset management token.

- **Restart, shut down and log off** default to a 60-second warning when someone is logged in
  (0 when nobody is). Set the delay (0–3600 s) and an optional message. *Force* closes apps
  without saving.
- **Wake-on-LAN** needs an *online, enrolled* device on the same network to send the magic
  packet. The console picks one on the same /24 (falling back to the same public IP) and lets
  you choose. Bulk wake from the Devices list picks a relay per device.
- **Pause management** asks the agent to stop taking jobs (its own kill switch).
  **Reset management token** revokes the token; the agent re-enrols on its next heartbeat.

**Panels:**
- **Status:** live tiles, disks, users, agent, network, 24 h CPU/memory/disk charts (with a table
  view), and recent jobs.
- **Processes:** list, filter, kill (confirm).
- **Services:** list, filter, start/stop/restart (confirm).
- **Logs:** query by source, level, time range and limit.
- **Software:** installed list; install from the package library or the package-manager catalogue;
  uninstall by recipe or manually (MSI product code, uninstall command, pkg id or .app path).
- **Network:** interfaces, routes, DNS.
- **Scripts:** run a saved script, or write an ad-hoc one (PowerShell/cmd/bash/zsh/sh; timeout;
  run as system or the logged-in user).
- **Files:** push a file (chunked upload, sha256 verified by the agent); pull a file (up to 32 MiB).
  Pulled files are downloadable by manage admins.
- **History:** every job for the device with output, exit code and timings; CSV export.

**Job states.**
- Delivery: *queued* → *sent* → *received/running* (or *downloading → verifying → installing*).
- Outcomes: *succeeded*, *failed*, *rejected* (the agent refused it, with a reason),
  *reboot_required* (installer exit 3010/1641), *timed_out*, *expired* (never delivered in time),
  *cancelled* (withdrawn while queued).
- Time-to-live: power and session actions 2 minutes, information queries 10 minutes,
  scripts/installs/files 24 hours.

## 4. Devices list

- The **⋮** menu on each row opens the Manage tab, or runs restart, shut down, message or Wake-on-LAN.
- With rows selected, **bulk actions** offer restart, shut down, lock, message, wake, refresh, run a
  script, or install a package. They create a *batch* you can follow on the Jobs page.
- **Canary:** set N to run on the first N devices first. The rest start only if every canary
  succeeds, and are cancelled if one fails.

## 5. Packages and scripts

**Packages** (`/mgmt/packages`, software admin):
- Upload MSI/EXE/PKG/DMG/DEB/RPM in 8 MB chunks with a progress bar (up to 4 GB).
  The console computes sha256, and the agent re-checks it before installing.
- Set the silent arguments, an **uninstall recipe** (product code, uninstall command, pkg id or app
  path) and optional detection.
- **Deploy** to chosen devices or a whole group, optionally with a canary. Only devices on the
  package's platform are targeted.
- The **catalogue** lists winget / Chocolatey / Homebrew / apt / dnf package ids for package-manager installs.

**Scripts** (`/mgmt/scripts`): a library with interpreter, timeout and run-as. Mark a script
*operator-safe* to let operators run it. Content is hashed, and the agent refuses a script whose
hash does not match.

## 6. Jobs and schedules (`/mgmt/jobs`)

- Batches with per-state counts and progress. Filter fleet-wide jobs by state, action or text.
- **Schedules:** status refresh, restart, script run, software inventory or ping, run *once*,
  *daily* or *weekly* at a Melbourne-time hour.
  - A schedule runs with its creator's permissions, re-checked every run. It is skipped and audited
    if the creator lost access.

## 7. Alerts (`/mgmt/alerts`)

| Type | Fires when | Parameters |
|---|---|---|
| Device offline | not seen for N minutes | `minutes` (10) |
| Low disk space | any disk below N % free (clears at N+2 %) | `free_pct` (10) |
| High CPU / High memory | at or above N % for M minutes straight | `pct` (90), `minutes` (15) |
| Reboot required | the agent reports a pending reboot | — |
| Service stopped | a watched service is not running (checked every ~10 min) | `services` |
| Event log match | a log line contains the text (checked every ~15 min) | `match`, `source`, `level` |
| Job failed · Device enrolled · Admin action | each occurrence | — |

- **Scope:** all devices, a group, or one device.
- **Options:** recipients; recovery mail; **daily digest** instead of single mails (sent at 07:30
  Melbourne); **quiet hours**, where mail is held and sent when they end, unless the alert cleared
  in the meantime.
- **Handling:** in History, *acknowledge* or *snooze* an alert. Use **Send test** to check mail delivery.
- Alerts are de-duplicated: one open alert per rule and device, with one mail on open and one on
  recovery.

## 8. Settings (`/mgmt/settings`)

- **Pause all:** stops delivery and new jobs everywhere. Reports from jobs already running are
  still accepted. For a hard stop, set `MGMT_ENABLED=false` in the environment.
- **Forward security events to Apprise:** uses the existing Apprise notification setup.
- **Signing key status:** public key and kid only.
- **Permission matrix:** super-admins only.
- **Enrolled devices:** agent version, enrol time and IP, last use, revoke.

## 9. Deploy, update, roll back (never restarts the container)

On the Docker host, from a checkout of branch `gia-mgmt`:

```sh
DRY_RUN=1 gia/deploy/apply.sh <container>    # preview
gia/deploy/apply.sh <container>              # apply; prints the backup dir
gia/deploy/rollback.sh gia/deploy/backups/<first-backup> [<container>]
DROP_TABLES=1 gia/deploy/rollback.sh ...      # also drop the mgmt_ tables (deletes their data)
```

**apply.sh:**
- Checks that every upstream file it changes is still the v1.23.2 original, or already ours.
  It **refuses** if production overlays one (`FORCE_OVERLAY=1` overrides).
- Backs up the target files.
- `docker cp`s the files in.
- Runs **only** the `mgmt_` migrations (`--path`).
- Clears compiled views, then **rebuilds** the config and route caches with the environment of the
  container's PID 1 (`gia/deploy/rebuild-caches.php`), and leaves `bootstrap/cache` owned by www-data.
  The entrypoint's APP_KEY (often generated into `/data/.app_key`) exists only in that environment.
  Never run `config:clear`, or a plain `docker exec ... artisan config:cache`, on production: the
  first drops the baked config, the second bakes one with an **empty APP_KEY** (every page then
  returns 500). Both scripts fail the deploy if the cached config has no app.key.
- Sends `USR2` to php-fpm (graceful reload; needed because opcache does not re-check files).

Re-running apply.sh is safe and copies only what changed. rollback.sh restores the original files
and rebuilds the caches **before** it deletes the mgmt files, because the cached config lists the
providers and must never name a class that is gone. If a container ever ends up in that state
(artisan fails with `Class "App\Providers\MgmtServiceProvider" not found`), run the helper. It sets
the stale cache aside and rebuilds:
`docker cp gia/deploy/rebuild-caches.php <c>:/tmp/r.php && docker exec <c> php /tmp/r.php && docker exec <c> sh -c 'kill -USR2 $(pgrep -o php-fpm)'` Roll back with the **first** backup:
rollback.sh refuses a backup taken by a repeat apply. `migrate:reset --path` lists every non-mgmt
migration as "Migration not found". That is expected, and those tables are untouched. The signing
key and packages in `/data/mgmt` are always kept.

After a deploy:
- `php artisan route:list --path=api/mgmt` should show 5 routes.
- The heartbeat reply of an enrolled device with no jobs is unchanged.

`gia/deploy/MANIFEST.txt` lists every file, the migrations and the optional environment
variables (all have defaults in `config/mgmt.php`).

## 10. Troubleshooting

| Symptom | Check |
|---|---|
| Manage tab shows a "no management signing key" banner; actions fail | Run `mgmt:keygen` (section 1). |
| Device never enrols | It must be *approved* and not recycled, and send a non-empty uuid. Look for 403/409 on `/api/mgmt/enroll`. |
| Jobs stay *queued* | Device offline or agent paused. Delivery happens on the device's next heartbeat. Check **Pause all**. |
| Jobs go *rejected* | The reason shows the agent's verdict: `unknown_kid` (agent has the wrong public key), `bad_signature`, `expired` (device clock skew > 5 min), `wrong_device`. |
| *timed_out* (no_report) | The agent took the job but never reported. A late real report still replaces it. |
| Pull fails above 32 MiB | Expected nginx limit (PROTOCOL-NOTES.md). |
| No alert mail | Yellow "not being sent" banner on Alerts? Enable **Settings → Outbound Email (SMTP)**. Otherwise: recipients set? Quiet hours or digest ("Held for quiet hours", "next digest")? Use **Send test**. |
| Page shows old code after deploy | apply.sh reloads php-fpm. If deployed by hand: `kill -USR2 $(pgrep -o php-fpm)` in the container. |
| Every page 500 after a manual artisan command | The config cache was rebuilt without APP_KEY (plain `docker exec ... config:cache`). Run `rebuild-caches.php` as above. |

## 11. Local accounts

On a Windows device, a **global administrator** (`users.is_admin`) opens the device,
then **Manage → Local accounts**. Client admins and tenant-role users do not see the
panel; the routes, the Livewire actions and the JSON API all answer 403.

Refresh asks the agent for the local users. Each account can then be reset, cleared,
set to never expire, enabled, disabled or unlocked, after a confirm dialog. A Microsoft
account password is not changed from here. Disabling the only enabled administrator
is refused. The list and the result update when the agent reports back.

Passwords are not written into the job row. See `docs/gia/LOCAL-ACCOUNTS.md` for the
delivery, redaction and the deploy re-apply.

## 12. Development and staging (Mac only)

- Staging: `docker compose -f gia/staging/docker-compose.yml up -d` serves `http://127.0.0.1:18480`
  (admin/changeme). Repo directories are mounted read-only; run `gia/tools/stg-reload.sh` after
  code changes.
- Seed: `docker exec gia-mgmt-stg sh -c "cd /app && php artisan tinker --execute='require \"/gia-staging/seed.php\";'"`
- Fake agent (verifies signatures exactly like the real one):
  `docker exec -d gia-mgmt-stg php /gia-staging/fake-agent.php --id=100200301 --uuid=R0lBLVdJTi0wMQ== --pubkey=<mgmt:pubkey> --token=staging-token-100200301 --loop=10`
- Tests (full upstream suite + `tests/Feature/Mgmt`, run in the production image against the
  staging MySQL): `gia/tools/run-tests.sh [path]`
- Screenshots: `NODE_PATH=/opt/homebrew/lib/node_modules DEV_ID=1 OFFLINE_ID=3 MAIL_HTML=<file> node gia/tools/shoot.mjs`
