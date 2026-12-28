<?php
declare(strict_types=1);

namespace WM;

/* db.json (vietinė versija) → duomenų bazė. Esami įrašai priskiriami nurodytai narei. */
final class Importer
{
    public static function fromDoc(array $doc, int $ownerId, bool $replace = false): array
    {
        foreach (array_keys(Store::COLLS) as $c) if (!isset($doc[$c]) || !is_array($doc[$c])) throw new ApiError(400, "The file has no \"$c\". Is this a Webio Outreach db.json?");
        $pdo = Db::pdo();
        $pdo->beginTransaction();
        try {
            if ($replace) Db::run('DELETE FROM records');
            $n = [];
            $seq = (int) floor(microtime(true) * 1000) * 1000;
            foreach (Store::COLLS as $coll => $key) {
                $n[$coll] = 0;
                foreach ($doc[$coll] as $v) {
                    if (!is_array($v) || !isset($v[$key])) continue;
                    if (in_array($coll, ['companies', 'campaigns'], true) && empty($v['owner'])) $v['owner'] = $ownerId;
                    $email = $coll === 'companies' ? (strtolower(trim((string) ($v['email'] ?? ''))) ?: null) : null;
                    $domain = $coll === 'companies' ? (strtolower(trim((string) ($v['domain'] ?? ''))) ?: null) : ($coll === 'blocklist' ? strtolower((string) $v['domain']) : null);
                    $sql = Db::isSqlite()
                        ? 'INSERT OR REPLACE INTO records (coll, rid, data, owner_id, email, domain, seq, updated_at) VALUES (?,?,?,?,?,?,?,?)'
                        : 'REPLACE INTO records (coll, rid, data, owner_id, email, domain, seq, updated_at) VALUES (?,?,?,?,?,?,?,?)';
                    Db::run($sql, [$coll, (string) $v[$key], json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), isset($v['owner']) && is_numeric($v['owner']) ? (int) $v['owner'] : null, $email, $domain, ++$seq, Db::now()]);
                    $n[$coll]++;
                }
            }
            $meta = Store::meta();
            $src = $doc['meta'] ?? [];
            foreach (['done', 'gmail_synced', 'imported', 'source'] as $k) if (isset($src[$k])) $meta[$k] = $src[$k];
            $meta['rev'] = max((int) ($meta['rev'] ?? 0), (int) ($src['rev'] ?? 0)) + 1;
            $meta['migrated'] = date('Y-m-d\TH:i');
            $meta['updated'] = date('Y-m-d\TH:i');
            $meta['updated_by'] = 'sistema';
            Db::run("UPDATE meta SET v = ? WHERE k = 'doc'", [json_encode($meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
            Db::run('INSERT INTO oplog (user_id, actor, at, rev, summary, ops) VALUES (?,?,?,?,?,?)', [$ownerId, 'sistema', Db::now(), $meta['rev'], 'importas: ' . json_encode($n), '[]']);
            $pdo->commit();
            return $n;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    /** Kasdienė atsarginė kopija storage/backups/YYYY-MM-DD.json.gz (laikoma 30 d.). */
    public static function backup(): string
    {
        $dir = WM_STORAGE . '/backups';
        @mkdir($dir, 0700, true);
        $f = $dir . '/' . date('Y-m-d') . '.json.gz';
        $doc = Store::load();
        $doc['users'] = Db::all('SELECT id, name, email, role, color, active FROM users');
        file_put_contents($f, gzencode(json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 9), LOCK_EX);
        foreach (glob($dir . '/*.json.gz') ?: [] as $old) if (filemtime($old) < time() - 30 * 86400) @unlink($old);
        return $f;
    }
}
