<?php
declare(strict_types=1);

/* php tests/run.php – testai su SQLite (be tinklo). */

putenv('WM_CONFIG_JSON=' . json_encode(['db' => ['driver' => 'sqlite', 'path' => ':memory:'], 'app_key' => base64_encode(str_repeat('k', 32))]));
require dirname(__DIR__) . '/src/bootstrap.php';

use WM\{Db, Store, Auth, ApiError, Rules, MailSync, Mime, Importer, Guard, Crypto};

$fail = 0; $n = 0;
function ok(bool $c, string $m): void { global $fail, $n; $n++; if (!$c) { $fail++; echo "  ✗ $m\n"; } else echo "  ✓ $m\n"; }
function throws(callable $f, int $status, string $m): void { try { $f(); ok(false, "$m (nemetė)"); } catch (ApiError $e) { ok($e->status === $status, "$m → {$e->status} {$e->getMessage()}"); } }

Db::set(Db::connect(['driver' => 'sqlite', 'path' => ':memory:']));
Db::migrate();
ok(Store::rev() === 0, 'migracija, rev 0');

$a = Auth::createUser('Admin', 'admin@example.com', 'admin', 'slaptazodis-1');
$b = Auth::createUser('Narė', 'drauge@example.com', 'member');
ok(is_string($b['invite']) && strlen($b['invite']) === 48, 'kvietimo raktas');
$A = ['id' => $a['id'], 'label' => 'u' . $a['id'], 'role' => 'admin'];
$B = ['id' => $b['id'], 'label' => 'u' . $b['id'], 'role' => 'member'];

// importas
$src = getenv('WM_TEST_DB') ?: '';
if (is_file($src)) {
    $doc = json_decode(file_get_contents($src), true);
    $cnt = Importer::fromDoc($doc, $a['id']);
    ok($cnt['companies'] === count($doc['companies']), "importuota {$cnt['companies']} įmonių, {$cnt['events']} įvykių");
    $l = Store::load();
    ok(count($l['companies']) === count($doc['companies']) && $l['companies'][0]['id'] === $doc['companies'][0]['id'], 'eiliškumas išliko');
    ok($l['companies'][0]['owner'] === $a['id'], 'savininkė – administratorė');
}

// nauja kampanija ir įmonė (narė B)
Store::apply([['op' => 'add', 'coll' => 'campaigns', 'value' => ['id' => 'b-kirp', 'name' => 'Kirpyklos Nr. 1', 'subject' => 'Svetainės dizainas kirpykloms', 'status' => 'juodrastis']]], $B);
ok(Store::get('campaigns', 'b-kirp')['owner'] === $b['id'], 'kampanija priskirta narei B');
Store::apply([['op' => 'add', 'coll' => 'companies', 'value' => ['id' => 'kirp-lt', 'name' => 'Kirpykla', 'domain' => 'kirp.lt', 'email' => 'Info@Kirp.lt', 'status' => 'juodrastis', 'campaigns' => ['b-kirp']]]], $B);
$c = Store::get('companies', 'kirp-lt');
ok($c['owner'] === $b['id'] && $c['email'] === 'info@kirp.lt', 'įmonė: savininkė B, el. paštas mažosiomis');

// dublikatai
throws(fn() => Store::apply([['op' => 'add', 'coll' => 'companies', 'value' => ['id' => 'kirp-2', 'name' => 'Kirpykla 2', 'domain' => 'kirp.lt', 'email' => 'kita@kirp.lt', 'status' => 'juodrastis', 'campaigns' => []]]], $A), 409, 'tas pats domenas – dublikatas');
throws(fn() => Store::apply([['op' => 'add', 'coll' => 'companies', 'value' => ['id' => 'kirp-3', 'name' => 'X', 'domain' => '', 'email' => 'INFO@kirp.lt', 'status' => 'juodrastis', 'campaigns' => []]]], $A), 409, 'tas pats el. paštas – dublikatas');
Store::apply([['op' => 'add', 'coll' => 'companies', 'value' => ['id' => 'g1', 'name' => 'Gmail 1', 'email' => 'a@gmail.com', 'domain' => 'gmail.com', 'status' => 'juodrastis', 'campaigns' => []]]], $A);
Store::apply([['op' => 'add', 'coll' => 'companies', 'value' => ['id' => 'g2', 'name' => 'Gmail 2', 'email' => 'b@gmail.com', 'domain' => 'gmail.com', 'status' => 'juodrastis', 'campaigns' => []]]], $A);
ok((bool) Store::get('companies', 'g2'), 'viešo pašto domenas nelaikomas dublikatu');

// užimtumas: A bando įtraukti B aktyvią įmonę į savo kampaniją
Store::apply([['op' => 'add', 'coll' => 'campaigns', 'value' => ['id' => 'a-k', 'name' => 'A kampanija', 'status' => 'juodrastis']]], $A);
throws(fn() => Store::apply([['op' => 'patch', 'coll' => 'companies', 'id' => 'kirp-lt', 'set' => ['campaigns' => ['b-kirp', 'a-k']]]], $A), 409, 'kitos narės aktyvi įmonė neperimama');
Store::apply([['op' => 'patch', 'coll' => 'companies', 'id' => 'kirp-lt', 'set' => ['campaigns' => ['b-kirp', 'a-k']], 'force' => true]], $A);
ok(Store::get('companies', 'kirp-lt')['owner'] === $a['id'], 'administratorė gali perimti su force – savininkė pasikeičia');
throws(fn() => Store::apply([['op' => 'remove', 'coll' => 'companies', 'id' => 'kirp-lt']], $B), 403, 'narė negali šalinti kitos įmonės');

// „Nesiųsti“
$c = Store::get('companies', 'kirp-lt');
Store::apply(Rules::eventOps($c, 'atsisake', '„Ne“', '2026-10-23', null, null, 'u1'), $A);
$c = Store::get('companies', 'kirp-lt');
ok($c['status'] === 'nesiusti' && Guard::blocked('', 'kirp.lt'), 'atsisakė → Nesiųsti + domenas užblokuotas');
throws(fn() => Store::apply([['op' => 'add', 'coll' => 'companies', 'value' => ['id' => 'kirp-9', 'name' => 'K', 'domain' => 'kirp.lt', 'email' => 'x@kirp.lt', 'status' => 'juodrastis', 'campaigns' => []]]], $A), 409, 'užblokuoto domeno nebegalima pridėti');
throws(fn() => Store::apply([['op' => 'patch', 'coll' => 'companies', 'id' => 'kirp-lt', 'set' => ['campaigns' => ['b-kirp', 'a-k', 'b-kirp2']]]], $B), 409, 'atsisakiusios į kampaniją neįtraukiama');

// oplog
ok((int) Db::one('SELECT COUNT(*) n FROM oplog')['n'] >= 6, 'auditas rašomas');

// šifravimas
$e = Crypto::encrypt('labas');
ok(Crypto::decrypt($e) === 'labas' && $e !== 'labas', 'slaptažodžio šifravimas');

// MIME
$raw = "From: =?UTF-8?Q?Jon=C4=97?= <jone@salonas.lt>\r\nSubject: =?UTF-8?B?UmU6IFN2ZXRhaW7El3MgZGl6YWluYXM=?=\r\nContent-Type: multipart/alternative; boundary=\"xx\"\r\n";
$body = "--xx\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\nNe, a=C4=8Di=C5=AB.\r\n\r\nOn Mon, Jonas wrote:\r\n> Sveiki\r\n--xx\r\nContent-Type: text/html\r\n\r\n<p>Ne</p>\r\n--xx--\r\n";
$h = Mime::headers($raw);
ok(Mime::decodeHeader($h['subject']) === 'Re: Svetainės dizainas', 'antraštės dekodavimas');
ok(Mime::name($h['from']) === 'Jonė', 'siuntėjo vardas');
$t = Mime::text($h, $body);
ok(Mime::fresh($t) === 'Ne, ačiū.', 'tekstas be citatos: „' . Mime::fresh($t) . '“');
ok(Mime::fresh("NeIšsiųsta iš mano Galaxy -------- Originali žinutė --------Nuo: Jonas") === 'Ne', 'telefono parašas be eilutės nukerpamas');
ok(MailSync::isNo('Ne, ačiū.') && MailSync::isNo('NE') && MailSync::isNo('Mūsų nedomina, ačiū') && !MailSync::isNo('Ne visai supratau, kiek kainuotų?') && !MailSync::isNo('Labai įdomu, paskambinkite'), '„ne“ atpažinimas');
ok(MailSync::normSubject('RE: Fwd: Svetainės dizainas  kirpykloms') === 'svetainės dizainas kirpykloms', 'temos normalizavimas');

// pašto sinchronizavimas (be tinklo – per handle)
Db::run('INSERT INTO mailboxes (user_id, label, address, imap_host, imap_user, created_at) VALUES (?,?,?,?,?,?)', [$b['id'], 'Narės', 'member@example.com', 'imap.hostinger.com', 'member@example.com', Db::now()]);
$mb = Db::one('SELECT * FROM mailboxes WHERE id = 1');
Store::apply([['op' => 'add', 'coll' => 'campaigns', 'value' => ['id' => 'b-salon', 'name' => 'Salonai', 'subject' => 'Svetainės dizainas grožio salonams', 'status' => 'juodrastis']]], $B);
Store::apply([
    ['op' => 'add', 'coll' => 'companies', 'value' => ['id' => 's1', 'name' => 'Salonas 1', 'domain' => 'salonas1.lt', 'email' => 'info@salonas1.lt', 'status' => 'juodrastis', 'campaigns' => ['b-salon']]],
    ['op' => 'add', 'coll' => 'companies', 'value' => ['id' => 's2', 'name' => 'Salonas 2', 'domain' => 'salonas2.lt', 'email' => 'labas@salonas2.lt', 'status' => 'juodrastis', 'campaigns' => ['b-salon']]],
    ['op' => 'add', 'coll' => 'companies', 'value' => ['id' => 's3', 'name' => 'Salonas 3', 'domain' => 'salonas3.lt', 'email' => 'info@salonas3.lt', 'status' => 'juodrastis', 'campaigns' => ['b-salon']]],
], $B);
$sync = new MailSync();
$rf = new ReflectionClass($sync);
$rf->getProperty('own')->setValue($sync, ['member@example.com']);
$handle = $rf->getMethod('handle');
$msg = fn($uid, $hdr, $txt = "Sveiki\r\n") => ['uid' => $uid, 'internaldate' => null, 'header' => $hdr, 'text' => $txt];
$r = $handle->invoke($sync, $mb, 'sent', $msg(1, "Message-ID: <m1@example>\r\nDate: Thu, 22 Oct 2026 09:15:00 +0300\r\nFrom: Narė <member@example.com>\r\nTo: member@example.com\r\nBcc: info@salonas1.lt, labas@salonas2.lt, info@salonas3.lt, nezinomas@kitas.lt\r\nSubject: Svetainės dizainas grožio salonams\r\n"));
ok($r['events'] >= 3 && Store::get('companies', 's1')['status'] === 'issiusta', "išsiųstas laiškas → 3 įmonės „Laukia atsakymo“ ({$r['events']} įvykiai)");
$k = Store::get('campaigns', 'b-salon');
ok($k['status'] === 'issiusta' && $k['followup'] === '2026-10-29' && $k['date'] === '2026-10-22', 'kampanija: išsiųsta, priminimas +7 d.');
$r = $handle->invoke($sync, $mb, 'sent', $msg(1, "Message-ID: <m1@example>\r\nDate: Thu, 22 Oct 2026 09:15:00 +0300\r\nBcc: info@salonas1.lt\r\nSubject: Svetainės dizainas grožio salonams\r\n"));
ok(!$r['stored'], 'tas pats laiškas antrą kartą neįrašomas');
$handle->invoke($sync, $mb, 'inbox', $msg(2, "Message-ID: <r1@x>\r\nDate: Thu, 22 Oct 2026 12:00:00 +0300\r\nFrom: Salonas <info@salonas1.lt>\r\nSubject: Re: Svetainės dizainas grožio salonams\r\n", "NE\r\n\r\n2026-10-22, Narė rašė:\r\n> Sveiki"));
ok(Store::get('companies', 's1')['status'] === 'nesiusti' && Guard::blocked('info@salonas1.lt', 'salonas1.lt'), 'atsakymas „NE“ → Nesiųsti');
$handle->invoke($sync, $mb, 'inbox', $msg(3, "Message-ID: <r2@x>\r\nDate: Thu, 22 Oct 2026 13:00:00 +0300\r\nFrom: <vadove@salonas2.lt>\r\nSubject: Re: Svetainės dizainas grožio salonams\r\n", "Laba diena, kiek kainuotų su mūsų logotipu?\r\n"));
$c2 = Store::get('companies', 's2');
ok($c2['status'] === 'atsake' && $c2['next_date'] === '2026-10-22', 'atsakymas iš to paties domeno → Atsakė, atsakyti šiandien');
$handle->invoke($sync, $mb, 'inbox', $msg(4, "Message-ID: <b1@x>\r\nDate: Thu, 22 Oct 2026 09:20:00 +0300\r\nFrom: Mail Delivery System <MAILER-DAEMON@mx.hostinger.com>\r\nSubject: Undelivered Mail Returned to Sender\r\n", "This is the mail system.\r\n<info@salonas3.lt>: host mx said: 550 5.1.1 User unknown\r\n"));
ok(Store::get('companies', 's3')['status'] === 'nepristatyta', 'grįžęs laiškas → Nepristatyta');
$handle->invoke($sync, $mb, 'inbox', $msg(8, "Message-ID: <r8@x>\r\nDate: Fri, 23 Oct 2026 12:00:00 +0300\r\nFrom: <info@salonas1.lt>\r\nSubject: Re: kas naujo\r\n", "Gal visgi pasikalbam?"));
ok(Store::get('companies', 's1')['status'] === 'nesiusti', 'atsisakiusios įmonės naujas laiškas būsenos nekeičia');
$before = Store::get('companies', 's2')['status'];
$r = $handle->invoke($sync, $mb, 'inbox', $msg(7, "Message-ID: <x7@y>\r\nIn-Reply-To: <m1@example>\r\nDate: Thu, 22 Oct 2026 14:00:00 +0300\r\nFrom: <info@visai-kita.lt>\r\nSubject: Re: Svetainės dizainas grožio salonams\r\n", "Ačiū, neaktualu"));
ok($r['stored'] && $r['events'] === 0 && Store::get('companies', 's2')['status'] === $before && !Guard::blocked('', 'salonas2.lt'), 'nežinomo siuntėjo atsakymas į BCC laišką – netaikomas visiems gavėjams');
$r = $handle->invoke($sync, $mb, 'inbox', $msg(5, "Message-ID: <p1@x>\r\nFrom: Draugas <draugas@gmail.com>\r\nSubject: Penktadienį?\r\n", "Ar einam?"));
ok(!$r['stored'], 'asmeninis laiškas neįrašomas');
$handle->invoke($sync, $mb, 'sent', $msg(6, "Message-ID: <m2@example>\r\nDate: Fri, 23 Oct 2026 10:00:00 +0300\r\nTo: vadove@salonas2.lt\r\nSubject: Re: Svetainės dizainas grožio salonams\r\n"));
$evs = array_filter(Store::load()['events'], fn($e) => $e['company'] === 's2');
ok(in_array('atsakyta', array_column($evs, 'type'), true), 'mūsų atsakymas įmonei → „Atsakėme“');
ok((int) Db::one("SELECT COUNT(*) n FROM messages")['n'] === 7, 'saugomi tik su įmonėmis susiję laiškai (7)');

echo "\n" . ($fail ? "NEPAVYKO $fail iš $n" : "Visi $n testai praėjo") . "\n";
exit($fail ? 1 : 0);
