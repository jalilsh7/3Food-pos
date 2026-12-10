<?php
/** Copyright (c) 2026 PersiaCoder. All rights reserved in this original component.
 * Product: PERSIACODER-POS | Component: PCPOS-PUBLIC-API
 */
declare(strict_types=1);

date_default_timezone_set('UTC');

require_once dirname(__DIR__, 2) . '/private/error-logger.php';
require_once dirname(__DIR__, 2) . '/private/api-bootstrap.php';

/**
 * PersiaCoder POS - PHP API dispatcher.
 * Shared security/database helpers and business routes are loaded from private modules.
 */

$configPath = dirname(__DIR__, 2) . '/private/config.php';
if (!is_file($configPath)) {
    json_response(['ok' => false, 'error' => 'server_not_configured', 'message' => 'تنظیمات سرور انجام نشده است'], 503);
}
$config = require $configPath;
require_once dirname(__DIR__, 2) . '/private/birthday-sms.php';
require_once dirname(__DIR__, 2) . '/private/birthday-sms-inbox.php';
if (!is_array($config) || strlen((string)($config['app_key'] ?? '')) < 32) {
    json_response(['ok' => false, 'error' => 'server_not_configured', 'message' => 'کلید امنیتی سرور تنظیم نشده است'], 503);
}


$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$path = preg_replace('#^.*?/api(?:/v1)?#', '', $path) ?: '/';
$path = '/' . trim($path, '/');

if (!in_array($method, ['GET','POST','PATCH','DELETE'], true)) {
    header('Allow: GET, POST, PATCH, DELETE');
    json_response(['ok' => false, 'error' => 'method_not_allowed'], 405);
}

if (in_array($method, ['POST','PATCH','DELETE'], true)) same_origin_guard();
$pdo = db($config);
start_secure_session($config);

if ($method === 'GET' && $path === '/health') {
    $pdo->query('SELECT 1');
    json_response(['ok' => true, 'service' => '3food-pos-php-api', 'database' => 'mysql']);
}

/*
 * Public PWA metadata and icon endpoints. These must stay before session/RBAC
 * enforcement so browsers can read the manifest and app icon before login.
 */
if ($method === 'GET' && $path === '/pwa/manifest') {
    $storedAppearance = $pdo->query('SELECT settings FROM app_appearance_settings WHERE id = 1')->fetchColumn();
    $appearance = is_string($storedAppearance) ? json_decode($storedAppearance, true) : null;
    $logoUrl = is_array($appearance) ? ($appearance['logoUrl'] ?? null) : null;
    $hasUploadedLogo = is_string($logoUrl) && preg_match('#^/uploads/appearance/[a-f0-9]{32}\\.(png|jpg|webp)$#D', $logoUrl);
    $logoMime = 'image/png';
    if ($hasUploadedLogo && !extension_loaded('gd')) {
        $logoPathForMime = dirname(__DIR__, 2) . '/public' . $logoUrl;
        $logoInfo = is_file($logoPathForMime) ? @getimagesize($logoPathForMime) : false;
        if (is_array($logoInfo) && in_array($logoInfo['mime'] ?? '', ['image/png', 'image/jpeg', 'image/webp'], true)) {
            $logoMime = $logoInfo['mime'];
        }
    }
    $iconSize192 = extension_loaded('gd') ? '192x192' : 'any';
    $iconSize512 = extension_loaded('gd') ? '512x512' : 'any';
    $icons = $hasUploadedLogo
        ? [
            ['src' => '/api/v1/pwa/icon?size=192', 'sizes' => $iconSize192, 'type' => $logoMime, 'purpose' => 'any maskable'],
            ['src' => '/api/v1/pwa/icon?size=512', 'sizes' => $iconSize512, 'type' => $logoMime, 'purpose' => 'any maskable'],
          ]
        : [
            ['src' => '/icons/3food-192.png', 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
            ['src' => '/icons/3food-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
          ];
    header('Content-Type: application/manifest+json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo json_encode([
        'id' => '/', 'name' => 'PersiaCoder POS', 'short_name' => 'PersiaCoder',
        'description' => 'صندوق فروشگاهی PersiaCoder POS', 'lang' => 'fa', 'dir' => 'rtl',
        'start_url' => '/', 'scope' => '/', 'display' => 'standalone',
        'display_override' => ['standalone', 'minimal-ui'], 'orientation' => 'any',
        'background_color' => '#f5f7f5', 'theme_color' => '#087f68',
        'categories' => ['business', 'productivity'], 'icons' => $icons,
      ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}

if ($method === 'GET' && $path === '/pwa/icon') {
    $size = filter_input(INPUT_GET, 'size', FILTER_VALIDATE_INT);
    if (!in_array($size, [64, 180, 192, 512], true)) $size = 192;
    $storedAppearance = $pdo->query('SELECT settings FROM app_appearance_settings WHERE id = 1')->fetchColumn();
    $appearance = is_string($storedAppearance) ? json_decode($storedAppearance, true) : null;
    $logoUrl = is_array($appearance) ? ($appearance['logoUrl'] ?? null) : null;
    if (!is_string($logoUrl) || !preg_match('#^/uploads/appearance/[a-f0-9]{32}\\.(png|jpg|webp)$#D', $logoUrl)) {
        $fallback = dirname(__DIR__) . '/icons/3food-192.png';
        $fallbackBytes = is_file($fallback) ? file_get_contents($fallback) : false;
        if (is_string($fallbackBytes)) {
            header('Content-Type: image/png');
            header('Cache-Control: no-store');
            echo $fallbackBytes;
            exit;
        }
        http_response_code(404);
        header('Cache-Control: no-store');
        exit;
    }
    $logoPath = dirname(__DIR__, 2) . '/public' . $logoUrl;
    $binary = is_file($logoPath) ? file_get_contents($logoPath) : false;
    if (!is_string($binary) || $binary === '') {
        http_response_code(404);
        header('Cache-Control: no-store');
        exit;
    }

    // When GD is available, make a square, padded PNG so Android/desktop
    // launchers can mask the exact uploaded logo without cropping its edges.
    if (function_exists('imagecreatefromstring') && function_exists('imagecreatetruecolor')) {
        $source = @imagecreatefromstring($binary);
        if ($source !== false) {
            $sourceWidth = imagesx($source); $sourceHeight = imagesy($source);
            $canvas = imagecreatetruecolor($size, $size);
            imagealphablending($canvas, false); imagesavealpha($canvas, true);
            $transparent = imagecolorallocatealpha($canvas, 255, 255, 255, 127);
            imagefilledrectangle($canvas, 0, 0, $size, $size, $transparent);
            $scale = min(($size * 0.78) / max(1, $sourceWidth), ($size * 0.78) / max(1, $sourceHeight));
            $width = max(1, (int) round($sourceWidth * $scale));
            $height = max(1, (int) round($sourceHeight * $scale));
            imagecopyresampled($canvas, $source, (int) floor(($size - $width) / 2), (int) floor(($size - $height) / 2), 0, 0, $width, $height, $sourceWidth, $sourceHeight);
            ob_start(); imagepng($canvas); $png = ob_get_clean();
            imagedestroy($source); imagedestroy($canvas);
            if (is_string($png) && $png !== '') {
                header('Content-Type: image/png');
                header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
                header('X-Content-Type-Options: nosniff');
                echo $png;
                exit;
            }
        }
    }

    $imageInfo = @getimagesizefromstring($binary);
    $mime = is_array($imageInfo) ? ($imageInfo['mime'] ?? 'application/octet-stream') : 'application/octet-stream';
    if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
        http_response_code(415);
        exit;
    }
    header('Content-Type: ' . $mime);
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('X-Content-Type-Options: nosniff');
    echo $binary;
    exit;
}

// Newly created users must complete their forced password change before any
// business API can be used. Keep only the session introspection, logout and
// password-change endpoints available so the restriction is server-enforced.
$sessionUser = current_user($pdo);
enforce_api_permission($pdo, $sessionUser, $path, $method);
if ($sessionUser && $sessionUser['must_change_password'] &&
    !in_array($path, ['/preflight', '/setup/status', '/auth/me', '/auth/logout', '/auth/change-password'], true)) {
    json_response([
        'ok' => false,
        'error' => 'password_change_required',
        'message' => 'برای ادامه ابتدا رمز عبور موقت خود را تغییر دهید',
    ], 403);
}


/* Network payment terminal management and local-agent queue. */
require_once dirname(__DIR__, 2) . '/private/routes/terminals.php';
if ($method === 'GET' && $path === '/preflight') {
    $requiredTables = [
        'app_users', 'app_login_attempts', 'app_audit_logs', 'app_install_state', 'app_appearance_settings', 'app_role_permissions',
        'pos_records', 'pos_counters', 'pos_orders', 'pos_order_effects',
        'pos_discount_redemptions', 'pos_data_archive', 'app_terminal_agents', 'pos_payment_terminals', 'pos_terminal_payments',
    ];
    $tableStmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND ENGINE = "InnoDB"'
    );
    $missingTables = [];
    foreach ($requiredTables as $table) {
        $tableStmt->execute([$table]);
        if ((int)$tableStmt->fetchColumn() !== 1) $missingTables[] = $table;
    }
    $checks = [
        'php_version' => version_compare(PHP_VERSION, '8.1.0', '>='),
        'pdo_mysql' => extension_loaded('pdo_mysql'),
        'json' => extension_loaded('json'),
        'database_connection' => true,
        'innodb_schema' => count($missingTables) === 0,
        'https' => request_is_https(),
    ];
    $setupRequired = null;
    if ($checks['innodb_schema']) {
        $setupCompleted = (int)$pdo->query('SELECT setup_completed FROM app_install_state WHERE id = 1')->fetchColumn() === 1;
        $usersCount = (int)$pdo->query('SELECT COUNT(*) FROM app_users')->fetchColumn();
        $setupRequired = !$setupCompleted && $usersCount === 0;
    }
    $coreReady = $checks['php_version'] && $checks['pdo_mysql'] && $checks['json']
        && $checks['database_connection'] && $checks['innodb_schema'];
    json_response([
        'ok' => true,
        'service' => '3food-pos-php-api',
        'php_version' => PHP_VERSION,
        'checks' => $checks,
        'missing_innodb_tables' => $missingTables,
        'setup_required' => $setupRequired,
        'production_ready' => $coreReady && $checks['https'],
    ]);
}

require_once dirname(__DIR__, 2) . '/private/routes/appearance.php';
require_once dirname(__DIR__, 2) . '/private/routes/auth-users.php';
require_once dirname(__DIR__, 2) . '/private/routes/inventory.php';
require_once dirname(__DIR__, 2) . '/private/routes/inventory-backup.php';
require_once dirname(__DIR__, 2) . '/private/routes/records-bootstrap.php';
require_once dirname(__DIR__, 2) . '/private/routes/woocommerce.php';
require_once dirname(__DIR__, 2) . '/private/routes/orders.php';
require_once dirname(__DIR__, 2) . '/private/routes/reports.php';
require_once dirname(__DIR__, 2) . '/private/routes/reports-sms.php';
require_once dirname(__DIR__, 2) . '/private/routes/data-management.php';
require_once dirname(__DIR__, 2) . '/private/routes/bulk-data-management.php';
json_response(['ok' => false, 'error' => 'not_found', 'message' => 'مسیر API پیدا نشد'], 404);
