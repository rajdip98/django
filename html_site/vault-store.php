<?php
/*
 * Exam Vault (used by admin.php and admin-vault.php).
 *
 * 1. Every exam belongs to the person who made it (site_exams.owner: a teacher's email, or '' for the main
 *    admin). A teacher opens only their own exams, their results and their reports; the main admin and
 *    System admins open every exam, and the main admin can hand an exam to a teacher (exam-store.php:
 *    exam_viewer, exam_visible…).
 * 2. Each person has their own vault password, apart from the sign-in password: the exam, result and report
 *    pages stay locked until it is typed, and lock again after 30 minutes without using them, or at sign-out.
 *    Teachers' vault passwords are in site_staff.vault_hash; the main admin's is "vault_hash" in
 *    contact-settings.php (deleting that line in cPanel lets the main admin choose a new one).
 *    "Forgot" emails a 6-digit code; the main admin or a System admin can also clear a teacher's.
 *    The add-on "Exam Vault password" (Add-ons) turns the password off; the owners of exams always count.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/security-store.php';
require_once __DIR__ . '/share-store.php';      // exam_can_read(): exams shared with a teacher

const VAULT_IDLE_SECONDS = 1800;    // locks again after 30 minutes without opening an exam, result or report page
const VAULT_MIN_LENGTH = 6;
const VAULT_MAX_WRONG = 5;          // wrong vault passwords in an hour, per person: then wait (or use "Forgot")
const VAULT_CODE_SECONDS = 600;     // an emailed code works for 10 minutes
const VAULT_CODE_TRIES = 5;
const VAULT_CODES_PER_HOUR = 4;
const VAULT_RESEND_SECONDS = 60;

/* Whether the vault password is in use (the add-on, on by itself). */
function vault_on($settings) {
    return site_addon('vault', $settings);
}

/* The saved vault password (hashed) of the person signed in: '' when they have not chosen one yet. */
function vault_hash_of($settings, $staff) {
    if (!$staff) {
        return (string) ($settings['vault_hash'] ?? '');
    }
    try {
        return (string) db_value('SELECT vault_hash FROM site_staff WHERE email = ?', [strtolower((string) $staff['email'])]);
    } catch (DbUnavailable | PDOException $e) {
        return '';
    }
}

/* Saves a new vault password (or clears it: $password null). True when it was saved. */
function vault_save_hash(&$settings, $staff, $password) {
    $hash = $password === null ? '' : password_hash($password, PASSWORD_DEFAULT);
    if ($staff) {
        try {
            return db_update('site_staff', ['vault_hash' => $hash], ['email' => strtolower((string) $staff['email'])]) > 0
                || vault_hash_of($settings, $staff) === $hash;
        } catch (DbUnavailable | PDOException $e) {
            return false;
        }
    }
    $new = $settings;
    $new['vault_hash'] = $hash;
    if (!function_exists('tools_save_settings') || !tools_save_settings($new)) {
        return false;
    }
    $settings = $new;
    return true;
}

/* Clears a teacher's vault password (the main admin or a System admin): they choose a new one when they next open their exams. */
function vault_clear_staff($email) {
    try {
        return db_update('site_staff', ['vault_hash' => ''], ['email' => strtolower(trim((string) $email))]) > 0;
    } catch (DbUnavailable | PDOException $e) {
        return false;
    }
}

/* The emails of the teachers who have chosen a vault password. */
function vault_staff_with_password() {
    try {
        return array_flip(array_map('strtolower', array_column(db_all("SELECT email FROM site_staff WHERE vault_hash <> ''"), 'email')));
    } catch (DbUnavailable | PDOException $e) {
        return [];
    }
}

/* A tag of the saved password: when it changes (a new one, or cleared by the admin), an open vault locks. */
function vault_tag($hash) {
    return substr(hash_hmac('sha256', (string) $hash, 'vault|' . sec_secret()), 0, 32);
}

/* Whether the vault is open in this session for the person signed in. */
function vault_is_open($settings, $staff) {
    if (!vault_on($settings)) {
        return true;
    }
    $v = $_SESSION['vault'] ?? null;
    $hash = vault_hash_of($settings, $staff);
    return is_array($v) && $hash !== '' && ($v['who'] ?? '') === sec_who($staff) && hash_equals((string) ($v['tag'] ?? ''), vault_tag($hash))
        && (int) ($v['until'] ?? 0) > time();
}

/* Keeps an open vault open for another 30 minutes (each exam, result or report page). */
function vault_touch() {
    if (isset($_SESSION['vault']) && is_array($_SESSION['vault'])) {
        $_SESSION['vault']['until'] = time() + VAULT_IDLE_SECONDS;
    }
}

function vault_open_now($settings, $staff) {
    $_SESSION['vault'] = ['who' => sec_who($staff), 'tag' => vault_tag(vault_hash_of($settings, $staff)), 'until' => time() + VAULT_IDLE_SECONDS];
    unset($_SESSION['vault_code']);
}

function vault_lock() {
    unset($_SESSION['vault'], $_SESSION['vault_code']);
}

/* Whether $given is the person's sign-in password (the vault password must be another one). */
function vault_is_sign_in_password($settings, $staff, $given) {
    if ($staff) {
        return $given !== '' && password_verify($given, (string) ($staff['password'] ?? ''));
    }
    return contact_password_ok($settings, $given);
}

/* What is wrong with a new vault password ('' when it is fine). */
function vault_new_password_problem($settings, $staff, $new, $again) {
    if (strlen($new) < VAULT_MIN_LENGTH) {
        return 'The vault password needs at least ' . VAULT_MIN_LENGTH . ' characters.';
    }
    if (strlen($new) > 200) {
        return 'Please choose a shorter vault password (at most 200 characters).';
    }
    if (!hash_equals($new, $again)) {
        return 'The two vault passwords are not the same. Please type them again.';
    }
    if (vault_is_sign_in_password($settings, $staff, $new)) {
        return 'Please choose a vault password that is not your sign-in password: the vault is a second lock.';
    }
    return '';
}

/* Too many wrong vault passwords for this person in the last hour (from any computer). */
function vault_too_many($staff) {
    return sec_limited('vault|' . sec_who($staff), VAULT_MAX_WRONG, false);
}

/* Opens the vault with the password. Returns '' or what went wrong. */
function vault_unlock($settings, $staff, $given) {
    $hash = vault_hash_of($settings, $staff);
    if ($hash === '') {
        return 'Please choose your vault password first.';
    }
    if (vault_too_many($staff)) {
        return 'Too many wrong vault passwords. Please wait an hour, or use “Forgot my vault password”.';
    }
    if ($given === '' || !password_verify($given, $hash)) {
        sec_limited('vault|' . sec_who($staff), VAULT_MAX_WRONG);
        sec_log(sec_who($staff), 'vault_wrong', false, 'Wrong vault password');
        usleep(500000);   // slows down guessing
        return 'That is not your vault password. Please try again.';
    }
    if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
        vault_save_hash($settings, $staff, $given);
    }
    vault_open_now($settings, $staff);
    sec_log(sec_who($staff), 'vault_open', true);
    return '';
}

/* Where the "forgot" code goes: the teacher's email, or the main admin's (Security → email, else the form email). */
function vault_email_for($settings, $staff) {
    return sec_email_for($settings, $staff);
}

/* Emails a 6-digit code to choose a new vault password. Returns '' or what went wrong. */
function vault_code_send($settings, $staff) {
    $to = vault_email_for($settings, $staff);
    if ($to === '') {
        return 'There is no email address to send the code to. ' . ($staff ? 'Please ask the admin to clear your vault password.'
               : 'Set the address for form emails in Settings first, or delete the line “vault_hash” in contact-settings.php in cPanel.');
    }
    $old = $_SESSION['vault_code'] ?? null;
    if (is_array($old) && ($old['who'] ?? '') === sec_who($staff) && time() - (int) ($old['sent'] ?? 0) < VAULT_RESEND_SECONDS) {
        return 'A code was sent a moment ago. Please wait a minute before asking for another one.';
    }
    if (sec_limited('vault_code|' . sec_who($staff), VAULT_CODES_PER_HOUR)) {
        return 'Too many codes were sent in the last hour. Please wait a while and try again.';
    }
    $code = sec_new_code();
    $salt = bin2hex(random_bytes(8));
    $_SESSION['vault_code'] = ['who' => sec_who($staff), 'hash' => sec_code_hash($code, 'vault|' . $salt), 'salt' => $salt,
                               'until' => time() + VAULT_CODE_SECONDS, 'tries' => 0, 'sent' => time()];
    list($site) = form_site_host();
    $sent = form_mail($settings, $to, 'Your Exam Vault code: ' . $code,
        "Your code to choose a new Exam Vault password on $site is:\n\n    $code\n\n" .
        "It works for 10 minutes. Type it on the Exam Vault page of the admin.\n\n" .
        "If you did not ask for it, someone who knows your sign-in password may be trying to open your exams: " .
        "change your sign-in password (My password) and tell the website owner.\n");
    if (!$sent) {
        unset($_SESSION['vault_code']);
        return 'The email could not be sent. Please try again later' . ($staff ? ', or ask the admin to clear your vault password.' : '.');
    }
    sec_log(sec_who($staff), 'code_sent', true, 'Exam Vault code to ' . sec_mask_email($to));
    return '';
}

/* Whether a "forgot" code is waiting to be typed in this session. */
function vault_code_waiting($staff) {
    $c = $_SESSION['vault_code'] ?? null;
    return is_array($c) && ($c['who'] ?? '') === sec_who($staff) && (int) ($c['until'] ?? 0) > time() && (int) ($c['tries'] ?? 0) < VAULT_CODE_TRIES;
}

/* Checks the emailed code and saves the new vault password. Returns '' or what went wrong. */
function vault_code_reset(&$settings, $staff, $given, $new, $again) {
    $c = $_SESSION['vault_code'] ?? null;
    if (!is_array($c) || ($c['who'] ?? '') !== sec_who($staff) || (int) ($c['until'] ?? 0) <= time()) {
        unset($_SESSION['vault_code']);
        return 'The code is no longer valid. Please ask for a new one.';
    }
    if ((int) ($c['tries'] ?? 0) >= VAULT_CODE_TRIES) {
        unset($_SESSION['vault_code']);
        return 'Too many wrong codes. Please ask for a new one.';
    }
    $_SESSION['vault_code']['tries'] = (int) ($c['tries'] ?? 0) + 1;
    $code = sec_clean_code($given);
    if (strlen($code) !== 6 || !hash_equals((string) $c['hash'], sec_code_hash($code, 'vault|' . $c['salt']))) {
        sec_log(sec_who($staff), 'code_wrong', false, 'Exam Vault code');
        return 'That code is not right. Please check the email and try again.';
    }
    $problem = vault_new_password_problem($settings, $staff, $new, $again);
    if ($problem !== '') {
        $_SESSION['vault_code']['tries']--;      // the code was right: only the new password needs another try
        return $problem;
    }
    if (!vault_save_hash($settings, $staff, $new)) {
        return $staff ? 'The new vault password could not be saved just now. Please try again later.'
                      : 'contact-settings.php could not be saved: check its permissions in cPanel → File Manager.';
    }
    vault_open_now($settings, $staff);
    sec_log(sec_who($staff), 'vault_set', true, 'New vault password with the emailed code');
    return '';
}

/* The parts of the admin the vault keeps locked: exams, questions and their downloads, results, reports. */
function vault_locks_view($view) {
    return in_array(admin_view_section($view), ['exams', 'results'], true) || in_array($view, ['reports', 'earnings', 'payouts'], true)
        || $view === 'tmsetup';                    // Teacher Enterprise: its payment keys (its own pages: teacher-module-bridge.php)
}

/* Exams, results, sharing and money (earnings, payouts and where payouts go) open only with the vault password. */
function vault_locks_action($action) {
    return in_array($action, ['exam_owner', 'tm_settings', 'tm_install'], true) || strpos($action, 'share_') === 0 || strpos($action, 'earn_') === 0 || strpos($action, 'payout_') === 0
        || in_array(admin_action_section($action, $_POST), ['exams', 'results'], true);
}

function vault_locks_download() {
    return in_array((string) ($_GET['download'] ?? ''), ['results', 'questions', 'report', 'timing'], true) || ($_GET['print'] ?? '') === 'questions';
}

/* The page asked for, to go back to once the vault is open (only plain words and numbers: it is a link in the admin). */
function vault_remember_next() {
    $next = [];
    foreach ($_GET as $k => $v) {
        if (is_string($k) && preg_match('/^[a-z_]{1,20}$/', $k) && is_scalar($v) && strlen((string) $v) <= 300) {
            $next[$k] = (string) $v;
        }
    }
    $_SESSION['vault_next'] = $next;
}

function vault_take_next() {
    $next = $_SESSION['vault_next'] ?? null;
    unset($_SESSION['vault_next']);
    return is_array($next) && $next ? $next : ['view' => 'exams'];
}

/*
 * Exam Vault, part 1: an exam, result or certificate named in the request that the person signed in may not
 * open (another teacher's, or the main admin's). Returns '' or the reason; admin.php refuses the request.
 */
function vault_request_problem($view) {
    if (exam_viewer() === null) {
        return '';
    }
    $refuse = 'That exam belongs to someone else. In the Exam Vault, only the teacher who made an exam and the admin can open it.';
    try {
        foreach ([$_GET['exam'] ?? null, $_POST['exam'] ?? null] as $e) {
            if ($e !== null && (!is_scalar($e) || ((int) $e > 0 && !exam_visible((int) $e)))) {
                return $refuse;
            }
        }
        if ($view === 'exam' && isset($_GET['id']) && (!is_scalar($_GET['id']) || ((int) $_GET['id'] > 0 && !exam_visible((int) $_GET['id'])))) {
            return $refuse;
        }
        if ($view === 'shared' && isset($_GET['id']) && (!is_scalar($_GET['id']) || ((int) $_GET['id'] > 0 && !exam_can_read((int) $_GET['id'])))) {
            return 'That exam is not shared with you. Ask its owner (Shared exams), or type its share code.';
        }
        if (in_array($view, ['result', 'timing_one'], true) && isset($_GET['id']) && (!is_scalar($_GET['id']) || !attempt_visible((string) $_GET['id']))) {
            return 'That result is of an exam that belongs to someone else.';
        }
        if (($_GET['download'] ?? '') === 'timing' && isset($_GET['attempt']) && (!is_scalar($_GET['attempt']) || !attempt_visible((string) $_GET['attempt']))) {
            return 'That result is of an exam that belongs to someone else.';
        }
        if (isset($_POST['attempt']) && (!is_scalar($_POST['attempt']) || !attempt_visible((string) $_POST['attempt']))) {
            return 'That result is of an exam that belongs to someone else.';
        }
        $action = (string) ($_POST['action'] ?? '');
        if (strpos($action, 'cert_') === 0 && isset($_POST['code'])) {
            $cert = is_scalar($_POST['code']) ? cert_get((string) $_POST['code']) : null;
            if ($cert && !certs_visible([$cert])) {
                return 'That certificate is of an exam that belongs to someone else.';
            }
        }
    } catch (DbUnavailable | PDOException $e) {
        return 'The database cannot be used just now. Please try again later.';
    }
    return '';
}
