<?php
declare(strict_types=1);

namespace WM;

/*
 * Pašto sinchronizavimas (cron kas 5 min. arba mygtukas „Tikrinti dabar“).
 * Išsiųsti: laiškai įmonėms iš sąrašo → „Išsiųstas laiškas“ / „Priminimas“ / „Atsakėme“, kampanijos būsena.
 * Gauti: atsakymai → „Atsakė“, „ne“ → „Nesiųsti“, nepristatyti → „Nepristatyta“, automatiniai → pastaba.
 * Saugoma tik tai, kas susiję su įmonėmis sąraše (kiti asmeniniai laiškai neįrašomi).
 */
final class MailSync
{
    private const FIRST_DAYS = 30;     // pirmą kartą peržiūrima tiek dienų atgal
    private const PER_RUN = 250;       // daugiausia laiškų vienam aplankui per kartą

    private array $own = [];
    private ?string $cutoff = null;
    private array $log = [];

    public static function runAll(?int $onlyMailbox = null): array
    {
        $lock = fopen(WM_STORAGE . '/sync.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return ['busy' => true];
        try {
            $out = [];
            $sql = 'SELECT * FROM mailboxes WHERE active = 1' . ($onlyMailbox ? ' AND id = ' . (int) $onlyMailbox : '');
            foreach (Db::all($sql) as $mb) {
                $s = new self();
                $out[] = $s->sync($mb);
            }
            if ($out) self::touchMeta();
            return ['mailboxes' => $out];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function touchMeta(): void
    {
        $row = Db::one("SELECT v FROM meta WHERE k = 'doc'");
        $meta = $row ? json_decode($row['v'], true) : [];
        $meta['gmail_synced'] = date('Y-m-d\TH:i');
        Db::run("UPDATE meta SET v = ? WHERE k = 'doc'", [json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    }

    /** Prisijungimo patikra (nustatymuose) – grąžina aplankus. */
    public static function test(array $mb, ?string $plainPass = null): array
    {
        $im = new Imap($mb['imap_host'], (int) $mb['imap_port']);
        $im->connect();
        try {
            $im->login($mb['imap_user'], $plainPass ?? (string) Crypto::decrypt($mb['imap_pass']));
            $sent = $im->findSent();
            $folders = array_map(fn($f) => $f['name'], $im->folders());
            return ['ok' => true, 'sent' => $sent, 'folders' => array_slice($folders, 0, 60)];
        } finally {
            $im->logout();
        }
    }

    public function sync(array $mb): array
    {
        $res = ['id' => (int) $mb['id'], 'label' => $mb['label'], 'new' => 0, 'events' => 0, 'error' => null];
        $this->own = $this->ownAddresses();
        $state = json_decode((string) $mb['state'], true) ?: [];
        $im = new Imap($mb['imap_host'], (int) $mb['imap_port']);
        try {
            $im->connect();
            $im->login($mb['imap_user'], (string) Crypto::decrypt($mb['imap_pass']));
            $sent = $mb['sent_folder'] ?: $im->findSent();
            if ($sent && !$mb['sent_folder']) Db::run('UPDATE mailboxes SET sent_folder = ? WHERE id = ?', [$sent, $mb['id']]);
            // pirma išsiųsti (kad atsakymai rastų kampaniją), tada gauti
            foreach (array_filter(['sent' => $sent, 'inbox' => $mb['inbox_folder'] ?: 'INBOX']) as $kind => $folder) {
                $st = $state[$kind] ?? null;
                $info = $im->select($folder);
                if (!$st || (int) $st['v'] !== $info['uidvalidity']) {
                    $since = date('j-M-Y', strtotime('-' . self::FIRST_DAYS . ' days'));
                    $uids = $im->uidSearch('SINCE ' . $since);
                    // istoriniai laiškai (iki paskutinės rankinės Gmail patikros) tik išsaugomi – būsenos jau sutvarkytos
                    $st = ['v' => $info['uidvalidity'], 'last' => 0, 'cutoff' => $state['cutoff'] ?? (Store::meta()['gmail_synced'] ?? null)];
                    $state['cutoff'] = $st['cutoff'];
                } else {
                    $uids = array_values(array_filter($im->uidSearch('UID ' . ((int) $st['last'] + 1) . ':*'), fn($u) => $u > (int) $st['last']));
                }
                $uids = array_slice($uids, 0, self::PER_RUN);
                $this->cutoff = $st['cutoff'] ?? null;
                foreach ($uids as $uid) {
                    $m = $im->fetch($uid);
                    if ($m) {
                        try {
                            $r = $this->handle($mb, $kind, $m);
                            $res['new'] += $r['stored'] ? 1 : 0;
                            $res['events'] += $r['events'];
                        } catch (\Throwable $e) {
                            wm_log('sync', "mb{$mb['id']} $kind uid $uid: " . $e->getMessage());
                        }
                    }
                    $st['last'] = max((int) $st['last'], $uid);
                }
                $state[$kind] = $st;
                $this->cutoff = null;
                Db::run('UPDATE mailboxes SET state = ? WHERE id = ?', [json_encode($state), $mb['id']]);
            }
            Db::run('UPDATE mailboxes SET last_sync = ?, last_error = NULL WHERE id = ?', [Db::now(), $mb['id']]);
        } catch (\Throwable $e) {
            $res['error'] = $e->getMessage();
            Db::run('UPDATE mailboxes SET last_sync = ?, last_error = ? WHERE id = ?', [Db::now(), mb_substr($e->getMessage(), 0, 250), $mb['id']]);
            wm_log('sync', "mb{$mb['id']}: " . $e->getMessage());
        } finally {
            $im->logout();
        }
        return $res;
    }

    private function ownAddresses(): array
    {
        $a = [];
        foreach (Db::all('SELECT email FROM users') as $u) $a[] = strtolower($u['email']);
        foreach (Db::all('SELECT address, imap_user FROM mailboxes') as $m) { $a[] = strtolower($m['address']); $a[] = strtolower($m['imap_user']); }
        foreach ((array) (wm_config()['own_addresses'] ?? []) as $x) $a[] = strtolower($x);
        return array_values(array_unique($a));
    }

    private function isOwn(string $e): bool
    {
        if (in_array($e, $this->own, true)) return true;
        foreach ((array) (wm_config()['own_domains'] ?? []) as $d) if (str_ends_with($e, '@' . strtolower((string) $d))) return true;
        return false;
    }

    /** Įmonės pagal el. paštą (tiksliai) arba domeną (ne viešo pašto). @return array<string,array> */
    public static function companiesFor(array $emails): array
    {
        $out = [];
        $emails = array_values(array_unique(array_filter($emails)));
        if (!$emails) return [];
        $in = implode(',', array_fill(0, count($emails), '?'));
        foreach (Db::all("SELECT data FROM records WHERE coll = 'companies' AND email IN ($in)", $emails) as $r) { $c = json_decode($r['data'], true); $out[$c['id']] = $c; }
        $found = array_map(fn($c) => strtolower((string) $c['email']), $out);
        $doms = [];
        foreach ($emails as $e) if (!in_array($e, $found, true)) { $d = Rules::domainOf($e); if ($d && !Rules::isFree($d)) $doms[] = $d; }
        $doms = array_values(array_unique($doms));
        if ($doms) {
            $in = implode(',', array_fill(0, count($doms), '?'));
            foreach (Db::all("SELECT data FROM records WHERE coll = 'companies' AND domain IN ($in)", $doms) as $r) { $c = json_decode($r['data'], true); $out[$c['id']] ??= $c; }
        }
        return $out;
    }

    public static function normSubject(string $s): string
    {
        $s = trim($s);
        while (preg_match('/^(re|fw|fwd|ats|pers|sv|aw|wg)\s*(\[\d+\])?\s*:\s*/iu', $s, $m)) $s = substr($s, strlen($m[0]));
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $s)));
    }

    private function campaignFor(array $c, string $subject): ?array
    {
        $ns = self::normSubject($subject);
        $best = null;
        foreach (Db::all("SELECT data FROM records WHERE coll = 'campaigns'") as $r) {
            $k = json_decode($r['data'], true);
            if (!empty($k['subject']) && self::normSubject($k['subject']) === $ns) {
                if (in_array($k['id'], $c['campaigns'] ?? [], true)) return $k;
                $best ??= $k;
            }
        }
        if ($best) return $best;
        $last = end($c['campaigns']) ?: null;
        return $last ? Store::get('campaigns', (string) $last) : null;
    }

    private static function events(string $companyId): array
    {
        $like = '%"company":' . json_encode($companyId, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '%';
        return array_map(fn($r) => json_decode($r['data'], true), Db::all("SELECT data FROM records WHERE coll = 'events' AND data LIKE ?", [$like]));
    }

    private static function hasEvent(array $evs, string $type, string $date, ?string $campaign = null, ?string $msg = null): bool
    {
        foreach ($evs as $e) {
            if ($msg && ($e['msg'] ?? null) === $msg) return true;
            if (($e['type'] ?? '') === $type && ($e['date'] ?? '') === $date && ($campaign === null || ($e['campaign'] ?? null) === $campaign)) return true;
        }
        return false;
    }

    private function handle(array $mb, string $kind, array $m): array
    {
        $h = Mime::headers($m['header']);
        $msgid = trim((string) ($h['message-id'] ?? ''), " <>") ?: null;
        if ($msgid && Db::one('SELECT id FROM messages WHERE msgid = ? AND mailbox_id = ?', [$msgid, $mb['id']])) return ['stored' => false, 'events' => 0];
        $ts = strtotime((string) ($h['date'] ?? '')) ?: strtotime((string) $m['internaldate']) ?: time();
        $date = date('Y-m-d', $ts);
        $time = date('H:i', $ts);
        $subject = Mime::decodeHeader($h['subject'] ?? '');
        $from = Mime::emails($h['from'] ?? '')[0] ?? '';
        $to = Mime::emails($h['to'] ?? '');
        $cc = Mime::emails($h['cc'] ?? '');
        $bcc = Mime::emails($h['bcc'] ?? '');
        $text = Mime::text($h, $m['text']);
        $fresh = Mime::fresh($text);
        $actor = ['id' => (int) $mb['user_id'], 'label' => 'pastas', 'role' => 'system'];
        $ops = [];
        $companies = [];
        $msgKind = 'other';

        if ($kind === 'sent') {
            $rcpt = array_values(array_filter(array_unique(array_merge($to, $cc, $bcc)), fn($e) => !$this->isOwn($e)));
            $companies = self::companiesFor($rcpt);
            if (!$companies) return ['stored' => false, 'events' => 0];
            $msgKind = 'sent';
            $sender = strtolower($from ?: $mb['address']);
            $touched = [];
            foreach ($companies as $c) {
                $evs = self::events($c['id']);
                $k = $this->campaignFor($c, $subject);
                $kid = $k['id'] ?? null;
                $isReply = (bool) preg_match('/^\s*(re|ats)\s*:/i', $subject) || in_array($c['status'] ?? '', ['atsake', 'konsultacija', 'klientas'], true);
                if ($isReply) {
                    if (self::hasEvent($evs, 'atsakyta', $date, null, $msgid)) continue;
                    $ops[] = ['op' => 'add', 'coll' => 'events', 'value' => ['id' => Rules::eid('m'), 'company' => $c['id'], 'campaign' => $kid, 'date' => $date, 'time' => $time, 'type' => 'atsakyta', 'text' => mb_substr($subject, 0, 140) . ' · nuo ' . $sender, 'by' => 'pastas', 'msg' => $msgid]];
                    if (($c['next'] ?? '') !== '' && preg_match('/^Atsakyti/u', (string) ($c['next'] ?? ''))) $ops[] = ['op' => 'patch', 'coll' => 'companies', 'id' => $c['id'], 'set' => ['next' => 'Laukti atsakymo', 'next_date' => Rules::plusDays($date, 3)]];
                    continue;
                }
                $already = false;
                foreach ($evs as $e) if (($e['type'] ?? '') === 'issiusta' && ($kid === null || ($e['campaign'] ?? null) === $kid) && ($e['date'] ?? '') <= $date) { $already = $e['date'] !== $date; break; }
                $type = $already ? 'priminimas' : 'issiusta';
                if (self::hasEvent($evs, $type, $date, $kid, $msgid)) continue;
                if ($type === 'issiusta' && self::hasEvent($evs, 'issiusta', $date)) continue;
                if ($type === 'priminimas' && (int) ($c['step'] ?? 0) >= 2 && self::hasEvent($evs, 'priminimas', $date)) continue;
                if ($kid && !in_array($kid, $c['campaigns'] ?? [], true)) $ops[] = ['op' => 'patch', 'coll' => 'companies', 'id' => $c['id'], 'set' => ['campaigns' => array_values(array_merge($c['campaigns'] ?? [], [$kid]))]];
                $txt = ($type === 'issiusta' ? '1-as laiškas' : 'priminimas') . ' · nuo ' . $sender;
                foreach (Rules::eventOps($c, $type, $txt, $date, $time, $kid, 'pastas', ['msg' => $msgid]) as $o) $ops[] = $o;
                if ($type === 'issiusta' && in_array($c['status'] ?? '', ['juodrastis', 'rezervas', 'neatsake', 'issiusta'], true)) {
                    $ops[] = ['op' => 'patch', 'coll' => 'companies', 'id' => $c['id'], 'set' => ['next' => null, 'next_date' => null]];
                }
                if ($kid) $touched[$kid][$type] = true;
            }
            foreach ($touched as $kid => $types) {
                $k = Store::get('campaigns', (string) $kid);
                if (!$k) continue;
                $set = [];
                if (!empty($types['issiusta']) && !in_array($k['status'] ?? '', ['issiusta', 'baigta'], true)) {
                    $set = ['status' => 'issiusta', 'date' => $date, 'sender' => $sender, 'check' => Rules::plusDays($date, 3), 'followup' => Rules::plusDays($date, 7), 'followup_sent' => null];
                }
                if (!empty($types['priminimas']) && empty($k['followup_sent'])) $set['followup_sent'] = $date;
                if ($set) $ops[] = ['op' => 'patch', 'coll' => 'campaigns', 'id' => $kid, 'set' => $set];
            }
        } else {
            $auto = self::isAuto($h, $subject);
            $bounce = self::isBounce($h, $from, $subject);
            if ($bounce) {
                $msgKind = 'bounce';
                $cand = array_values(array_filter(Mime::emails($text), fn($e) => !$this->isOwn($e) && !preg_match('/^(mailer-daemon|postmaster)@/i', $e)));
                $companies = self::companiesFor($cand);
                $delay = (bool) preg_match('/(delay|delayed|will (be )?retr|vėluoja|warning: message .* still undelivered)/iu', $subject . "\n" . mb_substr($text, 0, 1500));
                $reason = self::bounceReason($text);
                foreach ($companies as $c) {
                    $evs = self::events($c['id']);
                    $type = $delay ? 'velavimas' : 'nepristatyta';
                    if (self::hasEvent($evs, $type, $date, null, $msgid)) continue;
                    if ($delay) {
                        $ops[] = ['op' => 'add', 'coll' => 'events', 'value' => ['id' => Rules::eid('m'), 'company' => $c['id'], 'campaign' => null, 'date' => $date, 'time' => $time, 'type' => 'velavimas', 'text' => $reason, 'by' => 'pastas', 'msg' => $msgid]];
                        $ops[] = ['op' => 'patch', 'coll' => 'companies', 'id' => $c['id'], 'set' => ['next' => 'Patikrinti, ar galutinai nepristatyta', 'next_date' => Rules::plusDays($date, 2)]];
                    } else {
                        foreach (Rules::eventOps($c, 'nepristatyta', $reason, $date, $time, null, 'pastas', ['msg' => $msgid]) as $o) $ops[] = $o;
                    }
                }
            } else {
                $companies = self::companiesFor($from && !$this->isOwn($from) ? [$from] : []);
                if (!$companies) {
                    // nežinomas siuntėjas: saugoma tik jei tai atsakymas į mūsų laišką įmonei
                    $irt = trim((string) ($h['in-reply-to'] ?? ''), " <>");
                    $ref = $irt ? Db::one("SELECT id, companies FROM messages WHERE msgid = ? AND kind = 'sent'", [$irt]) : null;
                    if (!$ref || $auto) return ['stored' => false, 'events' => 0];
                    $refIds = array_values(array_filter(explode(',', (string) $ref['companies'])));
                    // atsakymas į laišką keliems gavėjams (BCC) iš nežinomo adreso – neaišku, kuri tai įmonė:
                    // laiškas išsaugomas be įvykių, priskirti reikia ranka (niekada netaikyti visiems gavėjams)
                    if (count($refIds) !== 1) { $companies = []; $unknownReply = true; }
                    else if ($c = Store::get('companies', $refIds[0])) $companies[$refIds[0]] = $c;
                    if (!$companies && empty($unknownReply)) return ['stored' => false, 'events' => 0];
                }
                $msgKind = $auto ? 'auto' : 'reply';
                foreach ($companies as $c) {
                    $evs = self::events($c['id']);
                    if ($auto) {
                        if (self::hasEvent($evs, 'pastaba', $date, null, $msgid)) continue;
                        $ops[] = ['op' => 'add', 'coll' => 'events', 'value' => ['id' => Rules::eid('m'), 'company' => $c['id'], 'campaign' => null, 'date' => $date, 'time' => $time, 'type' => 'pastaba', 'text' => 'Automatinis atsakymas: ' . mb_substr($fresh ?: $subject, 0, 160), 'by' => 'pastas', 'msg' => $msgid]];
                        continue;
                    }
                    $quote = '„' . mb_substr(preg_replace('/\s+/u', ' ', $fresh ?: $subject), 0, 180) . '“';
                    if (in_array($c['status'] ?? '', ['nesiusti', 'nesidomi'], true)) {
                        // jau atsisakė – atsakymas tik įrašomas, būsena nekeičiama (niekada negrąžinama į darbą automatiškai)
                        if (self::hasEvent($evs, 'gauta', $date, null, $msgid)) continue;
                        $ops[] = ['op' => 'add', 'coll' => 'events', 'value' => ['id' => Rules::eid('m'), 'company' => $c['id'], 'campaign' => null, 'date' => $date, 'time' => $time, 'type' => 'gauta', 'text' => $quote, 'by' => 'pastas', 'msg' => $msgid]];
                    } elseif (self::isNo($fresh)) {
                        if (self::hasEvent($evs, 'atsisake', $date, null, $msgid)) continue;
                        foreach (Rules::eventOps($c, 'atsisake', $quote, $date, $time, null, 'pastas', ['msg' => $msgid]) as $o) $ops[] = $o;
                    } elseif (in_array($c['status'] ?? '', ['atsake', 'konsultacija', 'klientas'], true)) {
                        if (self::hasEvent($evs, 'gauta', $date, null, $msgid)) continue;
                        $ops[] = ['op' => 'add', 'coll' => 'events', 'value' => ['id' => Rules::eid('m'), 'company' => $c['id'], 'campaign' => null, 'date' => $date, 'time' => $time, 'type' => 'gauta', 'text' => $quote, 'by' => 'pastas', 'msg' => $msgid]];
                        $ops[] = ['op' => 'patch', 'coll' => 'companies', 'id' => $c['id'], 'set' => ['next' => 'Atsakyti į laišką', 'next_date' => $date]];
                    } else {
                        if (self::hasEvent($evs, 'atsake', $date, null, $msgid)) continue;
                        $k = $this->campaignFor($c, $subject);
                        foreach (Rules::eventOps($c, 'atsake', $quote, $date, $time, $k['id'] ?? null, 'pastas', ['msg' => $msgid]) as $o) $ops[] = $o;
                    }
                }
            }
        }

        Db::run('INSERT INTO messages (mailbox_id, folder, uid, msgid, sent_at, from_addr, from_name, to_addrs, cc_addrs, bcc_addrs, subject, snippet, body, kind, companies, handled) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', [
            $mb['id'], $kind, $m['uid'], $msgid, gmdate('Y-m-d H:i:s', $ts), $from, Mime::name($h['from'] ?? ''),
            implode(', ', $to), implode(', ', $cc), implode(', ', $bcc), mb_substr($subject, 0, 400),
            mb_substr(preg_replace('/\s+/u', ' ', $fresh ?: $text), 0, 400), mb_substr($text, 0, 20000), $msgKind,
            mb_substr(implode(',', array_keys($companies)), 0, 2000), $ops ? 1 : 0,
        ]);
        if ($ops && $this->cutoff && date('Y-m-d\TH:i', $ts) <= $this->cutoff) $ops = [];   // istorinis laiškas
        $n = 0;
        if ($ops) {
            foreach ($ops as $o) if (($o['op'] ?? '') === 'add' && ($o['coll'] ?? '') === 'events') $n++;
            Store::apply($ops, $actor, false);
        }
        return ['stored' => true, 'events' => $n];
    }

    public static function isAuto(array $h, string $subject): bool
    {
        $as = strtolower((string) ($h['auto-submitted'] ?? ''));
        if ($as !== '' && $as !== 'no') return true;
        if (isset($h['x-autoreply']) || isset($h['x-autorespond'])) return true;
        if (preg_match('/auto[_-]?reply|bulk|junk/i', (string) ($h['precedence'] ?? '') . ' ' . (string) ($h['x-auto-response-suppress'] ?? ''))) return true;
        return (bool) preg_match('/^(auto(matic)?( reply)?:|automatinis atsakymas|out of office|ne biure|atostogauju|i am out|autoreply)/iu', trim($subject));
    }

    public static function isBounce(array $h, string $from, string $subject): bool
    {
        if (preg_match('/^(mailer-daemon|postmaster|mail-daemon)@/i', $from)) return true;
        if (stripos((string) ($h['content-type'] ?? ''), 'report-type=delivery-status') !== false) return true;
        return (bool) preg_match('/(undeliver|delivery status notification|mail delivery failed|returned mail|delivery failure|nepristatyt)/iu', $subject);
    }

    private static function bounceReason(string $t): string
    {
        if (preg_match('/\b(5\d\d[ -]\d\.\d\.\d[^\n]{0,120})/', $t, $m)) return trim($m[1]);
        if (preg_match('/\b(4\d\d[ -]\d\.\d\.\d[^\n]{0,120})/', $t, $m)) return trim($m[1]);
        if (preg_match('/(address not found|user unknown|does not exist|mailbox unavailable|no such user)[^\n]{0,80}/i', $t, $m)) return trim($m[0]);
        return 'Laiškas nepristatytas';
    }

    /** „Ne“ atsakymas (pagal laiško prašymą „atsakykite NE“) – tik aiškūs atvejai. */
    public static function isNo(string $fresh): bool
    {
        $t = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $fresh)));
        if ($t === '') return false;
        if (preg_match('/^(ne|no|nein|нет)[\s.!,]*$/u', $t)) return true;
        if (preg_match('/^(ne|no)[.!,]?\s+(ačiū|aciu|dėkui|dekui|thanks|thank you)\b/u', $t) && mb_strlen($t) < 60) return true;
        return mb_strlen($t) < 400 && (bool) preg_match('/(nedomina|nesidomime|neaktualu|nereikia|nerašykite|nerasykite|išbraukite|isbraukite|atsisakau|nesiųskite|nesiuskite|unsubscribe|remove me|not interested|mūsų nedomina|nepageidaujame)/u', $t);
    }
}
