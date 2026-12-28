<?php
declare(strict_types=1);

/* Sukuria vienkartinį /setup kodą: php bin/setup-code.php
   Kodas parodomas vieną kartą, serveryje lieka tik jo SHA-256 (setup.hash, ne git'e). */

if (PHP_SAPI !== 'cli') exit;
$code = implode('-', str_split(bin2hex(random_bytes(9)), 6));
file_put_contents(dirname(__DIR__) . '/setup.hash', hash('sha256', $code) . "\n");
echo "Paleidimo kodas: $code\nAtidarykite /setup ir įveskite jį.\n";
