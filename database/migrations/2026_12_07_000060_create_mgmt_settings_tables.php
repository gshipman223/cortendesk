<?php

// Modified by GIA Consulting: GIA RD remote management settings, permissions, schedules.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mgmt_settings', function (Blueprint $table) {
            $table->string('key', 64)->primary();
            $table->text('value')->nullable();
            $table->timestamps();
        });

        // Management levels per delegated role (viewer | operator | admin);
        // a role with no row has none. Super-admins always have admin.
        Schema::create('mgmt_role_permissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->string('resource', 16); // manage | scripts | software
            $table->string('level', 16);
            $table->timestamps();
            $table->unique(['role_id', 'resource']);
        });

        Schema::create('mgmt_schedules', function (Blueprint $table) {
            $table->id();
            $table->string('name', 160);
            $table->string('action', 64);
            $table->json('params')->nullable();
            $table->json('device_ids')->nullable();
            $table->foreignId('device_group_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('frequency', 8)->default('once'); // once | daily | weekly
            $table->string('time', 5)->nullable();
            $table->unsignedTinyInteger('weekday')->nullable();
            $table->timestamp('next_run_at')->nullable()->index();
            $table->timestamp('last_run_at')->nullable();
            $table->boolean('enabled')->default(true);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mgmt_schedules');
        Schema::dropIfExists('mgmt_role_permissions');
        Schema::dropIfExists('mgmt_settings');
    }
};
