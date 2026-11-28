<?php

namespace Tests\Feature;

use App\Models\AppRelease;
use App\Models\User;
use App\Services\AppReleaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class AppReleaseAndDownloadTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithRole(string $role = 'admin'): User
    {
        $user = new User;
        $fullName = $role === 'admin' ? 'مدير النظام' : 'شماس تجريبي';
        if (Schema::hasColumn('users', 'name')) {
            $user->name = $fullName;
        }
        $user->full_name = $fullName;
        $user->phone = $role === 'admin' ? '01000000001' : '01000000002';
        $user->email = $role.'.release@deacons.school';
        $user->password = Hash::make('Secret@123');
        $user->role = $role;
        $user->status = 'active';
        $user->save();

        return $user;
    }

    /**
     * Build a synthetic APK ZIP file in temp storage for testing validation & checksums.
     */
    private function buildSyntheticApk(bool $signed = true): UploadedFile
    {
        $tmpPath = tempnam(sys_get_temp_dir(), 'apk_test_').'.apk';
        $zip = new ZipArchive;
        $zip->open($tmpPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('AndroidManifest.xml', 'binary-manifest-placeholder');
        $zip->addFromString('classes.dex', 'dex-placeholder');
        if ($signed) {
            $zip->addFromString('META-INF/MANIFEST.MF', "Manifest-Version: 1.0\r\n");
            $zip->addFromString('META-INF/CERT.SF', "Signature-Version: 1.0\r\n");
            $zip->addFromString('META-INF/CERT.RSA', 'pkcs7-signature-placeholder');
        }
        $zip->close();

        return new UploadedFile(
            $tmpPath,
            $signed ? 'deacons-release.apk' : 'deacons-unsigned.apk',
            'application/vnd.android.package-archive',
            null,
            true
        );
    }

    public function test_admin_can_upload_signed_apk_and_version_check_returns_metadata(): void
    {
        Storage::fake('releases');
        $admin = $this->createUserWithRole('admin');
        $token = $admin->createToken('test-admin')->plainTextToken;

        $apkFile = $this->buildSyntheticApk(true);
        $expectedSha = hash_file('sha256', $apkFile->getRealPath());
        $expectedSize = filesize($apkFile->getRealPath());

        $res = $this->withToken($token)->post('/api/v1/admin/releases', [
            'platform' => AppRelease::PLATFORM_ANDROID,
            'version_name' => '1.0.0',
            'version_code' => 100,
            'release_date' => '2026-11-27',
            'changelog' => 'الإصدار الرسمي الأول لتطبيق مدرسة الشمامسة',
            'min_os_version' => 'Android 7.0',
            'min_supported_version_code' => 100,
            'min_supported_version_name' => '1.0.0',
            'is_mandatory' => false,
            'status' => AppRelease::STATUS_PUBLISHED,
            'apk_file' => $apkFile,
        ]);

        $res->assertStatus(201)
            ->assertJson([
                'status' => 'success',
                'release' => [
                    'platform' => 'android',
                    'version_name' => '1.0.0',
                    'version_code' => 100,
                    'sha256_checksum' => $expectedSha,
                    'file_size_bytes' => $expectedSize,
                    'status' => 'published',
                ],
            ]);

        $release = AppRelease::firstOrFail();
        Storage::disk('releases')->assertExists($release->file_path);

        $checkOld = $this->getJson('/api/v1/app/version-check?platform=android&version_code=90');
        $checkOld->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'update_available' => true,
                    'is_mandatory' => true,
                    'latest_release' => [
                        'version_name' => '1.0.0',
                        'version_code' => 100,
                        'sha256_checksum' => $expectedSha,
                    ],
                ],
            ]);

        $checkCurrent = $this->getJson('/api/v1/app/version-check?platform=android&version_code=100');
        $checkCurrent->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'data' => [
                    'update_available' => false,
                    'is_mandatory' => false,
                ],
            ]);
    }

    public function test_non_admin_cannot_upload_or_manage_releases(): void
    {
        Storage::fake('releases');
        $student = $this->createUserWithRole('student');
        $token = $student->createToken('test-student')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/admin/releases')->assertStatus(403);
        $this->withToken($token)->postJson('/api/v1/admin/releases', [
            'platform' => 'android',
            'version_name' => '1.0.0',
            'version_code' => 100,
        ])->assertStatus(403);
    }

    public function test_unsigned_or_non_apk_upload_is_rejected(): void
    {
        Storage::fake('releases');
        $admin = $this->createUserWithRole('admin');
        $token = $admin->createToken('test-admin')->plainTextToken;

        $unsignedApk = $this->buildSyntheticApk(false);
        $resUnsigned = $this->withToken($token)->post('/api/v1/admin/releases', [
            'platform' => AppRelease::PLATFORM_ANDROID,
            'version_name' => '1.0.1',
            'version_code' => 101,
            'release_date' => '2026-11-27',
            'changelog' => 'unsigned build',
            'min_os_version' => 'Android 7.0',
            'min_supported_version_code' => 100,
            'status' => AppRelease::STATUS_DRAFT,
            'apk_file' => $unsignedApk,
        ], ['Accept' => 'application/json']);

        $resUnsigned->assertStatus(422)
            ->assertJson(['status' => 'error']);

        $badFile = UploadedFile::fake()->create('malicious.txt', 10, 'text/plain');
        $resBad = $this->withToken($token)->post('/api/v1/admin/releases', [
            'platform' => AppRelease::PLATFORM_ANDROID,
            'version_name' => '1.0.2',
            'version_code' => 102,
            'release_date' => '2026-11-27',
            'changelog' => 'invalid file',
            'min_os_version' => 'Android 7.0',
            'min_supported_version_code' => 100,
            'status' => AppRelease::STATUS_DRAFT,
            'apk_file' => $badFile,
        ], ['Accept' => 'application/json']);

        $resBad->assertStatus(422)
            ->assertJson(['status' => 'error']);
    }

    public function test_apk_download_streams_published_release_and_blocks_drafts(): void
    {
        Storage::fake('releases');
        $apkFile = $this->buildSyntheticApk(true);
        $meta = app(AppReleaseService::class)->validateAndStoreApk($apkFile, '1.2.0', 120);

        $published = AppRelease::create([
            'platform' => AppRelease::PLATFORM_ANDROID,
            'version_name' => '1.2.0',
            'version_code' => 120,
            'release_date' => '2026-11-27',
            'storage_disk' => $meta['storage_disk'],
            'file_path' => $meta['file_path'],
            'original_filename' => $meta['original_filename'],
            'file_size_bytes' => $meta['file_size_bytes'],
            'sha256_checksum' => $meta['sha256_checksum'],
            'changelog' => 'تحديث جديد',
            'min_os_version' => 'Android 7.0',
            'min_supported_version_code' => 100,
            'is_mandatory' => false,
            'status' => AppRelease::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        $draft = AppRelease::create([
            'platform' => AppRelease::PLATFORM_ANDROID,
            'version_name' => '1.3.0-beta',
            'version_code' => 130,
            'release_date' => '2026-11-28',
            'storage_disk' => $meta['storage_disk'],
            'file_path' => $meta['file_path'],
            'original_filename' => $meta['original_filename'],
            'file_size_bytes' => $meta['file_size_bytes'],
            'sha256_checksum' => $meta['sha256_checksum'],
            'changelog' => 'تجريبي',
            'min_os_version' => 'Android 7.0',
            'min_supported_version_code' => 100,
            'is_mandatory' => false,
            'status' => AppRelease::STATUS_DRAFT,
        ]);

        $res = $this->get('/app/download/'.$published->id);
        $res->assertStatus(200);
        $res->assertHeader('Content-Type', 'application/vnd.android.package-archive');
        $res->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->assertSame(1, $published->fresh()->downloads_count);

        $this->get('/app/download/'.$draft->id)->assertStatus(404);
    }

    public function test_download_center_page_renders_and_admin_can_publish_and_delete(): void
    {
        Storage::fake('releases');
        $admin = $this->createUserWithRole('admin');
        $token = $admin->createToken('test-admin')->plainTextToken;

        $pageRes = $this->get('/download-app');
        $pageRes->assertStatus(200);
        $pageRes->assertSee('تحميل تطبيق الموبايل', false);
        $pageRes->assertSee('SHA-256', false);

        $apkFile = $this->buildSyntheticApk(true);
        $meta = app(AppReleaseService::class)->validateAndStoreApk($apkFile, '1.0.5', 105);

        $release = AppRelease::create([
            'platform' => AppRelease::PLATFORM_ANDROID,
            'version_name' => '1.0.5',
            'version_code' => 105,
            'release_date' => '2026-11-27',
            'storage_disk' => $meta['storage_disk'],
            'file_path' => $meta['file_path'],
            'original_filename' => $meta['original_filename'],
            'file_size_bytes' => $meta['file_size_bytes'],
            'sha256_checksum' => $meta['sha256_checksum'],
            'changelog' => 'إصدار مسودة',
            'min_os_version' => 'Android 7.0',
            'min_supported_version_code' => 100,
            'status' => AppRelease::STATUS_DRAFT,
        ]);

        $this->withToken($token)
            ->patchJson('/api/v1/admin/releases/'.$release->id.'/status', ['status' => AppRelease::STATUS_PUBLISHED])
            ->assertStatus(200)
            ->assertJson(['status' => 'success', 'release' => ['status' => 'published']]);

        $this->withToken($token)
            ->deleteJson('/api/v1/admin/releases/'.$release->id)
            ->assertStatus(200);

        $this->assertDatabaseMissing('app_releases', ['id' => $release->id]);
        Storage::disk('releases')->assertMissing($meta['file_path']);
    }
}
