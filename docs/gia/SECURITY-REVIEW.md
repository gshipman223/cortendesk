<!-- Modified by GIA Consulting -->
# GIA RD remote management: console security review

Scope: the console half on branch `gia-mgmt` (CortenDesk v1.23.2 + additive
mgmt code), reviewed 2026-12-06 against `docs/gia/mgmt-protocol.md` including
§9. The agent is out of scope except where the console relies on it.
Statements below were checked against the code and, where noted, by tests in
`tests/Feature/Mgmt` (46 tests) or the staging end-to-end run.

## 1. Trust model

| Party | Trusted for | Not trusted for |
|---|---|---|
| Console admin/operator | what their mgmt level allows, on devices they can see | anything above their level; devices outside `Device::visibleTo` |
| Agent (bearer token) | reports, telemetry and uploads for **its own device's** jobs | other devices' jobs; anything without the token |
| Anyone who knows a device's id + uuid | the stock heartbeat (upstream behaviour) | creating, reporting or authorising jobs |
| Network | nothing | jobs are Ed25519-signed; the agent verifies kid, signature, device id/uuid, window and replay |

## 2. Controls and where they live

**Job integrity.**
- `Signer` signs the exact payload bytes with Ed25519 (`sodium_crypto_sign_detached`).
- The payload binds `v`, `job_id` (ULID), `device_id`, `device_uuid`, `action`, `params`, `issued_at`, `expires_at` and `issuer`.
- Scripts carry `sha256` of their content, and installs carry `sha256` + `size` of the package.
- All 7 committed vectors give their expected verdicts (`mgmt:vectors`, SigningTest).
- On staging, the fake agent and a real GIA RD agent build both verified console-signed jobs. The real agent rejected a deliberately tampered one.

**Signing key.**
- `/data/mgmt/signing.key`, mode 0600, owned by www-data, outside the web root.
- `mgmt:keygen` creates the key with `fopen('x')` and refuses to overwrite it. It and `mgmt:pubkey` print only the public key and kid (SigningTest checks the secret never appears).
- Without a key, the console creates no jobs and sends no enrol hint. The heartbeat stays stock.

**Heartbeat.**
- `SyncController` is untouched. `HeartbeatMiddleware` acts only on `POST api/heartbeat` with a 200 JSON reply.
- It re-resolves the device (exists, not trashed, approved, non-empty uuid that matches under the stock rule).
- It returns the *same response object* when there is nothing to send and a token exists. HeartbeatInjectionTest compares bytes.
- It fails open to the stock response on any exception.

**Enrolment.**
- TOFU with a 32-byte random token. Only `sha256(token)` is stored, and the token is returned once.
- §9 nonce recovery applies only to an unused token under 15 minutes old.
- Pending, recycled, unknown or uuid-mismatched devices get 403.
- Every enrolment writes ConsoleAudit plus a `device_enrolled` security event. Admins can reset tokens.

**Agent API.**
- Bearer plus body id/uuid must resolve to the token's device; otherwise 401.
- A device can report only on its own jobs (404 for foreign ones).
- Terminal states are final, and reports are idempotent per (job, state) through a unique index. ReportTest covers both.
- Rate limits: enrol 30/min per IP. Agent routes 120/min per device and 2000/min per IP.

**Downloads.**
- Allowed only for the bearer's device, its own `software.install`/`file.push` job, and only while the job is open and unexpired.
- 5 attempts per job, claimed atomically.
- The file must lie inside the mgmt roots (`realpath`) and its size must equal the signed size. `X-Content-SHA256` is set.
- PackageTest covers 401, foreign device, budget, closed job and a tampered file.

**Uploads.**
- **Console packages:** authenticated user, software admin, chunked with offset checks and the declared size enforced. CSRF header is sent. sha256 is computed server-side. Stored under a random name in `/data/mgmt/packages`, outside the web root, and never executed by the console.
- **file.pull from agents:** streamed with `max_bytes` enforced, accepted once per job, stored under a random name. Downloadable only by manage admins who can see the device.

**Console authorisation.**
- `Mgmt\Access`: manage/scripts/software × viewer/operator/admin.
- Super-admins are admin everywhere. Every other user gets **none** unless their role has rows (fail-closed, never inherited from upstream device permissions).
- Every Livewire mutator re-checks `Access` *and* `Device::visibleTo`. Bulk ids are re-filtered server-side.
- Ids and step-up descriptors are `#[Locked]`, and replay methods are `protected` and allow-listed.
- AccessTest covers role levels, visibility, bulk filtering and page 403s.

**Step-up.**
- Needs the user's password, plus TOTP when 2FA is enabled. Rate-limited to 5 attempts per 5 minutes. Valid for 10 minutes per session.
- Required for: software/pkgmgr uninstall, ad-hoc scripts, group-wide deploys, and deploys to more than 10 devices.

**Input validation.**
- `Actions::validate` enforces §6 per action, refuses unknown keys, and applies regexes for MACs, service and unit names, package ids and GUIDs, plus bounded ints and paths.
- Telemetry is whitelisted, size-capped and type-coerced.
- Output is capped at 64 KiB.
- Mgmt views use only escaped echoes (`{{ }}`/`@js`; no `{!! !!}` in mgmt views).
- The CSV export goes through upstream `App\Support\Csv` (formula-safe).

**Audit.**
- ConsoleAudit records every job and batch, enrolment, token reset, settings and permission change, library change, schedule run, and rejected-unknown-job.
- These are listed in the upstream audit filter (area "Remote management").
- Sensitive actions also raise `admin_action` security events. These can be forwarded to Apprise (`security.alarm`) when enabled in Settings.

**Kill switches.**
- Settings → Pause all: no delivery or new jobs. Reports and telemetry are still accepted.
- `MGMT_ENABLED=false`: everything off. Per device: `agent.pause`.

**Other checks.**
- No `exec`/`shell_exec`/`proc_open` in mgmt code. The console never runs device input.
- The only raw SQL is constant counter increments.
- No outbound requests except mail and the existing Apprise integration, so no SSRF surface.

## 3. Findings

| # | Severity | Finding | Status |
|---|---|---|---|
| F1 | Medium (residual, by design of v1) | **Job payloads are readable by anyone who knows a device's id + uuid.** Jobs ride the tokenless stock heartbeat. Payloads are signed, not encrypted, so script bodies, messages, paths and package names are disclosed to anyone who can send that device's id and uuid. They cannot change or forge jobs or report outcomes, and the real agent still receives every job, because `sent` jobs are re-delivered until a report arrives. | Documented. **Do not put secrets in scripts or messages.** v1.2 proposal: deliver payloads only from a bearer-authenticated `GET /api/mgmt/jobs`, with the heartbeat carrying just a count. |
| F2 | Medium (residual, TOFU) | **First enrolment wins.** Whoever first enrols with a device's id + uuid (and no token yet) gets its token. That allows fake reports and telemetry, and downloads of packages queued for *that* device. | Mitigated: every enrolment is audited and raises `device_enrolled`. Keep that alert rule enabled (seeded on staging). Settings lists tokens with enrol IP and time, and the Manage tab can reset them. |
| F3 | Low | file.pull over 32 MiB fails at nginx (`client_max_body_size 32m`), although §6 allows 100 MiB. | **Fixed in UI:** pulls are capped at 32 MiB. Protocol proposal in PROTOCOL-NOTES.md. |
| F4 | Low | Held jobs (canary or schedule) used a far-future `not_before` that overflowed MySQL TIMESTAMP, so creating any held job threw a SQL error. | **Fixed:** `mgmt_jobs.not_before` is DATETIME. Found by HeartbeatInjectionTest. |
| F5 | Low | Signing-key compromise lets an attacker sign jobs for every enrolled agent. | Key file 0600 on the `/data` volume. Back it up offline. Rotation: `mgmt:keygen` into a new path, ship the new pubkey/kid to agents (spec §2: agents reject *unknown* kids, so they can hold old + new during the switch; confirm the agent build supports more than one), then switch `MGMT_SIGNING_KEY_PATH`. Undelivered jobs are re-signed with the current kid at delivery. |
| F6 | Info | Reports and telemetry are accepted while delivery is paused. | Intended (running jobs land their outcome). `MGMT_ENABLED=false` is the hard stop. |
| F7 | Info | Alert mails include device hostnames, which agents and sysinfo control. | Rendered escaped. Symfony Mailer encodes headers, so a CR/LF cannot inject headers into the subject. |
| F8 | Info | Packages are stored as uploaded (no AV scan). | Admin-only upload. sha256 is shown in the library and audit log, and the agent verifies sha256 before installing. Consider scanning at upload time if packages come from third parties. |

No high or critical issues found.

## 4. Operational checklist

1. Run `php artisan mgmt:keygen` once (as www-data). Put the public key and kid in the agent build or config. Back up `/data/mgmt/signing.key` offline.
2. On `/mgmt/settings`, give delegated roles only the levels they need. The default is none.
3. Keep the `device_enrolled` and `job_failed` alert rules enabled with real recipients.
4. Never put credentials in scripts or user messages (F1).
5. After deploying, confirm `php artisan route:list --path=api/mgmt` shows 5 routes, and that an enrolled device's heartbeat reply is unchanged when it has no jobs.
