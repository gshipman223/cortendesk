{{-- Modified by GIA Consulting: GIA RD remote management, confirm modal for device-list row and bulk actions. --}}
<div>
    @if ($flash !== '')
        <div class="fs-13 mb-2 {{ $flashOk ? 'text-success' : 'text-danger' }}" role="status">
            <i class="{{ $flashOk ? 'ri-check-line' : 'ri-error-warning-line' }} me-1"></i>{{ $flash }}
            @if ($batch)<a href="{{ route('mgmt.jobs') }}?batch={{ $batch->ulid }}" class="ms-1">{{ __('mgmt.view_progress') }}</a>@endif
        </div>
    @endif
    @if ($action !== null)
        <div class="modal fade show d-block" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="mgmt-fleet-title" style="background: rgba(0,0,0,.6);" wire:keydown.escape="close">
            <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
                <form wire:submit="submit">
                    <div class="modal-header">
                        <h5 id="mgmt-fleet-title" class="modal-title">{{ __('mgmt.action_'.str_replace('.', '_', $action)) }} — {{ trans_choice('mgmt.n_devices', $count) }}</h5>
                        <button type="button" class="btn-close" aria-label="{{ __('mgmt.close') }}" wire:click="close"></button>
                    </div>
                    <div class="modal-body">
                        @if (in_array($action, ['power.restart', 'power.shutdown'], true))
                            <label class="form-label">{{ __('mgmt.delay_seconds') }}</label>
                            <input type="number" min="0" max="3600" class="form-control mb-2" wire:model="delay">
                            <label class="form-label">{{ __('mgmt.notice_message') }}</label>
                            <textarea class="form-control" rows="2" maxlength="256" wire:model="message" placeholder="{{ __('mgmt.notice_placeholder') }}"></textarea>
                            <div class="form-check mt-2"><input type="checkbox" class="form-check-input" id="fleet-force" wire:model="force"><label class="form-check-label" for="fleet-force">{{ __('mgmt.force') }}</label></div>
                            <div class="alert alert-warning mt-3 mb-0 py-2 fs-13">{{ __('mgmt.power_warning') }}</div>
                        @elseif ($action === 'user.message')
                            <label class="form-label">{{ __('mgmt.msg_title') }}</label>
                            <input class="form-control mb-2" maxlength="64" wire:model="title">
                            <label class="form-label">{{ __('mgmt.message') }}</label>
                            <textarea class="form-control" rows="4" maxlength="1024" wire:model="message" required></textarea>
                        @elseif ($action === 'wol.send')
                            <p class="mb-0">{{ __('mgmt.wol_bulk_explain') }}</p>
                        @elseif ($action === 'session.lock')
                            <p class="mb-0">{{ __('mgmt.lock_confirm') }}</p>
                        @elseif ($action === 'status.refresh')
                            <p class="mb-0">{{ __('mgmt.refresh_explain') }}</p>
                        @elseif ($action === 'script.run')
                            <label class="form-label">{{ __('mgmt.script') }}</label>
                            <select class="form-select" wire:model="scriptId"><option value="0">{{ __('mgmt.choose') }}</option>@foreach ($scripts as $s)<option value="{{ $s->id }}">{{ $s->name }} ({{ $s->interpreter }})</option>@endforeach</select>
                        @elseif ($action === 'software.install')
                            <label class="form-label">{{ __('mgmt.package') }}</label>
                            <select class="form-select mb-2" wire:model="packageId"><option value="0">{{ __('mgmt.choose') }}</option>@foreach ($packages as $p)<option value="{{ $p->id }}">{{ $p->label() }} — {{ $p->platform }}/{{ $p->arch }} {{ $p->kind }}</option>@endforeach</select>
                            <div class="form-text mb-2">{{ __('mgmt.platform_mismatch_hint') }}</div>
                        @endif
                        @if ($count > 1 && in_array($action, ['script.run', 'software.install'], true))
                            <label class="form-label mt-2">{{ __('mgmt.canary') }}</label>
                            <input type="number" min="0" max="{{ $count - 1 }}" class="form-control" wire:model="canary">
                            <div class="form-text">{{ __('mgmt.canary_hint') }}</div>
                        @endif
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" wire:click="close">{{ __('mgmt.cancel') }}</button>
                        <button type="submit" class="btn {{ $action === 'power.shutdown' ? 'btn-danger' : 'btn-primary' }}">{{ __('mgmt.confirm') }}</button>
                    </div>
                </form>
            </div></div>
        </div>
    @endif
    @include('livewire.mgmt.partials.step-up-modal')
</div>
