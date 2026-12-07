<?php

// Modified by GIA Consulting: GIA RD multi-tenancy, device-group ownership. Create-table only.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A device is in tenant T iff devices.device_group_id is a group owned
        // by T here. parent_id is reserved for phase 2 (nested sites).
        Schema::create('gia_tenant_device_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_group_id')->unique()->constrained('device_groups')->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained('gia_tenants')->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('device_groups')->nullOnDelete();
            $table->timestamps();
            $table->index('tenant_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gia_tenant_device_groups');
    }
};
