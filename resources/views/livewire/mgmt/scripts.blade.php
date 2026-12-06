{{-- Modified by GIA Consulting: GIA RD remote management, script library. --}}
<div>
    <div class="card">
        <div class="rd-toolbar">
            <div class="me-auto"><h5 class="mb-0">{{ __('mgmt.script_library') }}</h5><span class="fs-13 text-muted">{{ __('mgmt.script_library_hint') }}</span></div>
            @if ($isAdmin)<button class="btn btn-primary" wire:click="create"><i class="ri-add-line me-1"></i>{{ __('mgmt.new_script') }}</button>@endif
        </div>
        <div class="table-responsive"><table class="table table-hover table-centered mb-0">
            <thead><tr><th>{{ __('mgmt.name') }}</th><th>{{ __('mgmt.interpreter') }}</th><th>{{ __('mgmt.who_can_run') }}</th><th>{{ __('mgmt.timeout_s') }}</th><th>SHA-256</th><th>{{ __('mgmt.updated') }}</th><th></th></tr></thead>
            <tbody>
            @forelse ($scripts as $s)
                <tr wire:key="sc{{ $s->id }}">
                    <td><a href="#" wire:click.prevent="view({{ $s->id }})" class="fw-semibold">{{ $s->name }}</a><div class="fs-12 text-muted">{{ $s->description }}</div></td>
                    <td><span class="badge bg-secondary-subtle text-secondary">{{ $s->interpreter }}</span> <span class="fs-12 text-muted">{{ $s->run_as }}</span></td>
                    <td>@if ($s->operator_safe && $s->min_level === 'operator')<span class="badge bg-success-subtle text-success">{{ __('mgmt.operator_safe') }}</span>@else<span class="badge bg-danger-subtle text-danger">{{ __('mgmt.admin_only') }}</span>@endif</td>
                    <td>{{ $s->timeout }}</td>
                    <td class="rd-mono fs-12" title="{{ $s->sha256 }}">{{ substr($s->sha256, 0, 12) }}…</td>
                    <td class="fs-12">{{ $s->updated_at->diffForHumans() }}</td>
                    <td class="text-end text-nowrap">@if ($isAdmin)
                        <a href="#" class="rd-iconbtn" wire:click.prevent="edit({{ $s->id }})" title="{{ __('mgmt.edit') }}"><i class="ri-pencil-line"></i></a>
                        <a href="#" class="rd-iconbtn text-danger" wire:click.prevent="delete({{ $s->id }})" wire:confirm="{{ __('mgmt.delete_script_confirm') }}" title="{{ __('mgmt.delete') }}"><i class="ri-delete-bin-line"></i></a>
                    @endif</td>
                </tr>
                @if ($viewing === $s->id)
                    <tr wire:key="scv{{ $s->id }}"><td colspan="7"><pre class="rd-mono fs-12 mb-0 p-2 border rounded" style="max-height:360px;overflow:auto">{{ $s->content }}</pre></td></tr>
                @endif
            @empty
                <tr><td colspan="7" class="text-muted rd-empty-cell">{{ __('mgmt.no_scripts') }}</td></tr>
            @endforelse
            </tbody></table></div>
    </div>

    @if ($showForm)
        <div class="modal fade show d-block" tabindex="-1" role="dialog" aria-modal="true" style="background: rgba(0,0,0,.6);" wire:keydown.escape="$set('showForm', false)">
            <div class="modal-dialog modal-lg modal-dialog-centered"><div class="modal-content">
                <form wire:submit="save">
                    <div class="modal-header"><h5 class="modal-title">{{ $editing ? __('mgmt.edit_script') : __('mgmt.new_script') }}</h5><button type="button" class="btn-close" aria-label="{{ __('mgmt.close') }}" wire:click="$set('showForm', false)"></button></div>
                    <div class="modal-body">
                        <div class="row g-2">
                            <div class="col-md-6"><label class="form-label">{{ __('mgmt.name') }}</label><input class="form-control" wire:model="name">@error('name')<div class="text-danger fs-12">{{ $message }}</div>@enderror</div>
                            <div class="col-md-3"><label class="form-label">{{ __('mgmt.interpreter') }}</label><select class="form-select" wire:model="interpreter">@foreach (\App\Models\MgmtScript::INTERPRETERS as $i)<option>{{ $i }}</option>@endforeach</select></div>
                            <div class="col-md-3"><label class="form-label">{{ __('mgmt.timeout_s') }}</label><input type="number" min="1" max="3600" class="form-control" wire:model="timeout"></div>
                            <div class="col-12"><label class="form-label">{{ __('mgmt.description') }}</label><input class="form-control" wire:model="description"></div>
                            <div class="col-12"><label class="form-label">{{ __('mgmt.content') }}</label><textarea class="form-control rd-mono fs-13" rows="12" spellcheck="false" wire:model="content"></textarea>@error('content')<div class="text-danger fs-12">{{ $message }}</div>@enderror</div>
                            <div class="col-md-4"><label class="form-label">{{ __('mgmt.run_as') }}</label><select class="form-select" wire:model="runAs"><option value="system">{{ __('mgmt.run_as_system') }}</option><option value="user">{{ __('mgmt.run_as_user') }}</option></select></div>
                            <div class="col-md-4"><label class="form-label">{{ __('mgmt.min_level') }}</label><select class="form-select" wire:model="minLevel"><option value="operator">{{ __('mgmt.level_operator') }}</option><option value="admin">{{ __('mgmt.level_admin') }}</option></select></div>
                            <div class="col-md-4 d-flex align-items-end"><div class="form-check"><input type="checkbox" class="form-check-input" id="opsafe" wire:model="operatorSafe"><label class="form-check-label" for="opsafe">{{ __('mgmt.operator_safe') }}</label></div></div>
                        </div>
                        <div class="form-text mt-2">{{ __('mgmt.operator_safe_hint') }}</div>
                    </div>
                    <div class="modal-footer"><button type="button" class="btn btn-light" wire:click="$set('showForm', false)">{{ __('mgmt.cancel') }}</button><button class="btn btn-primary">{{ __('mgmt.save') }}</button></div>
                </form>
            </div></div>
        </div>
    @endif
</div>
