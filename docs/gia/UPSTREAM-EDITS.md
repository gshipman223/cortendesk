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
| `app/Livewire/ConsoleAuditList.php` | `...\App\Services\Mgmt\AuditActions::ACTIONS,` at the end of `ACTIONS` and `...\App\Services\Mgmt\AuditActions::AREA,` at the end of `AREAS` | Upstream's `ConsoleAuditTest` requires every recorded audit action to be listed in this filter. The constants are not extensible, and recording mgmt actions under another name would hide them from the audit filter. |

Not edited, by design:
- `app/Http/Controllers/Api/SyncController.php`: `gia_mgmt` is injected by `App\Services\Mgmt\HeartbeatMiddleware`, which the provider pushes onto the `api` group.
- Scheduler: registered from `MgmtServiceProvider::boot()` (`mgmt:tick` every minute, `mgmt:digest` daily, `mgmt:prune` 04:40).
- Roles and permission matrix: management permissions are a separate table (`mgmt_role_permissions`), edited on `/mgmt/settings`.
- The layouts, sidebar, topbar, about modal, auth, webclient, share, downloads views, and `lang/en/{nav,common,...}`. See OVERLAY-CHANGES.md.

To re-check against a new upstream tag, diff these four files and re-apply
the hunks above. `gia/deploy/build-manifest.sh` regenerates the hashes.
