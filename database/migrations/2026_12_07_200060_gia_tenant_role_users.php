<?php

// Modified by GIA Consulting: GIA RD multi-tenancy phase 3, tenant role assignments. Create-table only.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // At most one tenant role per user. An optional scope narrows the
        // holder's devices to one device-group subtree of the tenant. A role
        // in use cannot be deleted, and a device group that scopes an
        // assignment cannot be deleted (restrict): either would silently widen
        // or change what the holder reaches.
        Schema::create('gia_tenant_role_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained('gia_tenants')->cascadeOnDelete();
            $table->foreignId('role_id')->constrained('gia_tenant_roles')->restrictOnDelete();
            $table->foreignId('scope_device_group_id')->nullable()->constrained('device_groups')->restrictOnDelete();
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index('tenant_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gia_tenant_role_users');
    }
};
