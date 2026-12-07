{{-- Modified by GIA Consulting: GIA RD multi-tenancy, a client admin's own tenant. --}}
@extends('layouts.app')

@section('title', $tenant->name)
@section('subtitle', __('gia_tenants.my_tenant'))

@section('content')
    <div class="card">
        <div class="rd-toolbar"><div class="me-auto"><h5 class="mb-0">{{ $tenant->name }}</h5><span class="fs-13 text-muted">{{ \App\Services\Tenants\TenantContext::get()->isRoleHolder() ? __('gia_tenants.my_tenant_hint_role') : __('gia_tenants.my_tenant_hint') }}</span></div></div>
        <div class="card-body">
            <div class="row g-3">
                @foreach ([
                    'devices' => ['ri-computer-line', __('gia_tenants.count_devices')],
                    'users' => ['ri-user-line', __('gia_tenants.count_users')],
                    'device_groups' => ['ri-folder-line', __('gia_tenants.count_device_groups')],
                    'admins' => ['ri-shield-user-line', __('gia_tenants.count_admins')],
                ] as $k => [$icon, $label])
                    <div class="col-6 col-md-3"><div class="border rounded p-3"><div class="text-muted fs-13"><i class="{{ $icon }} me-1"></i>{{ $label }}</div><div class="fs-3 fw-semibold">{{ $counts[$k] }}</div></div></div>
                @endforeach
            </div>
            <div class="mt-3 d-flex flex-wrap gap-2">
                @php $giaCtx = \App\Services\Tenants\TenantContext::get(); @endphp
                @if ($giaCtx->allows('group', 'r'))
                    <a href="{{ route('gia.tenant-groups') }}" class="btn btn-light"><i class="ri-node-tree me-1"></i>{{ __('gia_tenants.tree_nav') }}</a>
                @endif
                @if ($giaCtx->isClientAdminSession())
                    <a href="{{ route('gia.tenant-roles') }}" class="btn btn-light"><i class="ri-shield-keyhole-line me-1"></i>{{ __('gia_tenants.roles_title') }}</a>
                @endif
                <a href="{{ route('devices') }}" class="btn btn-light"><i class="ri-computer-line me-1"></i>{{ __('common.devices') }}</a>
                @if ($giaCtx->allows('user', 'r'))
                    <a href="{{ route('users') }}" class="btn btn-light"><i class="ri-user-settings-line me-1"></i>{{ __('common.users') }}</a>
                @endif
                @if (\App\Services\Mgmt\Access::any(auth()->user()))
                    <a href="{{ route('mgmt.jobs') }}" class="btn btn-light"><i class="ri-list-check-3 me-1"></i>{{ __('mgmt.nav_jobs') }}</a>
                @endif
                <a href="{{ route('downloads.index') }}" class="btn btn-light"><i class="ri-download-cloud-line me-1"></i>{{ __('gia_tenants.downloads') }}</a>
            </div>
        </div>
    </div>
@endsection
