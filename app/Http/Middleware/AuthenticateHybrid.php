<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateHybrid
{
    /**
     * Authenticate an API request via Sanctum Bearer token or an active web session.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = Auth::guard('sanctum')->user();

        if (! $user instanceof User) {
            $user = $this->resolveSessionUser($request);
        }

        if (! $user instanceof User) {
            return response()->json([
                'status' => 'error',
                'message' => 'غير مصرح لك بالوصول. يرجى تسجيل الدخول أولاً.',
            ], 401);
        }

        if (($user->status ?? '') !== 'active') {
            return response()->json([
                'status' => 'error',
                'message' => 'الحساب غير مفعل حالياً.',
            ], 403);
        }

        if ($roles !== [] && ! in_array($user->role, $roles, true)) {
            return response()->json([
                'status' => 'error',
                'message' => 'ليس لديك صلاحية تنفيذ هذا الإجراء.',
            ], 403);
        }

        Auth::setUser($user);
        $request->setUserResolver(static fn (): User => $user);

        return $next($request);
    }

    /**
     * Resolve an authenticated User model from Laravel or legacy native PHP session.
     */
    private function resolveSessionUser(Request $request): ?User
    {
        $sessionUser = null;

        if ($request->hasSession()) {
            $sessionUser = $request->session()->get('user');
        }

        if (! is_array($sessionUser) && app()->bound('session')) {
            $laravelSession = app('session');
            if (method_exists($laravelSession, 'get')) {
                $candidate = $laravelSession->get('user');
                if (is_array($candidate)) {
                    $sessionUser = $candidate;
                }
            }
        }

        if (! is_array($sessionUser) && session_status() === PHP_SESSION_NONE && php_sapi_name() !== 'cli') {
            $sessionConfigPath = config_path('session.php');
            if (is_file($sessionConfigPath)) {
                require_once $sessionConfigPath;
            }
        }

        if (! is_array($sessionUser) && isset($_SESSION['user']) && is_array($_SESSION['user'])) {
            $sessionUser = $_SESSION['user'];
        }

        $userId = isset($sessionUser['id']) ? (int) $sessionUser['id'] : 0;
        if ($userId <= 0) {
            return null;
        }

        return User::query()->find($userId);
    }
}
