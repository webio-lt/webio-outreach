<?php
declare(strict_types=1);

namespace WM;

/* Pašto dėžučių slaptažodžiai saugomi užšifruoti, raktas – storage/config.php.
   AES-256-GCM per OpenSSL (yra visur); sodium – tik jei įrašas buvo juo užšifruotas. */
final class Crypto
{
    private static function key(): string
    {
        $k = base64_decode((string) (wm_config()['app_key'] ?? ''), true);
        if (!$k || strlen($k) !== 32) throw new \RuntimeException('Netinkamas app_key konfigūracijoje');
        return $k;
    }

    public static function encrypt(string $plain): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag, 'wm', 16);
        if ($ct === false) throw new \RuntimeException('Nepavyko užšifruoti');
        return 'g1:' . base64_encode($iv . $tag . $ct);
    }

    public static function decrypt(?string $enc): ?string
    {
        if (!$enc) return null;
        if (str_starts_with($enc, 'g1:')) {
            $raw = base64_decode(substr($enc, 3), true);
            if ($raw === false || strlen($raw) < 28) return null;
            $p = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), 'wm');
            return $p === false ? null : $p;
        }
        if (!function_exists('sodium_crypto_secretbox_open')) return null;
        $raw = base64_decode($enc, true);
        if ($raw === false || strlen($raw) < 24) return null;
        $p = sodium_crypto_secretbox_open(substr($raw, 24), substr($raw, 0, 24), self::key());
        return $p === false ? null : $p;
    }

    public static function newKey(): string { return base64_encode(random_bytes(32)); }
}
