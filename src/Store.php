<?php
declare(strict_types=1);

namespace WM;

/* Dokumentų saugykla: tos pačios kolekcijos ir operacijos kaip vietinėje versijoje (server.js),
   tik duomenų bazėje, su savininkais, auditu ir apsauga nuo dvigubų kontaktų. */
final class Store
{
    public const COLLS = ['companies' => 'id', 'campaigns' => 'id', 'niches' => 'id', 'events' => 'id', 'blocklist' => 'domain'];

    public static function meta(): array
    {
        $r = Db::one("SELECT v FROM meta WHERE k = 'doc'");
        return $r ? (json_decode($r['v'], true) ?: []) : [];
    }

    public static function rev(): int { return (int) (self::meta()['rev'] ?? 0); }

    /** Visas dokumentas (kaip db.json). */
    public static function load(): array
    {
        $doc = ['meta' => self::meta()];
        foreach (array_keys(self::COLLS) as $c) $doc[$c] = [];
        foreach (Db::all('SELECT coll, data FROM records ORDER BY coll, seq') as $r) {
            if (isset($doc[$r['coll']])) $doc[$r['coll']][] = json_decode($r['data'], true);
        }
        if (!isset($doc['meta']['done']) || $doc['meta']['done'] === []) $doc['meta']['done'] = new \stdClass();
        return $doc;
    }

    public static function get(string $coll, string $id): ?array
    {
        $r = Db::one('SELECT data FROM records WHERE coll = ? AND rid = ?', [$coll, $id]);
        return $r ? json_decode($r['data'], true) : null;
    }

    private static int $seq = 0;
    private static function seq(): int
    {
        $s = (int) floor(microtime(true) * 1000) * 1000;
        self::$seq = max(self::$seq + 1, $s);
        return self::$seq;
    }

    private static function put(string $coll, array $v, bool $isNew): void
    {
        $key = self::COLLS[$coll];
        $rid = (string) $v[$key];
        $email = null; $domain = null; $owner = null;
        if ($coll === 'companies') {
            $email = strtolower(trim((string) ($v['email'] ?? ''))) ?: null;
            $domain = strtolower(trim((string) ($v['domain'] ?? ''))) ?: null;
        }
        if ($coll === 'blocklist') $domain = strtolower($rid);
        if (isset($v['owner']) && is_numeric($v['owner'])) $owner = (int) $v['owner'];
        $json = json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($isNew) {
            Db::run('INSERT INTO records (coll, rid, data, owner_id, email, domain, seq, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [$coll, $rid, $json, $owner, $email, $domain, self::seq(), Db::now()]);
        } else {
            Db::run('UPDATE records SET data = ?, owner_id = ?, email = ?, domain = ?, updated_at = ? WHERE coll = ? AND rid = ?',
                [$json, $owner, $email, $domain, Db::now(), $coll, $rid]);
        }
    }

    /**
     * Pritaiko operacijas vienoje transakcijoje.
     * $actor: ['id' => ?int, 'label' => 'u1'|'claude'|'sistema', 'role' => 'admin'|'member'|'system']
     * Grąžina naują rev.
     */
    public static function apply(array $ops, array $actor, bool $guard = true): int
    {
        if (!$ops) throw new ApiError(400, 'Nėra operacijų');
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            // užrakinama meta eilutė – rašymai vyksta po vieną
            $metaRow = Db::one(Db::isSqlite() ? "SELECT v FROM meta WHERE k = 'doc'" : "SELECT v FROM meta WHERE k = 'doc' FOR UPDATE");
            $meta = $metaRow ? (json_decode($metaRow['v'], true) ?: []) : [];
            $ctx = $guard ? new Guard($actor) : null;
            foreach ($ops as $o) {
                if (!is_array($o) || !isset($o['op'])) throw new ApiError(400, 'Bloga operacija');
                if ($o['op'] === 'meta') {
                    $set = $o['set'] ?? [];
                    unset($set['rev']);
                    $meta = array_merge($meta, $set);
                    continue;
                }
                $coll = $o['coll'] ?? '';
                if (!isset(self::COLLS[$coll])) throw new ApiError(400, "Nežinoma kolekcija: $coll");
                $key = self::COLLS[$coll];
                if ($o['op'] === 'add' || $o['op'] === 'upsert') {
                    $v = $o['value'] ?? null;
                    if (!is_array($v) || !isset($v[$key]) || $v[$key] === '') throw new ApiError(400, "Trūksta $key ($coll)");
                    $old = self::get($coll, (string) $v[$key]);
                    if ($o['op'] === 'add' && $old) throw new ApiError(409, "Jau yra: $coll/" . $v[$key]);
                    $new = $old ? array_merge($old, $v) : $v;
                    $new = self::stamp($coll, $new, $old, $actor);
                    if ($ctx) $ctx->check($coll, $old, $new, !empty($o['force']));
                    $new = self::reown($coll, $old, $new);
                    self::put($coll, $new, $old === null);
                    continue;
                }
                $id = (string) ($o['id'] ?? '');
                $old = self::get($coll, $id);
                if ($o['op'] === 'patch') {
                    if (!$old) throw new ApiError(404, "Nerasta: $coll/$id");
                    $new = array_merge($old, $o['set'] ?? []);
                    $new[$key] = $old[$key];
                    $new = self::stamp($coll, $new, $old, $actor);
                    if ($ctx) $ctx->check($coll, $old, $new, !empty($o['force']));
                    $new = self::reown($coll, $old, $new);
                    self::put($coll, $new, false);
                    continue;
                }
                if ($o['op'] === 'remove') {
                    if ($old && $ctx) $ctx->checkRemove($coll, $old);
                    Db::run('DELETE FROM records WHERE coll = ? AND rid = ?', [$coll, $id]);
                    continue;
                }
                throw new ApiError(400, 'Nežinoma operacija: ' . $o['op']);
            }
            $meta['rev'] = (int) ($meta['rev'] ?? 0) + 1;
            $meta['updated'] = date('Y-m-d\TH:i');
            $meta['updated_by'] = $actor['label'];
            Db::run("UPDATE meta SET v = ? WHERE k = 'doc'", [json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
            Db::run('INSERT INTO oplog (user_id, actor, at, rev, summary, ops) VALUES (?, ?, ?, ?, ?, ?)', [
                $actor['id'], $actor['label'], Db::now(), $meta['rev'], mb_substr(self::summary($ops), 0, 250), json_encode($ops, JSON_UNESCAPED_UNICODE),
            ]);
            $pdo->commit();
            return (int) $meta['rev'];
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /* Savininkas ir autorius: nauji įrašai priskiriami tam, kas juos sukūrė. */
    private static function stamp(string $coll, array $new, ?array $old, array $actor): array
    {
        if (in_array($coll, ['companies', 'campaigns'], true) && empty($new['owner']) && $actor['id']) $new['owner'] = $actor['id'];
        if ($coll === 'events' && !$old) {
            if (empty($new['by']) || in_array($new['by'], ['vartotoja', 'tu'], true)) $new['by'] = $actor['label'];
        }
        if ($coll === 'companies') {
            $new['email'] = strtolower(trim((string) ($new['email'] ?? '')));
            if (!isset($new['campaigns']) || !is_array($new['campaigns'])) $new['campaigns'] = [];
        }
        return $new;
    }

    /* įmonė, įtraukta į kitos narės kampaniją (kai leidžiama), pereina tos kampanijos savininkei */
    private static function reown(string $coll, ?array $old, array $new): array
    {
        if ($coll !== 'companies' || !$old) return $new;
        $added = array_values(array_diff($new['campaigns'] ?? [], $old['campaigns'] ?? []));
        if (!$added) return $new;
        $k = self::get('campaigns', (string) end($added));
        if ($k && !empty($k['owner'])) $new['owner'] = (int) $k['owner'];
        return $new;
    }

    public static function summary(array $ops): string
    {
        $sum = [];
        foreach ($ops as $o) { $k = ($o['op'] ?? '?') . ':' . ($o['coll'] ?? 'meta'); $sum[$k] = ($sum[$k] ?? 0) + 1; }
        $out = [];
        foreach ($sum as $k => $n) $out[] = $n > 1 ? "{$k}×{$n}" : $k;
        return implode(', ', $out);
    }
}
