{{-- Modified by GIA Consulting: the "Manage" tab on the device page (client-side; DeviceDetail::TABS untouched). --}}
@if (\App\Services\Mgmt\Access::any(auth()->user()) && ! $device->trashed())
    <li class="nav-item">
        <a href="#manage" class="nav-link rd-mgmt-link" x-bind:class="{ 'active': mgmt }" x-bind:aria-current="mgmt ? 'page' : null"
           x-on:click.prevent="mgmt = true; history.replaceState(null, '', '#manage')">
            <i class="ri-tools-line me-1"></i><span>{{ __('mgmt.tab_manage') }}</span>
        </a>
    </li>
@endif
