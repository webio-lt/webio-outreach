<?php
declare(strict_types=1);

namespace WM;

/* Prisijungimas: sesija (naršyklė) arba API raktas (Claude, scenarijai). Slaptažodžius įveda tik pačios narės. */
final class Auth
{
    private static ?array $user = null;
    private static bool $viaToken = false;

    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) return;
        $secure = (($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        session_name('wm_sid');
        session_set_cookie_params(['lifetime' => 60 * 60 * 24 * 30, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Strict']);
        @mkdir(WM_STORAGE . '/sessions', 0700, true);
        session_save_path(WM_STORAGE . '/sessions');
        ini_set('session.gc_maxlifetime', (string) (60 * 60 * 24 * 30));
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_start();
    }

    public static function user(): ?array
    {
        if (self::$user) return self::$user;
        $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (preg_match('/^Bearer\s+(\S+)$/i', $h, $m)) {
            $t = Db::one('SELECT t.id AS tid, u.* FROM api_tokens t JOIN users u ON u.id = t.user_id WHERE t.token_hash = ? AND u.active = 1', [hash('sha256', $m[1])]);
            if (!$t) throw new ApiError(401, 'Neteisingas API raktas');
            Db::run('UPDATE api_tokens SET last_used = ? WHERE id = ?', [Db::now(), $t['tid']]);
            self::$viaToken = true;
            return self::$user = self::public($t);
        }
        self::startSession();
        $id = $_SESSION['uid'] ?? null;
        if (!$id) return null;
        $u = Db::one('SELECT * FROM users WHERE id = ? AND active = 1', [$id]);
        return self::$user = $u ? self::public($u) : null;
    }

    public static function viaToken(): bool { return self::$viaToken; }

    public static function require(): array
    {
        $u = self::user();
        if (!$u) throw new ApiError(401, 'Reikia prisijungti');
        return $u;
    }

    public static function requireAdmin(): array
    {
        $u = self::require();
        if ($u['role'] !== 'admin') throw new ApiError(403, 'Tik administratorei');
        return $u;
    }

    public static function public(array $u): array
    {
        return ['id' => (int) $u['id'], 'name' => $u['name'], 'email' => $u['email'], 'role' => $u['role'], 'color' => $u['color'], 'label' => 'u' . $u['id']];
    }

    public static function actor(?array $u = null, ?string $label = null): array
    {
        $u = $u ?? self::require();
        return ['id' => $u['id'], 'label' => $label ?? $u['label'], 'role' => $u['role']];
    }

    private static function ip(): string { return substr((string) ($_SERVER['REMOTE_ADDR'] ?? 'cli'), 0, 64); }

    public static function login(string $email, string $pass): array
    {
        $ip = self::ip();
        $since = gmdate('Y-m-d H:i:s', time() - 15 * 60);
        $fails = (int) (Db::one('SELECT COUNT(*) n FROM login_attempts WHERE ip = ? AND at > ? AND ok = 0', [$ip, $since])['n'] ?? 0);
        if ($fails >= 8) throw new ApiError(429, 'Per daug bandymų. Pabandykite po 15 min.');
        $byEmail = (int) (Db::one('SELECT COUNT(*) n FROM login_attempts WHERE email = ? AND at > ? AND ok = 0', [strtolower(trim($email)), gmdate('Y-m-d H:i:s', time() - 3600)])['n'] ?? 0);
        if ($byEmail >= 20) throw new ApiError(429, 'Per daug bandymų šiai paskyrai. Pabandykite po valandos.');
        $u = Db::one('SELECT * FROM users WHERE email = ? AND active = 1', [strtolower(trim($email))]);
        $ok = $u && $u['pass_hash'] && password_verify($pass, $u['pass_hash']);
        Db::run('INSERT INTO login_attempts (ip, email, at, ok) VALUES (?, ?, ?, ?)', [$ip, strtolower(trim($email)), Db::now(), $ok ? 1 : 0]);
        if (!$ok) { usleep(400000); throw new ApiError(401, 'Neteisingas el. paštas arba slaptažodis'); }
        if (password_needs_rehash($u['pass_hash'], PASSWORD_DEFAULT)) Db::run('UPDATE users SET pass_hash = ? WHERE id = ?', [password_hash($pass, PASSWORD_DEFAULT), $u['id']]);
        self::startSession();
        session_regenerate_id(true);
        $_SESSION['uid'] = (int) $u['id'];
        Db::run('UPDATE users SET last_login = ? WHERE id = ?', [Db::now(), $u['id']]);
        return self::$user = self::public($u);
    }

    public static function logout(): void
    {
        self::startSession();
        $_SESSION = [];
        session_destroy();
        self::$user = null;
    }

    public static function checkPassword(string $p): void
    {
        if (mb_strlen($p) < 10) throw new ApiError(400, 'Slaptažodis turi būti bent 10 simbolių');
    }

    public static function createUser(string $name, string $email, string $role, ?string $pass = null, string $color = '#2F3BE8'): array
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new ApiError(400, 'Neteisingas el. paštas');
        if (Db::one('SELECT id FROM users WHERE email = ?', [$email])) throw new ApiError(409, 'Toks vartotojas jau yra');
        $token = null; $inviteHash = null; $exp = null;
        if ($pass !== null) self::checkPassword($pass);
        else { $token = bin2hex(random_bytes(24)); $inviteHash = hash('sha256', $token); $exp = gmdate('Y-m-d H:i:s', time() + 7 * 86400); }
        Db::run('INSERT INTO users (name, email, role, color, pass_hash, invite_hash, invite_expires, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [trim($name), $email, $role === 'admin' ? 'admin' : 'member', $color, $pass !== null ? password_hash($pass, PASSWORD_DEFAULT) : null, $inviteHash, $exp, Db::now()]);
        return ['id' => Db::lastId(), 'invite' => $token];
    }

    public static function acceptInvite(string $token, string $pass): array
    {
        self::checkPassword($pass);
        $u = Db::one('SELECT * FROM users WHERE invite_hash = ? AND active = 1', [hash('sha256', $token)]);
        if (!$u || ($u['invite_expires'] && $u['invite_expires'] < Db::now())) throw new ApiError(400, 'Kvietimas negalioja arba pasibaigė – paprašykite naujo');
        Db::run('UPDATE users SET pass_hash = ?, invite_hash = NULL, invite_expires = NULL WHERE id = ?', [password_hash($pass, PASSWORD_DEFAULT), $u['id']]);
        return self::login($u['email'], $pass);
    }

    public static function changePassword(array $me, string $old, string $new): void
    {
        $u = Db::one('SELECT pass_hash FROM users WHERE id = ?', [$me['id']]);
        if (!$u || !password_verify($old, (string) $u['pass_hash'])) throw new ApiError(400, 'Neteisingas dabartinis slaptažodis');
        self::checkPassword($new);
        Db::run('UPDATE users SET pass_hash = ? WHERE id = ?', [password_hash($new, PASSWORD_DEFAULT), $me['id']]);
    }

    public static function newToken(array $me, string $name): string
    {
        $t = 'wm_' . bin2hex(random_bytes(24));
        Db::run('INSERT INTO api_tokens (user_id, name, token_hash, created_at) VALUES (?, ?, ?, ?)', [$me['id'], mb_substr($name, 0, 80), hash('sha256', $t), Db::now()]);
        return $t;
    }
}
