<?php
// Import faktur z PDF: odczyt danych, rozpoznanie sprzedaż / koszt, podgląd do zatwierdzenia, zapis.
declare(strict_types=1);

require_once __DIR__ . '/pdftext.php';
require_once __DIR__ . '/books.php';

const IMP_DIR = CV_DATA . '/import';

/** Kwota "12 152,40" / "3,500.00" / "615.00" → grosze. */
function imp_amount(string $s): ?int {
    $s = trim(str_replace(["\u{00A0}", "\u{202F}"], ' ', $s));
    if (!preg_match('/-?\d[\d \.,]*\d|\d/', $s, $m)) return null;
    $t = str_replace(' ', '', $m[0]);
    if (preg_match('/^-?\d{1,3}(\.\d{3})+,\d{2}$/', $t)) $t = str_replace(['.', ','], ['', '.'], $t);
    elseif (preg_match('/^-?\d{1,3}(,\d{3})+\.\d{2}$/', $t)) $t = str_replace(',', '', $t);
    else $t = str_replace(',', '.', $t);
    return is_numeric($t) ? (int)round((float)$t * 100) : null;
}
/** Wszystkie kwoty z dwoma miejscami po przecinku w tekście. */
function imp_amounts(string $s): array {
    preg_match_all('/(?<![\d,.])-?\d{1,3}(?:[ \x{00A0}\x{202F}.]\d{3})*[,.]\d{2}(?![\d])/u', $s, $m);
    return array_values(array_filter(array_map('imp_amount', $m[0]), fn($v) => $v !== null));
}
function imp_date(string $s): ?string {
    if (preg_match('/(\d{4})[-.\/](\d{1,2})[-.\/](\d{1,2})/', $s, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
    if (preg_match('/(\d{1,2})[-.\/](\d{1,2})[-.\/](\d{4})/', $s, $m) && checkdate((int)$m[2], (int)$m[1], (int)$m[3])) return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
    return null;
}

/** Wartość obok etykiety: w tej samej linii po prawej albo tuż pod etykietą. $want: date | amount. */
function imp_near(array $items, string $re, string $want): ?string {
    $ok = fn(string $t) => $want === 'date' ? imp_date($t) !== null : imp_amounts($t) !== [];
    foreach ($items as $lab) {
        if (!preg_match($re, $lab[2])) continue;
        // ta sama linia, po prawej (także w tym samym napisie)
        $rest = preg_replace($re, '', $lab[2], 1) ?? '';
        if ($ok($rest)) return $rest;
        $right = array_filter($items, fn($it) => abs($it[1] - $lab[1]) < 3 && $it[0] > $lab[0] + 1 && $it[0] - $lab[0] < 420);
        usort($right, fn($a, $b) => $a[0] <=> $b[0]);
        foreach ($right as $it) { if ($ok($it[2])) return $it[2]; if (preg_match('/[A-Za-zĄĆĘŁŃÓŚŹŻąćęłńóśźż]{4,}/u', $it[2]) && !preg_match('/^(zł|PLN|USD|EUR|dni|\(\d+ dni\))/u', trim($it[2]))) break; }
        // pod spodem, w tej samej kolumnie
        $below = array_filter($items, fn($it) => $it[1] < $lab[1] - 1 && $lab[1] - $it[1] < 42 && abs($it[0] - $lab[0]) < 70);
        usort($below, fn($a, $b) => $b[1] <=> $a[1]);
        foreach ($below as $it) if ($ok($it[2])) return $it[2];
    }
    return null;
}

/** Blok sprzedawcy albo nabywcy: linie pod etykietą, w jej kolumnie. */
function imp_party(array $items, string $label, ?float $xEnd, string $stopRe): array {
    $lab = null; foreach ($items as $it) if (preg_match('/^\s*' . $label . '\b/iu', $it[2])) { $lab = $it; break; }
    if (!$lab) return [];
    $x0 = $lab[0] - 4;
    $sel = array_filter($items, fn($it) => $it[1] < $lab[1] + 1 && $lab[1] - $it[1] < 170 && $it[0] >= $x0 && ($xEnd === null || $it[0] < $xEnd - 4));
    $lines = [];
    foreach (PdfText::lines($sel) as $l) {
        $t = trim(preg_replace('/\s+/u', ' ', implode(' ', array_column($l, 2))) ?? '');
        $t = trim(preg_replace('/^(Sprzedawca|Nabywca|Wystawca|Odbiorca|Kupujący|Seller|Buyer)\s*:?\s*/iu', '', $t) ?? '');
        if ($t === '' || preg_match('/^(Seller|Buyer)\s*:?$/i', $t)) continue;
        if (preg_match($stopRe, $t)) break;
        $lines[] = $t;
    }
    $nip = ''; $name = ''; $addr = [];
    foreach ($lines as $l) {
        if (preg_match('/\b(NIP\/VAT|NIP|VAT(?:\s*(?:no|ID|nr|number))?\.?|Tax\s*ID)(?=[\s:])\s*:?\s*([A-Z]{2})?\s*([\d][\d \-]{6,16}\d)/iu', $l, $m)) { $nip = ($m[2] && strtoupper($m[2]) !== 'PL' ? strtoupper($m[2]) : '') . preg_replace('/\D/', '', $m[3]); continue; }
        if (preg_match('/@|^(tel|e-?mail|www|konto|bank|REGON|KRS|BDO)\b/iu', $l)) continue;
        if ($name === '') { $name = $l; continue; }
        if (preg_match('/-$/u', $name) && $addr === []) { $name .= $l; continue; }
        if (count($addr) < 3) $addr[] = $l;
    }
    // „Creative Vision Marcin Bednarz / MARCIN BEDNARZ”: druga linia z imieniem właściciela to nie adres
    if ($addr && mb_strtoupper($addr[0]) === $addr[0] && !preg_match('/\d/', $addr[0]) && mb_stripos($name, $addr[0]) !== false) array_shift($addr);
    $a2 = ''; $a1 = '';
    foreach ($addr as $k => $l) if (preg_match('/\b\d{2}-\d{3}\b/', $l)) { $a2 = $l; $a1 = $addr[$k - 1] ?? ''; break; }
    if ($a2 === '' && $addr) { $a1 = $addr[0]; $a2 = $addr[1] ?? ''; }
    $country = '';
    foreach ($addr as $l) if (preg_match('/^(Stany Zjednoczone|USA|United States|Niemcy|Germany|Wielka Brytania|United Kingdom|Czechy|Czech Republic|Francja|France|Holandia|Netherlands)$/iu', $l)) $country = $l;
    return ['name' => $name, 'nip' => $nip, 'addr1' => $a1, 'addr2' => $a2, 'country' => $country];
}

/** Dane faktury z PDF. Niepewne pola zostają puste, do uzupełnienia w podglądzie. */
function inv_pdf_parse(string $data): array {
    [$lines, $items] = pdf_text($data);
    $txt = implode("\n", $lines);
    $r = ['ok' => $lines !== [], 'number' => '', 'issue_date' => null, 'sale_date' => null, 'due_date' => null, 'seller' => [], 'buyer' => [], 'net' => null, 'vat' => null, 'gross' => null, 'currency' => 'PLN', 'correction' => false, 'paid' => false];
    if (!$r['ok']) return $r;
    $r['digits'] = preg_replace('/[^\d\n]/', '', str_replace(['-', ' '], '', $txt)) ?? '';
    $r['correction'] = (bool)preg_match('/korygując|korekta faktury|credit note/iu', $txt);
    // numer
    $numRe = '([A-Z]{0,6}[\/\-]?\d+(?:[\/\-_.][A-Z0-9]+){1,4})';
    if (preg_match('/(?:Numer dokumentu|Nr dokumentu|Numer faktury|Nr faktury)\s*:?\s*' . $numRe . '/iu', $txt, $m)) $r['number'] = $m[1];
    elseif (preg_match('/(?:Faktura|Rachunek|Invoice|Korekta)[^\n]{0,40}?\b(?:nr|numer|number|no\.?)\s*:?\s*' . $numRe . '/iu', $txt, $m)) $r['number'] = $m[1];
    elseif (preg_match('/^(?:Faktura(?: VAT)?|Rachunek|Invoice)\s*\n\s*' . $numRe . '\s*$/imu', $txt, $m)) $r['number'] = $m[1];
    else foreach ($lines as $k => $l) if (preg_match('/^(Faktura|Rachunek|Invoice)\b/iu', $l)) { foreach (array_slice($lines, $k, 3) as $c) if (preg_match('/^' . $numRe . '$/u', trim($c), $mm)) { $r['number'] = $mm[1]; break 2; } }
    // daty
    $r['issue_date'] = imp_date((string)imp_near($items, '/Data wystawienia|Wystawiono dnia|Data faktury|Issue date|Date of issue|Issued on/iu', 'date'));
    $r['sale_date'] = imp_date((string)imp_near($items, '/Data sprzeda[żz]y|Data dostawy|Data wykonania( usługi)?|Date of sale/iu', 'date'));
    $r['due_date'] = imp_date((string)imp_near($items, '/Termin p[łl]atno[śs]ci|Termin zap[łl]aty|Zap[łl]ata do|Payment deadline|Due date/iu', 'date'));
    if (!$r['issue_date'] && preg_match('/\d{1,2}[-.\/]\d{1,2}[-.\/]\d{4}|\d{4}-\d{2}-\d{2}/', $txt, $m)) $r['issue_date'] = imp_date($m[0]);
    $r['sale_date'] ??= $r['issue_date'];
    // strony
    // obok siebie (jedna linia) czy jeden pod drugim: kolumnę sprzedawcy ograniczamy tylko w pierwszym przypadku
    $ls = null; $lb = null;
    foreach ($items as $it) { if (!$ls && preg_match('/^\s*(Sprzedawca|Wystawca|Seller)\b/iu', $it[2])) $ls = $it; if (!$lb && preg_match('/^\s*(Nabywca|Odbiorca|Kupujący|Buyer)\b/iu', $it[2])) $lb = $it; }
    $xb = $ls && $lb && abs($ls[1] - $lb[1]) < 6 && $lb[0] > $ls[0] ? $lb[0] : null;
    $stop = '/^(Lp\.?|L\.p\.|POZYCJE|Nazwa (towaru|usługi)|Pozycje|INVOICE ITEMS|No\.|Nabywca|Odbiorca|Kupujący|Buyer|Sprzedawca|Seller|Numer dokumentu|Nr dokumentu|Data (wystawienia|sprzeda|dostawy)|Faktura( VAT)?\b|Termin|Forma płatności|Sposób zapłaty)/iu';
    $r['seller'] = imp_party($items, '(Sprzedawca|Wystawca|Seller)', $xb, $stop);
    $r['buyer'] = imp_party($items, '(Nabywca|Odbiorca|Kupujący|Buyer)', null, $stop);
    // waluta
    if (preg_match_all('/\b(USD|EUR|GBP|CHF)\b/', $txt, $cm)) $r['currency'] = array_count_values($cm[1]) ? array_search(max(array_count_values($cm[1])), array_count_values($cm[1]), true) : 'PLN';
    // kwoty: najpierw linia „Razem” z trzema kwotami (netto, VAT, brutto)
    foreach ($lines as $l) if (preg_match('/^(Razem|Suma|Ogółem|Total)\b/iu', $l) && count($a = imp_amounts($l)) >= 3) { [$r['net'], $r['vat'], $r['gross']] = array_slice($a, -3); break; }
    if ($r['gross'] === null) {
        $one = function (string $re) use ($lines, $items) { foreach ($lines as $k => $l) if (preg_match($re, $l)) { $a = imp_amounts(preg_replace($re, '', $l, 1) ?? ''); if ($a) return $a[0]; } $v = imp_near($items, $re, 'amount'); return $v !== null ? (imp_amounts($v)[0] ?? null) : null; };
        $r['net'] = $one('/Razem netto|Warto[śs][ćc] netto razem|Suma netto|Total net/iu');
        $r['vat'] = $one('/Razem VAT|Kwota VAT|Suma VAT|VAT \d{1,2} ?%|Total VAT/iu');
        $r['gross'] = $one('/Razem brutto|Warto[śs][ćc] brutto razem|Suma brutto|Do zap[łl]aty|Kwota do zap[łl]aty|Razem do zap[łl]aty|Total gross|Amount due/iu');
        if ($r['gross'] === null) { $t = $one('/^(Razem|Total)\s*:?/iu'); if ($t !== null) { $r['gross'] = $t; if ($r['net'] === null && preg_match('/odwrotne obci[ąa][żz]enie|reverse charge|zw\b|zwolnion/iu', $txt)) { $r['net'] = $t; $r['vat'] = 0; } } }
        if ($r['net'] === null && $r['gross'] !== null && $r['vat'] !== null) $r['net'] = $r['gross'] - $r['vat'];
        if ($r['vat'] === null && $r['gross'] !== null && $r['net'] !== null) $r['vat'] = $r['gross'] - $r['net'];
        if ($r['net'] === null && $r['gross'] !== null && preg_match('/odwrotne obci[ąa][żz]enie|reverse charge|zwolnion/iu', $txt)) { $r['net'] = $r['gross']; $r['vat'] = 0; }
    }
    if (preg_match('/Zap[łl]acono\s*:?\s*([\d \.,]+)/iu', $txt, $pm) && $r['gross'] && imp_amount($pm[1]) === $r['gross']) $r['paid'] = true;
    $r['items'] = imp_items($lines, $r['net']);
    return $r;
}

/** Pozycje do zapisu: odczytane z PDF albo jedna pozycja „Zgodnie z fakturą”, gdy tabeli nie udało się odczytać. */
function imp_items_final(array $items, string $num, int $net, string $rate): array {
    if (!$items) return [['name' => 'Zgodnie z fakturą ' . $num, 'desc' => '', 'qty' => 1, 'unit' => 'usł.', 'price' => $net, 'vat' => $rate]];
    return array_map(fn($it) => ['name' => (string)$it['name'], 'desc' => (string)($it['desc'] ?? ''), 'qty' => $it['qty'] == (int)$it['qty'] ? (int)$it['qty'] : (float)$it['qty'], 'unit' => (string)($it['unit'] ?: 'usł.'), 'price' => (int)$it['price'], 'vat' => (string)($it['vat'] ?? $rate)], $items);
}
/** Ponowny odczyt pozycji z oryginalnego PDF zaimportowanej faktury. */
function imp_reitems(array $inv): bool {
    $o = preg_replace('/^off:/', '', (string)($inv['orig'] ?? '')) ?? '';
    if ($o === '' || !is_file(CV_DATA . '/' . $o)) return false;
    $p = inv_pdf_parse((string)file_get_contents(CV_DATA . '/' . $o));
    if (empty($p['items'])) return false;
    $rate = (int)$inv['net'] ? (int)round((int)$inv['vat'] / (int)$inv['net'] * 100) : 0; $rate = in_array($rate, [23, 8, 5, 0], true) ? (string)$rate : 'np';
    $items = imp_items_final($p['items'], (string)$inv['number'], (int)$inv['net'], $rate);
    db()->prepare('UPDATE invoices SET items = ?, updated = ? WHERE id = ?')->execute([json_encode($items, JSON_UNESCAPED_UNICODE), now(), $inv['id']]);
    log_event((int)$inv['id'], 'edit', 'Pozycje odczytane z oryginalnego PDF');
    return true;
}

/** Pozycje faktury z tabeli: „1. Nazwa usługi 16 godz. 150,00 23% 2 400,00”. Zwraca [] gdy suma netto się nie zgadza. */
function imp_items(array $lines, ?int $net): array {
    $units = 'szt\.?|sztuk[ai]?|usł\.?|usługa|godz\.?|h|kpl\.?|komplet|m-c|mies\.?|miesiąc|km|m2|m²|m3|mb|m|kg|dni|dzień|osob\.?|os\.|egz\.?|op\.?|szt|ryczałt|pakiet|projekt';
    $start = null; foreach ($lines as $k => $l) if (preg_match('/^(Lp\.?|L\.p\.|No\.)\s/iu', $l)) { $start = $k + 1; break; }
    if ($start === null) return [];
    $out = []; $cur = null;
    foreach (array_slice($lines, $start) as $l) {
        if (preg_match('/^(Razem|Suma|Ogółem|PODSUMOWANIE|SUMMARY|Forma płatności|Sposób zapłaty|Do zapłaty|Stawka VAT|W tym|Uwagi|Total)\b/iu', $l)) break;
        if (preg_match('/^(\d{1,3})\.?\s+(.+?)\s+(\d+(?:[.,]\d+)?)\s*(' . $units . ')(?=\s|$)\s*(.*)$/iu', $l, $m)) {
            $rest = $m[5]; $am = imp_amounts($rest); if (!$am) { if ($cur) $cur['desc'] .= ($cur['desc'] !== '' ? ' ' : '') . $l; continue; }
            $vat = preg_match('/(\d{1,2})\s?%/u', $rest, $vm) ? $vm[1] : (preg_match('/\b(zw|np|oo)\b/iu', $rest, $vm) ? strtolower($vm[1]) : null);
            if ($cur) $out[] = $cur;
            $cur = ['name' => trim($m[2]), 'desc' => '', 'qty' => (float)str_replace(',', '.', $m[3]), 'unit' => rtrim($m[4], '.') . (str_ends_with($m[4], '.') || in_array(mb_strtolower($m[4]), ['szt', 'usł', 'godz', 'kpl', 'mies', 'egz', 'op', 'osob'], true) ? '.' : ''), 'price' => $am[0], 'vat' => $vat, 'line_net' => count($am) > 1 ? $am[count($am) - ($vat !== null && count($am) > 2 ? 2 : 1)] : $am[0]];
            continue;
        }
        // linia ciągnąca opis poprzedniej pozycji (bez tłumaczeń z faktur dwujęzycznych)
        if ($cur && !preg_match('/^(jedn\.|netto|brutto|Unit|Net|Qty|Type of)\b/iu', $l) && !imp_amounts($l)) $cur['desc'] .= ($cur['desc'] !== '' ? "\n" : '') . $l;
    }
    if ($cur) $out[] = $cur;
    if (!$out) return [];
    $sum = 0; foreach ($out as $it) $sum += (int)round($it['qty'] * $it['price']);
    if ($net !== null && abs($sum - $net) > count($out)) return [];
    return array_map(fn($it) => ['name' => mb_substr($it['name'], 0, 300), 'desc' => mb_substr($it['desc'], 0, 1000), 'qty' => $it['qty'], 'unit' => $it['unit'], 'price' => $it['price'], 'vat' => $it['vat']], $out);
}

/** Sprzedaż czy koszt: po NIP-ie firmy z ustawień, a gdy go brak, po nazwie. */
function imp_kind(array $p): string {
    $own = nip_digits(setting('seller_nip')); $sn = preg_replace('/\D/', '', (string)($p['seller']['nip'] ?? '')); $bn = preg_replace('/\D/', '', (string)($p['buyer']['nip'] ?? ''));
    if ($own !== '' && $sn === $own) return 'sale';
    if ($own !== '' && $bn === $own) return 'cost';
    $me = mb_strtolower(trim(setting('seller_name'))); $word = $me !== '' ? preg_split('/\s+/', $me)[0] : '';
    if ($word !== '' && mb_strlen($word) >= 3) { if (mb_stripos((string)($p['seller']['name'] ?? ''), $word) !== false) return 'sale'; if (mb_stripos((string)($p['buyer']['name'] ?? ''), $word) !== false) return 'cost'; }
    // NIP firmy znaleziony gdziekolwiek w tekście, a nie u nabywcy: to raczej nasza sprzedaż
    if ($own !== '' && str_contains((string)($p['digits'] ?? ''), $own) && $bn !== $own) return 'sale';
    return $sn !== '' && $own !== '' ? 'cost' : 'sale'; // niepewne: import z ustawień służy do faktur wystawionych
}

/** Zapisuje wgrane pliki PDF i zwraca listę do podglądu (trzymaną w sesji). */
function imp_stage(array $files): array {
    if (!is_dir(IMP_DIR)) @mkdir(IMP_DIR, 0700, true);
    $out = []; $errs = [];
    foreach ($files['name'] ?? [] as $i => $nm) {
        if (($files['error'][$i] ?? 4) === 4) continue;
        if ($files['error'][$i] !== UPLOAD_ERR_OK) { $errs[] = $nm . ': nie dotarł (za duży?)'; continue; }
        $data = (string)file_get_contents($files['tmp_name'][$i]);
        if (!str_starts_with($data, '%PDF')) { $errs[] = $nm . ': to nie jest PDF'; continue; }
        $k = bin2hex(random_bytes(10)); file_put_contents(IMP_DIR . '/' . $k . '.pdf', $data);
        $p = inv_pdf_parse($data);
        $out[$k] = ['file' => safe_name((string)$nm), 'kind' => $p['ok'] ? imp_kind($p) : 'cost', 'p' => $p];
    }
    return [$out, $errs];
}

function imp_review_row(string $k, array $r): string {
    $p = $r['p']; $kind = $r['kind']; $other = $kind === 'sale' ? ($p['buyer'] ?? []) : ($p['seller'] ?? []);
    $mv = fn($v) => $v === null ? '' : number_format($v / 100, 2, ',', ' ');
    $in = fn($n, $v, $x = '') => '<input class="in" name="r[' . $k . '][' . $n . ']" value="' . e((string)$v) . '"' . $x . '>';
    $warn = [];
    if (!$p['ok']) $warn[] = 'Nie udało się odczytać tekstu (skan?). Uzupełnij dane ręcznie.';
    if ($p['ok'] && (!$p['number'] || !$p['issue_date'] || $p['gross'] === null)) $warn[] = 'Sprawdź puste pola.';
    if ($p['correction']) $warn[] = 'To faktura korygująca. Kwoty to różnica, sprawdź je.';
    $pp = fn($x) => e(json_encode(['name' => $x['name'] ?? '', 'nip' => $x['nip'] ?? '', 'addr1' => $x['addr1'] ?? '', 'addr2' => $x['addr2'] ?? ''], JSON_UNESCAPED_UNICODE));
    $sel = '<select class="in" name="r[' . $k . '][kind]" data-imp="' . $k . '" data-sale="' . $pp($p['buyer'] ?? []) . '" data-cost="' . $pp($p['seller'] ?? []) . '">' . implode('', array_map(fn($v, $l) => '<option value="' . $v . '"' . ($kind === $v ? ' selected' : '') . '>' . $l . '</option>', ['sale', 'cost', 'skip'], ['Sprzedaż (wystawiona przez nas)', 'Koszt (zakup)', 'Pomiń'])) . '</select>';
    $cur = '<select class="in" name="r[' . $k . '][currency]">' . implode('', array_map(fn($c) => '<option' . ($c === $p['currency'] ? ' selected' : '') . '>' . $c . '</option>', ['PLN', 'EUR', 'USD', 'GBP', 'CHF'])) . '</select>';
    return '<section class="card pad sec imp-r"><div class="hrow" style="flex-wrap:wrap;gap:12px"><h2 style="margin:0;font-size:17px;word-break:break-all">' . e(preg_replace('/^[a-f0-9]{8}-/', '', $r['file'])) . '</h2><a class="link" target="_blank" href="' . P . '?a=imp_file&k=' . $k . '">Podgląd PDF</a></div>'
        . ($warn ? '<p class="mut" style="margin:0;color:#B54708">' . e(implode(' ', $warn)) . '</p>' : '')
        . (!empty($p['items']) ? '<ul class="mut" style="margin:0;padding-left:18px;font-size:14px">' . implode('', array_map(fn($it) => '<li>' . e($it['name']) . ' · ' . e((string)$it['qty']) . ' ' . e($it['unit']) . ' × ' . e(number_format($it['price'] / 100, 2, ',', ' ')) . '</li>', $p['items'])) . '</ul>' : '<p class="mut" style="margin:0;font-size:14px">Pozycji nie udało się odczytać. Przy sprzedaży zapiszemy jedną pozycję „Zgodnie z fakturą”.</p>')
        . '<div class="grid3"><label class="f">Rodzaj' . $sel . '</label><label class="f">Numer faktury' . $in('number', $p['number']) . '</label><label class="f">Data wystawienia' . $in('issue_date', $p['issue_date'], ' type="date"') . '</label>'
        . '<label class="f"><span data-lab="' . $k . '">' . ($kind === 'sale' ? 'Nabywca' : 'Sprzedawca') . '</span>' . $in('name', $other['name'] ?? '') . '</label><label class="f">NIP' . $in('nip', $other['nip'] ?? '') . '</label><label class="f">Termin płatności' . $in('due_date', $p['due_date'], ' type="date"') . '</label>'
        . '<label class="f">Netto' . $in('net', $mv($p['net']), ' inputmode="decimal"') . '</label><label class="f">VAT' . $in('vat', $mv($p['vat']), ' inputmode="decimal"') . '</label><label class="f">Brutto' . $in('gross', $mv($p['gross']), ' inputmode="decimal"') . '</label>'
        . '<label class="f">Waluta' . $cur . '</label><label class="f">Ulica i numer' . $in('addr1', $other['addr1'] ?? '') . '</label><label class="f">Kod i miasto' . $in('addr2', $other['addr2'] ?? '') . '</label></div>'
        . '<label class="check"><input type="checkbox" name="r[' . $k . '][paid]" value="1"' . ($p['paid'] || ($p['due_date'] && $p['due_date'] < today()) ? ' checked' : '') . '> Opłacona (dotyczy sprzedaży; bez zaznaczenia panel pokaże ją jako do zapłaty, bez przypomnień)</label></section>';
}

function view_import_review(): never {
    $list = $_SESSION['imp'] ?? [];
    if (!$list) { flash('!Nie ma plików do importu.'); redirect(P . '?a=settings#import'); }
    $cnt = array_count_values(array_column($list, 'kind'));
    $GLOBALS['back'] = [P . '?a=settings#import', 'Ustawienia'];
    $body = '<form method="post" action="' . P . '?a=import_commit">' . csrf_field()
        . '<p class="mut" style="margin:0 0 16px">Odczytaliśmy ' . count($list) . ' ' . plural(count($list), 'plik', 'pliki', 'plików') . ': ' . (int)($cnt['sale'] ?? 0) . ' sprzedaż, ' . (int)($cnt['cost'] ?? 0) . ' koszty. Sprawdź dane i rodzaj, popraw, jeśli coś się nie zgadza, i zapisz. Sprzedaż trafi do Faktur (z oryginalnym PDF, bez wysyłki do KSeF i bez maili), koszty do Księgowości w miesiącu z daty wystawienia.</p>';
    foreach ($list as $k => $r) $body .= imp_review_row((string)$k, $r);
    $body .= '<div class="hrow" style="justify-content:flex-start;gap:10px;margin-top:16px"><button class="btn">Zapisz faktury ' . icon('arrow') . '</button><button class="btn ghost" formaction="' . P . '?a=import_cancel" formnovalidate>Anuluj import</button></div></form>';
    page('Import faktur z PDF', 'settings', $body, 'Sprawdź przed zapisem');
}

/** Zapis zatwierdzonych pozycji. Zwraca [sprzedaż, koszty, pominięte, błędy]. */
function imp_commit(array $rows): array {
    $list = $_SESSION['imp'] ?? []; $s = 0; $c = 0; $sk = 0; $errs = [];
    $pdo = db();
    foreach ($list as $k => $r) {
        $in = (array)($rows[$k] ?? []); $kind = (string)($in['kind'] ?? 'skip'); $file = IMP_DIR . '/' . $k . '.pdf';
        if ($kind === 'skip' || !is_file($file)) { $sk++; @unlink($file); continue; }
        $num = trim(mb_substr((string)($in['number'] ?? ''), 0, 60)); $issue = imp_date((string)($in['issue_date'] ?? '')) ?? today(); $due = imp_date((string)($in['due_date'] ?? '')) ?? $issue;
        $net = imp_amount((string)($in['net'] ?? '')); $vat = imp_amount((string)($in['vat'] ?? '')); $gross = imp_amount((string)($in['gross'] ?? ''));
        if ($gross === null && $net !== null) $gross = $net + (int)$vat; if ($net === null && $gross !== null) $net = $gross - (int)$vat; $vat ??= max(0, (int)$gross - (int)$net);
        $cur = in_array($in['currency'] ?? '', ['PLN', 'EUR', 'USD', 'GBP', 'CHF'], true) ? (string)$in['currency'] : 'PLN';
        $party = ['name' => trim(mb_substr((string)($in['name'] ?? ''), 0, 200)), 'nip' => trim((string)($in['nip'] ?? '')), 'addr1' => trim(mb_substr((string)($in['addr1'] ?? ''), 0, 200)), 'addr2' => trim(mb_substr((string)($in['addr2'] ?? ''), 0, 200)), 'country' => (string)($r['p'][$kind === 'sale' ? 'buyer' : 'seller']['country'] ?? '')];
        $data = (string)file_get_contents($file);
        if ($kind === 'cost') {
            $e = cost_store(substr($issue, 0, 7), $r['file'], $data, 'upload', ['seller' => $party['name'] ?: null, 'nip' => preg_replace('/\D/', '', $party['nip']) ?: null, 'number' => $num ?: null, 'issue_date' => $issue, 'gross' => $gross, 'net' => $net, 'vat' => $vat, 'currency' => $cur]);
            if ($e) $errs[] = $e; else $c++;
            @unlink($file); continue;
        }
        // sprzedaż
        if ($num === '') { $errs[] = $r['file'] . ': brak numeru faktury, pominięta.'; continue; }
        $chk = $pdo->prepare('SELECT COUNT(*) FROM invoices WHERE number = ?'); $chk->execute([$num]);
        if ((int)$chk->fetchColumn()) { $errs[] = 'Faktura ' . $num . ' już jest w panelu, pominięta.'; @unlink($file); continue; }
        if (!is_dir(CV_DATA . '/orig')) @mkdir(CV_DATA . '/orig', 0700, true);
        $orig = 'orig/' . $k . '.pdf'; rename($file, CV_DATA . '/' . $orig);
        $buyer = client_from($party);
        $rate = $net ? (int)round((int)$vat / $net * 100) : 0; $rate = in_array($rate, [23, 8, 5, 0], true) ? (string)$rate : ($vat ? '23' : 'np');
        $items = imp_items_final((array)($r['p']['items'] ?? []), $num, (int)$net, $rate);
        $cid = null;
        if ($buyer['name'] !== '') {
            $nd = preg_replace('/\D/', '', $buyer['nip']);
            $q = $nd !== '' ? $pdo->prepare('SELECT id FROM clients WHERE REPLACE(REPLACE(REPLACE(nip, "-", ""), " ", ""), "PL", "") = ?') : $pdo->prepare('SELECT id FROM clients WHERE name = ?');
            $q->execute([$nd !== '' ? $nd : $buyer['name']]); $cid = (int)$q->fetchColumn() ?: null;
            if (!$cid) { $pdo->prepare('INSERT INTO clients (nip, name, addr1, addr2, country, phone, email, cc, created, updated) VALUES (?,?,?,?,?,?,?,?,?,?)')->execute([$buyer['nip'], $buyer['name'], $buyer['addr1'], $buyer['addr2'], $buyer['country'] ?? '', '', '', '', now(), now()]); $cid = (int)$pdo->lastInsertId(); }
        }
        $paid = !empty($in['paid']); $ours = preg_match('#^(\d+)/(\d{1,2})/(\d{4})$#', $num, $m);
        $f = ['number' => $num, 'seq' => $ours ? (int)$m[1] : null, 'ym' => $ours ? sprintf('%04d-%02d', (int)$m[3], (int)$m[2]) : substr($issue, 0, 7), 'book_ym' => substr($issue, 0, 7),
            'client_id' => $cid, 'buyer' => json_encode($buyer, JSON_UNESCAPED_UNICODE), 'issue_date' => $issue, 'sale_date' => imp_date((string)($r['p']['sale_date'] ?? '')) ?? $issue, 'due_date' => $due,
            'term_days' => max(0, days_between($issue, $due)), 'place' => setting('place'), 'items' => json_encode($items, JSON_UNESCAPED_UNICODE),
            'net' => (int)$net, 'vat' => (int)$vat, 'gross' => (int)$gross, 'notes' => '', 'status' => $paid ? 'paid' : 'issued', 'token' => bin2hex(random_bytes(16)),
            'sent_at' => $issue . ' 12:00:00', 'paid_at' => $paid ? $due . ' 12:00:00' : null, 'paid_amount' => $paid ? (int)$gross : null, 'paid_method' => $paid ? 'przelew' : null,
            'reminders' => 0, 'currency' => $cur, 'lang' => 'pl', 'recurring' => 0, 'source' => 'import PDF', 'orig' => $orig, 'created' => now(), 'updated' => now()];
        $pdo->prepare('INSERT INTO invoices (' . implode(', ', array_keys($f)) . ') VALUES (:' . implode(', :', array_keys($f)) . ')')->execute($f);
        log_event((int)$pdo->lastInsertId(), 'create', 'Zaimportowano z PDF ' . $r['file'] . ($paid ? ', opłacona' : ''));
        $s++;
    }
    unset($_SESSION['imp']);
    return [$s, $c, $sk, $errs];
}
