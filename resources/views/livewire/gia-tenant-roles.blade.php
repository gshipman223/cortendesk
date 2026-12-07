{{-- Modified by GIA Consulting: GIA RD multi-tenancy phase 3, tenant custom roles (client admins only). --}}
<div>
    @if ($flash)<div class="alert alert-success py-2">{{ $flash }}</div>@endif
    @if ($error && ! $showRole && ! $showAssign)<div class="alert alert-danger py-2">{{ $error }}</div>@endif

    <div class="card">
        <div class="rd-toolbar">
            <div>
                <h4 class="header-title">{{ __('gia_tenants.roles_title') }}</h4>
                <p class="rd-card-sub mb-0">{{ __('gia_tenants.roles_hint') }}</p>
            </div>
            <div class="rd-toolbar-actions">
                <button type="button" class="btn btn-primary" wire:click="startCreate"><i class="ri-add-line"></i>{{ __('gia_tenants.new_role') }}</button>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table table-hover table-centered mb-0">
                <thead><tr>
                    <th>{{ __('common.name') }}</th>
                    <th>{{ __('gia_tenants.rights') }}</th>
                    <th>{{ __('gia_tenants.holders') }}</th>
                    <th class="text-end">{{ __('common.action') }}</th>
                </tr></thead>
                <tbody>
                @forelse ($roles as $r)
                    <tr wire:key="tr-{{ $r->id }}">
                        <td><span class="fw-semibold">{{ $r->name }}</span>@if ($r->description)<br><span class="fs-12 text-muted">{{ $r->description }}</span>@endif</td>
                        <td class="fs-12">
                            @foreach ($r->console as $res => $lvl)
                                @continue($lvl === 'none')
                                <span class="badge bg-primary-subtle text-primary me-1">{{ $resourceLabels[$res] ?? $res }}: {{ $levelLabels[$lvl] ?? $lvl }}</span>
                            @endforeach
                            @foreach ($r->mgmt as $res => $lvl)
                                @continue($lvl === 'none')
                                <span class="badge bg-info-subtle text-info me-1">RMM {{ $res }}: {{ $lvl }}</span>
                            @endforeach
                        </td>
                        <td><span class="badge bg-secondary-subtle text-secondary">{{ $r->holders }}</span></td>
                        <td class="text-end rd-rowact text-nowrap">
                            <a href="javascript:void(0);" class="rd-act me-2" wire:click="startEdit({{ $r->id }})">{{ __('common.edit') }}</a>
                            <a href="javascript:void(0);" class="text-danger" wire:click="deleteRole({{ $r->id }})" wire:confirm="{{ __('gia_tenants.delete_role_confirm') }}">{{ __('common.delete') }}</a>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="rd-empty-cell text-muted">{{ __('gia_tenants.no_roles') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="card">
        <div class="rd-toolbar">
            <div>
                <h4 class="header-title">{{ __('gia_tenants.assignments_title') }}</h4>
                <p class="rd-card-sub mb-0">{{ __('gia_tenants.assignments_hint') }}</p>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table table-hover table-centered mb-0">
                <thead><tr><th>{{ __('common.users') }}</th><th>{{ __('gia_tenants.role') }}</th><th>{{ __('gia_tenants.scope') }}</th><th class="text-end">{{ __('common.action') }}</th></tr></thead>
                <tbody>
                @forelse ($members as $u)
                    @php $a = $assignments[$u->id] ?? null; @endphp
                    <tr wire:key="ta-{{ $u->id }}">
                        <td>{{ $u->username }}@if ($u->name) <span class="text-muted fs-12">{{ $u->name }}</span>@endif</td>
                        <td>{{ $a ? ($roles->firstWhere('id', $a->role_id)->name ?? '—') : '—' }}</td>
                        <td class="fs-13">{{ $a && $a->scope_device_group_id ? (collect($groups)->firstWhere('id', (int) $a->scope_device_group_id)['name'] ?? '—') : ($a ? __('gia_tenants.whole_tenant') : '—') }}</td>
                        <td class="text-end rd-rowact text-nowrap">
                            <a href="javascript:void(0);" class="rd-act me-2" wire:click="startAssign({{ $u->id }})">{{ __('gia_tenants.assign') }}</a>
                            @if ($a)<a href="javascript:void(0);" class="text-danger" wire:click="unassign({{ $u->id }})">{{ __('gia_tenants.unassign') }}</a>@endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="rd-empty-cell text-muted">{{ __('gia_tenants.no_members') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if ($showRole)
        <div class="modal fade show d-block" tabindex="-1" role="dialog" aria-modal="true" wire:keydown.escape="closeForm">
            <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
                <div class="modal-content">
                    <form wire:submit="saveRole">
                        <div class="modal-header">
                            <h5 class="modal-title">{{ $editing ? __('gia_tenants.edit_role') : __('gia_tenants.new_role') }}</h5>
                            <button type="button" class="btn-close" wire:click="closeForm" aria-label="{{ __('common.close') }}"></button>
                        </div>
                        <div class="modal-body">
                            @if ($error)<div class="alert alert-danger py-2">{{ $error }}</div>@endif
                            <div class="row g-2 mb-3">
                                <div class="col-md-5"><label class="form-label">{{ __('common.name') }} <span class="text-danger">*</span></label><input class="form-control" wire:model="name" maxlength="80"></div>
                                <div class="col-md-7"><label class="form-label">{{ __('gia_tenants.description') }}</label><input class="form-control" wire:model="description" maxlength="255"></div>
                            </div>
                            <h6>{{ __('gia_tenants.console_rights') }}</h6>
                            <div class="row g-2 mb-3">
                                @foreach ($caps as $res => $allowed)
                                    <div class="col-md-6 d-flex align-items-center gap-2">
                                        <label class="form-label mb-0 flex-grow-1" for="tr-c-{{ $res }}">{{ $resourceLabels[$res] ?? $res }}</label>
                                        <select id="tr-c-{{ $res }}" class="form-select form-select-sm" style="max-width:10rem" wire:model="console.{{ $res }}" @disabled(count($allowed) === 1)>
                                            @foreach ($allowed as $lvl)<option value="{{ $lvl }}">{{ $levelLabels[$lvl] ?? $lvl }}</option>@endforeach
                                        </select>
                                    </div>
                                @endforeach
                            </div>
                            <h6>{{ __('gia_tenants.mgmt_rights') }}</h6>
                            <div class="row g-2">
                                @foreach (['manage' => __('gia_tenants.rmm_manage'), 'scripts' => __('gia_tenants.rmm_scripts'), 'software' => __('gia_tenants.rmm_software')] as $res => $resLabel)
                                    <div class="col-md-4">
                                        <label class="form-label" for="tr-m-{{ $res }}">{{ $resLabel }}</label>
                                        <select id="tr-m-{{ $res }}" class="form-select form-select-sm" wire:model="mgmt.{{ $res }}">
                                            @foreach ($mgmtLevels as $lvl)<option value="{{ $lvl }}">{{ $lvl }}</option>@endforeach
                                        </select>
                                    </div>
                                @endforeach
                            </div>
                            <p class="text-muted fs-12 mt-3 mb-0">{{ __('gia_tenants.role_cap_hint') }}</p>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-light" wire:click="closeForm">{{ __('common.cancel') }}</button>
                            <button type="submit" class="btn btn-primary">{{ __('mgmt.save') }}</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        <div class="modal-backdrop fade show"></div>
    @endif

    @if ($showAssign)
        <div class="modal fade show d-block" tabindex="-1" role="dialog" aria-modal="true" wire:keydown.escape="closeForm">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <form wire:submit="saveAssign">
                        <div class="modal-header">
                            <h5 class="modal-title">{{ __('gia_tenants.assign') }}: {{ $members->firstWhere('id', $assignUserId)?->username }}</h5>
                            <button type="button" class="btn-close" wire:click="closeForm" aria-label="{{ __('common.close') }}"></button>
                        </div>
                        <div class="modal-body">
                            @if ($error)<div class="alert alert-danger py-2">{{ $error }}</div>@endif
                            <label class="form-label" for="ta-role">{{ __('gia_tenants.role') }}</label>
                            <select id="ta-role" class="form-select mb-3" wire:model="assignRoleId">
                                <option value="0">{{ __('gia_tenants.pick') }}</option>
                                @foreach ($roles as $r)<option value="{{ $r->id }}">{{ $r->name }}</option>@endforeach
                            </select>
                            <label class="form-label" for="ta-scope">{{ __('gia_tenants.scope') }}</label>
                            <select id="ta-scope" class="form-select" wire:model="assignScope">
                                <option value="0">{{ __('gia_tenants.whole_tenant') }}</option>
                                @foreach ($groups as $g)<option value="{{ $g['id'] }}">{{ str_repeat('— ', $g['depth']) }}{{ $g['name'] }}</option>@endforeach
                            </select>
                            <div class="form-text">{{ __('gia_tenants.scope_hint') }}</div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-light" wire:click="closeForm">{{ __('common.cancel') }}</button>
                            <button type="submit" class="btn btn-primary">{{ __('mgmt.save') }}</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
        <div class="modal-backdrop fade show"></div>
    @endif
</div>
