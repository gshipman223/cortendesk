<?php

// Modified by GIA Consulting: GIA RD remote management (docs/gia/mgmt-protocol.md §5).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mgmt_telemetry_latest', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('ts')->default(0);
            $table->string('agent_version', 64)->nullable();
            $table->string('os', 32)->nullable();
            $table->string('os_version', 128)->nullable();
            $table->string('arch', 32)->nullable();
            $table->string('hostname', 255)->nullable();
            $table->unsignedBigInteger('uptime')->nullable();
            $table->float('cpu_pct')->nullable();
            $table->unsignedSmallInteger('cpu_count')->nullable();
            $table->unsignedBigInteger('mem_total')->nullable();
            $table->unsignedBigInteger('mem_used')->nullable();
            $table->float('disk_min_free_pct')->nullable();
            $table->boolean('elevated')->default(false);
            $table->boolean('pending_reboot')->default(false);
            $table->boolean('mgmt_paused')->default(false);
            $table->json('data');
            $table->string('public_ip', 64)->nullable();
            $table->timestamp('received_at')->useCurrent();
            $table->timestamps();
        });

        Schema::create('mgmt_telemetry_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->timestamp('recorded_at')->useCurrent();
            $table->float('cpu_pct')->nullable();
            $table->float('mem_pct')->nullable();
            $table->float('disk_min_free_pct')->nullable();
            $table->index(['device_id', 'recorded_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mgmt_telemetry_history');
        Schema::dropIfExists('mgmt_telemetry_latest');
    }
};
