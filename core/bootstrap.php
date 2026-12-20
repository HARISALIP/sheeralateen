<?php
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);
/**
 * bootstrap.php
 * ---------------------------------------------------------
 * Include this one file at the top of every /admin and /branch
 * page. It loads config, starts a properly configured session,
 * and pulls in the shared classes.
 */

require_once __DIR__ . '/../config/config.php';

// Enforce Jeddah / Saudi Arabia timezone (UTC+3)
date_default_timezone_set('Asia/Riyadh');

// Configure session lifetime (support persistent sessions up to 30 days)
$hasRemember = !empty($_COOKIE['bms_remember']);
$sessionLifetime = 30 * 86400; // 30 days in seconds
ini_set('session.gc_maxlifetime', (string) $sessionLifetime);

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => $sessionLifetime,
        'path'     => '/',
        'secure'   => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_name(SESSION_NAME);
    session_start();
}

// Prevent browser stale caching across admin & manager panels
if (!headers_sent() && php_sapi_name() !== 'cli') {
    header("Cache-Control: no-cache, no-store, must-revalidate, max-age=0");
    header("Pragma: no-cache");
    header("Expires: 0");
}

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/ActivityLogger.php';
require_once __DIR__ . '/Auth.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/lang.php';
require_once __DIR__ . '/helpers.php';

require_once __DIR__ . '/ShopifyService.php';
require_once __DIR__ . '/SyncQueue.php';
require_once __DIR__ . '/ShopifySyncService.php';
require_once __DIR__ . '/LeajlakService.php';
require_once __DIR__ . '/GeoService.php';
require_once __DIR__ . '/InventoryService.php';

// Auto-authenticate via persistent Remember Me token if session is absent
if (!Auth::isLoggedIn() && $hasRemember) {
    try {
        Auth::checkRememberMe(Database::getConnection());
    } catch (\Throwable $e) {
        error_log('Auto remember-me failed: ' . $e->getMessage());
    }
}
