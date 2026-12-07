<?php

// Modified by GIA Consulting: GIA RD multi-tenancy phase 3, tenant custom roles. Create-table only.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A role a client admin defines for ITS tenant's users. Never the
        // upstream `roles` table. The stored levels are advisory only: they are
        // clamped against the client admin's own rights when saved AND every
        // time they are evaluated (App\Services\Tenants\TenantContext).
        Schema::create('gia_tenant_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('gia_tenants')->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('description', 255)->nullable();
            $table->text('console_levels');   // JSON: upstream Permissions vocabulary, none|r|rw
            $table->text('mgmt_levels');      // JSON: manage|scripts|software => none|viewer|operator|admin
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gia_tenant_roles');
    }
};
