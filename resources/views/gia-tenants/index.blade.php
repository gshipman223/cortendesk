{{-- Modified by GIA Consulting: GIA RD multi-tenancy, Tenants page (super-admins). --}}
@extends('layouts.app')

@section('title', __('gia_tenants.page_title'))
@section('subtitle', __('common.manage'))

@section('content')
    @livewire(App\Livewire\GiaTenants::class)
@endsection
