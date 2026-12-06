{{-- Modified by GIA Consulting: GIA RD remote management, alert rules and history. --}}
<div wire:poll.30s>
    @if ($mailOff)
        <div class="alert alert-warning d-flex align-items-start gap-2" role="alert">
            <i class="ri-mail-close-line fs-18"></i>
            <div><div class="fw-semibold">{{ __('mgmt.mail_off_title') }}</div>{{ __('mgmt.mail_off_body') }}
                @if (auth()->user()?->is_admin)<a href="{{ route('settings') }}?tab=email" class="alert-link">{{ __('mgmt.mail_off_link') }}</a>@endif</div>
        </div>
    @endif
    @if ($flash !== '')<div class="fs-13 mb-2 {{ $flashOk ? 'text-success' : 'text-danger' }}" role="status"><i class="{{ $flashOk ? 'ri-mail-send-line' : 'ri-error-warning-line' }} me-1"></i>{{ $flash }}</div>@endif
    <div class="card">
        <div class="rd-toolbar">
            <div class="me-auto"><h5 class="mb-0">{{ __('mgmt.alert_rules') }}</h5><span class="fs-13 text-muted">{{ __('mgmt.alert_rules_hint', ['tz' => config('mgmt.alerts.timezone')]) }}</span></div>
            @if ($isAdmin)<button class="btn btn-primary" wire:click="create"><i class="ri-add-line me-1"></i>{{ __('mgmt.new_rule') }}</button>@endif
        </div>
        <div class="table-responsive"><table class="table table-hover table-centered mb-0">
            <thead><tr><th>{{ __('mgmt.name') }}</th><th>{{ __('mgmt.alert') }}</th><th>{{ __('mgmt.scope') }}</th><th>{{ __('mgmt.conditions') }}</th><th>{{ __('mgmt.recipients') }}</th><th>{{ __('mgmt.delivery') }}</th><th></th></tr></thead>
            <tbody>
            @forelse ($rules as $r)
                <tr wire:key="r{{ $r->id }}" class="{{ $r->enabled ? '' : 'opacity-50' }}">
                    <td class="fw-semibold">{{ $r->name }}</td>
                    <td>{{ \App\Services\Mgmt\AlertService::typeLabel($r->type) }}</td>
                    <td>{{ match ($r->scope) { 'group' => __('mgmt.scope_group').': '.($r->group?->name ?? '?'), 'device' => __('mgmt.scope_device').': '.($r->device?->alias ?: $r->device?->hostname ?: '?'), default => __('mgmt.scope_global') } }}</td>
                    <td class="fs-13">{{ collect($r->params ?? [])->map(fn ($v, $k) => $k.': '.(is_array($v) ? implode(', ', $v) : $v))->implode(' · ') ?: '—' }}</td>
                    <td class="fs-13">{{ $r->recipients ?: __('mgmt.all_admins') }}</td>
                    <td class="fs-12">
                        @if ($r->digest)<span class="badge bg-info-subtle text-info">{{ __('mgmt.daily_digest') }}</span>@else<span class="badge bg-primary-subtle text-primary">{{ __('mgmt.immediate') }}</span>@endif
                        @if ($r->notify_recovery)<span class="badge bg-success-subtle text-success">{{ __('mgmt.recovery') }}</span>@endif
                        @if ($r->quiet_start)<div class="text-muted">{{ __('mgmt.quiet') }} {{ $r->quiet_start }}–{{ $r->quiet_end }}</div>@endif
                    </td>
                    <td class="text-end text-nowrap">@if ($isAdmin)
                        <a href="#" class="rd-iconbtn" wire:click.prevent="testMail({{ $r->id }})" title="{{ __('mgmt.send_test') }}"><i class="ri-mail-send-line"></i></a>
                        <a href="#" class="rd-iconbtn" wire:click.prevent="toggle({{ $r->id }})" title="{{ $r->enabled ? __('mgmt.disable') : __('mgmt.enable') }}"><i class="{{ $r->enabled ? 'ri-pause-circle-line' : 'ri-play-circle-line' }}"></i></a>
                        <a href="#" class="rd-iconbtn" wire:click.prevent="edit({{ $r->id }})" title="{{ __('mgmt.edit') }}"><i class="ri-pencil-line"></i></a>
                        <a href="#" class="rd-iconbtn text-danger" wire:click.prevent="delete({{ $r->id }})" wire:confirm="{{ __('mgmt.delete_rule_confirm') }}" title="{{ __('mgmt.delete') }}"><i class="ri-delete-bin-line"></i></a>
                    @endif</td>
                </tr>
            @empty
                <tr><td colspan="7" class="text-muted rd-empty-cell">{{ __('mgmt.no_rules') }}</td></tr>
            @endforelse
            </tbody></table></div>
    </div>

    <div class="card">
        <div class="rd-toolbar">
            <h5 class="mb-0 me-auto">{{ __('mgmt.alert_history') }}</h5>
            <select class="form-select w-auto" wire:model.live="filter" aria-label="{{ __('mgmt.filter') }}"><option value="open">{{ __('mgmt.open_only') }}</option><option value="all">{{ __('mgmt.all') }}</option></select>
        </div>
        <div class="table-responsive"><table class="table table-hover table-centered mb-0 fs-13">
            <thead><tr><th>{{ __('mgmt.opened') }}</th><th>{{ __('mgmt.device') }}</th><th>{{ __('mgmt.alert') }}</th><th>{{ __('mgmt.message') }}</th><th>{{ __('mgmt.state') }}</th><th>{{ __('mgmt.email') }}</th><th></th></tr></thead>
            <tbody>
            @forelse ($events as $e)
                <tr wire:key="e{{ $e->id }}">
                    <td class="text-nowrap" title="{{ $svc->local($e->opened_at) }}">{{ $e->opened_at->diffForHumans() }}</td>
                    <td>@if ($e->device)<a href="{{ route('devices.show', $e->device->id) }}#manage">{{ $e->device->alias ?: $e->device->hostname ?: $e->device->rustdesk_id }}</a>@endif</td>
                    <td>{{ \App\Services\Mgmt\AlertService::typeLabel($e->type) }}<div class="fs-12 text-muted">{{ $e->rule?->name }}</div></td>
                    <td>{{ $e->message }}</td>
                    <td>
                        @if ($e->state === 'open')<span class="badge bg-danger-subtle text-danger">{{ __('mgmt.open') }}</span>@else<span class="badge bg-success-subtle text-success">{{ in_array($e->type, \App\Services\Mgmt\AlertService::ONE_SHOT, true) ? __('mgmt.notice') : __('mgmt.resolved') }}</span>@endif
                        @if ($e->acknowledged_at)<span class="badge bg-secondary-subtle text-secondary" title="{{ $e->acknowledged_at }}">{{ __('mgmt.acked') }}</span>@endif
                        @if ($e->snoozed_until?->isFuture())<span class="badge bg-warning-subtle text-warning">{{ __('mgmt.snoozed_until', ['t' => $svc->local($e->snoozed_until)]) }}</span>@endif
                    </td>
                    <td class="fs-12">{{ $e->notified_at ? __('mgmt.sent').' '.$e->notified_at->diffForHumans() : ($e->notify_pending ? __('mgmt.deferred_quiet') : ($e->digest_sent_at ? __('mgmt.in_digest') : ($e->rule?->digest ? __('mgmt.next_digest') : ($mailOff ? __('mgmt.not_sent_mail_off') : '—')))) }}</td>
                    <td class="text-end text-nowrap">@if ($canAct && $e->state === 'open')
                        @unless ($e->acknowledged_at)<button class="btn btn-sm btn-outline-light" wire:click="acknowledge({{ $e->id }})">{{ __('mgmt.ack') }}</button>@endunless
                        <button class="btn btn-sm btn-outline-light" wire:click="snooze({{ $e->id }}, 60)">{{ __('mgmt.snooze_1h') }}</button>
                        <button class="btn btn-sm btn-outline-light" wire:click="snooze({{ $e->id }}, 1440)">{{ __('mgmt.snooze_24h') }}</button>
                    @endif</td>
                </tr>
            @empty
                <tr><td colspan="7" class="text-muted rd-empty-cell">{{ __('mgmt.no_events') }}</td></tr>
            @endforelse
            </tbody></table></div>
        <div class="p-2">{{ $events->links() }}</div>
    </div>

    @if ($showForm)
        <div class="modal fade show d-block" tabindex="-1" role="dialog" aria-modal="true" style="background: rgba(0,0,0,.6);" wire:keydown.escape="$set('showForm', false)">
            <div class="modal-dialog modal-lg modal-dialog-centered"><div class="modal-content">
                <form wire:submit="save">
                    <div class="modal-header"><h5 class="modal-title">{{ $editing ? __('mgmt.edit_rule') : __('mgmt.new_rule') }}</h5><button type="button" class="btn-close" aria-label="{{ __('mgmt.close') }}" wire:click="$set('showForm', false)"></button></div>
                    <div class="modal-body"><div class="row g-2">
                        <div class="col-md-6"><label class="form-label">{{ __('mgmt.name') }}</label><input class="form-control" wire:model="name">@error('name')<div class="text-danger fs-12">{{ $message }}</div>@enderror</div>
                        <div class="col-md-6"><label class="form-label">{{ __('mgmt.alert') }}</label><select class="form-select" wire:model.live="type">@foreach (\App\Models\MgmtAlertRule::TYPES as $t)<option value="{{ $t }}">{{ \App\Services\Mgmt\AlertService::typeLabel($t) }}</option>@endforeach</select></div>
                        <div class="col-md-4"><label class="form-label">{{ __('mgmt.scope') }}</label><select class="form-select" wire:model.live="scope"><option value="global">{{ __('mgmt.scope_global') }}</option><option value="group">{{ __('mgmt.scope_group') }}</option><option value="device">{{ __('mgmt.scope_device') }}</option></select></div>
                        <div class="col-md-8">
                            @if ($scope === 'group')<label class="form-label">{{ __('mgmt.scope_group') }}</label><select class="form-select" wire:model="groupId"><option value="0">{{ __('mgmt.choose') }}</option>@foreach ($groups as $g)<option value="{{ $g->id }}">{{ $g->name }}</option>@endforeach</select>@endif
                            @if ($scope === 'device')<label class="form-label">{{ __('mgmt.scope_device') }}</label><select class="form-select" wire:model="deviceId"><option value="0">{{ __('mgmt.choose') }}</option>@foreach ($devices as $d)<option value="{{ $d->id }}">{{ $d->alias ?: $d->hostname }} ({{ $d->rustdesk_id }})</option>@endforeach</select>@endif
                        </div>
                        @if (in_array($type, ['offline', 'cpu_high', 'mem_high'], true))
                            <div class="col-md-4"><label class="form-label">{{ $type === 'offline' ? __('mgmt.offline_minutes') : __('mgmt.sustained_minutes') }}</label><input type="number" min="1" class="form-control" wire:model="minutes"></div>
                        @endif
                        @if (in_array($type, ['disk_low', 'cpu_high', 'mem_high'], true))
                            <div class="col-md-4"><label class="form-label">{{ $type === 'disk_low' ? __('mgmt.free_below_pct') : __('mgmt.at_or_above_pct') }}</label><input type="number" min="0" max="100" step="0.5" class="form-control" wire:model="threshold"></div>
                        @endif
                        @if ($type === 'service_stopped')
                            <div class="col-12"><label class="form-label">{{ __('mgmt.watched_services') }}</label><input class="form-control rd-mono" wire:model="services" placeholder="Spooler, VeeamEndpointBackupSvc"><div class="form-text">{{ __('mgmt.watched_services_hint') }}</div></div>
                        @endif
                        @if ($type === 'event_log_match')
                            <div class="col-md-6"><label class="form-label">{{ __('mgmt.match_text') }}</label><input class="form-control" wire:model="match"></div>
                            <div class="col-md-3"><label class="form-label">{{ __('mgmt.log_source') }}</label><select class="form-select" wire:model="logSource"><option value="">{{ __('mgmt.auto') }}</option>@foreach (['system', 'application', 'security', 'journal', 'unified'] as $s)<option>{{ $s }}</option>@endforeach</select></div>
                            <div class="col-md-3"><label class="form-label">{{ __('mgmt.log_level') }}</label><select class="form-select" wire:model="logLevel"><option value="">{{ __('mgmt.any') }}</option>@foreach (['critical', 'error', 'warning', 'info'] as $s)<option>{{ $s }}</option>@endforeach</select></div>
                        @endif
                        <div class="col-12"><label class="form-label">{{ __('mgmt.recipients') }}</label><input class="form-control" wire:model="recipients" placeholder="support@giaconsulting.com.au">@error('recipients')<div class="text-danger fs-12">{{ $message }}</div>@enderror<div class="form-text">{{ __('mgmt.recipients_hint') }}</div></div>
                        <div class="col-md-3"><label class="form-label">{{ __('mgmt.quiet_from') }}</label><input type="time" class="form-control" wire:model="quietStart"></div>
                        <div class="col-md-3"><label class="form-label">{{ __('mgmt.quiet_to') }}</label><input type="time" class="form-control" wire:model="quietEnd"></div>
                        <div class="col-md-6 d-flex flex-column justify-content-end">
                            <div class="form-check"><input type="checkbox" class="form-check-input" id="ar-en" wire:model="enabled"><label class="form-check-label" for="ar-en">{{ __('mgmt.enabled') }}</label></div>
                            <div class="form-check"><input type="checkbox" class="form-check-input" id="ar-rec" wire:model="notifyRecovery"><label class="form-check-label" for="ar-rec">{{ __('mgmt.notify_recovery') }}</label></div>
                            <div class="form-check"><input type="checkbox" class="form-check-input" id="ar-dig" wire:model="digest"><label class="form-check-label" for="ar-dig">{{ __('mgmt.digest_only', ['time' => config('mgmt.alerts.digest_time')]) }}</label></div>
                        </div>
                    </div></div>
                    <div class="modal-footer"><button type="button" class="btn btn-light" wire:click="$set('showForm', false)">{{ __('mgmt.cancel') }}</button><button class="btn btn-primary">{{ __('mgmt.save') }}</button></div>
                </form>
            </div></div>
        </div>
    @endif
</div>
