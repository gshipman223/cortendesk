<?php

// Modified by GIA Consulting: GIA RD multi-tenancy, client admins. Create-table only.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A user is client admin of at most one tenant. Their rights are
        // computed from this row (App\Services\Tenants\TenantContext), never
        // stored as upstream grants or roles.
        Schema::create('gia_tenant_admins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained('gia_tenants')->cascadeOnDelete();
            $table->foreignId('appointed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index('tenant_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gia_tenant_admins');
    }
};
