{{-- Modified by GIA Consulting: GIA RD multi-tenancy, client-admin tenant badge (pushed by App\Services\Tenants\TenantUi). --}}
<a href="{{ route('gia.my-tenant') }}" id="gia-tenant-badge" class="badge bg-primary-subtle text-primary border border-primary-subtle"
   style="position:fixed;right:1rem;bottom:1rem;z-index:1050;font-size:.8rem;padding:.45rem .7rem;text-decoration:none"
   title="{{ __('gia_tenants.badge_title') }}"><i class="ri-building-line me-1"></i>{{ $tenant->name }}</a>
<script>
    // Cosmetic only (the server refuses these routes): drop sidebar links a client admin cannot use.
    (function () {
        var hide = function () {
            document.querySelectorAll('.rd-nav a[href$="/webclient"]').forEach(function (a) { var li = a.closest('li'); if (li) li.remove(); });
        };
        hide(); document.addEventListener('livewire:navigated', hide);
    })();
</script>
