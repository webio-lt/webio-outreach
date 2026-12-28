<?php
declare(strict_types=1);

namespace WM;

use PDO;

/* PDO jungtis ir schema. Veikia su MySQL (Hostinger) ir SQLite (testai, vietinis paleidimas). */
final class Db
{
    private static ?PDO $pdo = null;

    public static function set(PDO $pdo): void { self::$pdo = $pdo; }

    public static function pdo(): PDO
    {
        if (self::$pdo) return self::$pdo;
        $c = wm_config();
        if (!$c) throw new \RuntimeException('Nėra konfigūracijos (storage/config.php). Atidarykite /setup.');
        self::$pdo = self::connect($c['db']);
        return self::$pdo;
    }

    public static function connect(array $db): PDO
    {
        $opt = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false];
        if (($db['driver'] ?? 'mysql') === 'sqlite') {
            $pdo = new PDO('sqlite:' . $db['path'], null, null, $opt);
            $pdo->exec('PRAGMA journal_mode=WAL; PRAGMA foreign_keys=ON; PRAGMA busy_timeout=5000');
            return $pdo;
        }
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $db['host'] ?? 'localhost', (int)($db['port'] ?? 3306), $db['name']);
        $pdo = new PDO($dsn, $db['user'], $db['pass'], $opt);
        $pdo->exec("SET time_zone = '+00:00', sql_mode = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'");
        return $pdo;
    }

    public static function isSqlite(): bool { return self::pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'; }

    public static function one(string $sql, array $p = []): ?array
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($p);
        $r = $st->fetch();
        return $r === false ? null : $r;
    }

    public static function all(string $sql, array $p = []): array
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($p);
        return $st->fetchAll();
    }

    public static function run(string $sql, array $p = []): int
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($p);
        return $st->rowCount();
    }

    public static function lastId(): int { return (int) self::pdo()->lastInsertId(); }

    public static function now(): string { return gmdate('Y-m-d H:i:s'); }

    /* Schemos versijos – kiekviena migracija vykdoma vieną kartą. */
    public static function migrate(): array
    {
        $pdo = self::pdo();
        $sqlite = self::isSqlite();
        $ai = $sqlite ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
        $txt = $sqlite ? 'TEXT' : 'MEDIUMTEXT';
        $eng = $sqlite ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $pdo->exec("CREATE TABLE IF NOT EXISTS schema_version (version INT NOT NULL PRIMARY KEY, applied_at VARCHAR(19) NOT NULL)$eng");
        $done = array_map('intval', array_column(self::all('SELECT version FROM schema_version'), 'version'));
        $steps = [
            1 => [
                "CREATE TABLE users (id $ai, name VARCHAR(80) NOT NULL, email VARCHAR(190) NOT NULL UNIQUE, role VARCHAR(10) NOT NULL DEFAULT 'member', color VARCHAR(9) NOT NULL DEFAULT '#2F3BE8', pass_hash VARCHAR(255) NULL, invite_hash VARCHAR(64) NULL, invite_expires VARCHAR(19) NULL, created_at VARCHAR(19) NOT NULL, last_login VARCHAR(19) NULL, active TINYINT NOT NULL DEFAULT 1)$eng",
                "CREATE TABLE api_tokens (id $ai, user_id INT NOT NULL, name VARCHAR(80) NOT NULL, token_hash VARCHAR(64) NOT NULL UNIQUE, created_at VARCHAR(19) NOT NULL, last_used VARCHAR(19) NULL)$eng",
                "CREATE TABLE records (coll VARCHAR(20) NOT NULL, rid VARCHAR(160) NOT NULL, data $txt NOT NULL, owner_id INT NULL, email VARCHAR(190) NULL, domain VARCHAR(190) NULL, seq BIGINT NOT NULL DEFAULT 0, updated_at VARCHAR(19) NOT NULL, PRIMARY KEY (coll, rid))$eng",
                "CREATE INDEX records_email ON records (email)",
                "CREATE INDEX records_domain ON records (domain)",
                "CREATE TABLE meta (k VARCHAR(40) NOT NULL PRIMARY KEY, v $txt NOT NULL)$eng",
                "CREATE TABLE oplog (id $ai, user_id INT NULL, actor VARCHAR(40) NOT NULL, at VARCHAR(19) NOT NULL, rev INT NOT NULL, summary VARCHAR(255) NOT NULL, ops $txt NOT NULL)$eng",
                "CREATE TABLE mailboxes (id $ai, user_id INT NOT NULL, label VARCHAR(80) NOT NULL, address VARCHAR(190) NOT NULL, imap_host VARCHAR(120) NOT NULL, imap_port INT NOT NULL DEFAULT 993, imap_user VARCHAR(190) NOT NULL, imap_pass $txt NULL, inbox_folder VARCHAR(120) NOT NULL DEFAULT 'INBOX', sent_folder VARCHAR(120) NULL, daily_limit INT NOT NULL DEFAULT 20, state $txt NULL, last_sync VARCHAR(19) NULL, last_error VARCHAR(255) NULL, active TINYINT NOT NULL DEFAULT 1, created_at VARCHAR(19) NOT NULL)$eng",
                "CREATE TABLE messages (id $ai, mailbox_id INT NOT NULL, folder VARCHAR(10) NOT NULL, uid BIGINT NOT NULL, msgid VARCHAR(250) NULL, sent_at VARCHAR(19) NOT NULL, from_addr VARCHAR(190) NULL, from_name VARCHAR(190) NULL, to_addrs $txt NULL, cc_addrs $txt NULL, bcc_addrs $txt NULL, subject VARCHAR(400) NULL, snippet VARCHAR(400) NULL, body $txt NULL, kind VARCHAR(12) NOT NULL DEFAULT 'other', companies VARCHAR(2000) NULL, handled TINYINT NOT NULL DEFAULT 0, UNIQUE (mailbox_id, folder, uid))$eng",
                "CREATE INDEX messages_sent ON messages (sent_at)",
                "CREATE TABLE login_attempts (id $ai, ip VARCHAR(64) NOT NULL, email VARCHAR(190) NULL, at VARCHAR(19) NOT NULL, ok TINYINT NOT NULL DEFAULT 0)$eng",
                "CREATE INDEX login_attempts_ip ON login_attempts (ip, at)",
            ],
        ];
        $applied = [];
        foreach ($steps as $v => $sqls) {
            if (in_array($v, $done, true)) continue;
            foreach ($sqls as $s) $pdo->exec($s);
            self::run('INSERT INTO schema_version (version, applied_at) VALUES (?, ?)', [$v, self::now()]);
            $applied[] = $v;
        }
        if (!self::one("SELECT k FROM meta WHERE k = 'doc'")) {
            self::run("INSERT INTO meta (k, v) VALUES ('doc', ?)", [json_encode(['schema' => 1, 'app' => 'Webio Marketing', 'mode' => 'db', 'rev' => 0, 'done' => new \stdClass()])]);
        }
        return $applied;
    }
}
