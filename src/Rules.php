<?php
declare(strict_types=1);

namespace WM;

/* Verslo taisyklės – tos pačios kaip app.js ir wm.py (būsenos, įvykių poveikis, domenai). */
final class Rules
{
    public const FREE_MAIL = ['gmail.com', 'googlemail.com', 'yahoo.com', 'hotmail.com', 'outlook.com', 'live.com', 'icloud.com', 'inbox.lt', 'one.lt', 'takas.lt', 'splius.lt', 'mail.ru', 'yandex.ru', 'zebra.lt', 'delfi.lt', 'balticum-tv.lt', 'kaunas.balt.net'];
    public const ST_LABEL = ['klientas' => 'Klientas', 'konsultacija' => 'Pokalbis', 'atsake' => 'Atsakė', 'issiusta' => 'Laukia atsakymo', 'neatsake' => 'Neatsakė',
        'nesidomi' => 'Nesidomi', 'nesiusti' => 'Nesiųsti', 'nepristatyta' => 'Nepristatyta', 'juodrastis' => 'Juodraštis', 'rezervas' => 'Atsarga'];
    public const EV_TO_STATUS = ['atsake' => 'atsake', 'atsisake' => 'nesiusti', 'skambutis' => 'konsultacija', 'klientas' => 'klientas', 'nepristatyta' => 'nepristatyta'];
    public const NEXT_ON_EVENT = ['atsake' => 'Atsakyti ir pasiūlyti demo su jų pavadinimu', 'nepristatyta' => 'Rasti kitą viešą el. paštą (svetainė / 1551.lt) arba paskambinti'];
    public const CLOSED = ['nesidomi', 'nesiusti', 'neatsake'];
    /* įmonė „užimta“ kitos narės, jei ji su ja aktyviai dirba */
    public const ACTIVE_STATUSES = ['juodrastis', 'issiusta', 'atsake', 'konsultacija', 'klientas'];
    public const LOCK_DAYS = 60;

    public static function domainOf(?string $v): string
    {
        $v = strtolower(trim((string) $v));
        if (str_contains($v, '@')) $v = substr($v, strpos($v, '@') + 1);
        $v = preg_replace('~^https?://~', '', $v);
        $v = explode('/', $v)[0];
        return preg_replace('~^www\.~', '', $v);
    }

    public static function isFree(string $domain): bool { return in_array($domain, self::FREE_MAIL, true); }

    public static function fold(?string $s): string
    {
        $s = (string) $s;
        if (class_exists(\Normalizer::class)) $s = \Normalizer::normalize($s, \Normalizer::FORM_D) ?: $s;
        $s = preg_replace('/\p{Mn}/u', '', $s);
        return mb_strtolower(strtr($s, ['ą' => 'a', 'č' => 'c', 'ę' => 'e', 'ė' => 'e', 'į' => 'i', 'š' => 's', 'ų' => 'u', 'ū' => 'u', 'ž' => 'z', 'Ą' => 'a', 'Č' => 'c', 'Ę' => 'e', 'Ė' => 'e', 'Į' => 'i', 'Š' => 's', 'Ų' => 'u', 'Ū' => 'u', 'Ž' => 'z']));
    }

    public static function eid(string $p = 'e'): string { return $p . base_convert((string) (int) (microtime(true) * 1000), 10, 36) . bin2hex(random_bytes(2)); }

    public static function plusDays(string $d, int $n): string { return (new \DateTimeImmutable($d))->modify(($n >= 0 ? '+' : '') . $n . ' day')->format('Y-m-d'); }

    /** Operacijos: įvykis ir jo poveikis įmonei (būsena, kitas žingsnis, „Nesiųsti“). */
    public static function eventOps(array $c, string $type, string $text, string $date, ?string $time, ?string $campaign, string $by, array $extra = []): array
    {
        $ops = [];
        $ev = array_merge(['id' => self::eid('m'), 'company' => $c['id'], 'campaign' => $campaign, 'date' => $date, 'time' => $time, 'type' => $type, 'text' => $text, 'by' => $by], $extra);
        $ops[] = ['op' => 'add', 'coll' => 'events', 'value' => $ev];
        $set = [];
        $ns = self::EV_TO_STATUS[$type] ?? null;
        if (in_array($type, ['issiusta'], true) && in_array($c['status'] ?? '', ['juodrastis', 'rezervas', 'neatsake'], true)) {
            $ns = 'issiusta';
            $set['step'] = max((int) ($c['step'] ?? 0), 1);
        }
        if ($type === 'priminimas') $set['step'] = max((int) ($c['step'] ?? 1), 2);
        // nebegrąžinti atgal: atsakymas nepakeičia „Pokalbis“ ar „Klientas“
        if ($ns === 'atsake' && in_array($c['status'] ?? '', ['konsultacija', 'klientas'], true)) $ns = null;
        if ($ns && ($c['status'] ?? '') !== $ns) {
            $ops[] = ['op' => 'add', 'coll' => 'events', 'value' => ['id' => self::eid('m'), 'company' => $c['id'], 'campaign' => null, 'date' => $date, 'time' => $time,
                'type' => 'busena', 'text' => (self::ST_LABEL[$c['status'] ?? ''] ?? ($c['status'] ?? '')) . ' → ' . self::ST_LABEL[$ns] . ' · automatiškai iš pašto', 'by' => $by]];
            $set['status'] = $ns;
            if (in_array($ns, self::CLOSED, true)) { $set['next'] = null; $set['next_date'] = null; }
            if ($ns === 'nesiusti') {
                $dom = $c['domain'] ?? '';
                if (!$dom && !empty($c['email'])) { $d = self::domainOf($c['email']); if (!self::isFree($d)) $dom = $d; }
                if ($dom) $ops[] = ['op' => 'upsert', 'coll' => 'blocklist', 'value' => ['domain' => $dom, 'name' => $c['name'] ?? $dom, 'reason' => "atsakė „ne“ $date", 'date' => $date]];
                if (!empty($c['email'])) $ops[] = ['op' => 'upsert', 'coll' => 'blocklist', 'value' => ['domain' => strtolower($c['email']), 'name' => $c['name'] ?? '', 'reason' => "atsakė „ne“ $date", 'date' => $date]];
            }
        }
        if (array_key_exists($type, self::NEXT_ON_EVENT)) {
            $set['next'] = self::NEXT_ON_EVENT[$type];
            $set['next_date'] = $type === 'atsake' ? $date : null;
        }
        if ($set) $ops[] = ['op' => 'patch', 'coll' => 'companies', 'id' => $c['id'], 'set' => $set];
        return $ops;
    }
}
