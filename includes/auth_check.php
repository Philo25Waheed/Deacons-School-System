<?php

// Authorization & Access Control Middleware

require_once __DIR__.'/../config/session.php';
require_once __DIR__.'/../config/config.php';

if (! function_exists('getCurrentUser')) {
    function getCurrentUser(): ?array
    {
        return $_SESSION['user'] ?? null;
    }
}

if (! function_exists('isLoggedIn')) {
    function isLoggedIn(): bool
    {
        return isset($_SESSION['user']) && ! empty($_SESSION['user']['id']);
    }
}

if (! function_exists('require_login')) {
    function require_login(): void
    {
        if (! isLoggedIn()) {
            $_SESSION['flash_error'] = 'يرجى تسجيل الدخول للوصول إلى هذه الصفحة.';
            header('Location: '.BASE_URL.'authentication/login.php');
            exit;
        }
    }
}

if (! function_exists('redirect_to_dashboard')) {
    /**
     * Redirect the user to their role-specific dashboard (or login if unknown).
     */
    function redirect_to_dashboard(string $role): void
    {
        $allowedDashboards = ['admin', 'servant', 'student', 'parent'];
        $target = in_array($role, $allowedDashboards, true)
            ? BASE_URL."{$role}/index.php"
            : BASE_URL.'authentication/login.php';

        header('Location: '.$target);
        exit;
    }
}

if (! function_exists('require_role')) {
    function require_role(string ...$roles): void
    {
        require_login();
        $userRole = $_SESSION['user']['role'] ?? '';
        if (! in_array($userRole, $roles, true)) {
            $_SESSION['flash_error'] = 'ليس لديك صلاحية للوصول إلى هذه الصفحة.';
            redirect_to_dashboard($userRole);
        }
    }
}
