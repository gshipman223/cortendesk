<?php

// Modified by GIA Consulting: GIA RD remote management, email alerts.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Alert rules (global / device group / device) and the events they raise.
 * `open_key` is "rule:device" while an event is open and NULL once it clears,
 * so the unique index allows exactly one open event per (rule, device).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mgmt_alert_rules', function (Blueprint $table) {
            $table->id();
            $table->string('name', 160);
            $table->string('type', 32);
            $table->string('scope', 8)->default('global'); // global | group | device
            $table->foreignId('device_group_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('device_id')->nullable()->constrained()->cascadeOnDelete();
            $table->json('params')->nullable();
            $table->text('recipients')->nullable();
            $table->boolean('enabled')->default(true);
            $table->boolean('notify_recovery')->default(true);
            $table->boolean('digest')->default(false);
            $table->string('quiet_start', 5)->nullable();
            $table->string('quiet_end', 5)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('mgmt_alert_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rule_id')->constrained('mgmt_alert_rules')->cascadeOnDelete();
            $table->foreignId('device_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('type', 32);
            $table->string('state', 12)->default('open')->index(); // open | resolved
            $table->string('open_key', 64)->nullable()->unique();
            $table->string('value', 255)->nullable();
            $table->string('message', 500);
            $table->timestamp('opened_at')->useCurrent();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->timestamp('recovery_notified_at')->nullable();
            $table->boolean('notify_pending')->default(false);
            $table->timestamp('digest_sent_at')->nullable();
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamp('snoozed_until')->nullable();
            $table->timestamps();
            $table->index(['device_id', 'state']);
        });

        // Short rolling state for "sustained" rules (high CPU/RAM over N minutes).
        Schema::create('mgmt_alert_state', function (Blueprint $table) {
            $table->id();
            $table->foreignId('rule_id')->constrained('mgmt_alert_rules')->cascadeOnDelete();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->timestamp('breach_since')->nullable();
            $table->timestamps();
            $table->unique(['rule_id', 'device_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mgmt_alert_state');
        Schema::dropIfExists('mgmt_alert_events');
        Schema::dropIfExists('mgmt_alert_rules');
    }
};
