<?php

// Modified by GIA Consulting: GIA RD remote management (docs/gia/mgmt-protocol.md §6, §8).

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Package library, script library, package-manager catalogue, pushed/pulled
 * files and in-progress chunked uploads.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mgmt_packages', function (Blueprint $table) {
            $table->id();
            $table->string('name', 160);
            $table->string('version', 64)->nullable();
            $table->string('platform', 16);   // windows | macos | linux
            $table->string('arch', 16)->default('any'); // any | x86_64 | aarch64
            $table->string('kind', 8);        // msi | exe | pkg | deb | rpm | dmg
            $table->string('filename', 255);
            $table->unsignedBigInteger('size');
            $table->string('sha256', 64)->index();
            $table->string('storage_path', 512);
            $table->text('silent_args')->nullable();
            $table->json('uninstall')->nullable();
            $table->json('detect')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('mgmt_scripts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 160)->unique();
            $table->text('description')->nullable();
            $table->string('interpreter', 16); // powershell | cmd | bash | zsh | sh
            $table->longText('content');
            $table->string('sha256', 64);
            $table->string('min_level', 16)->default('admin'); // operator | admin
            $table->boolean('operator_safe')->default(false);
            $table->unsignedInteger('timeout')->default(300);
            $table->string('run_as', 8)->default('system');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('mgmt_catalog_entries', function (Blueprint $table) {
            $table->id();
            $table->string('name', 160);
            $table->string('manager', 16); // winget | choco | brew | apt | dnf
            $table->string('package_ref', 128);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['manager', 'package_ref']);
        });

        Schema::create('mgmt_files', function (Blueprint $table) {
            $table->id();
            $table->string('direction', 8); // push | pull
            $table->foreignId('job_id')->nullable()->constrained('mgmt_jobs')->nullOnDelete();
            $table->foreignId('device_id')->nullable()->constrained()->nullOnDelete();
            $table->string('filename', 255);
            $table->string('remote_path', 1024)->nullable();
            $table->unsignedBigInteger('size')->default(0);
            $table->string('sha256', 64)->nullable();
            $table->string('storage_path', 512);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('mgmt_uploads', function (Blueprint $table) {
            $table->id();
            $table->string('token', 40)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('purpose', 16); // package | file
            $table->string('filename', 255);
            $table->unsignedBigInteger('size');
            $table->unsignedBigInteger('received')->default(0);
            $table->string('temp_path', 512);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mgmt_uploads');
        Schema::dropIfExists('mgmt_files');
        Schema::dropIfExists('mgmt_catalog_entries');
        Schema::dropIfExists('mgmt_scripts');
        Schema::dropIfExists('mgmt_packages');
    }
};
