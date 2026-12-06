{{-- Modified by GIA Consulting: the "Manage" pane; lazy so the device page costs nothing until it is opened. --}}
@if (\App\Services\Mgmt\Access::any(auth()->user()) && ! $device->trashed())
    <style>
        .rd-mgmt-open > .rd-dd-pane:not(.rd-mgmt-pane) { display: none !important; }
        .rd-mgmt-open .rd-tabbar .nav-link.active:not(.rd-mgmt-link) { color: var(--bs-nav-link-color); font-weight: inherit; border-color: transparent; background: transparent; box-shadow: none; }
        .rd-mgmt-open .rd-tabbar .nav-link.active:not(.rd-mgmt-link)::after { display: none; }
    </style>
    <div class="rd-dd-pane rd-mgmt-pane" x-show="mgmt" x-cloak wire:ignore.self>
        <livewire:mgmt.device-manage :device-id="$device->id" lazy :key="'mgmt-manage-'.$device->id" />
    </div>
    @include('mgmt.partials.chunk-upload-js')
@endif
