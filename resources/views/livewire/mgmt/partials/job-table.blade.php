{{-- Modified by GIA Consulting: job history table (device Manage tab). --}}
<div class="card">
    @if ($compact)<div class="card-header py-2"><h6 class="card-title mb-0">{{ __('mgmt.recent_jobs') }}</h6></div>@endif
    <div class="table-responsive"><table class="table table-sm table-hover mb-0 fs-13">
        <thead><tr><th>{{ __('mgmt.action') }}</th><th>{{ __('mgmt.state') }}</th><th class="text-end">{{ __('mgmt.exit') }}</th><th>{{ __('mgmt.issuer') }}</th><th>{{ __('mgmt.created') }}</th><th>{{ __('mgmt.finished') }}</th><th></th></tr></thead>
        <tbody>
        @forelse ($jobs as $j)
            @php $tone = $stateTone($j->state); @endphp
            <tr wire:key="j{{ $j->id }}" style="cursor:pointer" wire:click="toggleJob({{ $j->id }})">
                <td><span class="rd-mono">{{ $j->action }}</span>@if ($j->batch_id)<span class="badge bg-secondary-subtle text-secondary ms-1">{{ __('mgmt.batch') }}</span>@endif</td>
                <td><span class="badge bg-{{ $tone }}-subtle text-{{ $tone }}">{{ \App\Services\Mgmt\Labels::state($j->state) }}</span>
                    @if ($j->progress && ($j->progress['total'] ?? 0) > 0)<span class="text-muted ms-1">{{ round(($j->progress['done'] ?? 0) / $j->progress['total'] * 100) }}%</span>@endif
                    @if ($j->reason)<span class="text-muted ms-1">{{ $j->reason }}</span>@endif</td>
                <td class="text-end rd-mono">{{ $j->exit_code ?? '' }}</td>
                <td>{{ $j->issuer_name }}</td>
                <td title="{{ $j->created_at }}">{{ $j->created_at?->diffForHumans() }}</td>
                <td title="{{ $j->finished_at }}">{{ $j->finished_at?->diffForHumans() ?? '' }}</td>
                <td class="text-end text-nowrap">
                    @if ($j->state === 'queued')<a href="#" class="text-danger" wire:click.stop.prevent="cancelJob({{ $j->id }})" title="{{ __('mgmt.cancel') }}"><i class="ri-close-line"></i></a>@endif
                    <i class="{{ $expandedJob === $j->id ? 'ri-arrow-up-s-line' : 'ri-arrow-down-s-line' }}"></i>
                </td>
            </tr>
            @if ($expandedJob === $j->id)
                <tr wire:key="jx{{ $j->id }}"><td colspan="7" class="bg-body-tertiary">
                    <div class="fs-12 text-muted mb-1">{{ __('mgmt.job_id') }} <span class="rd-mono">{{ $j->ulid }}</span> · {{ __('mgmt.sent') }} {{ $j->sent_at ?? '—' }} · {{ __('mgmt.received') }} {{ $j->received_at ?? '—' }} · {{ __('mgmt.deliveries') }} {{ $j->deliveries }} · {{ __('mgmt.expires') }} {{ $j->expires_at ?? '—' }}</div>
                    <div class="fs-12 mb-1">{{ __('mgmt.params') }}: <code class="rd-mono">{{ \Illuminate\Support\Str::limit(json_encode(collect($j->params)->except(['content_b64'])->all(), JSON_UNESCAPED_SLASHES), 600) }}</code></div>
                    @if ($j->output)<pre class="rd-mono fs-12 mb-0 p-2 border rounded" style="max-height:320px;overflow:auto;white-space:pre-wrap">{{ $j->outputTail() }}</pre>@endif
                    @if ($j->result && ! in_array($j->action, ['proc.list', 'svc.list', 'software.list', 'logs.query', 'net.info'], true))<pre class="rd-mono fs-12 mb-0 mt-1">{{ \Illuminate\Support\Str::limit(json_encode($j->result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), 4000) }}</pre>@endif
                </td></tr>
            @endif
        @empty
            <tr><td colspan="7" class="text-muted">{{ __('mgmt.no_jobs') }}</td></tr>
        @endforelse
        </tbody>
    </table></div>
</div>
