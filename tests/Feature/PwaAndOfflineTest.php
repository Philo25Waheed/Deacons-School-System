<?php

namespace Tests\Feature;

use Tests\TestCase;

class PwaAndOfflineTest extends TestCase
{
    public function test_pwa_manifest_and_icons_and_offline_page_are_served(): void
    {
        $manifestRes = $this->get('/manifest.json');
        $manifestRes->assertStatus(200);
        $manifest = json_decode(file_get_contents(base_path('manifest.json')), true);
        $this->assertIsArray($manifest);
        $this->assertSame('standalone', $manifest['display']);
        $this->assertSame('rtl', $manifest['dir']);
        $this->assertSame('/index.php?source=pwa', $manifest['start_url']);

        foreach (['icon-192.png', 'icon-512.png', 'icon-maskable-512.png', 'apple-touch-icon-180.png'] as $icon) {
            $this->assertFileExists(base_path('assets/images/icons/'.$icon));
            $this->get('/assets/images/icons/'.$icon)->assertStatus(200);
        }

        $offlineRes = $this->get('/offline.html');
        $offlineRes->assertStatus(200);
        $this->assertStringContainsString('text/html', (string) $offlineRes->headers->get('Content-Type'));
    }

    public function test_service_worker_has_no_store_header_and_strict_blocklist(): void
    {
        $swRes = $this->get('/sw.js');
        $swRes->assertStatus(200);
        $cacheControl = strtolower((string) $swRes->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('no-cache', $cacheControl);

        $swContent = (string) file_get_contents(base_path('sw.js'));
        $this->assertStringContainsString('CLEAR_PRIVATE_CACHE', $swContent);
        $this->assertStringContainsString('NEVER_CACHE_PATTERNS', $swContent);
        $this->assertStringContainsString('authentication', $swContent);
        $this->assertStringContainsString('/offline.html', $swContent);
    }
}
