{{-- Modified by GIA Consulting: bulk "Manage" menu on the device-list selection bar (GIA RD remote management). --}}
@if (\App\Services\Mgmt\Access::allows(auth()->user(), 'manage', 'operator') && ! empty($selected))
    @php $mgmtUser = auth()->user(); @endphp
    <div class="dropdown d-inline-block rd-mgmt-bulk" x-data="{ open: false }" x-on:click.outside="open = false">
        <button type="button" class="btn btn-sm btn-light" x-on:click="open = !open" aria-haspopup="true" x-bind:aria-expanded="open"><i class="ri-tools-line me-1"></i>{{ __('mgmt.manage') }} <i class="ri-arrow-down-s-line"></i></button>
        <div class="dropdown-menu" x-bind:class="{ 'show': open }">
            @foreach (['power.restart' => 'ri-restart-line', 'power.shutdown' => 'ri-shut-down-line', 'session.lock' => 'ri-lock-line', 'user.message' => 'ri-message-2-line', 'wol.send' => 'ri-flashlight-line', 'status.refresh' => 'ri-refresh-line', 'script.run' => 'ri-code-s-slash-line', 'software.install' => 'ri-download-2-line'] as $mgmtAction => $mgmtIcon)
                @if (\App\Services\Mgmt\Access::canRun($mgmtUser, $mgmtAction))
                    <a class="dropdown-item" href="javascript:void(0);" x-on:click="open = false; Livewire.dispatch('mgmt-bulk-action', { ids: @js(array_values(array_map('intval', $selected))), action: '{{ $mgmtAction }}' })"><i class="{{ $mgmtIcon }} me-1"></i>{{ __('mgmt.action_'.str_replace('.', '_', $mgmtAction)) }}</a>
                @endif
            @endforeach
        </div>
    </div>
@endif
