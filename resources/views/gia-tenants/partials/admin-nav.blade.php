{{-- Modified by GIA Consulting: GIA RD multi-tenancy, "Tenants" sidebar entry for super-admins
     (pushed by App\Services\Tenants\TenantUi; the sidebar itself is a branded overlay). --}}
<script>
    (function () {
        var add = function () {
            if (document.getElementById('gia-nav-tenants')) return;
            var users = document.querySelector('.rd-nav a[href$="/users"]');
            var item = users ? users.closest('li') : null;
            if (!item) return;
            var li = document.createElement('li');
            li.id = 'gia-nav-tenants';
            li.className = 'rd-nav-item' + (location.pathname.replace(/\/$/, '').endsWith('/tenants') ? ' rd-current' : '');
            var a = document.createElement('a');
            a.href = @json(route('gia.tenants'));
            a.className = 'rd-nav-link';
            a.innerHTML = '<i class="ri-building-line"></i><span> </span>';
            a.querySelector('span').textContent = ' ' + @json(__('gia_tenants.nav')) + ' ';
            li.appendChild(a);
            item.parentNode.insertBefore(li, item.nextSibling);
        };
        add(); document.addEventListener('livewire:navigated', add);
    })();
</script>
