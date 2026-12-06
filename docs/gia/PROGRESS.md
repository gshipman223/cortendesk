<!-- Modified by GIA Consulting -->
# Console implementation progress

Branch `gia-mgmt` (base: upstream tag `v1.23.2` = `ghcr.io/marcpope/cortendesk:1.23.2`).
The log is newest first. Decisions made without asking are marked **Decision**.

## 2026-12-07: UI issues from the real-click staging E2E (client repo `docs/gia/UI-ISSUES.md`)

Fixed in `cd3d4c7`; MANIFEST regenerated in `3f10d1a` (107 files, 6 migrations; bundle `../deploy-bundles/gia-mgmt-deploy-3f10d1a.tgz`). No migrations, upstream files or overlay views touched.

1. **#1 Alert mail off was silent (HIGH).**
   - `AlertService::mailDeliveryOn()`. With SMTP disabled, `mail()` logs one `Log::warning` a day (cache-throttled; the evaluator runs every minute) and returns false.
   - `/mgmt/alerts` now shows an "Alert emails are not being sent" banner, with a Settings link for admins. History rows say "not sent (mail off)" or "next digest" instead of `—`.
   - **Decision:** the `.env` fallback stays **off** (`MGMT_MAIL_ENV_FALLBACK`, opt-in), as instructed. The issue's suggestion to set it to true in the staging compose was deliberately *not* applied.
   - OPERATOR-GUIDE §1 step 5 and §10 updated.
2. **#2 Network routes.** The agent sends `routes` as raw text, which is now shown in a scrollable `<pre>`; structured arrays still render as a table. The gateway is shown too.
3. **#3 Pause state.**
   - `applyReport` writes `mgmt_paused` as soon as `agent.pause` succeeds, and `DeviceManage::pauseState()` prefers the newer job outcome.
   - While a pause or resume is in flight, the button shows Pausing… / Resuming…, is disabled, and the server refuses a second toggle.
   - Banners distinguish a console pause (who, when) from the local kill switch.
4. **#4 LOW items, all console-side:**
   - 4a: a failed Send test shows in red;
   - 4b: the filter width;
   - 4c: B/KB sizes;
   - 4d: the 32 MB pull hint;
   - 4e: generic step-up text;
   - 4f: banner and resume wording;
   - 4g: `:Op` capitalisation;
   - 4h: `trans_choice` for the chart subtitle;
   - 4i: agent `started_at`/`finished_at` clamped to at least `created_at`/`started_at`.

   §5 extra: log-off and message dialogs warn when telemetry says nobody is logged in.
5. **Verification.**
   - `tests/Feature/Mgmt/UiIssuesTest.php` (8 tests). **Full suite: 1252 passed**, 0 failed.
   - `lang:check`: 2653 keys, no drift.
   - Staging (`gia/tools/stg-reload.sh`): screenshots `page-alerts.png` (banner, "not sent (mail off)", full-width filter) and `manage-network.png` (device 8 routes in a pre, gateway). No browser errors.
   - Pause was verified by tests only, so the other session's real agents on staging were not paused.

## 2026-12-06 (later): follow-ups

1. **Deploy caches (production lesson).**
   - The problem: the image's entrypoint bakes `config:cache`/`route:cache` with variables that exist only in PID 1 (APP_KEY, possibly generated into `/data/.app_key`). The old `config:clear` + `route:clear` dropped those caches. A plain `docker exec ... artisan config:cache` bakes an **empty app.key**, which I reproduced on a scratch container: `/login` returned 500.
   - The fix:
     - New `gia/deploy/rebuild-caches.php`. It runs as root, reads `/proc/1/environ`, and runs `config:cache` then `route:cache` with exactly that environment via `proc_open`; artisan drops to www-data itself. It chowns `bootstrap/cache` to www-data, verifies the cached app.key is non-empty, and never prints environment values.
     - apply.sh and rollback.sh now run `view:clear`, then the helper, then `USR2`. apply.sh also re-checks app.key in its post-checks.
   - **Second hazard found while testing.** The cached config holds `app.providers`. The old rollback deleted `MgmtServiceProvider` while the cache still named it, so artisan and every request failed and the cache could not be rebuilt.
     - rollback.sh now restores files, rebuilds the caches, deletes the mgmt files, then rebuilds again.
     - The helper self-heals that state: it sets the stale cache aside once and rebuilds from source.
   - **Verified** on scratch production-image containers, with APP_KEY only in the entrypoint env and an enrol-only baseline:
     - apply: key set, both providers loaded, enrol hint, login 200;
     - idempotent re-apply;
     - `DROP_TABLES=1` rollback back to the enrol-only state, with the enrol provider still loaded;
     - self-heal from the stale-provider state;
     - 0 restarts throughout.
2. **CONSOLE-ISSUES.md (client repo) fixed.**
   - A *known* job rejected with `bad_signature`/`wrong_device` now writes a `mgmt.security` ConsoleAudit row and an `admin_action` security event, once and not on report replays. Ordinary rejections stay quiet.
   - `users[].since` stays `null` when unknown.
   - 6 new tests in ReportTest/TelemetryAndExpiryTest.
3. **Merged `origin/gia-enrol`.** Their two files are unchanged. `bootstrap/providers.php` registers GiaEnrolServiceProvider and MgmtServiceProvider and is byte-identical to production's (`919d07c7f31c1b772831ec3cce168c6badd157b22e106c9042a8c33d84093eb4`).
4. **MANIFEST regenerated** (107 files, 6 migrations).
   - providers.php's "ours" hash is production's sha, so apply.sh reports it as already applied there.
   - The base column now accepts several baselines: v1.23.2 and the gia-enrol version, via `ALT_BASES`, default `origin/gia-enrol`.
   - A fresh apply onto an upstream-only console also ships the two enrol files, because they are part of this branch.
   - **Full suite: 1244 passed** (upstream + 52 mgmt + gia-enrol), 0 failed.

## Status (2026-12-06): P0, P1, P2 and P3 complete on the console side

| Phase | Scope | State |
|---|---|---|
| P0+P1 | migrations/models, config, Signer, keygen/pubkey, vectors, enrol/report/telemetry/download, heartbeat middleware, JobService, Manage tab, row/bulk actions, permissions, step-up, ConsoleAudit, P1 alerts (offline, disk, job failed, enrolled, admin action) | done |
| P2 | processes/services/logs/software/network panels, script library + ad-hoc, file push/pull, chunked package upload/library/deploy with progress, download authorisation, CPU/RAM alerts, reboot digest, service stopped | done |
| P3 | pkgmgr catalogue, uninstall recipes, canary rollout, scheduled jobs, 24 h charts, event-log-match alert, SECURITY-REVIEW.md, OPERATOR-GUIDE.md | done. The fast-poll hint is deliberately **not on the wire**; see PROTOCOL-NOTES.md (proposal) |

**Verification**
- **Tests.** `gia/tools/run-tests.sh` runs **1238 passed / 0 failed**: the full upstream suite plus 46 new tests in `tests/Feature/Mgmt`. It uses the production image's PHP 8.5 against MySQL 8.4. Mgmt coverage: signing + vectors, key commands, heartbeat injection with byte-identical stock reply, enrol TOFU + nonce recovery, report 401, idempotency, precedence, telemetry, expiry, roles and visibility, alert evaluation + Mail::fake, chunked upload, sha256 and download auth.
- **Lang.** `php artisan lang:check` reports 2637 keys, 12 languages, no drift.
- **Signing vectors.** `php artisan mgmt:vectors`: all 7 vectors give their expected verdicts.
- **End to end on staging** (`gia/staging/fake-agent.php`): heartbeat → verify → report → telemetry, including `software.install` through to the 3010 → `reboot_required` mapping and a genuine failure → job_failed alert mail.
  - A real GIA RD agent build was also pointed at staging from this Mac (devices 900000001/2, from parallel agent work). It verified and ran 11 console-signed jobs and rejected a tampered one with `bad_signature`.
- **Deploy kit** (first version; superseded by the cache rebuild above), run against a throwaway container of the production image (fresh DB, no restart):
  - apply, then live checks: enrol hint, enrol, stock `{}` after enrol, login 200;
  - idempotent re-apply (0 files, nothing to migrate);
  - `DROP_TABLES=1` rollback: upstream hashes restored, 0 mgmt tables or routes, restarts=0.
- **Screenshots** in `gia/screenshots/`: every Manage panel, restart and WoL modals, list kebab and bulk bar, packages, scripts, alerts, jobs, settings, and the alert email rendered from the staging mail log (`src/alert-email-from-log.html`).

## Decisions (recorded instead of asking)

- **Permissions.** The spec had no permission model, so I added one: `mgmt_role_permissions`, (role, resource ∈ manage/scripts/software, level ∈ none/viewer/operator/admin). Super-admins are admin. Everyone else gets **none** until granted (fail-closed). Management never inherits upstream device permissions and never widens `Device::visibleTo`. The table is in OPERATOR-GUIDE.md §2.
- **Step-up.** The console has no step-up mechanism of its own, so step-up is the password, plus TOTP when 2FA is on. It lasts 10 minutes per session and allows 5 attempts per 5 minutes. It applies to uninstalls, ad-hoc scripts, group deploys, and deploys to more than 10 devices.
- **Manage tab.** It is client-side (Alpine), because `DeviceDetail::TABS` is a constant in an upstream class. Three include hooks in the device-detail blade.
- **Files button.** Opens the web client. There is no separate file-transfer mode to link to.
- **Strict uuid.** Enrol, bearer auth and delivery require a non-empty uuid matching the pinned one. Jobs are refused for devices with no uuid yet.
- **Enrol status codes.** 403 `not_allowed` and 409 `already_enrolled`.
- **No enrol hint without a key.** Without a signing key the heartbeat is byte-identical to stock. This also keeps the upstream heartbeat tests green.
- **Console-only states.** `expired` and `cancelled`. A console-inferred `timed_out/no_report` yields to a later real terminal report from the agent; every other terminal state is final (§9).
- **Paused delivery.** "Pause all" still accepts reports and telemetry. `MGMT_ENABLED=false` is the hard stop.
- **Download budget.** "One-time download authorisation" is implemented as a per-job budget of 5 attempts (`download_max_per_job`), claimed atomically. That survives a dropped connection; a strict single use would strand the install.
- **Pull limit.** File pulls are capped at 32 MiB in the UI because of nginx `client_max_body_size 32m`. Chunked pull is proposed for v1.2.
- **Apprise.** Only security events are forwarded, and only when enabled in Settings. Alert mail uses only Settings → Outbound Email (SMTP) (since 2fde704). The `.env` mailer is opt-in via `MGMT_MAIL_ENV_FALLBACK=true`; with SMTP off the Alerts page says so.
- **Fast-poll hint.** Not sent, because it would change the wire format. The proposal and the reserved config key are in PROTOCOL-NOTES.md.
- **Lang.** Labels for actions, states, alert types and similar go through an explicit map (`App\Services\Mgmt\Labels`) instead of building keys dynamically. `lang/<locale>/mgmt.php` exists for all 11 locales with English text and correct plural forms, so upstream `lang:check` stays clean. These need real translations.
- **Fourth upstream edit.** `app/Livewire/ConsoleAuditList.php` (+2 spread lines) lists the mgmt audit actions in the audit filter. Upstream's ConsoleAuditTest requires every recorded action to be there, and the constant cannot be extended from outside. See UPSTREAM-EDITS.md.

## Bugs found and fixed by the tests

- `mgmt_jobs.not_before` was TIMESTAMP, so the held-job sentinel (year 2999) made every canary or scheduled hold throw. It is now DATETIME. The column was only ever on staging, where it was altered in place.
- The nested Livewire snapshot contained the property name `stepUpPending`, which tripped upstream's "Pending chip" test. The property is now `stepUpFor`.
- Search inputs lacked upstream's password-manager opt-outs (upstream SearchFieldTest). Fixed.
- The UI let file pulls request up to 100 MB, which nginx rejects above 32 MiB. Now capped at 32.

## Next steps (for whoever picks this up)

1. **Agent side:** build in the production public key and kid from `mgmt:keygen` on prod. Confirm the agent accepts more than one kid, for key rotation.
2. **Production deploy** (not done here; no production access by design): on the Docker host, `DRY_RUN=1 gia/deploy/apply.sh <container>`, then `gia/deploy/apply.sh <container>`, then `mgmt:keygen` as www-data. Keep the first backup directory for rollback.
3. **Branded overlays:** add the sidebar block from OVERLAY-CHANGES.md.
4. **Translations:** replace the English text in `lang/{de,es,fr,hu,it,nl,pl,pt_BR,ru,sk,zh_CN}/mgmt.php`.
5. **Protocol v1.2 candidates** (PROTOCOL-NOTES.md): bearer-only job fetch (closes SECURITY-REVIEW F1), `gia_mgmt.poll` fast-poll hint, chunked `file.pull`.

## Earlier (Codex session)

Added seven fixed-seed Ed25519 verification fixtures (`mgmt-test-vectors.json`) for independent PHP and Rust consumers, and recorded the enrolment-recovery, replay and progress ambiguities that became spec §9. The PHP consumer now passes all seven.
