<?php
// Odczyt tekstu z PDF bez zewnętrznych narzędzi: strumienie Flate, mapy ToUnicode, pozycje napisów.
// Wystarcza do faktur z typowych programów (iFirma, wFirma, Fakturownia, inFakt, dompdf, Word, Chrome).
declare(strict_types=1);

final class PdfText {
    private string $d;
    /** @var array<int,array{0:int,1:string}> */
    private array $objs = [];
    private ?array $enc = null; // klucz i algorytm, gdy PDF ma zabezpieczenia z pustym hasłem otwarcia

    public function __construct(string $data) { $this->d = $data; $this->index(); $this->initCrypt(); if ($this->enc) $this->indexObjStm(); }

    /** Zwraca listę stron; strona to lista napisów [x, y, tekst, rozmiar]. */
    public function pages(): array {
        $out = [];
        foreach ($this->pageObjs() as $pid) {
            $page = $this->obj($pid); if ($page === null) continue;
            $fonts = $this->fontsOf($page, $pid);
            $content = '';
            foreach ($this->refsOf($this->dictVal($page, 'Contents')) as $cid) $content .= $this->stream($cid) . "\n";
            $out[] = $this->run($content, $fonts, 0);
            if (count($out) >= 6) break;
        }
        return $out;
    }

    /** Tekst w liniach (od góry strony), napisy w linii od lewej. */
    public static function lines(array $items, float $tol = 2.5): array {
        usort($items, fn($a, $b) => $b[1] <=> $a[1] ?: $a[0] <=> $b[0]);
        $lines = []; $cur = []; $y = null;
        foreach ($items as $it) {
            if ($y !== null && abs($it[1] - $y) > $tol) { $lines[] = $cur; $cur = []; }
            if (!$cur) $y = $it[1];
            $cur[] = $it;
        }
        if ($cur) $lines[] = $cur;
        foreach ($lines as &$l) usort($l, fn($a, $b) => $a[0] <=> $b[0]);
        return $lines;
    }

    // ---------- obiekty ----------
    private function index(): void {
        if (preg_match_all('/(?<![0-9])(\d+)\s+(\d+)\s+obj\b/', $this->d, $m, PREG_OFFSET_CAPTURE)) {
            foreach ($m[1] as $i => $n) $this->objs[(int)$n[0]] = [$m[0][$i][1] + strlen($m[0][$i][0]), ''];
        }
        $this->indexObjStm();
    }
    private function indexObjStm(): void {
        // obiekty w strumieniach obiektów (ObjStm, PDF 1.5+)
        if (preg_match_all('/\/Type\s*\/ObjStm/', $this->d, $mm, PREG_OFFSET_CAPTURE)) {
            foreach (array_keys($this->objs) as $n) {
                $raw = $this->rawObj($n); if (!str_contains($raw, '/ObjStm')) continue;
                $st = $this->stream($n); if ($st === '') continue;
                $cnt = (int)$this->num($raw, 'N'); $first = (int)$this->num($raw, 'First');
                $hdr = preg_split('/\s+/', trim(substr($st, 0, $first))) ?: [];
                for ($i = 0; $i + 1 < count($hdr) && $i / 2 < $cnt; $i += 2) {
                    $on = (int)$hdr[$i]; $off = $first + (int)$hdr[$i + 1];
                    $next = $i + 3 < count($hdr) ? $first + (int)$hdr[$i + 3] : strlen($st);
                    if (!isset($this->objs[$on]) || ($this->objs[$on][0] < 0 && $this->enc)) $this->objs[$on] = [-1, substr($st, $off, $next - $off)];
                }
            }
        }
    }
    private function rawObj(int $n): string {
        if (!isset($this->objs[$n])) return '';
        [$off, $inl] = $this->objs[$n]; if ($off < 0) return $inl;
        $end = strpos($this->d, 'endobj', $off); return substr($this->d, $off, ($end === false ? strlen($this->d) : $end) - $off);
    }
    private function obj(int $n): ?string { $r = $this->rawObj($n); if ($r === '') return null; $p = strpos($r, 'stream'); return $p === false ? $r : substr($r, 0, $p); }
    private function num(string $dict, string $key): ?float { return preg_match('#/' . $key . '\s+(-?[\d.]+)(?!\s+\d+\s+R)#', $dict, $m) ? (float)$m[1] : null; }
    private function dictVal(string $dict, string $key): string {
        if (!preg_match('#/' . $key . '\b\s*#', $dict, $m, PREG_OFFSET_CAPTURE)) return '';
        $s = substr($dict, $m[0][1] + strlen($m[0][0]));
        if (preg_match('#^(\d+\s+\d+\s+R)#', $s, $r)) return $r[1];
        if ($s !== '' && ($s[0] === '[' || str_starts_with($s, '<<'))) return $this->balanced($s);
        return preg_match('#^(/[^\s/<>\[\]()]+|[^\s/<>\[\]]+)#', $s, $r) ? $r[1] : '';
    }
    private function balanced(string $s): string {
        $open = $s[0] === '[' ? '[' : '<<'; $close = $open === '[' ? ']' : '>>'; $depth = 0; $i = 0; $n = strlen($s);
        while ($i < $n) {
            if (substr($s, $i, strlen($open)) === $open) { $depth++; $i += strlen($open); continue; }
            if (substr($s, $i, strlen($close)) === $close) { $depth--; $i += strlen($close); if ($depth === 0) return substr($s, 0, $i); continue; }
            if ($s[$i] === '(') { $i = $this->skipString($s, $i); continue; }
            $i++;
        }
        return $s;
    }
    private function skipString(string $s, int $i): int { $d = 0; $n = strlen($s); for (; $i < $n; $i++) { $c = $s[$i]; if ($c === '\\') { $i++; continue; } if ($c === '(') $d++; elseif ($c === ')') { $d--; if ($d === 0) return $i + 1; } } return $n; }
    private function refsOf(string $v): array { preg_match_all('/(\d+)\s+\d+\s+R/', $v, $m); return array_map('intval', $m[1]); }
    private function resolve(string $v): string { $r = $this->refsOf($v); return ($v !== '' && preg_match('/^\d+\s+\d+\s+R$/', trim($v)) && $r) ? (string)$this->obj($r[0]) : $v; }
    private function stream(int $n): string {
        $raw = $this->rawObj($n); $p = strpos($raw, 'stream'); if ($p === false) return '';
        $dict = substr($raw, 0, $p); $s = substr($raw, $p + 6); $s = ltrim(substr($s, 0, 2), "\r") === "\n" . substr($s, 1, 1) ? substr($s, str_starts_with($s, "\r\n") ? 2 : 1) : ltrim($s, "\r\n");
        $len = $this->num($dict, 'Length');
        if (preg_match('#/Length\s+(\d+)\s+\d+\s+R#', $dict, $lm)) { $lo = $this->obj((int)$lm[1]); $len = $lo !== null && preg_match('/(\d+)/', $lo, $x) ? (float)$x[1] : null; }
        $e = strrpos($s, 'endstream'); $body = $len !== null && $len > 0 && $len <= strlen($s) ? substr($s, 0, (int)$len) : substr($s, 0, $e === false ? strlen($s) : $e);
        if ($this->enc && !preg_match('#/Type\s*/XRef#', $dict) && $n !== $this->enc['obj']) $body = $this->decrypt($body, $n);
        if (str_contains($dict, 'FlateDecode')) { $z = @gzuncompress($body); if ($z === false) $z = @gzinflate(substr($body, 2)); if ($z === false) $z = @zlib_decode($body); $body = $z === false ? '' : $z; }
        elseif (preg_match('#/Filter\s*/(DCT|JPX|CCITT|JBIG2)#', $dict)) $body = '';
        return $body;
    }


    // ---------- zabezpieczenia PDF (hasło właściciela, puste hasło otwarcia) ----------
    private static function pdfStr(string $dict, string $key): string {
        if (!preg_match('#/' . $key . '\s*(\(|<)#', $dict, $m, PREG_OFFSET_CAPTURE)) return '';
        $i = $m[1][1];
        if ($dict[$i] === '<') { $e = strpos($dict, '>', $i); return (string)hex2bin(preg_replace('/[^0-9a-fA-F]/', '', substr($dict, $i + 1, $e - $i - 1)) ?? ''); }
        $o = ''; $d = 0; $n = strlen($dict);
        for (; $i < $n; $i++) {
            $c = $dict[$i];
            if ($c === '\\') { $nx = $dict[++$i] ?? ''; $t = ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\f", '(' => '(', ')' => ')', '\\' => '\\'];
                if (isset($t[$nx])) $o .= $t[$nx]; elseif (ctype_digit($nx)) { $oc = $nx; while (strlen($oc) < 3 && ctype_digit($dict[$i + 1] ?? 'x')) $oc .= $dict[++$i]; $o .= chr(octdec($oc) & 255); } elseif ($nx === "\r") { if (($dict[$i + 1] ?? '') === "\n") $i++; } elseif ($nx !== "\n") $o .= $nx; continue; }
            if ($c === '(') { if ($d++ > 0) $o .= $c; continue; }
            if ($c === ')') { if (--$d === 0) break; $o .= $c; continue; }
            $o .= $c;
        }
        return $o;
    }
    private function initCrypt(): void {
        if (!preg_match_all('#/Encrypt\s+(\d+)\s+(\d+)\s+R#', $this->d, $m)) return;
        $en = (int)end($m[1]); $ed = (string)$this->obj($en); if (!str_contains($ed, '/Standard')) return;
        $R = (int)($this->num($ed, 'R') ?? 0); $V = (int)($this->num($ed, 'V') ?? 0); $len = (int)($this->num($ed, 'Length') ?? 40);
        $O = self::pdfStr($ed, 'O'); $U = self::pdfStr($ed, 'U'); $P = (int)($this->num($ed, 'P') ?? 0);
        $aes = str_contains($ed, 'AESV2') ? 128 : (str_contains($ed, 'AESV3') ? 256 : 0);
        if ($R >= 5) {
            $ue = self::pdfStr($ed, 'UE'); if (strlen($U) < 48 || strlen($ue) < 32) return;
            $ik = $R === 5 ? hash('sha256', substr($U, 40, 8), true) : self::hash2b('', substr($U, 40, 8), '');
            $fk = openssl_decrypt(substr($ue, 0, 32), 'aes-256-cbc', $ik, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, str_repeat("\0", 16));
            if ($fk === false) return;
            $this->enc = ['obj' => $en, 'key' => $fk, 'aes' => 256]; return;
        }
        $id = preg_match('#/ID\s*\[\s*<([0-9a-fA-F]+)>#', $this->d, $im) ? (string)hex2bin($im[1]) : (preg_match('#/ID\s*\[\s*\(#', $this->d) ? self::pdfStr(substr($this->d, (int)strpos($this->d, '/ID')), 'ID\s*\[\s*') : '');
        $pad = "\x28\xBF\x4E\x5E\x4E\x75\x8A\x41\x64\x00\x4E\x56\xFF\xFA\x01\x08\x2E\x2E\x00\xB6\xD0\x68\x3E\x80\x2F\x0C\xA9\xFE\x64\x53\x69\x7A";
        $n = $R === 2 ? 5 : intdiv(max(40, $len), 8);
        $h = md5($pad . $O . pack('V', $P) . $id . ($R >= 4 && preg_match('#/EncryptMetadata\s+false#', $ed) ? "\xFF\xFF\xFF\xFF" : ''), true);
        if ($R >= 3) for ($i = 0; $i < 50; $i++) $h = md5(substr($h, 0, $n), true);
        $this->enc = ['obj' => $en, 'key' => substr($h, 0, $n), 'aes' => $aes];
    }
    private static function hash2b(string $pwd, string $salt, string $udata): string {
        $k = hash('sha256', $pwd . $salt . $udata, true);
        for ($r = 0; ; $r++) {
            $k1 = str_repeat($pwd . $k . $udata, 64);
            $e = (string)openssl_encrypt($k1, 'aes-128-cbc', substr($k, 0, 16), OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, substr($k, 16, 16));
            $sum = 0; for ($i = 0; $i < 16; $i++) $sum += ord($e[$i]);
            $k = hash(['sha256', 'sha384', 'sha512'][$sum % 3], $e, true);
            if ($r >= 63 && ord($e[strlen($e) - 1]) <= $r - 31) break;
        }
        return substr($k, 0, 32);
    }
    private static function rc4(string $key, string $data): string {
        $s = range(0, 255); $j = 0; $kl = strlen($key);
        for ($i = 0; $i < 256; $i++) { $j = ($j + $s[$i] + ord($key[$i % $kl])) & 255; [$s[$i], $s[$j]] = [$s[$j], $s[$i]]; }
        $i = $j = 0; $o = ''; $n = strlen($data);
        for ($k = 0; $k < $n; $k++) { $i = ($i + 1) & 255; $j = ($j + $s[$i]) & 255; [$s[$i], $s[$j]] = [$s[$j], $s[$i]]; $o .= chr(ord($data[$k]) ^ $s[($s[$i] + $s[$j]) & 255]); }
        return $o;
    }
    private function decrypt(string $data, int $num, int $gen = 0): string {
        $e = $this->enc; if (!$e || $data === '') return $data;
        if ($e['aes'] === 256) { $k = $e['key']; }
        else { $k = substr(md5($e['key'] . substr(pack('V', $num), 0, 3) . substr(pack('V', $gen), 0, 2) . ($e['aes'] ? 'sAlT' : ''), true), 0, min(16, strlen($e['key']) + 5)); }
        if (!$e['aes']) return self::rc4($k, $data);
        if (strlen($data) < 32) return '';
        $p = openssl_decrypt(substr($data, 16), $e['aes'] === 256 ? 'aes-256-cbc' : 'aes-128-cbc', $k, OPENSSL_RAW_DATA, substr($data, 0, 16));
        return $p === false ? '' : $p;
    }

    // ---------- strony i fonty ----------
    private function pageObjs(): array {
        $pages = [];
        foreach (array_keys($this->objs) as $n) { $o = $this->obj($n); if ($o !== null && preg_match('#/Type\s*/Page(?!s)\b#', $o)) $pages[] = $n; }
        // kolejność stron z drzewa /Pages /Kids
        $root = null; foreach (array_keys($this->objs) as $n) { $o = $this->obj($n); if ($o !== null && preg_match('#/Type\s*/Pages\b#', $o) && !str_contains($o, '/Parent')) { $root = $n; break; } }
        if ($root !== null) { $ord = []; $walk = function (int $n) use (&$walk, &$ord) { $o = (string)$this->obj($n); if (preg_match('#/Type\s*/Pages\b#', $o)) { foreach ($this->refsOf($this->dictVal($o, 'Kids')) as $k) $walk($k); } else $ord[] = $n; }; $walk($root); if ($ord) return $ord; }
        sort($pages); return $pages;
    }
    private function resourcesOf(string $page, int $pid, int $depth = 0): string {
        $r = $this->dictVal($page, 'Resources');
        if ($r !== '') return $this->resolve($r);
        if ($depth < 8 && preg_match('#/Parent\s+(\d+)\s+\d+\s+R#', $page, $m)) { $p = (string)$this->obj((int)$m[1]); return $this->resourcesOf($p, (int)$m[1], $depth + 1); }
        return '';
    }
    private function fontsOf(string $page, int $pid): array {
        $res = $this->resourcesOf($page, $pid); $fd = $this->resolve($this->dictVal($res, 'Font'));
        $out = [];
        if (preg_match_all('#/([^\s/<>\[\]]+)\s+(\d+)\s+\d+\s+R#', $fd, $m)) foreach ($m[1] as $i => $name) $out[$name] = $this->font((int)$m[2][$i]);
        $out['__xobj'] = $this->resolve($this->dictVal($res, 'XObject'));
        return $out;
    }
    private function font(int $n): array {
        $f = (string)$this->obj($n); $two = str_contains($f, 'Identity-H') || str_contains($f, '/Type0') || str_contains($f, 'Identity-V');
        $map = []; $tu = $this->dictVal($f, 'ToUnicode');
        if ($tu !== '' && ($r = $this->refsOf($tu))) $map = $this->cmap($this->stream($r[0]));
        $enc = $this->dictVal($f, 'Encoding'); $diff = [];
        if ($enc !== '' && !$two) { $ed = $this->resolve($enc); if (preg_match('#/Differences\s*\[(.*?)\]#s', $ed, $dm)) { $code = 0; foreach (preg_split('/\s+|(?=\/)/', trim($dm[1])) ?: [] as $t) { if ($t === '') continue; if (is_numeric($t)) $code = (int)$t; elseif ($t[0] === '/') { $diff[$code] = substr($t, 1); $code++; } } } }
        return ['two' => $two, 'map' => $map, 'diff' => $diff];
    }
    private function cmap(string $s): array {
        $m = [];
        $hex = fn($h) => hexdec($h);
        $uni = function (string $h): string { $h = preg_replace('/\s+/', '', $h) ?? ''; $o = ''; for ($i = 0; $i + 4 <= strlen($h); $i += 4) { $cp = hexdec(substr($h, $i, 4)); if ($cp >= 0xD800 && $cp <= 0xDBFF && $i + 8 <= strlen($h)) { $lo = hexdec(substr($h, $i + 4, 4)); $cp = 0x10000 + (($cp - 0xD800) << 10) + ($lo - 0xDC00); $i += 4; } $ch = mb_chr((int)$cp, 'UTF-8'); $o .= $ch === false ? '' : $ch; } if ($o === '' && strlen($h) === 2) $o = chr(hexdec($h)); return $o; };
        if (preg_match_all('/beginbfchar(.*?)endbfchar/s', $s, $b)) foreach ($b[1] as $blk) if (preg_match_all('/<([0-9a-fA-F]+)>\s*<([0-9a-fA-F\s]*)>/', $blk, $p)) foreach ($p[1] as $i => $c) $m[$hex($c)] = $uni($p[2][$i]);
        if (preg_match_all('/beginbfrange(.*?)endbfrange/s', $s, $b)) foreach ($b[1] as $blk) {
            if (preg_match_all('/<([0-9a-fA-F]+)>\s*<([0-9a-fA-F]+)>\s*(<[0-9a-fA-F\s]*>|\[[^\]]*\])/', $blk, $p)) foreach ($p[1] as $i => $lo) {
                $a = $hex($lo); $z = $hex($p[2][$i]); $t = $p[3][$i]; if ($z - $a > 65535) continue;
                if ($t[0] === '[') { preg_match_all('/<([0-9a-fA-F\s]*)>/', $t, $arr); foreach ($arr[1] as $k => $h) $m[$a + $k] = $uni($h); }
                else { $base = preg_replace('/[<>\s]/', '', $t) ?? ''; $start = hexdec(substr($base, -4)); $pre = substr($base, 0, -4); for ($c = $a; $c <= $z; $c++) $m[$c] = $uni($pre . sprintf('%04X', $start + $c - $a)); }
            }
        }
        return $m;
    }

    // ---------- treść strony ----------
    private function decode(string $bytes, array $font): string {
        $o = '';
        if ($font['two'] ?? false) { for ($i = 0; $i + 1 < strlen($bytes); $i += 2) { $c = (ord($bytes[$i]) << 8) | ord($bytes[$i + 1]); $o .= $font['map'][$c] ?? ''; } return $o; }
        $n = strlen($bytes);
        for ($i = 0; $i < $n; $i++) { $c = ord($bytes[$i]); if (isset($font['map'][$c])) $o .= $font['map'][$c]; elseif (isset($font['diff'][$c])) $o .= self::glyph($font['diff'][$c]); else $o .= self::win1250($c); }
        return $o;
    }
    private static function glyph(string $g): string {
        static $t = ['space' => ' ', 'aogonek' => 'ą', 'Aogonek' => 'Ą', 'cacute' => 'ć', 'Cacute' => 'Ć', 'eogonek' => 'ę', 'Eogonek' => 'Ę', 'lslash' => 'ł', 'Lslash' => 'Ł', 'nacute' => 'ń', 'Nacute' => 'Ń', 'oacute' => 'ó', 'Oacute' => 'Ó', 'sacute' => 'ś', 'Sacute' => 'Ś', 'zacute' => 'ź', 'Zacute' => 'Ź', 'zdotaccent' => 'ż', 'Zdotaccent' => 'Ż', 'comma' => ',', 'period' => '.', 'hyphen' => '-', 'slash' => '/', 'colon' => ':', 'percent' => '%', 'parenleft' => '(', 'parenright' => ')', 'zero' => '0', 'one' => '1', 'two' => '2', 'three' => '3', 'four' => '4', 'five' => '5', 'six' => '6', 'seven' => '7', 'eight' => '8', 'nine' => '9'];
        if (isset($t[$g])) return $t[$g];
        if (preg_match('/^uni([0-9A-F]{4})$/', $g, $m)) { $ch = mb_chr((int)hexdec($m[1]), 'UTF-8'); return $ch === false ? '' : $ch; }
        return strlen($g) === 1 ? $g : '';
    }
    private static function win1250(int $c): string {
        if ($c < 128) return $c >= 32 || $c === 9 ? chr($c) : '';
        $s = @iconv('Windows-1250', 'UTF-8', chr($c)); return $s === false ? '' : $s;
    }
    private static function unesc(string $s): string {
        return preg_replace_callback('/\\\\([nrtbf()\\\\]|[0-7]{1,3}|\r?\n)/', function ($m) { $c = $m[1]; $t = ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\f", '(' => '(', ')' => ')', '\\' => '\\']; if (isset($t[$c])) return $t[$c]; if ($c[0] === "\n" || $c[0] === "\r") return ''; return chr(octdec($c) & 255); }, $s) ?? $s;
    }

    /** Wykonuje operatory tekstowe; zwraca napisy z przybliżoną pozycją na stronie. */
    private function run(string $c, array $fonts, int $depth, array $ctm = [1, 0, 0, 1, 0, 0]): array {
        $items = []; $stack = []; $ops = [];
        $tm = [1, 0, 0, 1, 0, 0]; $lm = $tm; $lead = 0.0; $font = []; $size = 10.0; $gs = [];
        $mul = fn($a, $b) => [$a[0] * $b[0] + $a[1] * $b[2], $a[0] * $b[1] + $a[1] * $b[3], $a[2] * $b[0] + $a[3] * $b[2], $a[2] * $b[1] + $a[3] * $b[3], $a[4] * $b[0] + $a[5] * $b[2] + $b[4], $a[4] * $b[1] + $a[5] * $b[3] + $b[5]];
        $emit = function (string $t) use (&$items, &$tm, &$ctm, &$size, $mul) { if (trim($t) === '') { return; } $m = $mul($tm, $ctm); $items[] = [round($m[4], 1), round($m[5], 1), $t, round(abs($size * ($m[3] ?: $m[0])), 1)]; };
        $n = strlen($c); $i = 0;
        while ($i < $n) {
            $ch = $c[$i];
            if (ctype_space($ch)) { $i++; continue; }
            if ($ch === '%') { $e = strpos($c, "\n", $i); $i = $e === false ? $n : $e; continue; }
            if ($ch === '(') { $e = $this->skipString($c, $i); $ops[] = ['s', self::unesc(substr($c, $i + 1, $e - $i - 2))]; $i = $e; continue; }
            if ($ch === '<' && ($c[$i + 1] ?? '') !== '<') { $e = strpos($c, '>', $i); $h = preg_replace('/[^0-9a-fA-F]/', '', substr($c, $i + 1, $e - $i - 1)) ?? ''; if (strlen($h) % 2) $h .= '0'; $ops[] = ['s', (string)hex2bin($h)]; $i = $e + 1; continue; }
            if ($ch === '[') { $ops[] = ['['] ; $i++; continue; }
            if ($ch === ']') { $arr = []; while ($ops && $ops[count($ops) - 1][0] !== '[') array_unshift($arr, array_pop($ops)); array_pop($ops); $ops[] = ['a', $arr]; $i++; continue; }
            if ($ch === '<' && ($c[$i + 1] ?? '') === '<') { $e = strpos($c, '>>', $i); $i = $e === false ? $n : $e + 2; $ops[] = ['d', '']; continue; }
            if ($ch === '/') { preg_match('#/[^\s/<>\[\]()%{}]*#', $c, $m, 0, $i); $ops[] = ['n', substr($m[0], 1)]; $i += strlen($m[0]); continue; }
            if (preg_match('/[-+.\d]/', $ch)) { preg_match('/[-+]?\d*\.?\d*/', $c, $m, 0, $i); $ops[] = ['f', (float)$m[0]]; $i += max(1, strlen($m[0])); continue; }
            preg_match('/[A-Za-z\'"*]+\d?/', $c, $m, 0, $i); $op = $m[0] ?? $ch; $i += max(1, strlen($op));
            $f = fn(int $k) => (float)($ops[count($ops) - $k][1] ?? 0);
            switch ($op) {
                case 'BI': $e = strpos($c, 'EI', $i); $i = $e === false ? $n : $e + 2; break;
                case 'q': $gs[] = $ctm; break;
                case 'Q': $ctm = array_pop($gs) ?? $ctm; break;
                case 'cm': if (count($ops) >= 6) $ctm = $mul([$f(6), $f(5), $f(4), $f(3), $f(2), $f(1)], $ctm); break;
                case 'BT': $tm = [1, 0, 0, 1, 0, 0]; $lm = $tm; break;
                case 'Tf': $nm = (string)($ops[count($ops) - 2][1] ?? ''); $font = $fonts[$nm] ?? []; $size = $f(1) ?: 10.0; break;
                case 'TL': $lead = $f(1); break;
                case 'Tm': $tm = [$f(6), $f(5), $f(4), $f(3), $f(2), $f(1)]; $lm = $tm; break;
                case 'Td': $lm = $mul([1, 0, 0, 1, $f(2), $f(1)], $lm); $tm = $lm; break;
                case 'TD': $lead = -$f(1); $lm = $mul([1, 0, 0, 1, $f(2), $f(1)], $lm); $tm = $lm; break;
                case 'T*': $lm = $mul([1, 0, 0, 1, 0, -$lead], $lm); $tm = $lm; break;
                case 'Tj': $s = $ops[count($ops) - 1] ?? null; if ($s && $s[0] === 's') { $t = $this->decode($s[1], $font); $emit($t); $tm[4] += mb_strlen($t) * $size * 0.5 * $tm[0]; } break;
                case "'": $lm = $mul([1, 0, 0, 1, 0, -$lead], $lm); $tm = $lm; $s = $ops[count($ops) - 1] ?? null; if ($s && $s[0] === 's') $emit($this->decode($s[1], $font)); break;
                case '"': $lm = $mul([1, 0, 0, 1, 0, -$lead], $lm); $tm = $lm; $s = $ops[count($ops) - 1] ?? null; if ($s && $s[0] === 's') $emit($this->decode($s[1], $font)); break;
                case 'TJ':
                    $a = $ops[count($ops) - 1] ?? null; if (!$a || $a[0] !== 'a') break;
                    $t = ''; foreach ($a[1] as $el) { if ($el[0] === 's') $t .= $this->decode($el[1], $font); elseif ($el[0] === 'f' && $el[1] < -180) $t .= ' '; }
                    $emit($t); $tm[4] += mb_strlen($t) * $size * 0.5 * $tm[0]; break;
                case 'Do':
                    $nm = (string)($ops[count($ops) - 1][1] ?? '');
                    if ($depth < 3 && preg_match('#/' . preg_quote($nm, '#') . '\s+(\d+)\s+\d+\s+R#', (string)($fonts['__xobj'] ?? ''), $xm)) {
                        $xo = (string)$this->obj((int)$xm[1]);
                        if (str_contains($xo, '/Form')) { $xf = $fonts; $xr = $this->resolve($this->dictVal($xo, 'Resources')); $fd = $this->resolve($this->dictVal($xr, 'Font')); if (preg_match_all('#/([^\s/<>\[\]]+)\s+(\d+)\s+\d+\s+R#', $fd, $fm)) foreach ($fm[1] as $k => $fn) $xf[$fn] = $this->font((int)$fm[2][$k]); $items = array_merge($items, $this->run($this->stream((int)$xm[1]), $xf, $depth + 1, $ctm)); }
                    }
                    break;
            }
            $ops = [];
        }
        return $items;
    }
}

/** Tekst z PDF jako linie. Najpierw pdftotext (jeśli serwer ma), potem własny odczyt. Zwraca [linie tekstu, napisy z pozycją]. */
function pdf_text(string $data): array {
    $items = [];
    try { $p = new PdfText($data); foreach ($p->pages() as $k => $pg) foreach ($pg as $it) { $it[1] -= $k * 2000; $items[] = $it; } } catch (Throwable $e) {}
    $lines = [];
    foreach (PdfText::lines($items) as $l) $lines[] = trim(preg_replace('/\s+/u', ' ', implode(' ', array_column($l, 2))) ?? '');
    return [array_values(array_filter($lines, fn($s) => $s !== '')), $items];
}
