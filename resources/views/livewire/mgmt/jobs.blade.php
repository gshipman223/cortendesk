{{-- Modified by GIA Consulting: GIA RD remote management, jobs / batches / schedules. --}}
@php
    $stateTone = fn ($s) => match ($s) {
        'succeeded' => 'success', 'reboot_required' => 'info', 'failed', 'rejected', 'timed_out' => 'danger',
        'expired', 'cancelled' => 'secondary', 'queued', 'sent' => 'warning', default => 'primary',
    };
@endphp
<div wire:poll.10s>
    @if ($batchModel)
        @php $counts = $batchModel->stateCounts(); $done = collect($counts)->only(\App\Models\MgmtJob::TERMINAL_STATES)->sum(); $total = max(1, array_sum($counts)); @endphp
        <div class="card">
            <div class="card-header d-flex flex-wrap gap-2 align-items-center">
                <h5 class="card-title mb-0 me-auto">{{ $batchModel->label }} <span class="text-muted fs-13">{{ $batchModel->target }} · {{ $batchModel->issuer_name }} · {{ $batchModel->created_at->diffForHumans() }}</span></h5>
                @if ($batchModel->canary_state)<span class="badge bg-{{ $batchModel->canary_state === 'passed' ? 'success' : ($batchModel->canary_state === 'failed' ? 'danger' : 'warning') }}-subtle text-{{ $batchModel->canary_state === 'passed' ? 'success' : ($batchModel->canary_state === 'failed' ? 'danger' : 'warning') }}">{{ __('mgmt.canary') }}: {{ \App\Services\Mgmt\Labels::canary($batchModel->canary_state) }}</span>@endif
                <a href="{{ route('mgmt.jobs') }}" class="btn btn-sm btn-light">{{ __('mgmt.close') }}</a>
            </div>
            <div class="card-body pb-0">
                <div class="progress mb-2" style="height:10px" role="progressbar" aria-valuenow="{{ round($done / $total * 100) }}" aria-valuemin="0" aria-valuemax="100" aria-label="{{ __('mgmt.batch_progress') }}">
                    <div class="progress-bar bg-success" style="width: {{ round(($counts['succeeded'] ?? 0) / $total * 100) }}%"></div>
                    <div class="progress-bar bg-danger" style="width: {{ round((($counts['failed'] ?? 0) + ($counts['rejected'] ?? 0) + ($counts['timed_out'] ?? 0)) / $total * 100) }}%"></div>
                </div>
                <div class="fs-13 mb-2">@foreach ($counts as $s => $n)<span class="badge bg-{{ $stateTone($s) }}-subtle text-{{ $stateTone($s) }} me-1">{{ \App\Services\Mgmt\Labels::state($s) }}: {{ $n }}</span>@endforeach</div>
            </div>
            <div class="table-responsive"><table class="table table-sm mb-0 fs-13">
                <thead><tr><th>{{ __('mgmt.device') }}</th><th>{{ __('mgmt.state') }}</th><th>{{ __('mgmt.progress') }}</th><th class="text-end">{{ __('mgmt.exit') }}</th><th>{{ __('mgmt.output') }}</th><th>{{ __('mgmt.finished') }}</th></tr></thead>
                <tbody>@foreach ($batchJobs as $j)
                    <tr wire:key="bj{{ $j->id }}">
                        <td><a href="{{ route('devices.show', $j->device_id) }}#manage">{{ $j->device?->alias ?: $j->device?->hostname }}</a> <span class="text-muted">{{ $j->device?->rustdesk_id }}</span>@if ($j->canary)<span class="badge bg-warning-subtle text-warning ms-1">{{ __('mgmt.canary') }}</span>@endif</td>
                        <td><span class="badge bg-{{ $stateTone($j->state) }}-subtle text-{{ $stateTone($j->state) }}">{{ \App\Services\Mgmt\Labels::state($j->state) }}</span> <span class="text-muted">{{ $j->reason }}</span></td>
                        <td style="min-width:120px">@if (($j->progress['total'] ?? 0) > 0)<div class="progress" style="height:6px"><div class="progress-bar" style="width: {{ round(($j->progress['done'] ?? 0) / $j->progress['total'] * 100) }}%"></div></div>@elseif ($j->isTerminal()) — @endif</td>
                        <td class="text-end rd-mono">{{ $j->exit_code }}</td>
                        <td class="rd-mono fs-12 text-truncate" style="max-width:360px" title="{{ \Illuminate\Support\Str::limit((string) $j->output, 500) }}">{{ \Illuminate\Support\Str::limit((string) $j->output, 80) }}</td>
                        <td>{{ $j->finished_at?->diffForHumans() }}</td>
                    </tr>
                @endforeach</tbody></table></div>
        </div>
    @endif

    <div class="row g-3">
        <div class="col-xl-5">
            <div class="card h-100 mb-0">
                <div class="card-header"><h5 class="card-title mb-0">{{ __('mgmt.recent_batches') }}</h5></div>
                <div class="table-responsive"><table class="table table-sm table-hover mb-0 fs-13">
                    <thead><tr><th>{{ __('mgmt.batch') }}</th><th>{{ __('mgmt.target') }}</th><th>{{ __('mgmt.state') }}</th></tr></thead>
                    <tbody>@forelse ($batches as $b)
                        @php $c = $b->stateCounts(); @endphp
                        <tr wire:key="b{{ $b->id }}" style="cursor:pointer" wire:click="$set('batch', '{{ $b->ulid }}')">
                            <td>{{ $b->label }}<div class="text-muted fs-12">{{ $b->issuer_name }} · {{ $b->created_at->diffForHumans() }}</div></td>
                            <td>{{ $b->target }}</td>
                            <td>@foreach ($c as $s => $n)<span class="badge bg-{{ $stateTone($s) }}-subtle text-{{ $stateTone($s) }} me-1">{{ $n }}</span>@endforeach</td>
                        </tr>
                    @empty<tr><td colspan="3" class="text-muted">{{ __('mgmt.no_batches') }}</td></tr>@endforelse</tbody>
                </table></div>
            </div>
        </div>
        <div class="col-xl-7">
            <div class="card h-100 mb-0">
                <div class="card-header d-flex align-items-center"><h5 class="card-title mb-0 me-auto">{{ __('mgmt.schedules') }}</h5>
                    @if ($isAdmin)<button class="btn btn-sm btn-primary" wire:click="openSchedule"><i class="ri-calendar-schedule-line me-1"></i>{{ __('mgmt.new_schedule') }}</button>@endif</div>
                <div class="table-responsive"><table class="table table-sm mb-0 fs-13">
                    <thead><tr><th>{{ __('mgmt.name') }}</th><th>{{ __('mgmt.action') }}</th><th>{{ __('mgmt.when') }}</th><th>{{ __('mgmt.next_run') }}</th><th></th></tr></thead>
                    <tbody>@forelse ($schedules as $s)
                        <tr wire:key="s{{ $s->id }}" class="{{ $s->enabled ? '' : 'opacity-50' }}">
                            <td>{{ $s->name }}</td><td class="rd-mono">{{ $s->action }}</td>
                            <td>{{ \App\Services\Mgmt\Labels::freq($s->frequency) }} {{ $s->time }}@if ($s->frequency === 'weekly') ({{ \Illuminate\Support\Carbon::create()->startOfWeek(0)->addDays((int) $s->weekday)->isoFormat('ddd') }})@endif</td>
                            <td>{{ $s->next_run_at?->copy()->setTimezone($tz)->format('D j M H:i') ?? '—' }}</td>
                            <td class="text-end text-nowrap">@if ($isAdmin)
                                <a href="#" class="rd-iconbtn" wire:click.prevent="toggleSchedule({{ $s->id }})"><i class="{{ $s->enabled ? 'ri-pause-circle-line' : 'ri-play-circle-line' }}"></i></a>
                                <a href="#" class="rd-iconbtn text-danger" wire:click.prevent="deleteSchedule({{ $s->id }})" wire:confirm="{{ __('mgmt.confirm') }}?"><i class="ri-delete-bin-line"></i></a>
                            @endif</td>
                        </tr>
                    @empty<tr><td colspan="5" class="text-muted">{{ __('mgmt.no_schedules') }}</td></tr>@endforelse</tbody>
                </table></div>
            </div>
        </div>
    </div>

    <div class="card mt-3">
        <div class="rd-toolbar">
            <h5 class="mb-0 me-auto">{{ __('mgmt.all_jobs') }}</h5>
            <input type="search" autocomplete="off" data-1p-ignore data-lpignore="true" data-bwignore data-form-type="other" class="form-control" style="max-width:260px" placeholder="{{ \App\Support\SearchHint::placeholder(__('mgmt.search_jobs')) }}" wire:model.live.debounce.300ms="search">
            <select class="form-select rd-toolbar-narrow" wire:model.live="state" aria-label="{{ __('mgmt.state') }}"><option value="">{{ __('mgmt.all') }}</option>@foreach (array_merge(['queued', 'sent'], \App\Models\MgmtJob::PROGRESS_STATES, \App\Models\MgmtJob::TERMINAL_STATES) as $s)<option value="{{ $s }}">{{ \App\Services\Mgmt\Labels::state($s) }}</option>@endforeach</select>
        </div>
        <div class="table-responsive"><table class="table table-sm table-hover mb-0 fs-13">
            <thead><tr><th>{{ __('mgmt.device') }}</th><th>{{ __('mgmt.action') }}</th><th>{{ __('mgmt.state') }}</th><th class="text-end">{{ __('mgmt.exit') }}</th><th>{{ __('mgmt.issuer') }}</th><th>{{ __('mgmt.created') }}</th><th>{{ __('mgmt.job_id') }}</th></tr></thead>
            <tbody>@forelse ($jobs as $j)
                <tr wire:key="fj{{ $j->id }}">
                    <td><a href="{{ route('devices.show', $j->device_id) }}#manage">{{ $j->device?->alias ?: $j->device?->hostname ?: $j->device?->rustdesk_id }}</a></td>
                    <td class="rd-mono">{{ $j->action }}</td>
                    <td><span class="badge bg-{{ $stateTone($j->state) }}-subtle text-{{ $stateTone($j->state) }}">{{ \App\Services\Mgmt\Labels::state($j->state) }}</span> <span class="text-muted">{{ $j->reason }}</span></td>
                    <td class="text-end rd-mono">{{ $j->exit_code }}</td><td>{{ $j->issuer_name }}</td>
                    <td title="{{ $j->created_at }}">{{ $j->created_at->diffForHumans() }}</td><td class="rd-mono fs-12">{{ $j->ulid }}</td>
                </tr>
            @empty<tr><td colspan="7" class="text-muted rd-empty-cell">{{ __('mgmt.no_jobs') }}</td></tr>@endforelse</tbody>
        </table></div>
        <div class="p-2">{{ $jobs->links() }}</div>
    </div>

    @if ($showSchedule)
        <div class="modal fade show d-block" tabindex="-1" role="dialog" aria-modal="true" style="background: rgba(0,0,0,.6);" wire:keydown.escape="$set('showSchedule', false)">
            <div class="modal-dialog modal-lg modal-dialog-centered"><div class="modal-content">
                <form wire:submit="saveSchedule">
                    <div class="modal-header"><h5 class="modal-title">{{ __('mgmt.new_schedule') }}</h5><button type="button" class="btn-close" aria-label="{{ __('mgmt.close') }}" wire:click="$set('showSchedule', false)"></button></div>
                    <div class="modal-body"><div class="row g-2">
                        <div class="col-md-6"><label class="form-label">{{ __('mgmt.name') }}</label><input class="form-control" wire:model="sName">@error('sName')<div class="text-danger fs-12">{{ $message }}</div>@enderror</div>
                        <div class="col-md-6"><label class="form-label">{{ __('mgmt.action') }}</label><select class="form-select" wire:model.live="sAction">@foreach (\App\Livewire\Mgmt\Jobs::SCHEDULABLE as $a)<option value="{{ $a }}">{{ \App\Services\Mgmt\Labels::action($a) }}</option>@endforeach</select>@error('sAction')<div class="text-danger fs-12">{{ $message }}</div>@enderror</div>
                        @if ($sAction === 'script.run')<div class="col-12"><label class="form-label">{{ __('mgmt.script') }}</label><select class="form-select" wire:model="sScript"><option value="0">{{ __('mgmt.choose') }}</option>@foreach ($scripts as $sc)<option value="{{ $sc->id }}">{{ $sc->name }}</option>@endforeach</select>@error('sScript')<div class="text-danger fs-12">{{ $message }}</div>@enderror</div>@endif
                        @if ($sAction === 'power.restart')
                            <div class="col-md-3"><label class="form-label">{{ __('mgmt.delay_seconds') }}</label><input type="number" class="form-control" wire:model="sDelay"></div>
                            <div class="col-md-9"><label class="form-label">{{ __('mgmt.notice_message') }}</label><input class="form-control" maxlength="256" wire:model="sMessage"></div>
                        @endif
                        <div class="col-md-4"><label class="form-label">{{ __('mgmt.target') }}</label><select class="form-select" wire:model.live="sTarget"><option value="group">{{ __('mgmt.scope_group') }}</option><option value="devices">{{ __('mgmt.selected_devices') }}</option></select></div>
                        <div class="col-md-8">
                            @if ($sTarget === 'group')<label class="form-label">&nbsp;</label><select class="form-select" wire:model="sGroup"><option value="0">{{ __('mgmt.choose') }}</option>@foreach ($groups as $g)<option value="{{ $g->id }}">{{ $g->name }}</option>@endforeach</select>
                            @else<label class="form-label">&nbsp;</label><select class="form-select" multiple size="4" wire:model="sDevices">@foreach ($devices as $d)<option value="{{ $d->id }}">{{ $d->alias ?: $d->hostname }} ({{ $d->rustdesk_id }})</option>@endforeach</select>@endif
                        </div>
                        <div class="col-md-3"><label class="form-label">{{ __('mgmt.frequency') }}</label><select class="form-select" wire:model.live="sFrequency"><option value="once">{{ __('mgmt.freq_once') }}</option><option value="daily">{{ __('mgmt.freq_daily') }}</option><option value="weekly">{{ __('mgmt.freq_weekly') }}</option></select></div>
                        @if ($sFrequency === 'once')<div class="col-md-3"><label class="form-label">{{ __('mgmt.date') }}</label><input type="date" class="form-control" wire:model="sDate"></div>@endif
                        @if ($sFrequency === 'weekly')<div class="col-md-3"><label class="form-label">{{ __('mgmt.weekday') }}</label><select class="form-select" wire:model="sWeekday">@foreach (range(0, 6) as $wd)<option value="{{ $wd }}">{{ \Illuminate\Support\Carbon::create()->startOfWeek(0)->addDays($wd)->isoFormat('dddd') }}</option>@endforeach</select></div>@endif
                        <div class="col-md-3"><label class="form-label">{{ __('mgmt.time_local', ['tz' => $tz]) }}</label><input type="time" class="form-control" wire:model="sTime"></div>
                    </div>
                    <div class="form-text mt-2">{{ __('mgmt.schedule_hint') }}</div></div>
                    <div class="modal-footer"><button type="button" class="btn btn-light" wire:click="$set('showSchedule', false)">{{ __('mgmt.cancel') }}</button><button class="btn btn-primary">{{ __('mgmt.save') }}</button></div>
                </form>
            </div></div>
        </div>
    @endif
</div>
