<?php
require_once __DIR__.'/../config/config.php';
require_once __DIR__.'/../config/session.php';
require_once __DIR__.'/../includes/csrf.php';
require_once __DIR__.'/../includes/helpers.php';
require_once __DIR__.'/../includes/auth_check.php';

if (! headers_sent()) {
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('X-XSS-Protection: 1; mode=block');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(self), microphone=(self), geolocation=(self)');
}
$headerAuthUserId = ! empty($_SESSION['user']['id']) ? (int) $_SESSION['user']['id'] : 0;
$headerClearPrivateCache = ! empty($_SESSION['mobile_clear_private_cache']) || isset($_GET['logged_out']);
if (isset($_SESSION['mobile_clear_private_cache'])) {
    unset($_SESSION['mobile_clear_private_cache']);
}
$reverbKey = (string) (function_exists('env') ? env('REVERB_APP_KEY', '') : '');
$reverbHost = (string) (function_exists('env') ? env('REVERB_HOST', 'localhost') : 'localhost');
$reverbPort = (string) (function_exists('env') ? env('REVERB_PORT', '8080') : '8080');
$reverbScheme = (string) (function_exists('env') ? env('REVERB_SCHEME', 'https') : 'https');
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="base-url" content="<?= BASE_URL ?>">
    <meta name="csrf-token" content="<?= htmlspecialchars(generate_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
    <meta name="auth-user-id" content="<?= $headerAuthUserId ?>">
    <meta name="mobile-clear-cache" content="<?= $headerClearPrivateCache ? '1' : '0' ?>">
    <?php if ($reverbKey !== '') { ?>
        <meta name="reverb-key" content="<?= htmlspecialchars($reverbKey, ENT_QUOTES, 'UTF-8') ?>">
        <meta name="reverb-host" content="<?= htmlspecialchars($reverbHost, ENT_QUOTES, 'UTF-8') ?>">
        <meta name="reverb-port" content="<?= htmlspecialchars($reverbPort, ENT_QUOTES, 'UTF-8') ?>">
        <meta name="reverb-scheme" content="<?= htmlspecialchars($reverbScheme, ENT_QUOTES, 'UTF-8') ?>">
    <?php } ?>
    <title><?= isset($pageTitle) ? sanitize($pageTitle).' | '.APP_NAME : APP_NAME ?></title>
    
    <!-- Favicon / Brand Logo & iOS Home Screen Icons -->
    <link rel="icon" type="image/png" href="<?= BASE_URL ?>assets/images/icons/icon-192.png">
    <link rel="apple-touch-icon" sizes="180x180" href="<?= BASE_URL ?>assets/images/icons/apple-touch-icon-180.png">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="مدرسة الشمامسة">
    <meta name="mobile-web-app-capable" content="yes">
    
    <!-- PWA Manifest -->
    <link rel="manifest" href="<?= BASE_URL ?>manifest.json">
    <meta name="theme-color" content="#1e3a8a">
    
    <!-- Cairo Font -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Cairo:wght@300;400;600;700;800;900&display=swap" rel="stylesheet">
    
    <!-- Main Style CSS -->
    <link rel="stylesheet" href="<?= BASE_URL ?>assets/css/style.css?v=<?= file_exists(__DIR__.'/../assets/css/style.css') ? filemtime(__DIR__.'/../assets/css/style.css') : '1.1' ?>">
    
    <!-- Inline Theme Initializer -->
    <script>
        (function() {
            const savedTheme = localStorage.getItem('theme') || 'light';
            document.documentElement.setAttribute('data-theme', savedTheme);
        })();
    </script>
</head>
<body>
