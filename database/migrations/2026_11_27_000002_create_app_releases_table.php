<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('app_releases')) {
            return;
        }

        Schema::create('app_releases', function (Blueprint $table) {
            $table->id();
            $table->string('platform', 20)->default('android')->index();
            $table->string('version_name', 40);
            $table->unsignedInteger('version_code');
            $table->date('release_date');
            $table->string('storage_disk', 40)->default('local');
            $table->string('file_path', 255)->nullable();
            $table->string('original_filename', 255)->nullable();
            $table->string('external_url', 500)->nullable();
            $table->unsignedBigInteger('file_size_bytes')->default(0);
            $table->string('sha256_checksum', 64)->nullable();
            $table->text('changelog');
            $table->string('min_os_version', 60)->default('Android 7.0 (API 24)+');
            $table->unsignedInteger('min_supported_version_code')->default(1);
            $table->string('min_supported_version_name', 40)->nullable();
            $table->boolean('is_mandatory')->default(false);
            $table->string('status', 20)->default('draft')->index();
            $table->unsignedBigInteger('downloads_count')->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->unique(['platform', 'version_code'], 'app_releases_platform_build_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('app_releases');
    }
};
