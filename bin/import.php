<?php
declare(strict_types=1);

/* php bin/import.php db.json [savininkės_id=1] [--replace] */

if (PHP_SAPI !== 'cli') exit;
require dirname(__DIR__) . '/src/bootstrap.php';
$file = $argv[1] ?? '';
if (!is_file($file)) { fwrite(STDERR, "Naudojimas: php bin/import.php db.json [savininkės_id] [--replace]\n"); exit(1); }
$doc = json_decode((string) file_get_contents($file), true);
if (!is_array($doc)) { fwrite(STDERR, "Netinkamas JSON\n"); exit(1); }
$n = WM\Importer::fromDoc($doc, (int) ($argv[2] ?? 1), in_array('--replace', $argv, true));
echo json_encode($n, JSON_UNESCAPED_UNICODE) . "\n";
