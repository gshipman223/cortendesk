{{-- Modified by GIA Consulting: what each management level allows (mirrors App\Services\Mgmt\Actions::TABLE). --}}
<table class="table table-sm mt-2 mb-0 fs-12">
    <thead><tr><th>{{ __('mgmt.area') }}</th><th>{{ __('mgmt.level_viewer') }}</th><th>{{ __('mgmt.level_operator') }}</th><th>{{ __('mgmt.level_admin') }}</th></tr></thead>
    <tbody>
        <tr><td>{{ __('mgmt.resource_manage') }}</td><td>{{ __('mgmt.perm_manage_viewer') }}</td><td>{{ __('mgmt.perm_manage_operator') }}</td><td>{{ __('mgmt.perm_manage_admin') }}</td></tr>
        <tr><td>{{ __('mgmt.resource_scripts') }}</td><td>{{ __('mgmt.perm_scripts_viewer') }}</td><td>{{ __('mgmt.perm_scripts_operator') }}</td><td>{{ __('mgmt.perm_scripts_admin') }}</td></tr>
        <tr><td>{{ __('mgmt.resource_software') }}</td><td>{{ __('mgmt.perm_software_viewer') }}</td><td>{{ __('mgmt.perm_software_operator') }}</td><td>{{ __('mgmt.perm_software_admin') }}</td></tr>
    </tbody>
</table>
