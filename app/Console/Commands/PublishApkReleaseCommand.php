<?php

namespace App\Console\Commands;

use App\Models\AppRelease;
use App\Services\AppReleaseService;
use Illuminate\Console\Command;

class PublishApkReleaseCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:publish-apk
                            {path : Absolute or project-relative path to the signed release APK}
                            {--version-name=1.0.0 : Semantic version string (e.g. 1.0.0)}
                            {--version-code=100 : Integer Android build versionCode}
                            {--min-os=Android 7.0 : Minimum supported Android OS}
                            {--min-supported-code=100 : Minimum supported client versionCode}
                            {--changelog=الإصدار الرسمي الأول لتطبيق مدرسة الشهيد إسطفانوس : Release notes}
                            {--mandatory : Mark release as mandatory update}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Validate a signed release APK, store it on the private releases disk, and publish it to the Download Center';

    public function handle(AppReleaseService $releaseService): int
    {
        $rawPath = (string) $this->argument('path');
        $resolvedPath = is_file($rawPath) ? $rawPath : base_path($rawPath);
        if (! is_file($resolvedPath)) {
            $this->error("APK file not found: {$rawPath}");

            return self::FAILURE;
        }

        $versionName = (string) $this->option('version-name');
        $versionCode = (int) $this->option('version-code');

        $meta = $releaseService->storeLocalApk($resolvedPath, $versionName, $versionCode);

        $release = AppRelease::updateOrCreate(
            [
                'platform' => AppRelease::PLATFORM_ANDROID,
                'version_code' => $versionCode,
            ],
            [
                'version_name' => $versionName,
                'release_date' => now()->toDateString(),
                'storage_disk' => $meta['storage_disk'],
                'file_path' => $meta['file_path'],
                'original_filename' => $meta['original_filename'],
                'file_size_bytes' => $meta['file_size_bytes'],
                'sha256_checksum' => $meta['sha256_checksum'],
                'changelog' => (string) $this->option('changelog'),
                'min_os_version' => (string) $this->option('min-os'),
                'min_supported_version_code' => (int) $this->option('min-supported-code'),
                'min_supported_version_name' => $versionName,
                'is_mandatory' => (bool) $this->option('mandatory'),
                'status' => AppRelease::STATUS_PUBLISHED,
                'published_at' => now(),
            ]
        );

        $this->info("Published Android v{$release->version_name} (build {$release->version_code})");
        $this->line("Disk/Path: {$release->storage_disk}:{$release->file_path}");
        $this->line("Size: {$release->formattedFileSize()} ({$release->file_size_bytes} bytes)");
        $this->line("SHA-256: {$release->sha256_checksum}");

        return self::SUCCESS;
    }
}
