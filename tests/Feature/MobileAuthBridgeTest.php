<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MobileAuthBridgeTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(array $overrides = []): User
    {
        $user = new User;
        $fullName = $overrides['full_name'] ?? 'شماس اختبار';
        if (Schema::hasColumn('users', 'name')) {
            $user->name = $fullName;
        }
        $user->full_name = $fullName;
        $user->phone = $overrides['phone'] ?? '01099998888';
        $user->email = $overrides['email'] ?? 'student.test@deacons.school';
        $user->password = Hash::make($overrides['password'] ?? 'Secret@123');
        $user->role = $overrides['role'] ?? 'student';
        $user->status = $overrides['status'] ?? 'active';
        $user->save();

        return $user;
    }

    public function test_mobile_api_login_issues_sanctum_token_and_me_endpoint_works(): void
    {
        $user = $this->createUser();

        $loginRes = $this->postJson('/api/v1/auth/login', [
            'login_input' => '01099998888',
            'password' => 'Secret@123',
            'device_name' => 'android-pixel-test',
        ]);

        $loginRes->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'token_type' => 'Bearer',
                'user' => [
                    'id' => $user->id,
                    'full_name' => 'شماس اختبار',
                    'role' => 'student',
                ],
            ]);

        $token = $loginRes->json('token');
        $this->assertNotEmpty($token);

        $meRes = $this->withToken($token)->getJson('/api/v1/auth/me');
        $meRes->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'user' => ['id' => $user->id],
            ]);

        $logoutRes = $this->withToken($token)->postJson('/api/v1/auth/logout');
        $logoutRes->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'clear_private_cache' => true,
            ]);

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_mobile_api_login_rejects_pending_and_suspended_accounts(): void
    {
        $this->createUser(['phone' => '01011112222', 'email' => 'pending@deacons.school', 'status' => 'pending']);
        $this->createUser(['phone' => '01011113333', 'email' => 'suspended@deacons.school', 'status' => 'suspended']);

        $this->postJson('/api/v1/auth/login', [
            'login_input' => '01011112222',
            'password' => 'Secret@123',
        ])->assertStatus(403);

        $this->postJson('/api/v1/auth/login', [
            'login_input' => '01011113333',
            'password' => 'Secret@123',
        ])->assertStatus(403);
    }

    public function test_session_authenticated_webview_can_mint_bridge_token(): void
    {
        $user = $this->createUser(['phone' => '01055556666', 'email' => 'bridge@deacons.school']);

        $this->getJson('/api/v1/auth/me')->assertStatus(401);

        $bridgeRes = $this->withHeaders([
            'Referer' => 'http://localhost/',
        ])->withSession([
            'user' => ['id' => $user->id, 'role' => 'student'],
        ])->postJson('/api/v1/auth/bridge-token', [
            'device_name' => 'capacitor-android',
        ]);

        $bridgeRes->assertStatus(200)
            ->assertJson(['status' => 'success'])
            ->assertJsonStructure(['token', 'user' => ['id', 'role']]);
    }

    public function test_security_headers_allow_geolocation_microphone_and_wss(): void
    {
        $response = $this->get('/');
        $response->assertStatus(200);
        $response->assertHeader('Permissions-Policy', 'camera=(self), microphone=(self), geolocation=(self)');
        $csp = $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString('wss:', (string) $csp);
    }
}
