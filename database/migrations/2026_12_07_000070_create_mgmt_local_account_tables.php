<?php

// Modified by GIA Consulting: local OS account snapshots and sealed secrets.
// Create-table only. Upstream tables are not altered.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Last local-account listing per device, and one row per local-account job.
 * A password is stored only as ciphertext (APP_KEY) and only until the job
 * reaches a terminal state. The signed script kept on mgmt_jobs holds a
 * placeholder, never the secret.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mgmt_local_account_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->unique()->constrained()->cascadeOnDelete();
            $table->json('accounts');
            $table->timestamp('fetched_at')->nullable();
            $table->string('job_ulid', 26)->nullable();
            $table->string('error', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('mgmt_local_account_ops', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_id')->unique()->constrained('mgmt_jobs')->cascadeOnDelete();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 32);
            $table->string('account_name', 64)->nullable();
            // Placeholder substituted with the secret only in the in-memory delivery envelope.
            $table->string('marker', 80)->nullable();
            $table->text('ciphertext')->nullable();
            $table->boolean('must_change')->default(false);
            $table->timestamp('wiped_at')->nullable();
            $table->timestamps();
            $table->index(['device_id', 'wiped_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mgmt_local_account_ops');
        Schema::dropIfExists('mgmt_local_account_snapshots');
    }
};
