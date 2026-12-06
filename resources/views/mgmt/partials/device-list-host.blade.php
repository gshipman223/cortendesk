{{-- Modified by GIA Consulting: hosts the single FleetActions component on the Devices screen. --}}
@if (\App\Services\Mgmt\Access::any(auth()->user()))
    @livewire(App\Livewire\Mgmt\FleetActions::class, [], key('mgmt-fleet-actions'))
@endif
