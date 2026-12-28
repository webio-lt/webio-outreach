<?php
declare(strict_types=1);

/* Pirmas paleidimas: duomenų bazė, administratorė, duomenų importas. Veikia tik kol nėra storage/config.php. */

use WM\Db;

$done = (bool) wm_config();
$err = null;
$ok = null;
$h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

if (!$done && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    try {
        $hash = trim((string) @file_get_contents(WM_ROOT . '/setup.hash'));
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        $lf = sys_get_temp_dir() . '/wm-setup-' . md5($ip);
        $tries = (int) @file_get_contents($lf);
        if ($tries >= 10) throw new RuntimeException('Too many attempts.');
        if (!$hash || !hash_equals($hash, hash('sha256', trim((string) ($_POST['code'] ?? ''))))) {
            file_put_contents($lf, (string) ($tries + 1));
            throw new RuntimeException('Neteisingas paleidimo kodas.');
        }
        if (($_POST['driver'] ?? 'sqlite') === 'mysql') {
            $db = ['driver' => 'mysql', 'host' => trim($_POST['db_host'] ?? 'localhost') ?: 'localhost', 'port' => 3306,
                'name' => trim($_POST['db_name'] ?? ''), 'user' => trim($_POST['db_user'] ?? ''), 'pass' => (string) ($_POST['db_pass'] ?? '')];
            if (!$db['name'] || !$db['user']) throw new RuntimeException('Enter the database name and user.');
        } else {
            @mkdir(WM_STORAGE, 0700, true);
            // ankstesnis nepavykęs bandymas (konfigūracijos dar nėra) – pradedama iš naujo
            foreach (['', '-wal', '-shm', '-journal'] as $sfx) @unlink(WM_STORAGE . '/wm.sqlite' . $sfx);
            $db = ['driver' => 'sqlite', 'path' => WM_STORAGE . '/wm.sqlite'];
        }
        $name = trim($_POST['name'] ?? ''); $email = trim($_POST['email'] ?? ''); $pass = (string) ($_POST['password'] ?? '');
        if ($pass !== (string) ($_POST['password2'] ?? '')) throw new RuntimeException("Passwords don't match.");
        if ($pass !== '' && mb_strlen($pass) < 10) throw new RuntimeException('Password must be at least 10 characters.');
        if (!$name || !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Enter your name and email.');

        try { $pdo = Db::connect($db); } catch (Throwable $e) { throw new RuntimeException("Couldn't connect to the database: " . $e->getMessage()); }
        Db::set($pdo);
        Db::migrate();
        if (Db::one('SELECT id FROM users LIMIT 1')) throw new RuntimeException('The database already has users. Use an empty database.');
        $u = WM\Auth::createUser($name, $email, 'admin', $pass !== '' ? $pass : null, '#2F3BE8');
        $invite = $u['invite'] ? './#/kvietimas/' . $u['invite'] : null;

        $imported = null;
        if (!empty($_FILES['dbjson']['tmp_name']) && is_uploaded_file($_FILES['dbjson']['tmp_name'])) {
            $doc = json_decode((string) file_get_contents($_FILES['dbjson']['tmp_name']), true);
            if (!is_array($doc)) throw new RuntimeException('db.json not recognised.');
            $imported = WM\Importer::fromDoc($doc, (int) $u['id']);
        }

        @mkdir(WM_STORAGE, 0700, true);
        $scheme = (($_SERVER['HTTPS'] ?? '') && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https' : 'http';
        $cfg = ['db' => $db, 'app_key' => WM\Crypto::newKey(), 'base_url' => $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost'), 'created' => date('c')];
        $php = "<?php\n// Created by /setup " . date('Y-m-d H:i') . ". Do not commit.\nreturn " . var_export($cfg, true) . ";\n";
        if (file_put_contents(WM_STORAGE . '/config.php', $php, LOCK_EX) === false) throw new RuntimeException("Couldn't write storage/config.php. Check permissions.");
        @chmod(WM_STORAGE . '/config.php', 0600);
        @unlink(WM_ROOT . '/setup.hash');   // vienkartinis kodas nebegalioja
        $ok = $imported;
        $done = true;
    } catch (Throwable $e) {
        $err = $e->getMessage();
    }
}
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex"><title>Webio Outreach setup</title>
<style>
:root{--ink:#15161B;--ink2:#5d5f6b;--bg:#F1F0EC;--card:#fff;--line:#dcdad3;--acc:#2F3BE8;--bad:#b42318}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}
main{max-width:560px;margin:48px auto;padding:0 16px}h1{font-size:26px;margin:0 0 6px}p.lead{color:var(--ink2);margin:0 0 24px}
form,.card{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:22px}
fieldset{border:0;padding:0;margin:0 0 18px}legend{font-weight:650;margin-bottom:8px}
label{display:block;font-size:13px;color:var(--ink2);margin:10px 0 4px}input{width:100%;padding:10px 12px;border:1px solid var(--line);border-radius:9px;font:inherit;background:#fff}
input:focus{outline:2px solid var(--acc);outline-offset:1px}button{margin-top:8px;width:100%;padding:12px;border:0;border-radius:10px;background:var(--ink);color:#fff;font:inherit;font-weight:600;cursor:pointer}
.err{background:#fdecea;color:var(--bad);border-radius:10px;padding:10px 12px;margin-bottom:16px}.ok{color:#0B7A55;font-weight:600}
small{color:var(--ink2)}label.radio{display:flex;gap:8px;align-items:center;color:var(--ink);font-size:14px}label.radio input{width:auto}.btn{display:inline-block;padding:10px 16px;border-radius:10px;background:var(--ink);color:#fff;text-decoration:none;font-weight:600}a{color:var(--acc)}
</style></head><body><main>
<h1>Webio Outreach</h1>
<?php if ($done): ?>
  <div class="card">
    <?php if ($ok !== null || $_SERVER['REQUEST_METHOD'] === 'POST'): ?>
      <p class="ok">Done.</p>
      <?php if (!empty($invite)): ?><p>Account created. Now set a password:</p><p><a class="btn" href="<?= $h($invite) ?>">Set password →</a></p><?php endif; ?>
      <?php if (is_array($ok)): ?><p>Imported: <?= (int) $ok['companies'] ?> companies, <?= (int) $ok['campaigns'] ?> campaigns, <?= (int) $ok['events'] ?> events.</p><?php endif; ?>
    <?php else: ?>
      <p>Already configured.</p>
    <?php endif; ?>
    <p><a href="./">Log in →</a></p>
  </div>
<?php else: ?>
  <p class="lead">First run. Passwords you enter here are never shown or sent anywhere.</p>
  <?php if ($err): ?><div class="err" role="alert"><?= $h($err) ?></div><?php endif; ?>
  <form method="post" enctype="multipart/form-data" autocomplete="off">
    <fieldset><legend>Setup code</legend>
      <label for="code">The code printed by <code>php bin/setup-code.php</code></label><input id="code" name="code" required value="<?= $h($_POST['code'] ?? '') ?>">
    </fieldset>
    <fieldset><legend>Database</legend>
      <label class="radio"><input type="radio" name="driver" value="sqlite" <?= ($_POST['driver'] ?? 'sqlite') === 'sqlite' ? 'checked' : '' ?>> File on the server (SQLite): no password, fine for a small team</label>
      <label class="radio"><input type="radio" name="driver" value="mysql" <?= ($_POST['driver'] ?? '') === 'mysql' ? 'checked' : '' ?>> MySQL</label>
      <label for="db_name">MySQL database</label><input id="db_name" name="db_name" placeholder="outreach" value="<?= $h($_POST['db_name'] ?? '') ?>">
      <label for="db_user">MySQL user</label><input id="db_user" name="db_user" value="<?= $h($_POST['db_user'] ?? '') ?>">
      <label for="db_pass">MySQL password</label><input id="db_pass" name="db_pass" type="password" autocomplete="new-password">
      <label for="db_host">Host</label><input id="db_host" name="db_host" value="<?= $h($_POST['db_host'] ?? 'localhost') ?>">
    </fieldset>
    <fieldset><legend>Your account (admin)</legend>
      <label for="name">Name</label><input id="name" name="name" required value="<?= $h($_POST['name'] ?? '') ?>">
      <label for="email">Login email</label><input id="email" name="email" type="email" required value="<?= $h($_POST['email'] ?? '') ?>">
      <label for="password">Password (at least 10 characters; you can leave it empty and set it after setup)</label><input id="password" name="password" type="password" minlength="10" autocomplete="new-password">
      <label for="password2">Repeat password</label><input id="password2" name="password2" type="password" minlength="10" autocomplete="new-password">
    </fieldset>
    <fieldset><legend>Existing data</legend>
      <label for="dbjson">db.json (export from another install) <small>(optional)</small></label><input id="dbjson" name="dbjson" type="file" accept=".json,application/json">
    </fieldset>
    <button type="submit">Set up</button>
  </form>
<?php endif; ?>
</main></body></html>
