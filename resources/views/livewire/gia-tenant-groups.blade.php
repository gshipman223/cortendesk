{{-- Modified by GIA Consulting: GIA RD multi-tenancy phase 2, a tenant's sub-group tree (indented, GroupList styling). --}}
<div>
    @if ($flash)<div class="alert alert-success py-2">{{ $flash }}</div>@endif
    @if ($error && $form === '')<div class="alert alert-danger py-2">{{ $error }}</div>@endif

    <div class="card">
        <ul class="nav nav-tabs nav-bordered rd-tabbar">
            <li class="nav-item">
                <a href="javascript:void(0);" class="nav-link {{ $tab === 'device' ? 'active' : '' }}" wire:click="setTab('device')">
                    <i class="ri-computer-line me-1"></i>{{ __('groups.device_groups') }}
                </a>
            </li>
            <li class="nav-item">
                <a href="javascript:void(0);" class="nav-link {{ $tab === 'user' ? 'active' : '' }}" wire:click="setTab('user')">
                    <i class="ri-group-line me-1"></i>{{ __('groups.user_groups') }}
                </a>
            </li>
        </ul>

        <div class="rd-toolbar">
            <div>
                <h4 class="header-title">{{ __('gia_tenants.tree_title', ['tenant' => $tenant->name]) }}</h4>
                <p class="rd-card-sub mb-0">{{ __('gia_tenants.tree_hint', ['max' => $maxDepth]) }}</p>
            </div>
            <div class="rd-toolbar-actions">
                @if ($tab === 'device' && $canMoveDevices)
                    <button type="button" class="btn btn-light" wire:click="startMoveDevice"><i class="ri-drag-move-line"></i>{{ __('gia_tenants.move_device') }}</button>
                @elseif ($tab === 'user' && $canMoveUsers)
                    <button type="button" class="btn btn-light" wire:click="startMoveUser"><i class="ri-drag-move-line"></i>{{ __('gia_tenants.move_user') }}</button>
                @endif
            </div>
        </div>

        <div class="table-responsive">
            <table class="table table-hover table-centered mb-0">
                <thead>
                <tr>
                    <th>{{ __('common.name') }}</th>
                    <th>{{ __('common.note') }}</th>
                    <th>{{ $tab === 'user' ? __('common.users') : __('common.devices') }}</th>
                    <th class="text-end">{{ __('common.action') }}</th>
                </tr>
                </thead>
                <tbody>
                @forelse ($tree as $g)
                    <tr wire:key="gt-{{ $tab }}-{{ $g['id'] }}">
                        <td class="fw-semibold">
                            <span style="display:inline-block;width:{{ $g['depth'] * 1.25 }}rem"></span>
                            @if ($g['root'])
                                <i class="ri-building-line text-primary me-1"></i>
                            @else
                                <i class="ri-corner-down-right-line text-muted me-1"></i>
                            @endif
                            {{ $g['name'] }}
                            @if ($g['root'])<span class="badge bg-primary-subtle text-primary ms-1">{{ __('gia_tenants.root') }}</span>@endif
                        </td>
                        <td>{{ $g['note'] ?: '—' }}</td>
                        <td><span class="badge bg-secondary-subtle text-secondary">{{ $g['count'] }}</span></td>
                        <td class="text-end rd-rowact text-nowrap">
                            @if ($canWrite)
                                @if ($g['depth'] < $maxDepth)
                                    <a href="javascript:void(0);" class="rd-act me-2" wire:click="startCreate({{ $g['id'] }})">{{ __('gia_tenants.add_sub_group') }}</a>
                                @endif
                                @unless ($g['root'])
                                    <a href="javascript:void(0);" class="rd-act me-2" wire:click="startRename({{ $g['id'] }})">{{ __('gia_tenants.rename') }}</a>
                                    <a href="javascript:void(0);" class="rd-act me-2" wire:click="startMove({{ $g['id'] }})">{{ __('gia_tenants.move') }}</a>
                                    <a href="javascript:void(0);" class="text-danger" wire:click="deleteGroup({{ $g['id'] }})"
                                       wire:confirm="{{ __('gia_tenants.delete_group_confirm') }}">{{ __('common.delete') }}</a>
                                @endunless
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="rd-empty-cell text-muted">{{ __('gia_tenants.tree_empty') }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if ($form !== '')
        <div class="modal fade show d-block" tabindex="-1" role="dialog" aria-modal="true" wire:keydown.escape="closeForm">
            <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
                <div class="modal-content">
                    <form wire:submit="submit">
                        <div class="modal-header">
                            <h5 class="modal-title">{{ match ($form) {
                                'create' => __('gia_tenants.form_create'),
                                'rename' => __('gia_tenants.form_rename'),
                                'move' => __('gia_tenants.form_move'),
                                'moveDevice' => __('gia_tenants.form_move_device'),
                                default => __('gia_tenants.form_move_user'),
                            } }}</h5>
                            <button type="button" class="btn-close" wire:click="closeForm" aria-label="{{ __('common.close') }}"></button>
                        </div>
                        <div class="modal-body">
                            @if ($error)<div class="alert alert-danger py-2">{{ $error }}</div>@endif

                            @if (in_array($form, ['create', 'rename'], true))
                                @if ($form === 'create')
                                    <p class="text-muted fs-13">{{ __('gia_tenants.parent') }}: <span class="fw-semibold">{{ collect($tree)->firstWhere('id', $parentId)['name'] ?? '—' }}</span></p>
                                @endif
                                <div class="mb-3">
                                    <label class="form-label" for="gt-name">{{ __('common.name') }} <span class="text-danger">*</span></label>
                                    <input type="text" id="gt-name" class="form-control" wire:model="name" autocomplete="off">
                                </div>
                                <div class="mb-0">
                                    <label class="form-label" for="gt-note">{{ __('common.note') }}</label>
                                    <textarea id="gt-note" rows="2" class="form-control" wire:model="note"></textarea>
                                </div>
                            @endif

                            @if ($form === 'moveDevice')
                                <div class="mb-3">
                                    <label class="form-label" for="gt-member">{{ __('common.devices') }}</label>
                                    <select id="gt-member" class="form-select" wire:model="memberId">
                                        <option value="0">{{ __('gia_tenants.pick') }}</option>
                                        @foreach ($devices as $d)
                                            <option value="{{ $d->id }}">{{ $d->alias ?: $d->hostname }} ({{ $d->rustdesk_id }})</option>
                                        @endforeach
                                    </select>
                                </div>
                            @elseif ($form === 'moveUser')
                                <div class="mb-3">
                                    <label class="form-label" for="gt-member">{{ __('common.users') }}</label>
                                    <select id="gt-member" class="form-select" wire:model="memberId">
                                        <option value="0">{{ __('gia_tenants.pick') }}</option>
                                        @foreach ($users as $u)
                                            <option value="{{ $u->id }}">{{ $u->username }}{{ $u->name ? ' — '.$u->name : '' }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            @endif

                            @if (in_array($form, ['move', 'moveDevice', 'moveUser'], true))
                                <label class="form-label" for="gt-parent">{{ $form === 'move' ? __('gia_tenants.new_parent') : __('gia_tenants.target_group') }}</label>
                                <select id="gt-parent" class="form-select" wire:model="parentId">
                                    <option value="0">{{ __('gia_tenants.pick') }}</option>
                                    @foreach ($tree as $g)
                                        @continue($form === 'move' && $g['id'] === $targetId)
                                        <option value="{{ $g['id'] }}">{{ str_repeat('— ', $g['depth']) }}{{ $g['name'] }}</option>
                                    @endforeach
                                </select>
                            @endif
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
