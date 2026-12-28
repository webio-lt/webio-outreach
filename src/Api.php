<?php
declare(strict_types=1);

namespace WM;

/* JSON API. Suderinama su vietine versija (api/rev, api/db, api/ops) + paskyros, paštas, statistika. */
final class Api
{
    private static array $body = [];

    public static function handle(string $method, string $path): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        try {
            if (!wm_config()) throw new ApiError(503, 'Not configured yet. Open /setup');
            $raw = file_get_contents('php://input') ?: '';
            if (strlen($raw) > 8_000_000) throw new ApiError(413, 'Request too large');
            self::$body = $raw !== '' ? (json_decode($raw, true) ?? []) : [];
            if ($method !== 'GET' && !isset($_SERVER['HTTP_AUTHORIZATION']) && !isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
                // naršyklės užklausos: tik JSON iš to paties šaltinio (CSRF apsauga kartu su SameSite=Strict)
                if (stripos((string) ($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json') === false) throw new ApiError(415, 'Reikia JSON');
                $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
                if ($origin !== '') {
                    $o = parse_url($origin);
                    $oh = strtolower(($o['host'] ?? '') . (isset($o['port']) ? ':' . $o['port'] : ''));
                    if ($oh !== strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''))) throw new ApiError(403, 'Cross-origin request refused');
                }
            }
            $out = self::route($method, trim($path, '/'));
            echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (ApiError $e) {
            http_response_code($e->status);
            echo json_encode(['error' => $e->getMessage()] + $e->extra, JSON_UNESCAPED_UNICODE);
        } catch (\Throwable $e) {
            wm_log('error', $e::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            http_response_code(500);
            echo json_encode(['error' => 'Server error. Details in storage/logs/error.log'], JSON_UNESCAPED_UNICODE);
        }
    }

    private static function in(string $k, mixed $def = null): mixed { return self::$body[$k] ?? $def; }
    private static function str(string $k, int $max = 500): string { return mb_substr(trim((string) (self::$body[$k] ?? '')), 0, $max); }

    private static function route(string $m, string $p): array
    {
        $seg = explode('/', $p);
        $id = isset($seg[1]) && ctype_digit($seg[1]) ? (int) $seg[1] : null;
        $r = "$m {$seg[0]}" . (isset($seg[1]) ? '/' . ($id !== null ? '{id}' : $seg[1]) : '') . (isset($seg[2]) ? '/' . $seg[2] : '');

        // be prisijungimo
        switch ($r) {
            case 'GET health': return ['ok' => true, 'version' => WM_VERSION, 'time' => date('c')];
            case 'POST login': return ['user' => Auth::login(self::str('email', 190), (string) self::in('password', ''))];
            case 'POST logout': Auth::logout(); return ['ok' => true];
            case 'POST invite': return ['user' => Auth::acceptInvite(self::str('token', 100), (string) self::in('password', ''))];
            case 'GET invite': return self::inviteInfo((string) ($_GET['token'] ?? ''));
        }

        $me = Auth::require();
        if (!Auth::viaToken()) session_write_close();   // sesijos neužrakina lygiagrečių užklausų

        switch ($r) {
            case 'GET me': return ['user' => $me, 'users' => self::users(), 'version' => WM_VERSION];
            case 'GET rev': return ['rev' => Store::rev(), 'synced' => Store::meta()['gmail_synced'] ?? null];
            case 'GET db': return Store::load() + ['users' => self::users()];
            case 'POST ops': return self::ops($me);
            case 'POST check': return self::check();
            case 'GET stats': return self::stats();
            case 'GET messages': return self::messages();
            case 'GET messages/{id}': return self::message($id);
            case 'PATCH messages/{id}':
                // priskirti laišką įmonėms ranka (pvz. atsakymas iš nežinomo adreso); be įvykių
                self::message($id);
                $ids = array_values(array_filter(array_map('strval', (array) self::in('companies', [])), fn($x) => Store::get('companies', $x) !== null));
                Db::run('UPDATE messages SET companies = ? WHERE id = ?', [implode(',', $ids), $id]);
                return ['ok' => true, 'companies' => $ids];
            case 'GET oplog': return ['items' => Db::all('SELECT id, user_id, actor, at, rev, summary FROM oplog ORDER BY id DESC LIMIT ' . min(500, max(1, (int) ($_GET['limit'] ?? 100))))];

            case 'GET mailboxes': return ['items' => self::mailboxes($me)];
            case 'POST mailboxes': return self::mailboxSave($me, null);
            case 'PATCH mailboxes/{id}': return self::mailboxSave($me, $id);
            case 'DELETE mailboxes/{id}': self::mailboxOwn($me, $id); Db::run('UPDATE mailboxes SET active = 0, imap_pass = NULL WHERE id = ?', [$id]); return ['ok' => true];
            case 'POST mailboxes/{id}/test': $mb = self::mailboxOwn($me, $id); try { return MailSync::test($mb); } catch (\Throwable $e) { throw new ApiError(400, $e->getMessage()); }
            case 'POST sync':
                @set_time_limit(120);
                $r = MailSync::runAll($id ?? (isset(self::$body['mailbox']) ? (int) self::$body['mailbox'] : null));
                return $r + ['rev' => Store::rev()];

            case 'GET users': return ['items' => self::users(true)];
            case 'POST users': return self::invite($me);
            case 'PATCH users/{id}': return self::userUpdate($me, $id);
            case 'POST users/{id}/invite': Auth::requireAdmin(); return self::reinvite($id);
            case 'POST password': Auth::changePassword($me, (string) self::in('old', ''), (string) self::in('new', '')); return ['ok' => true];

            case 'GET tokens': return ['items' => Db::all('SELECT id, name, created_at, last_used FROM api_tokens WHERE user_id = ? ORDER BY id', [$me['id']])];
            case 'POST tokens': return ['token' => Auth::newToken($me, self::str('name', 80) ?: 'Claude'), 'note' => 'Raktas rodomas tik dabar – nukopijuokite.'];
            case 'DELETE tokens/{id}': Db::run('DELETE FROM api_tokens WHERE id = ? AND user_id = ?', [$id, $me['id']]); return ['ok' => true];

            case 'GET export':
                Auth::requireAdmin();
                header('Content-Disposition: attachment; filename="webio-marketing-' . date('Y-m-d') . '.json"');
                return Store::load();
        }
        throw new ApiError(404, 'No such endpoint: ' . $p);
    }

    private static function users(bool $full = false): array
    {
        $cols = $full ? 'id, name, email, role, color, active, last_login, created_at, invite_hash IS NOT NULL AS invited' : 'id, name, email, role, color, active';
        return array_map(function ($u) use ($full) {
            $u['id'] = (int) $u['id']; $u['active'] = (int) $u['active']; $u['label'] = 'u' . $u['id'];
            if ($full) $u['invited'] = (bool) $u['invited'];
            return $u;
        }, Db::all("SELECT $cols FROM users ORDER BY id"));
    }

    private static function ops(array $me): array
    {
        $ops = self::in('ops');
        if (!is_array($ops) || !$ops) throw new ApiError(400, 'No operations');
        if (count($ops) > 3000) throw new ApiError(413, 'Too many operations at once');
        $label = Auth::viaToken() && self::in('by') === 'claude' ? 'claude' : $me['label'];
        $rev = Store::apply($ops, Auth::actor($me, $label));
        return ['rev' => $rev];
    }

    /** Ar galima rašyti šiam adresui / domenui (prieš pridedant į kampaniją). */
    private static function check(): array
    {
        $items = self::in('items') ?? [['email' => self::in('email'), 'domain' => self::in('domain'), 'name' => self::in('name')]];
        $out = [];
        foreach (array_slice((array) $items, 0, 500) as $it) {
            $email = strtolower(trim((string) ($it['email'] ?? '')));
            $domain = Rules::domainOf((string) (($it['domain'] ?? '') ?: $email));
            if (Rules::isFree($domain)) $domain = '';
            $res = ['email' => $email, 'domain' => $domain, 'ok' => true];
            if ($b = Guard::blocked($email, $domain)) { $res['ok'] = false; $res['blocked'] = $b; }
            $cs = MailSync::companiesFor(array_filter([$email, $domain ? "x@$domain" : '']));
            if ($cs) {
                $c = reset($cs);
                $res['company'] = ['id' => $c['id'], 'name' => $c['name'] ?? '', 'status' => $c['status'] ?? '', 'owner' => $c['owner'] ?? null, 'locked' => Guard::locked($c)];
                if ($res['company']['locked'] || in_array($c['status'] ?? '', ['nesiusti', 'nesidomi'], true)) $res['ok'] = false;
            }
            $out[] = $res;
        }
        return ['items' => $out];
    }

    /** Statistika: pagal narę ir bendrai; išsiųsta šiandien / per 7 d. kiekvienai dėžutei (limitams). */
    private static function stats(): array
    {
        $today = date('Y-m-d');
        $w7 = Rules::plusDays($today, -6);
        $by = [];
        foreach (Db::all("SELECT owner_id, data FROM records WHERE coll = 'companies'") as $r) {
            $c = json_decode($r['data'], true);
            $o = (int) ($r['owner_id'] ?? 0);
            $by[$o]['status'][$c['status'] ?? '?'] = ($by[$o]['status'][$c['status'] ?? '?'] ?? 0) + 1;
            $by[$o]['companies'] = ($by[$o]['companies'] ?? 0) + 1;
            if (!empty($c['deal'])) $by[$o]['deals'] = ($by[$o]['deals'] ?? 0) + (float) $c['deal'];
        }
        $boxes = [];
        foreach (Db::all('SELECT id, user_id, label, address, daily_limit, last_sync, last_error, active FROM mailboxes WHERE active = 1 ORDER BY id') as $mb) {
            $rows = Db::all("SELECT sent_at, to_addrs, cc_addrs, bcc_addrs FROM messages WHERE mailbox_id = ? AND folder = 'sent' AND sent_at >= ?", [$mb['id'], gmdate('Y-m-d H:i:s', strtotime($w7 . ' 00:00:00'))]);
            $t = 0; $w = 0;
            foreach ($rows as $x) {
                $n = count(array_filter(explode(', ', $x['to_addrs'] . ', ' . $x['cc_addrs'] . ', ' . $x['bcc_addrs'])));
                $w += $n;
                if (date('Y-m-d', strtotime($x['sent_at'] . ' UTC')) === $today) $t += $n;
            }
            $boxes[] = ['id' => (int) $mb['id'], 'user_id' => (int) $mb['user_id'], 'label' => $mb['label'], 'address' => $mb['address'], 'limit' => (int) $mb['daily_limit'], 'today' => $t, 'week' => $w, 'last_sync' => $mb['last_sync'], 'error' => $mb['last_error']];
        }
        $ev = [];
        foreach (Db::all("SELECT data FROM records WHERE coll = 'events'") as $r) {
            $e = json_decode($r['data'], true);
            if (($e['date'] ?? '') < Rules::plusDays($today, -90)) continue;
            $ev[] = ['t' => $e['type'] ?? '', 'd' => $e['date'] ?? '', 'by' => $e['by'] ?? '', 'c' => $e['company'] ?? ''];
        }
        return ['by_owner' => $by, 'mailboxes' => $boxes, 'events90' => $ev, 'today' => $today];
    }

    private static function messages(): array
    {
        $w = []; $p = [];
        if (!empty($_GET['company'])) { $w[] = "(',' || companies || ',') LIKE ?"; $p[] = '%,' . $_GET['company'] . ',%'; }
        if (!empty($_GET['kind'])) { $w[] = 'kind = ?'; $p[] = $_GET['kind']; }
        if (!empty($_GET['mailbox'])) { $w[] = 'mailbox_id = ?'; $p[] = (int) $_GET['mailbox']; }
        $sql = 'SELECT id, mailbox_id, folder, sent_at, from_addr, from_name, to_addrs, bcc_addrs, subject, snippet, kind, companies, handled FROM messages'
            . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY sent_at DESC LIMIT ' . min(500, max(1, (int) ($_GET['limit'] ?? 100)));
        if (!Db::isSqlite()) $sql = str_replace("(',' || companies || ',')", "CONCAT(',', companies, ',')", $sql);
        return ['items' => array_map(fn($x) => $x + ['bcc_count' => count(array_filter(explode(', ', (string) $x['bcc_addrs'])))], Db::all($sql, $p))];
    }

    private static function message(int $id): array
    {
        $m = Db::one('SELECT * FROM messages WHERE id = ?', [$id]);
        if (!$m) throw new ApiError(404, 'Email not found');
        return $m;
    }

    private static function mailboxes(array $me): array
    {
        return array_map(function ($m) {
            $m['has_pass'] = $m['imap_pass'] !== null && $m['imap_pass'] !== '';
            unset($m['imap_pass'], $m['state']);
            return $m;
        }, Db::all('SELECT * FROM mailboxes WHERE active = 1 ORDER BY id'));
    }

    private static function mailboxOwn(array $me, ?int $id): array
    {
        $mb = $id ? Db::one('SELECT * FROM mailboxes WHERE id = ? AND active = 1', [$id]) : null;
        if (!$mb) throw new ApiError(404, 'Mailbox not found');
        if ((int) $mb['user_id'] !== $me['id'] && $me['role'] !== 'admin') throw new ApiError(403, 'This mailbox belongs to another member');
        return $mb;
    }

    private static function mailboxSave(array $me, ?int $id): array
    {
        $old = $id ? self::mailboxOwn($me, $id) : null;
        $f = [
            'label' => self::str('label', 80) ?: ($old['label'] ?? ''),
            'address' => strtolower(self::str('address', 190)) ?: ($old['address'] ?? ''),
            'imap_host' => self::str('imap_host', 120) ?: ($old['imap_host'] ?? 'imap.hostinger.com'),
            'imap_port' => (int) (self::in('imap_port') ?: ($old['imap_port'] ?? 993)),
            'imap_user' => self::str('imap_user', 190) ?: ($old['imap_user'] ?? self::str('address', 190)),
            'daily_limit' => max(1, min(500, (int) (self::in('daily_limit') ?: ($old['daily_limit'] ?? 20)))),
        ];
        if (!filter_var($f['address'], FILTER_VALIDATE_EMAIL)) throw new ApiError(400, 'Invalid mailbox address');
        try { Imap::assertPublicHost($f['imap_host'], $f['imap_port']); } catch (\RuntimeException $e) { throw new ApiError(400, $e->getMessage()); }
        $pass = (string) self::in('imap_pass', '');
        $userId = $old ? (int) $old['user_id'] : (int) (($me['role'] === 'admin' && self::in('user_id')) ? self::in('user_id') : $me['id']);
        if ($old) {
            $sql = 'UPDATE mailboxes SET label = ?, address = ?, imap_host = ?, imap_port = ?, imap_user = ?, daily_limit = ?' . ($pass !== '' ? ', imap_pass = ?, last_error = NULL' : '') . ' WHERE id = ?';
            $p = array_values($f);
            if ($pass !== '') $p[] = Crypto::encrypt($pass);
            $p[] = $id;
            Db::run($sql, $p);
        } else {
            if ($pass === '') throw new ApiError(400, 'Enter the mailbox password (for Gmail, an app password)');
            Db::run('INSERT INTO mailboxes (user_id, label, address, imap_host, imap_port, imap_user, imap_pass, daily_limit, created_at) VALUES (?,?,?,?,?,?,?,?,?)',
                [$userId, $f['label'] ?: $f['address'], $f['address'], $f['imap_host'], $f['imap_port'], $f['imap_user'], Crypto::encrypt($pass), $f['daily_limit'], Db::now()]);
            $id = Db::lastId();
        }
        $mb = Db::one('SELECT * FROM mailboxes WHERE id = ?', [$id]);
        $test = null;
        try { $test = MailSync::test($mb); } catch (\Throwable $e) { $test = ['ok' => false, 'error' => $e->getMessage()]; Db::run('UPDATE mailboxes SET last_error = ? WHERE id = ?', [mb_substr($e->getMessage(), 0, 250), $id]); }
        return ['id' => $id, 'test' => $test];
    }

    private static function inviteLink(string $token): string
    {
        $base = rtrim((string) (wm_config()['base_url'] ?? ''), '/');
        if ($base === '') $base = 'https://' . ($_SERVER['HTTP_HOST'] ?? 'localhost');
        return $base . '/#/kvietimas/' . $token;
    }

    private static function invite(array $me): array
    {
        Auth::requireAdmin();
        $palette = ['#2F3BE8', '#D9480F', '#0B7A55', '#9C36B5', '#C2255C'];
        $n = (int) (Db::one('SELECT COUNT(*) n FROM users')['n'] ?? 0);
        $r = Auth::createUser(self::str('name', 80), self::str('email', 190), self::str('role', 10) ?: 'member', null, self::str('color', 9) ?: $palette[$n % count($palette)]);
        return ['id' => $r['id'], 'link' => self::inviteLink($r['invite']), 'note' => 'The link is valid for 7 days. Send it yourself; the member will set a password.'];
    }

    private static function reinvite(int $id): array
    {
        $t = bin2hex(random_bytes(24));
        Db::run('UPDATE users SET invite_hash = ?, invite_expires = ? WHERE id = ?', [hash('sha256', $t), gmdate('Y-m-d H:i:s', time() + 7 * 86400), $id]);
        return ['link' => self::inviteLink($t)];
    }

    private static function inviteInfo(string $token): array
    {
        $u = $token ? Db::one('SELECT name, email, invite_expires FROM users WHERE invite_hash = ? AND active = 1', [hash('sha256', $token)]) : null;
        if (!$u || ($u['invite_expires'] && $u['invite_expires'] < Db::now())) throw new ApiError(404, 'Invite is invalid or expired');
        return ['name' => $u['name'], 'email' => $u['email']];
    }

    private static function userUpdate(array $me, int $id): array
    {
        if ($id !== $me['id'] && $me['role'] !== 'admin') throw new ApiError(403, 'Tik administratorei');
        $set = []; $p = [];
        if (($v = self::str('name', 80)) !== '') { $set[] = 'name = ?'; $p[] = $v; }
        if (preg_match('/^#[0-9a-f]{6}$/i', $v = self::str('color', 9))) { $set[] = 'color = ?'; $p[] = $v; }
        if ($me['role'] === 'admin' && $id !== $me['id']) {
            if (self::in('active') !== null) { $set[] = 'active = ?'; $p[] = self::in('active') ? 1 : 0; }
            if (in_array(self::in('role'), ['admin', 'member'], true)) { $set[] = 'role = ?'; $p[] = self::in('role'); }
        }
        if (!$set) throw new ApiError(400, 'Nothing to change');
        $p[] = $id;
        Db::run('UPDATE users SET ' . implode(', ', $set) . ' WHERE id = ?', $p);
        return ['ok' => true, 'users' => self::users(true)];
    }
}
