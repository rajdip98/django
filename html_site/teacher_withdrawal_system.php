<?php
/*
 * =====================================================================================================
 *  TEACHER WITHDRAWAL & ADMIN PAYMENT MANAGEMENT SYSTEM                  teacher_withdrawal_system.php
 * =====================================================================================================
 *
 *  One file holds everything: the backend, the teacher's panel and the admin's panel (HTML, CSS and
 *  JavaScript), the action handlers, the integration adapters and the installation SQL. It changes no file
 *  of the website and no existing database table. It adds four tables of its own, and uses the website's
 *  own sign-in, database, teacher wallet, email and private folder.
 *
 *  1. PUT IT IN PLACE
 *   - It comes with the website (html_site/, which is public_html on the hosting), next to admin.php, and is
 *     in the admin menu: "Ask for approval (withdraw)" for teachers, "Withdrawal approvals" for the admins.
 *     It finds the website's files by itself (next to it, in html_site/ beside it, or one folder up). You can
 *     also name the folder in TWS_SITE_DIR below.
 *   - Sign in to the admin panel as usual (your-domain/admin.html), then open
 *     your-domain/teacher_withdrawal_system.php. Teachers sign in the same way, with their teacher
 *     accounts, and open the same address. Each teacher sees only their own money.
 *   - The first visit makes the four tables by itself. If the database user may not create tables, the page
 *     shows the SQL of section 5: paste it in phpMyAdmin (cPanel → phpMyAdmin → your database → SQL).
 *
 *  2. HOW IT FITS THE WEBSITE (the adapters are in section 2 of the code; to fit another portal, change
 *     only them)
 *   - Sign-in: the website's admin session (cookie sco_admin), checked as admin.php checks it:
 *       2 hours without a click, 12 hours after signing in, "Sign out everyone", a changed password,
 *       a teacher turned off.
 *     The website owner and System admins are the admins here; every other staff account is a teacher,
 *     with its own panel. The Exam Vault password applies as on the admin's money pages (My earnings,
 *     Teacher earnings).
 *   - Database: the website's own connection (site-db.php: db()). MySQL / MariaDB in production;
 *     SQLite and PostgreSQL work too. Each change of money is one transaction, with row locks
 *     (SELECT … FOR UPDATE) on MySQL and PostgreSQL. SQLite locks the whole database file for each change.
 *   - Teacher ID: the teacher's account email (site_staff.email, the key of the website's teacher table).
 *   - Wallet: the website's teacher wallet (Teacher earnings). Money comes in as the teacher's share of
 *     exam fees (site_earnings). A withdrawal holds its amount through a row in site_payouts, the wallet's
 *     own payout ledger:
 *       asked for       → 'requested' (held)
 *       accepted        → 'approved' (held)
 *       paid            → 'paid' (taken out for good, with the transaction reference)
 *       rejected, cancelled, or failed and given back → 'rejected' / 'cancelled' (back in the wallet)
 *     Balance = earnings − held − paid: the same number the website shows on My earnings. So no rupee can
 *     be asked for twice, here, there, or both at the same moment. A teacher never sends a balance or a
 *     teacher ID: both come from the server.
 *     The same withdrawals also show on the admin's Teacher earnings page. Anything done to them there
 *     (approve, refuse, mark paid, or the teacher's cancel) is picked up here.
 *   - Notifications: email through the website's mail (form_mail), and the "Updates" list on the teacher's
 *     panel. tws_notify_teacher() and tws_notify_admin() are the place to add SMS, WhatsApp or push.
 *   - Files: UPI QR codes and payment receipts are kept in the website's private folder
 *     (contact-messages/withdrawals/, which the web cannot open), under random names. They are shown only
 *     through this file: a teacher sees only their own, the admins see all.
 *
 *  3. THE WORKFLOW
 *   Teacher: saves where to be paid (UPI ID, UPI mobile number, UPI QR code, bank account). Then asks for
 *   an amount up to the available balance, choosing PhonePe, Google Pay, any UPI app, the QR code or bank
 *   transfer. The amount is held at once.
 *   Admin:
 *     ACCEPT: approves the request; no money has moved yet.
 *     HOLD: puts it on hold, with a reason.
 *     REJECT: refuses it, with a reason; the money goes back to the wallet.
 *   After ACCEPT, the payment screen shows the teacher's UPI ID, number, QR code and bank account, with
 *   copy buttons. Its buttons open a UPI app with the UPI ID and the amount filled in (upi://pay…).
 *   Opening an app sends nothing and proves nothing. The admin sends the money and checks that it went
 *   through. Then the admin types the transaction reference (UTR), the date and the amount, adds the
 *   receipt screenshot, and marks the request PAID.
 *   A payment that did not go through is marked FAILED: the money goes back to the wallet, or stays held
 *   for another try.
 *   Statuses: PENDING, UNDER_REVIEW (on hold), APPROVED, PAYMENT_PROCESSING, PAID, FAILED, REJECTED,
 *   CANCELLED (by the teacher, while pending or on hold). Every step is kept in the history.
 *
 *  4. AUTOMATIC PAYOUTS
 *   This file records transfers the admin makes by hand (PhonePe, Google Pay, any UPI app, bank).
 *   Sending money by itself needs a payout provider's API, for example RazorpayX or Cashfree Payouts.
 *   Add the provider where tws_admin_act() handles 'paid'. Mark a request PAID only from the provider's
 *   verified server-side answer (its signed webhook), never from the browser.
 *
 *  5. INSTALLATION SQL (MySQL / MariaDB). The first visit makes these tables by itself; this is the same SQL.

CREATE TABLE IF NOT EXISTS teacher_payment_details (
  id BIGINT NOT NULL AUTO_INCREMENT,
  teacher_id VARCHAR(191) NOT NULL,
  upi_id VARCHAR(100) NOT NULL DEFAULT '',
  upi_mobile VARCHAR(15) NOT NULL DEFAULT '',
  qr_file VARCHAR(64) NOT NULL DEFAULT '',
  qr_mime VARCHAR(20) NOT NULL DEFAULT '',
  account_holder VARCHAR(150) NOT NULL DEFAULT '',
  account_number VARCHAR(40) NOT NULL DEFAULT '',
  ifsc VARCHAR(20) NOT NULL DEFAULT '',
  bank_name VARCHAR(100) NOT NULL DEFAULT '',
  is_current TINYINT NOT NULL DEFAULT 1,
  created_by VARCHAR(191) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY tpd_teacher (teacher_id, is_current)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS teacher_withdrawal_requests (
  id BIGINT NOT NULL AUTO_INCREMENT,
  teacher_id VARCHAR(191) NOT NULL,
  teacher_name VARCHAR(150) NOT NULL DEFAULT '',
  amount_paise BIGINT NOT NULL,
  method VARCHAR(20) NOT NULL,
  details_id BIGINT NOT NULL,
  teacher_note VARCHAR(300) NOT NULL DEFAULT '',
  status VARCHAR(20) NOT NULL,
  reserve_state VARCHAR(10) NOT NULL,
  wallet_ref VARCHAR(24) NOT NULL,
  active_key VARCHAR(191) NULL,
  admin_remark VARCHAR(500) NOT NULL DEFAULT '',
  decided_by VARCHAR(191) NOT NULL DEFAULT '',
  decided_at DATETIME NULL,
  paid_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY twr_wallet_ref (wallet_ref),
  UNIQUE KEY twr_active (active_key),
  KEY twr_teacher (teacher_id, created_at),
  KEY twr_status (status),
  CONSTRAINT twr_details_fk FOREIGN KEY (details_id) REFERENCES teacher_payment_details (id),
  CONSTRAINT twr_amount_ck CHECK (amount_paise > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS teacher_withdrawal_history (
  id BIGINT NOT NULL AUTO_INCREMENT,
  request_id BIGINT NULL,
  teacher_id VARCHAR(191) NOT NULL,
  actor VARCHAR(191) NOT NULL,
  actor_role VARCHAR(10) NOT NULL,
  action VARCHAR(30) NOT NULL,
  from_status VARCHAR(20) NOT NULL DEFAULT '',
  to_status VARCHAR(20) NOT NULL DEFAULT '',
  note VARCHAR(500) NOT NULL DEFAULT '',
  notified TINYINT NOT NULL DEFAULT 0,
  ip VARCHAR(45) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY twh_request (request_id),
  KEY twh_teacher (teacher_id, created_at),
  CONSTRAINT twh_request_fk FOREIGN KEY (request_id) REFERENCES teacher_withdrawal_requests (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS teacher_payment_receipts (
  id BIGINT NOT NULL AUTO_INCREMENT,
  request_id BIGINT NOT NULL,
  teacher_id VARCHAR(191) NOT NULL,
  reference VARCHAR(60) NOT NULL,
  reference_key VARCHAR(80) NOT NULL,
  amount_paise BIGINT NOT NULL,
  method VARCHAR(20) NOT NULL,
  paid_on DATE NOT NULL,
  receipt_file VARCHAR(64) NOT NULL DEFAULT '',
  receipt_mime VARCHAR(20) NOT NULL DEFAULT '',
  admin_id VARCHAR(191) NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY tpr_request (request_id),
  UNIQUE KEY tpr_reference (reference_key),
  KEY tpr_teacher (teacher_id),
  CONSTRAINT tpr_request_fk FOREIGN KEY (request_id) REFERENCES teacher_withdrawal_requests (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

 *  (end of the SQL)
 * =====================================================================================================
 */

if (PHP_VERSION_ID < 70400) {
    http_response_code(500);
    exit('teacher_withdrawal_system.php needs PHP 7.4 or newer.');
}

/* ===================================================================================== 1. SETTINGS === */

const TWS_SITE_DIR = '';                         // the website's folder (with site-db.php); '' = find it by itself
const TWS_SCHEMA_VERSION = '1';
const TWS_QR_MAX_BYTES = 2097152;                // 2 MB: a teacher's UPI QR code
const TWS_RECEIPT_MAX_BYTES = 5242880;           // 5 MB: a payment receipt or screenshot
const TWS_IMAGE_TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg'];
const TWS_REQUESTS_PER_HOUR = 10;                // a teacher's withdrawal requests in one hour, at most
const TWS_ADMIN_IDLE_SECONDS = 7200;             // as admin.php (ADMIN_IDLE_SECONDS)

/* How the teacher wants to be paid: [label, what it needs: upi (a UPI ID or number), qr (the QR code) or bank]. */
const TWS_METHODS = [
    'phonepe' => ['PhonePe UPI', 'upi'],
    'gpay' => ['Google Pay UPI', 'upi'],
    'upi_any' => ['Any UPI app', 'upi'],
    'upi_qr' => ['UPI QR code', 'qr'],
    'bank' => ['Bank transfer', 'bank'],
];

/* [label, colour, what it means for the teacher] */
const TWS_STATUSES = [
    'PENDING' => ['Pending', 'amber', 'Waiting for the admin. The amount is held in your wallet.'],
    'UNDER_REVIEW' => ['Under review', 'purple', 'On hold: the admin is checking it. The amount stays held.'],
    'APPROVED' => ['Approved', 'blue', 'Approved. The admin will send the money; no money has moved yet.'],
    'PAYMENT_PROCESSING' => ['Payment processing', 'teal', 'The admin is sending the money now.'],
    'PAID' => ['Paid', 'green', 'The money was sent. See the reference and the receipt.'],
    'FAILED' => ['Failed', 'rose', 'The payment did not go through.'],
    'REJECTED' => ['Rejected', 'red', 'Not approved. The money is back in your wallet.'],
    'CANCELLED' => ['Cancelled', 'grey', 'Cancelled. The money is back in your wallet.'],
];

/* The buttons that open a payment app on the admin's phone: [label, link with %s = the encoded query]. */
const TWS_UPI_INTENTS = [
    'upi' => ['Open UPI app', 'upi://pay?%s'],
    'phonepe' => ['Open PhonePe', 'phonepe://pay?%s'],
    'gpay' => ['Open Google Pay', 'tez://upi/pay?%s'],
];

/* ===================================================================== 2. INTEGRATION ADAPTERS === */

/* ---- 2a. The website's files ---- */

function tws_site_dir(): string {
    static $dir = null;
    if ($dir === null) {
        $dir = '';
        $candidates = TWS_SITE_DIR !== '' ? [TWS_SITE_DIR]
            : [__DIR__, __DIR__ . '/html_site', __DIR__ . '/public_html', dirname(__DIR__), dirname(__DIR__) . '/html_site'];
        foreach ($candidates as $d) {
            if (is_file($d . '/site-db.php') && is_file($d . '/earn-store.php') && is_file($d . '/vault-store.php')) {
                $dir = $d;
                break;
            }
        }
    }
    return $dir;
}

function tws_site_load(): void {
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $dir = tws_site_dir();
    if ($dir === '') {
        tws_plain_page(500, 'Website files not found',
            'Put teacher_withdrawal_system.php in public_html, next to admin.php, or name the website folder in TWS_SITE_DIR at the top of the file.');
    }
    require_once $dir . '/earn-store.php';     // the teacher wallet (and the website's database, accounts, email, security log)
    require_once $dir . '/vault-store.php';    // the Exam Vault password
    set_exception_handler('tws_on_error');
}

/* ---- 2b. Who is signed in (the website's admin session) ---- */

function tws_https(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
        || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
}

/* Opens the admin panel's session when the browser has one; false when it has none. */
function tws_session_open(): bool {
    $id = $_COOKIE['sco_admin'] ?? null;
    if (!is_string($id) || !preg_match('/^[A-Za-z0-9,-]{16,128}$/', $id)) {
        return false;
    }
    ini_set('session.use_strict_mode', '1');      // an unknown session id is never taken on
    session_name('sco_admin');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => tws_https(), 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return true;
}

/*
 * The signed-in person, checked as admin.php checks the admin panel's sign-in, or null.
 * ['role' => 'admin'|'teacher', 'id' => teacher ID (email; '' for the website owner), 'name', 'staff' => row|null, 'who' => for the logs]
 */
function tws_current_user(): ?array {
    if (session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION['admin'])
        || time() - (int) ($_SESSION['seen'] ?? 0) > TWS_ADMIN_IDLE_SECONDS) {
        return null;
    }
    $staff = null;
    if (!empty($_SESSION['staff'])) {
        $staff = staff_get((string) $_SESSION['staff']);
        if (!$staff || !$staff['active']) {
            return null;                          // removed or turned off since
        }
    }
    if (sec_session_problem(contact_settings(), $staff) !== '') {
        return null;
    }
    $_SESSION['seen'] = time();                   // work here counts as activity in the admin panel
    if (!$staff) {
        return ['role' => 'admin', 'id' => '', 'name' => 'Website owner', 'staff' => null, 'who' => sec_who(null)];
    }
    return ['role' => $staff['role'] === 'admin' ? 'admin' : 'teacher', 'id' => strtolower((string) $staff['email']),
            'name' => (string) $staff['name'], 'staff' => $staff, 'who' => sec_who($staff)];
}

/* The Exam Vault: with the vault password in use, money pages open only while the person's vault is open. */
function tws_vault_gate(array $u): void {
    $settings = contact_settings();
    if (vault_is_open($settings, $u['staff'])) {
        if (vault_on($settings)) {
            vault_touch();
        }
        return;
    }
    $text = vault_hash_of($settings, $u['staff']) !== ''
        ? 'The Exam Vault is locked. Type your vault password to open withdrawals and payments.'
        : 'Exam Vault: please choose your vault password first. Withdrawals and payments open only with it.';
    if (tws_wants_json()) {
        tws_json(['ok' => false, 'error' => $text], 423);
    }
    $_SESSION['flash'] = $text;                   // shown on the admin panel's vault page
    header('Cache-Control: no-store');
    header('Location: /admin.php?view=vault', true, 303);
    exit;
}

/* ---- 2c. Database helpers (the website's connection) ---- */

function tws_cut($text, int $max): string {
    $text = (string) $text;
    return function_exists('mb_substr') ? mb_substr($text, 0, $max, 'UTF-8') : substr($text, 0, $max);
}

/* Inserts a row into one of this file's tables and returns its id. */
function tws_insert(string $table, array $row, PDO $pdo): int {
    $sql = 'INSERT INTO ' . $table . ' (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')';
    if (db_driver($pdo) === 'pgsql') {
        return (int) db_value($sql . ' RETURNING id', array_values($row), $pdo);
    }
    db_run($sql, array_values($row), $pdo);
    return (int) $pdo->lastInsertId();
}

/* ---- 2d. The teacher wallet (the website's Teacher earnings: site_earnings in, site_payouts out) ---- */

/* Brings the wallet up to date with the exam fees paid since it was last looked at. */
function tws_wallet_sync(): void {
    earn_sync_quietly(contact_settings());
}

/* Locks the teacher's wallet until the transaction ends (the same lock the website takes for its own payouts). */
function tws_wallet_lock(string $teacher, PDO $pdo): void {
    db_one('SELECT email FROM site_staff WHERE email = ?' . db_for_update($pdo), [$teacher], $pdo);
}

/* ['earned', 'held' (asked for or approved, not paid yet), 'paid', 'balance'] in paise. */
function tws_wallet_totals(string $teacher): array {
    $t = earn_totals($teacher);
    return ['earned' => (int) $t['earned'], 'held' => (int) $t['requested'] + (int) $t['approved'], 'paid' => (int) $t['paid'],
            'balance' => (int) $t['balance']];
}

/* Holds $amount from the teacher's wallet: a payout row the website counts at once. */
function tws_wallet_hold(string $ref, string $teacher, int $amount, string $method, array $d, string $note, PDO $pdo): void {
    $bank = TWS_METHODS[$method][1] === 'bank';
    $upi = $d['upi_id'] !== '' ? $d['upi_id'] : ($d['upi_mobile'] !== '' ? $d['upi_mobile'] : 'UPI QR code');
    db_insert('site_payouts', ['id' => $ref, 'email' => $teacher, 'amount_paise' => $amount, 'method' => $bank ? 'bank' : 'upi',
        'upi' => $bank ? '' : $upi, 'account_name' => $bank ? $d['account_holder'] : '', 'account_number' => $bank ? $d['account_number'] : '',
        'ifsc' => $bank ? $d['ifsc'] : '', 'bank' => $bank ? $d['bank_name'] : '', 'status' => 'requested', 'note' => tws_cut($note, 300),
        'admin_note' => '', 'reference' => '', 'requested_at' => db_now(), 'decided_at' => null, 'decided_by' => '', 'paid_at' => null], $pdo);
}

/* Moves the hold to $to ('approved', 'paid', 'rejected', 'cancelled') when it is in one of $from. False: it was not. */
function tws_wallet_move(string $ref, array $from, string $to, array $extra, PDO $pdo): bool {
    $row = ['status' => $to] + $extra;
    $set = implode(', ', array_map(function ($c) { return $c . ' = ?'; }, array_keys($row)));
    $in = implode(', ', array_fill(0, count($from), '?'));
    return db_run("UPDATE site_payouts SET $set WHERE id = ? AND status IN ($in)",
                  array_merge(array_values($row), [$ref], $from), $pdo)->rowCount() === 1;
}

function tws_wallet_state(string $ref, ?PDO $pdo = null): ?array {
    return db_one('SELECT id, status, reference, admin_note, decided_by, paid_at FROM site_payouts WHERE id = ?', [$ref], $pdo);
}

/* The wallet rows of many withdrawals at once, by id. */
function tws_wallet_states(array $refs): array {
    $out = [];
    foreach (array_chunk(array_values(array_unique($refs)), 200) as $part) {
        $rows = db_all('SELECT id, status, reference, admin_note, decided_by, paid_at FROM site_payouts WHERE id IN (' .
                       implode(', ', array_fill(0, count($part), '?')) . ')', $part);
        foreach ($rows as $r) {
            $out[$r['id']] = $r;
        }
    }
    return $out;
}

/* True when another payout of the wallet was already marked paid with this transaction reference. */
function tws_wallet_reference_used(string $key, string $exceptRef, PDO $pdo): bool {
    return (bool) db_one("SELECT id FROM site_payouts WHERE status = 'paid' AND id <> ? AND LOWER(REPLACE(reference, ' ', '')) = ?",
                         [$exceptRef, $key], $pdo);
}

/* ---- 2e. Notifications ---- */

/* A message to a teacher (email; the same text is on their panel under Updates). Add SMS / WhatsApp / push here. */
function tws_notify_teacher(string $teacher, string $subject, string $text): void {
    if (!filter_var($teacher, FILTER_VALIDATE_EMAIL)) {
        return;
    }
    $settings = contact_settings();
    try {
        form_mail($settings, $teacher, $subject, $text . "\n\nYour withdrawals: " . tws_absolute_url() . "\n");
    } catch (Throwable $e) {
        error_log('teacher_withdrawal_system: mail to a teacher failed: ' . $e->getMessage());
    }
}

/* A message to the admins (the website's form address). */
function tws_notify_admin(string $subject, string $text): void {
    $settings = contact_settings();
    $to = payout_admin_email($settings);
    if ($to === '') {
        return;
    }
    try {
        form_mail($settings, $to, $subject, $text . "\n\nOpen the withdrawals: " . tws_absolute_url() . "\n");
    } catch (Throwable $e) {
        error_log('teacher_withdrawal_system: mail to the admin failed: ' . $e->getMessage());
    }
}

/* ---- 2f. Files: QR codes and receipts in the website's private folder ---- */

function tws_store_dir(string $kind): ?string {
    $base = contact_storage_dir();                // contact-messages/: the web server refuses it (its own .htaccess)
    if ($base === null) {
        return null;
    }
    $dir = $base . '/withdrawals/' . ($kind === 'qr' ? 'qr' : 'receipts');
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    if (!is_file($base . '/withdrawals/.htaccess')) {
        @file_put_contents($base . '/withdrawals/.htaccess', "Require all denied\nDeny from all\n");
    }
    return is_dir($dir) && is_writable($dir) ? $dir : null;
}

/* The largest picture that can arrive: $max, or less when the server's own upload limits are lower. */
function tws_upload_limit(int $max): int {
    $bytes = function ($v) {
        $v = trim((string) $v);
        $n = (float) $v;
        $unit = strtolower(substr($v, -1));
        return (int) ($unit === 'g' ? $n * 1073741824 : ($unit === 'm' ? $n * 1048576 : ($unit === 'k' ? $n * 1024 : $n)));
    };
    foreach (['upload_max_filesize', 'post_max_size'] as $key) {
        $limit = $bytes(ini_get($key));
        if ($limit > 0) {
            $max = min($max, $key === 'post_max_size' ? $limit - 65536 : $limit);
        }
    }
    return max(65536, $max);
}

function tws_mb(int $bytes): string {
    $mb = $bytes / 1048576;
    return ($mb >= 1 ? rtrim(rtrim(number_format($mb, 1, '.', ''), '0'), '.') : number_format($mb, 2, '.', '')) . ' MB';
}

/*
 * Checks an uploaded picture (PNG or JPEG, size, real type, real picture) and keeps it under a random name.
 * Returns [file name, mime, ''] or ['', '', what is wrong].
 */
function tws_store_image(array $f, string $kind, int $max): array {
    $max = tws_upload_limit($max);
    $err = isset($f['error']) && is_int($f['error']) ? $f['error'] : UPLOAD_ERR_NO_FILE;     // a list of files ("qr[]") counts as none
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        return ['', '', 'The picture is too big. The most is ' . tws_mb($max) . '.'];
    }
    if ($err !== UPLOAD_ERR_OK || !is_string($f['tmp_name'] ?? null) || !is_uploaded_file($f['tmp_name'])) {
        return ['', '', 'The picture did not arrive. Please choose it again.'];
    }
    $size = (int) @filesize($f['tmp_name']);
    if ($size <= 0 || $size > $max) {
        return ['', '', 'The picture is too big. The most is ' . tws_mb($max) . '.'];
    }
    $ext = strtolower(pathinfo((string) ($f['name'] ?? ''), PATHINFO_EXTENSION));
    if (!in_array($ext, ['png', 'jpg', 'jpeg'], true)) {
        return ['', '', 'Please choose a PNG or JPG picture.'];
    }
    $bytes = (string) @file_get_contents($f['tmp_name']);
    $mime = '';
    if (function_exists('finfo_open') && ($fi = finfo_open(FILEINFO_MIME_TYPE))) {
        $mime = (string) finfo_buffer($fi, $bytes);
        finfo_close($fi);
    }
    $info = @getimagesizefromstring($bytes);
    $type = $info ? (int) $info[2] : 0;
    $real = $type === IMAGETYPE_PNG ? 'image/png' : ($type === IMAGETYPE_JPEG ? 'image/jpeg' : '');
    if ($real === '' || ($mime !== '' && $mime !== $real) || $info[0] < 20 || $info[1] < 20 || $info[0] > 10000 || $info[1] > 10000) {
        return ['', '', 'That file is not a PNG or JPG picture.'];
    }
    if (preg_match('/<\?(php|=)|<script|<html|<svg/i', $bytes)) {
        return ['', '', 'That picture has program code inside it, so it cannot be used.'];
    }
    // Drawn again when the server can (GD): only the picture is kept, nothing hidden in the file.
    if (function_exists('imagecreatefromstring') && $info[0] * $info[1] <= 40000000) {
        $img = @imagecreatefromstring($bytes);
        if (!$img) {
            return ['', '', 'That picture could not be read.'];
        }
        ob_start();
        if ($real === 'image/png') {
            imagesavealpha($img, true);
            imagepng($img, null, 6);
        } else {
            imagejpeg($img, null, 90);
        }
        $clean = (string) ob_get_clean();
        imagedestroy($img);
        if ($clean !== '') {
            $bytes = $clean;
        }
    }
    $dir = tws_store_dir($kind);
    if ($dir === null) {
        return ['', '', 'The server cannot save pictures just now (the private folder is not writable).'];
    }
    $name = bin2hex(random_bytes(16)) . '.' . TWS_IMAGE_TYPES[$real];
    if (@file_put_contents($dir . '/' . $name, $bytes, LOCK_EX) !== strlen($bytes)) {
        @unlink($dir . '/' . $name);
        return ['', '', 'The picture could not be saved. Please try again.'];
    }
    @chmod($dir . '/' . $name, 0600);
    return [$name, $real, ''];
}

function tws_file_path(string $kind, string $name): ?string {
    if (!preg_match('/^[a-f0-9]{32}\.(png|jpg)$/', $name)) {
        return null;
    }
    $dir = tws_store_dir($kind);
    return $dir !== null && is_file($dir . '/' . $name) ? $dir . '/' . $name : null;
}

function tws_file_forget(string $kind, string $name): void {
    $path = tws_file_path($kind, $name);
    if ($path !== null) {
        @unlink($path);
    }
}

/* ======================================================================== 3. DATABASE TABLES === */

function tws_tables(): array {
    return [
        // A teacher's payment details. A change adds a row and keeps the old ones (is_current 0) as the history.
        'teacher_payment_details' => [
            'cols' => [
                'id' => '{ID}',
                'teacher_id' => 'VARCHAR(191) NOT NULL',
                'upi_id' => "VARCHAR(100) NOT NULL DEFAULT ''",
                'upi_mobile' => "VARCHAR(15) NOT NULL DEFAULT ''",
                'qr_file' => "VARCHAR(64) NOT NULL DEFAULT ''",
                'qr_mime' => "VARCHAR(20) NOT NULL DEFAULT ''",
                'account_holder' => "VARCHAR(150) NOT NULL DEFAULT ''",
                'account_number' => "VARCHAR(40) NOT NULL DEFAULT ''",
                'ifsc' => "VARCHAR(20) NOT NULL DEFAULT ''",
                'bank_name' => "VARCHAR(100) NOT NULL DEFAULT ''",
                'is_current' => '{SMALL} NOT NULL DEFAULT 1',
                'created_by' => "VARCHAR(191) NOT NULL DEFAULT ''",
                'created_at' => '{DATETIME} NOT NULL',
            ],
            'keys' => [['tpd_teacher', 'teacher_id, is_current', false]],
            'more' => [],
        ],
        // The withdrawal requests. active_key is the teacher ID while a request holds money (one at a time: a unique key).
        'teacher_withdrawal_requests' => [
            'cols' => [
                'id' => '{ID}',
                'teacher_id' => 'VARCHAR(191) NOT NULL',
                'teacher_name' => "VARCHAR(150) NOT NULL DEFAULT ''",
                'amount_paise' => 'BIGINT NOT NULL',
                'method' => 'VARCHAR(20) NOT NULL',
                'details_id' => 'BIGINT NOT NULL',
                'teacher_note' => "VARCHAR(300) NOT NULL DEFAULT ''",
                'status' => 'VARCHAR(20) NOT NULL',
                'reserve_state' => 'VARCHAR(10) NOT NULL',
                'wallet_ref' => 'VARCHAR(24) NOT NULL',
                'active_key' => 'VARCHAR(191) NULL',
                'admin_remark' => "VARCHAR(500) NOT NULL DEFAULT ''",
                'decided_by' => "VARCHAR(191) NOT NULL DEFAULT ''",
                'decided_at' => '{DATETIME} NULL',
                'paid_at' => '{DATETIME} NULL',
                'created_at' => '{DATETIME} NOT NULL',
                'updated_at' => '{DATETIME} NOT NULL',
            ],
            'keys' => [['twr_wallet_ref', 'wallet_ref', true], ['twr_active', 'active_key', true],
                       ['twr_teacher', 'teacher_id, created_at', false], ['twr_status', 'status', false]],
            'more' => ['CONSTRAINT twr_details_fk FOREIGN KEY (details_id) REFERENCES teacher_payment_details (id)',
                       'CONSTRAINT twr_amount_ck CHECK (amount_paise > 0)'],
        ],
        // Every step of every request, and every change of payment details: the audit history and the teacher's updates.
        'teacher_withdrawal_history' => [
            'cols' => [
                'id' => '{ID}',
                'request_id' => 'BIGINT NULL',
                'teacher_id' => 'VARCHAR(191) NOT NULL',
                'actor' => 'VARCHAR(191) NOT NULL',
                'actor_role' => 'VARCHAR(10) NOT NULL',
                'action' => 'VARCHAR(30) NOT NULL',
                'from_status' => "VARCHAR(20) NOT NULL DEFAULT ''",
                'to_status' => "VARCHAR(20) NOT NULL DEFAULT ''",
                'note' => "VARCHAR(500) NOT NULL DEFAULT ''",
                'notified' => '{SMALL} NOT NULL DEFAULT 0',
                'ip' => "VARCHAR(45) NOT NULL DEFAULT ''",
                'created_at' => '{DATETIME} NOT NULL',
            ],
            'keys' => [['twh_request', 'request_id', false], ['twh_teacher', 'teacher_id, created_at', false]],
            'more' => ['CONSTRAINT twh_request_fk FOREIGN KEY (request_id) REFERENCES teacher_withdrawal_requests (id)'],
        ],
        // The payment of a request: one per request, and each transaction reference only once.
        'teacher_payment_receipts' => [
            'cols' => [
                'id' => '{ID}',
                'request_id' => 'BIGINT NOT NULL',
                'teacher_id' => 'VARCHAR(191) NOT NULL',
                'reference' => 'VARCHAR(60) NOT NULL',
                'reference_key' => 'VARCHAR(80) NOT NULL',
                'amount_paise' => 'BIGINT NOT NULL',
                'method' => 'VARCHAR(20) NOT NULL',
                'paid_on' => '{DATE} NOT NULL',
                'receipt_file' => "VARCHAR(64) NOT NULL DEFAULT ''",
                'receipt_mime' => "VARCHAR(20) NOT NULL DEFAULT ''",
                'admin_id' => 'VARCHAR(191) NOT NULL',
                'created_at' => '{DATETIME} NOT NULL',
            ],
            'keys' => [['tpr_request', 'request_id', true], ['tpr_reference', 'reference_key', true], ['tpr_teacher', 'teacher_id', false]],
            'more' => ['CONSTRAINT tpr_request_fk FOREIGN KEY (request_id) REFERENCES teacher_withdrawal_requests (id)'],
        ],
    ];
}

/* The SQL that makes the tables for 'mysql', 'pgsql' or 'sqlite'. */
/* When the website moves to a new database (Settings → Database, site-db.php db_copy_module()): the four tables
   are made there and their rows copied, ids kept. Nothing is copied when the old database has none of them, or
   the new one already has withdrawal rows of its own. Returns the number of rows copied. */
function tws_copy_tables(PDO $from, PDO $to): int {
    $tables = array_keys(tws_tables());
    $rows = 0;
    foreach ($tables as $table) {
        try {
            $rows += (int) $from->query("SELECT COUNT(*) FROM $table")->fetchColumn();
        } catch (PDOException $e) {
            return 0;                                // the old database never had them
        }
    }
    if ($rows === 0) {
        return 0;
    }
    foreach (tws_schema_sql($to->getAttribute(PDO::ATTR_DRIVER_NAME)) as $sql) {
        $to->exec($sql);
    }
    foreach ($tables as $table) {
        if ((int) $to->query("SELECT COUNT(*) FROM $table")->fetchColumn() > 0) {
            return 0;
        }
    }
    return db_copy_rows($from, $to, $tables);
}

function tws_schema_sql(string $driver): array {
    $types = [
        'mysql' => ['{ID}' => 'BIGINT NOT NULL AUTO_INCREMENT', '{DATETIME}' => 'DATETIME', '{DATE}' => 'DATE', '{SMALL}' => 'TINYINT'],
        'pgsql' => ['{ID}' => 'BIGSERIAL', '{DATETIME}' => 'TIMESTAMP(0)', '{DATE}' => 'DATE', '{SMALL}' => 'SMALLINT'],
        'sqlite' => ['{ID}' => 'INTEGER PRIMARY KEY AUTOINCREMENT', '{DATETIME}' => 'TEXT', '{DATE}' => 'TEXT', '{SMALL}' => 'INTEGER'],
    ][$driver] ?? null;
    if ($types === null) {
        throw new RuntimeException('Unknown database type: ' . $driver);
    }
    $out = [];
    foreach (tws_tables() as $table => $t) {
        $lines = [];
        foreach ($t['cols'] as $name => $type) {
            $lines[] = '  ' . $name . ' ' . strtr($type, $types);
        }
        if ($driver !== 'sqlite') {
            $lines[] = '  PRIMARY KEY (id)';
        }
        $indexes = [];
        foreach ($t['keys'] as list($name, $cols, $unique)) {
            if ($driver === 'mysql') {
                $lines[] = '  ' . ($unique ? 'UNIQUE KEY ' : 'KEY ') . $name . ' (' . $cols . ')';
            } else {
                $indexes[] = 'CREATE ' . ($unique ? 'UNIQUE ' : '') . 'INDEX IF NOT EXISTS ' . $name . ' ON ' . $table . ' (' . $cols . ')';
            }
        }
        foreach ($t['more'] as $line) {
            $lines[] = '  ' . $line;
        }
        $out[] = 'CREATE TABLE IF NOT EXISTS ' . $table . " (\n" . implode(",\n", $lines) . "\n)" .
                 ($driver === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '');   // as the website's own tables
        foreach ($indexes as $sql) {
            $out[] = $sql;
        }
    }
    return $out;
}

/* Makes the tables when they are not there yet. Returns '' or the database's answer. */
function tws_install(): string {
    try {
        foreach (tws_schema_sql(db_driver(db())) as $sql) {
            db()->exec($sql);
        }
        db_meta_set('tws_schema', TWS_SCHEMA_VERSION);
        return '';
    } catch (PDOException $e) {
        error_log('teacher_withdrawal_system: making the tables failed: ' . $e->getMessage());
        return $e->getMessage();
    }
}

/* True when the tables are there (made by themselves on the first visit). $problem: why not. */
function tws_schema_ready(?string &$problem = null): bool {
    static $ready = null;
    if ($ready === true) {
        return true;
    }
    $probe = function () {
        try {
            db_value('SELECT COUNT(*) FROM teacher_payment_receipts WHERE 1 = 0');
            db_value('SELECT COUNT(*) FROM teacher_withdrawal_history WHERE 1 = 0');
            return true;
        } catch (PDOException $e) {
            return false;
        }
    };
    if (db_meta('tws_schema') === TWS_SCHEMA_VERSION && $probe()) {
        return $ready = true;
    }
    $problem = tws_install();
    return $ready = ($problem === '' && $probe());
}

/* =================================================================================== 4. READING === */

function tws_h($v): string {
    return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function tws_money($paise): string {
    return shop_rupees((int) $paise);
}

function tws_code($id): string {
    return 'WR-' . str_pad((string) (int) $id, 6, '0', STR_PAD_LEFT);
}

function tws_method_label($m): string {
    return TWS_METHODS[$m][0] ?? (string) $m;
}

function tws_date($dt, bool $time = true): string {
    $t = $dt ? strtotime((string) $dt) : false;
    return $t ? date($time ? 'd M Y, h:i A' : 'd M Y', $t) : '—';
}

function tws_mask($number): string {
    $number = (string) $number;
    return strlen($number) <= 4 ? $number : str_repeat('•', min(8, strlen($number) - 4)) . substr($number, -4);
}

function tws_details_current(string $teacher): ?array {
    return db_one('SELECT * FROM teacher_payment_details WHERE teacher_id = ? AND is_current = 1 ORDER BY id DESC LIMIT 1', [$teacher]);
}

function tws_details_get(int $id): ?array {
    return db_one('SELECT * FROM teacher_payment_details WHERE id = ?', [$id]);
}

function tws_details_history(string $teacher, int $limit = 10): array {
    return db_all('SELECT * FROM teacher_payment_details WHERE teacher_id = ? AND is_current = 0 ORDER BY id DESC LIMIT ' . (int) $limit, [$teacher]);
}

const TWS_REQUEST_SELECT = 'SELECT r.*, d.upi_id, d.upi_mobile, d.qr_file, d.account_holder, d.account_number, d.ifsc, d.bank_name, ' .
                           'p.id AS receipt_id, p.reference, p.paid_on, p.receipt_file, p.admin_id AS paid_by, p.method AS paid_method ' .
                           'FROM teacher_withdrawal_requests r JOIN teacher_payment_details d ON d.id = r.details_id ' .
                           'LEFT JOIN teacher_payment_receipts p ON p.request_id = r.id ';

function tws_request_get(int $id): ?array {
    return db_one(TWS_REQUEST_SELECT . 'WHERE r.id = ?', [$id]);
}

function tws_requests_of(string $teacher, int $limit = 100): array {
    return db_all(TWS_REQUEST_SELECT . 'WHERE r.teacher_id = ? ORDER BY r.id DESC LIMIT ' . (int) $limit, [$teacher]);
}

/* For the admin: the requests that need them first, then the newest. */
function tws_requests_all(string $status, string $q, int $limit = 300): array {
    $where = [];
    $params = [];
    if (isset(TWS_STATUSES[$status])) {
        $where[] = 'r.status = ?';
        $params[] = $status;
    }
    if ($q !== '') {
        $like = '%' . strtr(strtolower($q), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $where[] = "(LOWER(r.teacher_name) LIKE ? ESCAPE '!' OR LOWER(r.teacher_id) LIKE ? ESCAPE '!')";
        array_push($params, $like, $like);
        if (preg_match('/^(?:WR-?)?0*(\d{1,12})$/i', trim($q), $m)) {
            $where[count($where) - 1] = '(' . substr($where[count($where) - 1], 1, -1) . ' OR r.id = ?)';
            $params[] = (int) $m[1];
        }
    }
    return db_all(TWS_REQUEST_SELECT . ($where ? 'WHERE ' . implode(' AND ', $where) . ' ' : '') .
                  "ORDER BY CASE r.status WHEN 'PENDING' THEN 0 WHEN 'UNDER_REVIEW' THEN 1 WHEN 'APPROVED' THEN 2 WHEN 'PAYMENT_PROCESSING' THEN 3 " .
                  "WHEN 'FAILED' THEN 4 ELSE 5 END, r.id DESC LIMIT " . (int) $limit, $params);
}

function tws_history_of(int $requestId): array {
    return db_all('SELECT * FROM teacher_withdrawal_history WHERE request_id = ? ORDER BY id', [$requestId]);
}

function tws_updates_of(string $teacher, int $limit = 12): array {
    return db_all('SELECT * FROM teacher_withdrawal_history WHERE teacher_id = ? AND notified = 1 ORDER BY id DESC LIMIT ' . (int) $limit, [$teacher]);
}

/* Counts and sums by status: all requests, or one teacher's. */
function tws_counts(?string $teacher = null): array {
    $out = ['held' => 0];
    foreach (TWS_STATUSES as $s => $x) {
        $out[$s] = ['n' => 0, 'sum' => 0];
    }
    $rows = db_all('SELECT status, COUNT(*) AS n, COALESCE(SUM(amount_paise), 0) AS s FROM teacher_withdrawal_requests' .
                   ($teacher !== null ? ' WHERE teacher_id = ?' : '') . ' GROUP BY status', $teacher !== null ? [$teacher] : []);
    foreach ($rows as $r) {
        if (isset($out[$r['status']])) {
            $out[$r['status']] = ['n' => (int) $r['n'], 'sum' => (int) $r['s']];
        }
    }
    $out['held'] = (int) db_value("SELECT COALESCE(SUM(amount_paise), 0) FROM teacher_withdrawal_requests WHERE reserve_state = 'reserved'" .
                                  ($teacher !== null ? ' AND teacher_id = ?' : ''), $teacher !== null ? [$teacher] : []);
    return $out;
}

/* What a payment method needs from the teacher's details: '' when they have it. */
function tws_method_problem(string $method, ?array $d): string {
    $need = TWS_METHODS[$method][1] ?? '';
    if ($need === 'upi' && (!$d || ($d['upi_id'] === '' && $d['upi_mobile'] === ''))) {
        return 'Please save your UPI ID or UPI mobile number first (Where to send your money).';
    }
    if ($need === 'qr' && (!$d || $d['qr_file'] === '')) {
        return 'Please upload your UPI QR code first (Where to send your money).';
    }
    if ($need === 'bank' && (!$d || $d['account_number'] === '' || $d['ifsc'] === '' || $d['account_holder'] === '')) {
        return 'Please save your bank account first (Where to send your money).';
    }
    return '';
}

/* The upi://pay… links for a request (only with a valid UPI ID): [key => [label, link]]. */
function tws_upi_links(array $r): array {
    if ($r['upi_id'] === '' || !shop_valid_upi_id($r['upi_id'])) {
        return [];
    }
    $query = http_build_query(['pa' => $r['upi_id'], 'pn' => tws_cut(form_one_line($r['teacher_name'], 60), 60) ?: 'Teacher',
        'am' => number_format(((int) $r['amount_paise']) / 100, 2, '.', ''), 'cu' => 'INR', 'tn' => 'Withdrawal ' . tws_code($r['id'])],
        '', '&', PHP_QUERY_RFC3986);
    $query = str_replace('%40', '@', $query);       // pa=name@bank: "@" may stand in a query, and some UPI apps want it as it is
    $out = [];
    foreach (TWS_UPI_INTENTS as $key => list($label, $pattern)) {
        $out[$key] = [$label, sprintf($pattern, $query)];
    }
    return $out;
}

/* ========================================================================== 5. CHANGES (money) === */

function tws_ip(): string {
    return tws_cut(preg_replace('/[^0-9A-Fa-f:.]/', '', (string) ($_SERVER['REMOTE_ADDR'] ?? '')), 45);
}

function tws_history(?int $requestId, string $teacher, array $u, string $action, string $from, string $to, string $note, bool $notified, PDO $pdo): void {
    tws_insert('teacher_withdrawal_history', ['request_id' => $requestId, 'teacher_id' => $teacher, 'actor' => tws_cut($u['who'], 191),
        'actor_role' => $u['role'], 'action' => $action, 'from_status' => $from, 'to_status' => $to, 'note' => tws_cut($note, 500),
        'notified' => $notified ? 1 : 0, 'ip' => tws_ip(), 'created_at' => db_now()], $pdo);
}

function tws_lock_request(int $id, PDO $pdo): ?array {
    return db_one('SELECT * FROM teacher_withdrawal_requests WHERE id = ?' . db_for_update($pdo), [$id], $pdo);
}

/* Changes a locked request from its status to $to (with more columns). False: it changed meanwhile. */
function tws_set(array $req, string $to, array $fields, PDO $pdo): bool {
    $row = ['status' => $to, 'updated_at' => db_now()] + $fields;
    $set = implode(', ', array_map(function ($c) { return $c . ' = ?'; }, array_keys($row)));
    return db_run("UPDATE teacher_withdrawal_requests SET $set WHERE id = ? AND status = ? AND reserve_state = ?",
                  array_merge(array_values($row), [(int) $req['id'], $req['status'], $req['reserve_state']]), $pdo)->rowCount() === 1;
}

/* A reason as a sentence: with a full stop at the end. */
function tws_sentence(string $text): string {
    $text = rtrim($text);
    return $text === '' || preg_match('/[.!?…]$/u', $text) ? $text : $text . '.';
}

function tws_reference_key(string $reference): string {
    return strtolower(preg_replace('/\s+/', '', $reference));
}

const TWS_SYSTEM = ['who' => 'teacher-earnings-page', 'role' => 'system'];

/*
 * The wallet row of a request that holds money says something else happened (done on the website's Teacher earnings or
 * My earnings page): the request follows it. Returns the request as it is now, or null when nothing changed.
 */
function tws_follow_wallet(array $req, ?array $w, PDO $pdo): ?array {
    if ($req['reserve_state'] !== 'reserved') {
        return null;
    }
    $now = db_now();
    if ($w === null) {
        $to = 'CANCELLED';
        $fields = ['reserve_state' => 'released', 'active_key' => null, 'admin_remark' => 'The wallet record of this withdrawal is no longer there.'];
        $note = 'The wallet record is no longer there: nothing is held any more.';
    } elseif ($w['status'] === 'paid') {
        $to = 'PAID';
        $fields = ['reserve_state' => 'deducted', 'active_key' => null, 'paid_at' => $w['paid_at'] ?: $now];
        $note = 'Marked paid on the Teacher earnings page' . ($w['reference'] !== '' ? ' (reference ' . $w['reference'] . ')' : '') . '.';
        $key = tws_reference_key((string) $w['reference']);
        if ($key === '' || db_one('SELECT id FROM teacher_payment_receipts WHERE reference_key = ?', [$key], $pdo)) {
            $key = 'wallet:' . $req['wallet_ref'];
        }
        if (!db_one('SELECT id FROM teacher_payment_receipts WHERE request_id = ?', [(int) $req['id']], $pdo)) {
            tws_insert('teacher_payment_receipts', ['request_id' => (int) $req['id'], 'teacher_id' => $req['teacher_id'],
                'reference' => tws_cut($w['reference'] !== '' ? $w['reference'] : '(none given)', 60), 'reference_key' => tws_cut($key, 80),
                'amount_paise' => (int) $req['amount_paise'], 'method' => $req['method'], 'paid_on' => substr((string) ($w['paid_at'] ?: $now), 0, 10),
                'receipt_file' => '', 'receipt_mime' => '', 'admin_id' => tws_cut((string) ($w['decided_by'] ?: 'Teacher earnings page'), 191),
                'created_at' => $now], $pdo);
        }
    } elseif ($w['status'] === 'rejected' || $w['status'] === 'cancelled') {
        $to = $w['status'] === 'rejected' ? 'REJECTED' : 'CANCELLED';
        $remark = (string) $w['admin_note'];
        $fields = ['reserve_state' => 'released', 'active_key' => null, 'admin_remark' => tws_cut($remark, 500)];
        $note = ($to === 'REJECTED' ? 'Refused on the Teacher earnings page' : 'Cancelled on the My earnings page') . ($remark !== '' ? ': ' . tws_sentence($remark) : '.');
    } elseif ($w['status'] === 'approved' && $req['status'] === 'PENDING') {
        $to = 'APPROVED';
        $fields = ['decided_by' => tws_cut((string) $w['decided_by'], 191), 'decided_at' => $now];
        $note = 'Approved on the Teacher earnings page.';
    } else {
        return null;
    }
    if (!tws_set($req, $to, $fields, $pdo)) {
        return null;
    }
    tws_history((int) $req['id'], $req['teacher_id'], TWS_SYSTEM, 'wallet_' . strtolower($to), $req['status'], $to, $note, true, $pdo);
    return tws_lock_request((int) $req['id'], $pdo);
}

/* Brings every request that holds money (or one teacher's) in line with the wallet. */
function tws_follow_wallet_all(?string $teacher = null): void {
    $rows = db_all("SELECT id, wallet_ref, status FROM teacher_withdrawal_requests WHERE reserve_state = 'reserved'" .
                   ($teacher !== null ? ' AND teacher_id = ?' : ''), $teacher !== null ? [$teacher] : []);
    if (!$rows) {
        return;
    }
    $states = tws_wallet_states(array_column($rows, 'wallet_ref'));
    foreach ($rows as $r) {
        $w = $states[$r['wallet_ref']] ?? null;
        $off = $w === null || in_array($w['status'], ['paid', 'rejected', 'cancelled'], true) || ($w['status'] === 'approved' && $r['status'] === 'PENDING');
        if ($off) {
            db_tx(function (PDO $pdo) use ($r) {
                $req = tws_lock_request((int) $r['id'], $pdo);
                if ($req) {
                    tws_follow_wallet($req, tws_wallet_state($req['wallet_ref'], $pdo), $pdo);
                }
            });
        }
    }
}

/* ---- The teacher ---- */

/* Saves where the teacher is paid: a new row; the old one stays in the history. Returns [problem, message]. */
function tws_teacher_details(array $u, array $in, array $files): array {
    if (!$u['staff']) {
        return ['The website owner has no teacher wallet.', ''];
    }
    $upi = trim((string) ($in['upi_id'] ?? ''));
    $mobile = preg_replace('/[\s()-]/', '', (string) ($in['upi_mobile'] ?? ''));
    if (preg_match('/^(?:\+?91|0)(\d{10})$/', $mobile, $m)) {
        $mobile = $m[1];
    }
    $holder = tws_cut(form_one_line($in['account_holder'] ?? '', 150), 150);
    $account = preg_replace('/\s+/', '', (string) ($in['account_number'] ?? ''));
    $ifsc = strtoupper(preg_replace('/\s+/', '', (string) ($in['ifsc'] ?? '')));
    $bank = tws_cut(form_one_line($in['bank_name'] ?? '', 100), 100);
    if ($upi !== '' && (strlen($upi) > 100 || !shop_valid_upi_id($upi))) {
        return ['That UPI ID does not look right. It looks like name@okaxis or 98xxxxxxxx@ybl.', ''];
    }
    if ($mobile !== '' && !preg_match('/^[6-9]\d{9}$/', $mobile)) {
        return ['The UPI mobile number should be a 10-digit Indian mobile number.', ''];
    }
    $anyBank = $holder !== '' || $account !== '' || $ifsc !== '' || $bank !== '';
    if ($anyBank) {
        if (!preg_match('/^\d{6,20}$/', $account)) {
            return ['The bank account number should be 6 to 20 digits.', ''];
        }
        if (!preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $ifsc)) {
            return ['The IFSC code should be 11 letters and numbers, like SBIN0001234.', ''];
        }
        if ($holder === '') {
            return ['Please type the account holder’s name, as the bank has it.', ''];
        }
    }
    $cur = tws_details_current($u['id']);
    $qrFile = $cur ? (string) $cur['qr_file'] : '';
    $qrMime = $cur ? (string) $cur['qr_mime'] : '';
    $newQr = false;
    if (!empty($in['qr_remove'])) {
        $qrFile = $qrMime = '';
    }
    $up = $files['qr'] ?? null;
    if (is_array($up) && (int) ($up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        list($name, $mime, $why) = tws_store_image($up, 'qr', TWS_QR_MAX_BYTES);
        if ($why !== '') {
            return [$why, ''];
        }
        list($qrFile, $qrMime, $newQr) = [$name, $mime, true];
    }
    if ($upi === '' && $mobile === '' && $qrFile === '' && !$anyBank) {
        return ['Please give at least one way to pay you: a UPI ID, a UPI mobile number, a QR code or a bank account.', ''];
    }
    $row = ['upi_id' => $upi, 'upi_mobile' => $mobile, 'qr_file' => $qrFile, 'qr_mime' => $qrMime, 'account_holder' => $holder,
            'account_number' => $account, 'ifsc' => $ifsc, 'bank_name' => $bank];
    $changed = [];
    foreach (['upi_id' => 'UPI ID', 'upi_mobile' => 'UPI mobile number', 'qr_file' => 'QR code', 'account_holder' => 'account holder',
              'account_number' => 'account number', 'ifsc' => 'IFSC', 'bank_name' => 'bank name'] as $k => $label) {
        if (!$cur || (string) $cur[$k] !== (string) $row[$k]) {
            $changed[] = $label;
        }
    }
    if ($cur && !$changed) {
        return ['', 'Nothing changed: your payment details are as they were.'];
    }
    db_tx(function (PDO $pdo) use ($u, $row, $changed, $cur) {
        tws_wallet_lock($u['id'], $pdo);          // one change at a time per teacher
        db_run('UPDATE teacher_payment_details SET is_current = 0 WHERE teacher_id = ? AND is_current = 1', [$u['id']], $pdo);
        tws_insert('teacher_payment_details', $row + ['teacher_id' => $u['id'], 'is_current' => 1, 'created_by' => tws_cut($u['who'], 191),
                                                      'created_at' => db_now()], $pdo);
        tws_history(null, $u['id'], $u, 'details_saved', '', '', ($cur ? 'Payment details changed: ' : 'Payment details saved: ') . implode(', ', $changed) . '.', false, $pdo);
    });
    sec_log($u['who'], 'tws_details', true, 'Withdrawal payment details changed: ' . implode(', ', $changed));
    return ['', $newQr ? 'Saved, with your new QR code.' : 'Saved. New withdrawals are paid there.'];
}

/* A teacher asks for a withdrawal. Returns [problem, request id]. */
function tws_teacher_request(array $u, array $in): array {
    $settings = contact_settings();
    if (!$u['staff']) {
        return ['The website owner has no teacher wallet.', 0];
    }
    if (!earn_on($settings)) {
        return ['Teacher earnings are turned off in the admin panel (Add-ons), so withdrawals are closed for now.', 0];
    }
    $amount = shop_paise_from((string) ($in['amount'] ?? ''));
    if ($amount === null || $amount <= 0) {
        return ['Please type the amount in rupees, like 500.', 0];
    }
    $min = earn_min_paise($settings);
    if ($amount < $min) {
        return ['The smallest withdrawal is ' . tws_money($min) . '.', 0];
    }
    $method = (string) ($in['method'] ?? '');
    if (!isset(TWS_METHODS[$method])) {
        return ['Please choose how you want to be paid.', 0];
    }
    $d = tws_details_current($u['id']);
    $why = tws_method_problem($method, $d);
    if ($why !== '') {
        return [$why, 0];
    }
    if (sec_limited('tws_ask|' . $u['id'], TWS_REQUESTS_PER_HOUR)) {
        return ['Too many withdrawal requests in the last hour. Please wait a while.', 0];
    }
    $note = tws_cut(form_one_line($in['note'] ?? '', 300), 300);
    tws_wallet_sync();
    $ref = store_id(12);
    $id = 0;
    try {
        $problem = db_tx(function (PDO $pdo) use ($u, $amount, $method, $d, $note, $ref, &$id) {
            tws_wallet_lock($u['id'], $pdo);      // the teacher's wallet, until this ends
            $open = db_one('SELECT id FROM teacher_withdrawal_requests WHERE active_key = ?', [$u['id']], $pdo);
            if ($open) {
                return 'Withdrawal ' . tws_code($open['id']) . ' is still open. Wait for it to finish (or cancel it while it is pending) before asking again.';
            }
            if (db_one("SELECT id FROM site_payouts WHERE email = ? AND status = 'requested'", [$u['id']], $pdo)) {
                return 'You have a payout waiting for the admin on the My earnings page. Wait for it, or cancel it there first.';
            }
            $t = tws_wallet_totals($u['id']);
            if ($amount > $t['balance']) {
                return 'Your available balance is ' . tws_money(max(0, $t['balance'])) . '. You cannot ask for more than that.';
            }
            $now = db_now();
            $id = tws_insert('teacher_withdrawal_requests', ['teacher_id' => $u['id'], 'teacher_name' => tws_cut($u['name'], 150),
                'amount_paise' => $amount, 'method' => $method, 'details_id' => (int) $d['id'], 'teacher_note' => $note, 'status' => 'PENDING',
                'reserve_state' => 'reserved', 'wallet_ref' => $ref, 'active_key' => $u['id'], 'admin_remark' => '', 'decided_by' => '',
                'decided_at' => null, 'paid_at' => null, 'created_at' => $now, 'updated_at' => $now], $pdo);
            tws_wallet_hold($ref, $u['id'], $amount, $method, $d,
                            'Withdrawal ' . tws_code($id) . ' (' . tws_method_label($method) . ')' . ($note !== '' ? ': ' . $note : ''), $pdo);
            tws_history($id, $u['id'], $u, 'submitted', '', 'PENDING',
                        'Asked for ' . tws_money($amount) . ' by ' . tws_method_label($method) . '. The amount is held in the wallet.', true, $pdo);
            return '';
        });
    } catch (PDOException $e) {
        if (!db_is_duplicate($e)) {
            throw $e;
        }
        $problem = 'You already have a withdrawal open (it was sent twice). Look at the list below.';
    }
    if ($problem !== '') {
        return [$problem, 0];
    }
    sec_log($u['who'], 'tws_request', true, 'Asked for a withdrawal of ' . tws_money($amount) . ' (' . tws_code($id) . ')');
    tws_notify_teacher($u['id'], 'Withdrawal ' . tws_code($id) . ' received: ' . tws_money($amount),
        'We got your withdrawal request ' . tws_code($id) . ' for ' . tws_money($amount) . ' by ' . tws_method_label($method) . ".\n" .
        'The amount is held in your wallet until the admin decides. You get a message at every step.');
    tws_notify_admin('Withdrawal request ' . tws_code($id) . ': ' . tws_money($amount) . ' for ' . form_one_line($u['name'], 80),
        $u['name'] . ' (' . $u['id'] . ') asks for ' . tws_money($amount) . ' by ' . tws_method_label($method) . '.' .
        ($note !== '' ? "\nThey wrote: " . $note : '') . "\n\nAccept, hold or reject it on the withdrawals page.");
    return ['', $id];
}

/* The teacher cancels their own request while it is pending or on hold (not once it is approved). */
function tws_teacher_cancel(array $u, int $id): string {
    $problem = db_tx(function (PDO $pdo) use ($u, $id) {
        $req = tws_lock_request($id, $pdo);
        if (!$req || $req['teacher_id'] !== $u['id']) {
            return 'That withdrawal is not there.';
        }
        $req = tws_follow_wallet($req, tws_wallet_state($req['wallet_ref'], $pdo), $pdo) ?? $req;
        if (!in_array($req['status'], ['PENDING', 'UNDER_REVIEW'], true)) {
            return 'Withdrawal ' . tws_code($id) . ' is ' . strtolower(TWS_STATUSES[$req['status']][0]) . ': it can no longer be cancelled.';
        }
        if (!tws_wallet_move($req['wallet_ref'], ['requested'], 'cancelled', ['decided_at' => db_now(), 'decided_by' => tws_cut($u['who'], 191)], $pdo)) {
            return 'Withdrawal ' . tws_code($id) . ' was approved already, so it can no longer be cancelled.';
        }
        if (!tws_set($req, 'CANCELLED', ['reserve_state' => 'released', 'active_key' => null], $pdo)) {
            throw new RuntimeException('The withdrawal changed while it was being cancelled.');
        }
        tws_history($id, $u['id'], $u, 'cancelled', $req['status'], 'CANCELLED', 'Cancelled by the teacher. The money is back in the wallet.', true, $pdo);
        return '';
    });
    if ($problem === '') {
        sec_log($u['who'], 'tws_cancel', true, 'Cancelled withdrawal ' . tws_code($id));
    }
    return $problem;
}

/* ---- The admin ---- */

const TWS_ADMIN_ACTIONS = ['accept', 'hold', 'reject', 'processing', 'paid', 'failed', 'retry', 'release', 'receipt_add'];

/*
 * An admin's decision on request $id. Returns [problem, message for the admin].
 * Every change runs in one transaction with the request (and the teacher's wallet row) locked, checks the status it starts
 * from, moves the money in the wallet, writes the history, and tells the teacher.
 */
function tws_admin_act(array $u, int $id, string $act, array $in, array $files): array {
    if ($u['role'] !== 'admin' || !in_array($act, TWS_ADMIN_ACTIONS, true)) {
        return ['Only the admins can do that.', ''];
    }
    $reason = tws_cut(trim(preg_replace('/\s+/', ' ', (string) ($in['reason'] ?? ''))), 500);
    if (in_array($act, ['hold', 'reject', 'failed'], true) && strlen($reason) < 3) {
        return ['Please write the reason (the teacher sees it).', ''];
    }
    // The receipt picture is checked and kept first; it is removed again when the change does not happen.
    $receipt = ['', ''];
    if ($act === 'paid' || $act === 'receipt_add') {
        $up = $files['receipt'] ?? null;
        if (is_array($up) && (int) ($up['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            list($name, $mime, $why) = tws_store_image($up, 'receipt', TWS_RECEIPT_MAX_BYTES);
            if ($why !== '') {
                return [$why, ''];
            }
            $receipt = [$name, $mime];
        } elseif ($act === 'receipt_add') {
            return ['Please choose the receipt picture.', ''];
        }
    }
    $paid = [];
    if ($act === 'paid') {
        $paid = tws_paid_form($in);
        if (is_string($paid)) {
            tws_file_forget('receipt', $receipt[0]);
            return [$paid, ''];
        }
    }
    $notify = null;
    $message = '';
    try {
        $problem = db_tx(function (PDO $pdo) use ($u, $id, $act, $in, $reason, $receipt, $paid, &$notify, &$message) {
            $req = tws_lock_request($id, $pdo);
            if (!$req) {
                return 'That withdrawal is not there.';
            }
            if ($u['id'] !== '' && $req['teacher_id'] === $u['id']) {
                return 'You cannot decide your own withdrawal. The website owner or another System admin decides it.';
            }
            tws_wallet_lock($req['teacher_id'], $pdo);
            $w = tws_wallet_state($req['wallet_ref'], $pdo);
            $followed = tws_follow_wallet($req, $w, $pdo);
            if ($followed) {
                return 'This withdrawal was changed on the Teacher earnings page meanwhile: it is now ' .
                       strtolower(TWS_STATUSES[$followed['status']][0]) . '. Please look again.';
            }
            $code = tws_code($id);
            $amount = tws_money($req['amount_paise']);
            $now = db_now();
            $by = tws_cut($u['who'], 191);
            $from = $req['status'];
            $state = function ($list) use ($req, $code) {
                return in_array($req['status'], $list, true) ? ''
                    : $code . ' is ' . strtolower(TWS_STATUSES[$req['status']][0]) . ($req['status'] === 'FAILED' && $req['reserve_state'] !== 'reserved' ? ' (money given back)' : '') .
                      ': that cannot be done now.';
            };
            switch ($act) {
                case 'accept':
                    if (($p = $state(['PENDING', 'UNDER_REVIEW'])) !== '') {
                        return $p;
                    }
                    if ($w && $w['status'] === 'requested' && !tws_wallet_move($req['wallet_ref'], ['requested'], 'approved', ['decided_at' => $now, 'decided_by' => $by], $pdo)) {
                        return 'The wallet changed meanwhile. Please look again.';
                    }
                    tws_set($req, 'APPROVED', ['decided_by' => $by, 'decided_at' => $now, 'admin_remark' => $reason], $pdo) || tws_conflict();
                    tws_history($id, $req['teacher_id'], $u, 'accepted', $from, 'APPROVED', 'Accepted (approved): the money is to be sent.' . ($reason !== '' ? ' Note: ' . $reason : ''), true, $pdo);
                    $notify = ["Withdrawal $code approved", "Your withdrawal $code for $amount was approved. The admin will now send the money by " .
                               tws_method_label($req['method']) . ". You get another message when it is sent." . ($reason !== '' ? "\nNote: $reason" : '')];
                    $message = "Accepted. Now send $amount, then confirm the payment below.";
                    return '';
                case 'hold':
                    if (($p = $state(['PENDING', 'APPROVED'])) !== '') {
                        return $p;
                    }
                    tws_set($req, 'UNDER_REVIEW', ['admin_remark' => $reason], $pdo) || tws_conflict();
                    tws_history($id, $req['teacher_id'], $u, 'held', $from, 'UNDER_REVIEW', 'On hold: ' . $reason, true, $pdo);
                    $notify = ["Withdrawal $code is on hold", "Your withdrawal $code for $amount is on hold while the admin checks it. The amount stays held in your wallet.\nThe admin wrote: $reason"];
                    $message = "$code is on hold. The teacher was told why.";
                    return '';
                case 'reject':
                    if (($p = $state(['PENDING', 'UNDER_REVIEW', 'APPROVED'])) !== '') {
                        return $p;
                    }
                    if (!tws_wallet_move($req['wallet_ref'], ['requested', 'approved'], 'rejected',
                                         ['admin_note' => tws_cut($reason, 300), 'decided_at' => $now, 'decided_by' => $by], $pdo)) {
                        return 'The wallet changed meanwhile. Please look again.';
                    }
                    tws_set($req, 'REJECTED', ['reserve_state' => 'released', 'active_key' => null, 'admin_remark' => $reason, 'decided_by' => $by,
                                               'decided_at' => $now], $pdo) || tws_conflict();
                    tws_history($id, $req['teacher_id'], $u, 'rejected', $from, 'REJECTED', 'Rejected: ' . tws_sentence($reason) . ' The money is back in the wallet.', true, $pdo);
                    $notify = ["Withdrawal $code was not approved", "Your withdrawal $code for $amount was not approved. The money is back in your wallet.\nReason: $reason"];
                    $message = "$code rejected. $amount is back in the teacher's wallet.";
                    return '';
                case 'processing':
                    if ($req['status'] === 'PAYMENT_PROCESSING') {
                        $message = "$code is already marked as payment processing.";
                        return '';
                    }
                    if (($p = $state(['APPROVED'])) !== '') {
                        return $p;
                    }
                    tws_set($req, 'PAYMENT_PROCESSING', [], $pdo) || tws_conflict();
                    tws_history($id, $req['teacher_id'], $u, 'processing', $from, 'PAYMENT_PROCESSING', 'The admin started sending the money.', true, $pdo);
                    $notify = ["Withdrawal $code: payment processing", "The admin is sending $amount for your withdrawal $code now. You get a message when it is done."];
                    $message = "$code is marked as payment processing. After the money is sent, confirm it with the reference.";
                    return '';
                case 'paid':
                    if (($p = $state(['APPROVED', 'PAYMENT_PROCESSING'])) !== '') {
                        return $p;
                    }
                    if ($paid['amount'] !== (int) $req['amount_paise']) {
                        return 'The amount paid must be the amount asked for: ' . $amount . '.';
                    }
                    if ($paid['date'] < substr((string) $req['created_at'], 0, 10)) {
                        return 'The payment date cannot be before the request (' . tws_date($req['created_at'], false) . ').';
                    }
                    if (db_one('SELECT id FROM teacher_payment_receipts WHERE reference_key = ?', [$paid['key']], $pdo)
                        || tws_wallet_reference_used($paid['key'], $req['wallet_ref'], $pdo)) {
                        return 'That transaction reference was used for another payment already. Please check it.';
                    }
                    if (!tws_wallet_move($req['wallet_ref'], ['requested', 'approved'], 'paid',
                                         ['reference' => tws_cut($paid['reference'], 60), 'paid_at' => $now, 'decided_by' => $by,
                                          'admin_note' => tws_cut('Paid by ' . tws_method_label($paid['method']) . ' on ' . $paid['date'], 300)], $pdo)) {
                        return 'The wallet changed meanwhile. Please look again.';
                    }
                    tws_insert('teacher_payment_receipts', ['request_id' => $id, 'teacher_id' => $req['teacher_id'], 'reference' => tws_cut($paid['reference'], 60),
                        'reference_key' => tws_cut($paid['key'], 80), 'amount_paise' => $paid['amount'], 'method' => $paid['method'], 'paid_on' => $paid['date'],
                        'receipt_file' => $receipt[0], 'receipt_mime' => $receipt[1], 'admin_id' => $by, 'created_at' => $now], $pdo);
                    tws_set($req, 'PAID', ['reserve_state' => 'deducted', 'active_key' => null, 'paid_at' => $now,
                                           'admin_remark' => $reason !== '' ? $reason : $req['admin_remark']], $pdo) || tws_conflict();
                    tws_history($id, $req['teacher_id'], $u, 'paid', $from, 'PAID', 'Paid ' . $amount . ' by ' . tws_method_label($paid['method']) . ' on ' . $paid['date'] .
                                '. Reference: ' . $paid['reference'] . ($receipt[0] !== '' ? '. Receipt added.' : '.'), true, $pdo);
                    $notify = ["Withdrawal $code paid: $amount", "$amount was sent for your withdrawal $code by " . tws_method_label($paid['method']) . " on " .
                               tws_date($paid['date'], false) . ".\nTransaction reference: " . $paid['reference'] . "\nIt can take a little while to show in your account." .
                               ($receipt[0] !== '' ? ' The receipt is on your withdrawals page.' : '')];
                    $message = "$code is paid. $amount left the teacher's wallet for good.";
                    return '';
                case 'failed':
                    if (($p = $state(['APPROVED', 'PAYMENT_PROCESSING'])) !== '') {
                        return $p;
                    }
                    $giveBack = ($in['money'] ?? '') === 'release';
                    if (!$giveBack && ($in['money'] ?? '') !== 'keep') {
                        return 'Please choose what happens to the money: back to the wallet, or kept held for another try.';
                    }
                    if ($giveBack && !tws_wallet_move($req['wallet_ref'], ['requested', 'approved'], 'rejected',
                                                       ['admin_note' => tws_cut('Payment failed: ' . $reason, 300), 'decided_at' => $now, 'decided_by' => $by], $pdo)) {
                        return 'The wallet changed meanwhile. Please look again.';
                    }
                    tws_set($req, 'FAILED', $giveBack ? ['reserve_state' => 'released', 'active_key' => null, 'admin_remark' => $reason] : ['admin_remark' => $reason], $pdo) || tws_conflict();
                    tws_history($id, $req['teacher_id'], $u, 'failed', $from, 'FAILED', 'Payment failed: ' . tws_sentence($reason) .
                                ($giveBack ? ' The money is back in the wallet.' : ' The money stays held for another try.'), true, $pdo);
                    $notify = ["Withdrawal $code: the payment did not go through", "The payment of $amount for your withdrawal $code did not go through.\nReason: $reason\n" .
                               ($giveBack ? 'The money is back in your wallet: you can ask again.' : 'The money stays held while the admin tries again.')];
                    $message = $giveBack ? "$code marked failed; $amount is back in the teacher's wallet." : "$code marked failed; the money stays held. Try again when ready.";
                    return '';
                case 'retry':
                    if ($req['status'] !== 'FAILED' || $req['reserve_state'] !== 'reserved') {
                        return $state([]);
                    }
                    tws_set($req, 'APPROVED', [], $pdo) || tws_conflict();
                    tws_history($id, $req['teacher_id'], $u, 'retry', $from, 'APPROVED', 'The payment will be tried again.', true, $pdo);
                    $notify = ["Withdrawal $code: trying the payment again", "The admin will try the payment of $amount for your withdrawal $code again."];
                    $message = "$code is approved again: send the money and confirm it.";
                    return '';
                case 'release':
                    if ($req['status'] !== 'FAILED' || $req['reserve_state'] !== 'reserved') {
                        return $state([]);
                    }
                    if (!tws_wallet_move($req['wallet_ref'], ['requested', 'approved'], 'rejected',
                                         ['admin_note' => tws_cut('Payment failed: ' . $req['admin_remark'], 300), 'decided_at' => $now, 'decided_by' => $by], $pdo)) {
                        return 'The wallet changed meanwhile. Please look again.';
                    }
                    tws_set($req, 'FAILED', ['reserve_state' => 'released', 'active_key' => null], $pdo) || tws_conflict();
                    tws_history($id, $req['teacher_id'], $u, 'released', $from, 'FAILED', 'The held money was given back to the wallet.', true, $pdo);
                    $notify = ["Withdrawal $code: money back in your wallet", "The $amount held for your withdrawal $code is back in your wallet. You can ask again."];
                    $message = "$amount is back in the teacher's wallet.";
                    return '';
                case 'receipt_add':
                    $rc = db_one('SELECT id, receipt_file FROM teacher_payment_receipts WHERE request_id = ?' . db_for_update($pdo), [$id], $pdo);
                    if ($req['status'] !== 'PAID' || !$rc) {
                        return "$code is not paid yet: add the receipt when you confirm the payment.";
                    }
                    if ($rc['receipt_file'] !== '') {
                        return "$code has its receipt already. A completed payment is not changed.";
                    }
                    db_run('UPDATE teacher_payment_receipts SET receipt_file = ?, receipt_mime = ? WHERE id = ? AND receipt_file = ?',
                           [$receipt[0], $receipt[1], (int) $rc['id'], ''], $pdo);
                    tws_history($id, $req['teacher_id'], $u, 'receipt_added', 'PAID', 'PAID', 'The payment receipt was added.', true, $pdo);
                    $message = "The receipt of $code was added.";
                    return '';
            }
            return 'Please choose what to do.';
        });
    } catch (PDOException $e) {
        tws_file_forget('receipt', $receipt[0]);
        if (db_is_duplicate($e)) {
            return ['That transaction reference (or this payment) was saved already. Please look again.', ''];
        }
        throw $e;
    } catch (Throwable $e) {
        tws_file_forget('receipt', $receipt[0]);
        throw $e;
    }
    if ($problem !== '') {
        tws_file_forget('receipt', $receipt[0]);
        return [$problem, ''];
    }
    $req = tws_request_get($id);
    sec_log($u['who'], 'tws_' . $act, true, ucfirst($act) . ' withdrawal ' . tws_code($id) . ' of ' . tws_money($req['amount_paise'] ?? 0) . ' for ' . ($req['teacher_id'] ?? ''));
    if ($notify && $req) {
        tws_notify_teacher($req['teacher_id'], $notify[0], $notify[1]);
    }
    return ['', $message];
}

function tws_conflict(): bool {
    throw new RuntimeException('The withdrawal changed during the change (another admin at the same moment). Nothing was saved.');
}

/* The "payment done" form: ['reference', 'key', 'amount', 'date', 'method'] or what is wrong. */
function tws_paid_form(array $in) {
    if (($in['confirm'] ?? '') !== '1') {
        return 'Please tick the box to confirm that the money was sent and you checked it went through.';
    }
    $reference = trim(preg_replace('/\s+/', ' ', (string) ($in['reference'] ?? '')));
    if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9 \/_.\-]{3,59}$/', $reference)) {
        return 'Please type the transaction reference (UTR / transaction ID) of the money you sent: 4 to 60 letters and numbers.';
    }
    $amount = shop_paise_from((string) ($in['amount_paid'] ?? ''));
    if ($amount === null || $amount <= 0) {
        return 'Please type the amount you paid, in rupees.';
    }
    $date = (string) ($in['paid_on'] ?? '');
    if (!preg_match('/^(\d{4})-(\d\d)-(\d\d)$/', $date, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
        return 'Please give the payment date.';
    }
    if ($date > date('Y-m-d', time() + 86400)) {
        return 'The payment date cannot be in the future.';
    }
    $method = (string) ($in['paid_method'] ?? '');
    if (!isset(TWS_METHODS[$method])) {
        return 'Please choose how you paid.';
    }
    return ['reference' => $reference, 'key' => tws_reference_key($reference), 'amount' => $amount, 'date' => $date, 'method' => $method];
}

/* ======================================================================= 6. REQUEST HANDLING === */

function tws_url(array $params = []): string {
    $anchor = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($params['#'] ?? ''));
    unset($params['#']);
    $params = array_filter($params, function ($v) { return $v !== '' && $v !== null; });
    return basename(__FILE__) . ($params ? '?' . http_build_query($params) : '') . ($anchor !== '' ? '#' . $anchor : '');
}

function tws_absolute_url(): string {
    list($site) = form_site_host();
    $dir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/');
    return (tws_https() ? 'https://' : 'http://') . $site . $dir . '/' . basename(__FILE__);
}

function tws_redirect(array $params = []): void {
    header('Location: ' . tws_url($params), true, 303);
    exit;
}

function tws_flash(string $kind, string $text): void {
    $_SESSION['tws_flash'] = [$kind, $text];
}

function tws_wants_json(): bool {
    return stripos((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;
}

function tws_json(array $data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data);
    exit;
}

/* The form token of the admin panel's session, and the form sent from this website (as admin.php checks). */
function tws_csrf_ok(): bool {
    if (!hash_equals((string) ($_SESSION['csrf'] ?? ''), (string) ($_POST['csrf'] ?? ''))) {
        return false;
    }
    if (!isset($_SERVER['HTTP_ORIGIN'])) {
        return true;
    }
    $parts = parse_url((string) $_SERVER['HTTP_ORIGIN']);
    if (empty($parts['host'])) {
        return false;
    }
    list($site) = form_site_host();
    return strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '') === $site;
}

function tws_nonce(): string {
    static $n = null;
    return $n ?? ($n = base64_encode(random_bytes(16)));
}

function tws_headers(): void {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, private');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header('X-Robots-Tag: noindex, nofollow');
    $n = tws_nonce();
    header("Content-Security-Policy: default-src 'self'; img-src 'self' blob: data:; style-src 'nonce-$n'; script-src 'nonce-$n'; " .
           "connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'; object-src 'none'");
}

/* A plain page for when the website's own files cannot be used. */
function tws_plain_page(int $code, string $title, string $text): void {
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">' .
         '<meta name="robots" content="noindex"><title>' . tws_h($title) . '</title></head><body style="font-family:system-ui,sans-serif;max-width:640px;margin:40px auto;padding:0 16px;color:#0f172a">' .
         '<h1 style="font-size:1.4rem">' . tws_h($title) . '</h1><p>' . tws_h($text) . '</p><p><a href="/admin.php">Admin panel</a></p></body></html>';
    exit;
}

function tws_on_error(Throwable $e): void {
    error_log('teacher_withdrawal_system: ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    $db = $e instanceof PDOException || (class_exists('DbUnavailable') && $e instanceof DbUnavailable);
    $text = $db ? 'The database cannot be reached just now. Nothing was changed. Please try again in a minute.'
                : ($e instanceof RuntimeException ? $e->getMessage() : 'Something went wrong, and nothing was changed. Please try again.');
    if (!headers_sent() && tws_wants_json()) {
        tws_json(['ok' => false, 'error' => $text], 500);
    }
    tws_plain_page(500, 'Withdrawals', $text);
}

/* Sends a QR code or receipt picture to someone allowed to see it. */
function tws_send_file(array $u, string $kind, int $id): void {
    $row = null;
    if ($kind === 'qr') {
        $row = tws_details_get($id);
        $file = $row['qr_file'] ?? '';
        $mime = $row['qr_mime'] ?? '';
    } elseif ($kind === 'receipt') {
        $row = db_one('SELECT * FROM teacher_payment_receipts WHERE id = ?', [$id]);
        $file = $row['receipt_file'] ?? '';
        $mime = $row['receipt_mime'] ?? '';
    }
    $mine = $row && ($u['role'] === 'admin' || $row['teacher_id'] === $u['id']);
    $path = $mine && $file !== '' ? tws_file_path($kind === 'qr' ? 'qr' : 'receipt', $file) : null;
    if ($path === null || !isset(TWS_IMAGE_TYPES[$mime])) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
        exit('Not found.');
    }
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: inline; filename="' . ($kind === 'qr' ? 'upi-qr' : 'receipt') . '-' . $id . '.' . TWS_IMAGE_TYPES[$mime] . '"');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
    readfile($path);
    exit;
}

function tws_handle_post(array $u): void {
    $json = tws_wants_json();
    if (!$_POST && !$_FILES && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        tws_flash('bad', 'The file is too big for the server. Please choose a smaller picture.');
        tws_redirect([]);
    }
    if (!tws_csrf_ok()) {
        if ($json) {
            tws_json(['ok' => false, 'error' => 'The page expired. Please reload it.'], 403);
        }
        tws_flash('bad', 'The page expired, so nothing was changed. Please try again.');
        tws_redirect([]);
    }
    $act = (string) ($_POST['action'] ?? '');
    $id = (int) ($_POST['id'] ?? 0);
    $mode = ($_POST['mode'] ?? '') === 'me' ? 'me' : '';
    switch ($act) {
        case 'install':
            if ($u['role'] !== 'admin') {
                tws_redirect([]);
            }
            $p = tws_install();
            tws_flash($p === '' ? 'ok' : 'bad', $p === '' ? 'The tables are ready.' : 'The tables could not be made: ' . $p);
            tws_redirect([]);
        case 'details_save':
            list($p, $msg) = tws_teacher_details($u, $_POST, $_FILES);
            tws_flash($p === '' ? 'ok' : 'bad', $p === '' ? $msg : $p);
            tws_redirect(['mode' => $mode, '#' => 'details']);
        case 'request_create':
            list($p, $newId) = tws_teacher_request($u, $_POST);
            tws_flash($p === '' ? 'ok' : 'bad', $p === '' ? 'Withdrawal ' . tws_code($newId) . ' sent. The amount is held in your wallet; the admin was told.' : $p);
            tws_redirect(['mode' => $mode, '#' => $p === '' ? 'history' : 'ask']);
        case 'request_cancel':
            $p = tws_teacher_cancel($u, $id);
            tws_flash($p === '' ? 'ok' : 'bad', $p === '' ? 'Cancelled. The money is back in your wallet.' : $p);
            tws_redirect(['mode' => $mode, '#' => 'history']);
        default:
            if (!in_array($act, TWS_ADMIN_ACTIONS, true)) {
                tws_flash('bad', 'Please choose what to do.');
                tws_redirect([]);
            }
            list($p, $msg) = tws_admin_act($u, $id, $act, $_POST, $_FILES);
            if ($json) {
                $r = tws_request_get($id);
                tws_json(['ok' => $p === '', 'error' => $p, 'message' => $msg, 'status' => $r['status'] ?? null], $p === '' ? 200 : 409);
            }
            tws_flash($p === '' ? 'ok' : 'bad', $p === '' ? $msg : $p);
            tws_redirect(['view' => 'request', 'id' => $id, '#' => in_array($act, ['accept', 'processing', 'retry'], true) && $p === '' ? 'pay' : 'top']);
    }
}

/* Every form and link value this file reads is one piece of text: a list sent in its place ("reason[]=…") is ignored. */
function tws_input_clean(): void {
    foreach (['_GET', '_POST'] as $g) {
        foreach ($GLOBALS[$g] as $k => $v) {
            if (!is_string($v)) {
                $GLOBALS[$g][$k] = '';
            }
        }
    }
}

function tws_main(): void {
    tws_input_clean();
    tws_site_load();
    if (!tws_session_open() || !($u = tws_current_user())) {
        tws_page_signin();
        return;
    }
    tws_vault_gate($u);
    $problem = null;
    if (!tws_schema_ready($problem)) {
        tws_page_install($u, (string) $problem);
        return;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        tws_handle_post($u);
        return;
    }
    if (isset($_GET['file'])) {
        tws_send_file($u, (string) $_GET['file'], (int) ($_GET['id'] ?? 0));
        return;
    }
    $view = (string) ($_GET['view'] ?? '');
    if ($view === 'request') {
        tws_page_request($u, (int) ($_GET['id'] ?? 0));
        return;
    }
    if ($u['role'] === 'admin' && ($_GET['mode'] ?? '') !== 'me') {
        tws_page_admin($u);
        return;
    }
    tws_page_teacher($u);
}

/* ================================================================================= 7. PAGES === */

function tws_csrf_field(): string {
    return '<input type="hidden" name="csrf" value="' . tws_h($_SESSION['csrf'] ?? '') . '">';
}

function tws_badge(string $status, string $reserve = ''): string {
    $s = TWS_STATUSES[$status] ?? [$status, 'grey', ''];
    $extra = $status === 'FAILED' ? ($reserve === 'reserved' ? ' · money held' : ' · money returned') : '';
    return '<span class="badge b-' . $s[1] . '" title="' . tws_h($s[2]) . '">' . tws_h($s[0] . $extra) . '</span>';
}

function tws_page_start(string $title, ?array $u, string $tab = ''): void {
    tws_headers();
    $n = tws_nonce();
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">',
         '<meta name="robots" content="noindex, nofollow"><meta name="tws-csrf" content="', tws_h($_SESSION['csrf'] ?? ''), '">',
         '<meta name="tws-url" content="', tws_h(basename(__FILE__)), '">',
         '<title>', tws_h($title), ' · Withdrawals</title><style nonce="', $n, '">', tws_css(), '</style></head><body>',
         '<header class="top"><div class="brand"><span class="logo">₹</span><span>Withdrawals <small>&amp; payouts</small></span></div><nav>';
    if ($u) {
        if ($u['role'] === 'admin') {
            echo '<a href="', tws_h(tws_url()), '"', $tab === 'admin' ? ' class="on"' : '', '>All requests</a>';
            if ($u['staff']) {
                echo '<a href="', tws_h(tws_url(['mode' => 'me'])), '"', $tab === 'me' ? ' class="on"' : '', '>My withdrawals</a>';
            }
        } else {
            echo '<a href="', tws_h(tws_url()), '"', $tab === 'me' ? ' class="on"' : '', '>My withdrawals</a>';
        }
        echo '<a href="/admin.php">← Admin panel</a></nav><div class="who"><span>', tws_h($u['name']), '</span>',
             '<span class="chip">', $u['role'] === 'admin' ? ($u['staff'] ? 'System admin' : 'Owner') : 'Teacher', '</span></div>';
    } else {
        echo '</nav>';
    }
    echo '</header><main id="top">';
    $f = $_SESSION['tws_flash'] ?? null;
    unset($_SESSION['tws_flash']);
    if (is_array($f) && isset($f[1])) {
        echo '<div class="flash ', $f[0] === 'ok' ? 'ok' : 'bad', '" role="status">', tws_h($f[1]), '</div>';
    }
}

function tws_page_end(): void {
    echo '</main>', tws_dialogs(), '<script nonce="', tws_nonce(), '">', tws_js(), '</script></body></html>';
}

function tws_page_signin(): void {
    tws_page_start('Sign in', null);
    echo '<section class="card narrow"><h1>Please sign in first</h1><p>Withdrawals and payouts open for the admins and the teachers who are ',
         'signed in to the admin panel.</p><p><a class="btn primary" href="/admin.html">Sign in to the admin panel</a></p>',
         '<p class="muted">Then come back to this page.</p></section>';
    tws_page_end();
}

function tws_page_install(array $u, string $problem): void {
    tws_page_start('Set up', $u, 'admin');
    echo '<section class="card"><h1>Withdrawals are not set up yet</h1>';
    if ($u['role'] !== 'admin') {
        echo '<p>The admin has to finish setting up this page first. Please try again later.</p></section>';
        tws_page_end();
        return;
    }
    echo '<p>The four tables of this page could not be made by themselves. The database said:</p><pre class="code">', tws_h($problem), '</pre>',
         '<p>Paste this SQL in phpMyAdmin (cPanel → phpMyAdmin → your database → SQL), then press “Try again”.</p>',
         '<pre class="code">', tws_h(implode(";\n\n", tws_schema_sql(db_driver(db()))) . ';'), '</pre>',
         '<form method="post">', tws_csrf_field(), '<input type="hidden" name="action" value="install"><button class="btn primary">Try again</button></form></section>';
    tws_page_end();
}

/* The details a request was made with, for the admin (full) or the teacher (their own). */
function tws_details_block(array $r, bool $admin): string {
    $rows = [];
    $copy = function ($v, $label) {
        return '<button type="button" class="btn tiny ghost" data-copy="' . tws_h($v) . '" aria-label="Copy ' . tws_h($label) . '">Copy</button>';
    };
    if ($r['upi_id'] !== '') {
        $rows[] = ['UPI ID', '<code>' . tws_h($r['upi_id']) . '</code> ' . $copy($r['upi_id'], 'UPI ID')];
    }
    if ($r['upi_mobile'] !== '') {
        $rows[] = ['UPI mobile number', '<code>' . tws_h($r['upi_mobile']) . '</code> ' . $copy($r['upi_mobile'], 'UPI number')];
    }
    if ($r['qr_file'] !== '') {
        $src = tws_url(['file' => 'qr', 'id' => $r['details_id']]);
        $rows[] = ['UPI QR code', '<a href="' . tws_h($src) . '" target="_blank" rel="noopener" data-qr="' . tws_h($src) . '" data-qr-title="UPI QR code of ' .
                   tws_h($r['teacher_name']) . '"><img class="qr" src="' . tws_h($src) . '" alt="UPI QR code" loading="lazy"></a>' .
                   '<a class="btn tiny ghost" href="' . tws_h($src) . '" target="_blank" rel="noopener" data-qr="' . tws_h($src) . '" data-qr-title="UPI QR code of ' .
                   tws_h($r['teacher_name']) . '">View larger</a>'];
    }
    if ($r['account_number'] !== '') {
        $rows[] = ['Account holder', tws_h($r['account_holder'])];
        $rows[] = ['Account number', '<code>' . tws_h($r['account_number']) . '</code> ' . $copy($r['account_number'], 'account number')];
        $rows[] = ['IFSC', '<code>' . tws_h($r['ifsc']) . '</code> ' . $copy($r['ifsc'], 'IFSC')];
        if ($r['bank_name'] !== '') {
            $rows[] = ['Bank', tws_h($r['bank_name'])];
        }
    }
    if (!$rows) {
        return '<p class="muted">No payment details.</p>';
    }
    $out = '<dl class="kv">';
    foreach ($rows as list($k, $v)) {
        $out .= '<dt>' . tws_h($k) . '</dt><dd>' . $v . '</dd>';
    }
    return $out . '</dl>';
}

function tws_stat(string $label, string $value, string $sub = '', string $tone = ''): string {
    return '<div class="stat ' . $tone . '"><div class="label">' . tws_h($label) . '</div><div class="value">' . tws_h($value) . '</div>' .
           ($sub !== '' ? '<div class="sub">' . tws_h($sub) . '</div>' : '') . '</div>';
}

/* ---- The teacher's panel ---- */

function tws_page_teacher(array $u): void {
    $mode = $u['role'] === 'admin' ? 'me' : '';
    tws_page_start('My withdrawals', $u, 'me');
    if (!$u['staff']) {
        echo '<section class="card narrow"><h1>No wallet</h1><p>The website owner keeps the fees and has no teacher wallet. ',
             'The teachers’ withdrawals are under <a href="', tws_h(tws_url()), '">All requests</a>.</p></section>';
        tws_page_end();
        return;
    }
    $settings = contact_settings();
    tws_wallet_sync();
    tws_follow_wallet_all($u['id']);
    $t = tws_wallet_totals($u['id']);
    $c = tws_counts($u['id']);
    $d = tws_details_current($u['id']);
    $open = db_one('SELECT id FROM teacher_withdrawal_requests WHERE active_key = ?', [$u['id']]);
    $openReq = $open ? tws_request_get((int) $open['id']) : null;
    $list = tws_requests_of($u['id']);
    $on = earn_on($settings);
    $min = earn_min_paise($settings);

    echo '<div class="head"><div><h1>My withdrawals</h1><p class="muted">Your share of exam fees comes into your wallet by itself. ',
         'Ask for it here: the admin approves it and sends it to your UPI or bank account.</p></div></div>';
    echo '<section class="stats">',
         tws_stat('Available balance', tws_money(max(0, $t['balance'])), 'You can ask for this now', 'hero'),
         tws_stat('Total earnings', tws_money($t['earned']), 'Your share of all exam fees'),
         tws_stat('Total withdrawn', tws_money($t['paid']), 'Sent to you'),
         tws_stat('Pending withdrawal', tws_money($t['held']), 'Held until the admin pays it', 'amber'),
         tws_stat('Completed payments', (string) $c['PAID']['n'], tws_money($c['PAID']['sum']), 'green'),
         tws_stat('Rejected requests', (string) $c['REJECTED']['n'], $c['REJECTED']['n'] ? 'See the reasons below' : 'None', 'red'),
         '</section>';

    echo '<div class="grid2"><section class="card" id="ask"><h2>🙋 Ask for approval</h2>';
    if ($openReq) {
        echo '<div class="openreq"><p>', tws_badge($openReq['status'], $openReq['reserve_state']), ' <strong>', tws_h(tws_code($openReq['id'])), '</strong> · ',
             tws_h(tws_money($openReq['amount_paise'])), ' by ', tws_h(tws_method_label($openReq['method'])), '</p><p class="muted">',
             tws_h(TWS_STATUSES[$openReq['status']][2]), '</p>';
        if ($openReq['admin_remark'] !== '') {
            echo '<p class="remark"><strong>Admin:</strong> ', tws_h($openReq['admin_remark']), '</p>';
        }
        echo '<p class="row"><a class="btn ghost" href="', tws_h(tws_url(['view' => 'request', 'id' => $openReq['id']])), '">See its steps</a>';
        if (in_array($openReq['status'], ['PENDING', 'UNDER_REVIEW'], true)) {
            echo '<form method="post" data-confirm="Cancel withdrawal ', tws_h(tws_code($openReq['id'])), '? The money goes back to your wallet.">', tws_csrf_field(),
                 '<input type="hidden" name="action" value="request_cancel"><input type="hidden" name="mode" value="', $mode, '">',
                 '<input type="hidden" name="id" value="', (int) $openReq['id'], '"><button class="btn danger ghost">Cancel it</button></form>';
        }
        echo '</p><p class="muted small">You can ask again once it is finished.</p></div>';
    } elseif (!$on) {
        echo '<p class="notice">Teacher earnings are turned off by the admin for now, so withdrawals are closed.</p>';
    } elseif ($t['balance'] < $min) {
        echo '<p><button type="button" class="btn primary" disabled>🙋 Ask for approval</button></p>',
             '<p class="notice">The smallest withdrawal is ', tws_h(tws_money($min)), '. Your available balance is ', tws_h(tws_money(max(0, $t['balance']))),
             '. The button works once your balance reaches ', tws_h(tws_money($min)), '.</p>';
    } else {
        echo '<form method="post" class="form">', tws_csrf_field(), '<input type="hidden" name="action" value="request_create">',
             '<input type="hidden" name="mode" value="', $mode, '">',
             '<label>Amount (₹)<input name="amount" inputmode="decimal" required autocomplete="off" pattern="[0-9]{1,7}(\.[0-9]{1,2})?" ',
             'placeholder="', tws_h(number_format($min / 100, 0, '.', '')), ' to ', tws_h(number_format(max(0, $t['balance']) / 100, 2, '.', '')), '">',
             '<small>From ', tws_h(tws_money($min)), ' up to ', tws_h(tws_money($t['balance'])), '.</small></label>',
             '<label>How do you want to be paid?<select name="method" required><option value="">Choose…</option>';
        foreach (TWS_METHODS as $key => list($label)) {
            $why = tws_method_problem($key, $d);
            echo '<option value="', $key, '"', $why !== '' ? ' disabled' : '', '>', tws_h($label), $why !== '' ? ' (save the details first)' : '', '</option>';
        }
        echo '</select></label><label>Note for the admin (optional)<input name="note" maxlength="300" autocomplete="off"></label>',
             '<button class="btn primary">🙋 Ask for approval</button><p class="muted small">It goes to the admin for approval. The amount is held in your wallet at once, so it cannot be asked for twice.</p></form>';
    }
    echo '</section>';

    // Where to send the money
    $pre = $d ?: [];
    if (!$d) {                                   // the details already saved on My earnings, as a start
        $s = payout_staff_row($u['id']) ?: [];
        $pre = ['upi_id' => $s['payout_upi'] ?? '', 'upi_mobile' => '', 'qr_file' => '', 'account_holder' => $s['payout_name'] ?? '',
                'account_number' => $s['payout_account'] ?? '', 'ifsc' => $s['payout_ifsc'] ?? '', 'bank_name' => $s['payout_bank'] ?? ''];
    }
    echo '<section class="card" id="details"><h2>Where to send your money</h2>', $d ? '<p class="muted small">Last changed ' . tws_h(tws_date($d['created_at'])) . '.</p>'
         : '<p class="muted small">Not saved yet' . (($pre['upi_id'] ?? '') . ($pre['account_number'] ?? '') !== '' ? ': filled in from My earnings. Press Save.' : '.') . '</p>',
         '<form method="post" enctype="multipart/form-data" class="form">', tws_csrf_field(), '<input type="hidden" name="action" value="details_save">',
         '<input type="hidden" name="mode" value="', $mode, '">',
         '<div class="two"><label>UPI ID<input name="upi_id" maxlength="100" value="', tws_h($pre['upi_id'] ?? ''), '" placeholder="name@okaxis" autocomplete="off"></label>',
         '<label>UPI mobile number<input name="upi_mobile" inputmode="tel" maxlength="15" value="', tws_h($pre['upi_mobile'] ?? ''), '" placeholder="98xxxxxxxx" autocomplete="off"></label></div>',
         '<div class="qrbox"><div><label>UPI QR code (PNG or JPG, up to ', tws_mb(tws_upload_limit(TWS_QR_MAX_BYTES)), ')<input type="file" name="qr" accept="image/png,image/jpeg" data-preview="qrPreview" data-max="',
         tws_upload_limit(TWS_QR_MAX_BYTES), '"></label>';
    if ($d && $d['qr_file'] !== '') {
        echo '<label class="check"><input type="checkbox" name="qr_remove" value="1"> Remove my QR code</label>';
    }
    echo '</div><img id="qrPreview" class="qr big', $d && $d['qr_file'] !== '' ? '' : ' hidden', '" alt="Your UPI QR code" src="',
         $d && $d['qr_file'] !== '' ? tws_h(tws_url(['file' => 'qr', 'id' => $d['id']])) : '', '"></div>',
         '<fieldset><legend>Bank account (for bank transfer)</legend><div class="two">',
         '<label>Account holder name<input name="account_holder" maxlength="150" value="', tws_h($pre['account_holder'] ?? ''), '" autocomplete="off"></label>',
         '<label>Account number<input name="account_number" inputmode="numeric" maxlength="20" value="', tws_h($pre['account_number'] ?? ''), '" autocomplete="off"></label>',
         '<label>IFSC code<input name="ifsc" maxlength="11" value="', tws_h($pre['ifsc'] ?? ''), '" placeholder="SBIN0001234" autocomplete="off"></label>',
         '<label>Bank name<input name="bank_name" maxlength="100" value="', tws_h($pre['bank_name'] ?? ''), '" autocomplete="off"></label></div></fieldset>',
         '<button class="btn primary">Save</button><p class="muted small">Only you and the admins see these. A request keeps the details it was made with; ',
         'every change is kept in the history.</p></form>';
    $old = tws_details_history($u['id']);
    if ($old) {
        echo '<details class="older"><summary>Earlier payment details (', count($old), ')</summary><ul>';
        foreach ($old as $o) {
            $bits = array_filter([$o['upi_id'] !== '' ? 'UPI ' . $o['upi_id'] : '', $o['upi_mobile'] !== '' ? 'number ' . tws_mask($o['upi_mobile']) : '',
                                  $o['qr_file'] !== '' ? 'QR code' : '', $o['account_number'] !== '' ? 'bank ' . tws_mask($o['account_number']) . ' ' . $o['ifsc'] : '']);
            echo '<li><span class="muted">', tws_h(tws_date($o['created_at'])), '</span> ', tws_h(implode(' · ', $bits) ?: '—'), '</li>';
        }
        echo '</ul></details>';
    }
    echo '</section></div>';

    // History
    echo '<section class="card" id="history"><h2>Your withdrawals</h2>';
    if (!$list) {
        echo '<p class="muted">No withdrawals yet.</p>';
    } else {
        echo '<div class="tablewrap"><table class="tbl"><thead><tr><th>Request</th><th>Date</th><th>Amount</th><th>Method</th><th>Status</th>',
             '<th>Admin remarks</th><th>Reference ID</th><th>Receipt</th><th></th></tr></thead><tbody>';
        foreach ($list as $r) {
            echo '<tr><td data-label="Request"><a href="', tws_h(tws_url(['view' => 'request', 'id' => $r['id']])), '">', tws_h(tws_code($r['id'])), '</a></td>',
                 '<td data-label="Date">', tws_h(tws_date($r['created_at'])), '</td><td data-label="Amount"><strong>', tws_h(tws_money($r['amount_paise'])), '</strong></td>',
                 '<td data-label="Method">', tws_h(tws_method_label($r['method'])), '</td><td data-label="Status">', tws_badge($r['status'], $r['reserve_state']), '</td>',
                 '<td data-label="Admin remarks">', $r['admin_remark'] !== '' ? tws_h($r['admin_remark']) : '<span class="muted">—</span>', '</td>',
                 '<td data-label="Reference ID">', $r['reference'] ? '<code>' . tws_h($r['reference']) . '</code>' : '<span class="muted">—</span>', '</td><td data-label="Receipt">';
            if (!empty($r['receipt_file'])) {
                $src = tws_url(['file' => 'receipt', 'id' => $r['receipt_id']]);
                echo '<a href="', tws_h($src), '" target="_blank" rel="noopener" data-qr="', tws_h($src), '" data-qr-title="Receipt of ', tws_h(tws_code($r['id'])), '">View</a>';
            } else {
                echo '<span class="muted">—</span>';
            }
            echo '</td><td><a class="btn tiny ghost" href="', tws_h(tws_url(['view' => 'request', 'id' => $r['id']])), '">Steps</a></td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</section>';

    $updates = tws_updates_of($u['id']);
    if ($updates) {
        echo '<section class="card"><h2>Updates</h2><ul class="updates">';
        foreach ($updates as $h) {
            echo '<li><span class="when">', tws_h(tws_date($h['created_at'])), '</span>', $h['request_id'] ? '<a href="' . tws_h(tws_url(['view' => 'request', 'id' => $h['request_id']])) . '">' .
                 tws_h(tws_code($h['request_id'])) . '</a> ' : '', tws_h($h['note']), '</li>';
        }
        echo '</ul></section>';
    }
    tws_page_end();
}

/* ---- The admin's panel ---- */

function tws_page_admin(array $u): void {
    tws_follow_wallet_all();
    $status = strtoupper((string) ($_GET['status'] ?? ''));
    $status = isset(TWS_STATUSES[$status]) ? $status : '';
    $q = tws_cut(trim((string) ($_GET['q'] ?? '')), 100);
    $c = tws_counts();
    $rows = tws_requests_all($status, $q);
    tws_page_start('All requests', $u, 'admin');
    echo '<div class="head"><div><h1>Withdrawal requests</h1><p class="muted">Accept, hold or reject each request. Accepting approves it: ',
         'then send the money yourself (PhonePe, Google Pay, any UPI app, the QR code or bank transfer), check it went through, and confirm it with the reference.</p></div></div>';
    echo '<section class="stats">',
         tws_stat('Pending requests', (string) $c['PENDING']['n'], tws_money($c['PENDING']['sum']), 'amber'),
         tws_stat('On hold', (string) $c['UNDER_REVIEW']['n'], tws_money($c['UNDER_REVIEW']['sum']), 'purple'),
         tws_stat('Approved', (string) ($c['APPROVED']['n'] + $c['PAYMENT_PROCESSING']['n']), 'to pay: ' . tws_money($c['APPROVED']['sum'] + $c['PAYMENT_PROCESSING']['sum']), 'blue'),
         tws_stat('Paid withdrawals', (string) $c['PAID']['n'], 'all done', 'green'),
         tws_stat('Rejected requests', (string) $c['REJECTED']['n'], $c['FAILED']['n'] ? $c['FAILED']['n'] . ' failed payments' : '', 'red'),
         tws_stat('Total payout amount', tws_money($c['PAID']['sum']), 'held now: ' . tws_money($c['held']), 'hero'),
         '</section>';
    echo '<section class="card"><form class="filters" method="get"><div class="tabs">';
    $tabs = ['' => 'All'] + array_map(function ($s) { return $s[0]; }, TWS_STATUSES);
    foreach ($tabs as $key => $label) {
        $n = $key === '' ? array_sum(array_map(function ($x) { return is_array($x) ? $x['n'] : 0; }, $c)) : $c[$key]['n'];
        echo '<a class="tab', $status === $key ? ' on' : '', '" href="', tws_h(tws_url(['status' => strtolower($key), 'q' => $q])), '">', tws_h($label), ' <span>', $n, '</span></a>';
    }
    echo '</div><input type="hidden" name="status" value="', tws_h(strtolower($status)), '"><div class="search"><input type="search" name="q" value="', tws_h($q),
         '" placeholder="Teacher name, email or WR-number" aria-label="Search"><button class="btn ghost">Search</button></div></form>';
    if (!$rows) {
        echo '<p class="muted">No requests here.</p>';
    } else {
        echo '<div class="tablewrap"><table class="tbl"><thead><tr><th>Request ID</th><th>Teacher name</th><th>Teacher ID</th><th>Amount</th><th>Method</th>',
             '<th>UPI ID</th><th>UPI mobile</th><th>QR code</th><th>Requested</th><th>Status</th><th>Actions</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $open = tws_url(['view' => 'request', 'id' => $r['id']]);
            echo '<tr><td data-label="Request ID"><a href="', tws_h($open), '"><strong>', tws_h(tws_code($r['id'])), '</strong></a></td>',
                 '<td data-label="Teacher name">', tws_h($r['teacher_name']), '</td><td data-label="Teacher ID" class="small">', tws_h($r['teacher_id']), '</td>',
                 '<td data-label="Amount"><strong>', tws_h(tws_money($r['amount_paise'])), '</strong></td><td data-label="Method">', tws_h(tws_method_label($r['method'])), '</td>',
                 '<td data-label="UPI ID">', $r['upi_id'] !== '' ? '<code>' . tws_h($r['upi_id']) . '</code> <button type="button" class="btn tiny ghost" data-copy="' . tws_h($r['upi_id']) . '">Copy</button>' : '<span class="muted">—</span>', '</td>',
                 '<td data-label="UPI mobile">', $r['upi_mobile'] !== '' ? '<code>' . tws_h($r['upi_mobile']) . '</code> <button type="button" class="btn tiny ghost" data-copy="' . tws_h($r['upi_mobile']) . '">Copy</button>' : '<span class="muted">—</span>', '</td><td data-label="QR code">';
            if ($r['qr_file'] !== '') {
                $src = tws_url(['file' => 'qr', 'id' => $r['details_id']]);
                echo '<a href="', tws_h($src), '" target="_blank" rel="noopener" data-qr="', tws_h($src), '" data-qr-title="UPI QR code of ', tws_h($r['teacher_name']), '">',
                     '<img class="qr thumb" src="', tws_h($src), '" alt="QR code" loading="lazy"></a>';
            } else {
                echo '<span class="muted">—</span>';
            }
            echo '</td><td data-label="Requested" class="small">', tws_h(tws_date($r['created_at'])), '</td><td data-label="Status">', tws_badge($r['status'], $r['reserve_state']), '</td>',
                 '<td data-label="Actions"><div class="acts">';
            $self = $u['id'] !== '' && $r['teacher_id'] === $u['id'];
            if (!$self && in_array($r['status'], ['PENDING', 'UNDER_REVIEW'], true)) {
                echo '<form method="post">', tws_csrf_field(), '<input type="hidden" name="action" value="accept"><input type="hidden" name="id" value="', (int) $r['id'], '">',
                     '<button class="btn tiny success">Accept</button></form>';
            }
            if (!$self && in_array($r['status'], ['PENDING', 'APPROVED'], true)) {
                echo '<a class="btn tiny warn" href="', tws_h($open), '#decide" data-reason="hold" data-id="', (int) $r['id'], '" data-title="Hold ', tws_h(tws_code($r['id'])), '">Hold</a>';
            }
            if (!$self && in_array($r['status'], ['PENDING', 'UNDER_REVIEW', 'APPROVED'], true)) {
                echo '<a class="btn tiny danger" href="', tws_h($open), '#decide" data-reason="reject" data-id="', (int) $r['id'], '" data-title="Reject ', tws_h(tws_code($r['id'])), '">Reject</a>';
            }
            if (in_array($r['status'], ['APPROVED', 'PAYMENT_PROCESSING'], true)) {
                echo '<a class="btn tiny primary" href="', tws_h(tws_url(['view' => 'request', 'id' => $r['id'], '#' => 'pay'])), '">Pay</a>';
            }
            echo '<a class="btn tiny ghost" href="', tws_h($open), '">Open</a></div></td></tr>';
        }
        echo '</tbody></table></div>';
    }
    echo '</section>';
    tws_page_end();
}

/* ---- One request: the payment screen (admin) or its steps (teacher) ---- */

function tws_page_request(array $u, int $id): void {
    $req = tws_request_get($id);
    $admin = $u['role'] === 'admin';
    if ($req && $req['reserve_state'] === 'reserved') {
        tws_follow_wallet_all($req['teacher_id']);
        $req = tws_request_get($id);
    }
    if (!$req || (!$admin && $req['teacher_id'] !== $u['id'])) {
        http_response_code(404);
        tws_page_start('Not found', $u);
        echo '<section class="card narrow"><h1>Not found</h1><p>That withdrawal is not there.</p><p><a class="btn ghost" href="', tws_h(tws_url()), '">Back</a></p></section>';
        tws_page_end();
        return;
    }
    $own = $req['teacher_id'] === $u['id'];
    $code = tws_code($id);
    $amount = tws_money($req['amount_paise']);
    $st = $req['status'];
    $back = $admin && !$own ? tws_url() : tws_url(['mode' => $admin ? 'me' : '']);
    tws_page_start($code, $u, $admin && !$own ? 'admin' : 'me');
    echo '<p><a href="', tws_h($back), '">← Back to the list</a></p>';
    echo '<section class="card summary"><div><div class="muted small">Withdrawal request</div><h1>', tws_h($code), ' ', tws_badge($st, $req['reserve_state']), '</h1>',
         '<p class="muted">', tws_h(TWS_STATUSES[$st][2]), '</p></div><div class="amount">', tws_h($amount), '</div>',
         '<dl class="kv"><dt>Teacher</dt><dd>', tws_h($req['teacher_name']), ' <span class="muted small">(', tws_h($req['teacher_id']), ')</span></dd>',
         '<dt>Payment method</dt><dd>', tws_h(tws_method_label($req['method'])), '</dd><dt>Requested</dt><dd>', tws_h(tws_date($req['created_at'])), '</dd>';
    if ($req['teacher_note'] !== '') {
        echo '<dt>Teacher’s note</dt><dd>', tws_h($req['teacher_note']), '</dd>';
    }
    if ($req['admin_remark'] !== '') {
        echo '<dt>Admin remarks</dt><dd class="remark">', tws_h($req['admin_remark']), '</dd>';
    }
    if ($req['reference']) {
        echo '<dt>Transaction reference</dt><dd><code>', tws_h($req['reference']), '</code></dd>';
    }
    echo '</dl></section>';

    $current = $admin ? tws_details_current($req['teacher_id']) : null;
    echo '<div class="grid2"><section class="card"><h2>Teacher payment details</h2>', tws_details_block($req, $admin);
    if ($current && (int) $current['id'] !== (int) $req['details_id'] && in_array($st, ['PENDING', 'UNDER_REVIEW', 'APPROVED', 'PAYMENT_PROCESSING'], true)) {
        echo '<p class="notice small">The teacher changed their payment details after asking (', tws_h(tws_date($current['created_at'])), '). ',
             'This request uses the details above, as they were when the teacher asked.</p>';
    }
    echo '</section>';

    if ($admin && !$own) {
        echo '<section class="card" id="pay"><h2>Pay the teacher</h2>';
        if (in_array($st, ['APPROVED', 'PAYMENT_PROCESSING'], true)) {
            $links = tws_upi_links($req);
            echo '<p>Send <strong>', tws_h($amount), '</strong> to ', tws_h($req['teacher_name']), ' by ', tws_h(tws_method_label($req['method'])), '. ',
                 'Use the UPI ID, the number, the QR code (scan it with your UPI app) or the bank account on the left.</p>';
            if ($links) {
                echo '<div class="row wrap">';
                foreach ($links as $key => list($label, $href)) {
                    echo '<a class="btn ', $key === 'upi' ? 'primary' : 'ghost', '" href="', tws_h($href), '" data-intent data-id="', (int) $id, '">', tws_h($label), '</a>';
                }
                echo '</div><p class="muted small">These buttons work on a phone with a UPI app: the app opens with the UPI ID and ', tws_h($amount),
                     ' filled in. Opening the app does not send money or prove a payment: finish it in the app, then confirm it below.</p>';
            } elseif ($req['upi_mobile'] !== '') {
                echo '<p class="muted small">No UPI ID: in PhonePe or Google Pay, choose “Pay phone number” and use ', tws_h($req['upi_mobile']), '.</p>';
            }
            if ($st === 'APPROVED') {
                echo '<form method="post" class="inline">', tws_csrf_field(), '<input type="hidden" name="action" value="processing"><input type="hidden" name="id" value="', (int) $id, '">',
                     '<button class="btn ghost">Mark as payment processing</button></form>';
            }
            echo '<hr><h3>Confirm the payment</h3><form method="post" enctype="multipart/form-data" class="form" data-confirm="Mark ', tws_h($code), ' as PAID? ',
                 'Only do this after the money has reached the teacher.">', tws_csrf_field(), '<input type="hidden" name="action" value="paid">',
                 '<input type="hidden" name="id" value="', (int) $id, '"><div class="two">',
                 '<label>Transaction reference (UTR / transaction ID)<input name="reference" required maxlength="60" autocomplete="off" placeholder="e.g. 412345678901"></label>',
                 '<label>Amount paid (₹)<input name="amount_paid" required inputmode="decimal" value="', tws_h(number_format($req['amount_paise'] / 100, 2, '.', '')), '"></label>',
                 '<label>Payment date<input type="date" name="paid_on" required value="', date('Y-m-d'), '" max="', date('Y-m-d'), '"></label>',
                 '<label>Paid by<select name="paid_method" required>';
            foreach (TWS_METHODS as $key => list($label)) {
                echo '<option value="', $key, '"', $key === $req['method'] ? ' selected' : '', '>', tws_h($label), '</option>';
            }
            echo '</select></label></div><label>Payment receipt or screenshot (PNG or JPG, up to ', tws_mb(tws_upload_limit(TWS_RECEIPT_MAX_BYTES)), ')<input type="file" name="receipt" accept="image/png,image/jpeg" data-preview="rcPreview" data-max="',
                 tws_upload_limit(TWS_RECEIPT_MAX_BYTES), '"></label><img id="rcPreview" class="qr big hidden" alt="Receipt preview">',
                 '<label>Note for the teacher (optional)<input name="reason" maxlength="500" autocomplete="off"></label>',
                 '<label class="check"><input type="checkbox" name="confirm" value="1" required> I sent the money and checked in my bank / UPI app that it went through.</label>',
                 '<button class="btn success">Mark as PAID</button></form>';
        } elseif (in_array($st, ['PENDING', 'UNDER_REVIEW'], true)) {
            echo '<p class="muted">Accept the request first. No money moves when you accept: the payment screen opens here.</p>';
        } elseif ($st === 'PAID') {
            echo '<p>', tws_badge('PAID'), ' Paid ', tws_h(tws_date($req['paid_at'])), '.</p>';
        } else {
            echo '<p class="muted">Nothing to pay.</p>';
        }
        echo '</section>';
    } elseif ($own && $admin) {
        echo '<section class="card"><h2>Your own request</h2><p class="muted">The website owner or another System admin decides it.</p></section>';
    }
    echo '</div>';

    // The payment record and receipt
    if ($req['receipt_id']) {
        echo '<section class="card"><h2>Payment receipt</h2><dl class="kv"><dt>Reference</dt><dd><code>', tws_h($req['reference']), '</code></dd>',
             '<dt>Amount</dt><dd>', tws_h($amount), '</dd><dt>Paid on</dt><dd>', tws_h(tws_date($req['paid_on'], false)), '</dd>',
             '<dt>Paid by</dt><dd>', tws_h(tws_method_label($req['paid_method'])), '</dd>';
        if ($admin) {
            echo '<dt>Recorded by</dt><dd>', tws_h(tws_actor($req['paid_by'], true)), '</dd>';
        }
        echo '</dl>';
        if (!empty($req['receipt_file'])) {
            $src = tws_url(['file' => 'receipt', 'id' => $req['receipt_id']]);
            echo '<a href="', tws_h($src), '" target="_blank" rel="noopener" data-qr="', tws_h($src), '" data-qr-title="Receipt of ', tws_h($code), '">',
                 '<img class="receipt" src="', tws_h($src), '" alt="Payment receipt"></a>';
        } elseif ($admin && !$own) {
            echo '<form method="post" enctype="multipart/form-data" class="form">', tws_csrf_field(), '<input type="hidden" name="action" value="receipt_add">',
                 '<input type="hidden" name="id" value="', (int) $id, '"><label>Add the receipt (PNG or JPG, up to ', tws_mb(tws_upload_limit(TWS_RECEIPT_MAX_BYTES)), ')<input type="file" name="receipt" required ',
                 'accept="image/png,image/jpeg" data-max="', tws_upload_limit(TWS_RECEIPT_MAX_BYTES), '"></label><button class="btn ghost">Add the receipt</button></form>';
        } else {
            echo '<p class="muted small">No receipt picture was added.</p>';
        }
        echo '</section>';
    }

    // Decisions
    if ($admin && !$own) {
        $can = [
            'accept' => in_array($st, ['PENDING', 'UNDER_REVIEW'], true),
            'hold' => in_array($st, ['PENDING', 'APPROVED'], true),
            'reject' => in_array($st, ['PENDING', 'UNDER_REVIEW', 'APPROVED'], true),
            'failed' => in_array($st, ['APPROVED', 'PAYMENT_PROCESSING'], true),
            'again' => $st === 'FAILED' && $req['reserve_state'] === 'reserved',
        ];
        if (array_filter($can)) {
            echo '<section class="card" id="decide"><h2>Decide</h2><div class="decide">';
            if ($can['accept']) {
                echo '<form method="post" class="box">', tws_csrf_field(), '<input type="hidden" name="action" value="accept"><input type="hidden" name="id" value="', (int) $id, '">',
                     '<h3>Accept</h3><p class="muted small">Approves the request. The money stays held; you pay it next.</p>',
                     '<label>Note (optional)<input name="reason" maxlength="500"></label><button class="btn success">Accept the request</button></form>';
            }
            if ($can['hold']) {
                echo '<form method="post" class="box">', tws_csrf_field(), '<input type="hidden" name="action" value="hold"><input type="hidden" name="id" value="', (int) $id, '">',
                     '<h3>Hold</h3><p class="muted small">Put it on hold to check something. The teacher sees the reason.</p>',
                     '<label>Reason<textarea name="reason" required minlength="3" maxlength="500" rows="2"></textarea></label><button class="btn warn">Put on hold</button></form>';
            }
            if ($can['reject']) {
                echo '<form method="post" class="box">', tws_csrf_field(), '<input type="hidden" name="action" value="reject"><input type="hidden" name="id" value="', (int) $id, '">',
                     '<h3>Reject</h3><p class="muted small">Refuses it. The money goes back to the teacher’s wallet.</p>',
                     '<label>Reason<textarea name="reason" required minlength="3" maxlength="500" rows="2"></textarea></label><button class="btn danger">Reject</button></form>';
            }
            if ($can['failed']) {
                echo '<form method="post" class="box">', tws_csrf_field(), '<input type="hidden" name="action" value="failed"><input type="hidden" name="id" value="', (int) $id, '">',
                     '<h3>Payment failed</h3><p class="muted small">The money did not reach the teacher.</p>',
                     '<label>Reason<textarea name="reason" required minlength="3" maxlength="500" rows="2"></textarea></label>',
                     '<label class="check"><input type="radio" name="money" value="release" required> Give the money back to the wallet</label>',
                     '<label class="check"><input type="radio" name="money" value="keep"> Keep it held, I will try again</label><button class="btn danger ghost">Mark as failed</button></form>';
            }
            if ($can['again']) {
                echo '<form method="post" class="box">', tws_csrf_field(), '<input type="hidden" name="action" value="retry"><input type="hidden" name="id" value="', (int) $id, '">',
                     '<h3>Try again</h3><p class="muted small">Approves it again, to pay it once more.</p><button class="btn primary">Try the payment again</button></form>',
                     '<form method="post" class="box" data-confirm="Give ', tws_h($amount), ' back to the teacher’s wallet?">', tws_csrf_field(), '<input type="hidden" name="action" value="release">',
                     '<input type="hidden" name="id" value="', (int) $id, '"><h3>Give the money back</h3><p class="muted small">Ends it: the held money goes back to the wallet.</p>',
                     '<button class="btn danger ghost">Give it back</button></form>';
            }
            echo '</div></section>';
        }
    }

    // Steps
    echo '<section class="card"><h2>Status history</h2><ol class="timeline">';
    foreach (tws_history_of($id) as $h) {
        echo '<li><div class="when">', tws_h(tws_date($h['created_at'])), '</div><div>', $h['to_status'] !== '' ? tws_badge($h['to_status']) . ' ' : '',
             tws_h($h['note']), ' <span class="muted small">— ', tws_h($admin ? tws_actor($h['actor'], true) : ($h['actor'] === $u['who'] ? 'you' : ($h['actor_role'] === 'system' ? 'admin panel' : 'admin'))), '</span>';
        if ($admin && $h['ip'] !== '') {
            echo ' <span class="muted small">(', tws_h($h['ip']), ')</span>';
        }
        echo '</div></li>';
    }
    echo '</ol></section>';
    tws_page_end();
}

function tws_actor($who, bool $full): string {
    $who = (string) $who;
    if ($who === 'owner') {
        return 'Website owner';
    }
    if ($who === TWS_SYSTEM['who']) {
        return 'Teacher earnings page';
    }
    return strpos($who, 'staff:') === 0 ? substr($who, 6) : $who;
}

/* ======================================================================== 8. CSS + JAVASCRIPT === */

function tws_dialogs(): string {
    return '<dialog id="qrDlg" class="dlg"><div class="dlghead"><strong id="qrTitle">Picture</strong><button type="button" class="btn tiny ghost" data-close>Close</button></div>' .
           '<img id="qrImg" alt=""><p class="muted small center"><a id="qrOpen" href="#" target="_blank" rel="noopener">Open it on its own</a></p></dialog>' .
           '<dialog id="reasonDlg" class="dlg"><form method="post" class="form" id="reasonForm">' . tws_csrf_field() .
           '<input type="hidden" name="action" id="reasonAction"><input type="hidden" name="id" id="reasonId">' .
           '<div class="dlghead"><strong id="reasonTitle">Reason</strong><button type="button" class="btn tiny ghost" data-close>Close</button></div>' .
           '<label>Reason (the teacher sees it)<textarea name="reason" required minlength="3" maxlength="500" rows="3"></textarea></label>' .
           '<button class="btn primary" id="reasonGo">Save</button></form></dialog>';
}

function tws_css(): string {
    return <<<'CSS'
:root{--bg:#f3f5fa;--card:#fff;--ink:#0f172a;--muted:#64748b;--line:#e2e8f0;--brand:#4f46e5;--brand-d:#4338ca;--green:#15803d;--red:#b91c1c;--amber:#b45309;--blue:#1d4ed8;--purple:#6d28d9;--teal:#0f766e;--rose:#be123c;--grey:#4b5563;--r:14px}
*{box-sizing:border-box}html{-webkit-text-size-adjust:100%}
body{margin:0;font:15px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,"Noto Sans",Arial,sans-serif;background:var(--bg);color:var(--ink)}
a{color:var(--brand)}code{font:13px ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;background:#f1f5f9;padding:2px 6px;border-radius:6px;word-break:break-all}
.top{position:sticky;top:0;z-index:10;display:flex;flex-wrap:wrap;gap:10px 18px;align-items:center;justify-content:space-between;padding:10px 20px;background:#0f172a;color:#fff}
.brand{display:flex;gap:10px;align-items:center;font-weight:700;font-size:17px}.brand small{font-weight:500;opacity:.7}
.logo{display:grid;place-items:center;width:34px;height:34px;border-radius:10px;background:linear-gradient(135deg,#6366f1,#22c55e);font-size:18px}
.top nav{display:flex;flex-wrap:wrap;gap:4px}.top nav a{color:#cbd5e1;text-decoration:none;padding:6px 12px;border-radius:8px}.top nav a:hover,.top nav a.on{background:#1e293b;color:#fff}
.who{display:flex;gap:8px;align-items:center;font-size:14px}.chip{background:#334155;border-radius:99px;padding:2px 10px;font-size:12px}
main{max-width:1240px;margin:0 auto;padding:20px 16px 60px}
h1{font-size:1.45rem;margin:.2em 0}h2{font-size:1.1rem;margin:0 0 12px}h3{font-size:1rem;margin:0 0 6px}
.head{display:flex;justify-content:space-between;gap:16px;align-items:flex-end;margin-bottom:14px}.head p{margin:.2em 0;max-width:760px}
.muted{color:var(--muted)}.small{font-size:13px}.center{text-align:center}.hidden{display:none!important}
.card{background:var(--card);border:1px solid var(--line);border-radius:var(--r);padding:18px;margin-bottom:16px;box-shadow:0 1px 2px rgba(15,23,42,.04)}
.card.narrow{max-width:560px;margin:40px auto}
.flash{padding:12px 16px;border-radius:12px;margin-bottom:16px;font-weight:500}.flash.ok{background:#dcfce7;color:#14532d}.flash.bad{background:#fee2e2;color:#7f1d1d}
.notice{background:#fef3c7;color:#78350f;padding:10px 12px;border-radius:10px}
.stats{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:12px;margin-bottom:16px}
.stat{background:var(--card);border:1px solid var(--line);border-top:4px solid #94a3b8;border-radius:var(--r);padding:14px}
.stat .label{font-size:12px;letter-spacing:.04em;text-transform:uppercase;color:var(--muted)}.stat .value{font-size:1.5rem;font-weight:700;margin:2px 0}.stat .sub{font-size:13px;color:var(--muted)}
.stat.hero{border-top-color:var(--brand);background:linear-gradient(180deg,#eef2ff,#fff)}.stat.green{border-top-color:#22c55e}.stat.red{border-top-color:#ef4444}
.stat.amber{border-top-color:#f59e0b}.stat.blue{border-top-color:#3b82f6}.stat.purple{border-top-color:#8b5cf6}
.grid2{display:grid;grid-template-columns:1fr 1fr;gap:16px}.grid2>.card{margin-bottom:0}.grid2{margin-bottom:16px}
.form{display:grid;gap:12px}.form label{display:grid;gap:4px;font-weight:600;font-size:14px}.form small{font-weight:400;color:var(--muted)}
.two{display:grid;grid-template-columns:1fr 1fr;gap:12px}
input,select,textarea{font:inherit;padding:9px 11px;border:1px solid #cbd5e1;border-radius:10px;background:#fff;color:var(--ink);width:100%}
input:focus,select:focus,textarea:focus{outline:2px solid #a5b4fc;border-color:var(--brand)}
input[type=checkbox],input[type=radio]{width:auto}.check{display:flex!important;align-items:center;gap:8px;font-weight:500!important}
fieldset{border:1px solid var(--line);border-radius:12px;padding:10px 12px}legend{font-weight:600;font-size:14px;padding:0 6px}
.btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;font:inherit;font-weight:600;padding:9px 16px;border-radius:10px;border:1px solid transparent;cursor:pointer;text-decoration:none;background:#e2e8f0;color:var(--ink);white-space:nowrap}
.btn:hover{filter:brightness(.96)}.btn.primary{background:var(--brand);color:#fff}.btn.success{background:#16a34a;color:#fff}.btn.danger{background:#dc2626;color:#fff}.btn.warn{background:#f59e0b;color:#1f1300}
.btn.ghost{background:#fff;border-color:#cbd5e1;color:var(--ink)}.btn.danger.ghost{color:#b91c1c;border-color:#fca5a5}.btn.tiny{padding:4px 10px;font-size:13px;border-radius:8px}
.btn:disabled{opacity:.5;cursor:not-allowed;filter:none}
.row{display:flex;gap:8px;align-items:center}.row.wrap{flex-wrap:wrap}.inline{display:inline}
.badge{display:inline-block;padding:3px 10px;border-radius:99px;font-size:12px;font-weight:700;vertical-align:middle;white-space:nowrap}
.b-amber{background:#fef3c7;color:var(--amber)}.b-purple{background:#ede9fe;color:var(--purple)}.b-blue{background:#dbeafe;color:var(--blue)}.b-teal{background:#ccfbf1;color:var(--teal)}
.b-green{background:#dcfce7;color:var(--green)}.b-rose{background:#ffe4e6;color:var(--rose)}.b-red{background:#fee2e2;color:var(--red)}.b-grey{background:#e5e7eb;color:var(--grey)}
.tablewrap{overflow-x:auto}.tbl{width:100%;border-collapse:collapse;font-size:14px}.tbl th{text-align:left;font-size:12px;text-transform:uppercase;letter-spacing:.04em;color:var(--muted);padding:8px;border-bottom:1px solid var(--line);white-space:nowrap}
.tbl td{padding:10px 8px;border-bottom:1px solid #f1f5f9;vertical-align:middle}.tbl code{white-space:nowrap;word-break:normal}.tbl tr:hover td{background:#fafbff}
.acts{display:flex;flex-wrap:wrap;gap:4px}.acts form{display:inline}
.qr{border:1px solid var(--line);border-radius:10px;background:#fff;display:block}.qr.thumb{width:44px;height:44px;object-fit:cover}.qr.big{max-width:180px;max-height:180px;object-fit:contain}
.qrbox{display:flex;gap:16px;align-items:flex-start;flex-wrap:wrap}.qrbox>div{flex:1;min-width:220px;display:grid;gap:8px}
dl.kv{display:grid;grid-template-columns:max-content 1fr;gap:8px 16px;margin:0}dl.kv dt{color:var(--muted);font-size:14px}dl.kv dd{margin:0;display:flex;flex-wrap:wrap;gap:6px;align-items:center}
dl.kv dd img.qr{width:160px;height:160px;object-fit:contain}
.summary{display:grid;grid-template-columns:1fr auto;gap:12px 24px;align-items:start}.summary .kv{grid-column:1/-1}.amount{font-size:2rem;font-weight:800;color:var(--brand-d)}
.remark{background:#f8fafc;border-left:3px solid var(--brand);padding:6px 10px;border-radius:6px}
.openreq{display:grid;gap:4px}.openreq p{margin:0}
.filters{display:grid;gap:10px;margin-bottom:12px}.tabs{display:flex;flex-wrap:wrap;gap:6px}.tab{padding:5px 12px;border-radius:99px;background:#f1f5f9;color:var(--ink);text-decoration:none;font-size:14px}
.tab span{color:var(--muted);font-size:12px}.tab.on{background:var(--brand);color:#fff}.tab.on span{color:#e0e7ff}.search{display:flex;gap:8px;max-width:520px}
.decide{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:12px}.box{border:1px solid var(--line);border-radius:12px;padding:12px;display:grid;gap:8px;align-content:start}
.timeline{list-style:none;margin:0;padding:0;border-left:2px solid var(--line)}.timeline li{position:relative;padding:0 0 14px 18px}.timeline li:before{content:"";position:absolute;left:-7px;top:6px;width:12px;height:12px;border-radius:50%;background:var(--brand);border:2px solid #fff}
.timeline .when,.updates .when{font-size:12px;color:var(--muted)}.updates{list-style:none;margin:0;padding:0;display:grid;gap:8px}.updates li{display:grid;gap:2px;padding-bottom:8px;border-bottom:1px solid #f1f5f9}
.older ul{margin:8px 0 0;padding-left:18px;font-size:14px}.receipt{max-width:100%;max-height:420px;border:1px solid var(--line);border-radius:10px}
.code{white-space:pre-wrap;background:#0f172a;color:#e2e8f0;padding:12px;border-radius:10px;font-size:12px;overflow:auto;max-height:360px}
hr{border:0;border-top:1px solid var(--line);margin:16px 0}
.dlg{border:0;border-radius:16px;padding:16px;max-width:min(560px,94vw);width:100%;box-shadow:0 20px 50px rgba(0,0,0,.3)}.dlg::backdrop{background:rgba(15,23,42,.6)}
.dlghead{display:flex;justify-content:space-between;align-items:center;margin-bottom:10px}#qrImg{display:block;max-width:100%;max-height:70vh;margin:0 auto;border-radius:10px}
.copied{background:#16a34a!important;color:#fff!important;border-color:#16a34a!important}
@media (max-width:900px){.grid2{grid-template-columns:1fr}.grid2>.card{margin-bottom:0}}
@media (max-width:760px){.top{position:static}main{padding:14px 10px 50px}.two{grid-template-columns:1fr}.summary{grid-template-columns:1fr}.amount{font-size:1.6rem}
.tbl thead{display:none}.tbl,.tbl tbody,.tbl tr,.tbl td{display:block;width:100%}.tbl tr{border:1px solid var(--line);border-radius:12px;margin-bottom:10px;padding:6px 10px}
.tbl td{display:flex;justify-content:space-between;gap:12px;align-items:center;border-bottom:1px dashed #eef2f7;padding:7px 0;text-align:right}.tbl td:last-child{border-bottom:0}
.tbl td:before{content:attr(data-label);font-weight:600;color:var(--muted);text-align:left}.who{width:100%;justify-content:space-between}dl.kv{grid-template-columns:1fr}}
CSS;
}

function tws_js(): string {
    return <<<'JS'
(function () {
  'use strict';
  var csrf = (document.querySelector('meta[name="tws-csrf"]') || {}).content || '';
  var self = (document.querySelector('meta[name="tws-url"]') || {}).content || '';
  function copyText(text, btn) {
    var done = function () { var t = btn.textContent; btn.classList.add('copied'); btn.textContent = 'Copied'; setTimeout(function () { btn.classList.remove('copied'); btn.textContent = t; }, 1400); };
    if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(text).then(done, function () { fallback(text); done(); }); }
    else { fallback(text); done(); }
  }
  function fallback(text) {
    var ta = document.createElement('textarea'); ta.value = text; ta.setAttribute('readonly', ''); ta.style.position = 'fixed'; ta.style.opacity = '0';
    document.body.appendChild(ta); ta.select(); try { document.execCommand('copy'); } catch (e) {} document.body.removeChild(ta);
  }
  function dlg(id) { var d = document.getElementById(id); return d && typeof d.showModal === 'function' ? d : null; }
  document.addEventListener('click', function (e) {
    var t = e.target;
    var b = t.closest('[data-copy]');
    if (b) { e.preventDefault(); copyText(b.getAttribute('data-copy'), b); return; }
    var q = t.closest('[data-qr]');
    if (q) {
      var d = dlg('qrDlg'); if (!d) { return; }
      e.preventDefault();
      var src = q.getAttribute('data-qr');
      document.getElementById('qrImg').src = src; document.getElementById('qrImg').alt = q.getAttribute('data-qr-title') || '';
      document.getElementById('qrTitle').textContent = q.getAttribute('data-qr-title') || 'Picture';
      document.getElementById('qrOpen').href = src; d.showModal(); return;
    }
    var r = t.closest('[data-reason]');
    if (r) {
      var rd = dlg('reasonDlg'); if (!rd) { return; }
      e.preventDefault();
      document.getElementById('reasonAction').value = r.getAttribute('data-reason');
      document.getElementById('reasonId').value = r.getAttribute('data-id');
      document.getElementById('reasonTitle').textContent = r.getAttribute('data-title') || 'Reason';
      var go = document.getElementById('reasonGo');
      go.textContent = r.getAttribute('data-reason') === 'reject' ? 'Reject' : 'Put on hold';
      go.className = 'btn ' + (r.getAttribute('data-reason') === 'reject' ? 'danger' : 'warn');
      rd.querySelector('textarea').value = ''; rd.showModal(); rd.querySelector('textarea').focus(); return;
    }
    var c = t.closest('[data-close]');
    if (c) { var cd = c.closest('dialog'); if (cd) { cd.close(); } return; }
    var i = t.closest('[data-intent]');
    if (i) {
      e.preventDefault();
      var href = i.getAttribute('href');
      var body = new FormData(); body.append('csrf', csrf); body.append('action', 'processing'); body.append('id', i.getAttribute('data-id'));
      fetch(self, { method: 'POST', body: body, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
        .then(function (res) { return res.json().catch(function () { return { ok: false, error: 'The page expired. Please reload it.' }; }); })
        .then(function (j) {
          if (j.ok || j.status === 'PAYMENT_PROCESSING') { window.location.href = href; setTimeout(function () { window.location.reload(); }, 2500); }
          else { alert(j.error || 'That could not be done.'); }
        })
        .catch(function () { window.location.href = href; });
    }
  });
  document.addEventListener('submit', function (e) {
    var f = e.target, msg = f.getAttribute('data-confirm');
    if (msg && !window.confirm(msg)) { e.preventDefault(); return; }
    var btn = f.querySelector('button:not([type=button])');
    if (btn) { setTimeout(function () { btn.disabled = true; btn.textContent = 'Please wait…'; }, 0); }
  });
  Array.prototype.forEach.call(document.querySelectorAll('input[type=file][data-max]'), function (input) {
    input.addEventListener('change', function () {
      var f = input.files && input.files[0], max = +input.getAttribute('data-max'), img = input.getAttribute('data-preview') && document.getElementById(input.getAttribute('data-preview'));
      if (!f) { return; }
      if (!/^image\/(png|jpeg)$/.test(f.type)) { alert('Please choose a PNG or JPG picture.'); input.value = ''; return; }
      if (f.size > max) { alert('The picture is too big. The most is ' + (max / 1048576).toFixed(1).replace(/\.0$/, '') + ' MB.'); input.value = ''; return; }
      if (img && window.URL) { img.src = URL.createObjectURL(f); img.classList.remove('hidden'); }
    });
  });
  document.addEventListener('click', function (e) { var d = e.target; if (d.tagName === 'DIALOG') { d.close(); } });
})();
JS;
}

/* ===================================================================================== 9. RUN === */

if (!defined('TWS_LIBRARY') && (PHP_SAPI !== 'cli' || getenv('TWS_RUN') === '1')) {   // TWS_LIBRARY: only its functions (site-db.php)
    tws_main();
}
