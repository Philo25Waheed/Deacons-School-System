<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\AppReleasePublished;
use App\Http\Controllers\Controller;
use App\Jobs\SendPushNotificationJob;
use App\Models\AppRelease;
use App\Models\User;
use App\Services\AppReleaseService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class AppReleaseController extends Controller
{
    public function __construct(private readonly AppReleaseService $releaseService) {}

    /**
     * Public version check endpoint used by mobile app clients and website download banner.
     */
    public function versionCheck(Request $request): JsonResponse
    {
        $platform = strtolower((string) $request->query('platform', AppRelease::PLATFORM_ANDROID));
        if (! in_array($platform, [AppRelease::PLATFORM_ANDROID, AppRelease::PLATFORM_IOS, AppRelease::PLATFORM_PWA], true)) {
            $platform = AppRelease::PLATFORM_ANDROID;
        }

        $currentCode = max(0, (int) $request->query('version_code', 0));
        $currentName = $request->query('version_name');

        return response()->json([
            'status' => 'success',
            'data' => $this->releaseService->checkVersion(
                $platform,
                $currentCode,
                is_string($currentName) ? $currentName : null
            ),
        ]);
    }

    /**
     * List published releases for public changelog history.
     */
    public function publicIndex(Request $request): JsonResponse
    {
        $platform = $request->query('platform');

        $query = AppRelease::query()->published()->orderByDesc('version_code')->orderByDesc('id');
        if (is_string($platform) && $platform !== '') {
            $query->forPlatform($platform);
        }

        $releases = $query->limit(25)->get()->map(
            fn (AppRelease $release): array => $this->releaseService->serializeRelease($release)
        );

        return response()->json([
            'status' => 'success',
            'releases' => $releases,
        ]);
    }

    /**
     * Admin: list all releases (including drafts & archived).
     */
    public function adminIndex(): JsonResponse
    {
        $releases = AppRelease::query()
            ->orderByDesc('version_code')
            ->orderByDesc('id')
            ->get()
            ->map(fn (AppRelease $release): array => $this->releaseService->serializeRelease($release));

        return response()->json([
            'status' => 'success',
            'releases' => $releases,
        ]);
    }

    /**
     * Admin: upload and create a new release record.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'platform' => ['required', Rule::in([AppRelease::PLATFORM_ANDROID, AppRelease::PLATFORM_IOS, AppRelease::PLATFORM_PWA])],
            'version_name' => ['required', 'string', 'max:40'],
            'version_code' => ['required', 'integer', 'min:1'],
            'release_date' => ['required', 'date'],
            'changelog' => ['required', 'string', 'max:5000'],
            'min_os_version' => ['required', 'string', 'max:60'],
            'min_supported_version_code' => ['required', 'integer', 'min:1'],
            'min_supported_version_name' => ['nullable', 'string', 'max:40'],
            'is_mandatory' => ['sometimes', 'boolean'],
            'status' => ['required', Rule::in([AppRelease::STATUS_DRAFT, AppRelease::STATUS_PUBLISHED, AppRelease::STATUS_ARCHIVED])],
            'external_url' => ['nullable', 'url', 'max:500'],
            'apk_file' => ['nullable', 'file'],
        ]);

        $exists = AppRelease::query()
            ->where('platform', $validated['platform'])
            ->where('version_code', (int) $validated['version_code'])
            ->exists();

        if ($exists) {
            return response()->json([
                'status' => 'error',
                'message' => 'يوجد إصدار مسجل مسبقاً بنفس رقم البناء (Build Number) لهذه المنصة.',
            ], 422);
        }

        $fileMeta = [
            'storage_disk' => (string) config('filesystems.apk_disk', 'releases'),
            'file_path' => null,
            'original_filename' => null,
            'file_size_bytes' => 0,
            'sha256_checksum' => null,
        ];

        if ($request->hasFile('apk_file')) {
            if ($validated['platform'] !== AppRelease::PLATFORM_ANDROID) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'رفع ملفات APK مخصص لمنصة Android فقط.',
                ], 422);
            }

            try {
                $fileMeta = $this->releaseService->validateAndStoreApk(
                    $request->file('apk_file'),
                    $validated['version_name'],
                    (int) $validated['version_code']
                );
            } catch (InvalidArgumentException $e) {
                return response()->json([
                    'status' => 'error',
                    'message' => $e->getMessage(),
                ], 422);
            }
        } elseif ($validated['platform'] === AppRelease::PLATFORM_ANDROID && empty($validated['external_url'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'يرجى رفع ملف APK موقّع أو تحديد رابط تحميل خارجي.',
            ], 422);
        }

        $release = AppRelease::create([
            'platform' => $validated['platform'],
            'version_name' => trim($validated['version_name']),
            'version_code' => (int) $validated['version_code'],
            'release_date' => $validated['release_date'],
            'storage_disk' => $fileMeta['storage_disk'],
            'file_path' => $fileMeta['file_path'],
            'original_filename' => $fileMeta['original_filename'],
            'external_url' => $validated['external_url'] ?? null,
            'file_size_bytes' => $fileMeta['file_size_bytes'],
            'sha256_checksum' => $fileMeta['sha256_checksum'],
            'changelog' => trim($validated['changelog']),
            'min_os_version' => trim($validated['min_os_version']),
            'min_supported_version_code' => (int) $validated['min_supported_version_code'],
            'min_supported_version_name' => $validated['min_supported_version_name'] ?? null,
            'is_mandatory' => (bool) ($validated['is_mandatory'] ?? false),
            'status' => $validated['status'],
            'created_by' => $request->user()?->id,
            'published_at' => $validated['status'] === AppRelease::STATUS_PUBLISHED ? now() : null,
        ]);

        $this->notifyPublishedReleaseIfLive($release);

        return response()->json([
            'status' => 'success',
            'release' => $this->releaseService->serializeRelease($release),
        ], 201);
    }

    /**
     * Admin: update release status (publish / archive / draft).
     */
    public function updateStatus(Request $request, AppRelease $release): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in([AppRelease::STATUS_DRAFT, AppRelease::STATUS_PUBLISHED, AppRelease::STATUS_ARCHIVED])],
        ]);

        $wasPublished = $release->status === AppRelease::STATUS_PUBLISHED;
        $release->status = $validated['status'];
        if ($release->status === AppRelease::STATUS_PUBLISHED && ! $release->published_at) {
            $release->published_at = now();
        }
        $release->save();

        if (! $wasPublished && $release->status === AppRelease::STATUS_PUBLISHED) {
            $this->notifyPublishedReleaseIfLive($release);
        }

        return response()->json([
            'status' => 'success',
            'release' => $this->releaseService->serializeRelease($release),
        ]);
    }

    /**
     * Broadcast and enqueue push notifications when a mobile app release becomes published.
     */
    private function notifyPublishedReleaseIfLive(AppRelease $release): void
    {
        if ($release->status !== AppRelease::STATUS_PUBLISHED) {
            return;
        }

        try {
            event(new AppReleasePublished(
                $release->platform,
                $release->version_name,
                (int) $release->version_code,
                (bool) $release->is_mandatory
            ));

            $activeIds = User::query()
                ->where('status', 'active')
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            if ($activeIds !== []) {
                dispatch(new SendPushNotificationJob(
                    $activeIds,
                    'تحديث جديد لتطبيق مدرسة الشمامسة',
                    "يتوفر الآن الإصدار v{$release->version_name} للتطبيق. اضغط للانتقال لمركز التحميل.",
                    '/download-app',
                    ['type' => 'app_release', 'version_name' => $release->version_name]
                ));
            }
        } catch (\Throwable $e) {
            // Do not block release creation if broadcast/queue driver is unavailable
        }
    }

    /**
     * Admin: delete a release and its stored binary file.
     */
    public function destroy(AppRelease $release): JsonResponse
    {
        if (! empty($release->file_path)) {
            $disk = $release->storage_disk ?: config('filesystems.apk_disk', 'releases');
            if (Storage::disk($disk)->exists($release->file_path)) {
                Storage::disk($disk)->delete($release->file_path);
            }
        }

        $release->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'تم حذف الإصدار بنجاح.',
        ]);
    }
}
