{{-- Modified by GIA Consulting: GIA RD remote management, device "Manage" tab. --}}
@php
    $online = $device->isOnline();
    $fmtBytes = fn ($b) => $b >= 1099511627776 ? round($b / 1099511627776, 1).' TB' : ($b >= 1073741824 ? round($b / 1073741824, 1).' GB'
        : ($b >= 1048576 ? round($b / 1048576).' MB' : ($b >= 1024 ? round($b / 1024).' KB' : (int) $b.' B')));
    $fmtUptime = function ($s) { $s = (int) $s; $d = intdiv($s, 86400); $h = intdiv($s % 86400, 3600); $m = intdiv($s % 3600, 60); return ($d ? $d.'d ' : '').$h.'h '.$m.'m'; };
    $stateTone = fn ($s) => match ($s) {
        'succeeded' => 'success', 'reboot_required' => 'info', 'failed', 'rejected', 'timed_out' => 'danger',
        'expired', 'cancelled' => 'secondary', 'queued', 'sent' => 'warning', default => 'primary',
    };
    $panels = [
        'status' => ['ri-dashboard-3-line', __('mgmt.panel_status')],
        'processes' => ['ri-cpu-line', __('mgmt.panel_processes')],
        'services' => ['ri-settings-5-line', __('mgmt.panel_services')],
        'logs' => ['ri-file-list-3-line', __('mgmt.panel_logs')],
        'software' => ['ri-apps-2-line', __('mgmt.panel_software')],
        'network' => ['ri-router-line', __('mgmt.panel_network')],
        'scripts' => ['ri-code-s-slash-line', __('mgmt.panel_scripts')],
        'files' => ['ri-folder-transfer-line', __('mgmt.panel_files')],
        'accounts' => ['ri-group-line', __('mgmt.panel_accounts')],
        'history' => ['ri-history-line', __('mgmt.panel_history')],
    ];
@endphp
<div @if ($panel !== 'accounts') wire:poll.10s.visible @endif class="rd-mgmt">
    {{-- Banners: why actions may not work --}}
    @unless ($enabled)
        <div class="alert alert-warning py-2"><i class="ri-pause-circle-line me-1"></i>{{ __('mgmt.banner_paused_all') }}</div>
    @endunless
    @unless ($signer)
        <div class="alert alert-danger py-2"><i class="ri-key-2-line me-1"></i>{{ __('mgmt.banner_no_key') }}</div>
    @endunless
    @if (! $token)
        <div class="alert alert-info py-2"><i class="ri-shield-keyhole-line me-1"></i>{{ __('mgmt.banner_not_enrolled') }}</div>
    @elseif ($pause['pending'] !== null)
        <div class="alert alert-info py-2"><i class="ri-loader-4-line me-1"></i>{{ $pause['pending'] ? __('mgmt.banner_pause_pending') : __('mgmt.banner_resume_pending') }}</div>
    @elseif ($pause['paused'] && $pause['source'] === 'console')
        <div class="alert alert-warning py-2"><i class="ri-pause-line me-1"></i>{{ __('mgmt.banner_agent_paused_console', ['who' => $pause['by'] ?? 'console', 'when' => $pause['at']?->diffForHumans() ?? '']) }}@if ($pause['local']) {{ __('mgmt.banner_also_local') }}@endif</div>
    @elseif ($pause['paused'])
        <div class="alert alert-warning py-2"><i class="ri-pause-line me-1"></i>{{ __('mgmt.banner_agent_paused') }}</div>
    @endif

    @if ($flash !== '')
        <div class="fs-13 mb-2 {{ $flashOk ? 'text-success' : 'text-danger' }}" role="status">
            <i class="{{ $flashOk ? 'ri-check-line' : 'ri-error-warning-line' }} me-1"></i>{{ $flash }}</div>
    @endif

    {{-- Action bar --}}
    <div class="card">
        <div class="card-body d-flex flex-wrap gap-2 align-items-center">
            @if ($can['operate'])
                <button type="button" class="btn btn-sm btn-outline-light" wire:click="openModal('power.restart')"><i class="ri-restart-line me-1"></i>{{ __('mgmt.restart') }}</button>
                <button type="button" class="btn btn-sm btn-outline-light" wire:click="openModal('power.shutdown')"><i class="ri-shut-down-line me-1"></i>{{ __('mgmt.shutdown') }}</button>
                <button type="button" class="btn btn-sm btn-outline-light" wire:click="quick('session.lock')" wire:confirm="{{ __('mgmt.lock_confirm') }}"><i class="ri-lock-line me-1"></i>{{ __('mgmt.lock') }}</button>
                <button type="button" class="btn btn-sm btn-outline-light" wire:click="openModal('session.logoff')"><i class="ri-logout-box-r-line me-1"></i>{{ __('mgmt.logoff') }}</button>
                <button type="button" class="btn btn-sm btn-outline-light" wire:click="openModal('user.message')"><i class="ri-message-2-line me-1"></i>{{ __('mgmt.message_user') }}</button>
                <button type="button" class="btn btn-sm btn-outline-light" wire:click="openModal('wol.send')" @if ($online) title="{{ __('mgmt.wol_online_hint') }}" @endif><i class="ri-flashlight-line me-1"></i>{{ __('mgmt.wol') }}</button>
                <button type="button" class="btn btn-sm btn-outline-light" wire:click="quick('status.refresh')"><i class="ri-refresh-line me-1"></i>{{ __('mgmt.refresh_status') }}</button>
            @endif
            <span class="vr mx-1 d-none d-md-inline-block"></span>
            @if ($device->canBeControlled())
                @if ($webclient)
                    @unless (in_array($device->platform(), ['android', 'ios'], true))
                        <a href="{{ route('webclient') }}?id={{ $device->rustdesk_id }}&amp;mode=terminal" target="cortendesk-terminal" rel="noopener" class="btn btn-sm btn-outline-light"><i class="ri-terminal-box-line me-1"></i>{{ __('mgmt.terminal') }}</a>
                    @endunless
                    <a href="{{ route('webclient') }}?id={{ $device->rustdesk_id }}" target="cortendesk-webclient" rel="noopener" class="btn btn-sm btn-outline-light" title="{{ __('mgmt.files_hint') }}"><i class="ri-folder-open-line me-1"></i>{{ __('mgmt.files') }}</a>
                    <a href="{{ route('webclient') }}?id={{ $device->rustdesk_id }}" target="cortendesk-webclient" rel="noopener" class="btn btn-sm btn-primary"><i class="ri-remote-control-line me-1"></i>{{ __('mgmt.remote_control') }}</a>
                @else
                    <a href="{{ \App\Support\ClientLink::to($device->rustdesk_id) }}" class="btn btn-sm btn-primary"><i class="ri-remote-control-line me-1"></i>{{ __('mgmt.remote_control') }}</a>
                @endif
            @endif
            @if ($can['admin'])
                <div class="ms-auto d-flex gap-2">
                    @if ($token)
                        <button type="button" class="btn btn-sm btn-outline-light" wire:click="openModal('pause')" @disabled($pause['pending'] !== null)>
                            @if ($pause['pending'] !== null)<i class="ri-loader-4-line me-1"></i>{{ $pause['pending'] ? __('mgmt.pausing') : __('mgmt.resuming') }}
                            @else<i class="{{ $pause['paused'] ? 'ri-play-line' : 'ri-pause-line' }} me-1"></i>{{ $pause['paused'] ? __('mgmt.resume_mgmt') : __('mgmt.pause_mgmt') }}@endif</button>
                    @endif
                    <button type="button" class="btn btn-sm btn-outline-danger" wire:click="openModal('reset')"><i class="ri-key-line me-1"></i>{{ __('mgmt.reset_token') }}</button>
                </div>
            @endif
        </div>
    </div>

    {{-- Sub-panels --}}
    <ul class="nav nav-pills rd-mgmt-pills mb-3 flex-wrap gap-1">
        @foreach ($panels as $key => [$icon, $label])
            @if ($key === 'accounts' && empty($superAdmin))
                @continue
            @endif
            <li class="nav-item">
                @if ($key === 'accounts' && $device->platform() !== 'windows')
                    <a href="#" wire:click.prevent="setPanel('accounts')" class="nav-link py-1 px-2 fs-13 {{ $panel === $key ? 'active' : '' }}" title="{{ __('mgmt.la_windows_only') }}"><i class="{{ $icon }} me-1"></i>{{ $label }}</a>
                @else
                    <a href="#" wire:click.prevent="setPanel('{{ $key }}')" class="nav-link py-1 px-2 fs-13 {{ $panel === $key ? 'active' : '' }}"><i class="{{ $icon }} me-1"></i>{{ $label }}</a>
                @endif
            </li>
        @endforeach
    </ul>

    {{-- ============================ STATUS ============================ --}}
    @if ($panel === 'status')
        @php
            $disks = collect($t?->data['disks'] ?? []);
            $users = collect($t?->data['users'] ?? []);
            $nics = collect($t?->data['nics'] ?? []);
        @endphp
        <div class="row g-3 mb-3 rd-mgmt-tiles">
            <div class="col-6 col-md-4 col-xl-3"><div class="card h-100 mb-0"><div class="card-body">
                <div class="text-muted fs-12 text-uppercase">{{ __('mgmt.tile_online') }}</div>
                <div class="fs-18 fw-semibold {{ $online ? 'text-success' : 'text-secondary' }}">{{ $online ? __('mgmt.online') : __('mgmt.offline') }}</div>
                <div class="fs-12 text-muted">{{ $device->last_online_at?->diffForHumans() ?? __('mgmt.never') }}</div>
            </div></div></div>
            <div class="col-6 col-md-4 col-xl-3"><div class="card h-100 mb-0"><div class="card-body">
                <div class="text-muted fs-12 text-uppercase">{{ __('mgmt.tile_cpu') }}</div>
                <div class="fs-18 fw-semibold">{{ $t?->cpu_pct !== null ? round($t->cpu_pct).'%' : '—' }}</div>
                <div class="fs-12 text-muted">{{ $t?->cpu_count ? trans_choice('mgmt.cores', $t->cpu_count) : '' }}</div>
            </div></div></div>
            <div class="col-6 col-md-4 col-xl-3"><div class="card h-100 mb-0"><div class="card-body">
                <div class="text-muted fs-12 text-uppercase">{{ __('mgmt.tile_ram') }}</div>
                <div class="fs-18 fw-semibold">{{ $t?->memPct() !== null ? round($t->memPct()).'%' : '—' }}</div>
                <div class="fs-12 text-muted">@if ($t?->mem_total) {{ $fmtBytes($t->mem_used) }} / {{ $fmtBytes($t->mem_total) }} @endif</div>
            </div></div></div>
            <div class="col-6 col-md-4 col-xl-3"><div class="card h-100 mb-0"><div class="card-body">
                <div class="text-muted fs-12 text-uppercase">{{ __('mgmt.tile_uptime') }}</div>
                <div class="fs-18 fw-semibold">{{ $t?->uptime ? $fmtUptime($t->uptime) : '—' }}</div>
                <div class="fs-12 text-muted">@if ($t?->pending_reboot)<span class="text-warning">{{ __('mgmt.reboot_pending') }}</span>@endif</div>
            </div></div></div>
            <div class="col-12 col-md-8 col-xl-6"><div class="card h-100 mb-0"><div class="card-body">
                <div class="text-muted fs-12 text-uppercase mb-1">{{ __('mgmt.tile_disks') }}</div>
                @forelse ($disks as $d)
                    @php $usedPct = $d['total'] > 0 ? round(100 - $d['free'] / $d['total'] * 100) : 0; @endphp
                    <div class="d-flex align-items-center gap-2 fs-13 mb-1">
                        <span class="rd-mono text-truncate" style="width:90px" title="{{ $d['mount'] }}">{{ $d['mount'] }}</span>
                        <div class="progress flex-grow-1" style="height:8px" role="progressbar" aria-valuenow="{{ $usedPct }}" aria-valuemin="0" aria-valuemax="100" aria-label="{{ $d['mount'] }}">
                            <div class="progress-bar {{ $usedPct >= 90 ? 'bg-danger' : ($usedPct >= 75 ? 'bg-warning' : 'bg-success') }}" style="width: {{ $usedPct }}%"></div>
                        </div>
                        <span class="text-muted text-nowrap">{{ $fmtBytes($d['free']) }} {{ __('mgmt.free') }} / {{ $fmtBytes($d['total']) }}</span>
                    </div>
                @empty
                    <span class="text-muted">—</span>
                @endforelse
            </div></div></div>
            <div class="col-12 col-md-4 col-xl-3"><div class="card h-100 mb-0"><div class="card-body">
                <div class="text-muted fs-12 text-uppercase mb-1">{{ __('mgmt.tile_users') }}</div>
                @forelse ($users as $u)
                    <div class="fs-13"><i class="ri-user-line me-1"></i>{{ $u['name'] }} <span class="text-muted">· {{ $u['session'] }}</span></div>
                @empty
                    <span class="text-muted fs-13">{{ __('mgmt.nobody_logged_in') }}</span>
                @endforelse
            </div></div></div>
            <div class="col-12 col-md-6 col-xl-3"><div class="card h-100 mb-0"><div class="card-body">
                <div class="text-muted fs-12 text-uppercase mb-1">{{ __('mgmt.tile_agent') }}</div>
                <div class="fs-13">{{ __('mgmt.version') }}: <span class="rd-mono">{{ $t?->agent_version ?? $token?->agent_version ?? '—' }}</span></div>
                <div class="fs-13">{{ __('mgmt.elevated') }}:
                    @if ($t) <span class="{{ $t->elevated ? 'text-success' : 'text-warning' }}">{{ $t->elevated ? __('mgmt.yes') : __('mgmt.no') }}</span> <span class="text-muted">({{ $t->data['agent_user'] ?? '' }})</span> @else — @endif</div>
                <div class="fs-13">{{ __('mgmt.enrolled') }}: {{ $token ? $token->created_at->diffForHumans() : __('mgmt.no') }}</div>
                <div class="fs-13">{{ __('mgmt.last_telemetry') }}:
                    <span class="{{ $t && ! $t->isStale() ? '' : 'text-warning' }}">{{ $t?->received_at?->diffForHumans() ?? __('mgmt.never') }}</span></div>
            </div></div></div>
            <div class="col-12 col-md-6 col-xl-9"><div class="card h-100 mb-0"><div class="card-body">
                <div class="text-muted fs-12 text-uppercase mb-1">{{ __('mgmt.tile_network') }}</div>
                @forelse ($nics as $n)
                    <div class="fs-13 rd-mono text-truncate">{{ $n['name'] }} · {{ $n['mac'] ?: '—' }} · {{ implode(', ', $n['ipv4']) ?: '—' }}
                        @if ($n['ipv6'])<span class="text-muted">· {{ implode(', ', array_slice($n['ipv6'], 0, 2)) }}</span>@endif</div>
                @empty
                    <span class="text-muted fs-13">—</span>
                @endforelse
                @if ($t)
                    <div class="fs-12 text-muted mt-1">{{ __('mgmt.public_ip') }}: {{ $t->public_ip ?? $device->last_online_ip }} · {{ __('mgmt.gateway') }}: {{ $t->data['gateway'] ?? '—' }} · DNS: {{ implode(', ', $t->data['dns'] ?? []) ?: '—' }}</div>
                    <div class="fs-12 text-muted">{{ $t->data['hostname'] ?? '' }} · {{ $t->data['os'] ?? '' }} {{ $t->data['os_version'] ?? '' }} · {{ $t->data['arch'] ?? '' }}</div>
                @endif
            </div></div></div>
        </div>

        @include('livewire.mgmt.partials.telemetry-chart', ['history' => $history])
        @include('livewire.mgmt.partials.job-table', ['jobs' => $recent, 'compact' => true])
    @endif

    {{-- ========================== PROCESSES =========================== --}}
    @if ($panel === 'processes')
        @include('livewire.mgmt.partials.panel-head', ['action' => 'proc.list', 'job' => $panelJob, 'pending' => $pending])
        @if ($panelJob)
            @php $rows = collect($panelJob->result['processes'] ?? [])->filter(fn ($p) => $procFilter === '' || str_contains(mb_strtolower(($p['name'] ?? '').' '.($p['user'] ?? '')), mb_strtolower($procFilter)))->sortByDesc('cpu')->take(300); @endphp
            <div class="card"><div class="rd-toolbar"><input type="search" autocomplete="off" data-1p-ignore data-lpignore="true" data-bwignore data-form-type="other" class="form-control" style="max-width:280px" placeholder="{{ \App\Support\SearchHint::placeholder(__('mgmt.filter')) }}" wire:model.live.debounce.300ms="procFilter"></div>
                <div class="table-responsive"><table class="table table-sm table-hover mb-0 fs-13">
                    <thead><tr><th>PID</th><th>{{ __('mgmt.name') }}</th><th>{{ __('mgmt.user') }}</th><th class="text-end">CPU %</th><th class="text-end">{{ __('mgmt.memory') }}</th><th></th></tr></thead>
                    <tbody>
                    @foreach ($rows as $p)
                        <tr wire:key="p{{ $p['pid'] ?? $loop->index }}">
                            <td class="rd-mono">{{ $p['pid'] ?? '' }}</td><td>{{ $p['name'] ?? '' }}</td><td>{{ $p['user'] ?? '' }}</td>
                            <td class="text-end">{{ is_numeric($p['cpu'] ?? null) ? round($p['cpu'], 1) : '' }}</td>
                            <td class="text-end">{{ is_numeric($p['mem'] ?? null) ? $fmtBytes($p['mem']) : '' }}</td>
                            <td class="text-end">@if ($can['operate'])<a href="#" class="text-danger" wire:click.prevent="askKill({{ (int) ($p['pid'] ?? 0) }}, @js((string) ($p['name'] ?? '')))" title="{{ __('mgmt.kill') }}"><i class="ri-close-circle-line"></i></a>@endif</td>
                        </tr>
                    @endforeach
                    </tbody></table></div></div>
        @endif
    @endif

    {{-- =========================== SERVICES =========================== --}}
    @if ($panel === 'services')
        @include('livewire.mgmt.partials.panel-head', ['action' => 'svc.list', 'job' => $panelJob, 'pending' => $pending])
        @if ($panelJob)
            @php $rows = collect($panelJob->result['services'] ?? [])->filter(fn ($s) => $svcFilter === '' || str_contains(mb_strtolower(($s['name'] ?? '').' '.($s['display'] ?? '')), mb_strtolower($svcFilter)))->sortBy('name')->take(500); @endphp
            <div class="card"><div class="rd-toolbar"><input type="search" autocomplete="off" data-1p-ignore data-lpignore="true" data-bwignore data-form-type="other" class="form-control" style="max-width:280px" placeholder="{{ \App\Support\SearchHint::placeholder(__('mgmt.filter')) }}" wire:model.live.debounce.300ms="svcFilter"></div>
                <div class="table-responsive"><table class="table table-sm table-hover mb-0 fs-13">
                    <thead><tr><th>{{ __('mgmt.name') }}</th><th>{{ __('mgmt.display_name') }}</th><th>{{ __('mgmt.state') }}</th><th>{{ __('mgmt.start_type') }}</th><th></th></tr></thead>
                    <tbody>
                    @foreach ($rows as $s)
                        @php $running = in_array(strtolower($s['state'] ?? ''), ['running', 'active'], true); @endphp
                        <tr wire:key="s{{ md5($s['name'] ?? (string) $loop->index) }}">
                            <td class="rd-mono">{{ $s['name'] ?? '' }}</td><td>{{ $s['display'] ?? '' }}</td>
                            <td><span class="badge bg-{{ $running ? 'success' : 'secondary' }}-subtle text-{{ $running ? 'success' : 'secondary' }}">{{ $s['state'] ?? '' }}</span></td>
                            <td>{{ $s['start'] ?? '' }}</td>
                            <td class="text-end text-nowrap">@if ($can['operate'] && preg_match(\App\Services\Mgmt\Actions::SVC_RE, $s['name'] ?? ''))
                                @foreach (['start' => 'ri-play-line', 'stop' => 'ri-stop-line', 'restart' => 'ri-restart-line'] as $op => $icon)
                                    <a href="#" class="ms-1" title="{{ \App\Services\Mgmt\Labels::svc($op) }}" wire:click.prevent="askService(@js($s['name']), '{{ $op }}')"><i class="{{ $icon }}"></i></a>
                                @endforeach
                            @endif</td>
                        </tr>
                    @endforeach
                    </tbody></table></div></div>
        @endif
    @endif

    {{-- ============================= LOGS ============================= --}}
    @if ($panel === 'logs')
        <div class="card"><div class="card-body">
            <form class="row g-2 align-items-end" wire:submit="queryLogs">
                <div class="col-6 col-md-2"><label class="form-label fs-12">{{ __('mgmt.log_source') }}</label>
                    <select class="form-select form-select-sm" wire:model="logSource">@foreach (['system', 'application', 'security', 'journal', 'unified'] as $s)<option value="{{ $s }}">{{ $s }}</option>@endforeach</select></div>
                <div class="col-6 col-md-2"><label class="form-label fs-12">{{ __('mgmt.log_level') }}</label>
                    <select class="form-select form-select-sm" wire:model="logLevel"><option value="">{{ __('mgmt.any') }}</option>@foreach (['critical', 'error', 'warning', 'info'] as $s)<option value="{{ $s }}">{{ $s }}</option>@endforeach</select></div>
                <div class="col-6 col-md-2"><label class="form-label fs-12">{{ __('mgmt.log_since') }}</label><input type="number" min="1" max="1440" class="form-control form-control-sm" wire:model="logSince"></div>
                <div class="col-6 col-md-2"><label class="form-label fs-12">{{ __('mgmt.log_limit') }}</label><input type="number" min="1" max="500" class="form-control form-control-sm" wire:model="logLimit"></div>
                <div class="col-8 col-md-2"><label class="form-label fs-12">{{ __('mgmt.log_unit') }}</label><input type="text" class="form-control form-control-sm" wire:model="logUnit" placeholder="sshd.service"></div>
                <div class="col-4 col-md-2">@if ($can['operate'])<button class="btn btn-sm btn-primary w-100"><i class="ri-search-line me-1"></i>{{ __('mgmt.query') }}</button>@endif</div>
            </form>
        </div></div>
        @include('livewire.mgmt.partials.panel-head', ['action' => 'logs.query', 'job' => $panelJob, 'pending' => $pending, 'noButton' => true])
        @if ($panelJob)
            <div class="card"><div class="table-responsive"><table class="table table-sm mb-0 fs-13">
                <thead><tr><th>{{ __('mgmt.time') }}</th><th>{{ __('mgmt.log_level') }}</th><th>{{ __('mgmt.source') }}</th><th>{{ __('mgmt.message') }}</th></tr></thead>
                <tbody>
                @foreach (array_slice((array) ($panelJob->result['entries'] ?? []), 0, 500) as $e)
                    @php $lvl = strtolower((string) ($e['level'] ?? '')); @endphp
                    <tr><td class="text-nowrap rd-mono">{{ is_numeric($e['time'] ?? null) ? \Illuminate\Support\Carbon::createFromTimestamp((int) $e['time'])->setTimezone(config('mgmt.alerts.timezone'))->format('d M H:i:s') : ($e['time'] ?? '') }}</td>
                        <td><span class="badge bg-{{ in_array($lvl, ['critical', 'error'], true) ? 'danger' : ($lvl === 'warning' ? 'warning' : 'secondary') }}-subtle text-{{ in_array($lvl, ['critical', 'error'], true) ? 'danger' : ($lvl === 'warning' ? 'warning' : 'secondary') }}">{{ $lvl }}</span></td>
                        <td>{{ $e['source'] ?? '' }}</td><td style="white-space:pre-wrap;word-break:break-word">{{ \Illuminate\Support\Str::limit((string) ($e['message'] ?? ''), 2000) }}</td></tr>
                @endforeach
                </tbody></table></div></div>
        @endif
    @endif

    {{-- =========================== SOFTWARE =========================== --}}
    @if ($panel === 'software')
        @if ($can['software'])
            <div class="row g-3 mb-3">
                <div class="col-lg-6"><div class="card h-100 mb-0"><div class="card-body">
                    <h6 class="mb-2">{{ __('mgmt.install_package') }}</h6>
                    <div class="d-flex gap-2">
                        <select class="form-select form-select-sm" wire:model="packageId" aria-label="{{ __('mgmt.package') }}">
                            <option value="0">{{ __('mgmt.choose') }}</option>
                            @foreach ($packages as $p)<option value="{{ $p->id }}">{{ $p->label() }} ({{ $p->kind }}, {{ $p->arch }})</option>@endforeach
                        </select>
                        <button class="btn btn-sm btn-primary text-nowrap" wire:click="installPackage" wire:confirm="{{ __('mgmt.install_confirm') }}"><i class="ri-download-2-line me-1"></i>{{ __('mgmt.install') }}</button>
                    </div>
                    @if ($packages->isEmpty())<div class="form-text">{{ __('mgmt.no_packages_for_platform') }} <a href="{{ route('mgmt.packages') }}">{{ __('mgmt.package_library') }}</a></div>@endif
                    @if ($can['softwareAdmin'])
                        @php $withRecipe = $packages->filter(fn ($p) => ! empty($p->uninstall)); @endphp
                        @if ($withRecipe->isNotEmpty())
                            <div class="mt-2 fs-13">{{ __('mgmt.uninstall') }}:
                                @foreach ($withRecipe as $p)<a href="#" class="ms-1 text-danger" wire:click.prevent="uninstallPackage({{ $p->id }})">{{ $p->label() }}</a>@endforeach</div>
                        @endif
                    @endif
                </div></div></div>
                <div class="col-lg-6"><div class="card h-100 mb-0"><div class="card-body">
                    <h6 class="mb-2">{{ __('mgmt.package_manager') }}</h6>
                    <div class="d-flex gap-2">
                        <select class="form-select form-select-sm" wire:model="catalogId" aria-label="{{ __('mgmt.catalog') }}">
                            <option value="0">{{ __('mgmt.choose') }}</option>
                            @foreach ($catalog as $c)<option value="{{ $c->id }}">{{ $c->name }} ({{ $c->manager }}: {{ $c->package_ref }})</option>@endforeach
                        </select>
                        <button class="btn btn-sm btn-outline-light" wire:click="pkgmgr('install')">{{ __('mgmt.install') }}</button>
                        @if ($can['softwareAdmin'])<button class="btn btn-sm btn-outline-danger" wire:click="pkgmgr('uninstall')">{{ __('mgmt.uninstall') }}</button>@endif
                    </div>
                    @if ($can['softwareAdmin'])
                        <div class="d-flex gap-2 mt-2">
                            <select class="form-select form-select-sm" style="max-width:90px" wire:model="uninstallKind">@foreach (\App\Models\MgmtPackage::KINDS as $k)<option>{{ $k }}</option>@endforeach</select>
                            <input class="form-control form-control-sm" wire:model="uninstallRef" placeholder="{{ __('mgmt.uninstall_ref_hint') }}">
                            <button class="btn btn-sm btn-outline-danger text-nowrap" wire:click="uninstallManual">{{ __('mgmt.uninstall') }}</button>
                        </div>
                    @endif
                </div></div></div>
            </div>
        @endif
        @include('livewire.mgmt.partials.panel-head', ['action' => 'software.list', 'job' => $panelJob, 'pending' => $pending])
        @if ($panelJob)
            @php $rows = collect($panelJob->result['software'] ?? [])->filter(fn ($s) => $swFilter === '' || str_contains(mb_strtolower(($s['name'] ?? '').' '.($s['publisher'] ?? '')), mb_strtolower($swFilter)))->sortBy('name')->take(1000); @endphp
            <div class="card"><div class="rd-toolbar"><input type="search" autocomplete="off" data-1p-ignore data-lpignore="true" data-bwignore data-form-type="other" class="form-control" style="max-width:280px" placeholder="{{ \App\Support\SearchHint::placeholder(__('mgmt.filter')) }}" wire:model.live.debounce.300ms="swFilter"><span class="text-muted fs-13">{{ trans_choice('mgmt.n_items', $rows->count()) }}</span></div>
                <div class="table-responsive"><table class="table table-sm table-hover mb-0 fs-13">
                    <thead><tr><th>{{ __('mgmt.name') }}</th><th>{{ __('mgmt.version') }}</th><th>{{ __('mgmt.publisher') }}</th><th>{{ __('mgmt.source') }}</th></tr></thead>
                    <tbody>@foreach ($rows as $s)<tr><td>{{ $s['name'] ?? '' }}</td><td class="rd-mono">{{ $s['version'] ?? '' }}</td><td>{{ $s['publisher'] ?? '' }}</td><td>{{ $s['source'] ?? '' }}</td></tr>@endforeach</tbody>
                </table></div></div>
        @endif
    @endif

    {{-- ============================ NETWORK =========================== --}}
    @if ($panel === 'network')
        @include('livewire.mgmt.partials.panel-head', ['action' => 'net.info', 'job' => $panelJob, 'pending' => $pending])
        @if ($panelJob)
            @php $r = $panelJob->result ?? []; @endphp
            <div class="row g-3">
                <div class="col-lg-7"><div class="card h-100 mb-0"><div class="card-body">
                    <h6>{{ __('mgmt.interfaces') }}</h6>
                    <table class="table table-sm fs-13 mb-0"><thead><tr><th>{{ __('mgmt.name') }}</th><th>MAC</th><th>IPv4</th><th>IPv6</th></tr></thead><tbody>
                        @foreach ((array) ($r['nics'] ?? []) as $n)<tr><td>{{ $n['name'] ?? '' }}</td><td class="rd-mono">{{ $n['mac'] ?? '' }}</td><td class="rd-mono">{{ implode(', ', (array) ($n['ipv4'] ?? [])) }}</td><td class="rd-mono fs-12">{{ implode(', ', (array) ($n['ipv6'] ?? [])) }}</td></tr>@endforeach
                    </tbody></table>
                </div></div></div>
                <div class="col-lg-5"><div class="card h-100 mb-0"><div class="card-body fs-13">
                    <h6>{{ __('mgmt.dns_gateway') }}</h6>
                    <div>DNS: <span class="rd-mono">{{ implode(', ', (array) ($r['dns'] ?? [])) ?: '—' }}</span></div>
                    <div>{{ __('mgmt.gateway') }}: <span class="rd-mono">{{ (is_string($r['gateway'] ?? null) && $r['gateway'] !== '' ? $r['gateway'] : null) ?? ($t?->data['gateway'] ?? null) ?: '—' }}</span></div>
                    <div>{{ __('mgmt.public_ip') }}: <span class="rd-mono">{{ $t?->public_ip ?? $device->last_online_ip }}</span> <span class="text-muted">({{ __('mgmt.as_seen_by_console') }})</span></div>
                </div></div></div>
            </div>
            {{-- net.info "routes": the agent sends the OS routing table as raw text (ip route / route print);
                 a structured [{dest, gateway, iface}] list is rendered as a table. --}}
            @php $routes = $r['routes'] ?? null; @endphp
            <div class="card mt-3 mb-0"><div class="card-body fs-13">
                <h6>{{ __('mgmt.routes') }}</h6>
                @if (is_string($routes) && trim($routes) !== '')
                    <pre class="rd-mono fs-12 mb-0" style="max-height:420px;overflow:auto;white-space:pre">{{ $routes }}</pre>
                @elseif (is_array($routes) && $routes !== [] && is_array(reset($routes)))
                    <table class="table table-sm fs-12 mb-0"><thead><tr><th>{{ __('mgmt.destination') }}</th><th>{{ __('mgmt.gateway') }}</th><th>{{ __('mgmt.interface') }}</th></tr></thead><tbody>
                        @foreach (array_slice($routes, 0, 100) as $rt)<tr><td class="rd-mono">{{ $rt['dest'] ?? ($rt['destination'] ?? '') }}</td><td class="rd-mono">{{ $rt['gateway'] ?? '' }}</td><td>{{ $rt['iface'] ?? ($rt['interface'] ?? '') }}</td></tr>@endforeach
                    </tbody></table>
                @elseif (is_array($routes) && $routes !== [])
                    <pre class="rd-mono fs-12 mb-0" style="max-height:420px;overflow:auto;white-space:pre">{{ implode("\n", array_map('strval', array_filter($routes, 'is_scalar'))) }}</pre>
                @else
                    <div class="text-muted">{{ __('mgmt.no_routes') }}</div>
                @endif
            </div></div>
        @endif
    @endif

    {{-- ============================ SCRIPTS =========================== --}}
    @if ($panel === 'scripts')
        <div class="row g-3 mb-3">
            <div class="col-lg-5"><div class="card h-100 mb-0"><div class="card-body">
                <h6 class="mb-2">{{ __('mgmt.saved_scripts') }}</h6>
                @if ($can['scripts'])
                    <div class="d-flex gap-2">
                        <select class="form-select form-select-sm" wire:model="scriptId" aria-label="{{ __('mgmt.script') }}">
                            <option value="0">{{ __('mgmt.choose') }}</option>
                            @foreach ($scripts as $s)
                                @if ($can['scriptsAdmin'] || ($s->operator_safe && $s->min_level === 'operator'))
                                    <option value="{{ $s->id }}">{{ $s->name }} ({{ $s->interpreter }})</option>
                                @endif
                            @endforeach
                        </select>
                        <button class="btn btn-sm btn-primary text-nowrap" wire:click="runSavedScript" wire:confirm="{{ __('mgmt.run_script_confirm') }}"><i class="ri-play-line me-1"></i>{{ __('mgmt.run') }}</button>
                    </div>
                    <div class="form-text"><a href="{{ route('mgmt.scripts') }}">{{ __('mgmt.script_library') }}</a></div>
                @else
                    <p class="text-muted fs-13 mb-0">{{ __('mgmt.not_permitted') }}</p>
                @endif
            </div></div></div>
            <div class="col-lg-7"><div class="card h-100 mb-0"><div class="card-body">
                <h6 class="mb-2">{{ __('mgmt.adhoc_script') }} <span class="badge bg-danger-subtle text-danger fs-11">{{ __('mgmt.admin_step_up') }}</span></h6>
                @if ($can['scriptsAdmin'])
                    <div class="row g-2 mb-2">
                        <div class="col-4"><select class="form-select form-select-sm" wire:model="adhocInterpreter">@foreach (\App\Models\MgmtScript::INTERPRETERS as $i)<option>{{ $i }}</option>@endforeach</select></div>
                        <div class="col-4"><select class="form-select form-select-sm" wire:model="adhocRunAs"><option value="system">{{ __('mgmt.run_as_system') }}</option><option value="user">{{ __('mgmt.run_as_user') }}</option></select></div>
                        <div class="col-4"><input type="number" class="form-control form-control-sm" min="1" max="3600" wire:model="adhocTimeout" title="{{ __('mgmt.timeout_s') }}"></div>
                    </div>
                    <textarea class="form-control form-control-sm rd-mono" rows="6" wire:model="adhocContent" spellcheck="false" placeholder="Get-Service | Where Status -eq Stopped"></textarea>
                    <button class="btn btn-sm btn-danger mt-2" wire:click="runAdhoc"><i class="ri-flashlight-line me-1"></i>{{ __('mgmt.run_adhoc') }}</button>
                @else
                    <p class="text-muted fs-13 mb-0">{{ __('mgmt.adhoc_admin_only') }}</p>
                @endif
            </div></div></div>
        </div>
        @include('livewire.mgmt.partials.job-table', ['jobs' => \App\Models\MgmtJob::where('device_id', $device->id)->where('action', 'script.run')->latest('id')->limit(10)->get(), 'compact' => false])
    @endif

    {{-- ========================= LOCAL ACCOUNTS ======================= --}}
    @if ($panel === 'accounts')
        @if (empty($superAdmin))
            <div class="alert alert-danger py-2">{{ __('mgmt.la_forbidden') }}</div>
        @elseif ($device->platform() !== 'windows')
            <div class="alert alert-secondary py-2"><i class="ri-windows-line me-1"></i>{{ __('mgmt.la_windows_only') }}</div>
        @else
            <livewire:mgmt.local-accounts :device-id="$device->id" :key="'mgmt-la-'.$device->id" />
        @endif
    @endif

    {{-- ============================= FILES ============================ --}}
    @if ($panel === 'files')
        @if ($can['admin'])
            <div class="row g-3 mb-3">
                <div class="col-lg-6"><div class="card h-100 mb-0"><div class="card-body">
                    <h6 class="mb-2">{{ __('mgmt.push_file') }}</h6>
                    @include('livewire.mgmt.partials.chunk-upload', ['purpose' => 'file', 'model' => 'pushToken'])
                    <input class="form-control form-control-sm mt-2" wire:model="pushDest" placeholder="{{ $device->platform() === 'windows' ? 'C:\\ProgramData\\GIA\\' : '/tmp/' }}">
                    <div class="form-text">{{ __('mgmt.push_dest_hint') }}</div>
                    <button class="btn btn-sm btn-primary mt-1" wire:click="pushFile" @disabled($pushToken === '')><i class="ri-upload-2-line me-1"></i>{{ __('mgmt.push') }}</button>
                </div></div></div>
                <div class="col-lg-6"><div class="card h-100 mb-0"><div class="card-body">
                    <h6 class="mb-2">{{ __('mgmt.pull_file') }}</h6>
                    <input class="form-control form-control-sm" wire:model="pullPath" placeholder="{{ $device->platform() === 'windows' ? 'C:\\Windows\\Logs\\CBS\\CBS.log' : '/var/log/syslog' }}">
                    <div class="d-flex gap-2 mt-2 align-items-center"><label class="fs-13 text-nowrap">{{ __('mgmt.max_mb') }}</label><input type="number" min="1" max="32" class="form-control form-control-sm" style="max-width:90px" wire:model="pullMaxMb">
                        <button class="btn btn-sm btn-primary" wire:click="pullFile"><i class="ri-download-2-line me-1"></i>{{ __('mgmt.pull') }}</button></div>
                    <div class="form-text">{{ __('mgmt.pull_hint') }}</div>
                </div></div></div>
            </div>
            <div class="card"><div class="table-responsive"><table class="table table-sm mb-0 fs-13">
                <thead><tr><th>{{ __('mgmt.direction') }}</th><th>{{ __('mgmt.file') }}</th><th>{{ __('mgmt.remote_path') }}</th><th class="text-end">{{ __('mgmt.size') }}</th><th>SHA-256</th><th>{{ __('mgmt.time') }}</th><th></th></tr></thead>
                <tbody>
                @forelse ($files as $f)
                    <tr><td>{{ $f->direction === 'push' ? '↑ '.__('mgmt.push') : '↓ '.__('mgmt.pull') }}</td><td>{{ $f->filename }}</td><td class="rd-mono fs-12">{{ $f->remote_path }}</td>
                        <td class="text-end">{{ $fmtBytes($f->size) }}</td><td class="rd-mono fs-12" title="{{ $f->sha256 }}">{{ \Illuminate\Support\Str::limit((string) $f->sha256, 12, '…') }}</td>
                        <td>{{ $f->created_at->diffForHumans() }}</td>
                        <td>@if ($f->direction === 'pull')<a href="{{ route('mgmt.files.download', $f->id) }}"><i class="ri-download-line"></i></a>@endif</td></tr>
                @empty
                    <tr><td colspan="7" class="text-muted">{{ __('mgmt.no_files') }}</td></tr>
                @endforelse
                </tbody></table></div></div>
        @else
            <p class="text-muted">{{ __('mgmt.not_permitted') }}</p>
        @endif
    @endif

    {{-- ============================ HISTORY =========================== --}}
    @if ($panel === 'history')
        <div class="d-flex justify-content-end mb-2">
            <a class="btn btn-sm btn-outline-light" href="{{ route('mgmt.jobs.csv', $device->id) }}"><i class="ri-download-2-line me-1"></i>{{ __('mgmt.export_csv') }}</a>
        </div>
        @include('livewire.mgmt.partials.job-table', ['jobs' => $jobs, 'compact' => false])
        <div class="mt-2">{{ $jobs->links() }}</div>
    @endif

    {{-- ============================ MODALS ============================ --}}
    @if ($modal !== null)
        <div class="modal fade show d-block" tabindex="-1" role="dialog" aria-modal="true" style="background: rgba(0,0,0,.6);" wire:keydown.escape="closeModal">
            <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
                <form wire:submit="submitModal">
                    <div class="modal-header">
                        <h5 class="modal-title">{{ \App\Services\Mgmt\Labels::modal($modal) }} — {{ $device->alias ?: $device->hostname ?: $device->rustdesk_id }}</h5>
                        <button type="button" class="btn-close" aria-label="{{ __('mgmt.close') }}" wire:click="closeModal"></button>
                    </div>
                    <div class="modal-body">
                        @if (in_array($modal, ['session.logoff', 'user.message'], true) && $t && empty($t->data['users'] ?? []))
                            <div class="alert alert-info py-2 fs-13"><i class="ri-user-unfollow-line me-1"></i>{{ __('mgmt.nobody_logged_in_hint') }}</div>
                        @endif
                        @if (in_array($modal, ['power.restart', 'power.shutdown', 'session.logoff'], true))
                            @if ($modal === 'session.logoff')
                                <label class="form-label">{{ __('mgmt.logoff_user') }}</label>
                                <input class="form-control mb-2" wire:model="logoffUser" placeholder="{{ __('mgmt.logoff_user_hint') }}">
                            @endif
                            <label class="form-label">{{ __('mgmt.delay_seconds') }}</label>
                            <input type="number" min="0" max="{{ $modal === 'session.logoff' ? 600 : 3600 }}" class="form-control mb-1" wire:model="delay">
                            <div class="form-text mb-2">{{ __('mgmt.delay_hint') }}</div>
                            <label class="form-label">{{ __('mgmt.notice_message') }}</label>
                            <textarea class="form-control" rows="2" maxlength="256" wire:model="message" placeholder="{{ __('mgmt.notice_placeholder') }}"></textarea>
                            @if ($modal !== 'session.logoff')
                                <div class="form-check mt-2"><input type="checkbox" class="form-check-input" id="mgmt-force" wire:model="force"><label class="form-check-label" for="mgmt-force">{{ __('mgmt.force') }}</label></div>
                            @endif
                            <div class="alert alert-warning mt-3 mb-0 py-2 fs-13">{{ __('mgmt.power_warning') }}</div>
                        @elseif ($modal === 'user.message')
                            <label class="form-label">{{ __('mgmt.msg_title') }}</label>
                            <input class="form-control mb-2" maxlength="64" wire:model="title">
                            <label class="form-label">{{ __('mgmt.message') }}</label>
                            <textarea class="form-control" rows="4" maxlength="1024" wire:model="message" required></textarea>
                        @elseif ($modal === 'wol.send')
                            <p class="fs-13">{{ __('mgmt.wol_explain') }}</p>
                            <div class="fs-13 mb-2">MAC: <span class="rd-mono">{{ implode(', ', $macs) ?: '—' }}</span></div>
                            @if ($relays->isEmpty())
                                <div class="alert alert-warning py-2 fs-13 mb-0">{{ __('mgmt.wol_no_relay') }}</div>
                            @else
                                <label class="form-label">{{ __('mgmt.wol_relay') }}</label>
                                <select class="form-select" wire:model="wolRelay">
                                    @foreach ($relays as $r)<option value="{{ $r['device']->id }}">{{ $r['device']->alias ?: $r['device']->hostname ?: $r['device']->rustdesk_id }} — {{ $r['why'] }}</option>@endforeach
                                </select>
                            @endif
                        @elseif ($modal === 'reset')
                            <p>{{ __('mgmt.reset_explain') }}</p>
                        @elseif ($modal === 'pause')
                            <p>{{ $pause['paused'] ? __('mgmt.resume_explain') : __('mgmt.pause_explain') }}</p>
                        @endif
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-light" wire:click="closeModal">{{ __('mgmt.cancel') }}</button>
                        <button type="submit" class="btn {{ in_array($modal, ['power.shutdown', 'reset'], true) ? 'btn-danger' : 'btn-primary' }}"
                                @if ($modal === 'wol.send' && ($relays->isEmpty() || $macs === [])) disabled @endif>{{ __('mgmt.confirm') }}</button>
                    </div>
                </form>
            </div></div>
        </div>
    @endif

    @if ($confirmAction !== null)
        <div class="modal fade show d-block" tabindex="-1" role="dialog" aria-modal="true" style="background: rgba(0,0,0,.6);" wire:keydown.escape="closeModal">
            <div class="modal-dialog modal-dialog-centered modal-sm"><div class="modal-content">
                <div class="modal-body">
                    @if ($confirmAction[0] === 'proc.kill')
                        {{ __('mgmt.kill_confirm', ['name' => $confirmAction[1]['name'], 'pid' => $confirmAction[1]['pid']]) }}
                    @else
                        {{ __('mgmt.svc_confirm', ['op' => $confirmAction[1]['op'], 'name' => $confirmAction[1]['name']]) }}
                    @endif
                </div>
                <div class="modal-footer"><button class="btn btn-light btn-sm" wire:click="closeModal">{{ __('mgmt.cancel') }}</button><button class="btn btn-danger btn-sm" wire:click="runConfirmed">{{ __('mgmt.confirm') }}</button></div>
            </div></div>
        </div>
    @endif

    @include('livewire.mgmt.partials.step-up-modal')
</div>
