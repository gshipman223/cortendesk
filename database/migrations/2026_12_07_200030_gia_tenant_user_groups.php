<?php

// Modified by GIA Consulting: GIA RD multi-tenancy, user-group ownership. Create-table only.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A user is in tenant T iff it is a member (user_group_user) of a group
        // owned by T here, or T's client admin. parent_id is reserved for phase 2.
        Schema::create('gia_tenant_user_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_group_id')->unique()->constrained('user_groups')->cascadeOnDelete();
            $table->foreignId('tenant_id')->constrained('gia_tenants')->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('user_groups')->nullOnDelete();
            $table->timestamps();
            $table->index('tenant_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gia_tenant_user_groups');
    }
};
