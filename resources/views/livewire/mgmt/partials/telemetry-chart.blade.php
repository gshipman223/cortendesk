{{-- Modified by GIA Consulting: 24 h telemetry, three single-series small multiples on one 0-100 % scale.
     Each chart's title names its series (no legend needed); hover a point for its value; table view below. --}}
@php
    $series = [
        'cpu_pct' => __('mgmt.chart_cpu'),
        'mem_pct' => __('mgmt.chart_ram'),
        'disk_min_free_pct' => __('mgmt.chart_disk_free'),
    ];
    $W = 300; $H = 90; $padL = 26; $padB = 14; $padT = 6;
    $start = now()->subDay()->getTimestamp(); $span = 86400;
    $tz = config('mgmt.alerts.timezone');
@endphp
@if ($history->isNotEmpty())
    <div class="card"><div class="card-body">
        <div class="d-flex justify-content-between align-items-center mb-2">
            <h6 class="mb-0">{{ __('mgmt.chart_title') }}</h6>
            <span class="fs-12 text-muted">{{ trans_choice('mgmt.chart_sub', $history->count(), ['n' => $history->count()]) }}</span>
        </div>
        <div class="row g-3">
            @foreach ($series as $key => $label)
                @php
                    $pts = $history->filter(fn ($h) => $h->{$key} !== null)->map(fn ($h) => [
                        'x' => $padL + ($h->recorded_at->getTimestamp() - $start) / $span * ($W - $padL - 4),
                        'y' => $padT + (1 - max(0, min(100, $h->{$key})) / 100) * ($H - $padT - $padB),
                        'v' => round($h->{$key}, 1),
                        't' => $h->recorded_at->copy()->setTimezone($tz)->format('H:i'),
                    ])->values();
                    $last = $pts->last();
                @endphp
                <div class="col-md-4">
                    <div class="fs-13 fw-semibold">{{ $label }} <span class="text-muted fw-normal">{{ $last ? $last['v'].'%' : '—' }}</span></div>
                    <svg viewBox="0 0 {{ $W }} {{ $H }}" class="w-100 text-primary" role="img" aria-label="{{ $label }}, 24 h">
                        @foreach ([0, 50, 100] as $g)
                            @php $gy = $padT + (1 - $g / 100) * ($H - $padT - $padB); @endphp
                            <line x1="{{ $padL }}" x2="{{ $W - 4 }}" y1="{{ $gy }}" y2="{{ $gy }}" stroke="currentColor" class="text-body" stroke-opacity=".12" stroke-width="1"/>
                            <text x="{{ $padL - 4 }}" y="{{ $gy + 3 }}" text-anchor="end" font-size="8" fill="currentColor" class="text-body" opacity=".6">{{ $g }}</text>
                        @endforeach
                        <text x="{{ $padL }}" y="{{ $H - 2 }}" font-size="8" fill="currentColor" class="text-body" opacity=".6">-24h</text>
                        <text x="{{ $W - 4 }}" y="{{ $H - 2 }}" font-size="8" text-anchor="end" fill="currentColor" class="text-body" opacity=".6">{{ __('mgmt.now') }}</text>
                        @if ($pts->count() > 1)
                            <polyline fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"
                                      points="{{ $pts->map(fn ($p) => round($p['x'], 1).','.round($p['y'], 1))->implode(' ') }}"/>
                        @endif
                        @foreach ($pts as $p)
                            {{-- invisible hit target larger than the mark --}}
                            <circle cx="{{ round($p['x'], 1) }}" cy="{{ round($p['y'], 1) }}" r="5" fill="transparent"><title>{{ $p['t'] }} — {{ $p['v'] }}%</title></circle>
                        @endforeach
                        @if ($last)
                            <circle cx="{{ round($last['x'], 1) }}" cy="{{ round($last['y'], 1) }}" r="3" fill="currentColor"/>
                        @endif
                    </svg>
                </div>
            @endforeach
        </div>
        <details class="mt-2 fs-12"><summary class="text-muted">{{ __('mgmt.chart_table') }}</summary>
            <div class="table-responsive" style="max-height:220px"><table class="table table-sm mb-0">
                <thead><tr><th>{{ __('mgmt.time') }}</th>@foreach ($series as $label)<th class="text-end">{{ $label }}</th>@endforeach</tr></thead>
                <tbody>@foreach ($history->reverse() as $h)<tr><td>{{ $h->recorded_at->copy()->setTimezone($tz)->format('d M H:i') }}</td>@foreach (array_keys($series) as $k)<td class="text-end">{{ $h->{$k} !== null ? round($h->{$k}, 1).'%' : '—' }}</td>@endforeach</tr>@endforeach</tbody>
            </table></div>
        </details>
    </div></div>
@endif
