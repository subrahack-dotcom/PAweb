<?php
// Database configuration
// Railway MySQL variables are supported automatically. You can also set DB_HOST,
// DB_PORT, DB_USER, DB_PASS and DB_NAME as service variables. Never commit secrets.
define('DB_HOST', getenv('DB_HOST') ?: (getenv('MYSQLHOST') ?: 'localhost'));
define('DB_PORT', (int)(getenv('DB_PORT') ?: (getenv('MYSQLPORT') ?: 3306)));
define('DB_USER', getenv('DB_USER') ?: (getenv('MYSQLUSER') ?: ''));
define('DB_PASS', getenv('DB_PASS') ?: (getenv('MYSQLPASSWORD') ?: ''));
define('DB_NAME', getenv('DB_NAME') ?: (getenv('MYSQLDATABASE') ?: ''));

// Load global settings from JSON
$settings_file = __DIR__ . '/settings.json';
$global_settings = ['site_name' => 'Aryanispe', 'site_subtitle' => 'Multipanel', 'telegram_link' => '', 'show_telegram_icon' => '0', 'support_email' => 'admin@example.com', 'logo_path' => '', 'google_client_id' => '', 'google_client_secret' => '', 'deposit_video_url' => '', 'deposit_video_enabled' => '0'];
if (file_exists($settings_file)) {
    $loaded_settings = json_decode(file_get_contents($settings_file), true);
    if (is_array($loaded_settings)) {
        $global_settings = array_merge($global_settings, $loaded_settings);
    }
}

// Global Website Branding Configuration
define('SITE_NAME', $global_settings['site_name']);
define('SITE_SUBTITLE', $global_settings['site_subtitle']);
define('TELEGRAM_LINK', $global_settings['telegram_link']);
define('SHOW_TELEGRAM_ICON', $global_settings['show_telegram_icon']);
define('SUPPORT_EMAIL', $global_settings['support_email'] ?? 'admin@example.com');
// Site logo (relative path to image file e.g. uploads/logos/logo.png). Empty = use default cube icon.
define('LOGO_PATH', $global_settings['logo_path'] ?? '');
// Google OAuth credentials (editable from admin Settings panel)
define('GOOGLE_CLIENT_ID', $global_settings['google_client_id'] ?? '');
define('GOOGLE_CLIENT_SECRET', $global_settings['google_client_secret'] ?? '');
// Deposit "How To" YouTube video URL (editable from admin Settings panel).
// Used by wallet.php for the "HOW TO DEPOSIT?" button popup.
define('DEPOSIT_VIDEO_URL', $global_settings['deposit_video_url'] ?? '');
define('DEPOSIT_VIDEO_ENABLED', $global_settings['deposit_video_enabled'] ?? '0');
// Google OAuth redirect URI (this site's callback). Auto-detects protocol + host.
// Proxy-aware: works behind Cloudflare / LiteSpeed / nginx / Apache reverse proxies.
(function() {
    $gIsHttps = false;
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        $gIsHttps = true;
    } elseif (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strpos($_SERVER['HTTP_X_FORWARDED_PROTO'], 'https') === 0) {
        $gIsHttps = true;
    } elseif (!empty($_SERVER['HTTP_X_FORWARDED_SSL']) && $_SERVER['HTTP_X_FORWARDED_SSL'] === 'on') {
        $gIsHttps = true;
    } elseif (!empty($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443) {
        $gIsHttps = true;
    } elseif (!empty($_SERVER['REQUEST_SCHEME']) && $_SERVER['REQUEST_SCHEME'] === 'https') {
        $gIsHttps = true;
    }
    $gScheme = $gIsHttps ? 'https' : 'http';
    $gHost   = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $gDir    = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/\\');
    define('GOOGLE_REDIRECT_URI', $gScheme . '://' . $gHost . $gDir . '/google-callback.php');
})();
// Global Exception Handler for beautiful error pages on ANY fatal error (like missing tables)
set_exception_handler(function($e) {
    error_log("[MultiPanelX Error] " . $e->getMessage());
    http_response_code(500);
    $err = htmlspecialchars($e->getMessage());
    die('<!DOCTYPE html><html><head><meta charset="UTF-8"><title>System Error</title>'
    . '<style>*{margin:0;padding:0;box-sizing:border-box}body{background:#0f0f0f;color:#fff;font-family:system-ui,sans-serif;display:flex;align-items:center;justify-content:center;min-height:100vh;padding:24px}'
    . '.box{background:#1a1a1a;border:1px solid #ef444450;border-radius:16px;padding:36px;max-width:600px;width:100%}'
    . 'h1{font-size:18px;font-weight:700;color:#ef4444;margin-bottom:16px}'
    . '.err{background:#0f0f0f;border:1px solid #2a2a2a;border-radius:8px;padding:14px 16px;font-family:monospace;font-size:13px;color:#f87171;word-break:break-all}'
    . '</style></head><body><div class="box">'
    . '<h1>&#9888; System Error</h1>'
    . '<div class="err">' . $err . '</div>'
    . '</div></body></html>');
});

// Create database connection
function getDBConnection()
{
    static $pdo = null;
    if ($pdo === null) {
        // Will throw PDOException on failure which is caught by the global handler above
        $pdo = new PDO("mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=utf8mb4", DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_TIMEOUT => 10]);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }
    return $pdo;
}
