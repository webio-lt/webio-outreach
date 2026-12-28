<?php
declare(strict_types=1);

/* Creates a one-time /setup code: php bin/setup-code.php
   The code is shown once; only its SHA-256 stays on the server (setup.hash, not in git). */

if (PHP_SAPI !== 'cli') exit;
$code = implode('-', str_split(bin2hex(random_bytes(9)), 6));
file_put_contents(dirname(__DIR__) . '/setup.hash', hash('sha256', $code) . "\n");
echo "Setup code: $code\nOpen /setup and enter it.\n";
