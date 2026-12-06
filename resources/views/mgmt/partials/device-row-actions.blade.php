{{-- Modified by GIA Consulting: "Manage" kebab on a device-list row (GIA RD remote management). --}}
@if (! $device->trashed() && \App\Services\Mgmt\Access::any(auth()->user()))
    @php $mgmtUser = auth()->user(); @endphp
    <div class="dropdown d-inline-block rd-mgmt-kebab" x-data="{ open: false, x: 0, y: 0 }" x-on:click.outside="open = false" x-on:keydown.escape="open = false" x-on:scroll.window="open = false">
        <a href="javascript:void(0);" class="rd-iconbtn" title="{{ __('mgmt.manage') }}" aria-haspopup="true" x-bind:aria-expanded="open" x-on:click="const r = $el.getBoundingClientRect(); x = Math.max(8, r.right - 220); y = r.bottom + 4; open = !open"><i class="ri-more-2-fill"></i></a>
        {{-- position: fixed so the table's overflow does not clip the menu --}}
        <div class="dropdown-menu" x-bind:class="{ 'show': open }" x-bind:style="'position:fixed;min-width:210px;left:' + x + 'px;top:' + y + 'px'">
            <a class="dropdown-item" href="{{ route('devices.show', $device->id) }}#manage"><i class="ri-tools-line me-1"></i>{{ __('mgmt.open_manage') }}</a>
            @if (\App\Services\Mgmt\Access::allows($mgmtUser, 'manage', 'operator'))
                <div class="dropdown-divider"></div>
                @foreach (['power.restart' => 'ri-restart-line', 'power.shutdown' => 'ri-shut-down-line', 'user.message' => 'ri-message-2-line', 'wol.send' => 'ri-flashlight-line'] as $mgmtAction => $mgmtIcon)
                    <a class="dropdown-item" href="javascript:void(0);" x-on:click="open = false; Livewire.dispatch('mgmt-row-action', { id: {{ $device->id }}, action: '{{ $mgmtAction }}' })"><i class="{{ $mgmtIcon }} me-1"></i>{{ __('mgmt.action_'.str_replace('.', '_', $mgmtAction)) }}</a>
                @endforeach
            @endif
        </div>
    </div>
@endif
