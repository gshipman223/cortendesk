{{-- Modified by GIA Consulting: GIA RD remote management, package library. --}}
@php $fmt = fn ($b) => $b >= 1073741824 ? round($b / 1073741824, 2).' GB' : ($b >= 1048576 ? round($b / 1048576, 1).' MB' : round($b / 1024).' KB'); @endphp
<div>
    @if ($flash !== '')
        <div class="fs-13 mb-2 {{ $flashOk ? 'text-success' : 'text-danger' }}" role="status"><i class="{{ $flashOk ? 'ri-check-line' : 'ri-error-warning-line' }} me-1"></i>{{ $flash }}</div>
    @endif
    <div class="card">
        <div class="rd-toolbar">
            <h5 class="mb-0 me-auto">{{ __('mgmt.package_library') }}</h5>
            @if ($isAdmin)<button class="btn btn-primary" wire:click="openUpload"><i class="ri-upload-cloud-2-line me-1"></i>{{ __('mgmt.upload_package') }}</button>@endif
        </div>
        <div class="table-responsive"><table class="table table-hover table-centered mb-0">
            <thead><tr><th>{{ __('mgmt.name') }}</th><th>{{ __('mgmt.platform') }}</th><th>{{ __('mgmt.kind') }}</th><th class="text-end">{{ __('mgmt.size') }}</th><th>SHA-256</th><th>{{ __('mgmt.silent_args') }}</th><th>{{ __('mgmt.uninstall') }}</th><th>{{ __('mgmt.uploaded') }}</th><th></th></tr></thead>
            <tbody>
            @forelse ($packages as $p)
                <tr wire:key="pkg{{ $p->id }}">
                    <td><span class="fw-semibold">{{ $p->name }}</span> <span class="text-muted">{{ $p->version }}</span><div class="fs-12 text-muted">{{ $p->filename }}</div></td>
                    <td>{{ $p->platform }} <span class="text-muted">/ {{ $p->arch }}</span></td>
                    <td><span class="badge bg-secondary-subtle text-secondary">{{ $p->kind }}</span></td>
                    <td class="text-end">{{ $fmt($p->size) }}</td>
                    <td class="rd-mono fs-12" title="{{ $p->sha256 }}">{{ substr($p->sha256, 0, 12) }}…</td>
                    <td class="rd-mono fs-12">{{ $p->silent_args ?: '—' }}</td>
                    <td class="fs-12">{{ $p->uninstall ? collect($p->uninstall)->map(fn ($v, $k) => "$k: $v")->implode(' ') : '—' }}</td>
                    <td class="fs-12">{{ $p->uploader?->username }}<div class="text-muted">{{ $p->created_at->diffForHumans() }}</div></td>
                    <td class="text-end text-nowrap">
                        @if ($canDeploy)<button class="btn btn-sm btn-primary" wire:click="openDeploy({{ $p->id }})"><i class="ri-send-plane-line me-1"></i>{{ __('mgmt.deploy') }}</button>@endif
                        @if ($isAdmin)<button class="btn btn-sm btn-outline-danger" wire:click="deletePackage({{ $p->id }})" wire:confirm="{{ __('mgmt.delete_package_confirm') }}"><i class="ri-delete-bin-line"></i></button>@endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="9" class="rd-empty-cell text-muted">{{ __('mgmt.no_packages') }}</td></tr>
            @endforelse
            </tbody></table></div>
    </div>

    <div class="card">
        <div class="card-header"><h5 class="card-title mb-0">{{ __('mgmt.catalog') }}</h5><p class="fs-13 text-muted mb-0">{{ __('mgmt.catalog_hint') }}</p></div>
        <div class="table-responsive"><table class="table table-sm mb-0">
            <thead><tr><th>{{ __('mgmt.name') }}</th><th>{{ __('mgmt.manager') }}</th><th>{{ __('mgmt.package_ref') }}</th><th></th></tr></thead>
            <tbody>
            @foreach ($catalog as $c)
                <tr wire:key="cat{{ $c->id }}"><td>{{ $c->name }}</td><td><span class="badge bg-info-subtle text-info">{{ $c->manager }}</span></td><td class="rd-mono">{{ $c->package_ref }}</td>
                    <td class="text-end">@if ($isAdmin)<a href="#" class="text-danger" wire:click.prevent="deleteCatalog({{ $c->id }})" wire:confirm="{{ __('mgmt.confirm') }}?"><i class="ri-delete-bin-line"></i></a>@endif</td></tr>
            @endforeach
            @if ($isAdmin)
                <tr><td><input class="form-control form-control-sm" wire:model="catName" placeholder="Notepad++">@error('catName')<div class="text-danger fs-12">{{ $message }}</div>@enderror</td>
                    <td><select class="form-select form-select-sm" wire:model="catManager">@foreach (\App\Models\MgmtCatalogEntry::MANAGERS as $m)<option>{{ $m }}</option>@endforeach</select></td>
                    <td><input class="form-control form-control-sm rd-mono" wire:model="catRef" placeholder="Notepad++.Notepad++">@error('catRef')<div class="text-danger fs-12">{{ $message }}</div>@enderror</td>
                    <td><button class="btn btn-sm btn-outline-light" wire:click="addCatalog"><i class="ri-add-line"></i>{{ __('mgmt.add') }}</button></td></tr>
            @endif
            </tbody></table></div>
    </div>

    @if ($showUpload)
        <div class="modal fade show d-block" tabindex="-1" role="dialog" aria-modal="true" style="background: rgba(0,0,0,.6);" wire:keydown.escape="$set('showUpload', false)">
            <div class="modal-dialog modal-lg modal-dialog-centered"><div class="modal-content">
                <form wire:submit="savePackage">
                    <div class="modal-header"><h5 class="modal-title">{{ __('mgmt.upload_package') }}</h5><button type="button" class="btn-close" aria-label="{{ __('mgmt.close') }}" wire:click="$set('showUpload', false)"></button></div>
                    <div class="modal-body">
                        <label class="form-label">{{ __('mgmt.installer_file') }} <span class="text-muted fs-12">({{ __('mgmt.max_size', ['mb' => $maxMb]) }})</span></label>
                        @include('livewire.mgmt.partials.chunk-upload', ['purpose' => 'package', 'model' => 'uploadToken'])
                        @error('uploadToken')<div class="text-danger fs-13">{{ $message }}</div>@enderror
                        <div class="row g-2 mt-1">
                            <div class="col-md-6"><label class="form-label">{{ __('mgmt.name') }}</label><input class="form-control" wire:model="name" required>@error('name')<div class="text-danger fs-12">{{ $message }}</div>@enderror</div>
                            <div class="col-md-6"><label class="form-label">{{ __('mgmt.version') }}</label><input class="form-control" wire:model="version"></div>
                            <div class="col-4"><label class="form-label">{{ __('mgmt.kind') }}</label><select class="form-select" wire:model.live="kind">@foreach (\App\Models\MgmtPackage::KINDS as $k)<option>{{ $k }}</option>@endforeach</select></div>
                            <div class="col-4"><label class="form-label">{{ __('mgmt.platform') }}</label><select class="form-select" wire:model="platform">@foreach (\App\Models\MgmtPackage::PLATFORMS as $k)<option>{{ $k }}</option>@endforeach</select></div>
                            <div class="col-4"><label class="form-label">{{ __('mgmt.arch') }}</label><select class="form-select" wire:model="arch">@foreach (\App\Models\MgmtPackage::ARCHES as $k)<option>{{ $k }}</option>@endforeach</select></div>
                            <div class="col-12"><label class="form-label">{{ __('mgmt.silent_args') }}</label><input class="form-control rd-mono" wire:model="silentArgs" placeholder="/qn /norestart"></div>
                            <div class="col-md-4"><label class="form-label">{{ __('mgmt.uninstall_recipe') }}</label><select class="form-select" wire:model="uninstallType"><option value="">{{ __('mgmt.none') }}</option><option value="product_code">MSI product code</option><option value="uninstall_cmd">{{ __('mgmt.uninstall_cmd') }}</option><option value="pkg_id">{{ __('mgmt.pkg_id') }}</option><option value="app_path">{{ __('mgmt.app_path') }}</option></select></div>
                            <div class="col-md-8"><label class="form-label">&nbsp;</label><input class="form-control rd-mono" wire:model="uninstallValue" placeholder="{23170F69-40C1-2702-2409-000001000000}">@error('uninstallValue')<div class="text-danger fs-12">{{ $message }}</div>@enderror</div>
                            <div class="col-md-4"><label class="form-label">{{ __('mgmt.detect_rule') }}</label><select class="form-select" wire:model="detectType"><option value="">{{ __('mgmt.none') }}</option><option value="display_name">{{ __('mgmt.detect_display_name') }}</option><option value="file">{{ __('mgmt.detect_file') }}</option><option value="product_code">MSI product code</option><option value="pkg_id">{{ __('mgmt.pkg_id') }}</option></select></div>
                            <div class="col-md-8"><label class="form-label">&nbsp;</label><input class="form-control rd-mono" wire:model="detectValue"></div>
                            <div class="col-12"><label class="form-label">{{ __('mgmt.notes') }}</label><textarea class="form-control" rows="2" wire:model="notes"></textarea></div>
                        </div>
                        <div class="form-text mt-2">{{ __('mgmt.sha_computed_hint') }}</div>
                    </div>
                    <div class="modal-footer"><button type="button" class="btn btn-light" wire:click="$set('showUpload', false)">{{ __('mgmt.cancel') }}</button><button class="btn btn-primary" @disabled($uploadToken === '')>{{ __('mgmt.save') }}</button></div>
                </form>
            </div></div>
        </div>
    @endif

    @if ($deployPkg)
        <div class="modal fade show d-block" tabindex="-1" role="dialog" aria-modal="true" style="background: rgba(0,0,0,.6);" wire:keydown.escape="closeDeploy">
            <div class="modal-dialog modal-lg modal-dialog-centered"><div class="modal-content">
                <form wire:submit="deploy">
                    <div class="modal-header"><h5 class="modal-title">{{ __('mgmt.deploy') }} {{ $deployPkg->label() }} <span class="text-muted fs-13">({{ $deployPkg->platform }})</span></h5><button type="button" class="btn-close" aria-label="{{ __('mgmt.close') }}" wire:click="closeDeploy"></button></div>
                    <div class="modal-body">
                        <div class="btn-group mb-3" role="group">
                            <input type="radio" class="btn-check" id="dt-dev" value="devices" wire:model.live="deployTarget"><label class="btn btn-outline-light btn-sm" for="dt-dev">{{ __('mgmt.selected_devices') }}</label>
                            @if ($isAdmin)<input type="radio" class="btn-check" id="dt-grp" value="group" wire:model.live="deployTarget"><label class="btn btn-outline-light btn-sm" for="dt-grp">{{ __('mgmt.whole_group') }} <span class="badge bg-danger-subtle text-danger">{{ __('mgmt.admin_step_up') }}</span></label>@endif
                        </div>
                        @if ($deployTarget === 'group')
                            <select class="form-select" wire:model="deployGroup"><option value="0">{{ __('mgmt.choose') }}</option>@foreach ($groups as $g)<option value="{{ $g->id }}">{{ $g->name }}</option>@endforeach</select>
                        @else
                            <div style="max-height:280px;overflow:auto" class="border rounded p-2">
                                @forelse ($deployCandidates as $d)
                                    <div class="form-check"><input class="form-check-input" type="checkbox" value="{{ $d->id }}" id="dd{{ $d->id }}" wire:model="deployDevices">
                                        <label class="form-check-label" for="dd{{ $d->id }}">{{ $d->alias ?: $d->hostname }} <span class="text-muted">{{ $d->rustdesk_id }}</span> @if ($d->isOnline())<span class="badge bg-success-subtle text-success">{{ __('mgmt.online') }}</span>@endif</label></div>
                                @empty
                                    <span class="text-muted">{{ __('mgmt.no_matching_devices') }}</span>
                                @endforelse
                            </div>
                        @endif
                        <label class="form-label mt-3">{{ __('mgmt.canary') }}</label>
                        <input type="number" min="0" class="form-control" style="max-width:120px" wire:model="canary">
                        <div class="form-text">{{ __('mgmt.canary_hint') }}</div>
                    </div>
                    <div class="modal-footer"><button type="button" class="btn btn-light" wire:click="closeDeploy">{{ __('mgmt.cancel') }}</button><button class="btn btn-primary">{{ __('mgmt.deploy') }}</button></div>
                </form>
            </div></div>
        </div>
    @endif
    @include('livewire.mgmt.partials.step-up-modal')
</div>
