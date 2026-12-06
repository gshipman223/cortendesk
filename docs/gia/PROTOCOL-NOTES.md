<!-- Modified by GIA Consulting -->
# Protocol v1 implementation notes

* Section 4 commits a token hash and returns the bearer once. If the response is lost after commit, a retry returns already_enrolled. The specified recovery is an audited admin reset. Device ID and UUID establish continuity only. They provide no cryptographic proof of device possession during enrollment.
* Sections 2 and 3 require retransmission until a report arrives and rejection of previously seen jobs. A lost received report can therefore produce a replay rejection while the original execution is still running. The contract needs a precedence rule before either side treats that rejection as a definitive execution outcome.
* Section 3 defines idempotency by job ID and state. Multiple progress reports in the downloading state can contain different byte counts. The contract leaves ordering and progress updates for those reports unspecified.

## Console implementation notes (2026-12-06)

None of these change the wire format. They record how the console reads
details the spec leaves open, plus proposals for v1.2.

* **Inferred timeouts yield to real outcomes.** The console marks a job
  `timed_out` (reason `no_report`) in two cases: a `sent` job with no report
  5 min after `expires_at`, and a job in progress (`received`/`running`/
  `downloading`/`verifying`/`installing`) with no report 24 h after
  `expires_at` (`report_grace_seconds`). This timeout is the console's guess,
  not an agent outcome, so a later *terminal* report from the agent replaces
  it. Every other terminal state is final, as §9 requires. A later non-terminal
  report never revives a terminal job.
* **Console-only states.** `expired` means queued past `expires_at` and never
  delivered. `cancelled` means an operator withdrew a still-queued job.
  Neither is ever sent to the agent, and the agent never reports either.
* **Non-empty uuid.** For enrol, bearer authentication and job delivery, the
  console requires the body's `uuid` to be non-empty and to equal the
  device's pinned uuid, using SyncController's comparison. It also refuses
  jobs for a device whose row has no uuid yet. The heartbeat rule tolerates an
  empty pinned uuid; mgmt deliberately does not.
* **Enrol status codes.** §4 gives the error bodies but no HTTP codes. The
  console returns `403 {"error":"not_allowed"}` for an unknown, pending,
  recycled or uuid-mismatched device, and `409 {"error":"already_enrolled"}`.
  The agent should treat any non-200 as "not enrolled, retry on a later
  `enroll: 1` hint".
* **No enrol hint without a key.** `enroll: 1` is only sent once the console
  has a signing key. Before `php artisan mgmt:keygen` the heartbeat reply is
  byte-for-byte stock.
* **Paused delivery.** The console kill switch (Settings, `paused_all`) stops
  job delivery and new jobs, and answers enrol/download/upload with
  `503 {"error":"mgmt_disabled"}`. Reports and telemetry are still accepted,
  so running jobs can land their outcome. `MGMT_ENABLED=false` turns off
  everything, including reports.
* **Upload size vs nginx.** The image's nginx has `client_max_body_size 32m`.
  `file.pull` uploads are a single raw POST, so pulls over 32 MiB fail at
  nginx (413) before PHP sees them, although §6 allows `max_bytes` up to
  100 MiB. The console UI defaults pulls to 25 MiB and caps them at 32 MiB. Proposal for v1.2: either
  chunked pull uploads (`?offset=`, like the console's own package upload),
  or a documented 32 MiB ceiling. Downloads (packages, file.push) are
  unaffected.
* **Download budget.** Each `software.install` / `file.push` job allows 5
  download attempts (`download_max_per_job`), then answers
  `429 download_limit`. A closed job answers `410 job_closed`. If the stored
  file's size no longer matches the signed `size`, the console answers
  `404 file_missing` and never serves it. `X-Content-SHA256` carries the
  signed sha256.
* **Proposal: fast-poll hint (NOT on the wire).** P3 asked for a fast-poll
  hint so the agent heartbeats more often while jobs are in flight.
  Adding a key inside `gia_mgmt` (e.g. `"poll": 5`) would change the wire
  format, so the console does not send one. `config('mgmt.heartbeat.fast_poll_seconds')`
  (default 5) is reserved for it. Proposed v1.2 text: *"`gia_mgmt.poll`
  (optional int, 2..60): seconds until the next heartbeat while the console
  has jobs queued or in progress for this device; agents that do not know it
  ignore it."* Today the Manage tab polls the console every 15 s, so delivery
  latency is one stock heartbeat interval.
