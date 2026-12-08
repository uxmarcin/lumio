<?php
// Pulpit: na czym skupić się dziś, pieniądze i sprzedaż w jednym miejscu.
declare(strict_types=1);

function view_home(): never {
    $today = today(); $ym = date('Y-m'); $prevYm = date('Y-m', strtotime('first day of last month'));
    $inv = array_map('hydrate', db()->query("SELECT * FROM invoices WHERE status != 'cancelled' ORDER BY id DESC")->fetchAll());
    $open = 0; $openFx = false; $late = []; $soon = []; $drafts = 0; $ksefBad = []; $byMonth = []; $paidM = 0; $lastPaid = null;
    foreach ($inv as $i) {
        $st = inv_state($i); $pln = ($i['currency'] ?? 'PLN') === 'PLN';
        if ($st === 'draft') { $drafts++; continue; }
        $bym = (string)($i['book_ym'] ?: substr((string)($i['issue_date'] ?: $i['created']), 0, 7));
        $netPln = $pln ? (int)$i['net'] : to_pln((int)$i['net'], (string)$i['currency']);
        if ($netPln !== null) $byMonth[$bym] = ($byMonth[$bym] ?? 0) + $netPln;
        if (in_array($st, ['due', 'today', 'late'], true)) { if ($pln) $open += (int)$i['gross']; else { $p = to_pln((int)$i['gross'], (string)$i['currency']); if ($p !== null) { $open += $p; $openFx = true; } } }
        if ($st === 'late') $late[] = $i;
        if (in_array($st, ['due', 'today'], true) && days_between($today, (string)$i['due_date']) <= 7) $soon[] = $i;
        if (in_array((string)($i['ksef_state'] ?? ''), ['rejected', 'error'], true) && empty($i['ksef'])) $ksefBad[] = $i;
        if ($st === 'paid') { if (substr((string)$i['paid_at'], 0, 7) === $ym) $paidM += $pln ? (int)$i['gross'] : (int)to_pln((int)$i['gross'], (string)$i['currency']); if (!$lastPaid || (string)$i['paid_at'] > (string)$lastPaid['paid_at']) $lastPaid = $i; }
    }
    $unread = unseen_total();

    // ---------- lista „skup się dziś”: najważniejsze najpierw ----------
    $todo = [];
    $add = function (int $w, string $ic, string $tone, string $title, string $sub, string $href, string $cta, ?int $cid = null) use (&$todo) { $todo[] = compact('w', 'ic', 'tone', 'title', 'sub', 'href', 'cta', 'cid'); };
    foreach ($ksefBad as $i) $add(95, 'x', 'bad', 'KSeF odrzucił fakturę ' . $i['number'], 'Popraw i wyślij do KSeF ponownie, bez tego faktura nie jest ważna.', P . '?a=view&id=' . $i['id'], 'Popraw');
    foreach ($late as $i) { $d = days_between((string)$i['due_date'], $today); $add(90 + min(9, intdiv($d, 7)), 'banknote', 'bad', ($i['buyer']['name'] ?? 'Klient') . ' zalega ' . $d . ' ' . plural($d, 'dzień', 'dni', 'dni'), 'Faktura ' . $i['number'] . ' na ' . money((int)$i['gross'], $i['currency'] ?? 'PLN') . '. Przypomnienia idą same, przy dużej kwocie warto zadzwonić.', P . '?a=view&id=' . $i['id'], 'Zobacz', isset($i['client_id']) ? (int)$i['client_id'] : null); }
    foreach ($soon as $i) { $d = days_between($today, (string)$i['due_date']); $add($d === 0 ? 75 : 40, 'list', 'ok', ($i['buyer']['name'] ?? 'Klient') . ': termin ' . ($d === 0 ? 'dziś' : 'za ' . $d . ' ' . plural($d, 'dzień', 'dni', 'dni')), 'Faktura ' . $i['number'] . ' na ' . money((int)$i['gross'], $i['currency'] ?? 'PLN') . '.', P . '?a=view&id=' . $i['id'], 'Zobacz', isset($i['client_id']) ? (int)$i['client_id'] : null); }
    if ((int)date('j') >= (int)(setting('acc_day') ?: 5) && setting('acc_sent_' . $prevYm) === '' && setting('acc_email') !== '') $add(85, 'books', 'warn', 'Paczka dla księgowej za ' . pl_month((int)substr($prevYm, 5, 2)) . ' nie poszła', 'Sprawdź faktury zakupowe i wyślij paczkę jednym kliknięciem.', P . '?a=books&ym=' . $prevYm, 'Wyślij');
    if (function_exists('books_att_missing')) for ($k = 1; $k <= 4; $k++) { $mY = date('Y-m', strtotime("first day of -$k month")); if (setting('acc_sent_' . $mY) === '' || !($miss = books_att_missing($mY))) continue;
        $add(83, 'clip', 'warn', 'Doślij księgowej potwierdzenie przelewu za ' . pl_month((int)substr($mY, 5, 2)), 'Paczka poszła, brakuje: ' . mb_strtolower(implode(', ', $miss)) . '. Dodaj plik i kliknij Doślij.', P . '?a=books&ym=' . $mY, 'Dodaj'); }
    if (function_exists('books_new') && setting('acc_sent_' . $prevYm) !== '') { [$ns, $nc] = books_new($prevYm); $nn = count($ns) + count($nc); if ($nn) $add(84, 'books', 'warn', 'Doślij księgowej ' . $nn . ' ' . plural($nn, 'dokument', 'dokumenty', 'dokumentów') . ' za ' . pl_month((int)substr($prevYm, 5, 2)), 'Doszły po wysłaniu paczki. Wyślemy tylko te nowe.', P . '?a=books&ym=' . $prevYm, 'Doślij'); }
    if ($unread) $add(45, 'mail', 'ok', $unread . ' ' . plural($unread, 'nieprzeczytany mail', 'nieprzeczytane maile', 'nieprzeczytanych maili'), 'W Twojej poczcie.', P . '?a=inbox', 'Otwórz');
    if ($drafts) $add(30, 'pencil', 'ok', $drafts . ' ' . plural($drafts, 'szkic faktury', 'szkice faktur', 'szkiców faktur') . ' czeka na wystawienie', 'Dokończ albo usuń, żeby nie wisiały.', P . '?a=list&t=draft', 'Pokaż');
    usort($todo, fn($a, $b) => $b['w'] <=> $a['w']);
    $more = max(0, count($todo) - 8); $todo = array_slice($todo, 0, 8);

    // ---------- sprzedaż: ostatnie 6 miesięcy (netto, PLN) ----------
    $months = []; for ($k = 5; $k >= 0; $k--) { $mm = date('Y-m', strtotime("first day of -$k month")); $months[$mm] = $byMonth[$mm] ?? 0; }
    $max = max(1, max($months)); $cur = $months[$ym]; $prev = $months[$prevYm] ?? 0;
    $delta = $prev > 0 ? (int)round(($cur - $prev) / $prev * 100) : null;
    $bars = '';
    foreach ($months as $mm => $v) $bars .= '<div class="hb' . ($mm === $ym ? ' on' : '') . '"><span class="hb-v">' . ($v ? number_format($v / 100000, 1, ',', '') . ' tys.' : '0') . '</span><i style="height:' . max(3, (int)round($v / $max * 100)) . '%"></i><span class="hb-m">' . mb_substr(pl_month((int)substr($mm, 5, 2)), 0, 3) . '</span></div>';

    // ---------- widok ----------
    $h = (int)date('G'); $hi = $h < 12 ? 'Dzień dobry' : ($h < 18 ? 'Cześć' : 'Dobry wieczór');
    $focus = '';
    foreach ($todo as $t) $focus .= '<li class="hf-i t-' . $t['tone'] . '">' . (($lg = client_logo($t['cid'] ?? null)) ? '<span class="hf-ic hf-logo"><img src="' . e($lg) . '" alt=""></span>' : '<span class="hf-ic">' . icon($t['ic']) . '</span>') . '<a class="hf-tx" href="' . e($t['href']) . '"><b>' . e($t['title']) . '</b><span>' . e($t['sub']) . '</span></a><a class="btn ghost sm" href="' . e($t['href']) . '">' . e($t['cta']) . '</a><span class="hf-go">' . icon('arrow') . '</span></li>';
    $focusHtml = '<section class="card hf"><div class="hf-h"><h2>Skup się dziś</h2><span class="mut">' . ($todo ? count($todo) + $more . ' ' . plural(count($todo) + $more, 'sprawa', 'sprawy', 'spraw') : 'Czysto') . '</span></div>'
        . ($todo ? '<ul class="hf-l">' . $focus . '</ul>' . ($more ? '<p class="hf-more mut">I jeszcze ' . $more . ' mniej pilnych.</p>' : '') : '<div class="hf-empty">' . icon('check') . '<b>Na dziś nic pilnego.</b><span>Wszystkie faktury pod kontrolą.</span><a class="btn sm" href="' . P . '?a=new">Nowa faktura</a></div>') . '</section>';
    $kpi = fn($t, $v, $s, $href, $cls = '') => '<a class="card hk' . $cls . '" href="' . $href . '"><span class="hk-t">' . $t . '</span><span class="hk-v">' . $v . '</span><span class="hk-s">' . $s . '</span></a>';
    $kpis = '<div class="hks">'
        . $kpi('Do zapłaty od klientów', money($open), (count($late) ? '<span class="red">' . count($late) . ' po terminie</span>' : 'Nikt nie zalega') . ($openFx ? ' · faktury w walutach po kursie NBP' : ''), P . '?a=list&t=open', ' dark')
        . $kpi('Wpłynęło w ' . mb_strtolower(pl_month((int)date('n'), true)), money($paidM), $lastPaid ? 'Ostatnio: ' . e(mb_strimwidth((string)($lastPaid['buyer']['name'] ?? ''), 0, 26, '…')) : 'Jeszcze nic', P . '?a=list&t=paid')
        . '</div>';
    $sales = '<section class="card hs"><div class="hf-h"><h2>Sprzedaż netto</h2>' . ($delta !== null ? '<span class="hs-d ' . ($delta >= 0 ? 'up' : 'down') . '">' . ($delta >= 0 ? '+' : '') . $delta . '% do poprzedniego miesiąca</span>' : '') . '</div>'
        . '<div class="hs-v">' . money($cur) . '<span class="mut"> w tym miesiącu</span></div><div class="hb-w">' . $bars . '</div></section>';
    $quick = '<div class="hq"><a class="btn" href="' . P . '?a=new">' . icon('plus') . ' Faktura</a><a class="btn ghost" href="' . P . '?a=books">' . icon('books') . ' Koszt</a></div>';
    $fxw = '';
    $fq = db()->query("SELECT i.currency, i.gross, i.buyer, i.client_id FROM invoices i WHERE i.currency IS NOT NULL AND i.currency != 'PLN' AND i.status IN ('issued', 'paid') ORDER BY i.issue_date DESC, i.id DESC")->fetchAll();
    $est = []; foreach ($fq as $r) { $key = ($r['client_id'] ?: $r['buyer']) . $r['currency']; if (isset($est[$key])) continue; $b = json_decode((string)$r['buyer'], true) ?: []; $est[$key] = ['cur' => $r['currency'], 'amt' => (int)$r['gross'], 'name' => (string)($b['name'] ?? 'Klient')]; }
    $fxCur = $est ? reset($est)['cur'] : 'USD';
    if ($r = nbp_rate($fxCur)) {
        $rows = ''; foreach (array_slice(array_filter($est, fn($x) => $x['cur'] === $fxCur), 0, 3) as $x) $rows .= '<li><span>Faktura ' . e(preg_replace('/,?\s*Inc\.?$/i', '', $x['name'])) . '<small>' . money($x['amt'], $fxCur) . '</small></span><b class="fxe" data-amt="' . $x['amt'] . '">≈ ' . money((int)round($x['amt'] * $r['rate'])) . '</b></li>';
        $fxw = '<section class="card hx"><div class="hf-h"><h2>Kurs ' . ($fxCur === 'USD' ? 'dolara' : e($fxCur)) . '</h2><span class="mut">NBP</span></div>'
            . '<div class="fxc" data-cur="' . e($fxCur) . '"><div class="fxc-h"><div><span class="fxc-k">1 ' . e($fxCur) . ' =</span><b class="fxc-v">' . number_format($r['rate'], 4, ',', '') . ' PLN</b><span class="fxc-d"></span></div>'
            . '<div class="fxc-t">' . implode('', array_map(fn($d, $l) => '<button type="button" data-d="' . $d . '"' . ($d === 30 ? ' class="on"' : '') . '>' . $l . '</button>', [7, 30, 180, 365], ['1T', '1M', '6M', '1R'])) . '</div></div>'
            . '<div class="fxc-g"><svg viewBox="0 0 600 170" preserveAspectRatio="none" aria-hidden="true"></svg><span class="fxc-tip"></span></div>'
            . ($rows ? '<ul class="fxc-e">' . $rows . '</ul><span class="fxc-n">Szacunek po dzisiejszym kursie. Na fakturze liczy się kurs z dnia roboczego przed wystawieniem.</span>' : '') . '</div></section>';
    }
    $body = '<div class="home"><div class="home-m">' . $focusHtml . $sales . '</div><div class="home-s">' . $kpis . $fxw . '</div></div>';
    $GLOBALS['pgcls'] = 'pg-home';
    page($hi . (setting('owner_first') !== '' ? ', ' . setting('owner_first') : ''), 'home', $body, pl_date($today) . ' · ' . ['niedziela', 'poniedziałek', 'wtorek', 'środa', 'czwartek', 'piątek', 'sobota'][(int)date('w')], $quick);
}

/** Powiadomienia: to samo, co przychodzi na telefon, zebrane w jednym miejscu. */
function view_notifs(): never {
    notif_migrate();
    $rows = db()->query('SELECT * FROM notifs ORDER BY id DESC LIMIT 100')->fetchAll();
    db()->exec('UPDATE notifs SET seen = 1 WHERE seen = 0');
    $ic = fn($t) => str_starts_with($t, 'mail') ? 'mail' : (str_starts_with($t, 'reply') ? 'send' : (in_array($t, ['tenders', 'jobs'], true) ? 'spark' : ($t === 'leads' ? 'target' : 'bell')));
    $li = ''; $day = '';
    foreach ($rows as $r) {
        $d = substr((string)$r['at'], 0, 10);
        if ($d !== $day) { $day = $d; $li .= '<li class="nt-d">' . ($d === today() ? 'Dziś' : ($d === date('Y-m-d', strtotime('-1 day')) ? 'Wczoraj' : pl_date($d))) . '</li>'; }
        $li .= '<li class="nt-i' . ((int)$r['seen'] ? '' : ' new') . '"><span class="hf-ic">' . icon($ic((string)$r['tag'])) . '</span><a class="hf-tx" href="' . e((string)$r['url']) . '"><b>' . e((string)$r['title']) . '</b><span>' . e((string)$r['body']) . '</span></a><span class="nt-t">' . date('H:i', strtotime((string)$r['at'])) . '</span></li>';
    }
    $push = '<section class="card pad sec"><div class="hrow" style="flex-wrap:wrap"><span class="mut" style="font-size:14px;flex:1;min-width:220px">Te same powiadomienia mogą przychodzić na telefon i Maca, także przy zablokowanym ekranie. Włącz je na każdym urządzeniu.</span><button type="button" class="btn ghost sm" data-pushon>' . icon('bell') . ' Włącz na tym urządzeniu</button></div></section>';
    $body = '<section class="card"><ul class="nt-l">' . ($li ?: '<li class="hf-empty">' . icon('bell') . '<b>Na razie cisza.</b><span>Tu zobaczysz nowe maile, otwarcia i wpłaty faktur, przypomnienia o płatnościach i księgowości.</span></li>') . '</ul></section>' . $push;
    page('Powiadomienia', 'notif', $body, 'Co się dzieje');
}
