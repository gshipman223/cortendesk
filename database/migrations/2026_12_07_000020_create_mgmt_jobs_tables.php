<?php

// Modified by GIA Consulting: GIA RD remote management (docs/gia/mgmt-protocol.md §2, §3, §8).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Signed jobs and the batches that group them. `payload`/`sig` are the exact
 * bytes delivered (base64), so re-delivery is byte-identical. A held job
 * (canary rollout, schedule) has no payload until it is released.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mgmt_job_batches', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->string('action', 64);
            $table->json('params')->nullable();
            $table->string('label', 255)->nullable();
            $table->string('target', 255)->nullable();
            $table->foreignId('issuer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('issuer_name', 100)->nullable();
            $table->unsignedInteger('device_count')->default(0);
            $table->unsignedInteger('canary_count')->default(0);
            // null = no canary; pending | passed | failed
            $table->string('canary_state', 16)->nullable();
            $table->timestamps();
        });

        Schema::create('mgmt_jobs', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('mgmt_job_batches')->nullOnDelete();
            $table->string('action', 64);
            $table->json('params')->nullable();
            $table->string('params_hash', 64);
            $table->text('payload')->nullable();
            $table->string('sig', 100)->nullable();
            $table->string('kid', 16)->nullable();
            $table->string('state', 24)->default('queued')->index();
            $table->foreignId('issuer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('issuer_name', 100)->nullable();
            $table->unsignedInteger('ttl_seconds')->default(600);
            $table->dateTime('not_before')->nullable(); // DATETIME: held jobs use a far-future sentinel beyond TIMESTAMP's 2038 limit
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('last_report_at')->nullable();
            $table->integer('exit_code')->nullable();
            $table->string('reason', 255)->nullable();
            $table->mediumText('output')->nullable();
            $table->json('result')->nullable();
            $table->json('progress')->nullable();
            $table->unsignedInteger('deliveries')->default(0);
            $table->unsignedInteger('downloads')->default(0);
            $table->boolean('canary')->default(false);
            $table->timestamps();
            $table->index(['device_id', 'state']);
            $table->index(['device_id', 'created_at']);
        });

        // One row per accepted (job, state) report: the idempotency record.
        Schema::create('mgmt_job_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_id')->constrained('mgmt_jobs')->cascadeOnDelete();
            $table->string('state', 24);
            $table->integer('exit_code')->nullable();
            $table->string('reason', 255)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['job_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mgmt_job_reports');
        Schema::dropIfExists('mgmt_jobs');
        Schema::dropIfExists('mgmt_job_batches');
    }
};
