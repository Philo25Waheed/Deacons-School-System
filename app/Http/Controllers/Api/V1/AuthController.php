<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;

class AuthController extends Controller
{
    /**
     * Authenticate a mobile/API user with phone or email + password and issue a Sanctum token.
     */
    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'login_input' => ['required', 'string', 'max:150'],
            'password' => ['required', 'string', 'max:255'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        $loginInput = trim($validated['login_input']);
        $throttleKey = 'api-login:'.sha1(($request->ip() ?? '127.0.0.1').'|'.strtolower($loginInput));

        if (RateLimiter::tooManyAttempts($throttleKey, 5)) {
            $seconds = max(1, RateLimiter::availableIn($throttleKey));
            $minutes = max(1, (int) ceil($seconds / 60));

            return response()->json([
                'status' => 'error',
                'message' => "تم حظر المحاولات مؤقتاً لتجاوز الحد الأقصى. يرجى الانتظار {$minutes} دقيقة.",
                'retry_after' => $seconds,
            ], 429);
        }

        $user = $this->findUserByLoginInput($loginInput);

        if (! $user || ! Hash::check($validated['password'], (string) $user->password)) {
            RateLimiter::hit($throttleKey, 300);
            $this->writeAuditLog(null, 'API_LOGIN_FAILED', "Failed API login for: {$loginInput}", $request->ip());

            return response()->json([
                'status' => 'error',
                'message' => 'بيانات الدخول غير صحيحة.',
            ], 401);
        }

        if ($user->status === 'pending') {
            return response()->json([
                'status' => 'error',
                'message' => 'حسابك ما زال قيد المراجعة والموافقة من إدارة المدرسة.',
            ], 403);
        }

        if ($user->status !== 'active') {
            return response()->json([
                'status' => 'error',
                'message' => 'هذا الحساب موقوف أو غير مفعل حالياً.',
            ], 403);
        }

        RateLimiter::clear($throttleKey);

        $deviceName = trim((string) ($validated['device_name'] ?? 'mobile-app'));
        $deviceName = $deviceName !== '' ? $deviceName : 'mobile-app';

        $user->tokens()->where('name', $deviceName)->delete();
        $token = $user->createToken($deviceName)->plainTextToken;

        $this->writeAuditLog((int) $user->id, 'API_LOGIN_SUCCESS', "Mobile/API login ({$deviceName})", $request->ip());

        return response()->json([
            'status' => 'success',
            'token' => $token,
            'token_type' => 'Bearer',
            'user' => $this->formatSafeUser($user),
        ]);
    }

    /**
     * Issue a Sanctum token for an already-authenticated WebView/browser session.
     */
    public function bridgeToken(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        if (! $user) {
            return response()->json(['status' => 'error', 'message' => 'غير مسجل الدخول'], 401);
        }

        $validated = $request->validate([
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        $deviceName = trim((string) ($validated['device_name'] ?? 'capacitor-webview'));
        $deviceName = $deviceName !== '' ? $deviceName : 'capacitor-webview';

        $user->tokens()->where('name', $deviceName)->delete();
        $token = $user->createToken($deviceName)->plainTextToken;

        return response()->json([
            'status' => 'success',
            'token' => $token,
            'token_type' => 'Bearer',
            'user' => $this->formatSafeUser($user),
        ]);
    }

    /**
     * Return safe profile metadata for the currently authenticated user.
     */
    public function me(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();
        if (! $user) {
            return response()->json(['status' => 'error', 'message' => 'غير مسجل الدخول'], 401);
        }

        return response()->json([
            'status' => 'success',
            'user' => $this->formatSafeUser($user),
        ]);
    }

    /**
     * Revoke the active Sanctum token (and optionally unregister a device push token) and clear session state.
     */
    public function logout(Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $request->user();

        if ($user) {
            $currentToken = $user->currentAccessToken();
            if ($currentToken && method_exists($currentToken, 'delete')) {
                $currentToken->delete();
            }

            $deviceToken = trim((string) $request->input('device_token', ''));
            if ($deviceToken !== '' && Schema::hasTable('device_tokens')) {
                DB::table('device_tokens')
                    ->where('user_id', $user->id)
                    ->where('token', $deviceToken)
                    ->delete();
            }

            $this->writeAuditLog((int) $user->id, 'API_LOGOUT', 'Mobile/API logout', $request->ip());
        }

        if ($request->hasSession()) {
            $request->session()->forget('user');
        }

        if (isset($_SESSION['user'])) {
            unset($_SESSION['user']);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'تم تسجيل الخروج بنجاح.',
            'clear_private_cache' => true,
        ]);
    }

    /**
     * Resolve a user by email or Egyptian phone variants.
     */
    private function findUserByLoginInput(string $loginInput): ?User
    {
        if (! function_exists('normalize_phone') || ! function_exists('phone_lookup_variants')) {
            require_once base_path('includes/helpers.php');
        }

        if (filter_var($loginInput, FILTER_VALIDATE_EMAIL) !== false) {
            return User::query()->where('email', $loginInput)->first();
        }

        $variants = phone_lookup_variants(normalize_phone($loginInput));
        if ($variants === []) {
            $variants = [$loginInput];
        }

        return User::query()
            ->where('email', $loginInput)
            ->orWhereIn('phone', $variants)
            ->first();
    }

    /**
     * Format safe user attributes without exposing sensitive columns.
     *
     * @return array<string, mixed>
     */
    private function formatSafeUser(User $user): array
    {
        $user->loadMissing(['stage:id,name_ar', 'grade:id,name_ar', 'classRoom:id,name_ar']);

        return [
            'id' => (int) $user->id,
            'full_name' => $user->full_name ?? $user->name,
            'phone' => $user->phone,
            'email' => $user->email,
            'role' => $user->role,
            'status' => $user->status,
            'church_name' => $user->church_name,
            'deacon_rank' => $user->deacon_rank,
            'gender' => $user->gender,
            'stage_id' => $user->stage_id,
            'stage_name' => $user->stage?->name_ar,
            'grade_id' => $user->grade_id,
            'grade_name' => $user->grade?->name_ar,
            'class_id' => $user->class_id,
            'class_name' => $user->classRoom?->name_ar,
            'profile_pic' => $user->profile_pic ?: 'default-avatar.png',
            'qr_code_token' => $user->qr_code_token,
            'points_balance' => (int) ($user->points_balance ?? 0),
        ];
    }

    /**
     * Record an audit log entry if the audit_logs table exists.
     */
    private function writeAuditLog(?int $userId, string $action, string $details, ?string $ipAddress): void
    {
        try {
            if (Schema::hasTable('audit_logs')) {
                DB::table('audit_logs')->insert([
                    'user_id' => $userId,
                    'action' => $action,
                    'details' => $details,
                    'ip_address' => $ipAddress ?? '127.0.0.1',
                    'created_at' => now(),
                ]);
            }
        } catch (\Throwable) {
            // Avoid interrupting auth responses if audit logging fails.
        }
    }
}
