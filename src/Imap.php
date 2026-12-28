<?php
declare(strict_types=1);

namespace WM;

/* Minimalus IMAP klientas (be PHP imap plėtinio): LOGIN, LIST, SELECT, UID SEARCH, UID FETCH. */
final class Imap
{
    /** @var resource|null */
    private $s = null;
    private int $tag = 0;

    public function __construct(private string $host, private int $port = 993, private int $timeout = 20) {}

    /** Tik viešas pašto serveris per IMAPS (993): neleidžia jungtis prie vidinių adresų (SSRF). */
    public static function assertPublicHost(string $host, int $port = 993): string
    {
        if ($port !== 993) throw new \RuntimeException('Leidžiamas tik IMAPS prievadas 993');
        if (!preg_match('/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i', $host)) throw new \RuntimeException('Neteisingas IMAP serverio pavadinimas');
        $ips = @gethostbynamel($host) ?: [];
        if (!$ips) throw new \RuntimeException("IMAP serveris $host nerastas");
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) throw new \RuntimeException('IMAP serveris turi būti viešas adresas');
        }
        return $ips[0];
    }

    public function connect(): void
    {
        // jungiamasi prie patikrinto IP (ne vėl ieškant DNS), sertifikatas tikrinamas pagal serverio vardą
        $ip = self::assertPublicHost($this->host, $this->port);
        $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $this->host, 'SNI_enabled' => true]]);
        $s = @stream_socket_client("ssl://{$ip}:{$this->port}", $no, $err, $this->timeout, STREAM_CLIENT_CONNECT, $ctx);
        if (!$s) throw new \RuntimeException("Nepavyko prisijungti prie {$this->host}: $err");
        stream_set_timeout($s, $this->timeout);
        $this->s = $s;
        $greet = $this->line();
        if (!str_starts_with($greet, '* OK')) throw new \RuntimeException('IMAP serveris neatsakė: ' . trim($greet));
    }

    public static function quote(string $v): string { return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $v) . '"'; }

    public function login(string $user, string $pass): void
    {
        if (preg_match('/[^\x20-\x7e]/', $pass) || preg_match('/[^\x20-\x7e]/', $user)) {
            $r = $this->cmd('LOGIN {' . strlen($user) . "}\r\n" . $user . ' {' . strlen($pass) . "}\r\n" . $pass, true);
        } else {
            $r = $this->cmd('LOGIN ' . self::quote($user) . ' ' . self::quote($pass));
        }
        if ($r['status'] !== 'OK') throw new \RuntimeException('Neteisingas prisijungimas prie pašto (' . trim($r['text']) . ')');
    }

    private function line(): string
    {
        $l = fgets($this->s);
        if ($l === false) {
            $m = stream_get_meta_data($this->s);
            throw new \RuntimeException($m['timed_out'] ? 'IMAP: baigėsi laukimo laikas' : 'IMAP: ryšys nutrūko');
        }
        return $l;
    }

    private function read(int $n): string
    {
        $buf = '';
        while (strlen($buf) < $n) {
            $c = fread($this->s, min(65536, $n - strlen($buf)));
            if ($c === false || $c === '') { $m = stream_get_meta_data($this->s); if ($m['timed_out'] || feof($this->s)) throw new \RuntimeException('IMAP: nepilnas atsakymas'); }
            $buf .= $c;
        }
        return $buf;
    }

    /**
     * Vykdo komandą. Grąžina ['status','text','lines'=>[...], 'items'=>[ [ 'line' => tekstas be literalų, 'lits' => [[raktas, turinys], ...] ], ... ]]
     * Literalai ({n}) perskaitomi ir pridedami prie eilutės su prieš juos buvusiu raktu (pvz. BODY[HEADER]).
     */
    public function cmd(string $c, bool $continuation = false): array
    {
        $t = 'W' . (++$this->tag);
        if ($continuation) {
            $parts = preg_split('/(\{\d+\}\r\n)/', $c, -1, PREG_SPLIT_DELIM_CAPTURE);
            $first = true; $out = '';
            foreach ($parts as $p) {
                if (preg_match('/^\{\d+\}\r\n$/', $p)) {
                    fwrite($this->s, ($first ? "$t " : '') . $out . $p); $first = false; $out = '';
                    $l = $this->line();
                    if ($l[0] !== '+') return ['status' => 'NO', 'text' => $l, 'items' => []];
                } else $out .= $p;
            }
            fwrite($this->s, $out . "\r\n");
        } else {
            fwrite($this->s, "$t $c\r\n");
        }
        $items = [];
        $cur = null;
        while (true) {
            $l = $this->line();
            if ($cur === null) {
                if (str_starts_with($l, "$t ")) {
                    $rest = substr($l, strlen($t) + 1);
                    $st = strtok($rest, ' ');
                    return ['status' => trim((string) $st), 'text' => $rest, 'items' => $items];
                }
                $cur = ['line' => '', 'lits' => []];
            }
            if (preg_match('/\{(\d+)\}\r\n$/', $l, $m)) {
                $before = substr($l, 0, -strlen($m[0]));
                $key = '';
                if (preg_match('/([A-Z0-9.\[\]<>()" -]+?)\s*$/i', $before, $km)) {
                    $key = preg_match('/(BODY\[[^\]]*\](?:<\d+>)?|RFC822(?:\.HEADER|\.TEXT)?)\s*$/i', $before, $bm) ? strtoupper($bm[1]) : trim($km[1]);
                }
                $cur['line'] .= $before . '{LIT}';
                $cur['lits'][] = [$key, $this->read((int) $m[1])];
                continue;
            }
            $cur['line'] .= $l;
            $items[] = $cur;
            $cur = null;
        }
    }

    /** Aplankai su SPECIAL-USE žymomis: [['name' => 'INBOX', 'flags' => '\\HasNoChildren', 'label' => 'INBOX'], ...] */
    public function folders(): array
    {
        $r = $this->cmd('LIST "" "*"');
        $out = [];
        foreach ($r['items'] as $it) {
            $l = trim($it['line']);
            if (!preg_match('/^\* LIST \(([^)]*)\) (NIL|"(?:[^"\\\\]|\\\\.)*") (.+)$/i', $l, $m)) continue;
            $name = $m[3];
            if ($name === '{LIT}' && $it['lits']) $name = $it['lits'][0][1];
            elseif ($name[0] === '"') $name = stripcslashes(substr($name, 1, -1));
            $out[] = ['name' => $name, 'flags' => $m[1], 'label' => self::decodeName($name)];
        }
        return $out;
    }

    public static function decodeName(string $n): string
    {
        if (!str_contains($n, '&')) return $n;
        $d = @mb_convert_encoding($n, 'UTF-8', 'UTF7-IMAP');
        return $d ?: $n;
    }

    public function findSent(): ?string
    {
        $fs = $this->folders();
        foreach ($fs as $f) if (stripos($f['flags'], '\\Sent') !== false) return $f['name'];
        foreach ($fs as $f) if (preg_match('/(^|\/|\.)(sent|išsiųst|issiust|sent mail|sent items|sent messages)/iu', $f['label'])) return $f['name'];
        return null;
    }

    /** @return array{exists:int, uidvalidity:int, uidnext:int} */
    public function select(string $folder): array
    {
        $r = $this->cmd('EXAMINE ' . self::quote($folder));
        if ($r['status'] !== 'OK') throw new \RuntimeException("Nepavyko atidaryti aplanko $folder");
        $info = ['exists' => 0, 'uidvalidity' => 0, 'uidnext' => 0];
        foreach ($r['items'] as $it) {
            if (preg_match('/^\* (\d+) EXISTS/i', $it['line'], $m)) $info['exists'] = (int) $m[1];
            if (preg_match('/UIDVALIDITY (\d+)/i', $it['line'], $m)) $info['uidvalidity'] = (int) $m[1];
            if (preg_match('/UIDNEXT (\d+)/i', $it['line'], $m)) $info['uidnext'] = (int) $m[1];
        }
        return $info;
    }

    /** @return int[] */
    public function uidSearch(string $criteria): array
    {
        $r = $this->cmd('UID SEARCH ' . $criteria);
        $uids = [];
        foreach ($r['items'] as $it) if (preg_match('/^\* SEARCH ?(.*)$/i', trim($it['line']), $m)) foreach (preg_split('/\s+/', trim($m[1])) as $u) if ($u !== '') $uids[] = (int) $u;
        sort($uids);
        return $uids;
    }

    /** Vieno laiško antraštės ir teksto pradžia. */
    public function fetch(int $uid, int $maxText = 60000): ?array
    {
        $r = $this->cmd("UID FETCH $uid (UID INTERNALDATE BODY.PEEK[HEADER] BODY.PEEK[TEXT]<0.$maxText>)");
        foreach ($r['items'] as $it) {
            if (!preg_match('/^\* \d+ FETCH/i', $it['line'])) continue;
            $header = ''; $text = '';
            foreach ($it['lits'] as [$k, $v]) {
                if (str_contains($k, 'HEADER')) $header = $v; elseif (str_contains($k, 'TEXT')) $text = $v;
                elseif ($header === '') $header = $v; else $text = $v;
            }
            $date = preg_match('/INTERNALDATE "([^"]+)"/i', $it['line'], $m) ? $m[1] : null;
            return ['uid' => $uid, 'internaldate' => $date, 'header' => $header, 'text' => $text];
        }
        return null;
    }

    public function logout(): void
    {
        if ($this->s) { try { $this->cmd('LOGOUT'); } catch (\Throwable) {} fclose($this->s); $this->s = null; }
    }
}
