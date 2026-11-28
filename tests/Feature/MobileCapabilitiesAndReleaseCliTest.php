<?php

namespace Tests\Feature;

use App\Models\AppRelease;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class MobileCapabilitiesAndReleaseCliTest extends TestCase
{
    use RefreshDatabase;

    public function test_security_headers_allow_self_camera_geolocation_and_websocket_csp(): void
    {
        $response = $this->get('/api/liturgical/today');
        $response->assertStatus(200);

        $permissionsPolicy = (string) $response->headers->get('Permissions-Policy');
        $this->assertStringContainsString('camera=(self)', $permissionsPolicy);
        $this->assertStringContainsString('geolocation=(self)', $permissionsPolicy);

        $csp = (string) $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString('wss:', $csp);
        $this->assertStringContainsString('capacitor://localhost', $csp);
    }

    public function test_visitations_migration_adds_gps_columns_and_csrf_bridges_both_fields(): void
    {
        if (Schema::hasTable('pastoral_visitations')) {
            $this->assertTrue(Schema::hasColumns('pastoral_visitations', ['latitude', 'longitude', 'location_accuracy']));
        }
        if (Schema::hasTable('visitations')) {
            $this->assertTrue(Schema::hasColumns('visitations', ['latitude', 'longitude', 'location_accuracy']));
        }

        require_once base_path('includes/csrf.php');
        $html = csrf_field();
        $this->assertStringContainsString('name="_token"', $html);

        $token = generate_csrf_token();
        $this->assertNotEmpty($token);
        $this->assertTrue(verify_csrf_token($token));
    }

    public function test_publish_apk_artisan_command_validates_and_publishes_release(): void
    {
        Storage::fake('releases');

        $tmpApk = tempnam(sys_get_temp_dir(), 'cli_apk_').'.apk';
        $zip = new ZipArchive;
        $zip->open($tmpApk, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('AndroidManifest.xml', 'manifest-data');
        $zip->addFromString('META-INF/MANIFEST.MF', "Manifest-Version: 1.0\r\n");
        $zip->addFromString('META-INF/CERT.RSA', 'rsa-cert-data');
        $zip->close();

        $expectedSha = hash_file('sha256', $tmpApk);

        $this->artisan('app:publish-apk', [
            'path' => $tmpApk,
            '--version-name' => '1.0.0',
            '--version-code' => 100,
            '--changelog' => 'اختبار نشر عبر سطر الأوامر',
        ])->assertExitCode(0);

        $release = AppRelease::where('platform', AppRelease::PLATFORM_ANDROID)
            ->where('version_code', 100)
            ->firstOrFail();

        $this->assertSame('1.0.0', $release->version_name);
        $this->assertSame(AppRelease::STATUS_PUBLISHED, $release->status);
        $this->assertSame($expectedSha, $release->sha256_checksum);
        Storage::disk('releases')->assertExists($release->file_path);

        @unlink($tmpApk);
    }
}
