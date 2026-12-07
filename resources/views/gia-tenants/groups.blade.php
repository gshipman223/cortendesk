{{-- Modified by GIA Consulting: GIA RD multi-tenancy phase 2, the tenant's sub-group tree. --}}
@extends('layouts.app')

@section('title', __('gia_tenants.tree_nav'))
@section('subtitle', __('gia_tenants.my_tenant'))

@section('content')
    @livewire(App\Livewire\GiaTenantGroups::class)
@endsection
