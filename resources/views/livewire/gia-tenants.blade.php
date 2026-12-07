{{-- Modified by GIA Consulting: GIA RD multi-tenancy, Tenants page (super-admins). --}}
<div>
    @if ($flash)<div class="alert alert-success py-2">{{ $flash }}</div>@endif
    @if ($error)<div class="alert alert-danger py-2">{{ $error }}</div>@endif

    <div class="card">
        <div class="rd-toolbar">
            <div class="me-auto"><h5 class="mb-0">{{ __('gia_tenants.page_title') }}</h5><span class="fs-13 text-muted">{{ __('gia_tenants.page_hint') }}</span></div>
            <form class="d-flex gap-2" wire:submit="createTenant">
                <input class="form-control" style="max-width:220px" placeholder="{{ __('gia_tenants.name') }}" wire:model="newName">
                <input class="form-control" style="max-width:160px" placeholder="{{ __('gia_tenants.slug_optional') }}" wire:model="newSlug">
                <button class="btn btn-primary text-nowrap"><i class="ri-add-line me-1"></i>{{ __('gia_tenants.create') }}</button>
            </form>
        </div>
        @error('newName')<div class="text-danger fs-12 px-3">{{ $message }}</div>@enderror
        <div class="table-responsive"><table class="table table-hover table-centered mb-0">
            <thead><tr>
                <th>{{ __('gia_tenants.name') }}</th><th>{{ __('gia_tenants.count_devices') }}</th><th>{{ __('gia_tenants.count_users') }}</th>
                <th>{{ __('gia_tenants.root_groups') }}</th><th>{{ __('gia_tenants.client_admins') }}</th><th></th>
            </tr></thead>
            <tbody>
            @forelse ($tenants as $t)
                <tr wire:key="t{{ $t->id }}">
                    <td>
                        @if ($renaming === $t->id)
                            <form class="d-flex gap-1" wire:submit="saveRename"><input class="form-control form-control-sm" wire:model="renameName"><button class="btn btn-sm btn-primary">{{ __('mgmt.save') }}</button><button type="button" class="btn btn-sm btn-light" wire:click="cancel">{{ __('mgmt.cancel') }}</button></form>
                        @else
                            <span class="fw-semibold">{{ $t->name }}</span> <span class="fs-12 text-muted rd-mono">{{ $t->slug }}</span>
                        @endif
                    </td>
                    <td>{{ $counts[$t->id]['devices'] }}</td>
                    <td>{{ $counts[$t->id]['users'] }}</td>
                    <td class="fs-12">
                        <a href="{{ route('devices') }}?group={{ $t->root_device_group_id }}">{{ $t->rootDeviceGroup?->name }}</a><br>
                        <span class="text-muted">{{ $t->rootUserGroup?->name }}</span>
                    </td>
                    <td>
                        @foreach ($admins->get($t->id, collect()) as $a)
                            <span class="badge bg-primary-subtle text-primary me-1">{{ $a->username }}@unless ($a->is_active) ({{ __('gia_tenants.disabled') }})@endunless
                                <a href="#" class="text-danger ms-1" wire:click.prevent="removeAdmin({{ $t->id }}, {{ $a->id }})" wire:confirm="{{ __('gia_tenants.remove_confirm', ['user' => $a->username]) }}" title="{{ __('gia_tenants.remove') }}"><i class="ri-close-line"></i></a>
                            </span>
                        @endforeach
                    </td>
                    <td class="text-end text-nowrap">
                        <a href="#" class="rd-iconbtn" wire:click.prevent="startRename({{ $t->id }})" title="{{ __('gia_tenants.rename') }}"><i class="ri-pencil-line"></i></a>
                        <a href="#" class="rd-iconbtn" wire:click.prevent="startAppoint({{ $t->id }})" title="{{ __('gia_tenants.appoint') }}"><i class="ri-user-add-line"></i></a>
                        <a href="#" class="rd-iconbtn {{ $treeFor === $t->id ? 'text-primary' : '' }}" wire:click.prevent="showTree({{ $t->id }})" title="{{ __('gia_tenants.show_tree') }}"><i class="ri-node-tree"></i></a>
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="text-muted rd-empty-cell">{{ __('gia_tenants.none') }}</td></tr>
            @endforelse
            </tbody></table></div>
        <div class="card-body fs-13 text-muted">{{ __('gia_tenants.membership_hint') }}</div>
    </div>

    @if ($treeTenant)
        <div class="card" wire:key="tree-{{ $treeTenant->id }}">
            <div class="rd-toolbar"><div class="me-auto"><h5 class="mb-0">{{ __('gia_tenants.tree_title', ['tenant' => $treeTenant->name]) }}</h5>
                <span class="fs-13 text-muted">{{ __('gia_tenants.tree_admin_hint', ['roles' => $roleCounts[$treeTenant->id] ?? 0]) }}</span></div></div>
            <div class="card-body"><div class="row g-3">
                @foreach (['device' => __('groups.device_groups'), 'user' => __('groups.user_groups')] as $kind => $label)
                    <div class="col-md-6">
                        <h6>{{ $label }}</h6>
                        <ul class="list-unstyled mb-0">
                            @foreach ($trees[$kind] as $g)
                                <li style="padding-left:{{ $g['depth'] * 1.25 }}rem">
                                    <i class="{{ $g['root'] ? 'ri-building-line text-primary' : 'ri-corner-down-right-line text-muted' }} me-1"></i>{{ $g['name'] }}
                                    <span class="badge bg-secondary-subtle text-secondary ms-1">{{ $g['count'] }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
            </div></div>
        </div>
    @endif

    @if ($appointFor)
        <div class="modal fade show d-block" tabindex="-1" role="dialog" aria-modal="true" style="background: rgba(0,0,0,.6);" wire:keydown.escape="cancel">
            <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
                <form wire:submit="appoint">
                    <div class="modal-header"><h5 class="modal-title">{{ __('gia_tenants.appoint') }}</h5><button type="button" class="btn-close" wire:click="cancel"></button></div>
                    <div class="modal-body">
                        @if ($error)<div class="alert alert-danger py-2">{{ $error }}</div>@endif
                        <div class="btn-group mb-3" role="group">
                            <button type="button" class="btn btn-sm {{ $appointMode === 'existing' ? 'btn-primary' : 'btn-light' }}" wire:click="$set('appointMode', 'existing')">{{ __('gia_tenants.existing_user') }}</button>
                            <button type="button" class="btn btn-sm {{ $appointMode === 'new' ? 'btn-primary' : 'btn-light' }}" wire:click="$set('appointMode', 'new')">{{ __('gia_tenants.new_user') }}</button>
                        </div>
                        @if ($appointMode === 'existing')
                            <select class="form-select" wire:model="appointUserId">
                                <option value="0">{{ __('gia_tenants.pick_user') }}</option>
                                @foreach ($candidates as $u)<option value="{{ $u->id }}">{{ $u->username }}{{ $u->name ? ' — '.$u->name : '' }}</option>@endforeach
                            </select>
                            @error('appointUserId')<div class="text-danger fs-12">{{ $message }}</div>@enderror
                            <div class="form-text">{{ __('gia_tenants.appoint_hint') }}</div>
                        @else
                            <div class="row g-2">
                                <div class="col-md-6"><label class="form-label">{{ __('gia_tenants.username') }}</label><input class="form-control" wire:model="nuUsername" autocomplete="off">@error('nuUsername')<div class="text-danger fs-12">{{ $message }}</div>@enderror</div>
                                <div class="col-md-6"><label class="form-label">{{ __('gia_tenants.full_name') }}</label><input class="form-control" wire:model="nuName"></div>
                                <div class="col-md-6"><label class="form-label">{{ __('gia_tenants.email') }}</label><input type="email" class="form-control" wire:model="nuEmail">@error('nuEmail')<div class="text-danger fs-12">{{ $message }}</div>@enderror</div>
                                <div class="col-md-6"><label class="form-label">{{ __('gia_tenants.password') }}</label><input type="password" class="form-control" wire:model="nuPassword" autocomplete="new-password">@error('nuPassword')<div class="text-danger fs-12">{{ $message }}</div>@enderror</div>
                            </div>
                        @endif
                    </div>
                    <div class="modal-footer"><button type="button" class="btn btn-light" wire:click="cancel">{{ __('mgmt.cancel') }}</button><button class="btn btn-primary">{{ __('gia_tenants.appoint') }}</button></div>
                </form>
            </div></div>
        </div>
    @endif
</div>
