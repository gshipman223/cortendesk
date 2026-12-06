{{-- Modified by GIA Consulting: chunked browser upload (8 MB chunks, resumable offset).
     On completion sets the Livewire property named by $model to the upload token. --}}
<div x-data="mgmtChunkUpload('{{ $purpose }}', '{{ $model }}')" wire:ignore>
    <input type="file" class="form-control form-control-sm" x-ref="file" @change="start()" :disabled="busy" aria-label="{{ __('mgmt.choose_file') }}">
    <div class="progress mt-2" style="height:6px" x-show="busy || done" role="progressbar" :aria-valuenow="pct" aria-valuemin="0" aria-valuemax="100" aria-label="{{ __('mgmt.upload_progress') }}">
        <div class="progress-bar" :class="error ? 'bg-danger' : (done ? 'bg-success' : '')" :style="'width:' + pct + '%'"></div>
    </div>
    <div class="fs-12 mt-1" :class="error ? 'text-danger' : 'text-muted'" x-text="status"></div>
</div>
