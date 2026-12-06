<?php

// Modified by GIA Consulting: GIA RD remote management (docs/gia/mgmt-protocol.md).

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A package-manager catalogue entry (pkgmgr.install / pkgmgr.uninstall, P3). */
class MgmtCatalogEntry extends Model
{
    public const MANAGERS = ['winget', 'choco', 'brew', 'apt', 'dnf'];

    protected $table = 'mgmt_catalog_entries';

    protected $guarded = ['id'];

    public function platform(): string
    {
        return match ($this->manager) {
            'winget', 'choco' => 'windows',
            'brew' => 'macos',
            default => 'linux',
        };
    }
}
