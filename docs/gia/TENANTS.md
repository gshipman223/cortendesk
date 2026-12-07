<!-- Modified by GIA Consulting -->
# GIA RD multi-tenancy: phase 1 (client admins)

Branch `gia-tenants`, created from `gia-mgmt` at `34f0126`. Not merged into gia-mgmt or main.

## Contents

- [Requirement](#requirement-gavin)
- [Design](#design)
- [Enforcement](#enforcement-for-a-client-admin-session)
- [What a client admin can do](#what-a-client-admin-can-do-phase-1)
- [Upstream edits](#upstream-edits)
- [Deploy](#deploy)
- [Tests](#tests)
- [Progress](#progress)
- [Not done / limits](#not-done--known-limits-phase-1)
- [Phase 2/3 notes](#phase-23-notes)

## Requirement (Gavin)

A **client admin** has full admin rights inside their own tenant, and only there:

- add, remove and disable the tenant's users;
- administer all of the tenant's devices, including web-client access;
- everything else an admin normally does, scoped to the tenant.

Phase 2 adds nested sub-groups per site and moving devices and users between them. Phase 3 adds custom roles that are capped at the tenant's rights.

A client admin must **never**:

- see other tenants, or their devices, users, logs or audit;
- touch app-wide settings: SMTP, server, relay, keys, branding, OIDC, backups, retention, licensing, mgmt settings, signing, pause and alert rules;
- write to the global package, catalog or script libraries;
- use upstream Roles, API tokens or strategies;
- use the client downloads manager, or publish anything;
- build images or installers (client generator, installer builder, presets, branding builds).

They may download installers that are already published. Only global admins (`users.is_admin`) create tenants and appoint client admins.

## Design

### Tables (create-table only; upstream tables are never altered)

| Table | Columns |
|---|---|
| `gia_tenants` | id, name, slug (unique), root_user_group_id (unique, FK user_groups, restrict), root_device_group_id (unique, FK device_groups, restrict), created_by, timestamps |
| `gia_tenant_device_groups` | device_group_id (unique, FK cascade), tenant_id, parent_id (nullable, phase 2), timestamps |
| `gia_tenant_user_groups` | user_group_id (unique, FK cascade), tenant_id, parent_id (nullable, phase 2), timestamps |
| `gia_tenant_admins` | user_id (unique, FK cascade), tenant_id, appointed_by, timestamps |

Migrations: `database/migrations/2026_12_07_2000{10,20,30,40}_gia_tenant_*.php`.

Groups are stored as the ordinary upstream `device_groups` and `user_groups` rows; the gia_ tables only add ownership. `TenantManager::create` creates a tenant's root user group, root device group, tenant row and both ownership rows in **one transaction**.

### Membership

- **Device:** in tenant T iff `devices.device_group_id` is a group owned by T.
- **User:** in T iff it is a member (`user_group_user`) of a group owned by T, or it is T's client admin.

A few cases resolve conservatively:

- **Super-admins** are never members (`is_admin` users are excluded) and never client admins, even if a row says so.
- **Ambiguous users** that belong to groups of two tenants are members of **neither**: they fail closed.
- **Untenanted devices and users** are visible to super-admins only (and to ordinary users through their usual upstream grants).

### Computed rights

`App\Services\Tenants\TenantContext` is a container singleton with id sets memoised per request.

**Console areas** (via the three `User.php` hooks):

| Area | Level |
|---|---|
| device | rw |
| user | rw |
| group | r (read-only in phase 1) |
| address_book | rw |
| audit | rw |
| strategy, setting, token | none |

**Device groups:** `accessibleDeviceGroupIds()` returns exactly the tenant's device groups. Upstream `Device::visibleTo` and the RustDesk-client group tab therefore show the tenant's fleet, and nothing more.

**Remote management:** `Mgmt\Access::level()` gives `admin` for manage, scripts and software. It only ever reaches tenant devices, and the library pages are read-only through the allowlists.

**Nothing is stored** as upstream grants or roles: no `role_id`, no `device_group_user` rows.

## Enforcement for a client-admin session

There are four independent layers. Each one **fails closed**, and each is inert unless the request is a client-admin session. Super-admins, ordinary users, the CLI and the agent API run exactly as before.

1. **Route allowlist:** `App\Http\Middleware\GiaTenantGate`, pushed onto the `web` and `api` groups by the provider.
   - Every request resets the context first; `terminate()` clears it after the response has been sent, including streamed downloads.
   - A client admin may reach only the named routes in `GiaTenantGate::ROUTES` and the unnamed paths in `PATHS`. Everything else is **403**, including routes added later; the test enumerates the router.
   - Some allowed routes also check their arguments:

     | Route | Check |
     |---|---|
     | `webclient` | `?id=` must be an active, non-trashed tenant device. With no id the page offers a free-form "connect to any ID" box, so it is refused. |
     | `webclient.address-book-password` | The posted `id` must be a tenant device. |
     | `mgmt.uploads.start` | `purpose=file` only; package uploads write the global library. |
     | `mgmt.jobs.csv` | The device must be a tenant device. |

   - On `/api/v1/*`, tokens owned by a client admin are refused. Upstream's guard already refuses them (401), because the computed `token` level is none.
   - For everyone, `DELETE` of a tenant root group through the API is a 409.
2. **Eloquent global scopes:** `App\Services\Tenants\TenantScopes`. These apply only while the context is active.
   - **Device:** the tenant's device groups.
   - **DeviceGroup, UserGroup:** the tenant's groups.
   - **User:** members, the tenant's client admins, and the actor itself.
   - **AddressBook:** books owned by those users.
   - **AddressBookEntry, Tag, AddressBookRule:** entries in those books.
   - **AuditConnection, AuditFileTransfer, AlarmLog:** rows for tenant devices, by rustdesk_id.
   - **LoginLog, ConsoleAudit:** rows for those users.
   - **DeviceShare and Mgmt rows** (jobs, files, telemetry, alerts, device tokens): tenant devices. Batches are limited to those with tenant jobs; uploads to the actor's own.
   - **Roles, ApiToken, Invitation, MgmtSchedule, MgmtAlertRule:** nothing at all.
   - **Settings models are not scoped**, because the app reads them to work. They stay out of reach through layers 1 and 3.
3. **Livewire allowlist:** `App\Services\Tenants\LivewireGuard` plus `TenantPolicy`. It is registered with Livewire `before` hooks, so it runs ahead of every feature hook, including the event dispatch that would otherwise call listener methods directly.
   - **Components:** only classes in `COMPONENTS` may mount, hydrate (replayed snapshots), update or receive calls. `SILENT` components (InvitationManager, SetupWizard) render as an empty `<div>`.
   - **Methods:** a component may receive only its listed methods, plus framework round-trips (`$refresh`, pagination). `__dispatch` is resolved to its listener method, which is then checked.
   - **Locked properties:** posting `deviceId`, `editing`, `is_admin`, `role_id` and the like is a 403.
   - **Identity at mount:** the deviceId/userId of a mounted component must be a tenant row (404).
   - **Per-method checks** (`TenantPolicy`):

     | Method | Check |
     |---|---|
     | User edit, disable, 2FA reset, logout, delete, assign | The target must be an editable member: never itself, never a client admin, never a super-admin, never outside the tenant. |
     | User save | Forces `is_admin=false` and `role_id=null`. Clamps user groups to the tenant (an empty selection becomes the root group) and device-group grants to tenant groups. |
     | Device save | "No group" becomes the tenant root group. Another tenant's group or owner is a 403. Strategy assignment is dropped. |
     | Device move | Only to a tenant group; "No group" is refused. |
     | Address-book rule | Only for a tenant user or group; "everyone" is refused. |

4. **SQL write guard:** `App\Services\Tenants\TenantWriteGuard`, via `Connection::beforeExecuting`. Every INSERT, UPDATE and DELETE of a client-admin request is checked **before** it runs, whatever produced it (upstream component, model event, query builder or raw SQL).
   - Tables not in its policy are refused: settings, roles, api_tokens, strategies, groups, grants, `gia_*`, mgmt libraries and settings, client_downloads, invitations and others.
   - New values must stay in the tenant:
     - `is_admin` and `role_id` can never be set;
     - `device_group_id` and owner must be tenant values;
     - group memberships and grants must be tenant groups for editable users;
     - audit rows are the actor's own;
     - address-book rule subjects must be in the tenant.
   - The rows an UPDATE or DELETE would touch are selected first with the statement's own WHERE, and **all** of them must be the tenant's.
   - A statement it cannot parse on a checked table is refused, and so is TRUNCATE or DDL.

**Also, for everybody:** a tenant's root groups cannot be deleted. That covers GroupList (409, checked before upstream detaches the members) and the API (409). The FKs restrict as a last resort.

### Web client

`/webclient?id=<peer>` is the only console route the native web client uses; the session worker then talks to hbbs/hbbr directly over WebSocket. Supporting routes: `/webclient/address-book-password` (POST, session), `/webclient-config/index.js` (static bootstrap, no data) and `/api/server-config` (RustDesk-client bearer API, not the console session).

- **A client admin** gets the page only for a tenant device. The page's signal ticket is a **device-bound `cdw2` ticket** (`cdw2.<exp>.<peer>.web-<uid>`, the format share links use) instead of upstream's any-device `cdw1`. In approved-only mode (CortenDesk Server ≥ 1.5.0), hbbs admits that ticket for that one peer only.
- **In open mode,** hbbs does not check tickets. Reaching a device then needs its RustDesk password, the same as for anyone with a RustDesk client. The console never hands a tenant admin a password or address-book hash for a foreign peer.

### UI

**For a client admin:**

- The upstream sidebar already asks `consoleAllows()`. With the computed levels it shows only Devices, Address books, Groups (read-only), Users and Logs. Settings, Strategies, Roles, Diagnostics, Client downloads and the installer builder link disappear.
- The badge script removes the generic "Web client" link, which would be a 403 without an id.
- The mgmt in-page tabs hide Alerts and Settings.
- A small fixed **tenant badge**, pushed onto the layout's `scripts` stack by a view composer, links to `/my-tenant` (counts and shortcuts).
- No upstream or overlaid view is edited.

**For a super-admin:**

- The new **Tenants** page (`/tenants`, route `gia.tenants`, `admin` middleware). It creates and renames tenants, appoints a client admin from an existing user or a new one, removes client admins, and shows counts.
- A "Tenants" sidebar entry is added client-side by a pushed script, because production overlays the sidebar.
- Devices and users join a tenant through the upstream screens: move devices into the tenant's device group, and add users to the tenant's user group.

## What a client admin can do (phase 1)

| Area | Allowed (tenant rows only) |
|---|---|
| Devices | list, detail, edit (alias/note/owner/group within tenant), delete/restore/force-delete, approve/reject, move between tenant groups, add to address books, share links, release ID, export CSV |
| Web client | open for a tenant device (device-bound ticket); address-book password sign-in for tenant devices |
| Remote management | Manage tab with every RMM job at mgmt **admin** level, bulk actions from the device list, jobs list and CSV, file push/pull, deploy packages and catalogue entries from the global libraries (read-only), run saved and ad-hoc scripts |
| Users | create (inside the tenant), edit, disable/enable, delete, set password, reset 2FA, force logout, assign devices, grant tenant device groups |
| Groups | read-only list of the tenant's groups |
| Address books | own and tenant users' books, entries, tags; sharing rules only with tenant users and groups |
| Logs | connections, file transfers, alarms, logins and console audit, filtered to tenant devices and users; exports likewise |
| Installers | the public `/downloads` page (already-published installers only) |
| Account | own profile, password, 2FA, theme, language |

Refused (403 or not rendered):

- Settings (all tabs, SMTP, OIDC, backups, retention, server/relay/keys), Diagnostics, Setup wizard;
- Roles, API tokens, Strategies, Invitations;
- the Client downloads manager and publishing, the rdgen/installer builder link;
- mgmt Settings (signing, pause, permissions), mgmt Alerts (rules and events), schedules;
- package upload, package/catalogue/script library writes;
- creating, renaming or deleting groups, and group access grants;
- the Tenants page.

## Upstream edits

| File | Change | Why |
|---|---|---|
| `app/Models/User.php` | Three marked hooks (+13 lines):<ul><li>`consoleAllows()` and `consoleLevel()` return `TenantContext::levelFor()` when the user is a client admin;</li><li>`accessibleDeviceGroupIds()` returns `TenantContext::deviceGroupIdsFor()`.</li></ul>Each returns null, so upstream logic runs, for everyone else. | Every upstream screen, the sidebar, the API-token guard and the RustDesk-client API ask these methods. They are plain model methods with no extension point, and a subclass via the auth provider would change the class of every signed-in user. |

**Not edited:**

- `bootstrap/providers.php` stays byte-identical to production's. `GiaTenantServiceProvider` is registered from `MgmtServiceProvider::register()`, which is our own file.
- Audit actions are added to our `App\Services\Mgmt\AuditActions` (already spread into ConsoleAuditList), under a new area `tenant`.
- No views, layouts or overlays are edited; see [UI](#ui).

## Deploy

`gia/deploy` covers both layers.

**build-manifest.sh:**
- lists the `gia_tenant_` migrations;
- accepts `origin/gia-mgmt` as an extra baseline.

**apply.sh:**
- accepts and runs only `mgmt_` and `gia_tenant_` migrations, by `--path`, create-table only;
- post-checks the `gia.*` routes.

**rollback.sh:**
- `DROP_TABLES=1` drops only the tables of migrations **that apply added** (from NEW_FILES), so peeling off the tenants layer never drops mgmt tables;
- a backup with NEW_FILES is accepted as the baseline for its own layer;
- empty tenant directories are removed.

Roll layers back in reverse order. `make-bundle.sh` takes `BUNDLE_PREFIX`.

## Tests

`tests/Feature/GiaTenants/*`, using the fixture `tests/GiaTenants/helpers.php`: tenants A and B, each with a client admin, members, devices and an extra group; untenanted devices and users; a super-admin and an ordinary user; logs, address books and audit rows for all of them; and seeded secret settings (SMTP password, username and host, OIDC secret, FTP password, Apprise URLs).

**RouteAllowlistTest**
- Every `ROUTES` entry exists.
- **Every web route in the router** that is not allowlisted is a 403 for a client admin (all methods), with no secret in the body.
- A route registered at runtime, named or unnamed, is a 403 for a client admin and works for others.
- All allowed pages are 200, show the tenant's rows, contain no secret and no other tenant's or global names, and show the badge.
- **Every Livewire component** on the allowed pages refreshed over real HTTP: no secrets, no foreign rows.
- Super-admin and ordinary user: same pages and redirects as before; the nav entry only for the admin.

**DirectAccessTest**
- Device, user and job-CSV URLs of B, untenanted devices, super-admins and other client admins: 404.
- An address-book deep link to B's book falls back.
- Groups page shows only tenant groups.
- Pulled files of B's devices: 404.
- **Web client by peer id:**
  - tenant device: 200 with a device-bound `cdw2` ticket;
  - B, untenanted, unknown, empty or no id, or a trashed tenant device: 403 on both `webclient` and `webclient.address-book-password`;
  - super-admin: unchanged `cdw1`.
- API v1 with a client-admin-owned token: refused on every resource, and nothing changes. The super-admin token still works. Deleting a root group through the API: 409.
- Computed levels.
- A super-admin with a stray admin row stays super-admin.

**LivewireGuardTest**
- **Real `/livewire/update` HTTP:**
  - a replayed SettingsPage snapshot is a 403, with no secrets, and an SMTP update has no effect;
  - device move to B's group or to "no group" is a 403; move within the tenant works;
  - delete and force-delete of foreign devices: 404;
  - unknown method: 403;
  - `deviceId` tampering on DeviceDetail and DeviceManage: 403, and no job row;
  - user edit of B, delete of the super-admin, posting `is_admin` or `role_id`: 403;
  - a new user is clamped into the tenant root group.
- **Every Livewire class in app/** is either allowlisted, silent, or refused at mount (checked by enumeration).
- Library writes (packages, catalogue, scripts, schedules, groups) and package upload refused; file upload allowed.
- User escalation matrix: 7 actions × 7 forbidden targets (B, untenanted, super-admin, B's client admin, a co-client-admin, itself, the ordinary user). Group and grant clamping, disable, 2FA reset, delete and assign within the tenant work.
- Device escalation: mount of B or untenanted devices 404; create, edit, move and delete rules.
- Mgmt job dispatch against B or untenanted devices (Manage tab, bulk, package deploy to devices or B's group): no job row; tenant devices get jobs.
- Address-book sharing: everyone, B's user and B's group refused; a tenant user allowed; B's book not readable.
- All five log lists and their CSV exports show only tenant rows.

**WriteGuardAndAdminTest**
- About 40 direct writes, by every code path, refused. They cover escalation fields, foreign users and devices, groups and grants, `gia_*` (a client admin cannot remove itself or change its tenant), settings, roles, tokens, strategies, mgmt libraries and settings, forged audit rows, "everyone" rules and TRUNCATE. In-tenant writes still work.
- Inert for super-admin, ordinary user and CLI; the super-admin sees every tenant's rows.
- Tenants page:
  - tenant creation is transactional; a duplicate slug is refused; rename works;
  - appointing a new user puts them in the root group; a super-admin or an existing client admin is refused;
  - removal works, and is admin-only.
- Root groups cannot be deleted from GroupList; other groups can.
- A removed client admin is an ordinary user at once.

## Progress

Phase 1 is complete. Branch `gia-tenants` is pushed to origin and not merged into `gia-mgmt` or `main`.

**Commits**
- `96225ed`: tables, TenantContext, the four enforcement layers, Tenants page, User.php hooks, first tests.
- `002d1d1`: isolation test suite, alert fix (admin-action alerts now fire for client-admin actions), deploy kit for the `gia_tenant_` layer, this file.
- `0c97817`: MANIFEST regenerated (141 files, 10 migrations incl. the 4 `gia_tenant_` ones); UPSTREAM-EDITS and OVERLAY-CHANGES.
- The final commit adds `gia/deploy/tenant-smoke.php` and these results.

**Bundle**
- `~/code/gia-mgmt/deploy-bundles/gia-tenants-deploy-0c97817.tgz`
- sha256 `bd7d90b8e9ec15f5878070e4c0b15ed0d7d4acb15b8850a400d1212a20b8eee3`
- Built from `0c97817`, so it does not contain `tenant-smoke.php`. To use the script, copy it into the container from the repo, as shown in its header.

**Tests** (`gia/tools/run-tests.sh`, full suite)
- Result: **1279 passed, 0 failed (6702 assertions)**, 128.9 s.
- Of these, 27 are tenant isolation tests in `tests/Feature/GiaTenants/`:
  - RouteAllowlist: 6
  - DirectAccess: 5
  - LivewireGuard: 11
  - WriteGuardAndAdmin: 5

**Rehearsal** (prod copy `prod-dump-20261207-1119.sql.gz`, container `gia-mgmt-reh`; production was not touched)
1. Replaced the dump, then `docker compose down -v` and `up -d`. The container came up healthy.
2. `apply.sh --dry-run` reported 141 files and 10 migrations, all run by `--path`.
3. Real apply:
   - backed up 5 existing files, added 136;
   - the 4 `gia_tenant_` migrations ran as create-table only;
   - caches were rebuilt;
   - 5 api/mgmt routes and 2 `gia.*` routes registered;
   - restarts=0.
4. `tenant-smoke.php`: **41/41 PASS**. It covers:
   - a throwaway pair of tenants, a client admin and devices;
   - own device and user visible, other tenant's device and user 404;
   - 9 admin-only areas 403;
   - web client allowed for its own peer, 403 for another tenant's peer, an existing prod peer, and no id;
   - no stored SMTP/OIDC/backup secret in any of 12 allowed pages;
   - write guard refused 4/4 out-of-tenant writes;
   - super-admin unchanged;
   - cleanup left 0 rows behind.
5. `DROP_TABLES=1 rollback.sh` was clean:
   - `providers.php` and `User.php` are back to their stock hashes (`c47d27…`, `d8b6f743…`);
   - 0 gia_tenant/mgmt files, tables or routes;
   - core tables intact;
   - login 200, restarts=0.
   - Note: on this prod copy the mgmt tables were also dropped, because the mgmt migration files were new to that container. That is expected for `DROP_TABLES=1`. On the live server, run rollback **without** `DROP_TABLES` unless you want to drop the tables.
   - `migrate:reset --path` prints "Migration not found" for every stock migration. This is noise: it does not touch them.
6. Re-apply was clean, the smoke ran 41/41 PASS again, login 200, restarts=0.
7. Ran `docker compose down -v`. The rehearsal has been removed.

**Upstream edits:** `app/Models/User.php` only (three marked hooks, +13 lines). It is listed in `UPSTREAM-EDITS.md` and recorded as an `M` line in MANIFEST with base and ours hashes. `bootstrap/providers.php` is not changed by this layer: the tenant provider is registered from `MgmtServiceProvider`.

## Not done / known limits (phase 1)

- **Groups are read-only** for client admins. Creating, renaming and nesting site groups is phase 2; `parent_id` is already in the tables.
- **mgmt Alerts and Schedules** are not available to client admins (rules are global). Per-tenant alert rules and schedules are phase 2.
- **Invitations** (email invites) are not available to client admins; they create users directly.
- **Open-mode web client:** in open (not approved-only) mode, hbbs does not check web tickets, so the console cannot stop a signed-in client admin's browser from dialling an arbitrary peer id over the WebSocket bridge. The device's RustDesk password is then the barrier, exactly as for any RustDesk client. The console refuses the page and the address-book password for foreign peers. Approved-only mode with CortenDesk Server ≥ 1.5.0 enforces the device-bound ticket.
- **RustDesk desktop client.** A client admin signed into the RustDesk desktop client gets the upstream ordinary-user client API, with group-tab visibility of its tenant's device groups (from the computed `accessibleDeviceGroupIds`). That client API has no admin functions.
- **Ambiguous memberships:** a user put into two tenants' groups by a super-admin is invisible to both client admins (fails closed). The Tenants page refuses to appoint such a user.
- **Tenant deletion** is not offered in phase 1, because it would need a decision about the tenant's devices and users. Remove its client admins and move its members instead.
- **Translations:** `lang/<locale>/gia_tenants.php` holds English text in all 12 locales, so `lang:check` stays clean.

## Phase 2/3 notes

- **Phase 2:**
  - allow `group` rw in `TenantContext::LEVELS`;
  - add `user_groups`/`device_groups` (+ ownership rows with `parent_id`) to the write-guard policy, with checks that the new group's ownership row is written in the same request;
  - allowlist GroupList create/save/delete with TenantPolicy checks.
- **Phase 3:** tenant roles. Clamp through `Permissions::satisfies` against `TenantContext::LEVELS`, and keep upstream `roles` out of reach.
