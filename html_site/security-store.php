<?php
/*
 * Two-step sign-in for the website admin (admin.php): after the right password, a 6-digit code is emailed
 * to the admin and must be typed in too. Also: backup codes for the main admin (when the email cannot be
 * read), browsers the admin trusts for 30 days, the sign-in history, alerts by email, and the checks that
 * sign everyone out when a password changes or the owner clicks "Sign out everyone".
 *
 * Settings (contact-settings.php): tfa_owner ('1': the main admin needs a code), tfa_email (where the main
 * admin's codes go), tfa_staff ('1': system admins and teachers need a code, sent to their own email),
 * tfa_trust ('0': no "trust this browser"), tfa_alert ('off', 'own' or 'all'), tfa_backup (the backup
 * codes, hashed), tfa_backup_salt, sess_gen (raised by "Sign out everyone").
 * Locked out? In cPanel → File Manager, open contact-settings.php and change 'tfa_owner' => '1' to '0'.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/contact-storage.php';
require_once __DIR__ . '/site-db.php';

const SEC_CODE_SECONDS = 600;        // an emailed code works for 10 minutes
const SEC_CODE_TRIES = 5;            // wrong codes before the password is asked again
const SEC_PENDING_SECONDS = 900;     // the whole "check your email" step: 15 minutes
const SEC_RESEND_WAIT = 60;          // seconds between two emails
const SEC_SENDS_PER_SIGNIN = 4;      // emails for one sign-in
const SEC_SENDS_PER_HOUR = 10;       // emails per person per hour, from any computer
const SEC_WRONG_PER_HOUR = 20;       // wrong codes per person per hour, from any computer: then an hour's wait
const SEC_TRUST_DAYS = 30;
const SEC_MAX_SESSION = 43200;       // signed out 12 hours after signing in, even while busy
const SEC_BACKUP_COUNT = 10;
const SEC_LOG_DAYS = 365;

/* ------------------------------------------------------------------ who and what ---- */

/* The name used for a person in the history and the trusted browsers: 'owner' or 'staff:email'. */
function sec_who($staff) {
    return $staff ? 'staff:' . strtolower((string) $staff['email']) : 'owner';
}

function sec_who_label($who) {
    return $who === 'owner' ? 'Main admin' : substr((string) $who, 6);
}

function sec_on($settings, $key, $default = false) {
    return isset($settings[$key]) && (string) $settings[$key] !== '' ? (string) $settings[$key] === '1' : $default;
}

/* Whether this person must type an emailed code after the password. */
function sec_needs_code($settings, $staff) {
    return $staff ? sec_on($settings, 'tfa_staff') && sec_on($settings, 'tfa_owner') : sec_on($settings, 'tfa_owner');
}

function sec_trust_allowed($settings) {
    return sec_on($settings, 'tfa_trust', true);
}

function sec_alert_mode($settings) {
    $m = (string) ($settings['tfa_alert'] ?? '');
    return in_array($m, ['off', 'own', 'all'], true) ? $m : 'own';
}

/* Where the main admin's codes go: the address chosen on the Security page, else the first form-email address. */
function sec_owner_email($settings) {
    $mail = trim((string) ($settings['tfa_email'] ?? ''));
    if ($mail === '') {
        $mail = trim(explode(',', (string) ($settings['to'] ?? ''))[0]);
    }
    return filter_var($mail, FILTER_VALIDATE_EMAIL) ? $mail : '';
}

function sec_email_for($settings, $staff) {
    return $staff ? (string) $staff['email'] : sec_owner_email($settings);
}

/* r•••@example.com: enough to know which inbox to open, not enough to learn the address. */
function sec_mask_email($mail) {
    $at = strrpos((string) $mail, '@');
    if ($at === false) {
        return '';
    }
    $name = substr($mail, 0, $at);
    $domain = substr($mail, $at + 1);
    $first = function_exists('mb_substr') ? mb_substr($name, 0, 1) : substr($name, 0, 1);
    return $first . '•••@' . $domain;
}

/* "Chrome on Windows" from the browser's description. */
function sec_browser($agent) {
    $a = (string) $agent;
    $browser = preg_match('/Edg\//', $a) ? 'Edge' : (preg_match('/OPR\/|Opera/', $a) ? 'Opera' : (preg_match('/SamsungBrowser/', $a) ? 'Samsung Internet'
             : (preg_match('/Firefox\//', $a) ? 'Firefox' : (preg_match('/Chrome\/|CriOS/', $a) ? 'Chrome' : (preg_match('/Safari\//', $a) ? 'Safari' : 'A browser')))));
    $system = preg_match('/Android/', $a) ? 'Android' : (preg_match('/iPhone|iPad|iPod/', $a) ? 'iPhone / iPad' : (preg_match('/Windows/', $a) ? 'Windows'
            : (preg_match('/Mac OS X|Macintosh/', $a) ? 'Mac' : (preg_match('/CrOS/', $a) ? 'Chromebook' : (preg_match('/Linux/', $a) ? 'Linux' : '')))));
    return $browser . ($system !== '' ? ' on ' . $system : '');
}

function sec_ip() {
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}

function sec_agent() {
    return form_one_line($_SERVER['HTTP_USER_AGENT'] ?? '', 250);
}

/* A secret kept in the private folder, so the tags below cannot be worked back to a password. */
function sec_secret() {
    static $key = null;
    if ($key !== null) {
        return $key;
    }
    $dir = contact_storage_dir();
    $file = $dir ? $dir . '/security.key' : '';
    if ($file !== '' && is_file($file) && strlen($k = (string) @file_get_contents($file)) === 64) {
        return $key = $k;
    }
    $new = bin2hex(random_bytes(32));
    if ($file !== '' && ($fh = @fopen($file, 'x'))) {        // only the first request writes it
        fwrite($fh, $new);
        fclose($fh);
        @chmod($file, 0600);
        return $key = $new;
    }
    if ($file !== '' && is_file($file) && strlen($k = (string) @file_get_contents($file)) === 64) {
        return $key = $k;
    }
    return $key = hash('sha256', __DIR__ . '|' . php_uname('n'));
}

/*
 * A short tag of the person's password as it is now saved: when the password changes (by them, by the owner, or
 * in cPanel), the tag changes, and every session and trusted browser made with the old password stops working.
 */
function sec_pw_tag($settings, $staff) {
    $material = $staff ? 'staff|' . $staff['email'] . '|' . $staff['password']
                       : 'owner|' . ($settings['password_sha256'] ?? '') . '|' . ($settings['salt'] ?? '') . '|' . ($settings['password'] ?? '');
    return substr(hash_hmac('sha256', $material, sec_secret()), 0, 32);
}

/* ----------------------------------------------------------- counting per person ---- */

/*
 * Counts events of one kind for one person within the last hour, from any computer (the per-computer limits
 * are in contact-storage.php). True when $max is already reached. $record: count this one too.
 */
function sec_limited($key, $max, $record = true, $window = 3600) {
    $dir = contact_storage_dir();
    if (!$dir || !($fh = @fopen($dir . '/security-limits.json', 'c+'))) {
        return false;
    }
    flock($fh, LOCK_EX);
    $data = json_decode(stream_get_contents($fh), true);
    $data = is_array($data) ? $data : [];
    $now = time();
    foreach ($data as $k => $times) {
        $data[$k] = array_values(array_filter((array) $times, function ($t) use ($now) { return $t > $now - 86400; }));
        if (!$data[$k]) {
            unset($data[$k]);
        }
    }
    $id = hash('sha256', $key);
    $recent = array_filter($data[$id] ?? [], function ($t) use ($now, $window) { return $t > $now - $window; });
    $limited = count($recent) >= $max;
    if (!$limited && $record) {
        $data[$id][] = $now;
    }
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($data));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    @chmod($dir . '/security-limits.json', 0600);
    return $limited;
}

/* ------------------------------------------------------------------ emailed codes ---- */

function sec_new_code() {
    return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
}

function sec_code_hash($code, $key) {
    return hash_hmac('sha256', (string) $code, $key . '|' . sec_secret());
}

/* Only the digits of what was typed ("123 456" and "123-456" work too). */
function sec_clean_code($given) {
    return preg_replace('/\D/', '', (string) $given);
}

/*
 * Starts the "check your email" step after the right password: nothing is signed in yet. $staff: the teacher's
 * row, or null for the main admin. Returns '' or what went wrong (the email could not be sent).
 */
function sec_pending_start($settings, $staff) {
    session_regenerate_id(true);
    $_SESSION = ['csrf' => bin2hex(random_bytes(32))];
    $_SESSION['tfa'] = [
        'who' => sec_who($staff), 'staff' => $staff ? $staff['email'] : '', 'started' => time(), 'sent' => [],
        'key' => bin2hex(random_bytes(16)), 'hash' => '', 'expires' => 0, 'tries' => 0, 'pwtag' => sec_pw_tag($settings, $staff),
    ];
    return sec_pending_send($settings, $staff, true);
}

function sec_pending() {
    $p = $_SESSION['tfa'] ?? null;
    if (!is_array($p) || time() - (int) ($p['started'] ?? 0) > SEC_PENDING_SECONDS) {
        return null;
    }
    return $p;
}

function sec_pending_end() {
    unset($_SESSION['tfa']);
}

/* The staff member of the pending sign-in (null: the main admin), or false when they were removed or turned off. */
function sec_pending_staff($p) {
    if ((string) $p['staff'] === '') {
        return null;
    }
    try {
        $s = staff_get($p['staff']);
    } catch (DbUnavailable | PDOException $e) {
        return false;
    }
    return $s && $s['active'] ? $s : false;
}

/* Seconds until another email may be sent (0: now). */
function sec_resend_wait($p) {
    $last = $p['sent'] ? max($p['sent']) : 0;
    return max(0, $last + SEC_RESEND_WAIT - time());
}

/* Emails a new code for the pending sign-in. Returns '' or what is wrong. */
function sec_pending_send($settings, $staff, $first = false) {
    $p = &$_SESSION['tfa'];
    $to = sec_email_for($settings, $staff);
    if ($to === '') {
        return 'No email address is set for the codes. Ask the website owner, or see “Locked out?” below.';
    }
    if (!$first && sec_resend_wait($p) > 0) {
        return 'Please wait ' . sec_resend_wait($p) . ' seconds before asking for another email.';
    }
    if (count($p['sent']) >= SEC_SENDS_PER_SIGNIN) {
        return 'No more emails for this sign-in. Please use the newest code, or start again.';
    }
    if (sec_limited('send|' . $p['who'], SEC_SENDS_PER_HOUR)) {
        sec_log($p['who'], 'code_limit', false, 'Too many codes asked for in an hour');
        return 'Too many codes were asked for in the last hour. Please wait an hour and try again.';
    }
    $code = sec_new_code();
    $p['hash'] = sec_code_hash($code, $p['key']);
    $p['expires'] = time() + SEC_CODE_SECONDS;
    $p['tries'] = 0;
    $p['sent'][] = time();
    list($site) = form_site_host();
    $name = form_one_line($settings['site_name'] ?? '', 80) ?: 'Student Cart Online';
    $body = "Your sign-in code for the $name admin is:\n\n    $code\n\n" .
            "Type it on the sign-in page within 10 minutes. It works once.\n\n" .
            "Asked for: " . date('j M Y, H:i') . " from " . sec_browser(sec_agent()) . " (" . sec_ip() . ") on $site.\n\n" .
            "If you did not just sign in, someone knows your password: do not give this code to anyone, " .
            "and change your password in the admin (My password) as soon as you can.\n";
    $sent = form_mail($settings, $to, "$code is your $name admin sign-in code", $body);
    sec_log($p['who'], 'code_sent', $sent, $sent ? 'To ' . sec_mask_email($to) : 'The email could not be sent');
    return $sent ? '' : 'The email with the code could not be sent. Please try again in a minute; if it keeps failing, see “Locked out?” below.';
}

/*
 * Checks a typed code (or, for the main admin, a backup code). Returns [ok, message, used backup code].
 * After SEC_CODE_TRIES wrong codes the step ends: the password must be typed again.
 */
function sec_pending_check($settings, $given) {
    $p = &$_SESSION['tfa'];
    $who = $p['who'];
    if (sec_limited('wrong|' . $who, SEC_WRONG_PER_HOUR, false)) {
        return [false, 'Too many wrong codes in the last hour. Please wait an hour and sign in again.', false];
    }
    $p['tries']++;
    $digits = sec_clean_code($given);
    if (strlen($digits) === 6 && $p['hash'] !== '' && hash_equals($p['hash'], sec_code_hash($digits, $p['key']))) {
        if (time() > $p['expires']) {
            return [false, 'That code has expired. Click “Email me a new code”.', false];
        }
        return [true, '', false];
    }
    if ($who === 'owner' && preg_match('/[a-z]/i', (string) $given) && sec_backup_use($settings, $given)) {
        return [true, '', true];
    }
    sec_limited('wrong|' . $who, SEC_WRONG_PER_HOUR);
    sec_log($who, 'code_wrong', false, 'Wrong code (' . $p['tries'] . ' of ' . SEC_CODE_TRIES . ')');
    if ($p['tries'] >= SEC_CODE_TRIES) {
        sec_pending_end();
        return [false, 'Too many wrong codes. Please sign in again with your password.', false];
    }
    $left = SEC_CODE_TRIES - $p['tries'];
    return [false, 'That code is not right. ' . $left . ' ' . ($left === 1 ? 'try' : 'tries') . ' left.', false];
}

/* ------------------------------------------------------------------ backup codes ---- */

function sec_backup_clean($code) {
    return strtolower(preg_replace('/[^A-Za-z0-9]/', '', (string) $code));
}

function sec_backup_hash($settings, $code) {
    return hash('sha256', ($settings['tfa_backup_salt'] ?? '') . '|' . sec_backup_clean($code));
}

/* New backup codes: [settings to save, the codes to show once]. The old ones stop working. */
function sec_backup_new($settings) {
    $abc = 'abcdefghjkmnpqrstuvwxyz23456789';
    $codes = [];
    while (count($codes) < SEC_BACKUP_COUNT) {
        $c = '';
        for ($i = 0; $i < 8; $i++) {
            $c .= $abc[random_int(0, strlen($abc) - 1)];
        }
        $codes[substr($c, 0, 4) . '-' . substr($c, 4)] = true;
    }
    $codes = array_keys($codes);
    $settings['tfa_backup_salt'] = bin2hex(random_bytes(16));
    $settings['tfa_backup'] = implode(',', array_map(function ($c) use ($settings) { return sec_backup_hash($settings, $c); }, $codes));
    return [$settings, $codes];
}

function sec_backup_left($settings) {
    return count(array_filter(explode(',', (string) ($settings['tfa_backup'] ?? '')), function ($h) { return strlen($h) === 64; }));
}

/* Uses up one backup code: true when it was one (it never works again). */
function sec_backup_use($settings, $given) {
    if (strlen(sec_backup_clean($given)) !== 8) {
        return false;
    }
    $dir = contact_storage_dir();
    $fh = $dir ? @fopen($dir . '/security.lock', 'c') : false;
    if ($fh) {
        flock($fh, LOCK_EX);                 // two tabs cannot use the same code at once
    }
    $current = contact_settings_fresh();
    $hash = sec_backup_hash($current, $given);
    $list = array_filter(explode(',', (string) ($current['tfa_backup'] ?? '')), function ($h) { return strlen($h) === 64; });
    $found = false;
    foreach ($list as $i => $h) {
        if (hash_equals($h, $hash)) {
            unset($list[$i]);
            $found = true;
        }
    }
    if ($found) {
        $current['tfa_backup'] = implode(',', $list);
        if ($current['tfa_backup'] === '') {
            $current['tfa_backup'] = '-';     // none left (an empty value would not be saved)
        }
        $found = tools_save_settings($current);
    }
    if ($fh) {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
    if ($found) {
        sec_log('owner', 'backup_used', true, sec_backup_left(contact_settings_fresh()) . ' backup codes left');
    }
    return $found;
}

/* contact-settings.php as it is on disk now (not an older copy kept by PHP). */
function contact_settings_fresh() {
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate(__DIR__ . '/contact-settings.php', true);
    }
    clearstatcache(true, __DIR__ . '/contact-settings.php');
    return contact_settings();
}

/* -------------------------------------------------------------- trusted browsers ---- */

function sec_trust_cookie($who) {
    return 'sco_trust_' . substr(hash('sha256', $who), 0, 12);
}

function sec_cookie_set($name, $value, $expires) {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    setcookie($name, $value, ['expires' => $expires, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
}

/* Remembers this browser for 30 days: the next sign-ins here need only the password. */
function sec_trust_add($settings, $staff) {
    $who = sec_who($staff);
    $token = bin2hex(random_bytes(32));
    $id = store_seq_id();
    try {
        db_insert('site_trusted', [
            'id' => $id, 'token_hash' => hash('sha256', $token), 'who' => $who, 'pw_tag' => sec_pw_tag($settings, $staff),
            'created_at' => db_now(), 'expires_at' => db_now(time() + SEC_TRUST_DAYS * 86400), 'last_used' => db_now(),
            'ip' => sec_ip(), 'agent' => sec_agent(),
        ]);
    } catch (DbUnavailable | PDOException $e) {
        return false;
    }
    sec_cookie_set(sec_trust_cookie($who), $id . '.' . $token, time() + SEC_TRUST_DAYS * 86400);
    return true;
}

/* True when this browser was trusted by this person, with their current password, less than 30 days ago. */
function sec_trust_ok($settings, $staff) {
    if (!sec_trust_allowed($settings)) {
        return false;
    }
    $who = sec_who($staff);
    $cookie = (string) ($_COOKIE[sec_trust_cookie($who)] ?? '');
    if (!preg_match('/^([0-9a-f]{20})\.([0-9a-f]{64})$/', $cookie, $m)) {
        return false;
    }
    try {
        $row = db_one('SELECT * FROM site_trusted WHERE id = ?', [$m[1]]);
        $ok = $row && hash_equals((string) $row['token_hash'], hash('sha256', $m[2])) && $row['who'] === $who
              && hash_equals((string) $row['pw_tag'], sec_pw_tag($settings, $staff)) && strtotime($row['expires_at']) > time();
        if ($ok) {
            db_update('site_trusted', ['last_used' => db_now(), 'ip' => sec_ip(), 'agent' => sec_agent()], ['id' => $row['id']]);
        }
    } catch (DbUnavailable | PDOException $e) {
        return false;
    }
    if (!$ok) {
        sec_cookie_set(sec_trust_cookie($who), '', time() - 3600);
    }
    return $ok;
}

/* The trusted browsers of one person (null: everyone's), newest first. Expired ones are removed. */
function sec_trusted_list($who = null) {
    try {
        db_run('DELETE FROM site_trusted WHERE expires_at < ?', [db_now()]);
        return $who === null ? db_all('SELECT * FROM site_trusted ORDER BY id DESC')
                             : db_all('SELECT * FROM site_trusted WHERE who = ? ORDER BY id DESC', [$who]);
    } catch (DbUnavailable | PDOException $e) {
        return [];
    }
}

/* Forgets one trusted browser ($who: only when it is theirs), or all of them ($id null). */
function sec_trust_forget($id, $who = null) {
    try {
        if ($id === null) {
            return $who === null ? db_run('DELETE FROM site_trusted')->rowCount()
                                 : db_run('DELETE FROM site_trusted WHERE who = ?', [$who])->rowCount();
        }
        return $who === null ? db_run('DELETE FROM site_trusted WHERE id = ?', [(string) $id])->rowCount()
                             : db_run('DELETE FROM site_trusted WHERE id = ? AND who = ?', [(string) $id, $who])->rowCount();
    } catch (DbUnavailable | PDOException $e) {
        return 0;
    }
}

/* Whether a trusted-browser row is the browser this page is open in. */
function sec_trust_is_this($row) {
    $cookie = (string) ($_COOKIE[sec_trust_cookie($row['who'])] ?? '');
    return strpos($cookie, $row['id'] . '.') === 0;
}

/* --------------------------------------------------------------- sign-in history ---- */

const SEC_EVENTS = [
    'signed_in' => 'Signed in', 'password_wrong' => 'Wrong password', 'code_sent' => 'Code emailed', 'code_wrong' => 'Wrong code',
    'code_limit' => 'Too many codes', 'backup_used' => 'Backup code used', 'trusted' => 'Signed in (trusted browser)',
    'tfa_on' => 'Two-step sign-in turned on', 'tfa_off' => 'Two-step sign-in turned off', 'tfa_change' => 'Security settings changed',
    'backup_new' => 'New backup codes', 'signout_all' => 'Everyone signed out', 'forget' => 'Trusted browser forgotten',
    'signed_out' => 'Signed out', 'password_changed' => 'Password changed', 'session_end' => 'Session ended',
    'vault_open' => 'Exam Vault opened', 'vault_wrong' => 'Wrong vault password', 'vault_set' => 'Vault password chosen',
    'vault_reset' => 'A vault password cleared', 'exam_denied' => 'Refused: another’s exam', 'exam_owner' => 'Exam given to a teacher',
    'share_ask' => 'Asked to open an exam', 'share_open' => 'Exam opened to a teacher', 'share_refuse' => 'Exam sharing refused or taken away',
    'share_code' => 'Share code typed', 'share_lock' => 'Exam locked or unlocked',
    'payout_ask' => 'Payout asked for', 'payout_ok' => 'Payout approved', 'payout_paid' => 'Payout paid', 'payout_no' => 'Payout refused or cancelled',
    'earn_settings' => 'Teacher share changed',
];

/* Notes one event in the history (never stops the sign-in when the database cannot be used). */
function sec_log($who, $event, $ok, $detail = '') {
    try {
        db_insert('site_signins', [
            'id' => store_seq_id(), 'created_at' => db_now(), 'who' => substr((string) $who, 0, 191), 'event' => substr($event, 0, 20),
            'ok' => $ok ? 1 : 0, 'ip' => sec_ip(), 'agent' => substr(sec_agent(), 0, 250), 'detail' => form_one_line($detail, 250),
        ]);
        if (random_int(1, 50) === 1) {
            db_run('DELETE FROM site_signins WHERE created_at < ?', [db_now(time() - SEC_LOG_DAYS * 86400)]);
        }
    } catch (DbUnavailable | PDOException $e) {
        // the history is a help, not a lock
    }
}

function sec_history($limit = 100, $who = null) {
    try {
        return $who === null ? db_all('SELECT * FROM site_signins ORDER BY id DESC LIMIT ' . (int) $limit)
                             : db_all('SELECT * FROM site_signins WHERE who = ? ORDER BY id DESC LIMIT ' . (int) $limit, [$who]);
    } catch (DbUnavailable | PDOException $e) {
        return [];
    }
}

/* -------------------------------------------------------------- signed-in sessions ---- */

/* Marks the session as signed in (after the password, and the code when one is needed). */
function sec_sign_in($settings, $staff, $how) {
    session_regenerate_id(true);
    $flash = $_SESSION['flash'] ?? '';
    $_SESSION = [];
    $_SESSION['admin'] = true;
    $_SESSION['staff'] = $staff ? $staff['email'] : '';
    $_SESSION['seen'] = $_SESSION['since'] = time();
    $_SESSION['gen'] = (string) ($settings['sess_gen'] ?? '0');
    $_SESSION['pwtag'] = sec_pw_tag($settings, $staff);
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    if ($flash !== '') {
        $_SESSION['flash'] = $flash;
    }
    $who = sec_who($staff);
    sec_log($who, $how === 'trusted' ? 'trusted' : 'signed_in', true,
            ['password' => 'Password', 'code' => 'Password and emailed code', 'backup' => 'Password and a backup code',
             'trusted' => 'Password, in a trusted browser', 'link' => 'Password chosen with the emailed link'][$how] ?? $how);
    sec_alert($settings, $staff, $how);
}

/* "Someone signed in" emails (Security → Sign-in alerts). */
function sec_alert($settings, $staff, $how) {
    $mode = sec_alert_mode($settings);
    if ($mode === 'off' || !sec_on($settings, 'tfa_owner')) {
        return;
    }
    list($site) = form_site_host();
    $name = form_one_line($settings['site_name'] ?? '', 80) ?: 'Student Cart Online';
    $who = $staff ? $staff['name'] . ' (' . $staff['email'] . ')' : 'The main admin';
    $body = "$who signed in to the $name admin.\n\n" .
            "When: " . date('j M Y, H:i') . "\nBrowser: " . sec_browser(sec_agent()) . "\nInternet address: " . sec_ip() . "\nWebsite: $site\n\n" .
            "Not you? Change the password at once (admin → My password). The main admin can also sign everyone out " .
            "(admin → Settings → Security).\n";
    $to = [sec_email_for($settings, $staff)];
    if ($staff && $mode === 'all') {
        $to[] = sec_owner_email($settings);
    }
    foreach (array_unique(array_filter($to)) as $mail) {
        form_mail($settings, $mail, "New sign-in to the $name admin", $body);
    }
}

/*
 * Checks a signed-in session on every page: '' when it may go on, else why it ended (12 hours since signing in,
 * "Sign out everyone", or the password was changed since).
 */
function sec_session_problem($settings, $staff) {
    if (empty($_SESSION['admin'])) {
        return '';
    }
    if (time() - (int) ($_SESSION['since'] ?? 0) > SEC_MAX_SESSION) {
        return 'For safety you are signed out 12 hours after signing in. Please sign in again.';
    }
    if ((string) ($_SESSION['gen'] ?? '') !== (string) ($settings['sess_gen'] ?? '0')) {
        return 'Everyone was signed out by the main admin. Please sign in again.';
    }
    if (!hash_equals((string) ($_SESSION['pwtag'] ?? ''), sec_pw_tag($settings, $staff))) {
        return 'The password was changed, so this sign-in ended. Please sign in with the new password.';
    }
    return '';
}

/* After the signed-in person changed their own password: this session goes on, all others end. */
function sec_password_changed($settings, $staff) {
    $_SESSION['pwtag'] = sec_pw_tag($settings, $staff);
    sec_log(sec_who($staff), 'password_changed', true, 'Other sign-ins and trusted browsers ended');
}

/* "Sign out everyone": a new number in the settings ends every session, and every trusted browser is forgotten. */
function sec_signout_all($settings) {
    $settings['sess_gen'] = (string) ((int) ($settings['sess_gen'] ?? 0) + 1);
    if (!tools_save_settings($settings)) {
        return false;
    }
    sec_trust_forget(null);
    $_SESSION['gen'] = $settings['sess_gen'];
    sec_log('owner', 'signout_all', true, 'Every other sign-in ended; trusted browsers forgotten');
    return true;
}

/* ------------------------------------------------------- turning it on (main admin) ---- */

/* Emails a code to $mail to prove that it arrives, before two-step sign-in is turned on. */
function sec_setup_send($settings, $mail) {
    $last = (int) ($_SESSION['tfa_setup']['sent'] ?? 0);
    if (time() - $last < SEC_RESEND_WAIT && ($_SESSION['tfa_setup']['email'] ?? '') === $mail) {
        return 'Please wait a minute before asking for another email.';
    }
    if (sec_limited('send|owner', SEC_SENDS_PER_HOUR)) {
        return 'Too many codes were asked for in the last hour. Please wait an hour and try again.';
    }
    $code = sec_new_code();
    $key = bin2hex(random_bytes(16));
    $name = form_one_line($settings['site_name'] ?? '', 80) ?: 'Student Cart Online';
    $sent = form_mail($settings, $mail, "$code is your code to turn on two-step sign-in",
        "To turn on two-step sign-in for the $name admin, type this code on the Security page:\n\n    $code\n\n" .
        "It works for 10 minutes. From then on, signing in to the admin needs the password and a code sent to this address.\n\n" .
        "If you did not ask for this, someone else is signed in to your admin: sign everyone out and change the password.\n");
    if (!$sent) {
        return 'The email could not be sent. Check the email settings (Send a test email), then try again.';
    }
    $_SESSION['tfa_setup'] = ['email' => $mail, 'key' => $key, 'hash' => sec_code_hash($code, $key),
                              'expires' => time() + SEC_CODE_SECONDS, 'tries' => 0, 'sent' => time()];
    return '';
}

/* True when the code for turning it on is right; the step ends after 5 wrong codes. */
function sec_setup_check($given) {
    $s = &$_SESSION['tfa_setup'];
    if (!is_array($s) || time() > $s['expires']) {
        unset($_SESSION['tfa_setup']);
        return [false, 'That code has expired. Please ask for a new one.'];
    }
    $s['tries']++;
    if (hash_equals($s['hash'], sec_code_hash(sec_clean_code($given), $s['key']))) {
        return [true, $s['email']];
    }
    if ($s['tries'] >= SEC_CODE_TRIES) {
        unset($_SESSION['tfa_setup']);
        return [false, 'Too many wrong codes. Please ask for a new one.'];
    }
    return [false, 'That code is not right. Please check the newest email.'];
}
