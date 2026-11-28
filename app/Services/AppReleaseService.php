<?php

namespace App\Services;

use App\Models\AppRelease;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ZipArchive;

class AppReleaseService
{
    /**
     * Validate an uploaded APK binary (extension, size, ZIP archive, AndroidManifest, and release signature)
     * and store it securely on the configured private release disk.
     *
     * @return array{storage_disk: string, file_path: string, original_filename: string, file_size_bytes: int, sha256_checksum: string}
     */
    public function validateAndStoreApk(UploadedFile $file, string $versionName, int $versionCode): array
    {
        $ext = strtolower($file->getClientOriginalExtension());
        if ($ext !== 'apk') {
            throw new InvalidArgumentException('يسمح برفع ملفات بصيغة .apk فقط.');
        }

        $maxMb = max(10, (int) env('APK_MAX_UPLOAD_MB', 150));
        $size = (int) $file->getSize();
        if ($size <= 0 || $size > $maxMb * 1024 * 1024) {
            throw new InvalidArgumentException("حجم ملف الـ APK غير صالح أو يتجاوز الحد الأقصى ({$maxMb} ميجابايت).");
        }

        $realPath = $file->getRealPath();
        if (! $realPath || ! is_file($realPath)) {
            throw new InvalidArgumentException('تعذر قراءة الملف المرفوع.');
        }

        $handle = @fopen($realPath, 'rb');
        $magic = $handle ? fread($handle, 4) : '';
        if ($handle) {
            fclose($handle);
        }
        if ($magic !== "PK\x03\x04") {
            throw new InvalidArgumentException('الملف المرفوع ليس حزمة APK صالحة.');
        }

        $this->inspectApkArchive($realPath);

        $disk = (string) config('filesystems.apk_disk', 'releases');
        $safeVersion = preg_replace('/[^a-zA-Z0-9._-]/', '-', $versionName) ?: '1.0.0';
        $filename = sprintf('deacons-school-v%s-b%d-%s.apk', $safeVersion, $versionCode, Str::lower(Str::random(8)));
        $storedPath = Storage::disk($disk)->putFileAs('android', $file, $filename);

        if (! $storedPath) {
            throw new InvalidArgumentException('تعذر حفظ ملف الـ APK في مساحة التخزين الآمنة.');
        }

        return [
            'storage_disk' => $disk,
            'file_path' => $storedPath,
            'original_filename' => $file->getClientOriginalName(),
            'file_size_bytes' => $size,
            'sha256_checksum' => (string) hash_file('sha256', $realPath),
        ];
    }

    /**
     * Store an already-built local APK file (e.g., from CLI release command or seeder) into the private releases disk.
     *
     * @return array{storage_disk: string, file_path: string, original_filename: string, file_size_bytes: int, sha256_checksum: string}
     */
    public function storeLocalApk(string $absolutePath, string $versionName, int $versionCode): array
    {
        if (! is_file($absolutePath)) {
            throw new InvalidArgumentException('ملف APK غير موجود في المسار المحدد.');
        }

        $this->inspectApkArchive($absolutePath);

        $disk = (string) config('filesystems.apk_disk', 'releases');
        $safeVersion = preg_replace('/[^a-zA-Z0-9._-]/', '-', $versionName) ?: '1.0.0';
        $filename = sprintf('deacons-school-v%s-b%d.apk', $safeVersion, $versionCode);
        $targetPath = 'android/'.$filename;

        $stream = fopen($absolutePath, 'rb');
        if ($stream === false) {
            throw new InvalidArgumentException('تعذر فتح ملف الـ APK للقراءة.');
        }

        try {
            Storage::disk($disk)->put($targetPath, $stream);
        } finally {
            fclose($stream);
        }

        return [
            'storage_disk' => $disk,
            'file_path' => $targetPath,
            'original_filename' => basename($absolutePath),
            'file_size_bytes' => (int) filesize($absolutePath),
            'sha256_checksum' => (string) hash_file('sha256', $absolutePath),
        ];
    }

    /**
     * Get the latest published release for a platform.
     */
    public function latestPublished(string $platform = AppRelease::PLATFORM_ANDROID): ?AppRelease
    {
        return AppRelease::query()
            ->published()
            ->forPlatform($platform)
            ->orderByDesc('version_code')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Compare an app client's installed build against the latest published release.
     *
     * @return array<string, mixed>
     */
    public function checkVersion(string $platform, int $currentVersionCode, ?string $currentVersionName = null): array
    {
        $latest = $this->latestPublished($platform);

        if (! $latest) {
            return [
                'update_available' => false,
                'is_mandatory' => false,
                'latest_release' => null,
                'download_page_url' => url('/download-app'),
            ];
        }

        $updateAvailable = $currentVersionCode > 0
            ? ($latest->version_code > $currentVersionCode)
            : ($currentVersionName !== null && $currentVersionName !== '' && version_compare($latest->version_name, $currentVersionName, '>'));

        $isMandatory = $updateAvailable && (
            $latest->is_mandatory
            || ($currentVersionCode > 0 && $currentVersionCode < $latest->min_supported_version_code)
            || AppRelease::query()
                ->published()
                ->forPlatform($platform)
                ->where('version_code', '>', max(0, $currentVersionCode))
                ->where('is_mandatory', true)
                ->exists()
        );

        return [
            'update_available' => $updateAvailable,
            'is_mandatory' => $isMandatory,
            'latest_release' => $this->serializeRelease($latest),
            'download_page_url' => url('/download-app'),
        ];
    }

    /**
     * Serialize a release record for safe public JSON output.
     *
     * @return array<string, mixed>
     */
    public function serializeRelease(AppRelease $release): array
    {
        return [
            'id' => $release->id,
            'platform' => $release->platform,
            'version_name' => $release->version_name,
            'version_code' => $release->version_code,
            'release_date' => $release->release_date?->format('Y-m-d'),
            'changelog' => $release->changelog,
            'min_os_version' => $release->min_os_version,
            'min_supported_version_code' => $release->min_supported_version_code,
            'min_supported_version_name' => $release->min_supported_version_name,
            'is_mandatory' => $release->is_mandatory,
            'file_size_bytes' => $release->file_size_bytes,
            'file_size_formatted' => $release->formattedFileSize(),
            'sha256_checksum' => $release->sha256_checksum,
            'download_url' => $release->downloadUrl(),
            'downloads_count' => $release->downloads_count,
            'status' => $release->status,
            'published_at' => $release->published_at?->toIso8601String(),
        ];
    }

    /**
     * Inspect an APK ZIP structure for AndroidManifest.xml and release signing block.
     */
    private function inspectApkArchive(string $path): void
    {
        if (! class_exists(ZipArchive::class)) {
            return;
        }

        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new InvalidArgumentException('تعذر فتح حزمة APK للتحقق من صحتها.');
        }

        try {
            if ($zip->locateName('AndroidManifest.xml') === false) {
                throw new InvalidArgumentException('ملف APK غير مكتمل (AndroidManifest.xml مفقود).');
            }

            $requireSignature = filter_var(env('APK_REQUIRE_SIGNATURE', true), FILTER_VALIDATE_BOOL);
            if ($requireSignature) {
                $hasSignatureBlock = false;
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $entryName = (string) $zip->getNameIndex($i);
                    if (preg_match('/^META-INF\/.+\.(RSA|DSA|EC)$/i', $entryName) === 1) {
                        $hasSignatureBlock = true;
                        break;
                    }
                }

                // APK Signature Scheme v2/v3/v4 stores signature block outside ZIP central directory;
                // allow valid AndroidManifest + META-INF or v2-signed release builds if MANIFEST.MF or stamp exists,
                // while rejecting raw unaligned debug-only indicator if explicitly marked.
                if (! $hasSignatureBlock && $zip->locateName('META-INF/MANIFEST.MF') === false && ! $this->hasApkSigningBlockV2($path)) {
                    throw new InvalidArgumentException('يجب رفع نسخة APK موقعة (Signed Release APK) فقط وليس نسخة Debug غير موقعة.');
                }
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * Detect the APK Signature Scheme v2/v3 magic footer ("APK Sig Block 42") when v1 JAR entries are stripped.
     */
    private function hasApkSigningBlockV2(string $path): bool
    {
        $size = @filesize($path);
        if (! is_int($size) || $size < 64) {
            return false;
        }

        $tailRead = min($size, 262144);
        $handle = @fopen($path, 'rb');
        if (! $handle) {
            return false;
        }

        try {
            fseek($handle, -$tailRead, SEEK_END);
            $chunk = fread($handle, $tailRead);

            return is_string($chunk) && str_contains($chunk, 'APK Sig Block 42');
        } finally {
            fclose($handle);
        }
    }
}
