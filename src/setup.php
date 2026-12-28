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
        if ($tries >= 10) throw new RuntimeException('Per daug bandymų.');
        if (!$hash || !hash_equals($hash, hash('sha256', trim((string) ($_POST['code'] ?? ''))))) {
            file_put_contents($lf, (string) ($tries + 1));
            throw new RuntimeException('Neteisingas paleidimo kodas.');
        }
        if (($_POST['driver'] ?? 'sqlite') === 'mysql') {
            $db = ['driver' => 'mysql', 'host' => trim($_POST['db_host'] ?? 'localhost') ?: 'localhost', 'port' => 3306,
                'name' => trim($_POST['db_name'] ?? ''), 'user' => trim($_POST['db_user'] ?? ''), 'pass' => (string) ($_POST['db_pass'] ?? '')];
            if (!$db['name'] || !$db['user']) throw new RuntimeException('Įveskite duomenų bazės pavadinimą ir vartotoją.');
        } else {
            @mkdir(WM_STORAGE, 0700, true);
            // ankstesnis nepavykęs bandymas (konfigūracijos dar nėra) – pradedama iš naujo
            foreach (['', '-wal', '-shm', '-journal'] as $sfx) @unlink(WM_STORAGE . '/wm.sqlite' . $sfx);
            $db = ['driver' => 'sqlite', 'path' => WM_STORAGE . '/wm.sqlite'];
        }
        $name = trim($_POST['name'] ?? ''); $email = trim($_POST['email'] ?? ''); $pass = (string) ($_POST['password'] ?? '');
        if ($pass !== (string) ($_POST['password2'] ?? '')) throw new RuntimeException('Slaptažodžiai nesutampa.');
        if ($pass !== '' && mb_strlen($pass) < 10) throw new RuntimeException('Slaptažodis turi būti bent 10 simbolių.');
        if (!$name || !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('Įveskite vardą ir el. paštą.');

        try { $pdo = Db::connect($db); } catch (Throwable $e) { throw new RuntimeException('Nepavyko prisijungti prie duomenų bazės: ' . $e->getMessage()); }
        Db::set($pdo);
        Db::migrate();
        if (Db::one('SELECT id FROM users LIMIT 1')) throw new RuntimeException('Duomenų bazėje jau yra vartotojų – naudokite tuščią bazę.');
        $u = WM\Auth::createUser($name, $email, 'admin', $pass !== '' ? $pass : null, '#2F3BE8');
        $invite = $u['invite'] ? './#/kvietimas/' . $u['invite'] : null;

        $imported = null;
        if (!empty($_FILES['dbjson']['tmp_name']) && is_uploaded_file($_FILES['dbjson']['tmp_name'])) {
            $doc = json_decode((string) file_get_contents($_FILES['dbjson']['tmp_name']), true);
            if (!is_array($doc)) throw new RuntimeException('db.json neatpažintas.');
            $imported = WM\Importer::fromDoc($doc, (int) $u['id']);
        }

        @mkdir(WM_STORAGE, 0700, true);
        $scheme = (($_SERVER['HTTPS'] ?? '') && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https' : 'http';
        $cfg = ['db' => $db, 'app_key' => WM\Crypto::newKey(), 'base_url' => $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost'), 'created' => date('c')];
        $php = "<?php\n// Sukurta /setup " . date('Y-m-d H:i') . ". Nekelti į git.\nreturn " . var_export($cfg, true) . ";\n";
        if (file_put_contents(WM_STORAGE . '/config.php', $php, LOCK_EX) === false) throw new RuntimeException('Nepavyko įrašyti storage/config.php – patikrinkite teises.');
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
<html lang="lt"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex"><title>Webio Marketing – paleidimas</title>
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
<h1>Webio Marketing</h1>
<?php if ($done): ?>
  <div class="card">
    <?php if ($ok !== null || $_SERVER['REQUEST_METHOD'] === 'POST'): ?>
      <p class="ok">Paruošta.</p>
      <?php if (!empty($invite)): ?><p>Paskyra sukurta. Liko susikurti slaptažodį:</p><p><a class="btn" href="<?= $h($invite) ?>">Susikurti slaptažodį →</a></p><?php endif; ?>
      <?php if (is_array($ok)): ?><p>Importuota: <?= (int) $ok['companies'] ?> įmonių, <?= (int) $ok['campaigns'] ?> kampanijų, <?= (int) $ok['events'] ?> įvykių.</p><?php endif; ?>
    <?php else: ?>
      <p>Įrankis jau sukonfigūruotas.</p>
    <?php endif; ?>
    <p><a href="./">Prisijungti →</a></p>
  </div>
<?php else: ?>
  <p class="lead">Pirmas paleidimas. Slaptažodžius įveskite pati – jie niekur nerodomi ir nesiunčiami.</p>
  <?php if ($err): ?><div class="err" role="alert"><?= $h($err) ?></div><?php endif; ?>
  <form method="post" enctype="multipart/form-data" autocomplete="off">
    <fieldset><legend>Paleidimo kodas</legend>
      <label for="code">Kodas, kurį sugeneravo <code>php bin/setup-code.php</code></label><input id="code" name="code" required value="<?= $h($_POST['code'] ?? '') ?>">
    </fieldset>
    <fieldset><legend>Duomenų bazė</legend>
      <label class="radio"><input type="radio" name="driver" value="sqlite" <?= ($_POST['driver'] ?? 'sqlite') === 'sqlite' ? 'checked' : '' ?>> Failas serveryje (SQLite) – be slaptažodžio, pakanka komandai</label>
      <label class="radio"><input type="radio" name="driver" value="mysql" <?= ($_POST['driver'] ?? '') === 'mysql' ? 'checked' : '' ?>> MySQL (Hostinger → Duomenų bazės)</label>
      <label for="db_name">MySQL pavadinimas</label><input id="db_name" name="db_name" placeholder="u123456789_marketing" value="<?= $h($_POST['db_name'] ?? '') ?>">
      <label for="db_user">MySQL vartotojas</label><input id="db_user" name="db_user" value="<?= $h($_POST['db_user'] ?? '') ?>">
      <label for="db_pass">MySQL slaptažodis</label><input id="db_pass" name="db_pass" type="password" autocomplete="new-password">
      <label for="db_host">Serveris</label><input id="db_host" name="db_host" value="<?= $h($_POST['db_host'] ?? 'localhost') ?>">
    </fieldset>
    <fieldset><legend>Jūsų paskyra (administratorė)</legend>
      <label for="name">Vardas</label><input id="name" name="name" required value="<?= $h($_POST['name'] ?? '') ?>">
      <label for="email">El. paštas prisijungimui</label><input id="email" name="email" type="email" required value="<?= $h($_POST['email'] ?? '') ?>">
      <label for="password">Slaptažodis (bent 10 simbolių; galima palikti tuščią – susikursite po paleidimo)</label><input id="password" name="password" type="password" minlength="10" autocomplete="new-password">
      <label for="password2">Pakartokite</label><input id="password2" name="password2" type="password" minlength="10" autocomplete="new-password">
    </fieldset>
    <fieldset><legend>Esami duomenys</legend>
      <label for="dbjson">db.json (eksportas iš kito Webio Marketing) <small>(nebūtina)</small></label><input id="dbjson" name="dbjson" type="file" accept=".json,application/json">
    </fieldset>
    <button type="submit">Paleisti</button>
  </form>
<?php endif; ?>
</main></body></html>
