<?php
declare(strict_types=1);

/* Hostinger cron (kas 5 min.):  php /path/to/webio-marketing/bin/cron.php
   Tikrina paštą; kartą per parą – atsarginė kopija. */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/src/bootstrap.php';
if (!wm_config()) { fwrite(STDERR, "nesukonfigūruota\n"); exit(1); }

WM\Db::migrate();   // naujos schemos versijos po deploy
$t = microtime(true);
$r = WM\MailSync::runAll();
$parts = [];
foreach ($r['mailboxes'] ?? [] as $m) $parts[] = "{$m['label']}: +{$m['new']} laišk., {$m['events']} įvyk." . ($m['error'] ? " KLAIDA {$m['error']}" : '');
if (!empty($r['busy'])) $parts[] = 'jau vykdoma';
wm_log('cron', implode(' | ', $parts) . sprintf(' (%.1fs)', microtime(true) - $t));

$f = WM_STORAGE . '/backups/' . date('Y-m-d') . '.json.gz';
if (!is_file($f) && (int) date('G') >= 2) WM\Importer::backup();

// seni prisijungimo bandymai
WM\Db::run('DELETE FROM login_attempts WHERE at < ?', [gmdate('Y-m-d H:i:s', time() - 7 * 86400)]);
echo implode("\n", $parts) . "\n";
