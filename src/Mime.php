<?php
declare(strict_types=1);

namespace WM;

/* Laiško antraščių ir teksto išskyrimas (be išorinių bibliotekų). */
final class Mime
{
    public static function headers(string $raw): array
    {
        $raw = preg_replace("/\r?\n[ \t]+/", ' ', str_replace("\r\n", "\n", $raw));
        $h = [];
        foreach (explode("\n", $raw) as $line) {
            if (!str_contains($line, ':')) continue;
            [$k, $v] = explode(':', $line, 2);
            $k = strtolower(trim($k));
            $v = trim($v);
            $h[$k] = isset($h[$k]) ? $h[$k] . ', ' . $v : $v;
        }
        return $h;
    }

    public static function decodeHeader(?string $v): string
    {
        if ($v === null || $v === '') return '';
        if (!str_contains($v, '=?')) return self::toUtf8($v, 'UTF-8');
        $d = @iconv_mime_decode($v, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
        if ($d === false) $d = mb_decode_mimeheader($v);
        return $d;
    }

    /** @return string[] el. pašto adresai mažosiomis */
    public static function emails(?string $v): array
    {
        if (!$v) return [];
        preg_match_all('/[A-Z0-9._%+\'=-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $v, $m);
        return array_values(array_unique(array_map('strtolower', $m[0])));
    }

    public static function name(?string $from): string
    {
        $f = self::decodeHeader($from);
        if (preg_match('/^\s*"?([^"<]+?)"?\s*</', $f, $m)) return trim($m[1]);
        return '';
    }

    public static function toUtf8(string $s, ?string $cs): string
    {
        $cs = strtoupper(trim((string) $cs, " \"'"));
        if ($cs === '' || $cs === 'UTF-8' || $cs === 'US-ASCII') return mb_check_encoding($s, 'UTF-8') ? $s : (string) @iconv('ISO-8859-13', 'UTF-8//IGNORE', $s);
        $r = @iconv($cs, 'UTF-8//IGNORE', $s);
        return $r === false ? (string) @mb_convert_encoding($s, 'UTF-8', 'auto') : $r;
    }

    private static function param(string $header, string $name): ?string
    {
        return preg_match('/' . $name . '\s*=\s*"?([^";]+)"?/i', $header, $m) ? trim($m[1]) : null;
    }

    private static function decodeBody(string $body, string $cte): string
    {
        $cte = strtolower(trim($cte));
        if ($cte === 'base64') return (string) base64_decode(preg_replace('/[^A-Za-z0-9+\/=]/', '', $body));
        if ($cte === 'quoted-printable') return quoted_printable_decode($body);
        return $body;
    }

    /** Pirmoji tekstinė dalis (text/plain, o jei jos nėra – text/html be žymų). */
    public static function text(array $h, string $body, int $depth = 0): string
    {
        $ct = $h['content-type'] ?? 'text/plain';
        if ($depth < 5 && stripos($ct, 'multipart/') === 0) {
            $b = self::param($ct, 'boundary');
            if (!$b) return '';
            $parts = preg_split('/\r?\n--' . preg_quote($b, '/') . '(?:--)?[ \t]*\r?\n?/', "\n" . $body);
            $html = '';
            foreach ($parts as $p) {
                $p = ltrim($p, "\r\n");
                if ($p === '' || !preg_match("/\r?\n\r?\n/", $p)) continue;
                [$ph, $pb] = preg_split("/\r?\n\r?\n/", $p, 2);
                $phh = self::headers($ph);
                $pct = strtolower($phh['content-type'] ?? 'text/plain');
                if (str_starts_with($pct, 'multipart/')) { $t = self::text($phh, $pb, $depth + 1); if ($t !== '') return $t; continue; }
                if (stripos($phh['content-disposition'] ?? '', 'attachment') !== false) continue;
                if (str_starts_with($pct, 'text/plain')) return self::clean(self::toUtf8(self::decodeBody($pb, $phh['content-transfer-encoding'] ?? ''), self::param($pct, 'charset')));
                if ($html === '' && str_starts_with($pct, 'text/html')) $html = self::fromHtml(self::toUtf8(self::decodeBody($pb, $phh['content-transfer-encoding'] ?? ''), self::param($pct, 'charset')));
                if ($html === '' && (str_starts_with($pct, 'message/delivery-status') || str_starts_with($pct, 'message/rfc822'))) $html = self::clean($pb);
            }
            return $html;
        }
        $t = self::toUtf8(self::decodeBody($body, $h['content-transfer-encoding'] ?? ''), self::param($ct, 'charset'));
        return stripos($ct, 'text/html') === 0 ? self::fromHtml($t) : self::clean($t);
    }

    public static function fromHtml(string $html): string
    {
        $html = preg_replace('~<(script|style|head)[^>]*>.*?</\1>~is', '', $html);
        $html = preg_replace('~<(br|/p|/div|/tr|/li|/h\d)[^>]*>~i', "\n", $html);
        return self::clean(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    public static function clean(string $t): string
    {
        $t = str_replace(["\r\n", "\r", "\xc2\xa0"], ["\n", "\n", ' '], $t);
        $t = preg_replace("/[ \t]+\n/", "\n", $t);
        return trim(preg_replace("/\n{3,}/", "\n\n", $t));
    }

    /** Naujas atsakymo tekstas be cituojamos dalies. */
    public static function fresh(string $t): string
    {
        $out = [];
        foreach (explode("\n", $t) as $l) {
            if (preg_match('/^\s*>/', $l)) break;
            if (preg_match('/^(On .+wrote:|.+ (rašė|parašė):|-----\s*Original Message|From: .+@|Nuo: .+@|-- ?$|Sent from my|Išsiųsta iš)/iu', trim($l))) break;
            $out[] = $l;
        }
        $t = trim(implode("\n", $out));
        // telefonų parašai ir citatos be naujos eilutės („NeIšsiųsta iš mano Galaxy -------- Originali žinutė --------“)
        $t = preg_replace('/\s*(Išsiųsta iš mano|Sent from my|Siųsta iš mano|-{4,}\s*(Originali žinutė|Original message|Pradinis laiškas)).*$/isu', '', $t);
        return trim((string) $t);
    }
}
