<?php
declare(strict_types=1);

/* Webio Marketing – bendras paleidimas (web ir CLI). */

define('WM_ROOT', dirname(__DIR__));
define('WM_STORAGE', WM_ROOT . '/storage');
define('WM_VERSION', '1.0.0');

date_default_timezone_set('Europe/Vilnius');
mb_internal_encoding('UTF-8');

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'WM\\')) {
        $f = __DIR__ . '/' . str_replace('\\', '/', substr($class, 3)) . '.php';
        if (is_file($f)) require $f;
    }
});

function wm_config(): ?array
{
    static $cfg = false;
    if ($cfg === false) {
        $f = WM_STORAGE . '/config.php';
        $cfg = is_file($f) ? require $f : null;
        $env = getenv('WM_CONFIG_JSON');
        if ($cfg === null && $env) $cfg = json_decode($env, true);
    }
    return $cfg;
}

function wm_log(string $file, string $msg): void
{
    @mkdir(WM_STORAGE . '/logs', 0700, true);
    @file_put_contents(WM_STORAGE . '/logs/' . $file . '.log', date('Y-m-d H:i:s') . ' ' . $msg . "\n", FILE_APPEND | LOCK_EX);
}
