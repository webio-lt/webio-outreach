<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require dirname(__DIR__) . '/src/bootstrap.php';
echo 'pritaikyta: ' . json_encode(WM\Db::migrate()) . "\n";
