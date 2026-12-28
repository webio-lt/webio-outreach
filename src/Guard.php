<?php
declare(strict_types=1);

namespace WM;

/* Apsauga: tos pačios įmonės nerašome du kartus, „Nesiųsti“ – niekada, kitos narės aktyvių įmonių neperimame. */
final class Guard
{
    public function __construct(private array $actor) {}

    private function userName(?int $id): string
    {
        if (!$id) return 'another member';
        $u = Db::one('SELECT name FROM users WHERE id = ?', [$id]);
        return $u['name'] ?? 'another member';
    }

    public static function blocked(?string $email, ?string $domain): ?array
    {
        $keys = array_values(array_filter([strtolower((string) $email), strtolower((string) $domain)]));
        if (!$keys) return null;
        $in = implode(',', array_fill(0, count($keys), '?'));
        $r = Db::one("SELECT data FROM records WHERE coll = 'blocklist' AND rid IN ($in)", $keys);
        return $r ? json_decode($r['data'], true) : null;
    }

    /** Ar įmonė „užimta“: aktyvi būsena arba laiškas / atsakymas per paskutines LOCK_DAYS dienų. */
    public static function locked(array $c): bool
    {
        if (in_array($c['status'] ?? '', Rules::ACTIVE_STATUSES, true)) return true;
        $since = Rules::plusDays(date('Y-m-d'), -Rules::LOCK_DAYS);
        $like = '%"company":' . json_encode($c['id'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . '%';
        foreach (Db::all("SELECT data FROM records WHERE coll = 'events' AND data LIKE ?", [$like]) as $r) {
            $e = json_decode($r['data'], true);
            if (in_array($e['type'] ?? '', ['issiusta', 'priminimas', 'atsake', 'skambutis', 'demo'], true) && ($e['date'] ?? '') >= $since) return true;
        }
        return false;
    }

    public function check(string $coll, ?array $old, array $new, bool $force): void
    {
        if ($coll !== 'companies') return;
        if ($force && ($this->actor['role'] ?? '') === 'admin') return;
        $email = strtolower(trim((string) ($new['email'] ?? '')));
        $domain = strtolower(trim((string) ($new['domain'] ?? '')));
        if ($domain && Rules::isFree($domain)) $domain = '';

        if (!$old) {
            // nauja įmonė: ar jau yra tokia (pagal el. paštą ar domeną)
            $p = []; $w = [];
            if ($email) { $w[] = 'email = ?'; $p[] = $email; }
            if ($domain) { $w[] = 'domain = ?'; $p[] = $domain; }
            if ($w) {
                $dup = Db::one("SELECT rid, owner_id, data FROM records WHERE coll = 'companies' AND rid <> ? AND (" . implode(' OR ', $w) . ')', array_merge([(string) $new['id']], $p));
                if ($dup) {
                    $d = json_decode($dup['data'], true);
                    throw new ApiError(409, sprintf('"%s" is already on the list (%s, %s).', $d['name'] ?? $dup['rid'], $this->userName($dup['owner_id'] ? (int) $dup['owner_id'] : null), Rules::ST_LABEL[$d['status'] ?? ''] ?? ''), ['code' => 'duplicate', 'company' => $dup['rid']]);
                }
            }
            if ($b = self::blocked($email, $domain)) throw new ApiError(409, sprintf('"%s" is on the do-not-contact list (%s).', $new['name'] ?? $new['id'], $b['reason'] ?? ''), ['code' => 'blocked']);
            return;
        }

        // esama įmonė: tikrinama tik tada, kai ji įtraukiama į naują kampaniją
        $added = array_diff($new['campaigns'] ?? [], $old['campaigns'] ?? []);
        if (!$added) return;
        if (($old['status'] ?? '') === 'nesiusti' || self::blocked($email, $domain)) {
            throw new ApiError(409, sprintf('"%s" said no, so it can\'t be added to campaigns.', $old['name'] ?? $old['id']), ['code' => 'blocked']);
        }
        $owner = isset($old['owner']) ? (int) $old['owner'] : 0;
        foreach ($added as $kid) {
            $k = Store::get('campaigns', (string) $kid);
            $kOwner = $k && isset($k['owner']) ? (int) $k['owner'] : (int) ($this->actor['id'] ?? 0);
            if ($owner && $kOwner && $owner !== $kOwner && self::locked($old)) {
                throw new ApiError(409, sprintf('%2$s is working with "%1$s" (%3$s). It can\'t be added to another campaign, so the two of you don\'t email the same company.', $old['name'] ?? $old['id'], $this->userName($owner), Rules::ST_LABEL[$old['status'] ?? ''] ?? ''), ['code' => 'owned', 'owner' => $owner]);
            }
        }
    }

    public function checkRemove(string $coll, array $old): void
    {
        if ($coll === 'companies' && ($this->actor['role'] ?? '') !== 'admin' && isset($old['owner']) && (int) $old['owner'] !== (int) ($this->actor['id'] ?? 0)) {
            throw new ApiError(403, 'You can\'t remove another member\'s company.');
        }
    }
}
