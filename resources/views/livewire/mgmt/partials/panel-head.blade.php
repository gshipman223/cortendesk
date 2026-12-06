{{-- Modified by GIA Consulting: header for an info panel backed by a job result. --}}
<div class="d-flex flex-wrap align-items-center gap-2 mb-2">
    @if (empty($noButton) && $can['operate'])
        <button class="btn btn-sm btn-primary" wire:click="quick('{{ $action }}')" @disabled($pending)>
            <i class="ri-refresh-line me-1"></i>{{ $job ? __('mgmt.refresh') : __('mgmt.load') }}</button>
    @endif
    @if ($pending)
        <span class="fs-13 text-warning"><span class="spinner-border spinner-border-sm me-1" role="status"></span>{{ __('mgmt.waiting_for_device') }}</span>
    @endif
    @if ($job)
        <span class="fs-13 text-muted">{{ __('mgmt.result_from', ['when' => $job->finished_at?->diffForHumans() ?? '']) }}</span>
    @elseif (! $pending)
        <span class="fs-13 text-muted">{{ __('mgmt.no_result_yet') }}</span>
    @endif
</div>
