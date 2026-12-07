<!-- Modified by GIA Consulting -->
# GIA RD multi-tenancy: phase 1 (client admins), phase 2 (sub-groups), phase 3 (tenant roles)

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
- [Phase 2: nested sub-groups](#phase-2-nested-sub-groups)
- [Phase 3: tenant custom roles](#phase-3-tenant-custom-roles)
- [Phases 2-3: tests, deploy, rehearsal, status](#phases-2-3-tests-deploy-rehearsal-status)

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

(The plan as written after phase 1; implemented as described in the next sections.)

- **Phase 2:**
  - allow `group` rw in `TenantContext::LEVELS`;
  - add `user_groups`/`device_groups` (+ ownership rows with `parent_id`) to the write-guard policy, with checks that the new group's ownership row is written in the same request;
  - allowlist GroupList create/save/delete with TenantPolicy checks.
- **Phase 3:** tenant roles. Clamp through `Permissions::satisfies` against `TenantContext::LEVELS`, and keep upstream `roles` out of reach.

## Phase 2: nested sub-groups

Inside its tenant a client admin creates, renames, moves and deletes **sub-groups**, of both device groups and user groups (for example one per site), and moves devices and users between the tenant's groups, the root groups included.

### Storage

- Groups are still upstream `device_groups` / `user_groups` rows. Ownership and hierarchy are in the existing `gia_tenant_device_groups` / `gia_tenant_user_groups` tables, through the `parent_id` column that phase 1 reserved. **No table was altered and no new table was needed for phase 2.**
- `TenantContext::tree()` reads a tenant's tree as child ⇒ parent:
  - the root has no parent;
  - a non-root row with a missing or foreign parent hangs under the root (this covers phase 1's `dgA2`-style rows, and rows whose parent a super-admin deleted);
  - a cycle written behind our back is broken by hanging the group under the root.
- Depth: the root is level 0, and sub-groups may sit at levels 1-5 (`TenantContext::MAX_DEPTH = 5`). A move checks the depth of the whole subtree being moved.

### Rules (`App\Services\Tenants\TenantGroups`)

| Action | Rule |
|---|---|
| Create | The parent must be a group of the same tenant that the actor reaches; otherwise 403, so another tenant's, an untenanted or an unknown parent is refused. The new row and its ownership row are written in **one transaction**. |
| Rename | Sub-groups only. A root group is 409; a super-admin renames the tenant on the Tenants page. A root group's note may be edited. |
| Move (re-parent) | Sub-groups only (a root is 409). The new parent must be in the tenant. A cycle is refused: the group itself or any group in its subtree. The depth cap is checked. |
| Delete | **Decision: deleting a sub-group that has sub-groups is REFUSED (409); its members MOVE TO THE PARENT.** Devices, trashed ones included, get the parent's `device_group_id`. Users join the parent and then leave the group, so they never leave the tenant mid-way. Grants on the group (`device_group_user`, `device_group_user_group`, `group_accesses`) are removed, as upstream's delete does. Root: 409. A device group that scopes a role assignment: 409. |
| Move device | The device must be in the actor's reach (otherwise 404); the target must be a tenant group the actor reaches (otherwise 403). |
| Move user | The user must be editable: a member, never itself, a client admin, a super-admin or an outsider (otherwise 403). The target must be a tenant user group. The user joins the target, then leaves the tenant's other groups, so membership stays unambiguous. |

**Visibility:**
- A client admin always sees the whole tenant tree.
- An ordinary member's device visibility is exactly upstream's: the device groups granted to it or to its user groups (`device_group_user_group`, `group_accesses`). A grant on a parent does **not** implicitly include the parent's sub-groups, because upstream grants are flat. Grant each site group, or use a role scope (phase 3), which is subtree-based.

### Enforcement added

1. **Write guard** (`TenantWriteGuard`): `device_groups`, `user_groups`, `device_group_user_group` and `group_accesses` are now checked tables.
   - **A group INSERT is refused unless `TenantGroups` armed a one-shot permit** (`TenantContext::permitGroupInsert`) inside the transaction that writes the ownership row. A group row without ownership can therefore never be written by any path: upstream GroupList, model events, the query builder or raw SQL. The `gia_*` tables stay refused to tenant sessions; `TenantGroups` writes ownership and `parent_id` only after its own validation.
   - On UPDATE, only `name`, `note` and the timestamps may be set. Renaming a root is refused, and so is any write to a role holder's scope group.
   - On DELETE, the rows must be tenant groups that are not a root, have no sub-groups and have no devices or members left.
   - Grants must name tenant groups, and the accessor user must be editable.
2. **Livewire guard:**
   - GroupList now allows `create`, `edit`, `save` and `deleteGroup`; the properties `editing` and `modalType` are locked.
   - In a tenant session, `TenantPolicy` routes **create** through `TenantGroups::create` (the parent is the tenant root, or a role holder's scope) and **delete** through `TenantGroups::delete`, then skips the upstream method with Livewire's early return.
   - **Edit** runs upstream on tenant rows only. Its grant lists are clamped to the tenant, and renaming a root is a 409.
   - The new tree component `GiaTenantGroups` is allowlisted.
3. **LEVELS:** `group` is now `rw` for client admins. The existing scopes already restrict `DeviceGroup` and `UserGroup` to the tenant, so every group list and picker shows only tenant groups: GroupList, the user editor, the device editor, the device-list group picker, the package deploy picker and the tree page. Untenanted groups never appear.
4. **Routes:** `gia.tenant-groups` (`/my-tenant/groups`) joins the allowlist.
5. **Everyone:**
   - A tenant root group still cannot be deleted (409, GroupList and the API).
   - New: a device group that scopes a tenant-role assignment cannot be deleted either (409, GroupList and `DELETE /api/v1/device-groups/{id}`; the FK restricts as a last resort).

### UI

- **`/my-tenant/groups`, "Sites & sub-groups"** (linked from `/my-tenant`) shows the device-group and user-group tabs as an **indented tree** in GroupList's styling: card, `rd-tabbar`, table, a root badge and corner-arrow indentation. Each row offers Add sub-group (hidden at the depth cap), Rename, Move and Delete, except on the root. The toolbar has "Move a device" and "Move a user".
- Business-rule refusals (cycle, depth, has sub-groups, scope in use) show as messages. Tampering (a foreign id posted into the form) is a 403 or 404.
- The upstream **Groups** page also works for client admins: create (under the root), edit with clamped grants, delete (members move to the parent).
- **Super-admins:** the Tenants page has a "Show groups" action per tenant, giving a read-only indented tree of both kinds and the tenant's role count.

## Phase 3: tenant custom roles

A client admin defines custom roles for **its** tenant's users, for example "site tech", "read-only" or "RMM-allowed". It assigns them, optionally **scoped to a device-group subtree**, unassigns them, and deletes unused ones.

### Tables (create-table only)

| Table | Columns |
|---|---|
| `gia_tenant_roles` | id, tenant_id (FK cascade), name (unique per tenant), description, `console_levels` (JSON, none/r/rw per upstream console area), `mgmt_levels` (JSON, manage/scripts/software ⇒ none/viewer/operator/admin), created_by, timestamps |
| `gia_tenant_role_users` | user_id (**unique**: one tenant role per user), tenant_id, role_id (FK **restrict**: a role in use cannot be deleted), scope_device_group_id (nullable, FK **restrict**), assigned_by, timestamps |

Migrations: `database/migrations/2026_12_07_2000{50,60}_gia_tenant_*.php`. The upstream `roles` table is never touched: it stays scoped to nothing and write-refused for tenant sessions.

### Rights are capped twice

- **At save** (`TenantRoles::save`), a request is **refused** when it asks for any of the following; nothing is stored:
  - more than `TenantContext::LEVELS` (the client admin's own: device, user, group, address_book and audit at rw);
  - anything in `ROLE_FORBIDDEN` (setting, token, strategy);
  - an unknown area or level, or an mgmt level outside `Access::LEVELS`.
- **At evaluation** (`TenantContext::roleOf`), the stored JSON is never trusted:
  - it is clamped again on every request: forbidden areas become none, everything is capped at LEVELS, unknown keys are dropped, bad values become none;
  - mgmt levels are capped at `admin`, the client admin's own;
  - a tampered row (`{"setting":"rw","token":"rw",…}`, `"manage":"superadmin"`) therefore yields settings, token and strategy at none, and manage at none.
- **Fail closed:** a holder whose row is inconsistent gets **nothing**, never upstream rights. That covers:
  - the role belongs to another tenant than the assignment row;
  - the holder is not an unambiguous member of the tenant;
  - the scope is not a tenant device group.

### Who can do what

- **Only a client admin session** manages roles: `TenantRoles::requireClientAdmin`, route `gia.tenant-roles`, and the `GiaTenantRoles` component, which is in `LivewireGuard::CLIENT_ADMIN_ONLY` and `GiaTenantGate::CLIENT_ADMIN_ONLY`. A role holder can never edit its own role or assignment. The `gia_*` tables are write-refused for every tenant session.
- **Assignment targets** are editable members only. Refused (403): the client admin itself, any client admin, a super-admin, a user of another tenant, an untenanted user. The scope must be one of the tenant's device groups; another tenant's or an untenanted group is a 403.
- **Roles of tenant A are invisible to B:** B cannot list, edit, delete or assign them (404).
- **Assigning or unassigning ends the holder's sessions**, so a change takes effect at the next sign-in, never mid-session with stale rights.
- **Deleting a role in use is refused** ("unassign first"), backed by the FK. Unassigning returns the user to an ordinary member with upstream baseline rights.
- **Appointing a role holder as client admin** (Tenants page) drops its role in that tenant. A role in another tenant is refused.

### Wiring (no new upstream edit)

- The existing `User.php` hooks call `TenantContext::levelFor()` and `deviceGroupIdsFor()`, which now also answer for role holders:
  - the clamped role levels;
  - the scope subtree, or the whole tenant when the assignment is unscoped.
- `Mgmt\Access::level()` (our file) asks `TenantContext::mgmtLevelFor()`: `admin` for a client admin, the clamped role level for a holder, null for everyone else.
- `GiaTenantGate` activates the tenant context for client admins **and** role holders (`TenantContext::activateFor`).
- `User.php` is byte-identical to phase 1 (MANIFEST hash `39ce6947…`).

### Role holders get the same fail-closed guards, restricted further

1. **Route allowlist:** the same `ROUTES`, minus `CLIENT_ADMIN_ONLY` (the roles page). Each route also needs its area at the right level (`ROLE_ROUTES`):

   | Routes | Needs |
   |---|---|
   | devices, devices.show, webclient, webclient.address-book-password | device r |
   | users, users.show | user r |
   | groups, `/my-tenant/groups` | group r |
   | address-books | address_book r |
   | logs.connections, logs.file-transfers, logs.alarms | audit r |
   | logs.logins, logs.console | audit rw (upstream's split) |
   | mgmt.* | any mgmt level |

   Everything else is 403, as for client admins. Their API tokens are refused, as client admins' are.
2. **Livewire:** the same component and method allowlist. `ROLE_AREAS` adds, per component, the area needed to mount it. Every method that is not a read method needs that area at rw.
3. **Write guard:** for a role holder, every checked table needs its area at rw (`AREAS`). The exceptions are rows of its own account (profile, password, theme, own tokens).
4. **Scopes:** the tenant's device set **is** the scope subtree for a scoped holder. Device lists and details, device groups, logs by device, mgmt rows, the web client (`ownsRustdeskId`) and pickers all see only the subtree.
5. **Scoped group managers:**
   - they work strictly **below** their scope group: the scope itself cannot be renamed, moved or deleted by them, and the guard refuses writes to it;
   - a new device's "no group" lands in the scope, not the tenant root;
   - user groups are tenant-wide, because roles scope devices, not people.
6. **Users:** a holder with `user` rw edits ordinary members only. It never edits another role holder (which could be an account with more rights), a client admin or itself. New users are still clamped into the tenant, with `is_admin` false and `role_id` null.
7. **Remote management:**
   - levels come from the clamped role, apply only to the scoped tenant devices, and never exceed `admin`;
   - library writes (packages, scripts, schedules) stay refused at every level, as for client admins.

**Never available to a role, whatever is stored:**
- settings and SMTP;
- API tokens and strategies;
- upstream Roles;
- client downloads, publishing and installer builders;
- mgmt settings, signing and global alerts;
- the Tenants page and the tenant roles page;
- `is_admin`, creating client admins, and audit outside the tenant.

### UI

**`/my-tenant/roles`, "Tenant roles"** (client admins only, linked from `/my-tenant`) has two parts:
- **Roles:** a table with a rights badge summary and holder count, plus an editor. The editor's console selects offer only levels up to the client admin's own, so forbidden areas show "None" and are disabled. Its RMM selects are capped at admin.
- **Assignments:** every editable member, with their role and scope, and Assign (role plus optional scope from the indented tree) or Remove.

A role holder's `/my-tenant` page shows only the links its role allows.

## Phases 2-3: tests, deploy, rehearsal, status

### Commits (branch `gia-tenants`, pushed; not merged into gia-mgmt or main)

| Commit | Content |
|---|---|
| `7066c6e` | Phase 2 and 3 code: TenantGroups, tree page, GroupList through the policy, tenant roles and tables, clamped evaluation, role-holder guards; sub-group tests |
| `6f9ab71` | Tenant-role tests; lang keys; grant cleanup only when rows exist |
| `bff0e48` | `gia/deploy/tenant-smoke-p23.php`; apply.sh route post-check; smoke scripts shipped in the bundle |
| `ed6b69b` | MANIFEST regenerated: 151 files, 12 migrations including `gia_tenant_roles` and `gia_tenant_role_users` |
| `66a7991` | This documentation (TENANTS.md phases 2-3, UPSTREAM-EDITS) |

### Tests (`gia/tools/run-tests.sh`, full suite)

- **1294 passed, 0 failed (7807 assertions)**, 78.6 s.
- `tests/Feature/GiaTenants/` has **42 tests**: 27 from phase 1 (all re-run and green), plus 7 in `SubGroupTest` and 8 in `TenantRoleTest`.
- Two phase 1 assertions changed, **intentionally**, because phase 2 makes groups rw:
  - `DirectAccessTest`: `consoleAllows('group','rw')` is now true;
  - `LivewireGuardTest`: "GroupList writes refused" became "foreign or untenanted groups are 404 and untouched".
- `lang:check`: 2760 keys, 12 languages, no drift.

**SubGroupTest**
- Nested create writes the ownership row.
- Depth cap at 5.
- Parent refused (403) when it belongs to B, is untenanted, is of the wrong kind or is unknown.
- A group row without ownership is refused on every path, including raw SQL; `gia_*` ownership tampering is refused.
- Cycles (self, descendant) are refused.
- Root: rename, move and delete are 409 through the service, and rename and delete are refused through raw SQL; a note is fine.
- The depth check on move counts the subtree.
- Delete with sub-groups is 409; devices and users move to the parent and stay tenant members.
- Device and user moves:
  - across tenants or to a global group: refused;
  - for 6 forbidden user targets: refused;
  - within the tenant: they work.
- Grants and group_accesses to B or global groups are refused.
- Upstream inheritance for ordinary members is unchanged.
- **GroupList over real `/livewire/update`:**
  - create writes ownership and clamps grants;
  - posting the locked `editing` or `modalType` is a 403;
  - foreign ids are 404;
  - root delete or rename-away is 409;
  - deleting its own sub-group moves its devices to the parent.
- **Tree page over real HTTP:**
  - a create under a sub-group works;
  - a foreign parent or move target posted into the form is a 403;
  - foreign rename or delete is 404;
  - foreign devices are 404;
  - a cycle shows a message and changes nothing;
  - client admin B sees nothing of A;
  - super-admin and ordinary user: 404.
- **Pickers:** 7 pages and 9 modal pickers show no B, global or super-admin group, device or user. The super-admin sees each tenant's tree on the Tenants page.
- **API:** tenant tokens are refused on group writes (401 or 403). The super-admin API: root delete 409, sub-group delete 200.

**TenantRoleTest**
- Excess rights at save are refused: setting, token, strategy, unknown area, bad level, bad mgmt level. Nothing is stored. The same refusal goes through the Livewire editor.
- Names are unique per tenant, and a duplicate name in B is allowed.
- Raw writes to `gia_tenant_roles` and `roles` are refused.
- **A tampered stored JSON is clamped at evaluation:**
  - settings, token and strategy are none;
  - a bogus mgmt level becomes none;
  - 9 admin-only routes are 403 with no secrets;
  - a foreign role or tenant on the row leaves the holder with nothing at all.
- **Cross-tenant:**
  - assignment refused for 6 forbidden targets and for B or global scopes;
  - B cannot list, assign, save or delete A's role (404), and its role screen shows none of A;
  - a tampered row for a B user gives nothing.
- Appointing a holder as client admin drops the role.
- **Escalation by a holder:**
  - managing roles, editing its own role row or assignment, writing `gia_tenant_admins`, `is_admin` or `role_id`: all refused;
  - the roles page and component: 403;
  - editing another holder, the client admin, itself, B or the super-admin: refused;
  - a new user is clamped into the tenant.
- **Level restriction** (read-only role):
  - 14 routes give 200 or 403 as the role says;
  - write methods are 403; component mounts are 403;
  - raw writes are refused, while its own account write works;
  - mgmt none means no jobs and no `Access::any`;
  - API token refused.
- **Mgmt and scope:**
  - holder's devices = the scope subtree;
  - manage is operator, scripts none;
  - a device outside the scope is 404 (page and DeviceManage);
  - **web client:** a scoped device gets a 200 with a device-bound `cdw2` ticket; outside the scope or tenant, 403;
  - a job runs for the scoped device and not for others;
  - script.run is refused;
  - creating under the scope works; creating at the root, renaming or deleting the scope, renaming another site, or a raw rename of the scope: all refused;
  - "no group" lands in the scope;
  - the scope group cannot be deleted by a super-admin either (GroupList 409, API 409).
- **Role in use:** delete refused, through the service and the Livewire screen; unassign then delete works; the screen's assign accepts the scope and refuses a B scope or B's client admin.
- **A role holder with every grantable right:**
  - every non-allowlisted web route in the router is a 403 with no secrets;
  - 15 allowed pages show no secrets and no foreign rows;
  - replayed SettingsPage and Tenants snapshots are 403, and an SMTP update has no effect;
  - mgmt library writes are refused.

### Deploy kit

- **`build-manifest.sh`** (same pattern) picks up the new `gia_tenant_` migrations. MANIFEST: 151 files, 12 migrations. The 5 `M` lines are unchanged from phase 1, User.php included.
- **`apply.sh`:**
  - unchanged logic: create-table migrations by `--path`, `mgmt_` and `gia_tenant_` only;
  - the post-check now expects 4 `gia.*` routes when the manifest carries `gia_tenant_roles`.
- **`rollback.sh`:** unchanged. On a bundle applied on top of phase 1, `NEW_FILES` holds exactly the 10 new files, including the 2 migrations. `DROP_TABLES=1` therefore drops only `gia_tenant_roles` and `gia_tenant_role_users`, and restoring the backup brings back the phase 1 files.
- **Sub-groups after a rollback:** the sub-groups created in phase 2 stay in the phase 1 tables, which phase 1 code treats as ordinary tenant groups.
- **`make-bundle.sh`** now also ships `tenant-smoke.php` and `tenant-smoke-p23.php`. They are not deployed into `/app`; copy them in, as their headers show.

### Bundle

- `~/code/gia-mgmt/deploy-bundles/gia-tenants-p23-ed6b69b.tgz` (159 entries, built from `ed6b69b`)
- sha256 `f83ffdc84a1320e51f00c374b16f64ab6907007fa837dba714b756ec01ae502d`

### Rehearsal (throwaway `~/code/gia-mgmt/rehearsal`; production 192.168.0.17 and other containers not touched)

Setup: stock `ghcr.io/marcpope/cortendesk:1.23.2` plus the live DB copy `prod-dump-20261207-1119.sql.gz`, which predates phase 1. The init dump's sha256 equals the private copy's.

1. **Fresh start:** `docker compose down -v`, then `up -d`. Healthy, login 200, User.php at its stock hash.
2. **Phase 1 bundle** `gia-tenants-deploy-0c97817.tgz` (mirrors live today):
   - backed up 5 files, added 136;
   - the 4 `gia_tenant_` migrations ran;
   - 2 `gia.*` routes;
   - `tenant-smoke.php`: **41/41 PASS**.
3. **P2/3 bundle, dry run:**
   - the 5 upstream files report "already applied" (ours);
   - 35 files would change;
   - migrate is listed with 12 `--path` arguments, of which only the 2 new ones are pending.
4. **P2/3 bundle, real apply:**
   - backed up 141, new 10;
   - `gia_tenant_roles` and `gia_tenant_role_users` created;
   - 4 `gia.*` routes;
   - restarts 0.
   - `tenant-smoke-p23.php`: **63/63 PASS**. `tenant-smoke.php` again: **41/41 PASS**, login 200.
5. **Rollback of the P2/3 bundle only** (`DROP_TABLES=1 rollback.sh <p23 backup>`):
   - dropped exactly the 2 new tables, restored 141 files, removed 10;
   - **all 141 phase 1 manifest files are byte-identical to the phase 1 bundle**;
   - no P2/3 files left; phase 1 tables intact; 2 `gia.*` routes (`gia.tenants`, `gia.my-tenant`);
   - `tenant-smoke.php`: **41/41 PASS**, login 200, restarts 0.
6. **Re-apply:** clean, with 2 migrations and 4 routes. `tenant-smoke-p23.php`: **63/63 PASS**; `tenant-smoke.php`: **41/41 PASS**; login 200; restarts 0.
7. **Teardown:** `docker compose down -v`. No rehearsal container or volume is left.

**What `tenant-smoke-p23.php` covers** (it prints only PASS/FAIL lines and counts):
- **Throwaway world:** tenants A and B, two client admins, a member, a role holder and devices.
- **Sub-groups:**
  - nested creation with an ownership row;
  - refused: a cross-tenant or untenanted parent (403), a cycle, the depth cap, root delete or rename (409), a group row without ownership (403);
  - device and user moves: refused across tenants, working inside the tenant.
- **Pages:** the tree page and `/groups` show only own groups, for both tenants.
- **Roles:**
  - settings or token rights refused at save;
  - a scoped role created and assigned;
  - assignment to B's user, to itself or to the super-admin refused; B cannot use the role (404); delete in use refused;
  - the holder cannot manage roles or rewrite its own row;
  - a tampered role is still clamped (settings, token and strategy none; manage operator; bogus scripts none).
- **As the role holder, over HTTP:**
  - `/devices` shows only its subtree; a device outside the scope or in B is 404;
  - web client: 200 in scope, 403 outside;
  - 11 admin-only or out-of-role routes are 403;
  - 7 pages are 200 with no secret and no B row.
- **Roles page:** client admin A sees its role; B does not.
- **Unchanged users:** the super-admin's pages, and an ordinary member gets no tenant context.
- **Cleanup:** nothing is left behind.

### Upstream edits

- **None new in phases 2-3.** `app/Models/User.php` keeps phase 1's three marked hooks, byte-identical (MANIFEST `M` hash `39ce6947…`).
- `bootstrap/providers.php` and the other `M` files are unchanged.
- Role holders reach the hooks through `TenantContext`. `Mgmt\Access` is our own file.

### Not done / limits (phases 2-3)

- **Not deployed to production.** Applying `gia-tenants-p23-ed6b69b.tgz` on top of the live phase 1 deploy is a separate, approved step: the same commands as the rehearsal, then the two smoke scripts.
- **One tenant role per user.** No role inheritance, and no per-role user-group scoping: a scope narrows devices only.
- **Upstream grants are flat.** Granting a parent device group to a user group does not include its sub-groups. Role scopes are subtree-based.
- **Super-admin edits through upstream screens:**
  - deleting a non-root sub-group that has children re-hangs the children under the tenant root; the tenant session refuses it;
  - deleting a role-scope group is 409.
- **Role holders never manage roles,** and never create client admins or tenants (by design).
- **Group writes by role holders:**
  - deleting a group that still carries per-user device grants needs `user` rw as well as `group` rw; it fails closed otherwise;
  - moving users needs `user` rw; moving devices needs `device` rw.
- **Still as in phase 1:**
  - per-tenant mgmt alert rules and schedules;
  - invitations;
  - tenant deletion;
  - open-mode web client (see the phase 1 limits).
- **Translations:** the new `gia_tenants` keys are English in all 12 locales, as in phase 1.
