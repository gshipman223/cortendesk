{{-- Modified by GIA Consulting: in-page navigation between the remote management screens
     (the sidebar is a branded overlay; see docs/gia/OVERLAY-CHANGES.md). --}}
<ul class="nav nav-tabs nav-bordered rd-tabbar mb-3">
    @foreach (['jobs' => ['ri-list-check-3', 'nav_jobs'], 'packages' => ['ri-archive-2-line', 'nav_packages'], 'scripts' => ['ri-code-s-slash-line', 'nav_scripts'], 'alerts' => ['ri-alarm-warning-line', 'nav_alerts'], 'settings' => ['ri-settings-3-line', 'nav_settings']] as $route => [$icon, $label])
        @continue(in_array($route, ['alerts', 'settings'], true) && \App\Services\Tenants\TenantContext::get()->active())
        <li class="nav-item"><a href="{{ route('mgmt.'.$route) }}" class="nav-link {{ request()->routeIs('mgmt.'.$route) ? 'active' : '' }}"><i class="{{ $icon }} me-1"></i>{{ \App\Services\Mgmt\Labels::nav($route) }}</a></li>
    @endforeach
</ul>
@include('mgmt.partials.chunk-upload-js')
