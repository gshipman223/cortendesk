<?php

// Modified by GIA Consulting: GIA RD remote management (docs/gia/mgmt-protocol.md §4, §9).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-device bearer tokens issued by trust-on-first-use enrolment. Only
 * sha256(token) and sha256(nonce) are stored. A device has at most one row
 * with revoked_at NULL (enforced in Mgmt\TokenService under a row lock).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mgmt_device_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('device_id')->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->string('nonce_hash', 64)->nullable();
            $table->string('agent_version', 64)->nullable();
            $table->string('os', 32)->nullable();
            $table->string('arch', 32)->nullable();
            $table->string('enrolled_ip', 64)->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['device_id', 'revoked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mgmt_device_tokens');
    }
};
