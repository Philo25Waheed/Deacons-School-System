<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DeviceToken;
use App\Models\WebPushSubscription;
use App\Services\PushNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DevicePushController extends Controller
{
    public function __construct(private readonly PushNotificationService $pushService) {}

    /**
     * Register or refresh an authenticated device's FCM / APNs push token.
     */
    public function registerDeviceToken(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'min:16', 'max:512'],
            'platform' => ['required', Rule::in(['android', 'ios', 'web'])],
            'device_name' => ['nullable', 'string', 'max:150'],
            'app_version' => ['nullable', 'string', 'max:40'],
        ]);

        $record = $this->pushService->registerDeviceToken(
            (int) $request->user()->id,
            $validated['token'],
            $validated['platform'],
            $validated['device_name'] ?? null,
            $validated['app_version'] ?? null
        );

        return response()->json([
            'status' => 'success',
            'device_id' => $record->id,
            'platform' => $record->platform,
        ], 201);
    }

    /**
     * Unregister a device push token owned by the authenticated user (e.g., on logout).
     */
    public function unregisterDeviceToken(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'min:16', 'max:512'],
        ]);

        DeviceToken::query()
            ->where('user_id', (int) $request->user()->id)
            ->where('token', trim($validated['token']))
            ->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'تم إلغاء تسجيل إشعارات الجهاز بنجاح.',
        ]);
    }

    /**
     * Expose the non-secret VAPID public key for browser & iPhone PWA Web Push subscription.
     */
    public function vapidPublicKey(): JsonResponse
    {
        $publicKey = (string) config('services.webpush.public_key', '');

        return response()->json([
            'status' => 'success',
            'enabled' => $publicKey !== '',
            'public_key' => $publicKey,
        ]);
    }

    /**
     * Store or refresh a Web Push VAPID subscription for browser / iOS Home Screen PWA.
     */
    public function subscribeWebPush(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'endpoint' => ['required', 'url', 'max:2000'],
            'keys' => ['required', 'array'],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
            'content_encoding' => ['nullable', 'string', 'max:40'],
        ]);

        $endpoint = trim($validated['endpoint']);
        $hash = hash('sha256', $endpoint);

        $subscription = WebPushSubscription::updateOrCreate(
            ['endpoint_hash' => $hash],
            [
                'user_id' => (int) $request->user()->id,
                'endpoint' => $endpoint,
                'public_key' => trim($validated['keys']['p256dh']),
                'auth_token' => trim($validated['keys']['auth']),
                'content_encoding' => $validated['content_encoding'] ?? 'aes128gcm',
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
                'last_used_at' => now(),
            ]
        );

        return response()->json([
            'status' => 'success',
            'subscription_id' => $subscription->id,
        ], 201);
    }

    /**
     * Remove a Web Push subscription owned by the authenticated user.
     */
    public function unsubscribeWebPush(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'endpoint' => ['required', 'url', 'max:2000'],
        ]);

        WebPushSubscription::query()
            ->where('user_id', (int) $request->user()->id)
            ->where('endpoint_hash', hash('sha256', trim($validated['endpoint'])))
            ->delete();

        return response()->json([
            'status' => 'success',
            'message' => 'تم إلغاء اشتراك إشعارات المتصفح بنجاح.',
        ]);
    }
}
