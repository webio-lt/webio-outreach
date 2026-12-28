<?php
declare(strict_types=1);

if (PHP_SAPI === 'cli-server') {   // vietinis paleidimas: php -S localhost:8080 public/index.php
    $f = __DIR__ . parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    if ($f !== __DIR__ . '/' && is_file($f) && !str_ends_with($f, '.php')) return false;
}

require dirname(__DIR__) . '/src/bootstrap.php';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$sn = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
$base = str_ends_with($sn, '/index.php') ? rtrim(str_replace('\\', '/', dirname($sn)), '/') : '';
if ($base !== '' && $base !== '/public' && str_starts_with($path, $base)) $path = substr($path, strlen($base));
if (str_starts_with($path, '/public/')) $path = substr($path, 7);

header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');

if (str_starts_with($path, '/api/')) {
    WM\Api::handle($_SERVER['REQUEST_METHOD'] ?? 'GET', substr($path, 5));
    exit;
}
if ($path === '/setup' || $path === '/setup/') {
    require dirname(__DIR__) . '/src/setup.php';
    exit;
}
if (!wm_config()) { header('Location: setup'); exit; }

// programėlė
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
$v = WM_VERSION . '-' . substr((string) @filemtime(__DIR__ . '/app/app.js'), -6);
$html = file_get_contents(WM_ROOT . '/src/views/app.html');
echo str_replace('{{V}}', $v, $html);
