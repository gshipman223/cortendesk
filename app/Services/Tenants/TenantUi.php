<?php

// Modified by GIA Consulting: GIA RD multi-tenancy (client admins), phase 1.

namespace App\Services\Tenants;

use App\Services\ServerLink;
use Illuminate\View\View;

/**
 * View composers (no upstream or overlaid view is edited):
 *
 *  - layouts.app: pushes onto the layout's `scripts` stack a small tenant
 *    badge for client admins, and for super-admins a "Tenants" entry added to
 *    the sidebar. Production overlays the sidebar, so the entry is inserted
 *    client-side instead of editing it; the page itself is admin-gated.
 *    (The sidebar already hides Settings, Strategies, Roles, Diagnostics and
 *    Client downloads from a client admin: it asks consoleAllows().)
 *  - webclient: a client admin's signal ticket is bound to the one tenant
 *    device the page was opened for (cdw2, like share links), instead of the
 *    any-device cdw1 ticket.
 */
final class TenantUi
{
    public function layout(View $view): void
    {
        $user = auth()->user();
        if ($user === null) {
            return;
        }
        $ctx = TenantContext::get();
        $html = null;
        if ($ctx->active() && $ctx->tenant() !== null) {
            $html = view('gia-tenants.partials.badge', ['tenant' => $ctx->tenant()])->render();
        } elseif ($user->is_admin) {
            $html = view('gia-tenants.partials.admin-nav')->render();
        }
        if ($html !== null) {
            $view->getFactory()->startPush('scripts', $html);
        }
    }

    public function webclient(View $view): void
    {
        $ctx = TenantContext::get();
        if (! $ctx->active() || ! ServerLink::configured()) {
            return;
        }
        $peer = (string) ($view->getData()['peerId'] ?? '');
        if (! $ctx->ownsRustdeskId($peer)) {
            $view->with('signalToken', '');

            return;
        }
        $signed = 'cdw2.'.(time() + ServerLink::SHARE_TICKET_TTL_SECONDS * 12).'.'.$peer.'.web-'.$ctx->actor()?->id;
        $view->with('signalToken', $signed.'.'.hash_hmac('sha256', $signed, ServerLink::secret()));
    }
}
