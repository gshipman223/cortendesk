<?php

// Modified by GIA Consulting: GIA RD multi-tenancy (client admins), phase 1.

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * A tenant (client). Groups stay upstream device_groups / user_groups rows;
 * gia_tenant_device_groups / gia_tenant_user_groups add ownership, and
 * gia_tenant_admins names the client admins. See docs/gia/TENANTS.md.
 */
class GiaTenant extends Model
{
    protected $table = 'gia_tenants';

    protected $fillable = ['name', 'slug', 'root_user_group_id', 'root_device_group_id', 'created_by'];

    public function rootUserGroup(): BelongsTo
    {
        return $this->belongsTo(UserGroup::class, 'root_user_group_id');
    }

    public function rootDeviceGroup(): BelongsTo
    {
        return $this->belongsTo(DeviceGroup::class, 'root_device_group_id');
    }

    /** @return array<int,int> */
    public function deviceGroupIds(): array
    {
        return DB::table('gia_tenant_device_groups')->where('tenant_id', $this->id)
            ->pluck('device_group_id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return array<int,int> */
    public function userGroupIds(): array
    {
        return DB::table('gia_tenant_user_groups')->where('tenant_id', $this->id)
            ->pluck('user_group_id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return array<int,int> */
    public function adminIds(): array
    {
        return DB::table('gia_tenant_admins')->where('tenant_id', $this->id)
            ->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }
}
