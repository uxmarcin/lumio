<?php
// Panel faktur Lumio: faktury, przypomnienia o płatnościach, księgowość i poczta.
declare(strict_types=1);

require __DIR__ . '/lib/boot.php';
require __DIR__ . '/lib/doc.php';
require __DIR__ . '/lib/reminders.php';
require_once __DIR__ . '/lib/ksef.php';
require_once __DIR__ . '/lib/imap.php';
require_once __DIR__ . '/lib/smtp.php';
require_once __DIR__ . '/lib/sms.php';
require_once __DIR__ . '/lib/books.php';
require_once __DIR__ . '/lib/push.php';
require_once __DIR__ . '/lib/tfa.php';
require_once __DIR__ . '/lib/home.php';

if (($_GET['a'] ?? '') === 'sw') { header('Content-Type: application/javascript; charset=utf-8'); header('Cache-Control: no-cache'); readfile(__DIR__ . '/sw.js'); exit; }
security_headers();
header('Cache-Control: no-store');
start_session();

$a = (string)($_GET['a'] ?? 'home');
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
const P = '/panel';

// ---------- pierwsze uruchomienie i logowanie ----------
// ---------- zaproszenie: link od innej osoby z dostępem, hasło ustawia zaproszony ----------
if ($a === 'invite' && !user_id()) {
    $t = (string)($_GET['t'] ?? $_POST['t'] ?? '');
    $inv = $t !== '' ? invite_get($t) : null;
    if (!$inv) { flash('Zaproszenie wygasło albo zostało już użyte. Poproś o nowe.'); redirect(P); }
    if ($post) {
        check_csrf();
        $p1 = (string)($_POST['pass'] ?? '');
        if (mb_strlen($p1) < 10 || $p1 !== (string)($_POST['pass2'] ?? '')) { flash('Hasło musi mieć co najmniej 10 znaków i oba pola muszą się zgadzać.'); redirect(P . '?a=invite&t=' . $t); }
        $s = db()->prepare('SELECT id FROM users WHERE email = ?'); $s->execute([$inv['email']]); $uid = (int)$s->fetchColumn();
        if ($uid) db()->prepare('UPDATE users SET pass = ? WHERE id = ?')->execute([password_hash($p1, PASSWORD_DEFAULT), $uid]);
        else { db()->prepare('INSERT INTO users (email, pass, created) VALUES (?, ?, ?)')->execute([$inv['email'], password_hash($p1, PASSWORD_DEFAULT), now()]); $uid = (int)db()->lastInsertId(); }
        invite_drop($t);
        flash('Konto gotowe. Witaj w panelu.');
        finish_login($uid, true);
    }
    echo head('Załóż konto') . '<body><div class="auth"><form class="box" method="post" action="' . P . '?a=invite">'
        . '<img src="' . P . '/assets/logo-black.svg" alt="lumio agency" style="height:44px;width:auto;align-self:flex-start"><h1>Załóż konto</h1><p>Masz zaproszenie do panelu faktur Lumio. Ustaw hasło, a zalogujesz się adresem <b style="font-weight:600">' . e($inv['email']) . '</b>.</p>' . flash_html() . csrf_field()
        . '<input type="hidden" name="t" value="' . e($t) . '">'
        . '<label class="f">Hasło (min. 10 znaków)<input class="in" type="password" name="pass" minlength="10" autocomplete="new-password" required></label>'
        . '<label class="f">Powtórz hasło<input class="in" type="password" name="pass2" minlength="10" autocomplete="new-password" required></label>'
        . '<button class="btn">Załóż konto ' . icon('arrow') . '</button></form></div></body></html>';
    exit;
}
if (!has_users() || ($a === 'setup' && !user_id() && setting('setup_used') !== '1')) {
    if ($post && $a === 'setup') {
        check_csrf();
        $hash = @include __DIR__ . '/lib/setup-hash.php';
        $email = trim((string)($_POST['email'] ?? '')); $pass = (string)($_POST['pass'] ?? '');
        if (too_many_attempts()) { flash('Za dużo prób. Spróbuj za 15 minut.'); redirect(P . '?a=setup'); }
        if (!is_string($hash) || !password_verify(trim((string)($_POST['code'] ?? '')), $hash)) { note_attempt(); flash('Kod konfiguracji się nie zgadza.'); redirect(P . '?a=setup'); }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($pass) < 10) { flash('Podaj poprawny e-mail i hasło z co najmniej 10 znaków.'); redirect(P . '?a=setup'); }
        $s = db()->prepare('SELECT id FROM users WHERE email = ?'); $s->execute([$email]);
        if ($s->fetchColumn()) { flash('To konto już istnieje. Zaloguj się.'); redirect(P); }
        db()->prepare('INSERT INTO users (email, pass, created) VALUES (?, ?, ?)')->execute([$email, password_hash($pass, PASSWORD_DEFAULT), now()]);
        $nid = (int)db()->lastInsertId(); set_setting('setup_used', '1');
        session_regenerate_id(true); $_SESSION['uid'] = $nid; $_SESSION['gen'] = (int)setting('sess_gen_' . $nid);
        flash('Konto gotowe. Uzupełnij numer konta bankowego w ustawieniach.');
        redirect(P . '?a=settings');
    }
    auth_page('Pierwsze uruchomienie', 'Załóż konto do panelu faktur. Kod konfiguracji jest w wiadomości od Marcina.', 'setup', true);
}
if ($a === 'logout' && $post) { check_csrf(); $_SESSION = []; session_regenerate_id(true); redirect(P); }
// wylogowanie wszędzie: sesje starsze niż ostatnia zmiana hasła albo „wyloguj inne urządzenia” przestają działać
if (user_id() && (int)($_SESSION['gen'] ?? 0) < (int)setting('sess_gen_' . user_id())) { $_SESSION = []; session_regenerate_id(true); flash('Sesja wygasła, zaloguj się ponownie.'); redirect(P); }
function finish_login(int $uid, bool $remember): never {
    session_regenerate_id(true);
    unset($_SESSION['tfa_uid'], $_SESSION['tfa_rem'], $_SESSION['tfa_at']);
    $_SESSION['uid'] = $uid; $_SESSION['gen'] = (int)setting('sess_gen_' . $uid); $_SESSION['seen'] = time();
    if ($remember) remember_session();
    login_alert($uid);
    redirect(P);
}
function start_tfa(int $uid, bool $remember): never {
    session_regenerate_id(true);
    $_SESSION['tfa_uid'] = $uid; $_SESSION['tfa_rem'] = $remember ? 1 : 0; $_SESSION['tfa_at'] = time();
    redirect(P . '?a=tfa');
}
if (!user_id()) {
    if ($post && $a === 'login') {
        check_csrf();
        if (too_many_attempts()) { flash('Za dużo prób. Spróbuj za 15 minut.'); redirect(P); }
        $s = db()->prepare('SELECT * FROM users WHERE email = ?'); $s->execute([trim((string)($_POST['email'] ?? ''))]);
        $u = $s->fetch();
        if ($u && password_verify((string)($_POST['pass'] ?? ''), $u['pass'])) {
            if (password_needs_rehash($u['pass'], PASSWORD_DEFAULT)) db()->prepare('UPDATE users SET pass = ? WHERE id = ?')->execute([password_hash((string)$_POST['pass'], PASSWORD_DEFAULT), $u['id']]);
            if (tfa_on((int)$u['id'])) start_tfa((int)$u['id'], !empty($_POST['remember']));
            finish_login((int)$u['id'], !empty($_POST['remember']));
        }
        note_attempt(); flash('Nieprawidłowy e-mail lub hasło.'); redirect(P);
    }
    if ($post && $a === 'forgot') {
        check_csrf();
        if (too_many_attempts()) { flash('Za dużo prób. Spróbuj za 15 minut.'); redirect(P); }
        note_attempt();
        $sent = [];
        foreach (db()->query('SELECT id, email FROM users')->fetchAll() as $u) {
            $t = bin2hex(random_bytes(16));
            set_setting('reset_' . $u['id'], hash('sha256', $t) . '|' . (time() + 3600));
            $link = CV_SITE . '/panel?a=reset&u=' . $u['id'] . '&t=' . $t;
            [$sj, $h, $tx] = admin_mail('Logowanie do panelu faktur', 'Panel faktur · logowanie', 'Twój login:', 'Logujesz się adresem <b style="font-weight:500">' . e($u['email']) . '</b>. Jeśli nie pamiętasz też hasła, ustaw nowe przyciskiem poniżej. Link działa przez godzinę. Jeśli to nie Ty prosiłeś o tę wiadomość, po prostu ją zignoruj.', $link, $u['email']);
            $h = str_replace('Otwórz w panelu', 'Ustaw nowe hasło', $h); $tx = str_replace('Otwórz w panelu', 'Ustaw nowe hasło', $tx);
            if (send_mail([$u['email']], $sj, $h, $tx, [], false)) { [$l, $d] = explode('@', $u['email'], 2); $sent[] = mb_substr($l, 0, 2) . str_repeat('•', max(2, mb_strlen($l) - 2)) . '@' . $d; }
        }
        flash($sent ? 'Wysłaliśmy maila z loginem na adres konta: ' . implode(', ', $sent) . '. Sprawdź też spam.' : 'Nie udało się wysłać maila. Napisz do mnie, sprawdzę login na serwerze.');
        redirect(P);
    }
    if ($a === 'reset') {
        $uid = (int)($_GET['u'] ?? $_POST['u'] ?? 0); $t = (string)($_GET['t'] ?? $_POST['t'] ?? '');
        [$hh, $exp] = array_pad(explode('|', setting('reset_' . $uid)), 2, '0');
        $ok = $uid && $t !== '' && hash_equals($hh, hash('sha256', $t)) && (int)$exp > time();
        if (!$ok) { flash('Link do zmiany hasła wygasł albo jest nieprawidłowy. Poproś o nowy.'); redirect(P); }
        if ($post) {
            check_csrf();
            $p1 = (string)($_POST['pass'] ?? '');
            if (mb_strlen($p1) < 10 || $p1 !== (string)($_POST['pass2'] ?? '')) { flash('Hasło musi mieć co najmniej 10 znaków i oba pola muszą się zgadzać.'); redirect(P . '?a=reset&u=' . $uid . '&t=' . $t); }
            db()->prepare('UPDATE users SET pass = ? WHERE id = ?')->execute([password_hash($p1, PASSWORD_DEFAULT), $uid]);
            set_setting('reset_' . $uid, ''); set_setting('sess_gen_' . $uid, (string)time());
            flash('Nowe hasło zapisane.');
            if (tfa_on($uid)) start_tfa($uid, true);
            finish_login($uid, true);
        }
        echo head('Nowe hasło') . '<body><div class="auth"><form class="box" method="post" action="' . P . '?a=reset">'
            . '<img src="' . P . '/assets/logo-black.svg" alt="lumio agency" style="height:44px;width:auto;align-self:flex-start"><h1>Nowe hasło</h1><p>Ustaw nowe hasło do panelu faktur.</p>' . flash_html() . csrf_field()
            . '<input type="hidden" name="u" value="' . $uid . '"><input type="hidden" name="t" value="' . e($t) . '">'
            . '<label class="f">Nowe hasło (min. 10 znaków)<input class="in" type="password" name="pass" minlength="10" autocomplete="new-password" required></label>'
            . '<label class="f">Powtórz hasło<input class="in" type="password" name="pass2" minlength="10" autocomplete="new-password" required></label>'
            . '<button class="btn">Zapisz i zaloguj ' . icon('arrow') . '</button></form></div></body></html>';
        exit;
    }
    if ($a === 'tfa') {
        $uid = (int)($_SESSION['tfa_uid'] ?? 0);
        if (!$uid || time() - (int)($_SESSION['tfa_at'] ?? 0) > 300) { unset($_SESSION['tfa_uid']); flash('Zaloguj się jeszcze raz.'); redirect(P); }
        if ($post) {
            check_csrf();
            if (too_many_attempts()) { unset($_SESSION['tfa_uid']); flash('Za dużo prób. Spróbuj za 15 minut.'); redirect(P); }
            if (tfa_verify($uid, (string)($_POST['code'] ?? ''))) finish_login($uid, !empty($_SESSION['tfa_rem']));
            note_attempt(); flash('Kod się nie zgadza. Sprawdź aplikację i spróbuj jeszcze raz.'); redirect(P . '?a=tfa');
        }
        echo head('Kod logowania') . '<body><div class="auth"><form class="box" method="post" action="' . P . '?a=tfa">'
            . '<img src="' . P . '/assets/logo-black.svg" alt="lumio agency" style="height:44px;width:auto;align-self:flex-start"><h1>Kod logowania</h1><p>Wpisz 6 cyfr z aplikacji do kodów (np. Google Authenticator, 1Password, Hasła na iPhonie). Możesz też użyć kodu zapasowego.</p>' . flash_html() . csrf_field()
            . '<label class="f">Kod<input class="in" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="11" autofocus required style="font-size:22px;letter-spacing:.2em"></label>'
            . '<button class="btn">Zaloguj się ' . icon('arrow') . '</button><a class="link forgot" href="' . P . '">Wróć do logowania</a></form></div></body></html>';
        exit;
    }
    auth_page('Faktury', 'Zaloguj się do panelu Lumio.', 'login', false);
}

// ---------- skrzynka: główna albo druga ----------
if (in_array($a, ['inbox', 'mail', 'compose', 'mail_att', 'mail_send', 'mail_delete', 'mail_unseen', 'mail_settings', 'mail_check'], true)) {
    // skrzynka: domyślnie główna, potem ta, którą ostatnio wybrałeś
    $acc = (string)($_GET['acc'] ?? $_POST['acc'] ?? ($a === 'inbox' ? ($_SESSION['acc'] ?? 'f') : 'f'));
    mail_acc($acc); if ($a === 'inbox' && mail_accounts()['k']['on'] === false && mail_acc() === 'k' && !isset($_GET['acc'])) mail_acc('f');
    if ($a === 'inbox') $_SESSION['acc'] = mail_acc();
}
function aq(): string { return '&acc=' . mail_acc(); }
function acc_field(): string { return '<input type="hidden" name="acc" value="' . mail_acc() . '">'; }
function mail_accounts(): array {
    $o = []; $cur = mail_acc();
    foreach (['f' => 'Poczta', 'k' => 'Druga skrzynka'] as $k => $l) { mail_acc($k); $o[$k] = ['label' => $l, 'user' => setting('imap_user'), 'on' => inbox_enabled(), 'unseen' => (int)setting('imap_unseen')]; }
    mail_acc($cur); return $o;
}
function unseen_total(): int { $n = 0; foreach (mail_accounts() as $x) if ($x['on']) $n += $x['unseen']; return $n; }

// ---------- akcje POST ----------
if ($post) {
    check_csrf();
    $id = (int)($_POST['id'] ?? 0);
    switch ($a) {
        case 'push_sub':
            push_migrate(); header('Content-Type: application/json');
            $ep = (string)($_POST['endpoint'] ?? '');
            if (!preg_match('#^https://#', $ep) || ($_POST['p256dh'] ?? '') === '' || ($_POST['auth'] ?? '') === '') { echo '{"ok":false}'; exit; }
            db()->prepare('INSERT INTO push_subs (endpoint, p256dh, auth, ua, created) VALUES (?,?,?,?,?) ON CONFLICT(endpoint) DO UPDATE SET p256dh = excluded.p256dh, auth = excluded.auth')
                ->execute([$ep, (string)$_POST['p256dh'], (string)$_POST['auth'], mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 200), now()]);
            push_mail_check();
            echo '{"ok":true}'; exit;
        case 'push_unsub':
            push_migrate(); db()->prepare('DELETE FROM push_subs WHERE endpoint = ?')->execute([(string)($_POST['endpoint'] ?? '')]);
            header('Content-Type: application/json'); echo '{"ok":true}'; exit;
        case 'push_test':
            $n = push_send('Panel Lumio', 'Powiadomienia działają. Tak zobaczysz nowe maile i otwarte faktury.', '/panel', 'test');
            flash($n ? 'Wysłaliśmy testowe powiadomienie na ' . $n . ' ' . plural($n, 'urządzenie', 'urządzenia', 'urządzeń') . '.' : '!Brak urządzeń z włączonymi powiadomieniami.');
            redirect(P . '?a=settings#push');
        case 'books_upload': case 'cost_to_sale': case 'cost_delete': case 'cost_edit': case 'books_ksef': case 'books_send': case 'books_att': case 'cost_manual': case 'books_tax': case 'books_settings': books_post($a);
        case 'duplicate':
            $src = must_invoice($id); $t = today(); $term = (int)($src['term_days'] ?? 7);
            $f = ['client_id' => $src['client_id'], 'buyer' => json_encode($src['buyer'], JSON_UNESCAPED_UNICODE), 'issue_date' => $t, 'sale_date' => $t, 'due_date' => date('Y-m-d', strtotime($t . " +$term days")), 'term_days' => $term,
                'place' => $src['place'], 'items' => json_encode($src['items'], JSON_UNESCAPED_UNICODE), 'book_ym' => substr($t, 0, 7), 'currency' => $src['currency'] ?? 'PLN', 'lang' => $src['lang'] ?? 'pl', 'recurring' => (int)($src['recurring'] ?? 0),
                'net' => $src['net'], 'vat' => $src['vat'], 'gross' => $src['gross'], 'notes' => $src['notes'], 'reminders' => (int)$src['reminders'], 'proforma' => 0, 'created' => now(), 'updated' => now()];
            db()->prepare('INSERT INTO invoices (' . implode(', ', array_keys($f)) . ') VALUES (:' . implode(', :', array_keys($f)) . ')')->execute($f);
            $nid = (int)db()->lastInsertId(); log_event($nid, 'create', 'Szkic na podstawie ' . ($src['number'] ?: 'szkicu'));
            flash('Gotowy szkic na podstawie ' . ($src['number'] ?: 'faktury') . '. Sprawdź daty i kwoty, potem wystaw.'); redirect(P . '?a=edit&id=' . $nid);
        case 'proforma_convert':
            $inv = must_invoice($id); if ($inv['status'] !== 'draft') redirect(P . '?a=view&id=' . $id);
            db()->prepare('UPDATE invoices SET proforma = 0, updated = ? WHERE id = ?')->execute([now(), $id]); log_event($id, 'edit', 'Proforma zamieniona na szkic faktury');
            flash('Proforma jest teraz szkicem faktury. Sprawdź dane i wystaw.'); redirect(P . '?a=edit&id=' . $id);
        case 'save':
            $act = (string)($_POST['act'] ?? 'draft');
            [$id, $err] = save_invoice($id ?: null, $_POST, $act);
            if ($err) { flash('!' . $err); $_SESSION['form'] = $_POST; redirect(P . '?a=' . ($id ? 'edit&id=' . $id : 'new')); }
            unset($_SESSION['form']);
            redirect(P . '?a=view&id=' . $id);
        case 'preview_mail':
            $inv = must_invoice($id);
            $kind = in_array($_POST['kind'] ?? '', ['new', 'manual', 'overdue', 'block', 'w1', 'w2'], true) ? (string)$_POST['kind'] : 'manual';
            $to = trim((string)($_POST['to'] ?? '')) ?: (setting('mail_reply') ?: setting('imap_user'));
            if (!empty($_POST['blk'])) { $inv['block_from'] = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST['block_from'] ?? '')) ? (string)$_POST['block_from'] : today(); $inv['block_what'] = trim(mb_substr((string)($_POST['block_what'] ?? ''), 0, 80)); }
            [$sj, $h, $t] = invoice_mail($inv, $kind);
            $att = in_array($kind, ['new', 'overdue', 'w1', 'w2'], true) ? [invoice_pdf_name($inv) => invoice_pdf($inv)] : [];
            $ok = send_mail([$to], '[Podgląd] ' . $sj, $h, $t, $att, false);
            if ($ok) log_event($id, 'preview', 'Podgląd maila („' . $sj . '”) wysłany na ' . $to);
            flash($ok ? 'Podgląd wysłany na ' . $to . '. Klient nic nie dostał.' : '!Nie udało się wysłać podglądu: ' . mail_last_error());
            redirect(P . '?a=view&id=' . $id);
        case 'inv_email': // zmiana adresu klienta na fakturze bez wysyłania czegokolwiek
            $inv = must_invoice($id); $em = trim((string)($_POST['email'] ?? ''));
            if (!filter_var($em, FILTER_VALIDATE_EMAIL)) { flash('!Ten adres e-mail wygląda na niepoprawny.'); redirect(P . '?a=view&id=' . $id); }
            $b = $inv['buyer']; $b['email'] = $em;
            db()->prepare('UPDATE invoices SET buyer = ?, updated = ? WHERE id = ?')->execute([json_encode($b, JSON_UNESCAPED_UNICODE), now(), $id]);
            if ($inv['client_id']) db()->prepare('UPDATE clients SET email = ?, updated = ? WHERE id = ?')->execute([$em, now(), $inv['client_id']]);
            log_event($id, 'edit', 'Adres e-mail klienta: ' . $em); flash('Zapisano adres ' . $em . '.'); redirect(P . '?a=view&id=' . $id);
        case 'set_email':
            $inv = must_invoice($id);
            $em = trim((string)($_POST['email'] ?? ''));
            if (!filter_var($em, FILTER_VALIDATE_EMAIL)) { flash('!Ten adres e-mail wygląda na niepoprawny.'); redirect(P . '?a=view&id=' . $id); }
            $b = $inv['buyer']; $b['email'] = $em;
            db()->prepare('UPDATE invoices SET buyer = ?, updated = ? WHERE id = ?')->execute([json_encode($b, JSON_UNESCAPED_UNICODE), now(), $id]);
            if (!empty($_POST['save_client']) && $inv['client_id']) db()->prepare('UPDATE clients SET email = ?, updated = ? WHERE id = ?')->execute([$em, now(), $inv['client_id']]);
            log_event($id, 'edit', 'Dodano e-mail klienta: ' . $em);
            if (($_POST['next'] ?? '') === 'remind') { $a = 'remind'; goto remind; }
            goto send;
        case 'send':
            send:
            $inv = must_invoice($id);
            if ($inv['status'] !== 'issued' && $inv['status'] !== 'paid') { flash('!Najpierw wystaw fakturę.'); redirect(P . '?a=view&id=' . $id); }
            if (trim((string)($inv['buyer']['email'] ?? '')) === '') { flash('!Dodaj e-mail klienta, żeby wysłać fakturę.'); redirect(P . '?a=edit&id=' . $id); }
            if (ksef_required($inv)) { $kr = ksef_try($inv); if ($kr['state'] !== 'accepted') { flash('!' . $kr['msg'] . ' Mail do klienta wyślemy, gdy KSeF nada numer.'); redirect(P . '?a=view&id=' . $id); } $inv = invoice_by_id($id); }
            if (send_invoice_mail($inv, 'new')) {
                db()->prepare('UPDATE invoices SET sent_at = COALESCE(sent_at, ?), updated = ? WHERE id = ?')->execute([now(), now(), $id]);
                flash('Faktura wysłana do ' . $inv['buyer']['email'] . '.');
            } else flash('!Nie udało się wysłać maila. Spróbuj ponownie za chwilę.');
            redirect(P . '?a=view&id=' . $id);
        case 'demand': // ręczne wezwanie, opcjonalnie z blokadą usług od wybranej daty
            $inv = must_invoice($id); if ($inv['status'] !== 'issued') redirect(P . '?a=view&id=' . $id);
            $dk = in_array($_POST['kind'] ?? '', ['overdue', 'w1', 'w2'], true) ? (string)$_POST['kind'] : 'w1';
            if (!empty($_POST['blk'])) {
                $bf = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_POST['block_from'] ?? '')) ? (string)$_POST['block_from'] : today();
                $bw = trim(mb_substr((string)($_POST['block_what'] ?? ''), 0, 80));
                db()->prepare('UPDATE invoices SET block_from = ?, block_what = ?, updated = ? WHERE id = ?')->execute([$bf, $bw, now(), $id]);
                $inv['block_from'] = $bf; $inv['block_what'] = $bw;
            } else { db()->prepare('UPDATE invoices SET block_from = NULL, block_what = NULL WHERE id = ?')->execute([$id]); $inv['block_from'] = null; }
            $ok = send_invoice_mail($inv, $dk);
            if ($ok) log_event($id, 'manual', reminder_label($dk) . (!empty($inv['block_from']) ? ', blokada ' . inv_block_label($inv) . ' od ' . pl_date((string)$inv['block_from']) : '') . ' (wysłane ręcznie)');
            flash($ok ? reminder_label($dk) . ' wysłane do ' . trim((string)($inv['buyer']['email'] ?? '')) . '.' : '!Nie udało się wysłać: ' . mail_last_error());
            redirect(P . '?a=view&id=' . $id);
        case 'remind':
            remind:
            $inv = must_invoice($id);
            if ($inv['status'] !== 'issued') redirect(P . '?a=view&id=' . $id);
            $rk = in_array($_POST['kind'] ?? '', ['overdue', 'w1', 'w2'], true) ? (string)$_POST['kind'] : 'manual';
            $ok = send_invoice_mail($inv, $rk);
            if ($ok) log_event($id, 'manual', reminder_label($rk) . ($rk === 'manual' ? '' : ' (wysłane ręcznie)'));
            $sr = sms_invoice($inv, 'manual');
            flash(($ok ? '' : '!') . ($ok ? 'Przypomnienie wysłane mailem.' : 'Nie udało się wysłać maila z przypomnieniem.') . ($sr ? ' ' . $sr[1] . '.' : ''));
            redirect(P . '?a=view&id=' . $id);
        case 'paid':
            $inv = must_invoice($id);
            $d = (string)($_POST['paid_date'] ?? today()); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) $d = today();
            $amt = to_cents((string)($_POST['paid_amount'] ?? '')) ?: (int)$inv['gross'];
            db()->prepare("UPDATE invoices SET status = 'paid', paid_at = ?, paid_amount = ?, paid_method = ?, updated = ? WHERE id = ?")->execute([$d . ' 12:00:00', $amt, 'przelew', now(), $id]);
            log_event($id, 'paid', 'Oznaczona jako opłacona: ' . money($amt, $inv['currency'] ?? 'PLN') . ', ' . pl_date($d));
            flash('Faktura ' . $inv['number'] . ' oznaczona jako opłacona.');
            redirect(P . '?a=view&id=' . $id);
        case 'unpaid':
            must_invoice($id);
            db()->prepare("UPDATE invoices SET status = 'issued', paid_at = NULL, paid_amount = NULL, paid_method = NULL, declared_at = NULL, updated = ? WHERE id = ?")->execute([now(), $id]);
            log_event($id, 'edit', 'Cofnięto oznaczenie wpłaty');
            redirect(P . '?a=view&id=' . $id);
        case 'undeclare':
            must_invoice($id);
            db()->prepare('UPDATE invoices SET declared_at = NULL, updated = ? WHERE id = ?')->execute([now(), $id]);
            log_event($id, 'edit', 'Wpłata nie dotarła, przypomnienia wznowione');
            redirect(P . '?a=view&id=' . $id);
        case 'cancel':
            $inv = must_invoice($id);
            db()->prepare("UPDATE invoices SET status = 'cancelled', updated = ? WHERE id = ?")->execute([now(), $id]);
            log_event($id, 'edit', 'Faktura anulowana');
            flash('Faktura ' . $inv['number'] . ' anulowana. Przypomnienia wyłączone.');
            redirect(P . '?a=view&id=' . $id);
        case 'delete':
            $inv = must_invoice($id);
            if ($inv['status'] === 'draft' || can_delete($inv)) {
                $ostatni = $inv['status'] === 'draft' || is_last_number($inv);
                foreach (['events', 'reminders'] as $t) db()->prepare("DELETE FROM $t WHERE invoice_id = ?")->execute([$id]);
                db()->prepare('DELETE FROM invoices WHERE id = ?')->execute([$id]);
                flash($inv['status'] === 'draft' ? (!empty($inv['proforma']) ? 'Proforma usunięta.' : 'Szkic usunięty.') : 'Faktura ' . $inv['number'] . ' usunięta. ' . ($ostatni ? 'Ten numer wróci do użycia.' : 'W numeracji zostanie luka.'));
            }
            redirect(P . '?a=list');
        case 'ksef_send':
            $inv = must_invoice($id);
            if (!in_array($inv['status'], ['issued', 'paid'], true) || ($inv['ksef_state'] ?? '') === 'accepted' || !empty($inv['ksef'])) redirect(P . '?a=view&id=' . $id);
            $kr = ksef_try($inv);
            flash(($kr['state'] === 'accepted' ? '' : ($kr['state'] === 'pending' ? '' : '!')) . $kr['msg']);
            redirect(P . '?a=view&id=' . $id);
        case 'ksef_poll':
            $inv = must_invoice($id);
            try { $kr = ksef_poll($id, 3); flash(($kr['state'] === 'rejected' ? '!' : '') . $kr['msg']); } catch (Throwable $e) { flash('!' . $e->getMessage()); }
            redirect(P . '?a=view&id=' . $id);
        case 'ksef_check':
            try { flash(ksef_check()); } catch (Throwable $e) { flash('!' . $e->getMessage()); }
            redirect(P . '?a=settings#ksef');
        case 'ksef_xml':
            $inv = must_invoice($id);
            try { $xml = ksef_xml($inv); } catch (Throwable $e) { flash('!' . $e->getMessage()); redirect(P . '?a=view&id=' . $id); }
            $f = CV_DATA . '/ksef-' . $id . '.xml';
            header('Content-Type: application/xml; charset=utf-8');
            header('Content-Disposition: attachment; filename="' . str_replace('.pdf', '.xml', invoice_pdf_name($inv)) . '"');
            echo is_file($f) && ($inv['ksef_state'] ?? '') !== '' ? file_get_contents($f) : $xml; exit;
        case 'ksef':
            must_invoice($id);
            $k = trim(mb_substr((string)($_POST['ksef'] ?? ''), 0, 80));
            db()->prepare('UPDATE invoices SET ksef = ?, updated = ? WHERE id = ?')->execute([$k !== '' ? $k : null, now(), $id]);
            if ($k !== '') log_event($id, 'edit', 'Numer KSeF: ' . $k);
            flash('Zapisano numer KSeF.');
            redirect(P . '?a=view&id=' . $id);
        case 'auto':
            must_invoice($id);
            $on = !empty($_POST['on']) ? 1 : 0;
            db()->prepare('UPDATE invoices SET reminders = ?, updated = ? WHERE id = ?')->execute([$on, now(), $id]);
            log_event($id, 'edit', $on ? 'Automatyczne przypomnienia włączone' : 'Automatyczne przypomnienia wyłączone');
            flash($on ? 'Przypomnienia i wezwania do zapłaty włączone dla tej faktury.' : 'Wyłączone. Do tej faktury nie wyślemy już przypomnień ani wezwań do zapłaty.');
            $back = (string)($_POST['back'] ?? '');
            redirect(str_starts_with($back, P . '?a=list') ? $back : P . '?a=view&id=' . $id);
        case 'client_save':
            $c = client_from($_POST);
            if ($c['name'] === '') { flash('!Podaj nazwę klienta.'); redirect(P . '?a=clients'); }
            if ($id) db()->prepare('UPDATE clients SET nip=?, name=?, addr1=?, addr2=?, country=?, phone=?, email=?, cc=?, updated=? WHERE id=?')->execute([$c['nip'], $c['name'], $c['addr1'], $c['addr2'], $c['country'], $c['phone'], $c['email'], $c['cc'], now(), $id]);
            else db()->prepare('INSERT INTO clients (nip, name, addr1, addr2, country, phone, email, cc, created, updated) VALUES (?,?,?,?,?,?,?,?,?,?)')->execute([$c['nip'], $c['name'], $c['addr1'], $c['addr2'], $c['country'], $c['phone'], $c['email'], $c['cc'], now(), now()]);
            $cid = $id ?: (int)db()->lastInsertId();
            $web = mb_substr(trim((string)($_POST['website'] ?? '')), 0, 200); $oldWeb = $id ? (string)db()->query('SELECT website FROM clients WHERE id = ' . (int)$id)->fetchColumn() : '';
            if (isset($_POST['website'])) db()->prepare('UPDATE clients SET website = ?' . ($web !== $oldWeb ? ', logo = NULL, logo_at = NULL' : '') . ' WHERE id = ?')->execute([$web, $cid]);
            db()->prepare('UPDATE clients SET no_remind = ?, auto_paid = ?, no_mail = ?, no_ksef = ? WHERE id = ?')->execute([!empty($_POST['no_remind']) ? 1 : 0, !empty($_POST['auto_paid']) ? 1 : 0, !empty($_POST['no_mail']) ? 1 : 0, !empty($_POST['no_ksef']) ? 1 : 0, $cid]);
            if (!empty($_POST['no_ksef'])) db()->prepare("UPDATE invoices SET ksef_state = 'skip' WHERE client_id = ? AND (ksef IS NULL OR ksef = '')")->execute([$cid]);
            if (!empty($_POST['no_remind'])) db()->prepare("UPDATE invoices SET reminders = 0 WHERE client_id = ? AND status = 'issued'")->execute([$cid]);
            if (isset($_POST['block_svc'])) db()->prepare('UPDATE clients SET block_svc = ? WHERE id = ?')->execute([trim(mb_substr((string)$_POST['block_svc'], 0, 80)), $cid]);
            flash('Klient zapisany.');
            redirect(P . '?a=clients');
        case 'client_delete':
            $n = db()->prepare('SELECT COUNT(*) FROM invoices WHERE client_id = ?'); $n->execute([$id]);
            if ((int)$n->fetchColumn() > 0) { flash('!Ten klient ma faktury, więc zostaje na liście.'); redirect(P . '?a=clients'); }
            db()->prepare('DELETE FROM clients WHERE id = ?')->execute([$id]);
            flash('Klient usunięty.');
            redirect(P . '?a=clients');
        case 'settings_save':
            $keys = ['owner_name', 'owner_first', 'seller_name', 'seller_addr1', 'seller_addr2', 'seller_nip', 'seller_email', 'seller_phone', 'bank_name', 'bank_account', 'bank_swift', 'place', 'term_days', 'mail_from', 'mail_reply', 'r_before_days', 'r_w1_days', 'r_w2_days', 'interest_rate', 'footer_note'];
            foreach ($keys as $k) if (isset($_POST[$k])) set_setting($k, trim(mb_substr((string)$_POST[$k], 0, 300)));
            if (!empty($_POST['_main'])) foreach (['mail_copy', 'r_before_on', 'r_due_on', 'r_w1_on', 'r_w2_on', 'notify_open', 'block_on'] as $k) set_setting($k, !empty($_POST[$k]) ? '1' : '0');
            if (!empty($_POST['_ksef'])) set_setting('ksef_auto', !empty($_POST['ksef_auto']) ? '1' : '0');
            if (isset(KSEF_ENV[(string)($_POST['ksef_env'] ?? '')]) && $_POST['ksef_env'] !== setting('ksef_env')) { set_setting('ksef_env', (string)$_POST['ksef_env']); set_setting('ksef_session', ''); }
            if (isset($_POST['zw_basis'])) set_setting('zw_basis', trim(mb_substr((string)$_POST['zw_basis'], 0, 200)));
            $tok = trim((string)($_POST['ksef_token'] ?? ''));
            if ($tok !== '') { set_setting('ksef_token', $tok); set_setting('ksef_session', ''); }
            if (!empty($_POST['ksef_token_clear'])) { set_setting('ksef_token', ''); set_setting('ksef_session', ''); }
            $nipIn = nip_digits((string)($_POST['seller_nip'] ?? ''));
            if ($nipIn !== '' && strlen($nipIn) !== 10) { flash('!NIP powinien mieć 10 cyfr. Sprawdź go jeszcze raz.'); redirect(P . '?a=settings'); }
            $acc = nrb_digits((string)($_POST['bank_account'] ?? ''));
            if ($acc !== '' && strlen($acc) !== 26) { flash('!Numer konta powinien mieć 26 cyfr. Sprawdź go jeszcze raz.'); redirect(P . '?a=settings'); }
            $ns = (int)($_POST['next_seq'] ?? 0);
            if ($ns > 0) { set_setting('next_seq', (string)$ns); set_setting('next_seq_ym', date('Y-m')); }
            flash('Ustawienia zapisane.');
            redirect(P . '?a=settings');
        case 'password':
            $s = db()->prepare('SELECT pass FROM users WHERE id = ?'); $s->execute([user_id()]);
            $new = (string)($_POST['new'] ?? '');
            if (!password_verify((string)($_POST['old'] ?? ''), (string)$s->fetchColumn())) { flash('!Obecne hasło się nie zgadza.'); redirect(P . '?a=settings'); }
            if (mb_strlen($new) < 10) { flash('!Nowe hasło musi mieć co najmniej 10 znaków.'); redirect(P . '?a=settings'); }
            db()->prepare('UPDATE users SET pass = ? WHERE id = ?')->execute([password_hash($new, PASSWORD_DEFAULT), user_id()]);
            set_setting('sess_gen_' . user_id(), (string)time()); $_SESSION['gen'] = time(); session_regenerate_id(true);
            flash('Hasło zmienione. Inne urządzenia zostały wylogowane.');
            redirect(P . '?a=settings');
        case 'user_invite':
            $em = mb_strtolower(trim((string)($_POST['email'] ?? '')));
            if (!filter_var($em, FILTER_VALIDATE_EMAIL)) { flash('!Podaj poprawny adres e-mail.'); redirect(P . '?a=settings#dostep'); }
            $link = invite_new($em);
            $_SESSION['invite_link'] = [$em, $link];
            [$sj, $h, $tx] = admin_mail('Zaproszenie do panelu faktur Lumio', 'Panel faktur · zaproszenie', 'Masz dostęp do panelu', 'Ustaw hasło przyciskiem poniżej. Zalogujesz się adresem <b style="font-weight:500">' . e($em) . '</b>. Link działa przez 7 dni i można go użyć raz.', $link);
            $h = str_replace('Otwórz w panelu', 'Ustaw hasło', $h); $tx = str_replace('Otwórz w panelu', 'Ustaw hasło', $tx);
            $ok = false; try { $ok = send_mail([$em], $sj, $h, $tx, [], false); } catch (Throwable $e) {}
            flash($ok ? 'Zaproszenie wysłane na ' . $em . '. Link jest też poniżej.' : 'Poczta jeszcze nie działa, więc skopiuj link poniżej i wyślij go sam.');
            redirect(P . '?a=settings#dostep');
        case 'user_remove':
            $rid = (int)($_POST['uid'] ?? 0);
            if ($rid === user_id()) { flash('!Nie możesz usunąć własnego konta.'); redirect(P . '?a=settings#dostep'); }
            db()->prepare('DELETE FROM users WHERE id = ?')->execute([$rid]); set_setting('sess_gen_' . $rid, (string)time());
            flash('Dostęp usunięty.'); redirect(P . '?a=settings#dostep');
        case 'invite_cancel':
            set_setting('invite_' . preg_replace('/[^a-f0-9]/', '', (string)($_POST['h'] ?? '')), ''); flash('Zaproszenie anulowane.'); redirect(P . '?a=settings#dostep');
        case 'logout_all':
            set_setting('sess_gen_' . user_id(), (string)time()); $_SESSION['gen'] = time(); session_regenerate_id(true); remember_cookie();
            flash('Wylogowane ze wszystkich innych urządzeń.'); redirect(P . '?a=settings#bezp');
        case 'tfa_start':
            $_SESSION['tfa_new'] = b32_enc(random_bytes(20)); redirect(P . '?a=settings#bezp');
        case 'tfa_enable':
            $sec = (string)($_SESSION['tfa_new'] ?? '');
            if ($sec === '' || !totp_check(user_id(), $sec, (string)($_POST['code'] ?? ''))) { flash('!Kod się nie zgadza. Zeskanuj kod QR jeszcze raz i wpisz aktualne 6 cyfr.'); redirect(P . '?a=settings#bezp'); }
            set_setting('totp_' . user_id(), $sec); unset($_SESSION['tfa_new']);
            $_SESSION['tfa_codes'] = tfa_new_backup(user_id());
            flash('Logowanie dwuetapowe włączone. Zapisz kody zapasowe poniżej.'); redirect(P . '?a=settings#bezp');
        case 'tfa_disable':
            $s = db()->prepare('SELECT pass FROM users WHERE id = ?'); $s->execute([user_id()]);
            if (!password_verify((string)($_POST['pass'] ?? ''), (string)$s->fetchColumn()) || !tfa_verify(user_id(), (string)($_POST['code'] ?? ''))) { flash('!Hasło albo kod się nie zgadza.'); redirect(P . '?a=settings#bezp'); }
            set_setting('totp_' . user_id(), ''); set_setting('totp_backup_' . user_id(), '');
            flash('Logowanie dwuetapowe wyłączone.'); redirect(P . '?a=settings#bezp');
        case 'tfa_codes':
            $_SESSION['tfa_codes'] = tfa_new_backup(user_id()); flash('Nowe kody zapasowe gotowe, stare przestały działać.'); redirect(P . '?a=settings#bezp');
        case 'sms_settings':
            foreach (['sms_from', 'sms_api'] as $k) if (isset($_POST[$k])) set_setting($k, trim(mb_substr((string)$_POST[$k], 0, 60)));
            if (trim((string)($_POST['sms_token'] ?? '')) !== '') set_setting('sms_token', trim((string)$_POST['sms_token']));
            if (!empty($_POST['sms_token_clear'])) set_setting('sms_token', '');
            foreach (['sms_on', 'sms_before', 'sms_due', 'sms_w1', 'sms_w2', 'sms_manual'] as $k) set_setting($k, !empty($_POST[$k]) ? '1' : '0');
            flash('Ustawienia SMS zapisane.');
            redirect(P . '?a=settings#sms');
        case 'sms_test':
            [$ok, $msg] = sms_send((string)($_POST['to'] ?? ''), 'Lumio: test SMS z panelu faktur. Jesli to czytasz, przypomnienia SMS dzialaja.');
            flash(($ok ? '' : '!') . $msg);
            redirect(P . '?a=settings#sms');
        case 'mail_settings':
            $isK = mail_acc() === 'k';
            foreach (($isK ? ['imap_user'] : ['imap_user', 'imap_host', 'imap_port', 'smtp_host', 'smtp_port']) as $k) if (isset($_POST[$k])) set_setting($k, trim(mb_substr((string)$_POST[$k], 0, 200)));
            $pw = (string)($_POST['imap_pass'] ?? '');
            if ($pw !== '') set_setting('imap_pass', $pw);
            if (!empty($_POST['imap_pass_clear'])) set_setting('imap_pass', '');
            if (!$isK) set_setting('smtp_on', !empty($_POST['smtp_on']) ? '1' : '0');
            set_setting('imap_sent', ''); set_setting('imap_trash', '');
            flash('Ustawienia poczty ' . setting('imap_user') . ' zapisane.');
            redirect(P . '?a=settings#' . ($isK ? 'kontakt' : 'poczta'));
        case 'mail_swap': // zamiana skrzynki głównej (wysyłkowej) z drugą, razem z zapisanym hasłem
            $pdo = db(); $get = $pdo->prepare('SELECT v FROM settings WHERE k = ?'); $put = $pdo->prepare('INSERT INTO settings (k, v) VALUES (?, ?) ON CONFLICT(k) DO UPDATE SET v = excluded.v');
            foreach (ACC_KEYS as $k) { $get->execute([$k]); $a1 = $get->fetchColumn(); $get->execute(['k_' . $k]); $a2 = $get->fetchColumn(); $put->execute([$k, $a2 === false ? '' : (string)$a2]); $put->execute(['k_' . $k, $a1 === false ? '' : (string)$a1]); }
            mail_acc('f'); flash('Zamienione. Teraz faktury i przypomnienia wychodzą z ' . (string)($pdo->query("SELECT v FROM settings WHERE k = 'imap_user'")->fetchColumn() ?: '?') . '.');
            redirect(P . '?a=settings#poczta');
        case 'mail_check':
            try {
                $im = imap_open_box(); $n = $im->select('INBOX'); sent_box($im); unset($im);
                $msg = 'Skrzynka działa: ' . $n . ' ' . plural($n, 'wiadomość', 'wiadomości', 'wiadomości') . ' w odebranych.';
                try { smtp_check(); $msg .= ' Wysyłka przez SMTP też działa.'; } catch (Throwable $e) { $msg .= ' Ale wysyłka SMTP: ' . $e->getMessage(); }
                flash($msg);
            } catch (Throwable $e) { flash('!' . $e->getMessage()); }
            redirect(P . '?a=settings#' . (mail_acc() === 'k' ? 'kontakt' : 'poczta'));
        case 'mail_send':
            $to = array_filter(preg_split('/[\s,;]+/', (string)($_POST['to'] ?? '')) ?: []);
            $subj = trim((string)($_POST['subject'] ?? '')); $txt = trim((string)($_POST['body'] ?? ''));
            if (!$to || $subj === '' || $txt === '') { flash('!Uzupełnij adresata, temat i treść.'); redirect($_SERVER['HTTP_REFERER'] ?? P . '?a=inbox'); }
            $quote = trim((string)($_POST['quote'] ?? ''));
            $html = mail_layout($subj, mb_substr($txt, 0, 120), m_text(nl2br(e($txt)), 44) . ($quote !== '' ? m_quote($quote) : '') . m_sign());
            $att = [];
            if (!empty($_POST['inv']) && ($ai = invoice_by_id((int)$_POST['inv'])) && $ai['status'] !== 'draft') $att[invoice_pdf_name($ai)] = invoice_pdf($ai);
            $ok = send_mail($to, $subj, $html, $txt . ($quote !== '' ? "\n\n" . preg_replace('/^/m', '> ', $quote) : ''), $att, false, ['In-Reply-To' => (string)($_POST['irt'] ?? ''), 'References' => trim((string)($_POST['refs'] ?? '') . ' ' . (string)($_POST['irt'] ?? ''))]);
            flash($ok ? 'Wiadomość wysłana do ' . implode(', ', $to) . '.' : '!Nie udało się wysłać: ' . mail_last_error());
            redirect(P . '?a=inbox' . aq());
        case 'mail_delete':
            $box = ($_POST['box'] ?? '') === 'sent' ? 'sent' : 'INBOX';
            $uids = array_values(array_filter(array_map('intval', (array)($_POST['uids'] ?? [$_POST['uid'] ?? 0]))));
            try { $im = imap_open_box(); $im->select(real_box($im, $box)); $im->trash($uids, trash_box($im)); if ($box === 'INBOX') set_setting('imap_unseen', (string)count($im->uids('UNSEEN'))); flash(count($uids) === 1 ? 'Wiadomość przeniesiona do kosza.' : 'Przeniesiono do kosza: ' . count($uids) . '.'); }
            catch (Throwable $e) { flash('!' . $e->getMessage()); }
            redirect(P . '?a=inbox&box=' . $box . aq());
        case 'mail_unseen':
            try { $im = imap_open_box(); $im->select(real_box($im, (string)($_POST['box'] ?? 'INBOX'))); $im->flag((int)($_POST['uid'] ?? 0), '\\Seen', false); } catch (Throwable $e) { flash('!' . $e->getMessage()); }
            redirect(P . '?a=inbox' . aq());
        case 'testmail':
            [$sj, $h, $t] = admin_mail('Test maila z panelu faktur', 'Test wysyłki · panel faktur', 'Maile z panelu', 'Jeśli to czytasz, wysyłka z panelu faktur działa poprawnie. Sprawdź też, czy wiadomość nie wpadła do spamu.', null, 'działają');
            $to = setting('mail_reply');
            flash(send_mail([$to], $sj, $h, $t, [], false) ? 'Wysłano test na ' . $to . '. Sprawdź skrzynkę i folder spam.' : '!Nie udało się wysłać testu.');
            redirect(P . '?a=settings');
        case 'import':
            $fs = $_FILES['files'] ?? null; $json = null; $pdfs = ['name' => [], 'error' => [], 'tmp_name' => []];
            if ($fs && is_array($fs['name'])) foreach ($fs['name'] as $i => $nm) {
                if (($fs['error'][$i] ?? 4) === 4) continue;
                if (strtolower(pathinfo((string)$nm, PATHINFO_EXTENSION)) === 'json' && is_uploaded_file($fs['tmp_name'][$i])) { $json = (string)file_get_contents($fs['tmp_name'][$i]); continue; }
                $pdfs['name'][] = $nm; $pdfs['error'][] = $fs['error'][$i]; $pdfs['tmp_name'][] = $fs['tmp_name'][$i];
            }
            if ($json !== null) {
                $j = json_decode($json, true);
                if (!is_array($j) || !isset($j['invoices']) || !is_array($j['invoices'])) { flash('!Plik JSON nie wygląda na import faktur.'); redirect(P . '?a=settings#import'); }
                [$ok, $skip] = import_invoices($j['invoices']);
                flash('Zaimportowano ' . $ok . ' ' . plural($ok, 'fakturę', 'faktury', 'faktur') . ($skip ? '. Pominięte, bo już są w panelu: ' . implode(', ', $skip) : '') . '.');
                if (!$pdfs['name']) redirect(P . '?a=list&y=' . date('Y') . '&m=0');
            }
            if (!$pdfs['name']) { flash('!Wybierz pliki PDF z fakturami.'); redirect(P . '?a=settings#import'); }
            require_once __DIR__ . '/lib/pdfimport.php'; @set_time_limit(120);
            [$list, $errs] = imp_stage($pdfs);
            $_SESSION['imp'] = $list + ($_SESSION['imp'] ?? []);
            if ($errs) flash('!' . implode(' ', $errs));
            redirect(P . ($list ? '?a=import_review' : '?a=settings#import'));
        case 'ksef_external':
            $inv = must_invoice($id); db()->prepare("UPDATE invoices SET ksef_state = 'external', updated = ? WHERE id = ?")->execute([now(), $id]);
            log_event($id, 'ksef', 'Oznaczona jako wysłana do KSeF z innego programu'); flash('Oznaczone: faktura jest już w KSeF.'); redirect(P . '?a=view&id=' . $id);
        case 'orig_toggle':
            $inv = must_invoice($id); $o = (string)($inv['orig'] ?? ''); if ($o === '') redirect(P . '?a=view&id=' . $id);
            $new = str_starts_with($o, 'off:') ? substr($o, 4) : 'off:' . $o;
            db()->prepare('UPDATE invoices SET orig = ?, updated = ? WHERE id = ?')->execute([$new, now(), $id]);
            log_event($id, 'edit', str_starts_with($new, 'off:') ? 'PDF w wersji Lumio zamiast oryginału z importu' : 'Przywrócono oryginalny PDF z importu');
            flash(str_starts_with($new, 'off:') ? 'Faktura pokazuje się teraz w wersji Lumio, z numerem konta z ustawień.' : 'Przywrócono oryginalny PDF.'); redirect(P . '?a=view&id=' . $id);
        case 'inv_reitems':
            require_once __DIR__ . '/lib/pdfimport.php'; $inv = must_invoice($id);
            flash(imp_reitems($inv) ? 'Pozycje przepisane z oryginalnego PDF.' : '!Nie udało się odczytać pozycji z PDF (albo ich suma nie zgadza się z kwotą netto).');
            redirect(P . '?a=view&id=' . $id);
        case 'import_commit':
            require_once __DIR__ . '/lib/pdfimport.php';
            [$sn, $cn, $skn, $errs] = imp_commit((array)($_POST['r'] ?? []));
            flash(($errs ? '!' : '') . 'Zapisano: ' . $sn . ' ' . plural($sn, 'faktura sprzedaży', 'faktury sprzedaży', 'faktur sprzedaży') . ', ' . $cn . ' ' . plural($cn, 'koszt', 'koszty', 'kosztów') . ($skn ? ', pominięte: ' . $skn : '') . '.' . ($errs ? ' ' . implode(' ', $errs) : ''));
            redirect(P . ($sn ? '?a=list&y=' . date('Y') . '&m=0' : ($cn ? '?a=books' : '?a=settings#import')));
        case 'import_cancel':
            require_once __DIR__ . '/lib/pdfimport.php';
            foreach (array_keys($_SESSION['imp'] ?? []) as $k) @unlink(IMP_DIR . '/' . preg_replace('/[^a-f0-9]/', '', (string)$k) . '.pdf');
            unset($_SESSION['imp']); flash('Import anulowany.'); redirect(P . '?a=settings#import');
        case 'run':
            $r = run_reminders(true);
            flash('Sprawdzono przypomnienia. Wysłano: ' . count($r['sent'] ?? []) . '.');
            redirect(P);
    }
    redirect(P);
}

// ---------- widoki GET ----------
switch ($a) {
    case 'nip': nip_lookup((string)($_GET['nip'] ?? ''));
    case 'pdf':
        $inv = must_invoice((int)($_GET['id'] ?? 0));
        $pdf = invoice_pdf($inv);
        header('Content-Type: application/pdf');
        header('Content-Disposition: ' . (isset($_GET['dl']) ? 'attachment' : 'inline') . '; filename="' . invoice_pdf_name($inv) . '"');
        echo $pdf; exit;
    case 'new': case 'edit': view_form($a === 'edit' ? must_invoice((int)($_GET['id'] ?? 0)) : null);
    case 'view': view_invoice(must_invoice((int)($_GET['id'] ?? 0)));
    case 'clients': view_clients();
    case 'home': run_auto_paid(); view_home();
    case 'notif': view_notifs();
    case 'books': view_books();
    case 'cost': $c = cost_by_id((int)($_GET['id'] ?? 0)); if (!$c) redirect(P . '?a=books'); view_cost($c);
    case 'books_att_file':
        $ym = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['ym'] ?? '')) ? (string)$_GET['ym'] : ''; $a = $ym ? books_att($ym, (string)($_GET['k'] ?? '')) : null;
        if (!$a) { http_response_code(404); exit; }
        header('Content-Type: ' . $a['mime']); header('X-Content-Type-Options: nosniff'); header("Content-Disposition: inline; filename*=UTF-8''" . rawurlencode((string)$a['fname']));
        readfile(COST_DIR . '/' . $a['path']); exit;
    case 'cost_file':
        $c = cost_by_id((int)($_GET['id'] ?? 0)); if (!$c || !is_file(COST_DIR . '/' . $c['path'])) { http_response_code(404); exit; }
        header('Content-Type: ' . $c['mime']); header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: ' . (isset($_GET['dl']) || $c['mime'] === 'application/xml' ? 'attachment' : 'inline') . "; filename*=UTF-8''" . rawurlencode((string)$c['fname']));
        readfile(COST_DIR . '/' . $c['path']); exit;
    case 'books_zip':
        $ym = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['ym'] ?? '')) ? (string)$_GET['ym'] : prev_ym();
        try { $zf = books_zip($ym); } catch (Throwable $e) { flash('!' . $e->getMessage()); redirect(P . '?a=books&ym=' . $ym); }
        header('Content-Type: application/zip'); header('Content-Disposition: attachment; filename="' . books_zip_name($ym) . '"'); header('Content-Length: ' . filesize($zf));
        readfile($zf); @unlink($zf); exit;
    case 'cost_parse': // diagnostyka odczytu PDF (tylko po zalogowaniu)
        require_once __DIR__ . '/lib/pdfimport.php'; $c = cost_by_id((int)($_GET['id'] ?? 0)); if (!$c) { http_response_code(404); exit; }
        $d = (string)@file_get_contents(COST_DIR . '/' . $c['path']); [$ln] = pdf_text($d); $pp = inv_pdf_parse($d); unset($pp['digits']);
        header('Content-Type: application/json; charset=utf-8'); echo json_encode(['p' => $pp, 'kind' => imp_kind($pp + ['digits' => '']), 'lines' => array_slice($ln, 0, 80)], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT); exit;
    case 'confirm_file':
        $inv = must_invoice((int)($_GET['id'] ?? 0)); $cf = (string)($inv['confirm_file'] ?? '');
        if ($cf === '' || !is_file(CV_DATA . '/' . $cf)) { http_response_code(404); exit; }
        $mt = ['pdf' => 'application/pdf', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'heic' => 'image/heic', 'webp' => 'image/webp'][strtolower(pathinfo($cf, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
        header('Content-Type: ' . $mt); header('X-Content-Type-Options: nosniff'); header('Content-Disposition: inline'); readfile(CV_DATA . '/' . $cf); exit;
    case 'orig_file':
        $inv = must_invoice((int)($_GET['id'] ?? 0)); $o = preg_replace('/^off:/', '', (string)($inv['orig'] ?? '')) ?? '';
        if ($o === '' || !is_file(CV_DATA . '/' . $o)) { http_response_code(404); exit; }
        header('Content-Type: application/pdf'); header('X-Content-Type-Options: nosniff'); header('Content-Disposition: inline'); readfile(CV_DATA . '/' . $o); exit;
    case 'import_review': require_once __DIR__ . '/lib/pdfimport.php'; view_import_review();
    case 'imp_file':
        require_once __DIR__ . '/lib/pdfimport.php'; $k = preg_replace('/[^a-f0-9]/', '', (string)($_GET['k'] ?? ''));
        if ($k === '' || !isset($_SESSION['imp'][$k]) || !is_file(IMP_DIR . '/' . $k . '.pdf')) { http_response_code(404); exit; }
        header('Content-Type: application/pdf'); header('X-Content-Type-Options: nosniff'); header('Content-Disposition: inline'); readfile(IMP_DIR . '/' . $k . '.pdf'); exit;
    case 'settings': view_settings();
    case 'push_key': header('Content-Type: application/json'); echo json_encode(['key' => vapid()[0]]); exit;
    case 'fx': session_write_close(); header('Content-Type: application/json'); header('Cache-Control: no-store'); $o = [];
        foreach (array_slice(array_unique(array_filter(explode(',', strtoupper((string)($_GET['c'] ?? ''))), fn($c) => preg_match('/^[A-Z]{3}$/', $c))), 0, 5) as $c) if ($r = nbp_rate($c)) $o[$c] = ['rate' => $r['rate'], 'date' => $r['date']];
        echo json_encode($o); exit;
    case 'fx_tick': session_write_close(); header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store');
        echo preg_match('/^[A-Z]{3}$/', (string)($_GET['c'] ?? '')) ? fx_ticker((string)$_GET['c']) : ''; exit;
    case 'fx_hist': session_write_close(); header('Content-Type: application/json'); header('Cache-Control: no-store');
        $c = strtoupper((string)($_GET['c'] ?? 'USD')); $d = in_array((int)($_GET['d'] ?? 30), [7, 30, 180, 365], true) ? (int)$_GET['d'] : 30;
        echo json_encode(preg_match('/^[A-Z]{3}$/', $c) ? nbp_hist($c, $d) : []); exit;
    case 'ver': header('Content-Type: application/json'); echo json_encode(['v' => app_ver()]); exit;
    case 'unseen':
        header('Content-Type: application/json; charset=utf-8');
        try { push_mail_check(); } catch (Throwable $e) {}
        $n = 0;
        foreach (['f', 'k'] as $ac) {
            mail_acc($ac); if (!inbox_enabled()) continue;
            if (time() - (int)setting('imap_unseen_at') > 50) {
                set_setting('imap_unseen_at', (string)time());
                try { $im = imap_open_box(); $im->select('INBOX'); set_setting('imap_unseen', (string)count($im->uids('UNSEEN'))); unset($im); } catch (Throwable $e) { /* zostaje ostatnia wartość */ }
            }
            $n += (int)setting('imap_unseen');
        }
        mail_acc('f');
        echo json_encode(['unseen' => $n]); exit;
    case 'inbox': view_inbox();
    case 'mail': view_mail();
    case 'compose': view_compose();
    case 'mail_att':
        try {
            $im = imap_open_box(); $box = (string)($_GET['box'] ?? 'INBOX'); $im->select(real_box($im, $box));
            $m = mime_parse($im->raw((int)($_GET['uid'] ?? 0)));
            $at = $m['att'][(int)($_GET['i'] ?? -1)] ?? null;
            if (!$at) { http_response_code(404); exit('Nie ma takiego załącznika.'); }
            $name = preg_replace('/[^\w.\- ąćęłńóśźżĄĆĘŁŃÓŚŹŻ]/u', '_', (string)$at[0]);
            header('Content-Type: application/octet-stream');
            header("Content-Disposition: attachment; filename=\"" . $name . "\"; filename*=UTF-8''" . rawurlencode($name));
            header('X-Content-Type-Options: nosniff');
            echo $at[2]; exit;
        } catch (Throwable $e) { flash('!' . $e->getMessage()); redirect(P . '?a=inbox'); }
    default: run_auto_paid(); run_reminders(); run_recurring(); ksef_poll_pending(); view_list();
}

// =====================================================================

function must_invoice(int $id): array {
    $inv = invoice_by_id($id);
    if (!$inv) { http_response_code(404); flash('!Nie ma takiej faktury.'); redirect(P); }
    return $inv;
}

function client_from(array $p): array {
    $f = fn($k) => trim(mb_substr((string)($p[$k] ?? ''), 0, 300));
    return ['nip' => $f('nip'), 'name' => $f('name'), 'addr1' => $f('addr1'), 'addr2' => $f('addr2'), 'country' => $f('country'), 'phone' => $f('phone'), 'email' => $f('email'), 'cc' => $f('cc')];
}

function next_number(string $ym): array {
    $s = db()->prepare('SELECT MAX(seq) FROM invoices WHERE ym = ?'); $s->execute([$ym]);
    $n = (int)$s->fetchColumn() + 1;
    if (setting('next_seq_ym') === $ym) $n = max($n, (int)setting('next_seq'));
    [$y, $m] = explode('-', $ym);
    return [$n, $n . '/' . (int)$m . '/' . $y];
}

/** Zapis faktury z formularza. $act: draft | issue | send. Zwraca [id, błąd]. */
function save_invoice(?int $id, array $p, string $act): array {
    $old = $id ? invoice_by_id($id) : null;
    $pf = $act === 'proforma' ? 1 : ($act === 'draft' ? (int)($old['proforma'] ?? 0) : 0); if ($act === 'proforma') $act = 'draft';
    if ($old && !can_edit($old)) return [$id, 'Tej faktury nie można już edytować.'];
    if ($act !== 'draft' && (strlen(nip_digits(setting('seller_nip'))) !== 10 || setting('seller_addr1') === '' || setting('seller_addr2') === '')) return [$id, 'Najpierw uzupełnij dane firmy w Ustawienia → Sprzedawca: NIP i adres. Bez nich faktura nie jest ważna i KSeF jej nie przyjmie.'];
    $buyer = client_from($p);
    $items = [];
    foreach ((array)($p['items'] ?? []) as $it) {
        if (!is_array($it) || trim((string)($it['name'] ?? '')) === '') continue;
        $items[] = ['name' => (string)$it['name'], 'desc' => (string)($it['desc'] ?? ''), 'qty' => (string)($it['qty'] ?? '1'), 'unit' => (string)($it['unit'] ?? 'usł.'), 'price' => (string)($it['price'] ?? '0'), 'vat' => (string)($it['vat'] ?? '23')];
    }
    $c = calc_items($items);
    $store = array_map(fn($i) => ['name' => $i['name'], 'desc' => $i['desc'], 'qty' => $i['qty'], 'unit' => $i['unit'], 'price' => $i['price'], 'vat' => $i['vat']], $c['items']);
    $date = fn($k, $def) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($p[$k] ?? '')) ? (string)$p[$k] : $def;
    $issue = $date('issue_date', today()); $sale = $date('sale_date', $issue);
    $term = max(0, min(365, (int)($p['term_days'] ?? setting('term_days'))));
    $due = $date('due_date', date('Y-m-d', strtotime($issue . " +$term days")));
    $term = max(0, days_between($issue, $due));
    if ($act !== 'draft') {
        if ($buyer['name'] === '') return [$id, 'Podaj nazwę nabywcy.'];
        if (!$c['items']) return [$id, 'Dodaj co najmniej jedną pozycję.'];
        if ($act === 'send' && !filter_var($buyer['email'], FILTER_VALIDATE_EMAIL)) return [$id, 'Podaj e-mail klienta, żeby wysłać fakturę.'];
    }
    $pdo = db();
    $pdo->beginTransaction();
    $clientId = $old['client_id'] ?? null;
    if (!empty($p['save_client']) && $buyer['name'] !== '') {
        $cid = (int)($p['client_id'] ?? 0);
        if (!$cid && $buyer['nip'] !== '') { $s = $pdo->prepare('SELECT id FROM clients WHERE REPLACE(REPLACE(nip, "-", ""), " ", "") = ?'); $s->execute([nip_digits($buyer['nip'])]); $cid = (int)$s->fetchColumn(); }
        if ($cid) $pdo->prepare('UPDATE clients SET nip=?, name=?, addr1=?, addr2=?, country=?, phone=?, email=?, cc=?, updated=? WHERE id=?')->execute([$buyer['nip'], $buyer['name'], $buyer['addr1'], $buyer['addr2'], $buyer['country'], $buyer['phone'], $buyer['email'], $buyer['cc'], now(), $cid]);
        else { $pdo->prepare('INSERT INTO clients (nip, name, addr1, addr2, country, phone, email, cc, created, updated) VALUES (?,?,?,?,?,?,?,?,?,?)')->execute([$buyer['nip'], $buyer['name'], $buyer['addr1'], $buyer['addr2'], $buyer['country'], $buyer['phone'], $buyer['email'], $buyer['cc'], now(), now()]); $cid = (int)$pdo->lastInsertId(); }
        $clientId = $cid;
    } elseif ((int)($p['client_id'] ?? 0)) $clientId = (int)$p['client_id'];
    $f = [
        'client_id' => $clientId, 'buyer' => json_encode($buyer, JSON_UNESCAPED_UNICODE), 'issue_date' => $issue, 'sale_date' => $sale, 'due_date' => $due, 'term_days' => $term,
        'place' => trim((string)($p['place'] ?? setting('place'))), 'items' => json_encode($store, JSON_UNESCAPED_UNICODE),
        'book_ym' => preg_match('/^\d{4}-\d{2}$/', (string)($p['book_ym'] ?? '')) ? (string)$p['book_ym'] : substr($issue, 0, 7),
        'currency' => isset(currencies()[(string)($p['currency'] ?? '')]) ? (string)$p['currency'] : 'PLN',
        'lang' => ($p['lang'] ?? '') === 'pl-en' ? 'pl-en' : 'pl',
        'recurring' => !empty($p['recurring']) ? 1 : 0,
        'net' => $c['net'], 'vat' => $c['vat'], 'gross' => $c['gross'], 'notes' => trim((string)($p['notes'] ?? '')), 'reminders' => !empty($p['reminders']) ? 1 : 0, 'proforma' => $pf, 'updated' => now(),
    ];
    if ($old) {
        $set = implode(', ', array_map(fn($k) => "$k = :$k", array_keys($f)));
        $pdo->prepare("UPDATE invoices SET $set WHERE id = :id")->execute($f + ['id' => $id]);
        // Opłacona faktura z wpłatą równą starej kwocie: wpłata idzie za nową kwotą
        if ($old['status'] === 'paid' && (int)($old['paid_amount'] ?? 0) === (int)$old['gross'] && (int)$old['gross'] !== (int)$c['gross'])
            $pdo->prepare('UPDATE invoices SET paid_amount = ? WHERE id = ?')->execute([$c['gross'], $id]);
        $chg = [];
        if ($old['status'] !== 'draft') {
            $ob = (array)($old['buyer'] ?? []);
            foreach (['nip' => 'NIP', 'name' => 'nazwa', 'addr1' => 'adres', 'addr2' => 'kod i miasto', 'email' => 'e-mail'] as $k => $l)
                if (trim((string)($ob[$k] ?? '')) !== trim((string)($buyer[$k] ?? ''))) $chg[] = $l . ': ' . (trim((string)($ob[$k] ?? '')) ?: '–') . ' → ' . (trim((string)($buyer[$k] ?? '')) ?: '–');
            if ((int)$old['gross'] !== (int)$c['gross']) $chg[] = 'kwota brutto: ' . money((int)$old['gross'], $old['currency'] ?? 'PLN') . ' → ' . money((int)$c['gross'], $f['currency']);
        }
        log_event($id, 'edit', $chg ? 'Zmieniono po wystawieniu: ' . implode('; ', $chg) : 'Zmiany zapisane');
    } else {
        $f['created'] = now();
        $pdo->prepare('INSERT INTO invoices (' . implode(', ', array_keys($f)) . ') VALUES (:' . implode(', :', array_keys($f)) . ')')->execute($f);
        $id = (int)$pdo->lastInsertId();
        log_event($id, 'create', $pf ? 'Utworzono proformę (prognoza, bez KSeF i księgowej)' : 'Utworzono szkic');
    }
    if ($act !== 'draft' && (!$old || $old['status'] === 'draft')) {
        $ym = substr($issue, 0, 7);
        [$seq, $num] = next_number($ym);
        $pdo->prepare("UPDATE invoices SET status = 'issued', seq = ?, ym = ?, number = ?, token = ? WHERE id = ?")->execute([$seq, $ym, $num, bin2hex(random_bytes(16)), $id]);
        if (setting('next_seq_ym') === $ym && (int)setting('next_seq') <= $seq) set_setting('next_seq', '');
        log_event($id, 'issue', 'Wystawiono fakturę ' . $num);
    }
    $pdo->commit();
    $kmsg = '';
    if ($act !== 'draft') {
        $inv = invoice_by_id($id);
        try { client_tpl_save($inv); } catch (Throwable $e) {}
        if (ksef_required($inv) && setting('ksef_auto') === '1') {
            $kr = ksef_try($inv);
            $kmsg = ' ' . $kr['msg'];
            if ($kr['state'] !== 'accepted') {
                flash('!Faktura ' . $inv['number'] . ' zapisana.' . $kmsg . ($act === 'send' ? ' Mail do klienta wyślemy, gdy KSeF nada numer.' : ''));
                return [$id, null];
            }
        }
    }
    if ($act === 'send') {
        $inv = invoice_by_id($id);
        if (send_invoice_mail($inv, 'new')) {
            db()->prepare('UPDATE invoices SET sent_at = COALESCE(sent_at, ?) WHERE id = ?')->execute([now(), $id]);
            flash('Faktura ' . $inv['number'] . ($old && $old['status'] !== 'draft' ? ' zapisana i wysłana ponownie do ' : ' wystawiona i wysłana do ') . $buyer['email'] . '.' . $kmsg);
        } else flash('!Faktura wystawiona, ale maila nie udało się wysłać. Spróbuj przyciskiem „Wyślij”.');
    } elseif ($act === 'issue') flash(($old && $old['status'] !== 'draft' ? 'Zmiany w fakturze zapisane. Wyślij ją klientowi ponownie, żeby miał aktualną wersję.' : 'Faktura wystawiona.') . $kmsg);
    else flash('Szkic zapisany.');
    return [$id, null];
}

/** Usunąć można szkic, proformę i każdą fakturę, która nie trafiła do KSeF. Faktury z KSeF się koryguje. */
function can_delete(array $inv): bool {
    if ($inv['status'] === 'draft') return true;
    return !in_array((string)($inv['ksef_state'] ?? ''), ['accepted', 'pending'], true) && empty($inv['ksef']);
}
/** Czy faktura ma ostatni numer w swoim miesiącu (usunięcie nie zrobi luki w numeracji). */
function is_last_number(array $inv): bool {
    if (empty($inv['ym'])) return true;
    $s = db()->prepare('SELECT MAX(seq) FROM invoices WHERE ym = ?'); $s->execute([$inv['ym']]);
    return (int)$s->fetchColumn() === (int)$inv['seq'];
}
/** Import faktur wystawionych wcześniej (np. z iFirmy). Numery zostają bez zmian. Zwraca [ile dodano, pominięte numery]. */
function import_invoices(array $list): array {
    $pdo = db(); $ok = 0; $skip = [];
    $chk = $pdo->prepare('SELECT COUNT(*) FROM invoices WHERE number = ?');
    foreach ($list as $x) {
        $num = trim((string)($x['number'] ?? ''));
        if (!preg_match('#^(\d+)/(\d{1,2})/(\d{4})$#', $num, $m)) continue;
        $chk->execute([$num]); if ((int)$chk->fetchColumn() > 0) { $skip[] = $num; continue; }
        $buyer = client_from((array)($x['buyer'] ?? []));
        $c = calc_items((array)($x['items'] ?? []));
        $store = array_map(fn($i) => ['name' => $i['name'], 'desc' => $i['desc'], 'qty' => $i['qty'], 'unit' => $i['unit'], 'price' => $i['price'], 'vat' => $i['vat']], $c['items']);
        $d = fn($k) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($x[$k] ?? '')) ? (string)$x[$k] : null;
        $issue = $d('issue_date') ?? today(); $due = $d('due_date') ?? $issue;
        $ym = sprintf('%04d-%02d', (int)$m[3], (int)$m[2]);
        $pdo->beginTransaction();
        $cid = null;
        if ($buyer['name'] !== '') {
            $q = $buyer['nip'] !== '' ? $pdo->prepare('SELECT id FROM clients WHERE REPLACE(REPLACE(REPLACE(nip, "-", ""), " ", ""), "PL", "") = ?') : $pdo->prepare('SELECT id FROM clients WHERE name = ?');
            $q->execute([$buyer['nip'] !== '' ? str_replace('PL', '', preg_replace('/[\s-]/', '', $buyer['nip'])) : $buyer['name']]);
            $cid = (int)$q->fetchColumn() ?: null;
            if (!$cid) { $pdo->prepare('INSERT INTO clients (nip, name, addr1, addr2, country, phone, email, cc, created, updated) VALUES (?,?,?,?,?,?,?,?,?,?)')->execute([$buyer['nip'], $buyer['name'], $buyer['addr1'], $buyer['addr2'], $buyer['country'], $buyer['phone'], $buyer['email'], $buyer['cc'], now(), now()]); $cid = (int)$pdo->lastInsertId(); }
        }
        $paid = ($x['status'] ?? '') === 'paid';
        $f = ['number' => $num, 'seq' => (int)$m[1], 'ym' => $ym, 'book_ym' => preg_match('/^\d{4}-\d{2}$/', (string)($x['book_ym'] ?? '')) ? $x['book_ym'] : $ym,
            'client_id' => $cid, 'buyer' => json_encode($buyer, JSON_UNESCAPED_UNICODE), 'issue_date' => $issue, 'sale_date' => $d('sale_date') ?? $issue, 'due_date' => $due,
            'term_days' => max(0, days_between($issue, $due)), 'place' => (string)($x['place'] ?? setting('place')), 'items' => json_encode($store, JSON_UNESCAPED_UNICODE),
            'net' => $c['net'], 'vat' => $c['vat'], 'gross' => $c['gross'], 'notes' => (string)($x['notes'] ?? ''), 'status' => $paid ? 'paid' : 'issued', 'token' => bin2hex(random_bytes(16)),
            'sent_at' => $issue . ' 12:00:00', 'paid_at' => $paid ? (($d('paid_date') ?? $due) . ' 12:00:00') : null, 'paid_amount' => $paid ? $c['gross'] : null, 'paid_method' => $paid ? 'przelew' : null,
            'reminders' => !empty($x['reminders']) ? 1 : 0, 'currency' => isset(currencies()[(string)($x['currency'] ?? '')]) ? $x['currency'] : 'PLN', 'lang' => ($x['lang'] ?? '') === 'pl-en' ? 'pl-en' : 'pl',
            'recurring' => !empty($x['recurring']) ? 1 : 0, 'source' => (string)($x['source'] ?? 'import'), 'created' => now(), 'updated' => now()];
        $pdo->prepare('INSERT INTO invoices (' . implode(', ', array_keys($f)) . ') VALUES (:' . implode(', :', array_keys($f)) . ')')->execute($f);
        $id = (int)$pdo->lastInsertId();
        $pdo->commit();
        log_event($id, 'create', 'Zaimportowano fakturę ' . $num . ' (' . $f['source'] . ')' . ($paid ? ', opłacona' : ''));
        $ok++;
    }
    $pdo->exec("UPDATE clients SET no_remind = 1, auto_paid = 1 WHERE id IN (SELECT client_id FROM invoices WHERE currency != 'PLN' AND recurring = 1 AND client_id IS NOT NULL)");
    $pdo->exec("UPDATE invoices SET reminders = 0 WHERE client_id IN (SELECT id FROM clients WHERE no_remind = 1)");
    return [$ok, $skip];
}

// Edytować można szkic oraz wystawioną (nieopłaconą) fakturę, dopóki nie trafiła do KSeF. Po wysłaniu do klienta formularz pokazuje ostrzeżenie, a historia zapisuje, co się zmieniło.
function can_edit(array $inv): bool { return $inv['status'] === 'draft' || (in_array($inv['status'], ['issued', 'paid'], true) && empty($inv['ksef']) && !in_array((string)($inv['ksef_state'] ?? ''), ['accepted', 'pending'], true)); }

/** Czy faktura powinna trafić do KSeF: jest token, faktura wystawiona w panelu i nie ma jeszcze numeru KSeF. */
function ksef_required(array $inv): bool {
    return ksef_enabled() && !client_no_ksef(isset($inv['client_id']) ? (int)$inv['client_id'] : null) && in_array($inv['status'], ['issued', 'paid'], true) && empty($inv['ksef']) && ($inv['ksef_state'] ?? '') !== 'accepted' && empty($inv['source']);
}
/** Wysyłka do KSeF z obsługą błędów. */
function ksef_try(array $inv): array {
    try { return ksef_send($inv); }
    catch (Throwable $e) {
        db()->prepare("UPDATE invoices SET ksef_state = CASE WHEN ksef_state = 'pending' THEN 'pending' ELSE 'error' END, ksef_error = ?, updated = ? WHERE id = ?")->execute([$e->getMessage(), now(), $inv['id']]);
        log_event((int)$inv['id'], 'error', 'KSeF: ' . $e->getMessage());
        return ['state' => 'error', 'ksef' => null, 'msg' => 'Nie udało się wysłać do KSeF: ' . $e->getMessage()];
    }
}

function nip_lookup(string $nip): void {
    header('Content-Type: application/json; charset=utf-8');
    $n = nip_digits($nip);
    if (strlen($n) !== 10) { echo json_encode(['error' => 'NIP powinien mieć 10 cyfr.']); exit; }
    $ch = curl_init('https://wl-api.mf.gov.pl/api/search/nip/' . $n . '?date=' . today());
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_HTTPHEADER => ['Accept: application/json']]);
    $res = curl_exec($ch); $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    $j = is_string($res) ? json_decode($res, true) : null;
    $sub = $j['result']['subject'] ?? null;
    if ($code !== 200 || !$sub) { echo json_encode(['error' => 'Nie znalazłem firmy w wykazie VAT. Wpisz dane ręcznie.']); exit; }
    $addr = (string)($sub['workingAddress'] ?: $sub['residenceAddress'] ?: '');
    $pos = mb_strrpos($addr, ',');
    $a1 = $pos !== false ? trim(mb_substr($addr, 0, $pos)) : $addr; $a2 = $pos !== false ? trim(mb_substr($addr, $pos + 1)) : '';
    $nice = fn($s) => preg_replace_callback('/\b(Ul|Al|Os|Pl)\. /u', fn($m) => mb_strtolower($m[1]) . '. ', mb_convert_case(mb_strtolower($s), MB_CASE_TITLE));
    echo json_encode(['name' => (string)$sub['name'], 'addr1' => $nice($a1), 'addr2' => $nice($a2), 'nip' => substr($n, 0, 3) . '-' . substr($n, 3, 3) . '-' . substr($n, 6, 2) . '-' . substr($n, 8), 'status' => (string)($sub['statusVat'] ?? '')], JSON_UNESCAPED_UNICODE);
    exit;
}

// ---------- szablony ----------
function icon(string $n): string {
    $p = [
        'list' => '<path d="M4 2v20l2-1 2 1 2-1 2 1 2-1 2 1 2-1 2 1V2l-2 1-2-1-2 1-2-1-2 1-2-1-2 1Z"/><path d="M14 8H8"/><path d="M16 12H8"/><path d="M13 16H8"/>',
        'plus' => '<path d="M5 12h14"/><path d="M12 5v14"/>',
        'info' => '<circle cx="12" cy="12" r="10"/><path d="M12 16v-4"/><path d="M12 8h.01"/>',
        'home' => '<path d="M15 21v-8a1 1 0 0 0-1-1h-4a1 1 0 0 0-1 1v8"/><path d="M3 10a2 2 0 0 1 .709-1.528l7-5.999a2 2 0 0 1 2.582 0l7 5.999A2 2 0 0 1 21 10v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/>',
        'users' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'cog' => '<path d="M12.22 2h-.44a2 2 0 0 0-2 2v.18a2 2 0 0 1-1 1.73l-.43.25a2 2 0 0 1-2 0l-.15-.08a2 2 0 0 0-2.73.73l-.22.38a2 2 0 0 0 .73 2.73l.15.1a2 2 0 0 1 1 1.72v.51a2 2 0 0 1-1 1.74l-.15.09a2 2 0 0 0-.73 2.73l.22.38a2 2 0 0 0 2.73.73l.15-.08a2 2 0 0 1 2 0l.43.25a2 2 0 0 1 1 1.73V20a2 2 0 0 0 2 2h.44a2 2 0 0 0 2-2v-.18a2 2 0 0 1 1-1.73l.43-.25a2 2 0 0 1 2 0l.15.08a2 2 0 0 0 2.73-.73l.22-.39a2 2 0 0 0-.73-2.73l-.15-.08a2 2 0 0 1-1-1.74v-.5a2 2 0 0 1 1-1.74l.15-.09a2 2 0 0 0 .73-2.73l-.22-.38a2 2 0 0 0-2.73-.73l-.15.08a2 2 0 0 1-2 0l-.43-.25a2 2 0 0 1-1-1.73V4a2 2 0 0 0-2-2z"/><circle cx="12" cy="12" r="3"/>',
        'search' => '<circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>',
        'arrow' => '<path d="M5 12h14"/><path d="m12 5 7 7-7 7"/>',
        'out' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5"/><path d="M21 12H9"/>',
        'refresh' => '<path d="M3 12a9 9 0 0 1 9-9 9.75 9.75 0 0 1 6.74 2.74L21 8"/><path d="M21 3v5h-5"/><path d="M21 12a9 9 0 0 1-9 9 9.75 9.75 0 0 1-6.74-2.74L3 16"/><path d="M8 16H3v5"/>',
        'mail' => '<rect width="20" height="16" x="2" y="4" rx="2"/><path d="m22 7-8.97 5.7a1.94 1.94 0 0 1-2.06 0L2 7"/>',
        'back' => '<path d="m15 18-6-6 6-6"/>',
        'quote' => '<path d="M15 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V7Z"/><path d="M14 2v4a2 2 0 0 0 2 2h4"/><path d="M10 9H8"/><path d="M16 13H8"/><path d="M16 17H8"/>',
        'books' => '<path d="M12 7v14"/><path d="M3 18a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1h5a4 4 0 0 1 4 4 4 4 0 0 1 4-4h5a1 1 0 0 1 1 1v13a1 1 0 0 1-1 1h-6a3 3 0 0 0-3 3 3 3 0 0 0-3-3z"/>',
        'target' => '<circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="6"/><circle cx="12" cy="12" r="2"/>',
        'spark' => '<path d="M9.937 15.5A2 2 0 0 0 8.5 14.063l-6.135-1.582a.5.5 0 0 1 0-.962L8.5 9.936A2 2 0 0 0 9.937 8.5l1.582-6.135a.5.5 0 0 1 .963 0L14.063 8.5A2 2 0 0 0 15.5 9.937l6.135 1.581a.5.5 0 0 1 0 .964L15.5 14.063a2 2 0 0 0-1.437 1.437l-1.582 6.135a.5.5 0 0 1-.963 0z"/><path d="M20 3v4"/><path d="M22 5h-4"/><path d="M4 17v2"/><path d="M5 18H3"/>',
        'eye' => '<path d="M2.062 12.348a1 1 0 0 1 0-.696 10.75 10.75 0 0 1 19.876 0 1 1 0 0 1 0 .696 10.75 10.75 0 0 1-19.876 0"/><circle cx="12" cy="12" r="3"/>',
        'more' => '<circle cx="12" cy="12" r="1"/><circle cx="19" cy="12" r="1"/><circle cx="5" cy="12" r="1"/>',
        'send' => '<path d="M14.536 21.686a.5.5 0 0 0 .937-.024l6.5-19a.496.496 0 0 0-.635-.635l-19 6.5a.5.5 0 0 0-.024.937l7.93 3.18a2 2 0 0 1 1.112 1.11z"/><path d="m21.854 2.147-10.94 10.939"/>',
        'download' => '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m7 10 5 5 5-5"/><path d="M12 15V3"/>',
        'pencil' => '<path d="M21.174 6.812a1 1 0 0 0-3.986-3.987L3.842 16.174a2 2 0 0 0-.5.83l-1.321 4.352a.5.5 0 0 0 .623.622l4.353-1.32a2 2 0 0 0 .83-.497z"/><path d="m15 5 4 4"/>',
        'trash' => '<path d="M3 6h18"/><path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"/><path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"/><path d="M10 11v6"/><path d="M14 11v6"/>',
        'copy' => '<rect width="14" height="14" x="8" y="8" rx="2" ry="2"/><path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/>',
        'receipt' => '<path d="M4 2v20l2-1 2 1 2-1 2 1 2-1 2 1 2-1 2 1V2l-2 1-2-1-2 1-2-1-2 1-2-1-2 1Z"/><path d="M16 8h-6a2 2 0 1 0 0 4h4a2 2 0 1 1 0 4H8"/><path d="M12 17.5v-11"/>',
        'external' => '<path d="M15 3h6v6"/><path d="M10 14 21 3"/><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/>',
        'check' => '<path d="M20 6 9 17l-5-5"/>',
        'x' => '<path d="M18 6 6 18"/><path d="m6 6 12 12"/>',
        'link' => '<path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"/><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"/>',
        'inbox' => '<polyline points="22 12 16 12 14 15 10 15 8 12 2 12"/><path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z"/>',
        'chat' => '<path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/>',
        'reply' => '<polyline points="9 17 4 12 9 7"/><path d="M20 18v-2a4 4 0 0 0-4-4H4"/>',
        'trophy' => '<path d="M6 9H4.5a2.5 2.5 0 0 1 0-5H6"/><path d="M18 9h1.5a2.5 2.5 0 0 0 0-5H18"/><path d="M4 22h16"/><path d="M10 14.66V17c0 .55-.47.98-.97 1.21C7.85 18.75 7 20.24 7 22"/><path d="M14 14.66V17c0 .55.47.98.97 1.21C16.15 18.75 17 20.24 17 22"/><path d="M18 2H6v7a6 6 0 0 0 12 0V2Z"/>',
        'bell' => '<path d="M10.268 21a2 2 0 0 0 3.464 0"/><path d="M3.262 15.326A1 1 0 0 0 4 17h16a1 1 0 0 0 .74-1.673C19.41 13.956 18 12.499 18 8A6 6 0 0 0 6 8c0 4.499-1.411 5.956-2.738 7.326"/>',
        'bell-off' => '<path d="M10.268 21a2 2 0 0 0 3.464 0"/><path d="M17 17H4a1 1 0 0 1-.74-1.673C4.59 13.956 6 12.499 6 8a6 6 0 0 1 .258-1.742"/><path d="m2 2 20 20"/><path d="M8.668 3.01A6 6 0 0 1 18 8c0 2.687.77 4.653 1.707 6.05"/>',
        'banknote' => '<rect width="20" height="12" x="2" y="6" rx="2"/><circle cx="12" cy="12" r="2"/><path d="M6 12h.01M18 12h.01"/>',
        'undo' => '<path d="M9 14 4 9l5-5"/><path d="M4 9h10.5a5.5 5.5 0 0 1 5.5 5.5a5.5 5.5 0 0 1-5.5 5.5H11"/>',
        'clip' => '<path d="m21.44 11.05-9.19 9.19a6 6 0 0 1-8.49-8.49l8.57-8.57A4 4 0 1 1 18 8.84l-8.59 8.57a2 2 0 0 1-2.83-2.83l8.49-8.48"/>',
    ][$n] ?? '';
    return '<svg class="ic" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $p . '</svg>';
}
/** Akcja jako ikona: link albo przycisk w formularzu POST. $o: ['post' => akcja, 'id' => …, 'extra' => html, 'confirm' => tekst, 'cls' => '', 'blank' => bool, 'data' => attrs] */
/** Dzwonek: włącza/wyłącza przypomnienia i wezwania dla jednej faktury (tylko wystawione, nieopłacone). */
function bell(array $inv, string $back = ''): string {
    if ($inv['status'] !== 'issued' || !empty($inv['proforma'])) return '';
    $on = !empty($inv['reminders']);
    return ia($on ? 'bell' : 'bell-off', $on ? 'Przypomnienia włączone. Kliknij, żeby nie wysyłać przypomnień i wezwań do zapłaty' : 'Przypomnienia wyłączone. Kliknij, żeby je włączyć', '',
        ['post' => 'auto', 'id' => (int)$inv['id'], 'cls' => $on ? '' : 'off', 'extra' => ($on ? '' : '<input type="hidden" name="on" value="1">') . ($back !== '' ? '<input type="hidden" name="back" value="' . e($back) . '">' : '')]);
}

function ia(string $ic, string $label, string $href = '', array $o = []): string {
    $cls = 'ia' . (!empty($o['cls']) ? ' ' . $o['cls'] : '');
    if (!empty($o['post'])) return '<form method="post" action="' . P . '?a=' . $o['post'] . '" class="iaf">' . csrf_field() . (isset($o['id']) ? '<input type="hidden" name="id" value="' . (int)$o['id'] . '">' : '') . ($o['extra'] ?? '')
        . '<button class="' . $cls . '" title="' . e($label) . '" aria-label="' . e($label) . '"' . (!empty($o['confirm']) ? ' data-confirm="' . e($o['confirm']) . '"' : '') . ($o['data'] ?? '') . '>' . icon($ic) . '</button></form>';
    if ($href === '') return '<button type="button" class="' . $cls . '" title="' . e($label) . '" aria-label="' . e($label) . '"' . ($o['data'] ?? '') . '>' . icon($ic) . '</button>';
    return '<a class="' . $cls . '" href="' . e($href) . '" title="' . e($label) . '" aria-label="' . e($label) . '"' . (!empty($o['blank']) ? ' target="_blank" rel="noopener"' : '') . ($o['data'] ?? '') . '>' . icon($ic) . '</a>';
}
/** Menu „więcej”: [[ikona, etykieta, href lub ['post' => …]], …] */
function imore(array $items, string $label = 'Więcej'): string {
    $o = '';
    foreach ($items as $it) {
        [$ic, $l, $h] = $it; $opt = $it[3] ?? [];
        if (is_array($h)) $o .= '<form method="post" action="' . P . '?a=' . $h['post'] . '">' . csrf_field() . (isset($h['id']) ? '<input type="hidden" name="id" value="' . (int)$h['id'] . '">' : '') . ($h['extra'] ?? '') . '<button' . (!empty($opt['danger']) ? ' class="dg"' : '') . (!empty($h['confirm']) ? ' data-confirm="' . e($h['confirm']) . '"' : '') . '>' . icon($ic) . e($l) . '</button></form>';
        else $o .= '<a href="' . e($h) . '"' . (!empty($opt['blank']) ? ' target="_blank" rel="noopener"' : '') . (!empty($opt['data']) ? $opt['data'] : '') . (!empty($opt['danger']) ? ' class="dg"' : '') . '>' . icon($ic) . e($l) . '</a>';
    }
    return '<details class="imenu"><summary class="ia" title="' . e($label) . '" aria-label="' . e($label) . '">' . icon('more') . '</summary><div class="imenu-l">' . $o . '</div></details>';
}

function head(string $title): string {
    $v = substr((string)@md5_file(__DIR__ . '/assets/panel.css'), 0, 10);
    return '<!doctype html><html lang="pl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">'
        . '<meta name="robots" content="noindex,nofollow"><meta name="theme-color" content="#040404"><title>' . e($title) . ' · Faktury Lumio</title>'
        . '<link rel="icon" href="/favicon.ico"><link rel="manifest" href="' . P . '/manifest.webmanifest"><link rel="apple-touch-icon" href="' . P . '/assets/apple-touch-icon.png">'
        . '<meta name="apple-mobile-web-app-capable" content="yes"><meta name="mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-status-bar-style" content="black"><meta name="apple-mobile-web-app-title" content="Faktury Lumio">'
        . '<style>html{background:#fff}@view-transition{navigation:auto}#boot{position:fixed;inset:0;z-index:999;display:flex;align-items:center;justify-content:center;background:#fff}#boot i{width:120px;height:3px;background:linear-gradient(90deg,#36E092,#36E092);animation:bootp 1s ease-in-out infinite alternate}@keyframes bootp{from{transform:scaleX(.2);opacity:.5}to{transform:scaleX(1);opacity:1}}</style>'
        . '<link rel="stylesheet" href="' . P . '/assets/panel.css?v=' . $v . '">'
        . '<script>if("serviceWorker" in navigator)addEventListener("load",function(){navigator.serviceWorker.register("/panel?a=sw",{scope:"/panel"}).catch(function(){})});</script></head>';
}

function flash_html(): string {
    $m = flash(); if (!$m) return '';
    $err = $m[0] === '!'; if ($err) $m = substr($m, 1);
    return '<div class="flash' . ($err ? ' err' : '') . '" role="status">' . e($m) . '</div>';
}

function page(string $title, string $active, string $body, string $kicker = '', string $acts = ''): never {
    $accs = mail_accounts(); $un = unseen_total(); $poll = $accs['f']['on'] || $accs['k']['on'];
    $nav = [['home', 'Pulpit', 'home', P], ['inbox', 'Poczta <b class="bdg" id="mailbdg"' . ($poll ? ' data-poll' : '') . ($un > 0 ? '>' . $un : ' hidden>') . '</b>', 'mail', P . '?a=inbox'], ['list', 'Faktury', 'list', P . '?a=list'], ['new', 'Nowa faktura', 'plus', P . '?a=new'], ['books', 'Księgowość', 'books', P . '?a=books'], ['clients', 'Klienci', 'users', P . '?a=clients'], ['settings', 'Ustawienia', 'cog', P . '?a=settings']];
    $links = '';
    foreach ($nav as [$k, $l, $i, $h]) $links .= '<a href="' . $h . '" class="n-' . $k . ($active === $k ? ' on" aria-current="page' : '') . '" title="' . strip_tags($l) . '"' . ($k === 'new' ? ' data-plus' : '') . '>' . icon($i) . '<span class="tx">' . $l . '</span></a>';
    $sheet = '<dialog class="mdlg plus" id="plusdlg"><div class="sheet"><div class="hrow"><h2>Co tworzymy?</h2><button type="button" class="x" data-close aria-label="Zamknij">×</button></div>'
        . '<a class="btn" href="' . P . '?a=new">' . icon('list') . ' Nowa faktura</a><a class="btn ghost" href="' . P . '?a=books">' . icon('books') . ' Dodaj koszt</a></div></dialog>';
    $v = substr((string)@md5_file(__DIR__ . '/assets/panel.js'), 0, 10);
    echo head($title) . '<body data-ver="' . app_ver() . '" data-csrf="' . e(csrf_token()) . '" class="pg-' . e($active) . (!empty($GLOBALS['pgcls']) ? ' ' . $GLOBALS['pgcls'] : '') . '"><div id="boot" aria-hidden="true"><i></i></div><div class="app"><nav class="nav" aria-label="Menu panelu">'
        . '<a class="brand" href="' . P . '"><img class="logo" src="' . P . '/assets/logo-white.svg" alt="lumio agency"><img class="sig" src="' . P . '/assets/sygnet-white.svg" alt="Lumio"></a>'
        . '<div class="grp"><p class="lbl">Finanse</p>' . $links . '</div>'
        . '<div class="bot"><span>Przypomnienia wysyłamy sami, w dni robocze rano.</span><a class="set mob' . ($active === 'inbox' ? ' on' : '') . '" href="' . P . '?a=inbox" aria-label="Poczta">' . icon('mail') . ($un > 0 ? '<b class="dot">' . min(99, $un) . '</b>' : '') . '</a><a class="set' . ($active === 'notif' ? ' on' : '') . '" href="' . P . '?a=notif" aria-label="Powiadomienia">' . icon('bell') . (($nn = notif_unseen()) > 0 ? '<b class="dot">' . min(99, $nn) . '</b>' : '') . '</a><a class="set' . ($active === 'clients' ? ' on' : '') . '" href="' . P . '?a=clients" aria-label="Klienci">' . icon('users') . '</a><a class="set' . ($active === 'settings' ? ' on' : '') . '" href="' . P . '?a=settings" aria-label="Ustawienia">' . icon('cog') . '</a>'
        . '<form method="post" action="' . P . '?a=logout">' . csrf_field() . '<button class="link out" style="color:#C9C9C9" aria-label="Wyloguj" title="Wyloguj">' . icon('out') . '<span>Wyloguj</span></button></form></div></nav>'
        . '<main class="main" id="main">'
        . '<header class="top"><div>' . (!empty($GLOBALS['back']) ? '<a class="back" href="' . e($GLOBALS['back'][0]) . '">' . icon('back') . '<span>' . e($GLOBALS['back'][1]) . '</span></a>' : '') . ($kicker ? '<p class="k">' . e($kicker) . '</p>' : '') . '<h1>' . e($title) . '</h1></div>' . ($acts ? '<div class="acts">' . $acts . '</div>' : '') . '</header>'
        . flash_html() . $body . '</main></div>' . $sheet . '<div class="pushask" id="pushask" hidden><span><b>Powiadomienia o nowych mailach?</b>Damy znać, gdy przyjdzie mail albo klient otworzy fakturę.</span><button type="button" class="btn" data-pushon>Włącz</button><button type="button" class="x" data-pushno aria-label="Nie teraz">×</button></div><div class="upd" id="upd" hidden role="status"><span><b>Nowa wersja panelu</b>Mamy poprawki i nowe funkcje.</span><button type="button" class="btn" id="updbtn">Aktualizuj</button></div><script src="' . P . '/assets/panel.js?v=' . $v . '"></script></body></html>';
    exit;
}

function auth_page(string $title, string $lead, string $action, bool $setup): never {
    echo head($title) . '<body><div class="auth"><form class="box" method="post" action="' . P . '?a=' . $action . '">'
        . '<img src="' . P . '/assets/logo-black.svg" alt="lumio agency" style="height:44px;width:auto;align-self:flex-start">'
        . '<h1>' . e($title) . '</h1><p>' . e($lead) . '</p>' . flash_html() . csrf_field()
        . '<label class="f">E-mail<input class="in" type="email" name="email" autocomplete="username" required></label>'
        . '<label class="f">Hasło' . ($setup ? ' (min. 10 znaków)' : '') . '<input class="in" type="password" name="pass" autocomplete="' . ($setup ? 'new-password' : 'current-password') . '" minlength="' . ($setup ? 10 : 1) . '" required></label>'
        . ($setup ? '<label class="f">Kod konfiguracji<input class="in" name="code" autocomplete="off" required></label>' : '<label class="check"><input type="checkbox" name="remember" value="1" checked> Zapamiętaj mnie na tym urządzeniu (30 dni)</label>')
        . '<button class="btn">' . ($setup ? 'Załóż konto' : 'Zaloguj się') . icon('arrow') . '</button>'
        . ($setup ? '' : '<button class="link forgot" formaction="' . P . '?a=forgot" formnovalidate>Nie pamiętasz loginu lub hasła?</button>' . (setting('setup_used') !== '1' ? '<a class="link forgot" href="' . P . '?a=setup">Masz kod konfiguracji? Załóż konto</a>' : '')) . '</form></div></body></html>';
    exit;
}

function pl_month(int $m, bool $loc = false): string {
    $n = ['styczeń', 'luty', 'marzec', 'kwiecień', 'maj', 'czerwiec', 'lipiec', 'sierpień', 'wrzesień', 'październik', 'listopad', 'grudzień'];
    $l = ['styczniu', 'lutym', 'marcu', 'kwietniu', 'maju', 'czerwcu', 'lipcu', 'sierpniu', 'wrześniu', 'październiku', 'listopadzie', 'grudniu'];
    return ($loc ? $l : $n)[$m - 1];
}
function pl_mshort(int $m): string { return ['sty', 'lut', 'mar', 'kwi', 'maj', 'cze', 'lip', 'sie', 'wrz', 'paź', 'lis', 'gru'][$m - 1]; }
function plural(int $n, string $one, string $few, string $many): string {
    if ($n === 1) return $one;
    $u = $n % 10; $t = $n % 100;
    return ($u >= 2 && $u <= 4 && !($t >= 12 && $t <= 14)) ? $few : $many;
}
function state_chip(array $inv): string {
    $st = inv_state($inv);
    if ($st === 'due' || $st === 'today' || $st === 'late') if (!empty($inv['declared_at'])) return '<span class="chip decl">Klient zgłosił wpłatę</span>';
    $l = ['proforma' => 'Proforma', 'draft' => 'Szkic', 'due' => 'Czeka na wpłatę', 'today' => 'Termin dziś', 'late' => 'Po terminie', 'paid' => 'Opłacona', 'cancelled' => 'Anulowana'][$st];
    return '<span class="chip ' . $st . ($st === 'due' && !empty($inv['sent_at']) ? ' sent' : '') . '">' . ($st === 'due' && !empty($inv['sent_at']) ? 'Wysłana, czeka na wpłatę' : $l) . '</span>';
}
function when_text(array $inv): array {
    $st = inv_state($inv);
    if ($st === 'paid') return ['Zapłacona ' . pl_date($inv['paid_at']), 'ok-t'];
    if ($st === 'proforma') return ['prognoza, poza księgami', 'mut'];
    if ($st === 'draft' || $st === 'cancelled') return ['', 'mut'];
    $d = days_between(today(), (string)$inv['due_date']);
    if ($d > 0) return ['za ' . $d . ' ' . plural($d, 'dzień', 'dni', 'dni'), 'mut'];
    if ($d === 0) return ['dziś', 'late-t'];
    return [-$d . ' ' . plural(-$d, 'dzień', 'dni', 'dni') . ' po terminie', 'late-t'];
}

// ---------- lista ----------
function view_list(): never {
    $tab = (string)($_GET['t'] ?? 'all'); $q = trim((string)($_GET['q'] ?? ''));
    $y = (int)($_GET['y'] ?? date('Y')); if ($y < 2000 || $y > 2100) $y = (int)date('Y');
    $m = isset($_GET['m']) ? max(0, min(12, (int)$_GET['m'])) : (int)date('n');
    $period = $m ? sprintf('%04d-%02d', $y, $m) : (string)$y;
    $periodTxt = $m ? pl_month($m) . ' ' . $y : 'cały ' . $y;
    $all = array_map('hydrate', db()->query('SELECT * FROM invoices ORDER BY COALESCE(issue_date, created) DESC, id DESC')->fetchAll());
    $bym = fn($i) => (string)($i['book_ym'] ?: substr((string)($i['issue_date'] ?: $i['created']), 0, 7));
    $inPeriod = fn($i) => str_starts_with($bym($i), $period);
    $cnt = ['all' => 0, 'open' => 0, 'late' => 0, 'paid' => 0, 'proforma' => 0, 'draft' => 0]; $salePf = 0;
    $fxOpen = []; $fxLate = []; $fxSale = []; $saleFxPln = 0; $saleFxNet = 0; $saleFxOk = true; $saleRates = []; $open = 0; $openN = 0; $late = 0; $lateN = 0; $sale = 0; $saleNet = 0; $saleN = 0; $days = []; $months = []; $years = [(int)date('Y') => 1, $y => 1];
    foreach ($all as $i) {
        $st = inv_state($i); $b = $bym($i);
        $years[(int)substr($b, 0, 4)] = 1;
        if (substr($b, 0, 4) === (string)$y) $months[(int)substr($b, 5, 2)] = ($months[(int)substr($b, 5, 2)] ?? 0) + 1;
        $pln = ($i['currency'] ?? 'PLN') === 'PLN'; $cu = $i['currency'] ?? 'PLN';
        if (in_array($st, ['due', 'today', 'late'], true)) { if ($pln) $open += (int)$i['gross']; else $fxOpen[$cu] = ($fxOpen[$cu] ?? 0) + (int)$i['gross']; $openN++; }
        if ($st === 'late') { if ($pln) $late += (int)$i['gross']; else $fxLate[$cu] = ($fxLate[$cu] ?? 0) + (int)$i['gross']; $lateN++; }
        if ($st === 'paid') $days[] = max(0, days_between((string)$i['issue_date'], substr((string)$i['paid_at'], 0, 10)));
        if (!$inPeriod($i) && $q === '') continue;
        $cnt['all']++;
        if (in_array($st, ['due', 'today', 'late'], true)) $cnt['open']++;
        if ($st === 'late') $cnt['late']++;
        if ($st === 'paid') $cnt['paid']++;
        if ($st === 'draft') $cnt['draft']++;
        if ($st === 'proforma') { $cnt['proforma']++; if ($inPeriod($i)) $salePf += ($i['currency'] ?? 'PLN') === 'PLN' ? (int)$i['gross'] : (int)to_pln((int)$i['gross'], (string)$i['currency']); }
        if ($inPeriod($i) && !in_array($st, ['draft', 'cancelled'], true)) { if ($pln) { $sale += (int)$i['gross']; $saleNet += (int)$i['net']; } else { $fxSale[$cu] = ($fxSale[$cu] ?? 0) + (int)$i['gross']; if ($r = nbp_rate_month_end($cu, substr($b, 0, 7))) { $saleFxPln += (int)round((int)$i['gross'] * $r['rate']); $saleFxNet += (int)round((int)$i['net'] * $r['rate']); $saleRates[$cu . $r['date']] = number_format($r['rate'], 4, ',', '') . (!empty($r['live']) ? ', dziś' : ' z ' . date('d.m', strtotime($r['date']))); } else $saleFxOk = false; } $saleN++; }
    }
    $rows = array_filter($all, function ($i) use ($tab, $q, $inPeriod) {
        if ($q === '' && !$inPeriod($i)) return false;
        $st = inv_state($i);
        $ok = match ($tab) { 'open' => in_array($st, ['due', 'today', 'late'], true), 'late' => $st === 'late', 'paid' => $st === 'paid', 'proforma' => $st === 'proforma', 'draft' => $st === 'draft', default => true };
        if ($ok && $q !== '') $ok = mb_stripos(($i['number'] ?? '') . ' ' . ($i['buyer']['name'] ?? '') . ' ' . ($i['buyer']['nip'] ?? ''), $q) !== false;
        return $ok;
    });
    $avg = $days ? (int)round(array_sum($days) / count($days)) : null;
    $fx = function (array $a): string { $o = ''; foreach ($a as $k => $v) { $p = to_pln($v, $k); $o .= '<span class="fx">+ ' . money($v, $k) . ($p !== null ? ' (≈ ' . money($p) . ')' : '') . '</span>'; } return $o; };
    $kpi = '<section class="kpis" aria-label="Podsumowanie">'
        . '<div class="kpi dark dz"><div class="dz-l">' . (function () use ($open, $fxOpen) {
            if (!$fxOpen) return '<span class="t">Do zapłaty</span><span class="v">' . money($open) . '</span>';
            $tot = $open; $ok = true; $rt = [];
            foreach ($fxOpen as $k => $v) { $r = nbp_rate($k); if (!$r) { $ok = false; continue; } $tot += (int)round($v * $r['rate']); $h = nbp_hist($k, 7); $pr = count($h) > 1 ? $h[count($h) - 2][1] : $r['rate']; $rt[] = '<span class="lv ' . ($r['rate'] >= $pr ? 'up' : 'dn') . '" title="Kurs NBP ' . e($k) . ' z ' . e(pl_date($r['date'])) . ', ' . ($r['rate'] >= $pr ? 'wzrósł' : 'spadł') . ' od poprzedniej tabeli"><i></i>' . number_format($r['rate'], 4, ',', '') . '</span>'; }
            if (!$ok) return '<span class="t">Do zapłaty</span><span class="v">' . money($open) . '</span>' . implode('', array_map(fn($k, $v) => '<span class="fx">+ ' . money($v, $k) . '</span>', array_keys($fxOpen), $fxOpen));
            $parts = array_merge($open ? [money($open)] : [], ['<span class="fxpl">' . money($tot - $open) . '</span>']);
            return '<span class="t">Do zapłaty</span>'
                . '<span class="v livetot" data-pln="' . $open . '" data-fx="' . e(json_encode($fxOpen)) . '" data-tot="' . $tot . '">' . money_split($tot) . '</span>'
                . '<span class="fxb">' . implode(' + ', $parts) . ' <span class="fxr"><span class="fxrt">' . implode(', ', $rt) . '</span></span></span>';
        })() . '<span class="s">' . ($openN ? $openN . ' ' . plural($openN, 'faktura czeka', 'faktury czekają', 'faktur czeka') . ' na wpłatę' : 'Wszystko opłacone') . ($lateN ? '<span class="dz-late">' . $lateN . ' ' . plural($lateN, 'faktura', 'faktury', 'faktur') . ' po terminie, wezwania idą same</span>' : '') . '</span></div>'
        . '</div><div class="kpis-r">'
        . fx_ticker((string)(array_key_first($fxOpen) ?: 'USD'))
        . '<div class="kpi"><span class="t">Sprzedaż: ' . e($periodTxt) . '</span>' . ($fxSale && $saleFxOk
            ? '<span class="v">' . money_split($sale + $saleFxPln) . '</span><span class="fxb">' . ($sale ? money($sale) . ' + ' : '') . money($saleFxPln) . ' <span class="fxr">(kurs ' . e(implode(', ', $saleRates)) . ')</span></span>'
            : '<span class="v">' . money($sale) . '</span>' . $fx($fxSale)) . '<span class="s">' . 'netto ' . money($saleNet + ($saleFxOk ? $saleFxNet : 0)) . ' · ' . $saleN . ' ' . plural($saleN, 'faktura', 'faktury', 'faktur') . '</span></div>'
        . '<div class="kpi"><span class="t">Średni czas zapłaty</span><span class="v">' . ($avg === null ? '–' : $avg . ' ' . plural($avg, 'dzień', 'dni', 'dni')) . '</span><span class="s">od wystawienia do wpłaty</span></div></div></section>';
    $qs = fn(array $o) => P . '?' . http_build_query(array_merge(['a' => 'list', 'y' => $y, 'm' => $m, 't' => $tab], $o));
    $mp = '';
    for ($i = 1; $i <= 12; $i++) $mp .= '<a href="' . $qs(['m' => $i, 'q' => null]) . '" class="' . trim(($m === $i ? 'on' : '') . (!empty($months[$i]) ? ' has' : '') . (sprintf('%04d-%02d', $y, $i) === date('Y-m') ? ' now' : '') . (sprintf('%04d-%02d', $y, $i) > date('Y-m') ? ' fut' : '')) . '" title="' . pl_month($i) . ' ' . $y . (!empty($months[$i]) ? ': ' . $months[$i] . ' ' . plural($months[$i], 'faktura', 'faktury', 'faktur') : '') . '"' . ($m === $i ? ' aria-current="true"' : '') . '><b>' . sprintf('%02d', $i) . '</b><span>' . pl_mshort($i) . '</span></a>';
    krsort($years); $yo = '';
    foreach (array_keys($years) as $yy) $yo .= '<option value="' . $yy . '"' . ($yy === $y ? ' selected' : '') . '>' . $yy . '</option>';
    $per = '<div class="period"><div class="pl"><span class="k">Miesiąc księgowy</span><b>' . e(ucfirst($periodTxt)) . '</b></div>'
        . '<nav class="months" aria-label="Miesiąc księgowy">' . $mp . '<a href="' . $qs(['m' => 0, 'q' => null]) . '" class="yr' . ($m === 0 ? ' on' : '') . '">Cały rok</a></nav>'
        . '<form method="get" action="' . P . '" class="yearf"><input type="hidden" name="a" value="list"><input type="hidden" name="m" value="' . $m . '"><input type="hidden" name="t" value="' . e($tab) . '"><label class="sr" for="yy">Rok</label><select class="in" id="yy" name="y" data-autosubmit>' . $yo . '</select></form></div>'
        . ($q !== '' ? '<div class="qnote">Wyniki wyszukiwania „' . e($q) . '” ze wszystkich miesięcy. <a class="link" href="' . $qs(['q' => null]) . '">Wyczyść</a></div>' : '');
    $tabs = '';
    foreach (['all' => 'Wszystkie', 'open' => 'Do zapłaty', 'late' => 'Po terminie', 'paid' => 'Opłacone', 'proforma' => 'Proformy', 'draft' => 'Szkice'] as $k => $l)
        if (!in_array($k, ['draft', 'proforma'], true) || $cnt[$k] || $tab === $k) $tabs .= '<a href="' . $qs(['t' => $k, 'q' => $q !== '' ? $q : null]) . '"' . ($tab === $k ? ' class="on" aria-current="true"' : '') . '>' . $l . ' <span>' . $cnt[$k] . '</span></a>';
    $tr = '';
    foreach ($rows as $i) {
        [$w, $wc] = when_text($i);
        $first = $i['calc']['items'][0]['name'] ?? '';
        $url = P . '?a=view&id=' . $i['id'];
        $act = match (inv_state($i)) { 'proforma' => '', 'draft' => 'Dokończ', 'late' => 'Przypomnij', 'paid', 'cancelled' => '', default => empty($i['sent_at']) ? 'Wyślij' : '' };
        $tr .= '<tr class="row" data-href="' . $url . '"><td class="c-num nw"><a class="num" href="' . $url . '">' . e($i['number'] ?: (!empty($i['proforma']) ? 'Proforma' : 'Szkic')) . '</a></td>'
            . '<td class="c-cli"><span>' . e($i['buyer']['name'] ?? 'Bez nabywcy') . '</span><span class="sub">' . e(mb_strimwidth($first, 0, 60, '…')) . '</span></td>'
            . '<td class="c-due nw">' . e(pl_date($i['due_date'])) . '<span class="sub ' . $wc . '">' . e($w) . '</span></td>'
            . '<td class="c-amt r amt">' . money((int)$i['gross'], $i['currency'] ?? 'PLN') . pln_hint((int)$i['gross'], $i['currency'] ?? 'PLN', true) . '</td>'
            . '<td class="c-st nw">' . state_chip($i) . '</td>'
            . '<td class="c-act r nw"><div class="ias">' . bell($i, $_SERVER['REQUEST_URI'] ?? '') . ia('eye', 'Podgląd faktury', $url)
            . ($i['status'] !== 'draft' ? ia('download', 'Pobierz PDF', P . '?a=pdf&id=' . $i['id'] . '&dl=1') : ia('pencil', 'Dokończ szkic', P . '?a=edit&id=' . $i['id']))
            . imore(array_values(array_filter([
                $i['status'] !== 'draft' ? ['external', 'Faktura online', pay_url($i), ['blank' => true]] : null,
                in_array(inv_state($i), ['due', 'today', 'late'], true) ? ['banknote', 'Oznacz jako opłaconą', ['post' => 'paid', 'id' => $i['id'], 'extra' => '<input type="hidden" name="paid_date" value="' . today() . '">']] : null,
                can_edit($i) ? ['pencil', 'Edytuj', P . '?a=edit&id=' . $i['id']] : null,
                $i['status'] !== 'draft' ? ['refresh', 'Wystaw ponownie', ['post' => 'duplicate', 'id' => $i['id']]] : null,
                ['copy', 'Nowa faktura dla tego klienta', P . '?a=new' . (!empty($i['client_id']) ? '&client=' . $i['client_id'] : '')],
                $i['status'] === 'draft' ? ['trash', !empty($i['proforma']) ? 'Usuń proformę' : 'Usuń szkic', ['post' => 'delete', 'id' => $i['id'], 'confirm' => (!empty($i['proforma']) ? 'Usunąć tę proformę?' : 'Usunąć ten szkic?')], ['danger' => true]]
                    : (can_delete($i) ? ['trash', 'Usuń fakturę', P . '?a=view&id=' . $i['id'] . '#usun', ['danger' => true]] : null),
            ]))) . '</div></td></tr>';
    }
    $table = '<section class="card wide" aria-label="Lista faktur">' . $per . '<nav class="tabs" aria-label="Filtr faktur">' . $tabs . '</nav>'
        . ($tr ? '<div class="tw"><table class="list"><thead><tr><th>Numer</th><th>Klient</th><th>Termin</th><th class="r">Kwota brutto</th><th>Status</th><th><span class="sr">Akcje</span></th></tr></thead><tbody>' . $tr . '</tbody></table></div>'
            : '<div class="empty">' . ($cnt['all'] ? 'Brak faktur w tym widoku.' : ($all ? 'Brak faktur w tym okresie.' : 'Tu pojawią się Twoje faktury. Zacznij od pierwszej.')) . '</div>') . '</section>';
    $up = '';
    foreach (upcoming_reminders() as [$d, $k, $inv]) {
        $dl = $d === today() ? 'Dziś' : ($d === date('Y-m-d', strtotime('+1 day')) ? 'Jutro' : date('d.m', strtotime($d)));
        $up .= '<div class="it"><span class="d">' . $dl . '</span><div><b' . (in_array($k, ['w1', 'w2'], true) ? ' class="late-t"' : '') . '>' . e(reminder_label($k)) . '</b><small>' . e(($inv['buyer']['name'] ?? '') . ' · ' . $inv['number']) . '</small></div></div>';
    }
    $lastPaid = db()->query("SELECT * FROM invoices WHERE status = 'paid' ORDER BY paid_at DESC LIMIT 1")->fetch();
    $pym = prev_ym(); $psent = setting('acc_sent_' . $pym);
    $books = '<a class="card pad sec bookcard" href="' . P . '?a=books&ym=' . $pym . '"><div class="hrow"><h2>Dla księgowej</h2>' . icon('arrow') . '</div><span class="mut" style="font-size:14px">' . ($psent ? 'Paczka za ' . e(ym_label($pym)) . ' wysłana ' . e(date('d.m', strtotime($psent))) . '.' : 'Paczka za ' . e(ym_label($pym)) . ': sprzedaż, zakupy z KSeF i wgrane faktury.') . '</span></a>';
    $side = '<aside class="side" aria-label="Automatyczne wiadomości">' . $books . '<div class="card pad sec"><div class="hrow"><h2>Wyślemy sami</h2><a class="link" href="' . P . '?a=settings#auto">Ustawienia</a></div>'
        . '<div class="sched">' . ($up ?: '<span class="mut">Nic nie czeka w kolejce. Przypomnienia pojawią się tu, gdy wyślesz fakturę.</span>') . '</div></div>'
        . ($lastPaid ? '<div class="dark-card"><span class="k">Ostatnia wpłata</span><span class="v">' . e(json_decode($lastPaid['buyer'], true)['name'] ?? '') . ' · ' . money((int)($lastPaid['paid_amount'] ?: $lastPaid['gross']), $lastPaid['currency'] ?? 'PLN') . '</span><span class="s">Faktura ' . e($lastPaid['number']) . ', ' . e(pl_date($lastPaid['paid_at'])) . '</span></div>' : '')
        . '</aside>';
    $acts = '<form class="search" role="search" method="get" action="' . P . '"><input type="hidden" name="a" value="list"><input type="hidden" name="t" value="' . e($tab) . '"><input type="hidden" name="y" value="' . $y . '"><input type="hidden" name="m" value="' . $m . '">' . icon('search') . '<label class="sr" for="q">Szukaj faktury</label><input id="q" type="search" name="q" value="' . e($q) . '" placeholder="Szukaj klienta lub numeru"></form>'
        . '<a class="btn" href="' . P . '?a=new">Nowa faktura ' . icon('plus') . '</a>';
    page('Faktury', 'list', $kpi . '<div class="cols">' . $table . $side . '</div>', 'Miesiąc księgowy: ' . $periodTxt, $acts);
}

// ---------- formularz ----------
function view_form(?array $inv): never {
    if ($inv && !can_edit($inv)) { flash('!Wysłanej faktury nie edytujemy. Jeśli coś trzeba zmienić, wystaw korektę.'); redirect(P . '?a=view&id=' . $inv['id']); }
    $f = $_SESSION['form'] ?? null; unset($_SESSION['form']);
    $b = $f ? client_from($f) : ($inv['buyer'] ?? ['nip' => '', 'name' => '', 'addr1' => '', 'addr2' => '', 'email' => '', 'cc' => '']);
    $items = $f ? array_values((array)($f['items'] ?? [])) : ($inv ? array_map(fn($i) => ['name' => $i['name'], 'desc' => $i['desc'], 'qty' => qty_fmt((float)$i['qty']), 'unit' => $i['unit'], 'price' => money((int)$i['price'], false), 'vat' => $i['vat']], $inv['calc']['items']) : []);
    if (!$items) $items = [['name' => '', 'desc' => '', 'qty' => '1', 'unit' => 'usł.', 'price' => '', 'vat' => '23']];
    $issue = $f['issue_date'] ?? ($inv['issue_date'] ?? today());
    $term = (int)($f['term_days'] ?? ($inv['term_days'] ?? setting('term_days')));
    $due = $f['due_date'] ?? ($inv['due_date'] ?? date('Y-m-d', strtotime($issue . " +$term days")));
    $clients = db()->query('SELECT id, nip, name, addr1, addr2, country, phone, email, cc, tpl FROM clients ORDER BY name')->fetchAll();
    if (!$inv && !$f && ($cid = (int)($_GET['client'] ?? 0))) foreach ($clients as $c) if ((int)$c['id'] === $cid) $b = $c;
    $opts = '<option value="">Nowy klient</option>';
    foreach ($clients as $c) $opts .= '<option value="' . $c['id'] . '"' . ((int)($inv['client_id'] ?? ($b['id'] ?? 0)) === (int)$c['id'] ? ' selected' : '') . '>' . e($c['name']) . '</option>';
    $vat = fn($sel) => implode('', array_map(fn($k, $l) => '<option value="' . $k . '"' . ((string)$sel === (string)$k ? ' selected' : '') . '>' . $l . '</option>', array_keys(vat_rates()), vat_rates()));
    $rows = '';
    foreach ($items as $n => $it) $rows .= item_row((string)$n, $it, $vat);
    $tpl = item_row('__N__', ['name' => '', 'desc' => '', 'qty' => '1', 'unit' => 'usł.', 'price' => '', 'vat' => '23'], $vat);
    $pills = '';
    foreach ([7, 14, 21, 30] as $d) $pills .= '<button type="button" data-term="' . $d . '"' . ($term === $d ? ' class="on"' : '') . '>' . $d . ' dni</button>';
    $v = fn($k) => e((string)($b[$k] ?? ''));
    $num = $inv['number'] ?? null;
    $GLOBALS['pgcls'] = 'pg-form';
    $editWarn = ($inv && $inv['status'] !== 'draft')
        ? '<p class="editw">' . icon('info') . '<span>Edytujesz wystawioną fakturę ' . e((string)$inv['number']) . '. Numer zostaje ten sam.' . (!empty($inv['sent_at']) ? ' Klient dostał już wcześniejszą wersję, więc po zapisaniu wyślij mu ją ponownie.' : '') . ' W historii zapiszemy, co zmieniłeś.</span></p>'
        : '';
    $body = $editWarn . '<form class="sec" method="post" action="' . P . '?a=save" id="invform" autocomplete="off">' . csrf_field() . '<input type="hidden" name="id" value="' . ($inv['id'] ?? '') . '">'
        . '<script type="application/json" id="clients">' . json_encode($clients, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>'
        . '<div class="cols"><div class="wide sec">'
        // nabywca
        . '<section class="card pad sec"><div class="hrow"><h2>Nabywca</h2><label class="f" style="flex-direction:row;align-items:center;gap:10px"><span>Klient</span><select class="in" name="client_id" id="client_id" style="height:40px;min-width:200px">' . $opts . '</select></label></div>'
        . '<div class="grid2"><label class="f">NIP<div class="nipw"><input class="in" name="nip" id="nip" value="' . $v('nip') . '" inputmode="numeric" placeholder="np. 527-319-96-87"><button type="button" class="btn ghost sm" id="nipbtn" style="height:46px">Pobierz dane</button></div><span id="nipmsg" class="mut" style="font-size:13px"></span></label>'
        . '<label class="f">Nazwa firmy<input class="in" name="name" id="name" value="' . $v('name') . '" required></label>'
        . '<label class="f">Ulica i numer<input class="in" name="addr1" id="addr1" value="' . $v('addr1') . '"></label>'
        . '<label class="f">Kod pocztowy i miasto<input class="in" name="addr2" id="addr2" value="' . $v('addr2') . '"></label>'
        . '<label class="f">Kraj (tylko spoza Polski)<input class="in" name="country" id="country" value="' . $v('country') . '" placeholder="np. Stany Zjednoczone / United States"></label>'
        . '<label class="f">E-mail do faktur<input class="in" type="email" name="email" id="email" value="' . $v('email') . '"></label>'
        . '<label class="f">Kopia do (opcjonalnie)<input class="in" name="cc" id="cc" value="' . $v('cc') . '" placeholder="adresy po przecinku"></label>'
        . '<label class="f">Telefon do przypomnień SMS (opcjonalnie)<input class="in" type="tel" name="phone" id="phone" value="' . $v('phone') . '" placeholder="np. 600 100 200"></label></div>'
        . '<label class="check"><input type="checkbox" name="save_client" value="1" checked> Zapisz lub zaktualizuj klienta na liście</label></section>'
        // pozycje
        . '<section class="card pad sec"><h2>Pozycje <small>ceny netto</small></h2><div class="items" id="items">' . $rows . '</div>'
        . '<template id="itemtpl">' . $tpl . '</template>'
        . '<div class="hrow" style="align-items:flex-start;flex-wrap:wrap"><button type="button" class="btn ghost sm" id="additem">' . icon('plus') . ' Dodaj pozycję</button>'
        . '<div class="totals" id="totals"><div><span>Razem netto</span><b data-t="net">0,00 zł</b></div><div><span>VAT</span><b data-t="vat">0,00 zł</b></div><div class="g"><span>Razem brutto</span><b data-t="gross">0,00 zł</b></div></div></div></section>'
        . '<section class="card pad sec"><h2>Uwagi na fakturze</h2><textarea class="in" name="notes" rows="3" placeholder="Opcjonalnie, np. zakres prac lub numer zamówienia">' . e((string)($f['notes'] ?? ($inv['notes'] ?? ''))) . '</textarea></section>'
        . '</div><aside class="side">'
        . '<section class="card pad sec"><h2>Daty</h2>'
        . '<label class="f">Data wystawienia<input class="in" type="date" name="issue_date" id="issue_date" value="' . e($issue) . '"></label>'
        . '<label class="f">Data sprzedaży<input class="in" type="date" name="sale_date" value="' . e((string)($f['sale_date'] ?? ($inv['sale_date'] ?? $issue))) . '"></label>'
        . '<div class="f" style="display:flex;flex-direction:column;gap:8px;font-size:13px;color:var(--mut)">Termin płatności<div class="pills" id="pills">' . $pills . '</div></div>'
        . '<input type="hidden" name="term_days" id="term_days" value="' . $term . '">'
        . '<label class="f">Płatne do<input class="in" type="date" name="due_date" id="due_date" value="' . e($due) . '"></label>'
        . '<label class="f">Miesiąc księgowy<select class="in" name="book_ym" id="book_ym">' . book_opts((string)($f['book_ym'] ?? ($inv['book_ym'] ?? substr($issue, 0, 7)))) . '</select></label>'
        . '<label class="f">Miejsce wystawienia<input class="in" name="place" value="' . e((string)($f['place'] ?? ($inv['place'] ?? setting('place')))) . '"></label></section>'
        . '<section class="card pad sec"><h2>Waluta i język</h2>'
        . '<label class="f">Waluta<select class="in" name="currency" id="currency">' . implode('', array_map(fn($k, $l) => '<option value="' . $k . '"' . ($k === (string)($f['currency'] ?? ($inv['currency'] ?? 'PLN')) ? ' selected' : '') . '>' . $l . '</option>', array_keys(currencies()), currencies())) . '</select></label>'
        . '<label class="f">Język faktury<select class="in" name="lang" id="lang"><option value="pl">Polski</option><option value="pl-en"' . ((string)($f['lang'] ?? ($inv['lang'] ?? 'pl')) === 'pl-en' ? ' selected' : '') . '>Polski i angielski (klient zagraniczny)</option></select></label>'
        . '<span class="mut" style="font-size:13px">Dla klienta spoza UE wybierz stawkę „np.”: na fakturze pojawi się adnotacja o odwrotnym obciążeniu.</span>'
        . '<label class="check"><input type="checkbox" name="recurring" value="1"' . ((int)($f['recurring'] ?? ($inv['recurring'] ?? 0)) ? ' checked' : '') . '> Faktura cykliczna: co miesiąc przygotuj szkic kolejnej</label></section>'
        . '<section class="card pad sec"><h2>Przypomnienia</h2><label class="check"><input type="checkbox" name="reminders" value="1"' . ((int)($f['reminders'] ?? ($inv['reminders'] ?? 1)) ? ' checked' : '') . '> Wyślij przypomnienia i wezwania automatycznie</label>'
        . '<span class="mut" style="font-size:13px">Według harmonogramu z ustawień. Zatrzymają się same, gdy oznaczysz wpłatę.</span></section>'
        . '<section class="card pad sec"><h2>Numer</h2><span>' . ($num ? e($num) : 'Nadamy przy wystawieniu, kolejny: <b style="font-weight:500">' . e(next_number(substr($issue, 0, 7))[1]) . '</b>') . '</span></section>'
        . '</aside></div>'
        . '<div class="bar"><span class="note">Wyślemy z ' . e(smtp_enabled() ? setting('imap_user') : setting('mail_from')) . ', z PDF w załączniku i linkiem do faktury online.</span>'
        . '<a class="btn ghost" href="' . ($inv ? P . '?a=view&id=' . $inv['id'] : P . '?a=list') . '">Anuluj</a>'
        . (!$num ? '<button class="btn ghost" name="act" value="proforma" formnovalidate>' . (!empty($inv['proforma']) ? 'Zapisz proformę' : 'Zapisz jako proformę') . '</button>' : '')
        . '<button class="btn ghost" name="act" value="issue">' . ($num ? 'Zapisz' : 'Wystaw i zapisz') . '</button>'
        . '<button class="btn" name="act" value="send" data-confirm="Wysłać fakturę do {email}?">' . ($num ? 'Zapisz i wyślij' : 'Wystaw i wyślij') . ' ' . icon('arrow') . '</button></div>'
        . '</form>';
    $GLOBALS['back'] = $inv ? [P . '?a=view&id=' . $inv['id'], $num ? 'Faktura ' . $num : 'Szkic'] : [P . '?a=list', 'Faktury'];
    page($inv ? ($num ? 'Faktura ' . $num : (!empty($inv['proforma']) ? 'Proforma' : 'Szkic faktury')) : 'Nowa faktura', $inv ? 'list' : 'new', $body, $inv ? 'Edycja' : 'Wystaw w minutę');
}

function book_opts(string $sel): string {
    $o = ''; $base = strtotime(date('Y-m-01'));
    $list = [];
    for ($i = -6; $i <= 2; $i++) $list[] = date('Y-m', strtotime("$i months", $base));
    if (!in_array($sel, $list, true)) $list[] = $sel;
    sort($list);
    foreach ($list as $ym) { [$y, $m] = explode('-', $ym); $o .= '<option value="' . $ym . '"' . ($ym === $sel ? ' selected' : '') . '>' . pl_month((int)$m) . ' ' . $y . '</option>'; }
    return $o;
}

function item_row(string $n, array $it, callable $vat): string {
    $v = fn($k) => e((string)($it[$k] ?? ''));
    return '<div class="item" data-item>'
        . '<label class="f nm">Nazwa usługi<input class="in" name="items[' . $n . '][name]" value="' . $v('name') . '" placeholder="np. Projekt UI/UX aplikacji"></label>'
        . '<label class="f">Ilość<input class="in" name="items[' . $n . '][qty]" value="' . $v('qty') . '" inputmode="decimal" data-q></label>'
        . '<label class="f">Jedn.<input class="in" name="items[' . $n . '][unit]" value="' . $v('unit') . '"></label>'
        . '<label class="f">Cena netto<input class="in" name="items[' . $n . '][price]" value="' . $v('price') . '" inputmode="decimal" placeholder="0,00" data-p></label>'
        . '<label class="f">VAT<select class="in" name="items[' . $n . '][vat]" data-v>' . $vat($it['vat'] ?? '23') . '</select></label>'
        . '<button type="button" class="del" data-del aria-label="Usuń pozycję">×</button>'
        . '<label class="f full">Opis (opcjonalnie)<textarea class="in" name="items[' . $n . '][desc]" rows="2" style="min-height:64px">' . $v('desc') . '</textarea></label>'
        . '<span class="sum" data-s></span></div>';
}

// ---------- podgląd faktury ----------
function view_invoice(array $inv): never {
    $id = (int)$inv['id']; $st = inv_state($inv);
    $ev = db()->prepare('SELECT * FROM events WHERE invoice_id = ? ORDER BY at DESC, id DESC'); $ev->execute([$id]);
    $hist = '';
    foreach ($ev->fetchAll() as $e) $hist .= '<div class="it"><span class="d">' . date('d.m H:i', strtotime($e['at'])) . '</span><span' . ($e['kind'] === 'error' ? ' class="late-t"' : '') . '>' . e($e['msg']) . '</span></div>';
    $f = fn($action, $label, $cls = 'btn ghost', $extra = '', $conf = '') => '<form method="post" action="' . P . '?a=' . $action . '">' . csrf_field() . '<input type="hidden" name="id" value="' . $id . '">' . $extra . '<button class="' . $cls . '"' . ($conf !== '' ? ' data-confirm="' . e($conf) . '"' : '') . '>' . $label . '</button></form>';
    $acts = '';
    if (!empty($inv['proforma']) && $inv['status'] === 'draft') {
        $acts .= '<span class="pf-note">' . icon('eye') . ' Proforma: prognoza sprzedaży. Liczy się do statystyk, ale nie idzie do KSeF ani do księgowej i nie ma numeru.</span>'
            . $f('proforma_convert', 'Zamień na fakturę ' . icon('arrow'), 'btn');
    } elseif ($inv['status'] === 'draft') {
        $acts .= '<a class="btn" href="' . P . '?a=edit&id=' . $id . '">Dokończ i wystaw ' . icon('arrow') . '</a>';
    } elseif ($inv['status'] === 'issued') {
        $noMail = !filter_var(trim((string)($inv['buyer']['email'] ?? '')), FILTER_VALIDATE_EMAIL);
        $offMail = client_no_mail(isset($inv['client_id']) ? (int)$inv['client_id'] : null);
        $mb = fn($act, $label, $cls) => $noMail ? '<button type="button" class="' . $cls . '" data-mail="' . $act . '">' . $label . '</button>' : $f($act, $label, $cls, '', ($act === 'remind' ? 'Wysłać przypomnienie' : 'Wysłać fakturę ' . $inv['number']) . ' do ' . trim((string)$inv['buyer']['email']) . '?');
        if ($offMail) $acts .= '<span class="mut" style="font-size:14px">Temu klientowi nie wysyłamy faktur mailem (ustawienie w Klientach).</span>';
        else {
            $acts .= $mb('send', empty($inv['sent_at']) ? 'Wyślij do klienta' : 'Wyślij ponownie', empty($inv['sent_at']) ? 'btn' : 'btn ghost');
            if (!empty($inv['sent_at'])) $acts .= $mb('remind', 'Przypomnij teraz', 'btn ghost');
            if (!$noMail) { $bsv = block_svc($inv); $defFrom = !empty($inv['block_from']) ? (string)$inv['block_from'] : date('Y-m-d', strtotime('+1 day'));
                $acts .= '<details class="more" id="wezwanie"' . ((string)$inv['due_date'] < today() ? ' open' : '') . '><summary>Wezwanie do zapłaty</summary><form class="inl" method="post" action="' . P . '?a=demand">' . csrf_field() . '<input type="hidden" name="id" value="' . $id . '">'
                . '<label class="f">Rodzaj<select class="in" name="kind" required><option value="" selected disabled>Wybierz rodzaj</option><option value="overdue">Termin płatności minął</option><option value="w1">Wezwanie do zapłaty (7 dni)</option><option value="w2">Ostateczne wezwanie (z odsetkami)</option></select></label>'
                . '<label class="check"><input type="checkbox" name="blk" value="1" data-blk' . (!empty($inv['block_from']) || $bsv !== '' ? ' checked' : '') . '> Z blokadą usług do czasu opłacenia</label>'
                . '<div class="grid2" data-blkf><label class="f">Blokada od<input class="in" type="date" name="block_from" value="' . e($defFrom) . '"></label>'
                . '<label class="f">Co wstrzymujemy<input class="in" name="block_what" value="' . e((string)($inv['block_what'] ?? '') ?: $bsv) . '" placeholder="np. gazetek reklamowych"></label></div>'
                . '<span class="mut" style="font-size:13px">Klient dostanie przyciski „Opłać fakturę” i „Zapłacone”. Po dodaniu potwierdzenia przelewu usługi odblokują się same, a Ania dostanie plik.</span>'
                . '<div class="hrow" style="justify-content:flex-start;flex-wrap:wrap;gap:8px"><button class="btn" data-confirm="Wysłać wezwanie do ' . e(trim((string)$inv['buyer']['email'])) . '?" data-cyes-l="Tak, wyślij">Wyślij do klienta</button><button class="btn ghost" formaction="' . P . '?a=preview_mail">Podgląd do mnie</button></div></form></details>'; }
        }
        if ($noMail) $acts .= '<dialog class="mdlg" id="maildlg"><form method="post" action="' . P . '?a=set_email" class="sec">' . csrf_field() . '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="next" value="send">'
            . '<div class="hrow"><h2>Na jaki adres wysłać?</h2><button type="button" class="x" data-close aria-label="Zamknij">×</button></div>'
            . '<p class="mut" style="margin:0;font-size:14px">Przy tej fakturze nie ma e-maila klienta. Wpisz go, a od razu wyślemy wiadomość.</p>'
            . '<label class="f">E-mail klienta<input class="in" type="email" name="email" required autocomplete="email"></label>'
            . ($inv['client_id'] ? '<label class="check"><input type="checkbox" name="save_client" value="1" checked> Zapisz ten adres u klienta na przyszłość</label>' : '')
            . '<button class="btn">Zapisz i wyślij ' . icon('arrow') . '</button></form></dialog>';
        $acts .= '<details class="more"><summary>Oznacz jako opłaconą</summary><form class="inl" method="post" action="' . P . '?a=paid">' . csrf_field() . '<input type="hidden" name="id" value="' . $id . '">'
            . '<label class="f">Data wpłaty<input class="in" type="date" name="paid_date" value="' . today() . '"></label>'
            . '<label class="f">Kwota<input class="in" name="paid_amount" value="' . money((int)$inv['gross'], false) . '" inputmode="decimal"></label><button class="btn">Zapisz wpłatę</button></form></details>';
    }
    if (in_array($inv['status'], ['issued', 'paid'], true)) {
        $kinds = ['manual' => 'Przypomnienie (jakie pójdzie dziś)', 'new' => 'Mail z fakturą', 'overdue' => 'Termin płatności minął', 'block' => 'Wstrzymanie usługi (np. gazetek)', 'w1' => 'Wezwanie do zapłaty', 'w2' => 'Ostateczne wezwanie'];
        $acts .= '<details class="more"><summary>Wyślij podgląd do mnie</summary><form class="inl" method="post" action="' . P . '?a=preview_mail">' . csrf_field() . '<input type="hidden" name="id" value="' . $id . '">'
            . '<label class="f">Który mail<select class="in" name="kind">' . implode('', array_map(fn($k, $l) => '<option value="' . $k . '">' . $l . '</option>', array_keys($kinds), $kinds)) . '</select></label>'
            . '<label class="f">Na adres<input class="in" type="email" name="to" value="' . e(setting('mail_reply') ?: setting('imap_user')) . '"></label>'
            . '<button class="btn ghost sm">Wyślij podgląd</button><span class="mut" style="font-size:13px">Klient nic nie dostanie. W temacie będzie dopisek [Podgląd].</span></form></details>';
    }
    $tools = '';
    if ($inv['status'] !== 'draft') {
        $tools = '<div class="ias tb">' . bell($inv) . ia('eye', 'Podgląd PDF', P . '?a=pdf&id=' . $id, ['blank' => true]) . ia('download', 'Pobierz PDF', P . '?a=pdf&id=' . $id . '&dl=1')
            . ia('link', 'Kopiuj link dla klienta', '', ['data' => ' data-copy="' . e(pay_url($inv)) . '"'])
            . (can_edit($inv) ? ia('pencil', 'Edytuj', P . '?a=edit&id=' . $id) : '')
            . ia('refresh', 'Wystaw ponownie', '', ['post' => 'duplicate', 'id' => $id])
            . imore([['external', 'Faktura online (jak widzi klient)', pay_url($inv), ['blank' => true]], ['copy', 'Nowa faktura dla tego klienta', P . '?a=new' . (!empty($inv['client_id']) ? '&client=' . $inv['client_id'] : '')]]) . '</div>';
    }
    if ($inv['status'] === 'paid') $acts .= $f('unpaid', 'Cofnij oznaczenie wpłaty');
    [$wt, $wc] = when_text($inv);
    $kv = '<div class="ihero"><span class="ik">' . e($inv['buyer']['name'] ?? 'Bez nabywcy') . '</span><span class="iv">' . money((int)$inv['gross'], $inv['currency'] ?? 'PLN') . '</span>' . pln_hint((int)$inv['gross'], $inv['currency'] ?? 'PLN')
        . '<span class="is">' . state_chip($inv) . ($wt !== '' && $st !== 'today' ? '<span class="' . $wc . '">' . e($wt) . '</span>' : '') . '</span></div>'
        . '<div class="kv">'
        . '<div><span>Termin</span><span>' . e(pl_date($inv['due_date'])) . '</span></div>'
        . '<div><span>Wystawiona</span><span>' . e(pl_date($inv['issue_date'])) . '</span></div>'
        . ($inv['sent_at'] ? '<div><span>Wysłana</span><span>' . e(date('d.m.Y H:i', strtotime($inv['sent_at']))) . '</span></div>' : '')
        . (!empty($inv['opened_at']) ? '<div><span>Mail otwarty</span><span>' . e(date('d.m.Y H:i', strtotime($inv['opened_at']))) . '</span></div>' : '')
        . ($inv['viewed_at'] ? '<div><span>Faktura online</span><span>' . e(date('d.m.Y H:i', strtotime($inv['viewed_at']))) . '</span></div>' : '')
        . ($inv['paid_at'] ? '<div><span>Wpłata</span><span class="ok-t">' . e(pl_date($inv['paid_at'])) . ', ' . money((int)$inv['paid_amount'], $inv['currency'] ?? 'PLN') . '</span></div>' : '')
        . '</div>';
    $decl = '';
    if (!empty($inv['declared_at']) && $inv['status'] === 'issued') {
        $decl = '<div class="card pad sec" style="border-color:#C9D3FB"><h2>Klient zgłosił wpłatę</h2><span class="mut" style="font-size:14px">' . e(date('d.m.Y H:i', strtotime($inv['declared_at']))) . '. Przypomnienia wstrzymane. Gdy pieniądze dotrą, potwierdź wpłatę.</span>'
            . $f('paid', 'Potwierdź wpłatę', 'btn', '<input type="hidden" name="paid_date" value="' . today() . '">') . $f('undeclare', 'Wpłata nie dotarła') . '</div>';
    }
    $auto = '';
    if ($inv['status'] === 'issued') {
        $sent = reminders_sent($id); $pl = '';
        foreach (reminder_plan($inv) as $k => $d) {
            $done = in_array($k, $sent, true);
            $pl .= '<div class="it"><span class="d">' . date('d.m', strtotime($d)) . '</span><div><b' . ($done ? ' class="mut"' : '') . '>' . e(reminder_label($k)) . '</b><small>' . ($done ? 'załatwione' : ($inv['reminders'] ? 'wyślemy rano' : 'wyłączone')) . '</small></div></div>';
        }
        $auto = '<div class="card pad sec"><h2>Przypomnienia</h2><div class="sched">' . $pl . '</div>'
            . $f('auto', $inv['reminders'] ? 'Wyłącz dla tej faktury' : 'Włącz dla tej faktury', 'link', $inv['reminders'] ? '' : '<input type="hidden" name="on" value="1">')
            . (empty($inv['sent_at']) ? '<span class="mut" style="font-size:13px">Ruszą po wysłaniu faktury do klienta.</span>' : '') . '</div>';
    }
    $ksef = '';
    if ($inv['status'] !== 'draft') {
        $ks = (string)($inv['ksef_state'] ?? '');
        $kbody = '';
        if (!empty($inv['ksef'])) $kbody .= '<div class="kv"><div><span>Status</span><span class="chip paid">Przyjęta</span></div><div><span>Numer KSeF</span></div><div><b style="font-weight:500;word-break:break-all">' . e((string)$inv['ksef']) . '</b></div></div>';
        elseif ($ks === 'external') $kbody .= '<div class="kv"><div><span>Status</span><span class="chip paid">W KSeF</span></div></div><span class="mut" style="font-size:13px">Wysłana do KSeF z innego programu. Panel jej nie wysyła.</span>';
        elseif ($ks === 'skip' || client_no_ksef(isset($inv['client_id']) ? (int)$inv['client_id'] : null)) $kbody .= '<div class="kv"><div><span>Status</span><span class="chip draft">Bez KSeF</span></div></div><span class="mut" style="font-size:13px">Faktur tego klienta nie wysyłamy do KSeF (ustawienie w karcie klienta).</span>';
        elseif ($ks === 'pending') $kbody .= '<div class="kv"><div><span>Status</span><span class="chip today">Przetwarzanie</span></div></div>' . $f('ksef_poll', 'Sprawdź numer KSeF', 'btn ghost sm');
        elseif ($ks === 'rejected' || $ks === 'error') $kbody .= '<div class="kv"><div><span>Status</span><span class="chip late">' . ($ks === 'rejected' ? 'Odrzucona' : 'Błąd wysyłki') . '</span></div></div><span class="late-t" style="font-size:13px">' . e((string)$inv['ksef_error']) . '</span>';
        if (empty($inv['ksef']) && $ks !== 'pending' && $ks !== 'external' && in_array($inv['status'], ['issued', 'paid'], true)) {
            if (ksef_enabled()) $kbody .= $f('ksef_send', $ks === '' ? 'Wyślij do KSeF' : 'Wyślij do KSeF ponownie', 'btn' . ($ks === '' && empty($inv['source']) ? '' : ' ghost') . ' sm')
                . (!empty($inv['source']) ? '<span class="mut" style="font-size:13px">Faktura zaimportowana. Wyślij ją tylko wtedy, gdy nie trafiła do KSeF z innego programu.</span>' : '');
            else $kbody .= '<span class="mut" style="font-size:13px">Wpisz token KSeF w <a href="' . P . '?a=settings#ksef">ustawieniach</a>, a faktury będą trafiać do KSeF przy wystawieniu.</span>';
            if (!empty($inv['source'])) $kbody .= $f('ksef_external', 'Jest już w KSeF (wysłana z innego programu)', 'btn ghost sm');
            $kbody .= '<details class="more"><summary>Mam już numer KSeF</summary><form class="inl" method="post" action="' . P . '?a=ksef">' . csrf_field() . '<input type="hidden" name="id" value="' . $id . '"><label class="f">Numer KSeF faktury<input class="in" name="ksef" value="' . e((string)$inv['ksef']) . '"></label><button class="btn ghost sm">Zapisz</button></form></details>';
        }
        $kbody .= '<a class="link" href="' . P . '?a=ksef_xml&id=' . $id . '" style="font-size:11px">Pobierz XML (FA3)</a>';
        $ksef = '<div class="card pad sec" id="ksef"><h2>KSeF</h2>' . $kbody . '</div>';
    }
    if (!empty($inv['confirm_file'])) $ksef .= '<div class="card pad sec"><h2>Potwierdzenie przelewu</h2><span class="mut" style="font-size:13px">Klient przesłał ' . e(pl_date(substr((string)$inv['unblocked_at'], 0, 10))) . '.' . (($bs = block_svc($inv)) !== '' ? ' Publikacja ' . e($bs) . ' wznowiona automatycznie.' : '') . '</span><a class="link" href="' . P . '?a=confirm_file&id=' . $id . '" target="_blank">Otwórz potwierdzenie</a></div>';
    if (!empty($inv['orig'])) { $off = str_starts_with((string)$inv['orig'], 'off:');
        $ksef .= '<div class="card pad sec"><h2>Oryginał PDF</h2><span class="mut" style="font-size:13px">' . ($off ? 'Klient dostaje fakturę w wersji Lumio (dane i numer konta z ustawień). Oryginał z importu jest zachowany.' : 'Klient dostaje oryginalny PDF z importu. Pozycje i kwoty pochodzą z tego pliku.') . '</span>'
        . '<a class="link" href="' . P . '?a=orig_file&id=' . $id . '" target="_blank">Otwórz oryginał</a>' . $f('inv_reitems', 'Odczytaj pozycje z PDF jeszcze raz', 'btn ghost sm')
        . $f('orig_toggle', $off ? 'Wróć do oryginalnego PDF' : 'Pokazuj w wersji Lumio (aktualny numer konta)', 'btn ghost sm') . '</div>'; }
    $danger = '';
    if ($inv['status'] === 'draft') $danger = $f('delete', !empty($inv['proforma']) ? 'Usuń proformę' : 'Usuń szkic', 'link', '');
    elseif (can_delete($inv)) $danger = '<details class="more" id="usun"><summary>Usuń fakturę</summary><span class="mut" style="font-size:13px;display:block;margin-bottom:10px">' . (is_last_number($inv) ? 'To ostatni numer w miesiącu, więc zniknie bez luki w numeracji, a numer wróci do użycia.' : 'To nie jest ostatni numer w miesiącu, więc w numeracji zostanie luka. Księgowa może o nią zapytać.') . ' Usunięcia nie da się cofnąć. Jeśli klient już ją dostał, lepiej wystaw korektę.</span>' . $f('delete', 'Usuń fakturę ' . $inv['number'], 'btn danger') . '</details>';
    if ($inv['status'] === 'issued') $danger .= '<details class="more"><summary>Anuluj fakturę</summary><span class="mut" style="font-size:13px;display:block;margin-bottom:10px">Faktura zostaje w historii z numerem, ale przestaje być do zapłaty. Wysłanej fakturę lepiej skorygować.</span>' . $f('cancel', 'Anuluj fakturę', 'btn danger') . '</details>';
    $GLOBALS['pgcls'] = 'pg-inv';
    $body = '<div class="cols"><div class="wide"><div class="doc-wrap">' . invoice_doc($inv, P . '/assets/') . '</div></div>'
        . '<aside class="side">' . $decl . '<div class="card pad sec">' . $kv . $tools . '<div class="acts-col">' . $acts . '</div>' . $danger . '</div>' . $auto . $ksef
        . '<div class="card pad sec"><h2>Historia</h2><div class="hist">' . ($hist ?: '<span class="mut">Brak zdarzeń.</span>') . '</div></div></aside></div>';
    $GLOBALS['back'] = [P . '?a=list', 'Faktury'];
    page($inv['number'] ? 'Faktura ' . $inv['number'] : (!empty($inv['proforma']) ? 'Proforma' : 'Szkic faktury'), 'list', $body, $inv['buyer']['name'] ?? '', '<a class="btn ghost" href="' . P . '?a=list">Wszystkie faktury</a>');
}

// ---------- klienci ----------
function view_clients(): never {
    $rows = db()->query('SELECT c.*, COUNT(i.id) AS n FROM clients c LEFT JOIN invoices i ON i.client_id = c.id GROUP BY c.id ORDER BY c.name')->fetchAll();
    $sums = [];
    foreach (db()->query("SELECT client_id, currency, status, SUM(gross) AS g FROM invoices WHERE status IN ('paid', 'issued') GROUP BY client_id, currency, status") as $r)
        $sums[(int)$r['client_id']][$r['status']][$r['currency']] = (int)$r['g'];
    $sumtxt = function (int $cid, string $st) use ($sums): string {
        $a = $sums[$cid][$st] ?? []; if (!$a) return money(0);
        return implode('<br>', array_map(fn($k, $v) => money($v, $k), array_keys($a), $a));
    };
    $edit = (int)($_GET['id'] ?? 0); $ec = ['id' => 0, 'nip' => '', 'name' => '', 'addr1' => '', 'addr2' => '', 'email' => '', 'cc' => '', 'phone' => ''];
    $tr = '';
    foreach ($rows as $c) {
        if ($c['id'] == $edit) $ec = $c;
        $tr .= '<tr class="row"><td class="c-cli"><span style="font-weight:500">' . e($c['name']) . '</span><span class="sub">' . e(trim($c['nip'] . ' · ' . $c['email'], ' ·')) . '</span></td>'
            . '<td class="c-due nw">' . (int)$c['n'] . ' ' . plural((int)$c['n'], 'faktura', 'faktury', 'faktur') . '</td>'
            . '<td class="c-amt r amt">' . $sumtxt((int)$c['id'], 'issued') . '<span class="sub">do zapłaty</span></td>'
            . '<td class="c-st r amt">' . $sumtxt((int)$c['id'], 'paid') . '<span class="sub">opłacone</span></td>'
            . '<td class="c-act r nw"><a class="link" href="' . P . '?a=new&client=' . $c['id'] . '">Faktura</a> &nbsp; <a class="link" href="' . P . '?a=clients&id=' . $c['id'] . '#edit">Edytuj</a></td></tr>';
    }
    $v = fn($k) => e((string)($ec[$k] ?? ''));
    $form = '<section class="card pad sec side" id="edit"><h2>' . ($ec['id'] ? 'Edytuj klienta' : 'Nowy klient') . '</h2><form class="inl" method="post" action="' . P . '?a=client_save">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$ec['id'] . '">'
        . '<label class="f">NIP<div class="nipw"><input class="in" name="nip" id="nip" value="' . $v('nip') . '"><button type="button" class="btn ghost sm" id="nipbtn" style="height:46px">Pobierz</button></div><span id="nipmsg" class="mut" style="font-size:13px"></span></label>'
        . '<label class="f">Nazwa firmy<input class="in" name="name" id="name" value="' . $v('name') . '" required></label>'
        . '<label class="f">Ulica i numer<input class="in" name="addr1" id="addr1" value="' . $v('addr1') . '"></label>'
        . '<label class="f">Kod pocztowy i miasto<input class="in" name="addr2" id="addr2" value="' . $v('addr2') . '"></label>'
        . '<label class="f">E-mail do faktur<input class="in" type="email" name="email" value="' . $v('email') . '"></label>'
        . '<label class="f">Kopia do<input class="in" name="cc" value="' . $v('cc') . '"></label>'
        . '<label class="f">Telefon do SMS<input class="in" type="tel" name="phone" value="' . $v('phone') . '"></label>'
        . '<label class="f">Strona firmy (do logo)<input class="in" name="website" value="' . $v('website') . '" placeholder="np. firma.pl"></label>'
        . '<label class="check"><input type="checkbox" name="no_mail" value="1"' . (!empty($ec['no_mail']) ? ' checked' : '') . '> Nie wysyłaj temu klientowi faktur mailem</label>'
        . '<label class="check"><input type="checkbox" name="no_ksef" value="1"' . (!empty($ec['no_ksef']) ? ' checked' : '') . '> Nie wysyłaj faktur tego klienta do KSeF</label>'
        . '<label class="check"><input type="checkbox" name="no_remind" value="1"' . (!empty($ec['no_remind']) ? ' checked' : '') . '> Nie wysyłaj temu klientowi przypomnień ani wezwań</label>'
        . '<label class="f">Wstrzymanie usługi przy zaległej fakturze (w środy o 10:00), np. „gazetek reklamowych”<input class="in" name="block_svc" value="' . e((string)($ec['block_svc'] ?? '')) . '" placeholder="puste = wyłączone"></label>'
        . '<label class="check"><input type="checkbox" name="auto_paid" value="1"' . (!empty($ec['auto_paid']) ? ' checked' : '') . '> Płaci sam ostatniego dnia miesiąca: oznaczaj faktury jako opłacone automatycznie</label>'
        . '<button class="btn">Zapisz klienta</button></form>'
        . ($ec['id'] ? '<form method="post" action="' . P . '?a=client_delete">' . csrf_field() . '<input type="hidden" name="id" value="' . (int)$ec['id'] . '"><button class="link" style="color:var(--red)">Usuń klienta</button></form><a class="link" href="' . P . '?a=clients">Anuluj</a>' : '') . '</section>';
    $list = '<section class="card wide">' . ($tr ? '<div class="tw"><table class="list cl"><thead><tr><th>Klient</th><th>Faktury</th><th class="r">Do zapłaty</th><th class="r">Opłacone</th><th><span class="sr">Akcje</span></th></tr></thead><tbody>' . $tr . '</tbody></table></div>' : '<div class="empty">Klienci zapiszą się sami przy pierwszej fakturze. Możesz też dodać ich tutaj.</div>') . '</section>';
    page('Klienci', 'clients', '<div class="cols">' . $list . $form . '</div>', count($rows) . ' ' . plural(count($rows), 'klient', 'klientów', 'klientów'), '<a class="btn" href="' . P . '?a=new">Nowa faktura ' . icon('plus') . '</a>');
}

// ---------- ustawienia ----------
function security_section(): string {
    $uid = (int)user_id(); $on = tfa_on($uid);
    $o = '<section class="card pad sec" id="bezp"><h2>Bezpieczeństwo</h2>';
    if (!$on && !empty($_SESSION['tfa_new'])) {
        $sec = (string)$_SESSION['tfa_new']; $s = db()->prepare('SELECT email FROM users WHERE id = ?'); $s->execute([$uid]); $em = (string)$s->fetchColumn();
        $o .= '<span class="mut" style="font-size:14px">1. Zeskanuj kod QR w aplikacji do kodów (Hasła na iPhonie, Google Authenticator, 1Password). 2. Wpisz 6 cyfr, które pokaże.</span>'
            . '<div class="hrow" style="justify-content:flex-start;align-items:center;flex-wrap:wrap;gap:20px"><img src="' . qr_png_datauri(tfa_uri($em, $sec), 5) . '" alt="Kod QR do aplikacji" width="180" height="180" style="image-rendering:pixelated;border:1px solid var(--line)">'
            . '<div style="display:flex;flex-direction:column;gap:6px;min-width:0"><a class="btn ghost sm" href="' . e(tfa_uri($em, $sec)) . '" style="align-self:flex-start">Dodaj na tym telefonie</a><span class="mut" style="font-size:13px">Albo wpisz klucz ręcznie:</span><code style="font-size:14px;word-break:break-all;letter-spacing:.06em">' . e(trim(chunk_split($sec, 4, ' '))) . '</code></div></div>'
            . '<form class="hrow" method="post" action="' . P . '?a=tfa_enable" style="justify-content:flex-start;flex-wrap:wrap">' . csrf_field() . '<input class="in" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="6" placeholder="123456" required style="max-width:160px;letter-spacing:.2em"><button class="btn">Włącz</button></form>';
    } elseif (!$on) {
        $o .= '<span class="mut" style="font-size:14px">Logowanie dwuetapowe jest wyłączone. Po włączeniu do hasła dochodzi kod z telefonu, więc samo wykradzione hasło nie wystarczy, żeby wejść do panelu.</span>'
            . '<form method="post" action="' . P . '?a=tfa_start">' . csrf_field() . '<button class="btn">' . icon('check') . ' Włącz logowanie dwuetapowe</button></form>';
    } else {
        $left = count(array_filter(explode(',', setting('totp_backup_' . $uid))));
        $o .= '<span class="chip paid" style="align-self:flex-start">Logowanie dwuetapowe włączone</span><span class="mut" style="font-size:14px">Przy logowaniu panel pyta o kod z aplikacji. Kody zapasowe: zostało ' . $left . ' z 8.</span>';
        if (!empty($_SESSION['tfa_codes'])) { $o .= '<div class="att" style="flex-direction:column;align-items:flex-start"><b>Kody zapasowe, każdy działa raz. Zapisz je teraz w menedżerze haseł, drugi raz ich nie pokażę.</b><code style="font-size:15px;line-height:1.8;letter-spacing:.06em">' . implode('<br>', array_map('e', $_SESSION['tfa_codes'])) . '</code></div>'; unset($_SESSION['tfa_codes']); }
        $o .= '<div class="hrow" style="justify-content:flex-start;flex-wrap:wrap"><form method="post" action="' . P . '?a=tfa_codes">' . csrf_field() . '<button class="btn ghost sm">Nowe kody zapasowe</button></form></div>'
            . '<details class="more"><summary>Wyłącz logowanie dwuetapowe</summary><form class="grid3" method="post" action="' . P . '?a=tfa_disable" style="align-items:end">' . csrf_field()
            . '<label class="f">Hasło<input class="in" type="password" name="pass" autocomplete="current-password" required></label><label class="f">Kod z aplikacji<input class="in" name="code" inputmode="numeric" autocomplete="one-time-code" required></label><button class="btn ghost" data-confirm="Wyłączyć logowanie dwuetapowe?" data-csub="Do panelu znowu wystarczy samo hasło." data-cyes-l="Tak, wyłącz">Wyłącz</button></form></details>';
    }
    $o .= '<div class="hrow" style="justify-content:flex-start;flex-wrap:wrap;border-top:1px solid var(--line);padding-top:14px"><span class="mut" style="font-size:14px;flex:1;min-width:220px">Hasła do poczty, token KSeF, klucze API i SMS są w bazie zaszyfrowane. Gdy zalogujesz się z nowego urządzenia, dostaniesz maila.</span>'
        . '<form method="post" action="' . P . '?a=logout_all">' . csrf_field() . '<button class="btn ghost sm" data-confirm="Wylogować wszystkie inne urządzenia?" data-csub="Na tym urządzeniu zostaniesz zalogowany." data-cyes-l="Tak, wyloguj">Wyloguj inne urządzenia</button></form><form method="post" action="' . P . '?a=logout">' . csrf_field() . '<button class="btn ghost sm">' . icon('out') . ' Wyloguj się</button></form></div>';
    return $o . '</section>';
}
function view_settings(): never {
    $v = fn($k) => e(setting($k));
    $ch = fn($k) => setting($k) === '1' ? ' checked' : '';
    $in = fn($k, $l, $t = 'text', $x = '') => '<label class="f">' . $l . '<input class="in" type="' . $t . '" name="' . $k . '" value="' . $v($k) . '"' . $x . '></label>';
    [, $nextNum] = next_number(date('Y-m'));
    $last = (int)setting('last_cron');
    $body = '<form class="sec" method="post" action="' . P . '?a=settings_save">' . csrf_field() . '<input type="hidden" name="_main" value="1">'
        . '<div class="cols"><div class="wide sec">'
        . '<section class="card pad sec"><h2>Sprzedawca</h2><div class="grid2">' . $in('seller_name', 'Nazwa firmy (jak na fakturze)') . $in('owner_name', 'Imię i nazwisko (podpis w mailach)') . $in('owner_first', 'Imię (powitanie na pulpicie)') . $in('seller_nip', 'NIP') . $in('seller_addr1', 'Ulica i numer') . $in('seller_addr2', 'Kod pocztowy i miasto') . $in('seller_email', 'E-mail na fakturze', 'email') . $in('seller_phone', 'Telefon') . '</div></section>'
        . '<section class="card pad sec"><h2>Konto bankowe</h2><div class="grid2">' . $in('bank_account', 'Numer konta (26 cyfr)', 'text', ' inputmode="numeric" placeholder="00 0000 0000 0000 0000 0000 0000"') . $in('bank_name', 'Nazwa banku') . $in('bank_swift', 'SWIFT / BIC (dla klientów zagranicznych)') . '</div>' . (setting('bank_swift') !== '' && bank_swift() === '' ? '<span class="late-t" style="font-size:14px">SWIFT / BIC to kod banku z 8 lub 11 znaków, np. INGBPLPW dla ING Banku Śląskiego, a nie numer konta. Popraw go, bo KSeF odrzuci fakturę z błędnym kodem.</span>' : '')
        . (nrb_digits(setting('bank_account')) === '' ? '<span class="late-t" style="font-size:14px">Uzupełnij numer konta, zanim wyślesz pierwszą fakturę. Pojawi się na fakturze, w mailach i na stronie płatności.</span>' : '') . '</section>'
        . '<section class="card pad sec"><h2>Faktury</h2><div class="grid3">' . $in('place', 'Miejsce wystawienia') . $in('term_days', 'Domyślny termin (dni)', 'number', ' min="0" max="120"')
        . '<label class="f">Następny numer w tym miesiącu<input class="in" type="number" name="next_seq" min="1" placeholder="' . e(explode('/', $nextNum)[0]) . '"></label></div>'
        . '<span class="mut" style="font-size:13px">Numeracja: kolejny numer / miesiąc / rok, np. ' . e($nextNum) . '. Zmień tylko, gdy w tym miesiącu wystawiłeś już faktury poza panelem.</span>'
        . $in('footer_note', 'Podziękowanie na dole faktury') . '</section>'
        . '<section class="card pad sec" id="auto"><h2>Przypomnienia i wezwania</h2>'
        . '<label class="check"><input type="checkbox" name="r_before_on" value="1"' . $ch('r_before_on') . '> Przypomnienie <input class="in" type="number" name="r_before_days" value="' . $v('r_before_days') . '" min="1" max="14" style="width:72px;height:34px;padding:0 8px"> dni przed terminem</label>'
        . '<label class="check"><input type="checkbox" name="r_due_on" value="1"' . $ch('r_due_on') . '> W dniu terminu: „Dziś mija termin płatności”</label>'
        . '<label class="check"><input type="checkbox" name="r_w1_on" value="1"' . $ch('r_w1_on') . '> Wezwanie do zapłaty <input class="in" type="number" name="r_w1_days" value="' . $v('r_w1_days') . '" min="1" max="30" style="width:72px;height:34px;padding:0 8px"> dni po terminie, z 7 dniami na wpłatę</label>'
        . '<label class="check"><input type="checkbox" name="r_w2_on" value="1"' . $ch('r_w2_on') . '> Ostateczne wezwanie <input class="in" type="number" name="r_w2_days" value="' . $v('r_w2_days') . '" min="2" max="90" style="width:72px;height:34px;padding:0 8px"> dni po terminie, z odsetkami i rekompensatą</label>'
        . '<div class="grid3">' . $in('interest_rate', 'Odsetki w transakcjach handlowych (% rocznie)') . '</div>'
        . '<span class="mut" style="font-size:13px">Od 1 lipca 2026 odsetki ustawowe za opóźnienie w transakcjach handlowych wynoszą 13,75% rocznie. Rekompensata: 40, 70 lub 100 euro zależnie od kwoty faktury. Wiadomości idą w dni robocze rano, a gdy klient zgłosi wpłatę albo oznaczysz fakturę jako opłaconą, przestają same.</span>'
        . '<span class="mut" style="font-size:13px">Ostatnie sprawdzenie: ' . ($last ? date('d.m.Y H:i', $last) : 'jeszcze nie było') . '</span></section>'
        . '</div><aside class="side">'
        . '<section class="card pad sec"><h2>Wysyłka maili</h2>' . $in('mail_from', 'Nadawca', 'email') . $in('mail_reply', 'Odpowiedzi i kopie na', 'email')
        . '<label class="check"><input type="checkbox" name="mail_copy" value="1"' . $ch('mail_copy') . '> Wysyłaj mi ukrytą kopię każdego maila</label>'
        . '<label class="check"><input type="checkbox" name="notify_open" value="1"' . $ch('notify_open') . '> Daj mi znać mailem, gdy klient otworzy maila lub fakturę online</label></section>'
        . '<button class="btn">Zapisz ustawienia</button></aside></div></form>'
        . '<section class="card pad sec" id="poczta"><h2>Poczta</h2>'
        . '<span class="mut" style="font-size:14px">Skrzynka, z której wychodzą faktury, przypomnienia i wezwania. Odpowiedzi klientów zobaczysz w zakładce Poczta. Hasło zapisujemy tylko w bazie panelu na serwerze.</span>'
        . '<form class="sec" method="post" action="' . P . '?a=mail_settings">' . csrf_field()
        . '<div class="grid2"><label class="f">Adres skrzynki<input class="in" type="email" name="imap_user" value="' . e(setting('imap_user')) . '"></label>'
        . '<label class="check"><input type="checkbox" name="block_on" value="1"' . (setting('block_on') === '1' ? ' checked' : '') . '> W środy o 10:00 wysyłaj zawiadomienia o wstrzymaniu usługi (klienci z ustawioną usługą, faktury po terminie)</label>'
        . '<label class="f">Hasło' . (setting('imap_pass') !== '' ? ' (zapisane, wpisz nowe, aby zmienić)' : '') . '<input class="in" type="password" name="imap_pass" autocomplete="new-password" placeholder="' . (setting('imap_pass') !== '' ? '••••••••••••' : 'hasło do skrzynki') . '"></label></div>'
        . '<details class="more"><summary>Serwer poczty</summary><div class="grid2"><label class="f">IMAP (odbieranie)<input class="in" name="imap_host" value="' . e(setting('imap_host')) . '"></label><label class="f">Port IMAP (SSL)<input class="in" name="imap_port" value="' . e(setting('imap_port')) . '"></label>'
        . '<label class="f">SMTP (wysyłka)<input class="in" name="smtp_host" value="' . e(setting('smtp_host')) . '"></label><label class="f">Port SMTP (SSL)<input class="in" name="smtp_port" value="' . e(setting('smtp_port')) . '"></label></div></details>'
        . '<label class="check"><input type="checkbox" name="smtp_on" value="1"' . (setting('smtp_on') === '1' ? ' checked' : '') . '> Wysyłaj faktury i przypomnienia z tej skrzynki (kopie trafią do folderu Wysłane)</label>'
        . '<div class="hrow" style="justify-content:flex-start;flex-wrap:wrap"><button class="btn ghost">Zapisz pocztę</button>' . (setting('imap_pass') !== '' ? '<label class="check" style="font-size:13px"><input type="checkbox" name="imap_pass_clear" value="1"> Usuń zapisane hasło</label>' : '') . '</div></form>'
        . (setting('imap_pass') !== '' ? '<form method="post" action="' . P . '?a=mail_check">' . csrf_field() . '<button class="link">Sprawdź połączenie ze skrzynką</button></form>' : '') . '</section>'
        . (function () { mail_acc('k'); $has = setting('imap_pass') !== '';
            $h = '<section class="card pad sec" id="kontakt"><h2>Druga skrzynka (opcjonalnie)</h2>'
            . '<span class="mut" style="font-size:14px">Jeśli masz drugi adres w tej samej domenie, podłącz go tutaj. W zakładce Poczta przełączysz się między skrzynkami. Serwer jest ten sam co dla głównej skrzynki.</span>'
            . '<form class="sec" method="post" action="' . P . '?a=mail_settings">' . csrf_field() . '<input type="hidden" name="acc" value="k">'
            . '<div class="grid2"><label class="f">Adres skrzynki<input class="in" type="email" name="imap_user" value="' . e(setting('imap_user')) . '"></label>'
            . '<label class="f">Hasło' . ($has ? ' (zapisane, wpisz nowe, aby zmienić)' : '') . '<input class="in" type="password" name="imap_pass" autocomplete="new-password" placeholder="' . ($has ? '••••••••••••' : 'hasło do skrzynki') . '"></label></div>'
            . '<div class="hrow" style="justify-content:flex-start;flex-wrap:wrap"><button class="btn ghost">Zapisz drugą skrzynkę</button>' . ($has ? '<label class="check" style="font-size:13px"><input type="checkbox" name="imap_pass_clear" value="1"> Usuń zapisane hasło</label>' : '') . '</div></form>'
            . ($has ? '<form method="post" action="' . P . '?a=mail_check">' . csrf_field() . '<input type="hidden" name="acc" value="k"><button class="link">Sprawdź połączenie ze skrzynką</button></form>' : '')
            . ($has ? '<form method="post" action="' . P . '?a=mail_swap">' . csrf_field() . '<button class="btn ghost sm">Wysyłaj faktury i przypomnienia z tej skrzynki</button></form>' : '') . '</section>';
            mail_acc('f'); return $h; })()
        . (function () { push_migrate(); $n = (int)db()->query('SELECT COUNT(*) FROM push_subs')->fetchColumn();
            return '<section class="card pad sec" id="push"><h2>Powiadomienia</h2><span class="mut" style="font-size:14px">Powiadomienia o nowych mailach oraz o tym, że klient otworzył fakturę. Na iPhonie działają w aplikacji dodanej do ekranu początkowego (Udostępnij, Do ekranu początkowego), na Macu w Safari, Chrome albo w aplikacji z Docka. Włącz je osobno na każdym urządzeniu.</span>'
            . '<div class="hrow" style="justify-content:flex-start;flex-wrap:wrap"><button type="button" class="btn" id="pushon">Włącz na tym urządzeniu</button><button type="button" class="btn ghost" id="pushoff" hidden>Wyłącz na tym urządzeniu</button><span class="mut" id="pushst" style="font-size:14px"></span></div>'
            . '<span class="mut" style="font-size:14px">Urządzenia z powiadomieniami: ' . $n . '.</span>'
            . ($n ? '<form method="post" action="' . P . '?a=push_test">' . csrf_field() . '<button class="link">Wyślij testowe powiadomienie</button></form>' : '') . '</section>'; })()
        . '<section class="card pad sec" id="sms"><h2>Przypomnienia SMS</h2>'
        . '<span class="mut" style="font-size:14px">SMS-y wysyłamy przez SMSAPI.pl. Załóż tam konto, w sekcji tokenów OAuth wygeneruj token z uprawnieniem do wysyłki SMS i wklej go tutaj. SMS idzie tylko do klientów z wpisanym telefonem.</span>'
        . '<form class="sec" method="post" action="' . P . '?a=sms_settings">' . csrf_field()
        . '<div class="grid2"><label class="f">Token SMSAPI' . (setting('sms_token') !== '' ? ' (zapisany, wpisz nowy, aby zmienić)' : '') . '<input class="in" type="password" name="sms_token" autocomplete="off" placeholder="' . (setting('sms_token') !== '' ? '••••••••••••' : 'wklej token') . '"></label>'
        . '<label class="f">Nazwa nadawcy (zarejestrowana w SMSAPI, puste = Test)<input class="in" name="sms_from" maxlength="11" value="' . e(setting('sms_from')) . '" placeholder="np. Lumio"></label></div>'
        . '<label class="check"><input type="checkbox" name="sms_on" value="1"' . (setting('sms_on') === '1' ? ' checked' : '') . '> Wysyłaj przypomnienia SMS</label>'
        . '<div class="grid2"><label class="check"><input type="checkbox" name="sms_before" value="1"' . (setting('sms_before') === '1' ? ' checked' : '') . '> Przed terminem</label><label class="check"><input type="checkbox" name="sms_due" value="1"' . (setting('sms_due') === '1' ? ' checked' : '') . '> W dniu terminu</label>'
        . '<label class="check"><input type="checkbox" name="sms_w1" value="1"' . (setting('sms_w1') === '1' ? ' checked' : '') . '> Wezwanie do zapłaty</label><label class="check"><input type="checkbox" name="sms_w2" value="1"' . (setting('sms_w2') === '1' ? ' checked' : '') . '> Ostateczne wezwanie</label>'
        . '<label class="check"><input type="checkbox" name="sms_manual" value="1"' . (setting('sms_manual') === '1' ? ' checked' : '') . '> Przy „Przypomnij teraz”</label></div>'
        . '<input type="hidden" name="sms_api" value="' . e(setting('sms_api')) . '">'
        . '<div class="hrow" style="justify-content:flex-start;flex-wrap:wrap"><button class="btn ghost">Zapisz SMS</button>' . (setting('sms_token') !== '' ? '<label class="check" style="font-size:13px"><input type="checkbox" name="sms_token_clear" value="1"> Usuń zapisany token</label>' : '') . '</div></form>'
        . (setting('sms_token') !== '' ? '<form class="hrow" method="post" action="' . P . '?a=sms_test" style="justify-content:flex-start;flex-wrap:wrap">' . csrf_field() . '<input class="in" type="tel" name="to" value="534154230" style="max-width:220px"><button class="btn ghost sm">Wyślij testowy SMS</button></form>' : '') . '</section>'
        . '<section class="card pad sec" id="ksef"><h2>KSeF</h2>'
        . '<span class="mut" style="font-size:14px">Panel łączy się z KSeF tokenem z Aplikacji Podatnika (uprawnienia: wystawianie i przeglądanie faktur). Token zapisujemy tylko w bazie panelu na serwerze.</span>'
        . '<form class="sec" method="post" action="' . P . '?a=settings_save">' . csrf_field()
        . '<div class="grid2"><label class="f">Środowisko<select class="in" name="ksef_env">' . implode('', array_map(fn($k) => '<option value="' . $k . '"' . (setting('ksef_env') === $k ? ' selected' : '') . '>' . ucfirst(KSEF_ENV[$k]['name']) . '</option>', array_keys(KSEF_ENV))) . '</select></label>'
        . '<label class="f">Token KSeF' . (setting('ksef_token') !== '' ? ' (zapisany, wpisz nowy, aby zmienić)' : '') . '<input class="in" type="password" name="ksef_token" autocomplete="off" placeholder="' . (setting('ksef_token') !== '' ? '••••••••••••' : 'wklej token') . '"></label></div>'
        . '<label class="check"><input type="checkbox" name="ksef_auto" value="1"' . (setting('ksef_auto') === '1' ? ' checked' : '') . '> Wysyłaj do KSeF automatycznie przy wystawieniu faktury</label>'
        . '<label class="f">Podstawa zwolnienia dla stawki „zw.” (jeśli używasz)<input class="in" name="zw_basis" value="' . e(setting('zw_basis')) . '" placeholder="np. art. 113 ust. 1 ustawy o VAT"></label>'
        . '<input type="hidden" name="_ksef" value="1">'
        . '<div class="hrow" style="justify-content:flex-start;flex-wrap:wrap"><button class="btn ghost">Zapisz KSeF</button>' . (setting('ksef_token') !== '' ? '<label class="check" style="font-size:13px"><input type="checkbox" name="ksef_token_clear" value="1"> Usuń zapisany token</label>' : '') . '</div></form>'
        . (setting('ksef_token') !== '' ? '<form method="post" action="' . P . '?a=ksef_check">' . csrf_field() . '<button class="link">Sprawdź połączenie z KSeF</button></form>' : '') . '</section>'
        . '<section class="card pad sec" id="import"><h2>Import faktur z PDF</h2><span class="mut" style="font-size:14px">Wgraj PDF-y faktur, nawet kilkadziesiąt naraz. Panel odczyta numer, daty, kontrahenta i kwoty, a potem sam rozdzieli je na sprzedaż (Faktury) i koszty (Księgowość, w miesiącu z daty wystawienia). Przed zapisem zobaczysz wszystko do sprawdzenia. Działa z PDF-ami z programów do faktur; skanów i zdjęć nie odczyta, te dodaj w Księgowości.</span>'
        . '<form class="hrow" method="post" action="' . P . '?a=import" enctype="multipart/form-data" style="justify-content:flex-start;flex-wrap:wrap">' . csrf_field() . '<input class="in" type="file" name="files[]" multiple accept=".pdf,application/pdf,.json,application/json" required style="max-width:420px;padding-top:10px"><button class="btn ghost">Odczytaj faktury</button></form></section>'
        . books_settings_section()
        . security_section()
        . (function () {
            $rows = ''; foreach (db()->query('SELECT id, email, created FROM users ORDER BY id')->fetchAll() as $u)
                $rows .= '<li class="hrow" style="padding:10px 0;border-top:1px solid var(--line2)"><span><b style="font-weight:500">' . e($u['email']) . '</b><br><span class="mut" style="font-size:13px">' . ((int)$u['id'] === user_id() ? 'To Ty · ' : '') . 'od ' . e(pl_date(substr((string)$u['created'], 0, 10))) . '</span></span>'
                    . ((int)$u['id'] !== user_id() ? '<form method="post" action="' . P . '?a=user_remove">' . csrf_field() . '<input type="hidden" name="uid" value="' . (int)$u['id'] . '"><button class="btn sm danger" data-confirm="Usunąć dostęp dla ' . e($u['email']) . '?" data-cyes-l="Tak, usuń">Usuń dostęp</button></form>' : '') . '</li>';
            foreach (invites_pending() as $h => [$em, $exp]) $rows .= '<li class="hrow" style="padding:10px 0;border-top:1px solid var(--line2)"><span><b style="font-weight:500">' . e($em) . '</b><br><span class="mut" style="font-size:13px">Zaproszenie ważne do ' . e(pl_date(date('Y-m-d', $exp))) . '</span></span><form method="post" action="' . P . '?a=invite_cancel">' . csrf_field() . '<input type="hidden" name="h" value="' . e($h) . '"><button class="btn sm ghost">Anuluj</button></form></li>';
            $last = $_SESSION['invite_link'] ?? null; unset($_SESSION['invite_link']);
            return '<section class="card pad sec" id="dostep"><h2>Dostęp do panelu</h2><span class="mut" style="font-size:14px">Osoby, które mogą logować się do panelu. Zaproszony sam ustawia swoje hasło.</span><ul style="list-style:none;margin:8px 0 0;padding:0">' . $rows . '</ul>'
                . ($last ? '<label class="f">Link zaproszenia dla ' . e($last[0]) . '<input class="in" readonly value="' . e($last[1]) . '" onclick="this.select()"></label>' : '')
                . '<form class="hrow" method="post" action="' . P . '?a=user_invite" style="justify-content:flex-start;flex-wrap:wrap">' . csrf_field() . '<input class="in" type="email" name="email" placeholder="adres e-mail" required style="max-width:320px"><button class="btn ghost">Zaproś</button></form></section>'; })()
        . '<div class="cols"><section class="card pad sec wide"><h2>Hasło</h2><form class="grid3" method="post" action="' . P . '?a=password" style="align-items:end">' . csrf_field()
        . '<label class="f">Obecne hasło<input class="in" type="password" name="old" autocomplete="current-password" required></label><label class="f">Nowe hasło<input class="in" type="password" name="new" minlength="10" autocomplete="new-password" required></label><button class="btn ghost">Zmień hasło</button></form></section>'
        . '<section class="card pad sec side"><h2>Test wysyłki</h2><span class="mut" style="font-size:14px">Wyśle krótką wiadomość na adres z pola „Odpowiedzi i kopie na”.</span><form method="post" action="' . P . '?a=testmail">' . csrf_field() . '<button class="btn ghost">Wyślij test</button></form>'
        . '<form method="post" action="' . P . '?a=run">' . csrf_field() . '<button class="link">Sprawdź przypomnienia teraz</button></form></section></div>';
    page('Ustawienia', 'settings', $body, 'Panel faktur');
}


// ---------- poczta ----------
function smtp_check(): void {
    $host = setting('smtp_host'); $port = (int)setting('smtp_port');
    $ctx = stream_context_create(['ssl' => ['verify_peer' => getenv('CV_PANEL_DEV') !== '1', 'verify_peer_name' => getenv('CV_PANEL_DEV') !== '1', 'peer_name' => $host]]);
    $sk = @stream_socket_client('ssl://' . $host . ':' . $port, $en, $es, 10, STREAM_CLIENT_CONNECT, $ctx);
    if (!$sk) throw new RuntimeException('brak połączenia z ' . $host . ':' . $port);
    stream_set_timeout($sk, 15);
    $rd = function () use ($sk) { $c = 0; while (($l = fgets($sk)) !== false) { $c = (int)substr($l, 0, 3); if (isset($l[3]) && $l[3] === ' ') break; } return $c; };
    $rd(); fwrite($sk, "EHLO lumioagency.pl\r\n"); $rd();
    fwrite($sk, "AUTH LOGIN\r\n"); $rd(); fwrite($sk, base64_encode(setting('imap_user')) . "\r\n"); $rd(); fwrite($sk, base64_encode(setting('imap_pass')) . "\r\n");
    $c = $rd(); fwrite($sk, "QUIT\r\n"); fclose($sk);
    if ($c !== 235) throw new RuntimeException('serwer nie przyjął loginu lub hasła');
}
function m_quote(string $q): string {
    return '<tr><td class="p" style="padding:26px 48px 0 48px"><div style="border-left:3px solid #E6E4DF;padding:4px 0 4px 16px;' . MF . 'font-size:14px;line-height:22px;color:#6B6B6B">' . nl2br(e(mb_substr($q, 0, 4000))) . '</div></td></tr>';
}
function mail_boxes(): array { return ['INBOX' => 'Odebrane', 'sent' => 'Wysłane']; }
function real_box(Imap $im, string $box): string { return $box === 'sent' ? sent_box($im) : 'INBOX'; }
function inv_links(string $txt): string {
    if (!preg_match_all('#\b(\d{1,4}/\d{1,2}/20\d{2})\b#', $txt, $m)) return '';
    $o = ''; $st = db()->prepare('SELECT id, number FROM invoices WHERE number = ?');
    foreach (array_unique($m[1]) as $n) { $st->execute([$n]); if ($r = $st->fetch()) $o .= '<a class="chip due" style="text-decoration:none" href="' . P . '?a=view&id=' . $r['id'] . '">Faktura ' . e($r['number']) . '</a> '; }
    return $o;
}
function acc_switch(string $box = 'INBOX'): string {
    $accs = mail_accounts(); if (!$accs['k']['on'] && mail_acc() === 'f') return '';
    $o = '';
    foreach (['k' => 'Oferty', 'f' => 'Faktury'] as $k => $lab) { $x = $accs[$k]; $o .= '<a href="' . P . '?a=inbox&acc=' . $k . '"' . (mail_acc() === $k ? ' class="on" aria-current="true"' : '') . '><span class="sw-l">' . $lab . ($x['on'] && $x['unseen'] ? ' <b class="cnt">' . $x['unseen'] . '</b>' : '') . '</span><span class="sw-e">' . e($x['user']) . '</span></a>'; }
    return '<nav class="seg accseg" aria-label="Skrzynka">' . $o . '</nav>';
}
function inbox_off(): never {
    $k = mail_acc() === 'k'; $u = setting('imap_user');
    page('Poczta', 'inbox', acc_switch() . '<section class="card pad sec"><h2>Podłącz skrzynkę ' . e($u) . '</h2><p class="mut" style="margin:0">' . ($k ? 'Wpisz hasło do skrzynki w ustawieniach. Zobaczysz tu zapytania z formularza i od klientów, a z każdego zrobisz wycenę jednym kliknięciem.' : 'Wpisz hasło do skrzynki w ustawieniach. Zobaczysz tu odpowiedzi klientów, a maile z fakturami będą wychodzić z tego adresu.') . '</p><a class="btn" style="align-self:flex-start" href="' . P . '?a=settings#' . ($k ? 'kontakt' : 'poczta') . '">Przejdź do ustawień</a></section>', $u);
}
function view_inbox(): never {
    if (!inbox_enabled()) inbox_off();
    $box = (string)($_GET['box'] ?? 'INBOX'); if (!isset(mail_boxes()[$box])) $box = 'INBOX';
    $pg = max(1, (int)($_GET['p'] ?? 1)); $per = 30;
    try {
        $im = imap_open_box(); $im->select(real_box($im, $box));
        $uids = $im->uids('ALL'); rsort($uids);
        $total = count($uids);
        $hs = $im->headers(array_slice($uids, ($pg - 1) * $per, $per));
        if ($box === 'INBOX') set_setting('imap_unseen', (string)count($im->uids('UNSEEN')));
        unset($im);
    } catch (Throwable $e) {
        page('Poczta', 'inbox', acc_switch() . '<div class="flash err">' . e($e->getMessage()) . '</div><a class="btn ghost" style="align-self:flex-start" href="' . P . '?a=settings#' . (mail_acc() === 'k' ? 'kontakt' : 'poczta') . '">Ustawienia poczty</a>', setting('imap_user'));
    }
    krsort($hs);
    $tr = '';
    foreach ($hs as $uid => $m) { try {
        $h = $m['h']; $unseen = stripos($m['flags'], '\\Seen') === false;
        [$nm, $ad] = mail_addr((string)($box === 'INBOX' ? ($h['from'] ?? '') : ($h['to'] ?? '')));
        $subj = mime_hdr_decode((string)($h['subject'] ?? '(bez tematu)'));
        $ts = strtotime((string)($h['date'] ?? '')) ?: 0;
        $when = $ts ? (date('Y-m-d', $ts) === today() ? date('H:i', $ts) : date('d.m.Y', $ts)) : '';
        $multi = stripos((string)($h['content-type'] ?? ''), 'multipart/mixed') !== false;
        $url = P . '?a=mail&box=' . urlencode($box) . '&uid=' . $uid . aq();
        $tr .= '<tr class="row' . ($unseen ? ' unseen' : '') . '" data-href="' . $url . '"><td class="c-chk"><input type="checkbox" name="uids[]" value="' . $uid . '" form="mdel" aria-label="Zaznacz"></td><td class="c-cli"><span' . ($unseen ? ' style="font-weight:500"' : '') . '>' . e($nm) . '</span><span class="sub">' . e($ad) . '</span></td>'
            . '<td class="c-num"><a class="mlink" href="' . $url . '"' . ($unseen ? ' style="font-weight:500"' : '') . '>' . e($subj) . '</a> ' . ($multi ? '<span class="mut" title="Załącznik">' . icon('clip') . '</span>' : '') . ' ' . inv_links($subj) . '</td>'
            . '<td class="c-amt r nw mut">' . e($when) . '</td></tr>';
    } catch (Throwable $e) { error_log('inbox uid ' . $uid . ': ' . $e->getMessage()); $tr .= '<tr class="row" data-href="' . P . '?a=mail&box=' . urlencode($box) . '&uid=' . $uid . aq() . '"><td class="c-chk"></td><td class="c-cli" colspan="2"><a class="mlink" href="' . P . '?a=mail&box=' . urlencode($box) . '&uid=' . $uid . aq() . '">Wiadomość, której nagłówka nie udało się odczytać</a></td><td></td></tr>'; } }
    $tabs = '';
    foreach (mail_boxes() as $k => $l) $tabs .= '<a href="' . P . '?a=inbox&box=' . urlencode($k) . aq() . '"' . ($k === $box ? ' class="on"' : '') . '>' . $l . ($k === 'INBOX' && (int)setting('imap_unseen') ? ' <span>' . (int)setting('imap_unseen') . '</span>' : '') . '</a>';
    $pages = $total > $per ? '<div class="hrow pad" style="justify-content:flex-end;gap:16px">' . ($pg > 1 ? '<a class="link" href="' . P . '?a=inbox&box=' . urlencode($box) . aq() . '&p=' . ($pg - 1) . '">Nowsze</a>' : '') . '<span class="mut" style="font-size:13px">' . (($pg - 1) * $per + 1) . '–' . min($total, $pg * $per) . ' z ' . $total . '</span>' . ($pg * $per < $total ? '<a class="link" href="' . P . '?a=inbox&box=' . urlencode($box) . aq() . '&p=' . ($pg + 1) . '">Starsze</a>' : '') . '</div>' : '';
    if ($box === 'sent' && setting('imap_append_err') !== '') $tr = '<tr><td colspan="4" class="late-t" style="padding:14px 20px">Ostatnia kopia nie trafiła do folderu Wysłane (' . e(setting('imap_append_err')) . '). Sama wiadomość wyszła.</td></tr>' . $tr;
    $body = acc_switch() . '<form id="mdel" method="post" action="' . P . '?a=mail_delete">' . csrf_field() . acc_field() . '<input type="hidden" name="box" value="' . e($box) . '"></form>'
        . '<section class="card"><nav class="tabs">' . $tabs . '<button class="link mdelbtn" form="mdel" hidden>Usuń zaznaczone</button></nav>' . ($tr ? '<div class="tw"><table class="list mails"><tbody>' . $tr . '</tbody></table></div>' : '<div class="empty">Brak wiadomości.</div>') . $pages . '</section>';
    page('Poczta', 'inbox', $body, setting('imap_user'), '<a class="btn ghost" href="' . P . '?a=inbox&box=' . urlencode($box) . aq() . '" data-refresh>' . icon('refresh') . ' Odbierz</a><a class="btn" href="' . P . '?a=compose' . aq() . '">Napisz ' . icon('plus') . '</a>');
}
function view_mail(): never {
    if (!inbox_enabled()) inbox_off();
    $box = ($_GET['box'] ?? '') === 'sent' ? 'sent' : 'INBOX'; $uid = (int)($_GET['uid'] ?? 0);
    try {
        $im = imap_open_box(); $im->select(real_box($im, $box));
        $raw = $im->raw($uid);
        if ($box === 'INBOX') { $im->flag($uid, '\\Seen'); set_setting('imap_unseen', (string)count($im->uids('UNSEEN'))); }
        unset($im);
    } catch (Throwable $e) { flash('!' . $e->getMessage()); redirect(P . '?a=inbox' . aq()); }
    $m = mime_parse($raw); $h = $m['h'];
    [$fn, $fa] = mail_addr((string)($h['from'] ?? '')); $subj = mime_hdr_decode((string)($h['subject'] ?? '(bez tematu)'));
    $ts = strtotime((string)($h['date'] ?? '')) ?: 0;
    $att = '';
    foreach ($m['att'] as $i => $a) if (empty($a[3]) || stripos($m['html'], 'cid:' . $a[3]) === false) $att .= '<a class="btn ghost sm" href="' . P . '?a=mail_att&box=' . urlencode($box) . '&uid=' . $uid . '&i=' . $i . aq() . '">' . icon('clip') . ' ' . e((string)$a[0]) . ' <span class="mut">' . e(size_fmt(strlen((string)$a[2]))) . '</span></a>';
    if ($m['html'] !== '') {
        $html = $m['html'];
        foreach ($m['att'] as $a) if (!empty($a[3]) && str_starts_with((string)$a[1], 'image/')) $html = str_ireplace('cid:' . $a[3], 'data:' . $a[1] . ';base64,' . base64_encode((string)$a[2]), $html);
        $html = preg_replace('#<(script|iframe|object|embed|form)[^>]*>.*?</\1>#is', '', $html);
        $content = '<iframe class="mframe" sandbox="allow-popups allow-popups-to-escape-sandbox" referrerpolicy="no-referrer" srcdoc="' . e('<base target="_blank"><style>body{font-family:Inter,Arial,sans-serif;margin:0;padding:0;color:#0B0B0B}img{max-width:100%;height:auto}</style>' . $html) . '"></iframe>';
    } else $content = '<div class="mtext">' . nl2br(e($m['text'])) . '</div>';
    $quote = 'Dnia ' . ($ts ? date('d.m.Y H:i', $ts) : '') . ' ' . $fn . ' <' . $fa . '> napisał(a):' . "\n" . mb_substr($m['text'], 0, 3000);
    $re = preg_match('/^re:/i', $subj) ? $subj : 'Re: ' . $subj;
    $body = '<div class="cols"><section class="card pad sec wide"><div class="mhead"><div><b style="font-weight:500">' . e($fn) . '</b> <span class="mut">&lt;' . e($fa) . '&gt;</span><div class="mut" style="font-size:13px">' . ($ts ? e(date('d.m.Y H:i', $ts)) : '') . (!empty($h['to']) ? ' · do ' . e(mime_hdr_decode((string)$h['to'])) : '') . '</div></div><div>' . inv_links($subj . ' ' . $m['text']) . '</div></div>'
        . ($att !== '' ? '<div class="hrow" style="justify-content:flex-start;flex-wrap:wrap;gap:8px">' . $att . '</div>' : '') . $content . '</section>'
        . '<aside class="side">' . '<section class="card pad sec" id="odp"><h2>Odpowiedz</h2><form class="inl" method="post" action="' . P . '?a=mail_send">' . csrf_field() . acc_field()
        . '<input type="hidden" name="irt" value="' . e((string)($h['message-id'] ?? '')) . '"><input type="hidden" name="refs" value="' . e((string)($h['references'] ?? '')) . '"><input type="hidden" name="quote" value="' . e($quote) . '">'
        . '<label class="f">Do<input class="in" name="to" value="' . e((string)($h['reply-to'] ?? '') !== '' ? mail_addr((string)$h['reply-to'])[1] : $fa) . '"></label>'
        . '<label class="f">Temat<input class="in" name="subject" value="' . e($re) . '"></label>'
        . '<label class="f">Treść<textarea class="in" name="body" rows="8" required>Dzień dobry,' . "\n\n\n" . 'Pozdrawiam' . "\n" . e(setting('owner_name') ?: setting('seller_name')) . '</textarea></label>'
        . inv_attach_select() . '<button class="btn">Wyślij ' . icon('arrow') . '</button></form></section>'
        . '<form method="post" action="' . P . '?a=mail_delete">' . csrf_field() . acc_field() . '<input type="hidden" name="uid" value="' . $uid . '"><input type="hidden" name="box" value="' . e($box) . '"><button class="link" style="color:var(--red)">Usuń wiadomość</button></form>'
        . ($box === 'INBOX' ? '<form method="post" action="' . P . '?a=mail_unseen">' . csrf_field() . acc_field() . '<input type="hidden" name="uid" value="' . $uid . '"><input type="hidden" name="box" value="' . e($box) . '"><button class="link">Oznacz jako nieprzeczytaną</button></form>' : '')
        . '</aside></div>';
    $GLOBALS['back'] = [P . '?a=inbox&box=' . urlencode($box) . aq(), $box === 'INBOX' ? 'Odebrane' : 'Wysłane'];
    $GLOBALS['pgcls'] = 'pg-sub';
    page($subj, 'inbox', $body, $box === 'INBOX' ? 'Odebrane' : 'Wysłane', '<a class="btn ghost" href="' . P . '?a=inbox&box=' . urlencode($box) . aq() . '">Wszystkie wiadomości</a>');
}
function inv_attach_select(int $sel = 0): string {
    $o = '<option value="">Bez załącznika</option>';
    foreach (db()->query("SELECT id, number, buyer FROM invoices WHERE status IN ('issued', 'paid') ORDER BY COALESCE(issue_date, created) DESC, id DESC LIMIT 40") as $r)
        $o .= '<option value="' . $r['id'] . '"' . ($sel === (int)$r['id'] ? ' selected' : '') . '>Faktura ' . e($r['number']) . ' · ' . e(mb_strimwidth((string)(json_decode($r['buyer'], true)['name'] ?? ''), 0, 40, '…')) . '</option>';
    return '<label class="f">Załącz fakturę (PDF)<select class="in" name="inv">' . $o . '</select></label>';
}
function size_fmt(int $b): string { return $b >= 1048576 ? round($b / 1048576, 1) . ' MB' : max(1, (int)round($b / 1024)) . ' kB'; }
function view_compose(): never {
    if (!inbox_enabled()) inbox_off();
    $inv = isset($_GET['inv']) ? invoice_by_id((int)$_GET['inv']) : null;
    $to = $inv ? (string)($inv['buyer']['email'] ?? '') : (filter_var((string)($_GET['to'] ?? ''), FILTER_VALIDATE_EMAIL) ? (string)$_GET['to'] : '');
    $body = '<section class="card pad sec" style="max-width:760px"><form class="inl" method="post" action="' . P . '?a=mail_send">' . csrf_field() . acc_field()
        . '<label class="f">Do<input class="in" name="to" value="' . e($to) . '" required placeholder="adres@firma.pl"></label>'
        . '<label class="f">Temat<input class="in" name="subject" value="' . e($inv ? 'Faktura ' . $inv['number'] : '') . '" required></label>'
        . '<label class="f">Treść<textarea class="in" name="body" rows="10" required>Dzień dobry,' . "\n\n\n" . 'Pozdrawiam' . "\n" . e(setting('owner_name') ?: setting('seller_name')) . '</textarea></label>'
        . inv_attach_select($inv ? (int)$inv['id'] : 0) . '<button class="btn" style="align-self:flex-start">Wyślij ' . icon('arrow') . '</button></form></section>';
    $GLOBALS['back'] = [P . '?a=inbox' . aq(), 'Poczta'];
    page('Nowa wiadomość', 'inbox', $body, 'z ' . setting('imap_user'));
}
