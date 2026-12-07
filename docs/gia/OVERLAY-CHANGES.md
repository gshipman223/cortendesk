<!-- Modified by GIA Consulting -->
# Changes for the branded overlay files (not edited in this repo)

Production overlays these with branded copies, so this branch leaves them
untouched. Apply the following to the branded copies when convenient.
Nothing breaks without them: every management screen is reachable from the
device page (Manage tab) and from the in-page tab bar on `/mgmt/*`
(`resources/views/mgmt/partials/nav.blade.php`).

## `resources/views/layouts/partials/sidebar.blade.php`

Add a "Remote management" block after the MONITOR section (after the
`@endif` that closes `$canAudit`, before `@if ($canSettings)`). The strings
already exist in `lang/*/mgmt.php`.

```blade
{{-- Modified by GIA Consulting: GIA RD remote management --}}
@if (\App\Services\Mgmt\Access::any(auth()->user()))
    <li class="rd-nav-title">GIA RD</li>
    <li class="rd-nav-item {{ request()->routeIs('mgmt.jobs') ? 'rd-current' : '' }}">
        <a href="{{ route('mgmt.jobs') }}" class="rd-nav-link"><i class="ri-list-check-3"></i><span> {{ __('mgmt.nav_jobs') }} </span></a>
    </li>
    @if (\App\Services\Mgmt\Access::allows(auth()->user(), 'software', 'viewer'))
        <li class="rd-nav-item {{ request()->routeIs('mgmt.packages') ? 'rd-current' : '' }}">
            <a href="{{ route('mgmt.packages') }}" class="rd-nav-link"><i class="ri-archive-2-line"></i><span> {{ __('mgmt.nav_packages') }} </span></a>
        </li>
    @endif
    @if (\App\Services\Mgmt\Access::allows(auth()->user(), 'scripts', 'viewer'))
        <li class="rd-nav-item {{ request()->routeIs('mgmt.scripts') ? 'rd-current' : '' }}">
            <a href="{{ route('mgmt.scripts') }}" class="rd-nav-link"><i class="ri-code-s-slash-line"></i><span> {{ __('mgmt.nav_scripts') }} </span></a>
        </li>
    @endif
    <li class="rd-nav-item {{ request()->routeIs('mgmt.alerts') ? 'rd-current' : '' }}">
        <a href="{{ route('mgmt.alerts') }}" class="rd-nav-link"><i class="ri-alarm-warning-line"></i><span> {{ __('mgmt.nav_alerts') }} </span></a>
    </li>
    @if (\App\Services\Mgmt\Access::allows(auth()->user(), 'manage', 'admin'))
        <li class="rd-nav-item {{ request()->routeIs('mgmt.settings') ? 'rd-current' : '' }}">
            <a href="{{ route('mgmt.settings') }}" class="rd-nav-link"><i class="ri-settings-3-line"></i><span> {{ __('mgmt.nav_settings') }} </span></a>
        </li>
    @endif
@endif
```

The route names are `mgmt.jobs`, `mgmt.packages`, `mgmt.scripts`,
`mgmt.alerts` and `mgmt.settings`. Each page re-checks permissions itself, so
the `@if`s only hide links.

## `resources/views/layouts/partials/about-modal.blade.php` (optional)

One line under the version, e.g. `GIA RD remote management (protocol v1)`.
Show the signing key id if useful: `{{ app(\App\Services\Mgmt\Signer::class)->isConfigured() ? app(\App\Services\Mgmt\Signer::class)->kid() : 'no key' }}`.
The kid is public.

## Mail branding

Alert mails use the upstream `mail.layout` component. Header and footer show
`config('app.name')`, which on staging is "CortenDesk". Production's branded
APP_NAME applies automatically. The sender is fixed by `config/mgmt.php`:
`rd@giaconsulting.com.au` / "GIA RD", with subject `[GIA RD] <device> - <alert>`.

## `lang/en/{nav,common,...}.php`

No changes needed. Every management string is in `lang/<locale>/mgmt.php`.
The 11 non-English catalogues hold English text until translated. Their keys
and plural forms already match, so `php artisan lang:check` is clean.

## Multi-tenancy (branch `gia-tenants`, docs/gia/TENANTS.md)

Nothing needs to change in the branded overlays, for three reasons:

- **Tenants link.** Super-admins get a "Tenants" sidebar entry, inserted after the Users link by a script that a view composer pushes onto `layouts.app`'s `@stack('scripts')`.
- **Tenant badge.** Client admins get a tenant badge the same way.
- **Sidebar visibility.** The upstream sidebar asks `consoleAllows()`, so it already hides Settings, Strategies, Roles, Diagnostics, Client downloads and the installer builder link from a client admin.

If a branded `layouts/app.blade.php` drops `@stack('scripts')`, re-add it; the badge and the link depend on it. If you prefer a static link, add this for super-admins only, next to Users:

```blade
{{-- Modified by GIA Consulting: GIA RD tenants --}}
@if (auth()->user()?->is_admin)
    <li class="rd-nav-item {{ request()->routeIs('gia.tenants') ? 'rd-current' : '' }}">
        <a href="{{ route('gia.tenants') }}" class="rd-nav-link"><i class="ri-building-line"></i><span> {{ __('gia_tenants.nav') }} </span></a>
    </li>
@endif
```

If a static link is added, the injected one is skipped: it checks for `#gia-nav-tenants`, so give the static `<li>` that id.
