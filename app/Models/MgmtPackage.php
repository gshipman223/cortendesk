<?php

// Modified by GIA Consulting: GIA RD remote management (docs/gia/mgmt-protocol.md).

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An installer in the package library (spec §6 software.install, §8). */
class MgmtPackage extends Model
{
    public const KINDS = ['msi', 'exe', 'pkg', 'deb', 'rpm', 'dmg'];

    public const PLATFORMS = ['windows', 'macos', 'linux'];

    public const ARCHES = ['any', 'x86_64', 'aarch64'];

    protected $table = 'mgmt_packages';

    protected $guarded = ['id'];

    protected $hidden = ['storage_path'];

    protected function casts(): array
    {
        return ['uninstall' => 'array', 'detect' => 'array'];
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function label(): string
    {
        return trim($this->name.' '.$this->version);
    }
}
