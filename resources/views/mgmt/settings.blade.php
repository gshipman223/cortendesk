{{-- Modified by GIA Consulting: GIA RD remote management page. --}}
@extends('layouts.app')

@section('title', __('mgmt.page_settings'))
@section('subtitle', __('mgmt.remote_management'))

@section('content')
    @include('mgmt.partials.nav')
    @livewire(App\Livewire\Mgmt\Settings::class)
@endsection
