<?php
/*
 * Website admin: exams (questions by hand, from a question paper or with AI from a PDF),
 * results, students, contact messages; delete entries and download everything as a spreadsheet (CSV).
 *
 * Sign in at /admin.html (or here) with the password from contact-settings.php
 * ("password", or "password_sha256" + "salt" as the cPanel package writes it).
 * The data stays in the private contact-messages folder next to public_html.
 *
 * Pages: Overview, Exams and Results (admin-exams.php), Certificates and the AI's replies to messages
 * (admin-extras.php), Messages, Students, Website check (finds and moves away files that do not belong
 * on the website), Settings (contact details, notice, form emails, AI keys, AI replies, password).
 */

require __DIR__ . '/contact-storage.php';
require __DIR__ . '/admin-tools.php';
require __DIR__ . '/admin-exams.php';
require __DIR__ . '/admin-extras.php';
require __DIR__ . '/admin-shop.php';
require __DIR__ . '/admin-school.php';
require_once __DIR__ . '/admin-portal.php';
require __DIR__ . '/admin-pay.php';
require __DIR__ . '/admin-auto.php';
require_once __DIR__ . '/admin-security.php';
require __DIR__ . '/admin-slides.php';
require __DIR__ . '/admin-chat.php';
require __DIR__ . '/admin-super.php';
require_once __DIR__ . '/admin-vault.php';   // Exam Vault: who may open which exam, and each person's vault password
require_once __DIR__ . '/admin-share.php';   // sharing exams between teachers: ask, approve, share code, the admin's lock
require_once __DIR__ . '/admin-earn.php';    // teachers' earnings from exam fees, their wallets and payouts
require_once __DIR__ . '/admin-tm.php';      // Teacher Enterprise (teacher_enterprise_module/): menu, Set up page
require_once __DIR__ . '/admin-timing.php';  // Exam timing: when each student finished each exam, and the time on each question
require __DIR__ . '/db-export.php';

$GLOBALS['SITE_REV_WATCH'] = true;   // a change to exams, the shop, slides, notices… reaches open pages and the app (contact-storage.php)

const ADMIN_IDLE_SECONDS = 7200;      // signed out after 2 hours without a click
const ADMIN_MAX_WRONG = 10;           // wrong passwords per hour, per visitor
const ADMIN_PER_PAGE = 50;
const ADMIN_VIEWS = ['overview', 'exams', 'exam', 'results', 'result', 'certificates', 'shop', 'courses', 'messages', 'registrations', 'check', 'settings',
                     'school', 'teachers', 'notices', 'inbox', 'reports'];

header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; " .
       "img-src 'self' data: blob:; connect-src 'self' https:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");   // blob: a picture made smaller before it is sent

function h($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }

function admin_https() {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'
        || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
}

function admin_session_start() {
    session_name('sco_admin');
    site_session_cookie_check('sco_admin');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => admin_https(), 'httponly' => true,
                               'samesite' => 'Lax']);
    session_start();
    if (!empty($_SESSION['admin']) && time() - ($_SESSION['seen'] ?? 0) > ADMIN_IDLE_SECONDS) {
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['flash'] = 'You were signed out after two hours without activity. Please sign in again.';
    }
    if (!empty($_SESSION['admin'])) {
        $_SESSION['seen'] = time();
    }
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
}

/* A form sent from another website (its Origin header names another host) is refused. */
function admin_same_origin() {
    if (!isset($_SERVER['HTTP_ORIGIN'])) {
        return true;    // older browsers send no Origin; the form token still protects every change
    }
    $parts = parse_url((string) $_SERVER['HTTP_ORIGIN']);
    if (empty($parts['host'])) {
        return false;
    }
    list($site) = form_site_host();
    return strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '') === $site;
}

function admin_csrf_ok() {
    return hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['csrf'] ?? '')) && admin_same_origin();
}

/* Query parameters without the empty ones (and without page 1). */
function admin_params($params) {
    return array_filter($params, function ($v, $k) {
        return $v !== '' && $v !== null && !($k === 'page' && (int) $v === 1);
    }, ARRAY_FILTER_USE_BOTH);
}

function admin_url($params) {
    $anchor = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($params['#'] ?? ''));   // ids only: never a line break in a header
    unset($params['#']);
    $params = admin_params($params);
    return 'admin.php' . ($params ? '?' . http_build_query($params) : '') . ($anchor !== '' ? '#' . $anchor : '');
}

function admin_redirect($params = []) {
    foreach ($params as $k => $v) {           // a typed search or email goes back into the address: never a huge one
        $params[$k] = is_string($v) && strlen($v) > 300 ? (function_exists('mb_substr') ? mb_substr($v, 0, 300) : substr($v, 0, 300)) : $v;
    }
    header('Location: ' . admin_url($params), true, 303);
    exit;
}

function admin_flash($text) { $_SESSION['flash'] = $text; }

/* ---- Data: messages and registrations are in the website's database (site-db.php) ---- */

function admin_matches($row, $q) {
    return $q === '' || stripos(implode(' ', $row['c']), $q) !== false;
}

function admin_recent($row, $days) {
    $t = strtotime($row['c'][0]);
    return $t && $t >= time() - $days * 86400;
}

/* ---- Requests ---- */

admin_session_start();
$settings = contact_settings();
$hasPassword = contact_password_set($settings);
$dir = contact_storage_dir();
$signedIn = !empty($_SESSION['admin']);
$error = '';
$GLOBALS['admin_staff'] = null;                  // a teacher signed in (null: the owner)
if ($signedIn && !empty($_SESSION['staff'])) {
    $GLOBALS['admin_staff'] = admin_staff_sign_in((string) $_SESSION['staff'], null);
    if (!$GLOBALS['admin_staff']) {               // removed or turned off since: signed out at once
        $_SESSION = ['flash' => 'Your sign-in was turned off. Please ask the website owner.'];
        session_regenerate_id(true);
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        $signedIn = false;
    }
}
$staff = $GLOBALS['admin_staff'];
if ($signedIn && ($why = sec_session_problem($settings, $staff)) !== '') {   // 12 hours, "Sign out everyone", or a new password
    sec_log(sec_who($staff), 'session_end', true, $why);
    $_SESSION = ['flash' => $why];
    session_regenerate_id(true);
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    $signedIn = false;
    $GLOBALS['admin_staff'] = $staff = null;
}
$pending = $signedIn ? null : sec_pending();    // the password was right; the emailed code is still to come
if (!$pending) {
    sec_pending_end();
}
// Exam Vault: a teacher opens only the exams they made (exam-store.php); the main admin and System admins open every exam.
$GLOBALS['exam_viewer'] = $signedIn && $staff && $staff['role'] !== 'admin' ? strtolower((string) $staff['email']) : null;

/* A teacher's account (with $password: when it is right). Null when the database cannot be read. */
function admin_staff_sign_in($email, $password) {
    try {
        return $password === null ? (($s = staff_get($email)) && $s['active'] ? $s : null) : staff_check_password($email, $password);
    } catch (DbUnavailable | PDOException $e) {
        return null;
    }
}

$view = in_array($_REQUEST['view'] ?? '', array_merge(ADMIN_VIEWS, ADMIN_PORTAL_VIEWS, ADMIN_PAY_VIEWS, ADMIN_AUTO_VIEWS, ADMIN_SECURITY_VIEWS, ADMIN_SLIDES_VIEWS, ADMIN_CHAT_VIEWS, ADMIN_VAULT_VIEWS, ADMIN_SHARE_VIEWS, ADMIN_EARN_VIEWS, ADMIN_TM_VIEWS, ADMIN_TIMING_VIEWS), true) ? $_REQUEST['view'] : 'overview';
$resetError = '';
$q = form_one_line($_REQUEST['q'] ?? '', 100);
$status = in_array($_REQUEST['status'] ?? '', ['waiting', 'answered'], true) ? $_REQUEST['status'] : '';
$page = max(1, (int) ($_REQUEST['page'] ?? 1));
$back = ['view' => $view === 'overview' ? '' : $view, 'q' => $q, 'status' => $status, 'page' => $page];
if ($signedIn && !admin_can(admin_view_section($view))) {
    $_SESSION['flash'] = 'You may not use that part of the admin. Please ask the website owner.';
    $view = 'overview';
    $back = ['view' => ''];
}

// Exam Vault, part 1: an exam, result or certificate of someone else's exam is refused, by link or by form.
if ($signedIn && ($why = vault_request_problem($view)) !== '') {
    sec_log(sec_who($staff), 'exam_denied', false, form_one_line(($_POST['action'] ?? '') !== '' ? 'action ' . $_POST['action'] : 'page ' . $view, 100));
    admin_flash($why);
    admin_redirect(['view' => in_array($view, ['result', 'results'], true) ? 'results' : (in_array($view, ADMIN_TIMING_VIEWS, true) ? 'timing' : 'exams')]);
}

// Exam Vault, part 2: exams, results and reports open only after the person's own vault password (30 minutes at a time).
if ($signedIn && vault_on($settings)) {
    $vaultPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    $vaultNeeded = $vaultPost ? vault_locks_action((string) ($_POST['action'] ?? '')) : (vault_locks_view($view) || vault_locks_download());
    if ($vaultNeeded && !vault_is_open($settings, $staff)) {
        if (!$vaultPost) {
            vault_remember_next();
        }
        admin_flash(vault_hash_of($settings, $staff) === '' ? 'Exam Vault: please choose your vault password first. Your exams, results and reports open only with it.'
                                                            : 'The Exam Vault is locked. Type your vault password to open your exams, results and reports.');
        admin_redirect(['view' => 'vault']);
    }
    if ($vaultNeeded) {
        vault_touch();
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'login') {
        $given = (string) ($_POST['password'] ?? '');
        $staffEmail = strtolower(trim((string) ($_POST['email'] ?? '')));   // teachers sign in with their email; the owner leaves it empty
        $staffIn = null;
        if (!$hasPassword && $staffEmail === '') {
            $error = 'No admin password is set yet (see below).';
        } elseif (!admin_same_origin()) {
            $error = 'Please sign in from this website’s own admin page.';
        } elseif ($dir && form_rate_limited($dir, 'admin-login', ADMIN_MAX_WRONG, false)) {
            $error = 'Too many wrong passwords. Please wait an hour and try again.';
        } elseif ($staffEmail === '' ? contact_password_ok($settings, $given) : ($staffIn = admin_staff_sign_in($staffEmail, $given))) {
            if (!sec_needs_code($settings, $staffIn)) {
                sec_sign_in($settings, $staffIn, 'password');
            } elseif (sec_trust_ok($settings, $staffIn)) {        // a browser they trusted: the password is enough here
                sec_sign_in($settings, $staffIn, 'trusted');
            } else {
                $problem = sec_pending_start($settings, $staffIn);   // emails the code; nothing is signed in yet
                if ($problem !== '') {
                    $_SESSION['tfa_error'] = $problem;
                }
            }
            admin_redirect();
        } else {
            if ($dir) {
                form_rate_limited($dir, 'admin-login', ADMIN_MAX_WRONG);
            }
            if ($staffEmail === '' || filter_var($staffEmail, FILTER_VALIDATE_EMAIL)) {
                sec_log($staffEmail === '' ? 'owner' : 'staff:' . $staffEmail, 'password_wrong', false, 'Wrong password');
            }
            sleep(1);   // slows down guessing
            $error = $staffEmail === '' ? 'Wrong password. Please try again.' : 'Wrong email or password, or this sign-in is turned off. Please try again.';
        }
        http_response_code($error ? 400 : 200);
    } elseif (in_array($action, ['tfa_code', 'tfa_resend', 'tfa_cancel'], true)) {   // the emailed code after the password
        admin_tfa_post($action, $settings, $dir, $pending);
    } elseif ($action === 'staff_reset') {          // a teacher or system admin chooses a password with the emailed link
        try {
            $resetError = admin_reset_post();
        } catch (DbUnavailable | PDOException $e) {
            $resetError = 'The database cannot be used just now. Please try again later.';
        }
        http_response_code(400);
    } elseif (!$signedIn) {
        admin_flash('Please sign in again.');
        admin_redirect();
    } elseif (!admin_csrf_ok()) {
        admin_flash('That form had expired. Please try again.');
        admin_redirect($back);
    } elseif (!admin_can(admin_action_section($action, $_POST))) {
        admin_flash('You may not do that. Please ask the website owner.');
        admin_redirect($back);
    } elseif ($action === 'logout') {
        sec_log(sec_who($staff), 'signed_out', true);
        $_SESSION = [];
        session_regenerate_id(true);
        admin_flash('You are signed out.');
        admin_redirect();
    } elseif (in_array($action, ['answered', 'waiting'], true)) {
        $id = (string) ($_POST['id'] ?? '');
        form_mark_answered($id, $action === 'answered');
        admin_flash($action === 'answered' ? 'Marked as answered.' : 'Marked as waiting for a reply.');
        admin_redirect($back);
    } elseif ($action === 'delete' && isset(FORM_COLUMNS[$_POST['kind'] ?? ''])) {
        $kind = $_POST['kind'];
        $done = form_row_delete($kind, (string) ($_POST['id'] ?? ''));
        admin_flash($done ? ($kind === 'messages' ? 'The message was deleted.' : 'The registration was deleted.')
                          : 'That entry was already gone.');
        admin_redirect($back);
    } elseif ($action === 'save_db') {
        $new = $settings;
        $new['db_driver'] = ($_POST['db_driver'] ?? '') === 'pgsql' ? 'pgsql' : 'mysql';
        $new['db_host'] = form_one_line($_POST['db_host'] ?? '', 200) ?: 'localhost';
        $new['db_port'] = substr(preg_replace('/\D/', '', (string) ($_POST['db_port'] ?? '')), 0, 5);
        $new['db_name'] = form_one_line($_POST['db_name'] ?? '', 64);
        $new['db_user'] = form_one_line($_POST['db_user'] ?? '', 80);
        if ((string) ($_POST['db_password'] ?? '') !== '') {
            $new['db_password'] = (string) $_POST['db_password'];
        } elseif ((string) ($new['db_password'] ?? '') === '') {
            $new['db_password'] = db_config($settings)['password'] ?? '';
        }
        if (!preg_match('/^[A-Za-z0-9_$\-]{1,64}$/', $new['db_name'])) {
            $message = 'The database name may only contain letters, digits and _ (for example youruser_' . DB_NAME . ').';
        } elseif ($new['db_user'] === '' || !preg_match('/^[A-Za-z0-9.\-:\[\]]+$/', $new['db_host'])) {
            $message = 'Please fill in the database user and the server (on cPanel: localhost).';
        } else {
            list($ok, $message) = db_move_to($new);
            if ($ok) {
                db_remember(db_config($new));
            }
            if ($ok && !tools_save_settings($new)) {
                $message = 'The database works, but contact-settings.php could not be saved: check its permissions in cPanel → File Manager.';
            } elseif ($ok) {
                $message = 'Connected: the website now keeps its data in ' . db_describe(db_config($new)) . '. ' . $message;
            } else {
                $message = 'Nothing was changed. ' . $message;
            }
        }
        admin_flash($message);
        admin_redirect(['view' => 'settings', '#' => 'database']);
    } elseif ($action === 'fix_files') {
        list($moved, $folder, $errors) = tools_fix($dir, $settings);
        admin_flash(($moved ? "$moved file(s) or folder(s) were moved off the website, into the private folder " .
                              basename(dirname(dirname($folder))) . '/' . basename(dirname($folder)) . '/' . basename($folder) . '. Nothing was deleted.'
                            : 'Nothing needed moving.') .
                    ($errors ? ' Could not move: ' . implode(', ', array_slice($errors, 0, 10)) . ' (move or delete them in cPanel → File Manager).' : ''));
        admin_redirect(['view' => 'check']);
    } elseif ($action === 'save_site') {
        $new = [
            'email' => form_one_line($_POST['email'] ?? '', 254),
            'phone' => form_one_line($_POST['phone'] ?? '', 30),
            'whatsapp' => preg_replace('/\D/', '', (string) ($_POST['whatsapp'] ?? '')),
            'notice' => form_one_line($_POST['notice'] ?? '', 200),
            'developer' => form_one_line($_POST['developer'] ?? '', 80),
            'developer_phone' => form_one_line($_POST['developer_phone'] ?? '', 30),
        ];
        $problem = '';
        if ($new['email'] !== '' && !filter_var($new['email'], FILTER_VALIDATE_EMAIL)) {
            $problem = 'The email address is not valid.';
        } elseif ($new['phone'] !== '' && !preg_match('/^\+?[\d\s()\-]{6,20}$/', $new['phone'])) {
            $problem = 'The phone number may only contain digits, spaces, + ( ) and -.';
        } elseif ($new['whatsapp'] !== '' && (strlen($new['whatsapp']) < 8 || strlen($new['whatsapp']) > 15)) {
            $problem = 'The WhatsApp number needs the country code, e.g. 919876543210.';
        } elseif ($new['developer_phone'] !== '' && !preg_match('/^\+?[\d\s()\-]{6,20}$/', $new['developer_phone'])) {
            $problem = 'The developer’s phone number may only contain digits, spaces, + ( ) and -.';
        }
        $problem = $problem ?: tools_save_site_values($new);
        admin_flash($problem ?: 'Saved. Everyone sees the new details now: open pages and the app update by themselves.');
        admin_redirect(['view' => 'settings']);
    } elseif ($action === 'save_logo') {
        list($name, $problem) = site_logo_keep($_FILES['logo'] ?? null);
        if ($problem !== '') {
            admin_flash($problem . ' Nothing was changed.');
            admin_redirect(['view' => 'settings', '#' => 'logo']);
        }
        $new = $settings;
        $old = site_logo_path($settings);
        if ($name !== '' || !empty($_POST['logo_remove'])) {
            $new['site_logo'] = $name;
        }
        $new['site_logo_name'] = empty($_POST['logo_name']) ? '0' : '1';
        $new['site_logo_cert'] = empty($_POST['logo_cert']) ? '0' : '1';
        if (!tools_save_settings($new)) {
            admin_flash('contact-settings.php could not be saved: in cPanel → File Manager, give it permission 600 or 644 and try again.');
            admin_redirect(['view' => 'settings', '#' => 'logo']);
        }
        if ($old && ($name !== '' || !empty($_POST['logo_remove']))) {
            @unlink($old);
        }
        $logo = site_logo_name($new);
        $problem = tools_save_site_values(['logo' => $logo, 'logo_name' => $new['site_logo_name'] === '0' ? '0' : '']);
        admin_flash($problem ?: ($name !== '' ? 'The new logo is on the website now (reload a page to see it).'
                                              : (!empty($_POST['logo_remove']) ? 'The logo was removed: the website shows the drawn cap again.' : 'Saved.')));
        admin_redirect(['view' => 'settings', '#' => 'logo']);
    } elseif ($action === 'save_email') {
        $to = tools_valid_emails((string) ($_POST['to'] ?? ''));
        $from = form_one_line($_POST['from'] ?? '', 254);
        if ($to === null) {
            admin_flash('Please check the address for form emails (several: separate them with commas).');
        } elseif ($from !== '' && !filter_var($from, FILTER_VALIDATE_EMAIL)) {
            admin_flash('The “from” address is not valid.');
        } else {
            $settings['to'] = $to;
            $settings['from'] = $from;
            admin_flash(tools_save_settings($settings) ? 'Saved. Use “Send a test email” to check that it arrives.'
                        : 'contact-settings.php could not be saved: check its permissions in cPanel → File Manager.');
        }
        admin_redirect(['view' => 'settings']);
    } elseif ($action === 'test_email') {
        $to = trim((string) ($settings['to'] ?? ''));
        $sent = $to !== '' && form_mail($settings, $to, '[Student Cart Online] Test email from the website admin',
            "This is a test email from the website admin of " . form_site_host()[0] . ".\n\n" .
            "Contact messages and registrations are sent to this address.\n");
        admin_flash($to === '' ? 'Set the address for form emails first.'
            : ($sent ? "A test email was sent to $to. It should arrive within a few minutes (look in the spam folder too)."
                     : 'The server refused to send the email. Messages are still saved here; ask your hosting company to enable PHP mail.'));
        admin_redirect(['view' => 'settings']);
    } else {
        admin_vault_post($action, $settings);     // Exam Vault: the vault password, handing an exam to a teacher
        admin_share_post($action, $settings);     // sharing exams between teachers
        admin_earn_post($action, $settings);      // teachers' earnings and payouts
        admin_tm_post($action, $settings);        // Teacher Enterprise: create its tables, its payment keys
        admin_super_post($action, $settings);     // the admin password: only the super admin changes it
        admin_security_post($action, $settings);  // Settings → Security (the main admin only)
        admin_pay_post($action, $settings);     // the wallet and online payment add-ons
        admin_auto_post($action, $settings);    // the AI automation
        admin_slides_post($action, $settings);  // the home page's sliders
        admin_chat_post($action, $settings);    // the website's "Ask us" chat
        admin_portal_post($action, $settings);  // the side menu's pages: question bank, people, library, administrator
        admin_school_post($action, $settings);  // classes, groups, teachers, parents, notices, messages to students, grades
        admin_shop_post($action, $settings);    // the shop: items, uploads, payments, orders
        admin_extras_post($action, $settings);  // certificates, replies to messages
        admin_exams_post($action, $settings);   // exams, questions, results, student passwords, AI key
        admin_redirect($back);
    }
}

if ($signedIn && ($view === 'shop' || $view === 'courses')) {
    admin_shop_get($settings);                // payment screenshots, the QR code, an item's file
}
if ($signedIn) {
    admin_portal_get($view);                  // a library PDF
    admin_slides_get($view);                  // a slide's picture
}

if ($signedIn && ($_GET['download'] ?? '') === 'results' && admin_can('results')) {
    admin_results_download();
}
if ($signedIn && ($_GET['download'] ?? '') === 'timing' && admin_can('results')) {
    admin_timing_download();                  // Exam timing as a spreadsheet (admin-timing.php)
}

// The questions and answers of an exam (or of all exams: exam=0): a spreadsheet, or a page to save as a PDF.
if ($signedIn && ($_GET['download'] ?? '') === 'questions' && admin_can('exams')) {
    admin_questions_download((int) ($_GET['exam'] ?? 0));
}
if ($signedIn && ($_GET['print'] ?? '') === 'questions' && admin_can('exams')) {
    admin_questions_print((int) ($_GET['exam'] ?? 0), $settings);
}

if ($signedIn && ($_GET['download'] ?? '') === 'report' && admin_can('reports')) {
    admin_report_download($settings);
}

// The whole database as a MySQL file (.sql): a backup, or to move the website to a MySQL database.
if ($signedIn && ($_GET['download'] ?? '') === 'database' && admin_can('owner')) {
    try {
        db_mysql_download();
    } catch (DbUnavailable | PDOException $e) {
        admin_flash('The database could not be read: ' . $e->getMessage());
        admin_redirect(['view' => 'settings']);
    }
}

// A copy of all the data for another database program (db-copies.php): SQLite, MySQL, PostgreSQL, MongoDB, Cassandra,
// Elasticsearch, Redis or a vector database. Owner only, like the download above.
if ($signedIn && ($_GET['download'] ?? '') === 'dbcopy' && admin_can('owner')) {
    require_once __DIR__ . '/db-copies.php';
    try {
        dbc_download((string) ($_GET['kind'] ?? ''));
    } catch (Throwable $e) {
        if (headers_sent()) {
            error_log('Database copy stopped: ' . $e->getMessage());
            exit;
        }
        admin_flash('The copy could not be made: ' . $e->getMessage());
        admin_redirect(['view' => 'settings']);
    }
}

// Download a spreadsheet of all messages or registrations.
if ($signedIn && isset(FORM_COLUMNS[$_GET['download'] ?? '']) && admin_can($_GET['download'] === 'messages' ? 'messages' : 'students')) {
    $kind = $_GET['download'];
    $rows = form_rows($kind);        // read before the headers, so a database error shows as a page
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $kind . '-' . date('Y-m-d') . '.csv"');
    form_csv_download($kind, $rows);
    exit;
}

$flash = $_SESSION['flash'] ?? '';
unset($_SESSION['flash']);
$csrf = $_SESSION['csrf'];
list($site, $domain) = form_site_host();

$dbError = '';
if ($signedIn) {
    $check = tools_check($settings);
    $siteValues = tools_site_values();
    tools_restore_site_values();
    $dbConfig = db_config($settings);
    try {
        $messages = form_rows('messages');
        $registrations = form_rows('registrations');
        $examList = exams_visible();
        $results = results_visible(results_all());
        $students = students_all();
        $dbCounts = db_counts();
        $replies = replies_by_message();
        $shopWaiting = shop_count_to_check();
        $refundWaiting = array_sum(refund_waiting_counts());
    } catch (DbUnavailable | PDOException $e) {
        $dbError = $e->getMessage();
        $messages = $registrations = $examList = $results = $students = $dbCounts = $replies = [];
        $shopWaiting = 0;
        $refundWaiting = 0;
    }
    $waiting = count(array_filter($messages, function ($m) { return !$m['answered']; }));
    $newRegs = count(array_filter($registrations, function ($r) { return admin_recent($r, 7); }));
    $openExams = count(array_filter($examList, function ($e) { return $e['published'] && $e['questions']; }));
}

function admin_hidden($csrf, $back) {
    $out = '<input type="hidden" name="csrf" value="' . h($csrf) . '">';
    foreach (admin_params($back) as $k => $v) {
        $out .= '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">';
    }
    return $out;
}

function admin_pages($total, $page, $params) {
    $pages = (int) ceil($total / ADMIN_PER_PAGE);
    if ($pages <= 1) {
        return '';
    }
    $out = '<nav class="admin-pages" aria-label="Pages">';
    if ($page > 1) {
        $out .= '<a class="btn btn-ghost btn-sm" href="' . h(admin_url($params + ['page' => $page - 1])) . '">← Newer</a>';
    }
    $out .= '<span class="muted small">Page ' . min($page, $pages) . ' of ' . $pages . '</span>';
    if ($page < $pages) {
        $out .= '<a class="btn btn-ghost btn-sm" href="' . h(admin_url($params + ['page' => $page + 1])) . '">Older →</a>';
    }
    return $out . '</nav>';
}

function admin_message_rows($rows, $csrf, $back, $actions = true, $replies = null, $settings = []) {
    foreach ($rows as $m) {
        list($date, $name, $email, $phone, $topic, $text) = $m['c'];
        $reply = 'mailto:' . rawurlencode($email) . '?subject=' . rawurlencode('Re: ' . $topic);
        echo '<tr><td class="nowrap">', h($date), '</td>';
        echo '<td><strong>', h($name), '</strong><br><a href="', h($reply), '">', h($email), '</a>',
             $phone !== '' ? '<br><a href="tel:' . h(preg_replace('/[^\d+]/', '', $phone)) . '">' . h($phone) . '</a>' : '',
             '</td><td>', h($topic), '</td><td class="admin-text">', h($text), '</td>';
        echo '<td>', $m['answered'] ? '<span class="tag tag-green">Answered</span>' : '<span class="tag tag-orange">Waiting</span>', '</td>';
        if ($actions) {
            echo '<td class="admin-actions"><a class="btn btn-ghost btn-sm" href="', h($reply), '">Email app</a>',
                 '<form method="post" action="admin.php">', admin_hidden($csrf, $back),
                 '<input type="hidden" name="id" value="', h($m['id']), '">',
                 '<button class="btn btn-ghost btn-sm" name="action" value="', $m['answered'] ? 'waiting' : 'answered', '">',
                 $m['answered'] ? 'Mark waiting' : 'Mark answered', '</button></form>',
                 '<form method="post" action="admin.php" data-confirm="Delete this message from ', h($name), '? This cannot be undone.">',
                 admin_hidden($csrf, $back), '<input type="hidden" name="kind" value="messages">',
                 '<input type="hidden" name="id" value="', h($m['id']), '">',
                 '<button class="btn btn-ghost btn-sm admin-danger" name="action" value="delete">Delete</button></form></td>';
        }
        echo '</tr>';
        if ($replies !== null) {
            admin_reply_row($m, $replies, $csrf, $back, $settings);
        }
    }
}

function admin_registration_rows($rows, $csrf, $back, $actions = true) {
    foreach ($rows as $r) {
        list($date, $first, $last, $email, $phone, $type, $board, $class, $school, $guardian) = $r['c'];
        echo '<tr><td class="nowrap">', h($date), '</td><td><strong>', h(trim("$first $last")), '</strong></td>';
        echo '<td><a href="mailto:', h(rawurlencode($email)), '">', h($email), '</a>',
             $phone !== '' ? '<br><a href="tel:' . h(preg_replace('/[^\d+]/', '', $phone)) . '">' . h($phone) . '</a>' : '', '</td>';
        echo '<td>', h(ucfirst($type)), '</td><td>', h(trim($board . ($class !== '' ? ', class ' . $class : ''), ', ')), '</td>';
        echo '<td>', h($school), '</td>';
        if ($actions) {
            echo '<td>', $guardian !== '' ? '<a href="mailto:' . h(rawurlencode($guardian)) . '">' . h($guardian) . '</a>' : '', '</td>';
            $account = student_get($email);
            echo '<td>', $account ? '<span class="tag tag-green">Yes</span>' : '<span class="tag">No</span>', '</td>';
            echo '<td class="admin-actions">';
            if ($account) {
                echo '<form method="post" action="admin.php" data-confirm="Make a new password for ', h($email),
                     '? Their old password stops working.">', admin_hidden($csrf, []),
                     '<input type="hidden" name="email" value="', h($email), '">',
                     '<button class="btn btn-ghost btn-sm" name="action" value="student_password">New password</button></form>';
            }
            echo '<form method="post" action="admin.php" data-confirm="Delete the registration of ',
                 h(trim("$first $last")), '? This cannot be undone.">', admin_hidden($csrf, $back),
                 '<input type="hidden" name="kind" value="registrations"><input type="hidden" name="id" value="', h($r['id']), '">',
                 '<button class="btn btn-ghost btn-sm admin-danger" name="action" value="delete">Delete</button></form></td>';
        }
        echo '</tr>';
    }
}
$titles = admin_timing_titles() + admin_vault_titles() + admin_share_titles() + admin_earn_titles() + admin_tm_titles() + admin_exam_titles() + admin_extra_titles() + admin_shop_titles() + admin_school_titles() + admin_portal_titles() + admin_pay_titles() + admin_auto_titles() + admin_security_titles() + admin_slides_titles() + admin_chat_titles() + [
    'overview' => [$staff ? 'Teacher’s panel' : 'Dashboard', $staff ? 'Everything you may use, in the menu on the left.' : 'Exams, results, students and everything sent through the website’s forms.'],
    'messages' => ['Contact messages', 'Sent with the form on the contact page. The AI can tell you what each person needs and write the reply; you check it and send it.'],
    'registrations' => ['Registrations', 'Everyone who registered on the website. “Account: Yes” means they can log in and take exams.'],
    'check' => ['Website check', 'Finds pages that are missing or broken, and files that should not be on the website.'],
    'settings' => ['General settings', 'Contact details on the website, the notice bar, the logo, form emails, the AI key, the database and your admin password.']];
?><!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <meta name="description" content="Website admin: exams, results, students, payments, certificates and settings.">
  <title><?= $signedIn ? h($titles[$view][0]) . ' – ' : '' ?><?= $staff ? 'Teacher’s panel' : 'Admin' ?> – Student Cart Online</title>
  <meta name="theme-color" content="#22248f">
  <link rel="icon" href="assets/favicon.svg" type="image/svg+xml">
  <link rel="manifest" href="manifest.webmanifest">
  <link rel="apple-touch-icon" href="assets/apple-touch-icon.png">
  <meta name="apple-mobile-web-app-title" content="Student Cart">
  <link rel="stylesheet" href="assets/style.css?v=20271227">
</head>
<body class="admin<?= $signedIn ? ' admin-signed-in' : '' ?>">
  <a class="skip-link" href="#main">Skip to content</a>
  <header class="site-header">
    <div class="container nav<?= $signedIn ? ' admin-bar' : '' ?>">
      <a class="logo" href="<?= $signedIn ? 'admin.php' : 'index.html' ?>"><?= site_logo_html($settings ?? null) ?></a>
<?php if ($signedIn): ?>
      <span class="admin-panel-name"><?= $staff ? ($staff['role'] === 'admin' ? 'System admin' : 'Teacher’s panel') : 'Admin panel' ?></span>
      <button class="menu-toggle" type="button" aria-controls="nav-links" aria-expanded="false" aria-label="Open menu">&#9776; Menu</button>
      <div class="admin-who">
        <a class="btn btn-ghost btn-sm" href="index.html" target="_blank" rel="noopener">View website</a>
        <a class="admin-me" href="admin.php?view=me" title="My password"><span class="admin-avatar" aria-hidden="true"><?= h(strtoupper(substr($staff['name'] ?? 'A', 0, 1))) ?></span><?= h($staff ? (function_exists('mb_strimwidth') ? mb_strimwidth($staff['name'], 0, 22, '…') : substr($staff['name'], 0, 22)) : 'Admin') ?></a>
        <form method="post" action="admin.php"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><button class="btn btn-light btn-sm" name="action" value="logout">Sign out</button></form>
      </div>
<?php else: ?>
      <ul class="nav-links" id="nav-links"><li><a href="index.html">← Back to the website</a></li></ul>
<?php endif; ?>
    </div>
  </header>

<?php if ($signedIn): ?>
  <div class="admin-shell">
    <aside class="admin-side" id="nav-links" aria-label="Admin menu">
      <?= admin_sidebar($view, ['messages' => $waiting, 'shop' => $shopWaiting, 'refunds' => $refundWaiting ?? 0, 'check' => $check['problems']]) ?>
    </aside>
<?php endif; ?>
  <main id="main">
<?php if (!$signedIn && ((($_GET['action'] ?? '') === 'reset') || $resetError)): ?>
    <section class="section">
      <div class="container narrow">
<?php admin_reset_page($csrf, $resetError); ?>
      </div>
    </section>
<?php elseif (!$signedIn && $pending): ?>
    <section class="section">
      <div class="container narrow">
<?php admin_tfa_page($csrf, $settings, $pending, $flash); ?>
      </div>
    </section>
<?php elseif (!$signedIn): ?>
    <section class="section">
      <div class="container narrow">
        <div class="card admin-login">
          <h1>Website admin</h1>
          <p class="muted">Exams, results, students and contact messages.</p>
          <?php if ($flash): ?><p class="notice notice-info" role="status"><?= h($flash) ?></p><?php endif; ?>
          <?php if ($error): ?><p class="notice admin-error" role="alert"><?= h($error) ?></p><?php endif; ?>
          <?php if (!$hasPassword): ?>
            <p class="notice notice-info">No admin password is set yet. In cPanel → File Manager, open
              <code>public_html/contact-settings.php</code> and add a line such as
              <code>"password" =&gt; "choose-a-long-password",</code> then save and reload this page.</p>
          <?php else: ?>
            <form method="post" action="admin.php">
              <input type="hidden" name="action" value="login">
              <div class="field"><label for="email">Email <span class="muted small">(system admins and teachers; the main admin leaves it empty)</span></label>
                <input type="email" id="email" name="email" autocomplete="username"></div>
              <div class="field"><label for="password">Password</label>
                <input type="password" id="password" name="password" required autofocus autocomplete="current-password"></div>
              <button class="btn btn-primary" type="submit">Sign in</button>
            </form>
          <?php endif; ?>
        </div>
      </div>
    </section>
<?php else: ?>
    <section class="page-head">
      <div class="container">
        <h1><?= h($titles[$view][0]) ?></h1>
        <p><?= h($titles[$view][1]) ?></p>
      </div>
    </section>
    <section class="section">
      <div class="container">
        <?php if ($flash): ?><p class="notice notice-info" role="status"><?= h($flash) ?></p><?php endif; ?>
        <?php if (!$dir): ?><p class="notice admin-error">The private <code>contact-messages</code> folder could not be
          created next to <code>public_html</code>. Create it in cPanel → File Manager (permissions 700).</p><?php endif; ?>

        <?php if ($dbError): ?><div class="notice admin-error admin-alert"><strong>The database cannot be used.</strong>
          <?= h($dbError) ?><br><a href="admin.php?view=settings#database">Settings → Database</a></div><?php endif; ?>

<?php if ($dbError && !in_array($view, ['settings', 'check'], true)): ?>
<?php elseif ($view === 'overview' && $staff && $staff['role'] !== 'admin'): ?>
<?php admin_staff_tiles($staff); ?>
<?php if (admin_can('results')) { admin_dashboard_panel($settings); } ?>

<?php elseif ($view === 'overview'): ?>
<?php admin_security_nudge($settings); ?>
        <?php if ($shopWaiting): ?>
        <div class="notice notice-info admin-alert"><strong><?= $shopWaiting ?> payment(s) to check in the shop.</strong>
          The buyers wait for you to approve their download. <a class="btn btn-primary btn-sm" href="admin.php?view=shop#check">Check payments</a></div>
        <?php endif; ?>
        <?php if ($check['problems']): ?>
        <div class="notice admin-error admin-alert"><strong><?= $check['problems'] ?> problem(s) on your website.</strong>
          Some pages are broken, missing or show program code to visitors.
          <a class="btn btn-primary btn-sm" href="admin.php?view=check">Open the website check</a></div>
        <?php endif; ?>
        <?php foreach ($check['notes'] as $note): if ($note[0] === 'warn' && isset($note[2])): ?>
        <p class="notice notice-info admin-alert"><?= h($note[1]) ?> <a href="admin.php?view=settings">Settings →</a></p>
        <?php endif; endforeach; ?>
        <div class="grid grid-4 admin-stats">
          <a class="card stat" href="admin.php?view=exams"><span class="admin-num"><?= $openExams ?></span>Exams open (of <?= count($examList) ?>)</a>
          <a class="card stat" href="admin.php?view=results"><span class="admin-num"><?= count($results) ?></span>Exams taken</a>
          <a class="card stat" href="admin.php?view=registrations"><span class="admin-num"><?= count($students) ?></span>Student accounts</a>
          <a class="card stat" href="admin.php?view=registrations"><span class="admin-num"><?= $newRegs ?></span>New in the last 7 days</a>
        </div>
        <div class="grid grid-4 admin-stats" style="margin-top:20px">
          <a class="card stat" href="admin.php?view=messages"><span class="admin-num"><?= count($messages) ?></span>Contact messages</a>
          <a class="card stat" href="admin.php?view=messages&amp;status=waiting"><span class="admin-num<?= $waiting ? ' admin-warn' : '' ?>"><?= $waiting ?></span>Waiting for a reply</a>
          <a class="card stat" href="admin.php?view=certificates"><span class="admin-num"><?= (int) ($dbCounts['site_certificates'] ?? 0) ?></span>Certificates</a>
          <a class="card stat" href="admin.php?view=check"><span class="admin-num<?= $check['problems'] ? ' admin-warn' : '' ?>"><?= $check['problems'] ?></span>Website problems</a>
        </div>

        <?php admin_dashboard_panel($settings); ?>

        <div class="admin-quick">
          <a class="btn btn-primary" href="admin.php?view=exam">+ New exam</a>
          <a class="btn btn-ghost" href="admin.php?view=reports">📈 Reports</a>
          <a class="btn btn-ghost" href="admin.php?view=notices">📌 Notice board</a>
          <a class="btn btn-ghost" href="admin.php?view=inbox">✉️ Message students</a>
          <a class="btn btn-ghost" href="admin.php?view=school">🏫 Classes &amp; groups</a>
          <a class="btn btn-ghost" href="admin.php?view=teachers">👩‍🏫 Teachers</a>
          <a class="btn btn-ghost" href="admin.php?download=database">💾 Backup (download)</a>
          <a class="btn btn-ghost" href="admin.php?view=results">See results</a>
          <a class="btn btn-ghost" href="admin.php?view=messages&amp;status=waiting">Answer messages</a>
          <a class="btn btn-ghost" href="admin.php?view=certificates#make">Make a certificate</a>
          <a class="btn btn-ghost" href="admin.php?view=registrations">See students</a>
          <a class="btn btn-ghost" href="admin.php?view=settings">Contact details &amp; notice</a>
          <a class="btn btn-ghost" href="admin.php?view=check">Check the website</a>
          <a class="btn btn-ghost" href="index.html" target="_blank" rel="noopener">View website</a>
        </div>

        <div class="grid grid-2" style="margin-top:28px">
          <div class="card">
            <h2>Exams</h2>
            <?php if (!$examList): ?>
              <p class="muted">No exams yet. Write one: add its questions by hand, paste a question paper, or upload a PDF
                and let the AI copy the questions. Students take it right here on the website.</p>
            <?php else: ?>
              <ul class="admin-list"><?php foreach (array_slice($examList, 0, 5) as $e): ?>
                <li><a href="admin.php?view=exam&amp;id=<?= (int) $e['id'] ?>"><?= h($e['title']) ?></a>
                  <?= $e['published'] ? '<span class="tag tag-green">Open</span>' : '<span class="tag tag-orange">Draft</span>' ?>
                  <span class="small muted"><?= count($e['questions']) ?> questions</span></li>
              <?php endforeach; ?></ul>
            <?php endif; ?>
            <p class="btn-row" style="margin-top:14px"><a class="btn btn-primary" href="admin.php?view=exam">+ New exam</a>
              <a class="btn btn-ghost" href="admin.php?view=exams">All exams</a></p>
          </div>
          <div class="card">
            <h2>Settings</h2>
            <ul class="admin-list">
              <li><strong>Form emails go to:</strong>
                <?= trim((string) ($settings['to'] ?? '')) !== '' ? h($settings['to'])
                    : '<span class="tag tag-orange">not set</span> add <code>"to" =&gt; "you@example.com"</code> to <code>contact-settings.php</code>' ?></li>
              <li><strong>Database:</strong> <?= h(db_describe($dbConfig)) ?> · <a href="admin.php?view=settings#database"><?= $dbConfig['driver'] === 'sqlite' ? 'use MySQL' : 'change' ?></a></li>
              <li><strong>AI:</strong> <?= ai_provider($settings) !== '' ? '<span class="tag tag-green">' . h(implode(' + ', array_map(function ($p) use ($settings) { return ai_name($p, $settings); }, ai_preference($settings)))) . ' key added</span>' .
                    (ai_pdf_ready($settings) ? '' : ' <span class="small muted">(PDFs need a Gemini, Claude or OpenRouter key)</span>')
                    : '<span class="tag">no key</span> <a href="admin.php?view=settings#ai">add it</a> (optional)' ?></li>
              <li><strong>Download:</strong> <a href="admin.php?download=results">results.csv</a> · <a href="admin.php?download=messages">messages.csv</a> ·
                <a href="admin.php?download=registrations">registrations.csv</a></li>
              <li><strong>Hosting:</strong> <a href="https://<?= h($domain) ?>/cpanel" rel="noopener">cPanel</a> ·
                <a href="contact.html">Contact page</a> · <a href="register.html">Register page</a></li>
            </ul>
          </div>
        </div>

        <div class="admin-section">
          <div class="admin-head"><h2>Latest messages</h2><a href="admin.php?view=messages">See all →</a></div>
          <?php if (!$messages): ?><p class="muted">No messages yet.</p><?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>Date</th><th>From</th><th>Topic</th><th>Message</th><th>Status</th></tr></thead>
            <tbody><?php admin_message_rows(array_slice($messages, 0, 5), $csrf, $back, false); ?></tbody>
          </table></div><?php endif; ?>
        </div>
        <div class="admin-section">
          <div class="admin-head"><h2>Latest registrations</h2><a href="admin.php?view=registrations">See all →</a></div>
          <?php if (!$registrations): ?><p class="muted">No registrations yet.</p><?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>Date</th><th>Name</th><th>Email / phone</th><th>I am a</th><th>Board / class</th><th>School / college</th></tr></thead>
            <tbody><?php admin_registration_rows(array_slice($registrations, 0, 5), $csrf, $back, false); ?></tbody>
          </table></div><?php endif; ?>
        </div>

<?php elseif (in_array($view, ADMIN_EXAM_VIEWS, true)): ?>
<?php admin_exams_render($view, $csrf, $settings, $q, $page); ?>

<?php elseif ($view === 'certificates'): ?>
<?php admin_certificates_render($csrf, $settings, $q, $page); ?>

<?php elseif (in_array($view, ADMIN_PORTAL_VIEWS, true)): ?>
<?php admin_portal_render($view, $csrf, $settings); ?>

<?php elseif (in_array($view, ADMIN_PAY_VIEWS, true)): ?>
<?php admin_pay_render($view, $csrf, $settings, $q, $page); ?>

<?php elseif (in_array($view, ADMIN_AUTO_VIEWS, true)): ?>
<?php admin_auto_render($view, $csrf, $settings); ?>

<?php elseif (in_array($view, ADMIN_CHAT_VIEWS, true)): ?>
<?php admin_chat_render($csrf, $settings); ?>
<?php elseif (in_array($view, ADMIN_VAULT_VIEWS, true)): ?>
<?php admin_vault_render($csrf, $settings); ?>
<?php elseif (in_array($view, ADMIN_SHARE_VIEWS, true)): ?>
<?php admin_share_render($csrf, $settings); ?>
<?php elseif (in_array($view, ADMIN_EARN_VIEWS, true)): ?>
<?php admin_earn_render($view, $csrf, $settings); ?>
<?php elseif (in_array($view, ADMIN_TM_VIEWS, true)): ?>
<?php admin_tm_render($csrf, $settings); ?>
<?php elseif (in_array($view, ADMIN_TIMING_VIEWS, true)): ?>
<?php admin_timing_render($view, $csrf, $settings); ?>
<?php elseif (in_array($view, ADMIN_SLIDES_VIEWS, true)): ?>
<?php admin_slides_render($view, $csrf, $settings); ?>

<?php elseif (in_array($view, ADMIN_SECURITY_VIEWS, true)): ?>
<?php admin_security_render($view, $csrf, $settings); ?>

<?php elseif (in_array($view, ADMIN_SCHOOL_VIEWS, true)): ?>
<?php admin_school_render($view, $csrf, $settings); ?>

<?php elseif ($view === 'shop'): ?>
<?php admin_shop_render($csrf, $settings, $q, $page); ?>

<?php elseif ($view === 'courses'): ?>
<?php admin_courses_render($csrf, $settings); ?>

<?php elseif ($view === 'check'): ?>
        <?php if (!$check['problems'] && !$check['notes']): ?>
          <p class="notice admin-ok"><strong>All good.</strong> Every page is in place and nothing private is on the website.</p>
        <?php endif; ?>
        <?php if ($check['move']): ?>
        <div class="card admin-section-first">
          <h2>Files that should not be on the website (<?= count($check['move']) ?>)</h2>
          <p class="muted">These came from the exam portal or the setup zip. Visitors see program code, or could download
            private settings. The button moves them into a private folder next to public_html (nothing is deleted;
            the exam portal’s folder goes back next to public_html, where Setup Python App expects it).</p>
          <div class="admin-table admin-table-flat"><table>
            <thead><tr><th>File or folder</th><th>Why</th></tr></thead>
            <tbody><?php foreach (array_slice($check['move'], 0, 200) as $item): ?>
              <tr><td><code><?= h(tools_relative($item['path'])) ?><?= is_dir($item['path']) ? '/' : '' ?></code></td><td><?= h($item['why']) ?></td></tr>
            <?php endforeach; ?></tbody>
          </table></div>
          <form method="post" action="admin.php" data-confirm="Move these <?= count($check['move']) ?> file(s) off the website, into the private folder?" style="margin-top:16px">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <button class="btn btn-primary" name="action" value="fix_files">Move them off the website</button>
          </form>
        </div>
        <?php endif; ?>
        <?php if ($check['broken_pages'] || $check['missing']): ?>
        <div class="card admin-section-first">
          <h2>Pages to put back (<?= count($check['broken_pages']) + count($check['missing']) ?>)</h2>
          <p>These website files are missing or were replaced by exam portal files:
            <?php foreach (array_merge($check['broken_pages'], $check['missing']) as $i => $name): ?><?= $i ? ', ' : '' ?><code><?= h($name) ?></code><?php endforeach; ?>.</p>
          <p class="muted">To fix them: in cPanel → File Manager, open <strong>public_html</strong>, upload
            <strong>website_public_html.zip</strong>, select it and click <strong>Extract</strong> (answer yes to replace the files).
            Then delete the zip and come back here.</p>
        </div>
        <?php endif; ?>
        <?php foreach ($check['notes'] as $note): ?>
          <p class="notice <?= $note[0] === 'bad' ? 'admin-error' : 'notice-info' ?>"><?= h($note[1]) ?><?= isset($note[2]) ? ' <a href="admin.php?view=settings">Settings →</a>' : '' ?></p>
        <?php endforeach; ?>
        <div class="admin-section">
          <div class="admin-head"><h2>Website pages</h2><span class="muted small">Open each one to see it as visitors do.</span></div>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>Page</th><th>File</th><th>Status</th><th><span class="visually-hidden">Open</span></th></tr></thead>
            <tbody><?php foreach ($check['pages'] as $pg): ?>
              <tr><td><?= h($pg['label']) ?></td><td><code><?= h($pg['name']) ?></code></td>
                <td><?= ['ok' => '<span class="tag tag-green">OK</span>', 'missing' => '<span class="tag tag-red">Missing</span>',
                         'code' => '<span class="tag tag-red">Shows program code</span>'][$pg['state']] ?></td>
                <td><?php if ($pg['state'] !== 'missing'): ?><a class="btn btn-ghost btn-sm" href="<?= h($pg['name']) ?>" target="_blank" rel="noopener">Open</a><?php endif; ?></td></tr>
            <?php endforeach; ?></tbody>
          </table></div>
        </div>
        <form method="get" action="admin.php" style="margin-top:20px"><input type="hidden" name="view" value="check">
          <button class="btn btn-ghost">Check again</button></form>

<?php elseif ($view === 'settings'): ?>
        <div class="card admin-section-first" id="database">
          <h2>Database</h2>
          <?php $usingFile = $dbConfig['driver'] === 'sqlite';
                $dbForm = trim((string) ($settings['db_name'] ?? '')) !== '' ? $settings : db_saved_settings() + $settings; ?>
          <p><?= $dbError ? '<span class="tag tag-red">Not working</span>' : '<span class="tag tag-green">Working</span>' ?>
            Students, exams, results, messages and registrations are kept in <strong><?= h(db_describe($dbConfig)) ?></strong>.
            <?php if (!$dbError): ?><span class="muted small"><?= h(db_count_text($dbCounts)) ?>.</span><?php endif; ?></p>
          <?php if ($usingFile): ?>
          <p class="muted small">That file is in the private folder next to public_html and works as it is. To keep the data in a
            MySQL database named <strong><?= h(DB_NAME) ?></strong> instead (you can then open it in cPanel → phpMyAdmin, and cPanel
            backs it up with the other databases):</p>
          <ol class="small">
            <li>cPanel → <strong>MySQL® Databases</strong> → Create New Database: <code><?= h(DB_NAME) ?></code>. cPanel puts your
              user name in front of it, e.g. <code>youruser_<?= h(DB_NAME) ?></code>.</li>
            <li>On the same page, under MySQL Users, add a user with a strong password.</li>
            <li>Under “Add User To Database”, add that user to the database and tick <strong>ALL PRIVILEGES</strong>.</li>
            <li>Fill in the full names below and click “Connect and move the data”: the tables are made and everything is copied in.</li>
          </ol>
          <?php else: ?>
          <p class="muted small">To use another database, fill in its details and click “Connect and move the data”. When the new
            database is empty, everything is copied into it.</p>
          <?php endif; ?>
          <form method="post" action="admin.php" class="admin-db-form">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <div class="grid grid-2">
              <div class="field"><label for="db-name">Database name</label>
                <input type="text" id="db-name" name="db_name" required maxlength="64" value="<?= h($dbForm['db_name'] ?? '') ?>" placeholder="youruser_<?= h(DB_NAME) ?>" autocomplete="off"></div>
              <div class="field"><label for="db-user">Database user</label>
                <input type="text" id="db-user" name="db_user" required maxlength="80" value="<?= h($dbForm['db_user'] ?? '') ?>" placeholder="youruser_examweb" autocomplete="off"></div>
              <div class="field"><label for="db-pass">Password of the database user</label>
                <input type="password" id="db-pass" name="db_password" autocomplete="new-password"<?= ($dbForm['db_password'] ?? '') !== '' ? ' placeholder="(unchanged)"' : ' required' ?>></div>
              <div class="field"><label for="db-host">Server</label>
                <input type="text" id="db-host" name="db_host" maxlength="200" value="<?= h($dbForm['db_host'] ?? 'localhost') ?>" placeholder="localhost">
                <span class="small muted">On cPanel: localhost.</span></div>
              <div class="field"><label for="db-type">Type</label>
                <select id="db-type" name="db_driver">
                  <option value="mysql">MySQL / MariaDB</option>
                  <option value="pgsql"<?= ($dbForm['db_driver'] ?? '') === 'pgsql' ? ' selected' : '' ?>>PostgreSQL</option>
                </select></div>
              <div class="field"><label for="db-port">Port (optional)</label>
                <input type="text" id="db-port" name="db_port" inputmode="numeric" maxlength="5" value="<?= h($dbForm['db_port'] ?? '') ?>" placeholder="3306"></div>
            </div>
            <button class="btn btn-primary" name="action" value="save_db">Connect and move the data</button>
          </form>
          <h3 id="database-file" style="margin-top:24px">Download the database as a MySQL file</h3>
          <p class="muted small">One <code>.sql</code> file with every table and all the data (students, exams, questions, results,
            certificates, messages, shop items and orders). Use it as a backup, or open it in another MySQL / MariaDB database:
            cPanel → phpMyAdmin → choose the database → <strong>Import</strong>, then connect to that database above.
            It holds students' emails, phone numbers and scrambled passwords: keep it private. (Uploaded files such as shop
            items and payment screenshots are not in it: they stay in the private folder.)</p>
          <p><a class="btn btn-ghost" href="admin.php?download=database" download>⬇ Download the database (.sql)</a></p>
          <h3 id="database-copies" style="margin-top:24px">Copies for other databases</h3>
          <p class="muted small">All the data of this moment (the website, Teacher Enterprise and the withdrawal approvals) for eight
            database programs. Each file starts with the steps to load it. The website itself always runs on the one database above;
            MongoDB, Cassandra, Elasticsearch, Redis and the vector databases need a server of their own (cPanel hosting does not
            have them: most have a free plan online). These copies hold students' emails, phone numbers and scrambled passwords
            (the Elasticsearch and vector copies leave out passwords, codes and bank account numbers): keep them private.
            The empty tables for each database, with the steps, are in the <code>database</code> folder of the full cPanel zip.</p>
          <?php require_once __DIR__ . '/db-copies.php'; $dbcKinds = dbc_kinds(); $dbcShown = []; ?>
          <div class="admin-table admin-table-flat" tabindex="0"><table>
            <thead><tr><th>Database</th><th>What you get</th><th>Download</th></tr></thead>
            <tbody>
            <?php foreach ($dbcKinds as $dbcKind => $dbc): if (isset($dbcShown[$dbc['db']])) continue; $dbcShown[$dbc['db']] = true; ?>
              <tr>
                <td><strong><?= h($dbc['db']) ?></strong></td>
                <td class="small"><?php foreach ($dbcKinds as $k2 => $d2): if ($d2['db'] !== $dbc['db']) continue; ?>
                  <?= h($d2['about']) ?> <?php endforeach; ?></td>
                <td><?php foreach ($dbcKinds as $k2 => $d2): if ($d2['db'] !== $dbc['db']) continue; ?>
                  <a class="btn btn-ghost btn-sm" style="margin:0 6px 6px 0" href="admin.php?download=dbcopy&amp;kind=<?= h($k2) ?>" download>⬇ <?= h($d2['name']) ?> (.<?= h($d2['ext']) ?>)</a>
                <?php endforeach; ?></td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
        </div>
        <div class="card" id="logo" style="margin-top:24px">
          <h2>Logo</h2>
          <p class="muted small">Your logo is shown at the top of every page of the website, in this admin and (if you tick it) on
            certificates. A PNG with a clear (transparent) background looks best; up to 2 MB. It is shown about 42 pixels high.</p>
          <?php $logoUrl = site_logo_url($settings); ?>
          <div class="admin-logo-preview">
            <span class="logo"><?= site_logo_html($settings) ?></span>
            <span class="small muted"><?= $logoUrl !== '' ? 'Your uploaded logo, as the website shows it.' : 'No logo uploaded yet: the website shows this drawn cap.' ?></span>
          </div>
          <form method="post" action="admin.php" enctype="multipart/form-data">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <div class="field"><label for="s-logo"><?= $logoUrl !== '' ? 'Upload a new logo (optional)' : 'Upload your logo' ?></label>
              <input type="file" id="s-logo" name="logo" accept="image/png,image/jpeg,image/webp"></div>
            <div class="field field-check"><label><input type="checkbox" name="logo_name" value="1"<?= (string) ($settings['site_logo_name'] ?? '1') !== '0' ? ' checked' : '' ?>>
              Show the website’s name next to the logo (untick it when your logo already has the name in it)</label></div>
            <div class="field field-check"><label><input type="checkbox" name="logo_cert" value="1"<?= (string) ($settings['site_logo_cert'] ?? '1') !== '0' ? ' checked' : '' ?>>
              Print the logo on certificates</label></div>
            <?php if ($logoUrl !== ''): ?>
            <div class="field field-check"><label><input type="checkbox" name="logo_remove" value="1"> Remove the logo (go back to the drawn cap)</label></div>
            <?php endif; ?>
            <button class="btn btn-primary" name="action" value="save_logo" data-busy="Saving…">Save the logo</button>
          </form>
        </div>
        <div class="grid grid-2 admin-settings" style="margin-top:24px">
          <div class="card">
            <h2>Contact details on the website</h2>
            <p class="muted small">Shown on the contact page and at the bottom of every page. Leave a box empty to hide it.</p>
            <form method="post" action="admin.php">
              <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
              <div class="field"><label for="s-email">Help email address</label>
                <input type="email" id="s-email" name="email" value="<?= h($siteValues['email']) ?>" placeholder="help@studentcartonline.in"></div>
              <div class="field"><label for="s-phone">Phone number</label>
                <input type="tel" id="s-phone" name="phone" value="<?= h($siteValues['phone']) ?>" placeholder="+91 98765 43210"></div>
              <div class="field"><label for="s-wa">WhatsApp number (with country code)</label>
                <input type="tel" id="s-wa" name="whatsapp" value="<?= h($siteValues['whatsapp']) ?>" placeholder="919876543210"></div>
              <div class="field"><label for="s-notice">Notice bar at the top of every page (optional)</label>
                <input type="text" id="s-notice" name="notice" maxlength="200" value="<?= h($siteValues['notice']) ?>" placeholder="Board exam mock tests open on 15 January!"></div>
              <div class="field"><label for="s-dev">Website developer’s name (bottom of every page and the About page)</label>
                <input type="text" id="s-dev" name="developer" maxlength="80" value="<?= h($siteValues['developer']) ?>" placeholder="Your name"></div>
              <div class="field"><label for="s-devphone">Developer’s phone number</label>
                <input type="tel" id="s-devphone" name="developer_phone" value="<?= h($siteValues['developer_phone']) ?>" placeholder="+91 98765 43210"></div>
              <button class="btn btn-primary" name="action" value="save_site">Save website details</button>
            </form>
          </div>
          <div>
            <div class="card" id="email-settings">
              <h2>Form emails</h2>
              <p class="muted small">Every contact message and registration is emailed here (and always saved in this admin).</p>
              <form method="post" action="admin.php">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                <div class="field"><label for="s-to">Send form emails to</label>
                  <input type="text" id="s-to" name="to" value="<?= h($settings['to'] ?? '') ?>" placeholder="you@gmail.com">
                  <span class="small muted">Several addresses: separate them with commas.</span></div>
                <div class="field"><label for="s-from">Send them from (optional)</label>
                  <input type="email" id="s-from" name="from" value="<?= h($settings['from'] ?? '') ?>" placeholder="noreply@<?= h($domain) ?>">
                  <span class="small muted">Best an address of your own domain, e.g. noreply@<?= h($domain) ?>.</span></div>
                <p class="btn-row"><button class="btn btn-primary" name="action" value="save_email">Save</button>
                  <button class="btn btn-ghost" name="action" value="test_email" formnovalidate>Send a test email</button></p>
              </form>
            </div>
            <div class="card" style="margin-top:24px" id="ai">
              <h2>AI keys</h2>
              <?php $gemKey = trim((string) ($settings['gemini_key'] ?? '')); $claudeKey = trim((string) ($settings['anthropic_key'] ?? ''));
                    $aiKeys = ai_keys($settings); $aiOrder = ai_preference($settings); $aiHealth = ai_health(); ?>
              <p class="muted small">Optional. With an AI key the website reads question papers (<strong>Read with AI</strong> and
                <strong>Add answers with AI</strong>), answers contact messages and the website chat, checks payment screenshots and writes
                certificates and feedback. Add one key or several: when the first AI fails, is out of credit or busy, the next one takes
                over at once. <strong>Google Gemini</strong> is free and reads every PDF, also scanned papers. <strong>OpenRouter</strong>
                is one key for hundreds of models (many free). The <strong>free AI services</strong> (Groq, Cerebras, Mistral, NVIDIA,
                SambaNova) are fast and free, but read text only: PDFs are read by Gemini, Claude or OpenRouter. Free plans allow a few
                requests a minute and a daily limit, and may use what is sent to improve their products: send question papers, not
                students’ personal data. The keys are kept in the private <code>contact-settings.php</code>.</p>
              <p>
                <?php foreach (array_keys(AI_NAMES) as $p): if (!isset($aiKeys[$p])) continue;
                      $saved = trim((string) ($settings[['gemini' => 'gemini_key', 'claude' => 'anthropic_key'][$p] ?? $p . '_key'] ?? ''));
                      $rest = (int) ($aiHealth[$p]['until'] ?? 0) - time(); ?>
                  <span class="tag tag-green"><?= h(ai_name($p, $settings)) ?> key added</span> <code>…<?= h(substr($aiKeys[$p], -4)) ?></code><?= $saved === '' ? ' <span class="small muted">(the server’s default key)</span>' : '' ?>
                  <?php if ($rest > 0): ?><span class="tag tag-red" title="<?= h($aiHealth[$p]['why'] ?? '') ?>">resting <?= max(1, (int) ceil($rest / 60)) ?> min: <?= h(text_cut($aiHealth[$p]['why'] ?? '', 90)) ?></span><?php endif; ?><br>
                <?php endforeach; ?>
                <?php if (count($aiOrder) >= 2): ?><span class="small muted">Asked in this order: <strong><?= h(implode(' → ', array_map(function ($p) use ($settings) { return ai_name($p, $settings); }, $aiOrder))) ?></strong>.</span>
                <?php elseif (!$aiOrder): ?><span class="small muted">No AI key yet.</span><?php endif; ?>
              </p>
              <div class="grid grid-2 ai-keys">
                <form method="post" action="admin.php" class="ai-key-box">
                  <h3>Google Gemini (free)</h3>
                  <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="provider" value="gemini">
                  <p class="small muted">Free key: sign in at <a href="https://aistudio.google.com/apikey" rel="noopener" target="_blank">aistudio.google.com/apikey</a>
                    with a Google account → “Create API key”. Reads every PDF.</p>
                  <div class="field"><label for="s-gem"><?= $gemKey !== '' ? 'New Gemini API key (leave empty to keep it)' : 'Gemini API key' ?></label>
                    <input type="password" id="s-gem" name="gemini_key" autocomplete="new-password" placeholder="AIza…"></div>
                  <div class="field"><label for="s-gem-model">Gemini model (optional)</label>
                    <input type="text" id="s-gem-model" name="gemini_model" value="<?= h($settings['gemini_model'] ?? '') ?>" placeholder="empty: chosen by itself, e.g. gemini-2.5-flash">
                    <span class="small muted">Leave it empty: the newest fast “Flash” model your key may use is chosen, and changed when Google retires it.</span></div>
                  <p class="btn-row"><button class="btn btn-primary" name="action" value="save_ai">Save</button>
                    <?php if ($gemKey !== ''): ?><button class="btn btn-ghost admin-danger" name="remove" value="1" formnovalidate>Remove key</button>
                    <input type="hidden" name="action" value="save_ai"><?php endif; ?></p>
                </form>
                <form method="post" action="admin.php" class="ai-key-box">
                  <h3>Claude (paid)</h3>
                  <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="provider" value="claude">
                  <p class="small muted">Paid key: <a href="https://console.anthropic.com" rel="noopener" target="_blank">console.anthropic.com</a> → API keys. Reads every PDF.</p>
                  <div class="field"><label for="s-claude"><?= $claudeKey !== '' ? 'New Claude API key (leave empty to keep it)' : 'Claude API key' ?></label>
                    <input type="password" id="s-claude" name="anthropic_key" autocomplete="new-password" placeholder="sk-ant-…"></div>
                  <p class="btn-row"><button class="btn btn-primary" name="action" value="save_ai">Save</button>
                    <?php if ($claudeKey !== ''): ?><button class="btn btn-ghost admin-danger" name="remove" value="1" formnovalidate>Remove key</button>
                    <input type="hidden" name="action" value="save_ai"><?php endif; ?></p>
                </form>
<?php admin_ai_oai_box($csrf, $settings, 'openrouter'); ?>
<?php admin_ai_oai_box($csrf, $settings, 'free'); ?>
<?php admin_ai_oai_box($csrf, $settings, 'custom'); ?>
              </div>
              <form method="post" action="admin.php" style="margin-top:8px">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="provider" value="prefs">
                <div class="grid grid-2">
                  <div class="field"><label for="s-ai-first">Ask first</label>
                    <select id="s-ai-first" name="ai_first">
                      <?php $firstNow = isset(AI_NAMES[$settings['ai_first'] ?? '']) ? $settings['ai_first'] : 'gemini';
                            foreach (array_keys(AI_NAMES) as $p): ?>
                      <option value="<?= h($p) ?>"<?= $firstNow === $p ? ' selected' : '' ?>><?= h(ai_name($p, $settings)) ?><?= isset($aiKeys[$p]) ? '' : ' (no key yet)' ?>, then the others</option>
                      <?php endforeach; ?>
                    </select></div>
                  <div class="field"><label for="s-ai-speed">Speed</label>
                    <select id="s-ai-speed" name="ai_speed">
                      <?php foreach (['fast' => 'Fast (recommended)', 'fastest' => 'Fastest (Flash-Lite)', 'careful' => 'Careful (slower)'] as $v => $label): ?>
                      <option value="<?= $v ?>"<?= ai_speed($settings) === $v ? ' selected' : '' ?>><?= $label ?></option>
                      <?php endforeach; ?>
                    </select></div>
                </div>
                <p class="small muted" style="margin-top:0">The others follow in this order: Gemini, Claude, OpenRouter, the free AI, the other AI.
                  Fast: quick models (Gemini Flash, Claude Haiku) with little thinking. Fastest: Gemini Flash-Lite first. Careful: slower,
                  and thinks more about answers it has to work out.</p>
                <button class="btn btn-ghost btn-sm" name="action" value="save_ai">Save these choices</button>
              </form>
            </div>
<?php admin_reply_settings($csrf, $settings); ?>
            <div class="card" style="margin-top:24px" id="password">
<?= admin_super_card($csrf, $settings, 's') ?>
              <p class="small muted" style="margin:14px 0 0">This is the password of this website admin. Students’ passwords:
                Students → “New password”.</p>
            </div>
          </div>
        </div>

<?php else:
    $all = $view === 'messages' ? $messages : $registrations;
    $rows = array_values(array_filter($all, function ($r) use ($q, $status) {
        return admin_matches($r, $q) && ($status === '' || ($status === 'answered') === !empty($r['answered']));
    }));
    $shown = array_slice($rows, (min($page, max(1, (int) ceil(count($rows) / ADMIN_PER_PAGE))) - 1) * ADMIN_PER_PAGE, ADMIN_PER_PAGE);
    $params = ['view' => $view, 'q' => $q, 'status' => $status]; ?>
        <form class="admin-filter" method="get" action="admin.php" role="search">
          <input type="hidden" name="view" value="<?= h($view) ?>">
          <label class="visually-hidden" for="q">Search</label>
          <input type="search" id="q" name="q" value="<?= h($q) ?>" placeholder="Search name, email, phone, text…">
          <?php if ($view === 'messages'): ?>
          <label class="visually-hidden" for="status">Show</label>
          <select id="status" name="status">
            <option value="">All messages</option>
            <option value="waiting"<?= $status === 'waiting' ? ' selected' : '' ?>>Waiting for a reply</option>
            <option value="answered"<?= $status === 'answered' ? ' selected' : '' ?>>Answered</option>
          </select>
          <?php endif; ?>
          <button class="btn btn-primary btn-sm" type="submit">Search</button>
          <?php if ($q !== '' || $status !== ''): ?><a class="btn btn-ghost btn-sm" href="admin.php?view=<?= h($view) ?>">Clear</a><?php endif; ?>
          <a class="btn btn-ghost btn-sm admin-download" href="admin.php?download=<?= h($view) ?>">Download all (CSV)</a>
        </form>
        <?php if ($view === 'messages') { admin_reply_bar($messages, $replies, $csrf, $settings); } ?>
        <p class="muted small"><?= count($rows) ?> of <?= count($all) ?> <?= $view === 'messages' ? 'message(s)' : 'registration(s)' ?>, newest first.</p>
        <?php if (!$rows): ?>
          <div class="card"><p class="muted" style="margin:0"><?= $all ? 'Nothing matches your search.' : ($view === 'messages' ? 'No messages yet. They appear here as soon as someone uses the contact form.' : 'No registrations yet.') ?></p></div>
        <?php elseif ($view === 'messages'): ?>
          <div class="admin-table admin-messages"><table>
            <thead><tr><th>Date</th><th>From</th><th>Topic</th><th>Message</th><th>Status</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody><?php admin_message_rows($shown, $csrf, $back, true, $replies, $settings); ?></tbody>
          </table></div>
        <?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>Date</th><th>Name</th><th>Email / phone</th><th>I am a</th><th>Board / class</th><th>School / college</th><th>Guardian email</th><th>Account</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody><?php admin_registration_rows($shown, $csrf, $back); ?></tbody>
          </table></div>
          <p class="small muted">Students who forgot their password can set a new one with “Forgot your password?” on the
            log in page (by email), or you click “New password” and tell them the new one. “Account: No” – registered
            before exams were on the website: they register again on the website, with the same email address.</p>
        <?php endif; ?>
        <?= admin_pages(count($rows), $page, $params) ?>
<?php endif; ?>
      </div>
    </section>
<?php endif; ?>
  </main>
<?php if ($signedIn): ?>
  </div>
<?php endif; ?>

  <footer class="site-footer">
    <div class="container">
      <div class="footer-bottom">
        <span>&copy; <?= date('Y') ?> Student Cart Online – website admin</span>
        <span><?= h($domain) ?></span>
      </div>
    </div>
  </footer>
  <script src="assets/site.js?v=20271227"></script>
<?php if ($signedIn && $view === 'exam'): ?>
  <script src="assets/admin-exams.js?v=20271227"></script>
<?php endif; ?>
<?php if ($signedIn && in_array($view, ['shop', 'courses', 'library'], true)): ?>
  <script src="assets/admin-shop.js?v=20271227"></script>
<?php endif; ?>
</body>
</html>
<?php
if ($signedIn) {
    auto_remember_site();                     // the website's address, for the links in the automation's emails
}
// The automatic jobs start from tick.php, which assets/site.js asks for once this page has loaded.
