<?php

// Modified by GIA Consulting: GIA RD multi-tenancy (client admins), phase 1. Create-table only.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A tenant (client). Its root user group and root device group are
        // ordinary upstream user_groups / device_groups rows created in the same
        // transaction (App\Services\Tenants\TenantManager::create).
        Schema::create('gia_tenants', function (Blueprint $table) {
            $table->id();
            $table->string('name', 160);
            $table->string('slug', 80)->unique();
            $table->foreignId('root_user_group_id')->unique()->constrained('user_groups')->restrictOnDelete();
            $table->foreignId('root_device_group_id')->unique()->constrained('device_groups')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gia_tenants');
    }
};
