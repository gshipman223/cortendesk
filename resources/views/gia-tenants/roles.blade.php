{{-- Modified by GIA Consulting: GIA RD multi-tenancy phase 3, tenant custom roles. --}}
@extends('layouts.app')

@section('title', __('gia_tenants.roles_title'))
@section('subtitle', __('gia_tenants.my_tenant'))

@section('content')
    @livewire(App\Livewire\GiaTenantRoles::class)
@endsection
