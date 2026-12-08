<?php
// Codzienne przypomnienia i wezwania. Wywoływane rano w dni robocze; bezpieczne przy wielokrotnym wywołaniu.
declare(strict_types=1);

require __DIR__ . '/lib/boot.php';
require __DIR__ . '/lib/reminders.php';
require_once __DIR__ . '/lib/ksef.php';
require_once __DIR__ . '/lib/books.php';
require_once __DIR__ . '/lib/mail.php';

header('Content-Type: application/json; charset=utf-8');
if (isset($_GET['mail'])) {
    require_once __DIR__ . '/lib/imap.php'; require_once __DIR__ . '/lib/mail.php';
    $n = 0; try { $n = push_mail_check(); } catch (Throwable $e) {}
    try { run_block_notices(); } catch (Throwable $e) {} // środy od 10:00, raz w tygodniu (gdy włączone)
    try { run_push_digest(); } catch (Throwable $e) {}   // dni robocze 9:00: push o fakturach do przypomnienia
    try { run_autoreply(); } catch (Throwable $e) {}     // odpowiedź automatyczna z no-reply i przekazanie do Ani
    echo '{"ok":true}'; exit;
}
header('X-Robots-Tag: noindex');
header('Cache-Control: no-store');
// pełne uruchomienie najwyżej raz na 10 minut, nawet jeśli ktoś obcy wywoła ten adres
if (time() - (int)setting('cron_full_at') < 600) { echo '{"ok":true}'; exit; }
set_setting('cron_full_at', (string)time());
$r = run_reminders();
$paid = run_auto_paid();
$rec = run_recurring();
ksef_poll_pending();
try { $books = run_books_auto(); } catch (Throwable $e) { $books = $e->getMessage(); }
echo '{"ok":true}';
