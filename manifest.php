<?php
/**
 * The web app manifest: what a phone or computer needs to install the system as an app (its name, icons, colours
 * and the page it opens on). Linked from the <head> of every page by pwa_head() in app/helpers.php.
 *
 * The name is the system's name in config/config.php (app_name()), or the product name when none is set. No
 * database and no session are opened, and anything PHP prints along the way (a notice, a warning) is thrown away,
 * so the answer is always valid JSON.
 */
declare(strict_types=1);

error_reporting(0);
ini_set('display_errors', '0');
ob_start();

$name = '';
$short = '';
try {
    if (!defined('APP_ROOT')) {
        define('APP_ROOT', __DIR__);
    }
    $config = is_file(__DIR__ . '/config/config.php') ? include __DIR__ . '/config/config.php' : [];
    $GLOBALS['CONFIG'] = is_array($config) ? $config : [];
    require_once __DIR__ . '/app/helpers.php';
    $name = app_name();
    $short = app_short_name();
} catch (Throwable $e) {
    // the default name below
}
$name = trim((string)$name) !== '' ? trim((string)$name) : (defined('APP_PRODUCT_NAME') ? APP_PRODUCT_NAME : 'G-SMaRT Integrated Cooperative System');
$short = trim((string)$short) !== '' ? trim((string)$short) : 'G-SMaRT ICS';
$theme = defined('PWA_THEME_COLOR') ? PWA_THEME_COLOR : '#212529';
$background = defined('PWA_BACKGROUND_COLOR') ? PWA_BACKGROUND_COLOR : '#f7f8fa';

// each icon with its file time, so a phone picks up a new icon once the files are replaced
$icon = static function (string $file, int $size, string $purpose): array {
    $path = __DIR__ . '/assets/icons/' . $file;
    return [
        'src'     => 'assets/icons/' . $file . (is_file($path) ? '?v=' . filemtime($path) : ''),
        'sizes'   => $size . 'x' . $size,
        'type'    => 'image/png',
        'purpose' => $purpose,
    ];
};

$manifest = [
    'id'               => './index.php',
    'name'             => $name,
    'short_name'       => $short,
    'description'      => $name . ': members, savings, loans, water billing and accounting.',
    'lang'             => 'en',
    'dir'              => 'ltr',
    'start_url'        => './index.php',
    'scope'            => './',
    'display'          => 'standalone',
    'orientation'      => 'any',
    'theme_color'      => $theme,
    'background_color' => $background,
    'categories'       => ['business', 'finance', 'productivity'],
    'icons'            => [
        $icon('icon-192.png', 192, 'any'),
        $icon('icon-512.png', 512, 'any'),
        $icon('maskable-192.png', 192, 'maskable'),
        $icon('maskable-512.png', 512, 'maskable'),
    ],
];

while (ob_get_level() > 0) {
    ob_end_clean();
}
if (!headers_sent()) {
    header('Content-Type: application/manifest+json; charset=utf-8');
    header('Cache-Control: no-cache');
    header('X-Content-Type-Options: nosniff');
}
echo json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
