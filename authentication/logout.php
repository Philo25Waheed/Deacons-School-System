<?php

require_once __DIR__.'/../config/config.php';
require_once __DIR__.'/../config/session.php';
require_once __DIR__.'/../includes/helpers.php';

if (isset($_SESSION['user']['id'])) {
    if (function_exists('log_action')) {
        log_action($_SESSION['user']['id'], 'LOGOUT', 'User logged out');
    }
    try {
        if (function_exists('getDB')) {
            $db = getDB();
            $db->prepare("DELETE FROM personal_access_tokens WHERE tokenable_id = ? AND name LIKE 'capacitor%'")
                ->execute([(int) $_SESSION['user']['id']]);
        }
    } catch (Throwable $e) {
        // Ignore if personal_access_tokens table is not yet migrated
    }
}

$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params['path'], $params['domain'],
        $params['secure'], $params['httponly']
    );
}

session_destroy();
session_start();
$_SESSION['flash_success'] = 'تم تسجيل الخروج بنجاح.';
$_SESSION['mobile_clear_private_cache'] = true;
header('Location: '.BASE_URL.'authentication/login.php?logged_out=1');
exit;
