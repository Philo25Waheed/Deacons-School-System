<?php

namespace App\Http\Controllers;

use App\Models\AppRelease;
use App\Services\AppReleaseService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AppDownloadController extends Controller
{
    public function __construct(private readonly AppReleaseService $releaseService) {}

    /**
     * Render the public "Download Mobile App" page preserving the main site theme and session navigation.
     */
    public function page(): Response
    {
        ob_start();
        require base_path('download-app.php');
        $content = (string) ob_get_clean();

        return response($content);
    }

    /**
     * Stream or redirect to the latest published build for the requested platform.
     */
    public function downloadLatest(string $platform = AppRelease::PLATFORM_ANDROID): StreamedResponse|RedirectResponse
    {
        $allowedPlatforms = [AppRelease::PLATFORM_ANDROID, AppRelease::PLATFORM_IOS];
        if (! in_array($platform, $allowedPlatforms, true)) {
            abort(404);
        }

        $release = $this->releaseService->latestPublished($platform);
        if (! $release) {
            abort(404, 'لا يوجد إصدار منشور حالياً لهذه المنصة.');
        }

        return $this->downloadRelease($release);
    }

    /**
     * Stream a specific published APK/release securely with verification headers.
     */
    public function downloadRelease(AppRelease $release): StreamedResponse|RedirectResponse
    {
        if ($release->status !== AppRelease::STATUS_PUBLISHED) {
            abort(404);
        }

        if (! empty($release->file_path)) {
            $disk = Storage::disk($release->storage_disk ?: config('filesystems.apk_disk', 'releases'));
            if (! $disk->exists($release->file_path)) {
                abort(404, 'ملف الإصدار غير متاح على الخادم حالياً.');
            }

            $release->increment('downloads_count');

            $safeName = sprintf(
                'deacons-school-v%s.%s',
                preg_replace('/[^a-zA-Z0-9._-]/', '-', $release->version_name) ?: '1.0.0',
                $release->platform === AppRelease::PLATFORM_IOS ? 'ipa' : 'apk'
            );

            $mime = $release->platform === AppRelease::PLATFORM_ANDROID
                ? 'application/vnd.android.package-archive'
                : 'application/octet-stream';

            return $disk->download($release->file_path, $safeName, [
                'Content-Type' => $mime,
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store, max-age=0',
            ]);
        }

        if (! empty($release->external_url) && filter_var($release->external_url, FILTER_VALIDATE_URL)) {
            $release->increment('downloads_count');

            return redirect()->away($release->external_url);
        }

        abort(404);
    }
}
