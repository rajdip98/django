<?php
/*
 * One sign-in for the website and the Teacher Enterprise Module (the folder teacher_enterprise_module/).
 * The module's settings (teacher_enterprise_module/config/website-config.php) name these functions:
 *   - sco_tm_open_session(): opens the website's own session before the module reads it: the admin's
 *     (sco_admin) when someone is signed in to the website admin, otherwise the student's (sco_student);
 *   - sco_tm_current_user(): who that is, for the module. The website's checks apply as on admin.php:
 *     2 hours without a click, 12 hours after signing in, "Sign out everyone", a changed password, a
 *     teacher turned off by the owner. The website owner and System admins are the module's admins;
 *     teachers who may make exams are its teachers (each waits once for the admin's approval there);
 *     students are its students. Office staff get nothing there.
 *   - sco_tm_database_config(): the website's own database, MySQL, PostgreSQL or the database file
 *     (the module adds only tm_ tables, made by themselves the first time);
 *   - sco_tm_copy_tables(): moves those tables' rows along when the website moves to a new database;
 *   - sco_tm_app_key(): the module's secret key, made once and kept in the private folder
 *     (contact-messages/teacher-module-key.php): never in a zip, kept when a new zip is uploaded.
 * Not a page of its own.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

const SCO_TM_KEY_FILE = 'teacher-module-key.php';
const SCO_TM_SETTINGS_FILE = 'teacher-module-settings.php';   // payment keys typed in Teacher Enterprise → Set up
const SCO_TM_SETTING_KEYS = ['upi_vpa', 'upi_name', 'rzp_key_id', 'rzp_key_secret', 'rzp_webhook_secret', 'pp_merchant_id', 'pp_salt_key',
                             'pp_salt_index', 'payout_provider', 'rzpx_key_id', 'rzpx_key_secret', 'rzpx_account', 'rzpx_webhook_secret', 'mail'];

/* Loads the website's settings, database and accounts code without disturbing the module's request: the website's
   start-up file blanks list fields of forms ($_POST['x'][]), which the module's own forms use, and sets an error page. */
function sco_tm_site_load() {
    static $loaded = false;
    if ($loaded) {
        return;
    }
    $loaded = true;
    $get = $_GET;
    $post = $_POST;
    $request = $_REQUEST;
    $fresh = !function_exists('db_config');
    require_once __DIR__ . '/contact-storage.php';
    require_once __DIR__ . '/school-store.php';      // staff_get (and exam-store.php: student_get)
    require_once __DIR__ . '/security-store.php';    // sec_session_problem
    require_once __DIR__ . '/vault-store.php';       // the Exam Vault password (vault_on, vault_is_open)
    if ($fresh) {
        restore_exception_handler();                 // site-db.php's error page is for the website's own pages
    }
    $_GET = $get;
    $_POST = $post;
    $_REQUEST = $request;
}

function sco_tm_https() {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'
        || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
}

/* The session cookie, when it looks like one PHP made (as site_session_cookie_check). */
function sco_tm_cookie($name) {
    $value = $_COOKIE[$name] ?? null;
    return is_string($value) && preg_match('/^[A-Za-z0-9,-]{16,128}$/', $value) ? $value : null;
}

/* The website admin's sign-in in $_SESSION, checked as admin.php checks it: [ok, teacher account or null]. */
function sco_tm_admin_check() {
    if (empty($_SESSION['admin']) || time() - (int) ($_SESSION['seen'] ?? 0) > (defined('ADMIN_IDLE_SECONDS') ? ADMIN_IDLE_SECONDS : 7200)) {
        return [false, null];
    }
    try {
        $staff = null;
        if (!empty($_SESSION['staff'])) {
            $staff = staff_get((string) $_SESSION['staff']);
            if (!$staff || !$staff['active']) {
                return [false, null];                // removed or turned off since
            }
        }
        if (sec_session_problem(contact_settings(), $staff) !== '') {
            return [false, null];
        }
        return [true, $staff];
    } catch (Throwable $e) {
        return [false, null];                        // the website's database cannot be read just now
    }
}

/* The student's sign-in in $_SESSION: the account, or null. */
function sco_tm_student_check() {
    if (empty($_SESSION['student']) || time() - (int) ($_SESSION['seen'] ?? 0) > 4 * 3600) {   // STUDENT_IDLE_SECONDS
        return null;
    }
    try {
        return student_get((string) $_SESSION['student']);
    } catch (Throwable $e) {
        return null;
    }
}

/* Opens the website's session that holds a sign-in: the admin's first, then the student's. Each is only looked at
   (read and closed at once) until the right one is known; then that one is opened for the module. */
function sco_tm_open_session() {
    if (session_status() === PHP_SESSION_ACTIVE || PHP_SAPI === 'cli') {
        return;
    }
    sco_tm_site_load();
    $params = ['lifetime' => 0, 'path' => '/', 'secure' => sco_tm_https(), 'httponly' => true, 'samesite' => 'Lax'];
    $peek = function ($name) use ($params) {
        $id = sco_tm_cookie($name);
        if ($id === null) {
            return false;
        }
        session_name($name);
        session_id($id);
        session_set_cookie_params($params);
        session_start(['read_and_close' => true]);
        return $name === 'sco_admin' ? sco_tm_admin_check()[0] : sco_tm_student_check() !== null;
    };
    $name = $peek('sco_admin') ? 'sco_admin' : ($peek('sco_student') ? 'sco_student' : null);
    $_SESSION = [];
    session_name($name ?? 'sco_student');
    session_id(sco_tm_cookie($name ?? 'sco_student') ?? session_create_id());
    session_set_cookie_params($params);
    session_start();
    if ($name === 'sco_admin') {
        $_SESSION['seen'] = time();                  // work in the module counts as activity in the admin panel
    }
}

/* Who is signed in, for the module (see its docs/INTEGRATION.md, the "callback" adapter); null: nobody. */
function sco_tm_current_user() {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return null;
    }
    sco_tm_site_load();
    if (session_name() === 'sco_admin') {
        list($ok, $staff) = sco_tm_admin_check();
        if (!$ok) {
            return null;
        }
        if (!$staff) {
            sco_tm_vault_gate(null);
            return ['role' => 'admin', 'external_id' => 'owner', 'email' => '', 'name' => 'Website admin'];
        }
        $email = strtolower((string) $staff['email']);
        if ($staff['role'] === 'admin') {
            sco_tm_vault_gate($staff);
            return ['role' => 'admin', 'external_id' => 'staff:' . $email, 'email' => $email, 'name' => (string) $staff['name']];
        }
        if (in_array('exams', (array) $staff['permissions'], true)) {
            sco_tm_vault_gate($staff);
            return ['role' => 'teacher', 'external_id' => 'staff:' . $email, 'email' => $email, 'name' => (string) $staff['name']];
        }
        return null;                                 // office staff: no part of the module
    }
    if (session_name() === 'sco_student' && ($student = sco_tm_student_check())) {
        $name = trim($student['first_name'] . ' ' . $student['last_name']);
        $key = $student['id_code'] !== '' ? 'id:' . $student['id_code'] : $student['email'];   // the ID number stays when the email changes
        return ['role' => 'student', 'external_id' => 'student:' . $key, 'email' => $student['email'],
                'name' => $name !== '' ? $name : 'Student', 'registered' => true];
    }
    return null;
}

/* The Exam Vault: with the vault password in use (admin → Exam Vault), the module's exams, questions and money open
   only while the person's vault is open, as exams, results and earnings do on admin.php. A locked vault sends a page
   to the vault page (type the vault password there) and answers a call of the module's API with 423. */
function sco_tm_vault_gate($staff) {
    $settings = contact_settings();
    if (vault_is_open($settings, $staff)) {
        if (vault_on($settings)) {
            vault_touch();                           // 30 more minutes, as each exam page on admin.php
        }
        return;
    }
    $chosen = vault_hash_of($settings, $staff) !== '';
    $text = $chosen ? 'The Exam Vault is locked. Type your vault password to open Teacher Enterprise (your exams, questions and money).'
                    : 'Exam Vault: please choose your vault password first. Teacher Enterprise, your exams, results and reports open only with it.';
    $api = strpos((string) ($_SERVER['SCRIPT_NAME'] ?? ''), '/api/') !== false
        || stripos((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json') !== false;
    if ($api) {
        http_response_code(423);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode(['ok' => false, 'error' => $text, 'field' => null]);
        exit;
    }
    $_SESSION['flash'] = $text;
    header('Cache-Control: no-store');
    header('Location: /admin.php?view=vault', true, 303);
    exit;
}

/* The website's database for the module, whichever it is (the module adds only tm_ tables):
   MySQL / MariaDB or PostgreSQL get a connection of the module's own (it sets UTC times on it);
   the database file (SQLite) is shared: the module uses the website's own connection to it. */
function sco_tm_database_config() {
    sco_tm_site_load();
    $cfg = db_config();
    if ($cfg['driver'] === 'sqlite') {
        if (empty($cfg['file'])) {
            return ['error' => 'The website has no private folder (contact-messages) for its database file yet.'];
        }
        return ['pdo' => function () { return db(); }];
    }
    if ($cfg['driver'] === 'pgsql') {
        return ['driver' => 'pgsql', 'host' => $cfg['host'], 'port' => (int) ($cfg['port'] ?: 5432), 'name' => $cfg['name'],
                'user' => $cfg['user'], 'password' => $cfg['password']];
    }
    return ['host' => $cfg['host'], 'port' => (int) ($cfg['port'] ?: 3306), 'socket' => '', 'name' => $cfg['name'],
            'user' => $cfg['user'], 'password' => $cfg['password'], 'charset' => 'utf8mb4'];
}

/* When the website moves to a new database (Settings → Database), Teacher Enterprise's rows move with it:
   its tables are made in the new database and every row is copied, ids kept. Nothing happens when the
   old database has no tm_ tables or the new one has rows in them already. Returns the rows copied. */
function sco_tm_copy_tables(PDO $from, PDO $to) {
    $installer = __DIR__ . '/teacher_enterprise_module/includes/installer.php';
    if (!is_file($installer)) {
        return 0;
    }
    require_once $installer;
    try {
        $tables = sco_tm_table_order($from);
    } catch (Throwable $e) {
        return 0;
    }
    if (!$tables) {
        return 0;
    }
    $rows = 0;
    foreach ($tables as $table) {
        $rows += (int) $from->query("SELECT COUNT(*) FROM $table")->fetchColumn();
    }
    if ($rows === 0) {
        return 0;
    }
    tm_install_schema($to, __DIR__ . '/teacher_enterprise_module');
    $seed = " WHERE created_by <> 'system:install'";   // the default commission row the tables are made with
    foreach ($tables as $table) {
        if ((int) $to->query("SELECT COUNT(*) FROM $table" . ($table === 'tm_commission_settings' ? $seed : ''))->fetchColumn() > 0) {
            return 0;                                // the new database has Teacher Enterprise data of its own
        }
    }
    $to->exec("DELETE FROM tm_commission_settings WHERE created_by = 'system:install'");   // the old database's own comes instead
    return db_copy_rows($from, $to, $tables);   // site-db.php
}

/* The module's tables in the order they were made (a table comes after the tables it points to). */
function sco_tm_table_order(PDO $pdo) {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $order = [];
    foreach (tm_schema_statements('mysql', __DIR__ . '/teacher_enterprise_module') as $stmt) {
        if (preg_match('/^CREATE TABLE IF NOT EXISTS (tm_\w+)/', $stmt, $m)) {
            $order[] = $m[1];
        }
    }
    if ($driver === 'sqlite') {
        $have = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE 'tm\\_%' ESCAPE '\\'")->fetchAll(PDO::FETCH_COLUMN);
    } elseif ($driver === 'pgsql') {
        $have = $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_name LIKE 'tm\\_%'")->fetchAll(PDO::FETCH_COLUMN);
    } else {
        $have = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'tm\\_%'")->fetchAll(PDO::FETCH_COLUMN);
    }
    return array_values(array_intersect($order, $have));
}

/* The module's secret key: read from the private folder, or made there the first time. '' when there is no private folder. */
function sco_tm_app_key() {
    static $key = null;
    if ($key !== null) {
        return $key;
    }
    sco_tm_site_load();
    $dir = contact_storage_dir();
    if (!$dir) {
        return $key = '';
    }
    $file = $dir . '/' . SCO_TM_KEY_FILE;
    if (!is_file($file)) {
        $made = bin2hex(random_bytes(32));
        $fh = @fopen($file, 'x');                    // only one request makes it, even when two arrive at once
        if ($fh) {
            fwrite($fh, "<?php\n// The Teacher Enterprise Module's secret key (it encrypts bank details and seals the audit log).\n" .
                        "// Keep this file and include it in your backups: without it saved bank details cannot be read.\nreturn '" . $made . "';\n");
            fclose($fh);
            @chmod($file, 0600);
        } else {
            usleep(200000);                          // another request is writing it
        }
    }
    $read = is_file($file) ? include $file : '';
    return $key = is_string($read) && strlen($read) >= 32 ? $read : '';
}

/* The module's settings typed in the website admin (Teacher Enterprise → Set up), kept in the private folder. */
function sco_tm_saved_settings() {
    sco_tm_site_load();
    $dir = contact_storage_dir();
    $saved = $dir && is_file($dir . '/' . SCO_TM_SETTINGS_FILE) ? include $dir . '/' . SCO_TM_SETTINGS_FILE : [];
    return is_array($saved) ? array_intersect_key($saved, array_flip(SCO_TM_SETTING_KEYS)) : [];
}

function sco_tm_save_settings(array $values) {
    sco_tm_site_load();
    $dir = contact_storage_dir();
    if (!$dir) {
        return false;
    }
    $values = array_map('strval', array_intersect_key($values, array_flip(SCO_TM_SETTING_KEYS)));
    $file = $dir . '/' . SCO_TM_SETTINGS_FILE;
    $ok = @file_put_contents($file, "<?php\n// Teacher Enterprise Module: payment and payout keys (private; written by the website admin).\nreturn " .
                                    var_export($values, true) . ";\n", LOCK_EX) !== false;
    @chmod($file, 0600);
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate($file, true);
    }
    return $ok;
}

/* The website's own settings the module borrows: its UPI ID and name (Shop → Payment settings) and its email addresses. */
function sco_tm_site_settings() {
    sco_tm_site_load();
    $s = contact_settings();
    return ['upi_id' => trim((string) ($s['upi_id'] ?? '')), 'upi_name' => trim((string) ($s['upi_name'] ?? '')),
            'to' => trim((string) ($s['to'] ?? '')), 'from' => trim((string) ($s['from'] ?? ''))];
}
