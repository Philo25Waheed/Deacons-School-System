<?php

namespace App\Services;

use App\Models\DeviceToken;
use App\Models\WebPushSubscription;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Throwable;

class PushNotificationService
{
    /**
     * Send push notifications to all registered native devices (FCM HTTP v1 + APNs)
     * and Web Push subscriptions for the given user IDs.
     *
     * @param  array<int, int>  $userIds
     * @param  array<string, mixed>  $data
     * @return array{fcm_sent: int, fcm_pruned: int, webpush_sent: int, webpush_pruned: int}
     */
    public function sendToUsers(array $userIds, string $title, string $body, string $url = '/', array $data = []): array
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $userIds), fn (int $id): bool => $id > 0)));
        $summary = [
            'fcm_sent' => 0,
            'fcm_pruned' => 0,
            'webpush_sent' => 0,
            'webpush_pruned' => 0,
        ];

        if ($cleanIds === []) {
            return $summary;
        }

        $fcmResult = $this->sendFcmToUsers($cleanIds, $title, $body, $url, $data);
        $webPushResult = $this->sendWebPushToUsers($cleanIds, $title, $body, $url, $data);

        return [
            'fcm_sent' => $fcmResult['sent'],
            'fcm_pruned' => $fcmResult['pruned'],
            'webpush_sent' => $webPushResult['sent'],
            'webpush_pruned' => $webPushResult['pruned'],
        ];
    }

    /**
     * Register or update a native FCM/APNs device token for a user.
     */
    public function registerDeviceToken(
        int $userId,
        string $token,
        string $platform = 'android',
        ?string $deviceName = null,
        ?string $appVersion = null
    ): DeviceToken {
        return DeviceToken::updateOrCreate(
            ['token' => trim($token)],
            [
                'user_id' => $userId,
                'platform' => in_array($platform, ['android', 'ios', 'web'], true) ? $platform : 'android',
                'device_name' => $deviceName ? mb_substr(trim($deviceName), 0, 150) : null,
                'app_version' => $appVersion ? mb_substr(trim($appVersion), 0, 40) : null,
                'last_seen_at' => now(),
            ]
        );
    }

    /**
     * Deliver notifications via Firebase Cloud Messaging HTTP v1 (including APNs alert payload for iOS).
     *
     * @param  array<int, int>  $userIds
     * @param  array<string, mixed>  $data
     * @return array{sent: int, pruned: int}
     */
    public function sendFcmToUsers(array $userIds, string $title, string $body, string $url = '/', array $data = []): array
    {
        $sent = 0;
        $pruned = 0;

        $credentials = $this->loadFirebaseCredentials();
        if (! $credentials) {
            return ['sent' => 0, 'pruned' => 0];
        }

        $accessToken = $this->fetchGoogleOAuthAccessToken($credentials);
        if (! $accessToken) {
            return ['sent' => 0, 'pruned' => 0];
        }

        $projectId = (string) ($credentials['project_id'] ?? config('services.firebase.project_id'));
        if ($projectId === '') {
            return ['sent' => 0, 'pruned' => 0];
        }

        $tokens = DeviceToken::query()->whereIn('user_id', $userIds)->get();
        if ($tokens->isEmpty()) {
            return ['sent' => 0, 'pruned' => 0];
        }

        $stringData = ['url' => $url];
        foreach ($data as $k => $v) {
            $stringData[(string) $k] = is_scalar($v) ? (string) $v : json_encode($v, JSON_UNESCAPED_UNICODE);
        }

        $endpoint = "https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send";

        foreach ($tokens as $deviceToken) {
            try {
                $response = Http::timeout(8)
                    ->withToken($accessToken)
                    ->post($endpoint, [
                        'message' => [
                            'token' => $deviceToken->token,
                            'notification' => [
                                'title' => $title,
                                'body' => $body,
                            ],
                            'data' => $stringData,
                            'android' => [
                                'priority' => 'HIGH',
                                'notification' => [
                                    'channel_id' => 'deacons_default_channel',
                                    'click_action' => 'FLUTTER_NOTIFICATION_CLICK',
                                    'sound' => 'default',
                                ],
                            ],
                            'apns' => [
                                'headers' => [
                                    'apns-priority' => '10',
                                ],
                                'payload' => [
                                    'aps' => [
                                        'alert' => [
                                            'title' => $title,
                                            'body' => $body,
                                        ],
                                        'sound' => 'default',
                                        'badge' => 1,
                                    ],
                                ],
                            ],
                        ],
                    ]);

                if ($response->successful()) {
                    $sent++;
                    $deviceToken->forceFill(['last_seen_at' => now()])->save();
                } elseif ($this->isUnregisteredFcmResponse($response->status(), $response->body())) {
                    $deviceToken->delete();
                    $pruned++;
                }
            } catch (Throwable $e) {
                Log::warning('FCM notification delivery failed', [
                    'device_token_id' => $deviceToken->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return ['sent' => $sent, 'pruned' => $pruned];
    }

    /**
     * Deliver Web Push notifications via VAPID (supports iOS 16.4+ PWA & desktop browsers).
     *
     * @param  array<int, int>  $userIds
     * @param  array<string, mixed>  $data
     * @return array{sent: int, pruned: int}
     */
    public function sendWebPushToUsers(array $userIds, string $title, string $body, string $url = '/', array $data = []): array
    {
        $sent = 0;
        $pruned = 0;

        $publicKey = (string) config('services.webpush.public_key');
        $privateKey = (string) config('services.webpush.private_key');
        if ($publicKey === '' || $privateKey === '') {
            return ['sent' => 0, 'pruned' => 0];
        }

        $subscriptions = WebPushSubscription::query()->whereIn('user_id', $userIds)->get();
        if ($subscriptions->isEmpty()) {
            return ['sent' => 0, 'pruned' => 0];
        }

        try {
            $webPush = new WebPush([
                'VAPID' => [
                    'subject' => (string) config('services.webpush.subject', 'mailto:admin@deacons.school'),
                    'publicKey' => $publicKey,
                    'privateKey' => $privateKey,
                ],
            ]);

            $payload = json_encode([
                'title' => $title,
                'body' => $body,
                'url' => $url,
                'icon' => '/assets/images/icons/icon-192.png',
                'data' => $data,
            ], JSON_UNESCAPED_UNICODE);

            $subByEndpoint = [];
            foreach ($subscriptions as $record) {
                $subByEndpoint[$record->endpoint] = $record;
                $webPush->queueNotification(
                    Subscription::create([
                        'endpoint' => $record->endpoint,
                        'publicKey' => $record->public_key,
                        'authToken' => $record->auth_token,
                        'contentEncoding' => $record->content_encoding ?: 'aes128gcm',
                    ]),
                    $payload ?: '{}'
                );
            }

            foreach ($webPush->flush() as $report) {
                $endpoint = $report->getEndpoint();
                $record = $subByEndpoint[$endpoint] ?? null;
                if ($report->isSuccess()) {
                    $sent++;
                    if ($record) {
                        $record->forceFill(['last_used_at' => now()])->save();
                    }
                } elseif ($report->isSubscriptionExpired() && $record) {
                    $record->delete();
                    $pruned++;
                }
            }
        } catch (Throwable $e) {
            Log::warning('Web Push batch failed', ['error' => $e->getMessage()]);
        }

        return ['sent' => $sent, 'pruned' => $pruned];
    }

    /**
     * Load Firebase service account JSON cleanly from external path or raw JSON env var.
     *
     * @return array<string, mixed>|null
     */
    private function loadFirebaseCredentials(): ?array
    {
        $rawJson = config('services.firebase.credentials_json');
        if (is_string($rawJson) && trim($rawJson) !== '') {
            $decoded = json_decode($rawJson, true);

            return is_array($decoded) && ! empty($decoded['private_key']) && ! empty($decoded['client_email'])
                ? $decoded
                : null;
        }

        $path = (string) config('services.firebase.credentials_path', '');
        if ($path === '') {
            return null;
        }

        $resolved = is_file($path) ? $path : base_path($path);
        if (! is_file($resolved) || ! is_readable($resolved)) {
            return null;
        }

        $decoded = json_decode((string) file_get_contents($resolved), true);

        return is_array($decoded) && ! empty($decoded['private_key']) && ! empty($decoded['client_email'])
            ? $decoded
            : null;
    }

    /**
     * Sign a Google OAuth2 Service Account JWT using OpenSSL RS256 and exchange for an FCM access token.
     *
     * @param  array<string, mixed>  $credentials
     */
    private function fetchGoogleOAuthAccessToken(array $credentials): ?string
    {
        $cacheKey = 'fcm_oauth_token_'.sha1((string) $credentials['client_email']);

        return Cache::remember($cacheKey, now()->addMinutes(50), function () use ($credentials): ?string {
            $now = time();
            $header = $this->base64UrlEncode((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
            $claim = $this->base64UrlEncode((string) json_encode([
                'iss' => $credentials['client_email'],
                'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => 'https://oauth2.googleapis.com/token',
                'iat' => $now,
                'exp' => $now + 3600,
            ]));

            $signingInput = "{$header}.{$claim}";
            $signature = '';
            $signed = @openssl_sign($signingInput, $signature, (string) $credentials['private_key'], OPENSSL_ALGO_SHA256);
            if (! $signed) {
                return null;
            }

            $jwt = $signingInput.'.'.$this->base64UrlEncode($signature);

            $response = Http::asForm()
                ->timeout(8)
                ->post('https://oauth2.googleapis.com/token', [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $jwt,
                ]);

            if (! $response->successful()) {
                return null;
            }

            $token = $response->json('access_token');

            return is_string($token) && $token !== '' ? $token : null;
        });
    }

    private function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function isUnregisteredFcmResponse(int $status, string $body): bool
    {
        if ($status === 404 || $status === 410) {
            return true;
        }

        return str_contains($body, 'UNREGISTERED')
            || str_contains($body, 'Requested entity was not found')
            || str_contains($body, 'registration-token-not-registered');
    }
}
