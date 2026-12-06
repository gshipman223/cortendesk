<?php

// Modified by GIA Consulting: GIA RD remote management, device-page "Manage" tab hook.

namespace App\Services\Mgmt;

/**
 * Attributes for the DeviceDetail root element. Emitted from a single
 * expression echo because Livewire wraps any Blade or PHP conditional in
 * morph comment markers, which would land inside the tag.
 */
final class ManageTab
{
    public static function rootAttributes(): string
    {
        if (! Access::any(auth()->user())) {
            return 'x-data="{ mgmt: false }"';
        }

        return 'x-data="{ mgmt: window.location.hash === \'#manage\' }" x-bind:class="{ \'rd-mgmt-open\': mgmt }" '
            .'x-on:click="if ($event.target.closest(\'.rd-tabbar .nav-link:not(.rd-mgmt-link)\')) { mgmt = false; '
            .'if (window.location.hash === \'#manage\') history.replaceState(null, \'\', window.location.pathname + window.location.search) }"';
    }
}
