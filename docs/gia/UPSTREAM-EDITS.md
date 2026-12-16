<!-- Modified by GIA Consulting -->
# Upstream files changed by GIA RD remote management

Everything else is new files only. Each changed upstream file also carries a
`Modified by GIA Consulting` marker. `gia/deploy/MANIFEST.txt` lists these
files with the sha256 of the v1.23.2 original and of our version.
`gia/deploy/apply.sh` refuses to overwrite a container copy that matches
neither, which would mean production overlays it.

| File | Change | Why it cannot be avoided |
|---|---|---|
| `bootstrap/providers.php` | +1 `use`, +1 array entry: `MgmtServiceProvider::class`. Since the merge of `origin/gia-enrol` it also registers the installer workstream's `GiaEnrolServiceProvider`; the file is byte-identical to production's (sha256 `919d07c7…`). The manifest accepts both v1.23.2 and the gia-enrol version as baselines. | Laravel registers providers only here. The provider then registers everything else: config merge, routes, heartbeat middleware, rate limiters, schedule. |
| `resources/views/livewire/device-detail.blade.php` | Root `<div wire:poll.15s>` gains `{!! \App\Services\Mgmt\ManageTab::rootAttributes() !!}`. `@include('mgmt.partials.device-tab-link')` goes after the tab loop inside the tab `<ul>`. `@include('mgmt.partials.device-pane')` goes before the device-edit-modal include. | The Manage tab must live in the device page. `DeviceDetail::TABS` is a PHP constant, so the tab is client-side (Alpine) and needs these three hooks. The attributes come from one expression echo because Livewire wraps any Blade conditional in morph comments, which would land inside the tag. |
| `resources/views/livewire/device-list.blade.php` | `@include('mgmt.partials.device-bulk-actions')` before the clear-selection link. `@include('mgmt.partials.device-list-host')` before the desktop table. `@include('mgmt.partials.device-row-actions')` after each of the two "view details" links (desktop and mobile). | Row kebab, bulk actions and the confirm modal host. The partials render nothing for users without management rights. |
| `app/Models/User.php` (multi-tenancy, branch `gia-tenants`) | Three marked hooks (+13 lines):<ul><li>`consoleAllows()` and `consoleLevel()` return `\App\Services\Tenants\TenantContext::levelFor($this, $resource)` when it is not null;</li><li>`accessibleDeviceGroupIds()` returns `TenantContext::deviceGroupIdsFor($this)` when it is not null.</li></ul>Both return null for everyone who is not a client admin, and super-admins never reach the hooks. | A client admin's rights are computed per tenant, not stored as grants or roles (docs/gia/TENANTS.md). Every upstream screen, the sidebar, the API-token guard and the RustDesk-client API ask exactly these methods, which have no extension point. Swapping the auth model class would change the class of every signed-in user. |
| `app/Livewire/ConsoleAuditList.php` | `...\App\Services\Mgmt\AuditActions::ACTIONS,` at the end of `ACTIONS` and `...\App\Services\Mgmt\AuditActions::AREA,` at the end of `AREAS` | Upstream's `ConsoleAuditTest` requires every recorded audit action to be listed in this filter. The constants are not extensible, and recording mgmt actions under another name would hide them from the audit filter. |
| `app/Services/FileHealthProbeLimiter.php` (11 Dec 2026, branch `gia-mgmt`) | The `add()` + `increment()` pair is replaced by a `{start,count}` bucket read with `get()` and written with `put($key, $bucket, 120)`; the window resets when `now - start >= 60`. An old integer value or a missing key starts a new window. | Laravel 13.42's file-store `increment()` on a missing key rewrites the expiry as forever, so `/health/live` stayed on 429 and the container showed unhealthy. The limiter has no extension point. Live copy: `/opt/cortendesk/gia-hooks/health-limiter/` on .17. |

Not edited, by design:
- `app/Http/Controllers/Api/SyncController.php`: `gia_mgmt` is injected by `App\Services\Mgmt\HeartbeatMiddleware`, which the provider pushes onto the `api` group.
- Scheduler: registered from `MgmtServiceProvider::boot()` (`mgmt:tick` every minute, `mgmt:digest` daily, `mgmt:prune` 04:40, `mgmt:redact-account-secrets` every minute).
- Roles and permission matrix: management permissions are a separate table (`mgmt_role_permissions`), edited on `/mgmt/settings`.
- The layouts, sidebar, topbar, about modal, auth, webclient, share, downloads views, and `lang/en/{nav,common,...}`. See OVERLAY-CHANGES.md.

Multi-tenancy (`gia-tenants`) adds no other upstream edit. Phases 2-3 (sub-groups, tenant custom roles) add **none**: `User.php` is byte-identical to phase 1, and role holders reach the same three hooks through `TenantContext` (docs/gia/TENANTS.md, "Phase 3"). Its provider is registered from `MgmtServiceProvider::register()`, so `bootstrap/providers.php` stays byte-identical to production's. Its UI is added through view composers on `layouts.app`/`webclient` and the layout's `scripts` stack.

To re-check against a new upstream tag, diff these six files and re-apply
the hunks above. `gia/deploy/build-manifest.sh` regenerates the hashes.

## Local OS accounts (December 2026)

No upstream file is edited. The panel is a new Livewire component included from
the GIA Manage tab (`resources/views/livewire/mgmt/device-manage.blade.php` and
`app/Livewire/Mgmt/DeviceManage.php`, both already GIA files). See
`docs/gia/LOCAL-ACCOUNTS.md`.

Left byte-identical, and not overwritten by this change:

- `app/Services/FileHealthProbeLimiter.php` (the separately applied health-probe hook)
- `app/Providers/GiaEnrolServiceProvider.php` and `app/Services/GiaPresetEnrolment.php` (gia-enrol)
- GiaRecycleReenrol is not in this tree and is not part of the deploy bundle
