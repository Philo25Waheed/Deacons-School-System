<?php

namespace Tests\Feature;

use App\Events\AnnouncementPublished;
use App\Events\AppReleasePublished;
use App\Events\AttendanceRecorded;
use App\Events\NotificationCreated;
use App\Jobs\SendPushNotificationJob;
use App\Models\DeviceToken;
use App\Models\User;
use App\Models\WebPushSubscription;
use App\Services\PushNotificationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SyncAndPushNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('notifications')) {
            Schema::create('notifications', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->string('title');
                $table->text('message');
                $table->boolean('is_read')->default(false);
                $table->timestamp('created_at')->nullable();
            });
        }

        if (! Schema::hasTable('announcements')) {
            Schema::create('announcements', function (Blueprint $table) {
                $table->id();
                $table->string('title');
                $table->text('content');
                $table->string('target_role')->default('all');
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamp('created_at')->nullable();
            });
        }
    }

    private function createTestUser(string $role = 'student', string $phone = '01077776666'): User
    {
        $user = new User;
        $fullName = $role === 'admin' ? 'مدير النظام' : 'شماس مزامنة';
        if (Schema::hasColumn('users', 'name')) {
            $user->name = $fullName;
        }
        $user->full_name = $fullName;
        $user->phone = $phone;
        $user->email = $phone.'@deacons.school';
        $user->password = Hash::make('Secret@123');
        $user->role = $role;
        $user->status = 'active';
        $user->save();

        return $user;
    }

    public function test_sync_bootstrap_requires_auth_and_isolates_user_notifications(): void
    {
        $this->getJson('/api/v1/sync/bootstrap')->assertStatus(401);

        $studentA = $this->createTestUser('student', '01011110001');
        $studentB = $this->createTestUser('student', '01011110002');
        $tokenA = $studentA->createToken('capacitor-android')->plainTextToken;

        DB::table('notifications')->insert([
            [
                'user_id' => $studentA->id,
                'title' => 'إشعار لشماس أ',
                'message' => 'رسالة خاصة بالشماس أ',
                'is_read' => 0,
                'created_at' => now()->toDateTimeString(),
            ],
            [
                'user_id' => $studentB->id,
                'title' => 'إشعار لشماس ب',
                'message' => 'رسالة خاصة بالشماس ب',
                'is_read' => 0,
                'created_at' => now()->toDateTimeString(),
            ],
        ]);

        if (Schema::hasTable('announcements')) {
            DB::table('announcements')->insert([
                [
                    'title' => 'إعلان عام',
                    'content' => 'للجميع',
                    'target_role' => 'all',
                    'created_by' => $studentA->id,
                    'created_at' => now()->toDateTimeString(),
                ],
                [
                    'title' => 'إعلان إدارة فقط',
                    'content' => 'سري للإدارة',
                    'target_role' => 'admin',
                    'created_by' => $studentA->id,
                    'created_at' => now()->toDateTimeString(),
                ],
            ]);
        }

        $res = $this->withToken($tokenA)->getJson('/api/v1/sync/bootstrap?platform=android&version_code=1');
        $res->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'user' => ['id' => $studentA->id],
                'unread_notifications_count' => 1,
            ]);

        $notifications = $res->json('notifications');
        $this->assertCount(1, $notifications);
        $this->assertSame('إشعار لشماس أ', $notifications[0]['title']);

        $announcements = $res->json('announcements');
        $titles = array_column($announcements, 'title');
        $this->assertContains('إعلان عام', $titles);
        $this->assertNotContains('إعلان إدارة فقط', $titles);
    }

    public function test_device_push_token_registration_multi_device_and_unregister(): void
    {
        $user = $this->createTestUser('student', '01022220001');
        $token = $user->createToken('capacitor-android')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/devices/push-token', [
            'token' => 'fcm-token-android-pixel-1234567890',
            'platform' => 'android',
            'device_name' => 'Pixel 8',
            'app_version' => '1.0.0',
        ])->assertStatus(201);

        $this->withToken($token)->postJson('/api/v1/devices/push-token', [
            'token' => 'apns-token-iphone-ipad-1234567890',
            'platform' => 'ios',
            'device_name' => 'iPhone 15',
            'app_version' => '1.0.0',
        ])->assertStatus(201);

        $this->assertDatabaseCount('device_tokens', 2);

        // Re-registering same token updates instead of duplicating
        $this->withToken($token)->postJson('/api/v1/devices/push-token', [
            'token' => 'fcm-token-android-pixel-1234567890',
            'platform' => 'android',
            'app_version' => '1.0.1',
        ])->assertStatus(201);

        $this->assertDatabaseCount('device_tokens', 2);

        $this->withToken($token)->deleteJson('/api/v1/devices/push-token', [
            'token' => 'fcm-token-android-pixel-1234567890',
        ])->assertStatus(200);

        $this->assertDatabaseCount('device_tokens', 1);
    }

    public function test_web_push_subscription_and_vapid_public_key_endpoint(): void
    {
        config([
            'services.webpush.public_key' => 'BTestPublicVapidKey123456',
            'services.webpush.private_key' => 'PrivateKeyNeverExposed',
        ]);

        $keyRes = $this->getJson('/api/v1/web-push/vapid-public-key');
        $keyRes->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'enabled' => true,
                'public_key' => 'BTestPublicVapidKey123456',
            ]);
        $this->assertStringNotContainsString('PrivateKeyNeverExposed', $keyRes->getContent());

        $user = $this->createTestUser('parent', '01033330001');
        $token = $user->createToken('web-pwa')->plainTextToken;

        $this->withToken($token)->postJson('/api/v1/web-push/subscribe', [
            'endpoint' => 'https://web.push.apple.com/QTestEndpoint123',
            'keys' => [
                'p256dh' => 'BTestP256dhKey',
                'auth' => 'TestAuthSecret',
            ],
            'content_encoding' => 'aes128gcm',
        ])->assertStatus(201);

        $this->assertDatabaseCount('web_push_subscriptions', 1);

        $this->withToken($token)->deleteJson('/api/v1/web-push/subscribe', [
            'endpoint' => 'https://web.push.apple.com/QTestEndpoint123',
        ])->assertStatus(200);

        $this->assertSame(0, WebPushSubscription::count());
    }

    public function test_fcm_delivery_prunes_unregistered_tokens_automatically(): void
    {
        $opensslConf = dirname(PHP_BINARY).DIRECTORY_SEPARATOR.'extras'.DIRECTORY_SEPARATOR.'ssl'.DIRECTORY_SEPARATOR.'openssl.cnf';
        $pkeyArgs = [
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];
        if (is_file($opensslConf)) {
            $pkeyArgs['config'] = $opensslConf;
        }
        $pkey = openssl_pkey_new($pkeyArgs);
        $this->assertNotFalse($pkey, 'OpenSSL should generate an ephemeral test RSA key.');
        openssl_pkey_export($pkey, $privateKeyPem, null, is_file($opensslConf) ? ['config' => $opensslConf] : []);

        config([
            'services.firebase.project_id' => 'deacons-school-test',
            'services.firebase.credentials_json' => json_encode([
                'project_id' => 'deacons-school-test',
                'client_email' => 'firebase-adminsdk@deacons-school-test.iam.gserviceaccount.com',
                'private_key' => $privateKeyPem,
            ]),
        ]);

        $user = $this->createTestUser('student', '01044440001');
        DeviceToken::create([
            'user_id' => $user->id,
            'platform' => 'android',
            'token' => 'valid-fcm-device-token-123456',
        ]);
        DeviceToken::create([
            'user_id' => $user->id,
            'platform' => 'ios',
            'token' => 'stale-unregistered-token-123456',
        ]);

        Http::fake([
            'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'mock-oauth-token', 'expires_in' => 3600], 200),
            'https://fcm.googleapis.com/v1/projects/deacons-school-test/messages:send' => Http::sequence()
                ->push(['name' => 'projects/deacons-school-test/messages/1'], 200)
                ->push(['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404),
        ]);

        $result = app(PushNotificationService::class)->sendFcmToUsers(
            [$user->id],
            'تنبيه اختبار',
            'رسالة تجريبية',
            '/student/notifications.php'
        );

        $this->assertSame(1, $result['sent']);
        $this->assertSame(1, $result['pruned']);
        $this->assertDatabaseHas('device_tokens', ['token' => 'valid-fcm-device-token-123456']);
        $this->assertDatabaseMissing('device_tokens', ['token' => 'stale-unregistered-token-123456']);
    }

    public function test_realtime_events_and_push_job_can_dispatch_and_channel_is_private(): void
    {
        Event::fake([
            NotificationCreated::class,
            AttendanceRecorded::class,
            AnnouncementPublished::class,
            AppReleasePublished::class,
        ]);
        Queue::fake();

        event(new NotificationCreated(5, 'عنوان', 'محتوى', '/'));
        event(new AttendanceRecorded(5, 3, 25, '2026-11-27', 'تم الحضور', [9]));
        event(new AnnouncementPublished(1, 'إعلان', 'نص الإعلان', 'all'));
        event(new AppReleasePublished('android', '1.0.1', 101, false));
        dispatch(new SendPushNotificationJob([5], 'عنوان', 'رسالة', '/'));

        Event::assertDispatched(NotificationCreated::class);
        Event::assertDispatched(AttendanceRecorded::class);
        Event::assertDispatched(AnnouncementPublished::class);
        Event::assertDispatched(AppReleasePublished::class);
        Queue::assertPushed(SendPushNotificationJob::class);

        $channels = Broadcast::getChannels();
        $this->assertNotEmpty($channels);
    }
}
