{{-- Modified by GIA Consulting: GIA RD remote management settings. --}}
<div>
    @if ($flash !== '')<div class="fs-13 mb-2 text-success" role="status"><i class="ri-check-line me-1"></i>{{ $flash }}</div>@endif
    <div class="row g-3">
        <div class="col-lg-6"><div class="card h-100 mb-0"><div class="card-body">
            <h5>{{ __('mgmt.kill_switch') }}</h5>
            <p class="fs-13 text-muted">{{ __('mgmt.kill_switch_hint') }}</p>
            @unless ($configEnabled)<div class="alert alert-warning py-2 fs-13">{{ __('mgmt.config_disabled') }}</div>@endunless
            <button class="btn {{ $paused ? 'btn-success' : 'btn-danger' }}" wire:click="togglePauseAll" wire:confirm="{{ $paused ? __('mgmt.resume_all_confirm') : __('mgmt.pause_all_confirm') }}">
                <i class="{{ $paused ? 'ri-play-line' : 'ri-pause-line' }} me-1"></i>{{ $paused ? __('mgmt.resume_all') : __('mgmt.pause_all') }}</button>
            <span class="ms-2 fs-13 {{ $paused ? 'text-danger' : 'text-success' }}">{{ $paused ? __('mgmt.status_paused') : __('mgmt.status_active') }}</span>
            <hr>
            <div class="form-check form-switch">
                <input class="form-check-input" type="checkbox" id="apprise-fwd" @checked($apprise) wire:click="toggleApprise">
                <label class="form-check-label" for="apprise-fwd">{{ __('mgmt.apprise_forward') }}</label>
            </div>
            <div class="form-text">{{ __('mgmt.apprise_forward_hint') }}</div>
        </div></div></div>
        <div class="col-lg-6"><div class="card h-100 mb-0"><div class="card-body">
            <h5>{{ __('mgmt.signing_key') }}</h5>
            @if ($keyOk)
                <div class="fs-13">{{ __('mgmt.key_ok') }} <span class="rd-mono">{{ $keyPath }}</span></div>
                <label class="form-label mt-2 mb-0 fs-13">{{ __('mgmt.pubkey_for_build') }} (GIA_MGMT_PUBKEY)</label>
                <input class="form-control rd-mono fs-13" readonly value="{{ $pubkey }}" onclick="this.select()">
                <div class="fs-13 mt-1">kid: <span class="rd-mono">{{ $kid }}</span></div>
            @else
                <div class="alert alert-danger py-2 fs-13 mb-0">{{ __('mgmt.key_missing', ['path' => $keyPath]) }}<br><code>php artisan mgmt:keygen</code></div>
            @endif
        </div></div></div>
    </div>

    <div class="card mt-3">
        <div class="card-header"><h5 class="card-title mb-0">{{ __('mgmt.permissions') }}</h5><p class="fs-13 text-muted mb-0">{{ __('mgmt.permissions_hint') }}</p></div>
        <div class="table-responsive"><table class="table table-sm mb-0">
            <thead><tr><th>{{ __('mgmt.role') }}</th>@foreach (\App\Services\Mgmt\Access::RESOURCES as $r)<th>{{ \App\Services\Mgmt\Labels::resource($r) }}</th>@endforeach</tr></thead>
            <tbody>
                <tr class="text-muted"><td>{{ __('mgmt.super_admin') }}</td>@foreach (\App\Services\Mgmt\Access::RESOURCES as $r)<td>{{ __('mgmt.level_admin') }}</td>@endforeach</tr>
                <tr class="text-muted"><td>{{ __('mgmt.no_role') }}</td>@foreach (\App\Services\Mgmt\Access::RESOURCES as $r)<td>{{ __('mgmt.level_none') }}</td>@endforeach</tr>
                @foreach ($roles as $role)
                    <tr wire:key="role{{ $role->id }}"><td>{{ $role->name }}</td>
                        @foreach (\App\Services\Mgmt\Access::RESOURCES as $r)
                            <td><select class="form-select form-select-sm" wire:model="matrix.{{ $role->id }}.{{ $r }}" @disabled(! $superAdmin) aria-label="{{ $role->name }} {{ $r }}">
                                @foreach (\App\Services\Mgmt\Access::LEVELS as $l)<option value="{{ $l }}">{{ \App\Services\Mgmt\Labels::level($l) }}</option>@endforeach</select></td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table></div>
        @if ($superAdmin)<div class="card-body pt-2"><button class="btn btn-primary btn-sm" wire:click="saveMatrix">{{ __('mgmt.save') }}</button></div>@endif
        <div class="card-body pt-0"><details class="fs-13"><summary>{{ __('mgmt.what_levels_mean') }}</summary>@include('mgmt.partials.permission-table')</details></div>
    </div>

    <div class="card mt-3">
        <div class="card-header"><h5 class="card-title mb-0">{{ __('mgmt.enrolled_devices') }}</h5></div>
        <div class="table-responsive"><table class="table table-sm mb-0 fs-13">
            <thead><tr><th>{{ __('mgmt.device') }}</th><th>{{ __('mgmt.agent') }}</th><th>{{ __('mgmt.enrolled') }}</th><th>{{ __('mgmt.last_used') }}</th><th></th></tr></thead>
            <tbody>@forelse ($tokens as $t)
                <tr wire:key="tk{{ $t->id }}"><td><a href="{{ route('devices.show', $t->device_id) }}#manage">{{ $t->device->alias ?: $t->device->hostname }}</a> <span class="text-muted">{{ $t->device->rustdesk_id }}</span></td>
                    <td>{{ $t->agent_version }} · {{ $t->os }}/{{ $t->arch }}</td><td>{{ $t->created_at->diffForHumans() }} <span class="text-muted">{{ $t->enrolled_ip }}</span></td>
                    <td>{{ $t->last_used_at?->diffForHumans() ?? '—' }}</td>
                    <td class="text-end"><button class="btn btn-sm btn-outline-danger" wire:click="revoke({{ $t->id }})" wire:confirm="{{ __('mgmt.reset_explain') }}">{{ __('mgmt.reset_token') }}</button></td></tr>
            @empty<tr><td colspan="5" class="text-muted">{{ __('mgmt.no_enrolled') }}</td></tr>@endforelse</tbody>
        </table></div>
    </div>
</div>
