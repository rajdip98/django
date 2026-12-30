<?php
/*
 * Used by admin.php: the super admin. Only the super admin can change the main admin password,
 * and only in two steps: the super admin's own password, then a 6-digit code emailed to the
 * super admin's address. Kept in contact-settings.php: super_salt, super_sha256 (the password's
 * fingerprint) and super_email. The cPanel package writes them (SUPER_ADMIN_PASSWORD and
 * SUPER_ADMIN_EMAIL); a website without them sets the super admin up once here, again with an
 * emailed code. Shown in Settings → Change admin password and in My password. Not a page of its own.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/security-store.php';

const SUPER_ACTIONS = ['super_setup_send', 'super_pw_send', 'super_self_send', 'super_confirm', 'super_cancel', 'change_password'];
const SUPER_WRONG_PER_HOUR = 5;                  // wrong super admin passwords (from any computer) before it waits an hour

function super_on($settings) {
    return (string) ($settings['super_sha256'] ?? '') !== '' && filter_var((string) ($settings['super_email'] ?? ''), FILTER_VALIDATE_EMAIL);
}

/* "si…@gmail.com": enough to know where the code went. */
function super_email_hint($mail) {
    $mail = (string) $mail;
    $at = strrpos($mail, '@');
    if ($at === false) {
        return '';
    }
    return mb_substr($mail, 0, min(2, $at)) . '…' . substr($mail, $at);
}

/* True when $given is the super admin password. Counts wrong ones; '' with the reason when it waits. */
function super_password_ok($settings, $given) {
    if (sec_limited('super_wrong', SUPER_WRONG_PER_HOUR, false)) {
        return [false, 'The super admin password was wrong too many times. Please wait an hour and try again.'];
    }
    $ok = super_on($settings) && hash_equals((string) $settings['super_sha256'], hash('sha256', (string) ($settings['super_salt'] ?? '') . (string) $given));
    if (!$ok) {
        sec_limited('super_wrong', SUPER_WRONG_PER_HOUR);
        sleep(1);
        return [false, 'The super admin password is not right. Nothing was changed.'];
    }
    return [true, ''];
}

/* Emails the code and keeps the step (what to do once the code is right) in the session. */
function super_send_code($settings, $mail, $step) {
    $last = (int) ($_SESSION['super']['sent'] ?? 0);
    if (time() - $last < SEC_RESEND_WAIT) {
        return 'Please wait a minute before asking for another code.';
    }
    if (sec_limited('super_send', SEC_SENDS_PER_HOUR)) {
        return 'Too many codes were asked for in the last hour. Please wait an hour and try again.';
    }
    $code = sec_new_code();
    $key = bin2hex(random_bytes(16));
    $name = form_one_line($settings['site_name'] ?? '', 80) ?: 'Student Cart Online';
    $what = ['admin' => 'change the admin password', 'self' => 'change the super admin password', 'setup' => 'set up the super admin'][$step['op']];
    $sent = form_mail($settings, $mail, "$code is your super admin code",
        "Someone signed in to the $name admin wants to $what. To allow it, type this code there:\n\n    $code\n\n" .
        "It works for 10 minutes.\n\nIf this was not you, do not share the code: nothing changes without it. " .
        "Someone knows the super admin password, so change it soon.\n");
    if (!$sent) {
        return 'The email could not be sent. Check the email settings (Send a test email), then try again.';
    }
    $_SESSION['super'] = $step + ['email' => $mail, 'key' => $key, 'hash' => sec_code_hash($code, $key),
                                  'expires' => time() + SEC_CODE_SECONDS, 'tries' => 0, 'sent' => time()];
    return '';
}

/* A new password's salt and fingerprint, or what is wrong with it. */
function super_new_password($new, $confirm, $min = 8) {
    if (strlen($new) < $min) {
        return [null, "The new password needs at least $min characters."];
    }
    if ($new !== $confirm) {
        return [null, 'The two new passwords are not the same.'];
    }
    $salt = bin2hex(random_bytes(8));
    return [['salt' => $salt, 'sha' => hash('sha256', $salt . $new)], ''];
}

function admin_super_post($action, $settings) {
    if (!in_array($action, SUPER_ACTIONS, true)) {
        return;
    }
    $back = ['view' => 'settings', '#' => 'password'];
    if (!empty($GLOBALS['admin_staff'])) {             // teachers and System admins: never
        admin_flash('Only the super admin can change the admin password.');
        admin_redirect($back);
    }
    switch ($action) {
        case 'change_password':                        // the old one-step form: no longer allowed
            admin_flash('Only the super admin can change the admin password: use the form below (the super admin password and a code sent to the super admin’s email).');
            break;
        case 'super_cancel':
            unset($_SESSION['super']);
            admin_flash('Stopped. Nothing was changed.');
            break;
        case 'super_setup_send':                       // no super admin yet: set one up once (needs the admin password and the emailed code)
            if (super_on($settings)) {
                admin_flash('There is already a super admin.');
                break;
            }
            if (!contact_password_ok($settings, (string) ($_POST['current'] ?? ''))) {
                sleep(1);
                admin_flash('The admin password is not right. Nothing was changed.');
                break;
            }
            $mail = form_one_line($_POST['email'] ?? '', 254);
            if (!filter_var($mail, FILTER_VALIDATE_EMAIL)) {
                admin_flash('Please type the super admin’s email address.');
                break;
            }
            list($pw, $problem) = super_new_password((string) ($_POST['new'] ?? ''), (string) ($_POST['confirm'] ?? ''), 10);
            if (!$pw) {
                admin_flash($problem);
                break;
            }
            $problem = super_send_code($settings, $mail, ['op' => 'setup', 'pw' => $pw]);
            admin_flash($problem !== '' ? $problem : 'A 6-digit code was emailed to ' . super_email_hint($mail) . '. Type it below to finish.');
            break;
        case 'super_pw_send':                          // the super admin changes the main admin password
        case 'super_self_send':                        // the super admin changes their own password
            list($ok, $problem) = super_password_ok($settings, (string) ($_POST['super'] ?? ''));
            if (!$ok) {
                admin_flash($problem);
                break;
            }
            $self = $action === 'super_self_send';
            list($pw, $problem) = super_new_password((string) ($_POST['new'] ?? ''), (string) ($_POST['confirm'] ?? ''), $self ? 10 : 8);
            if (!$pw) {
                admin_flash($problem);
                break;
            }
            $problem = super_send_code($settings, (string) $settings['super_email'], ['op' => $self ? 'self' : 'admin', 'pw' => $pw]);
            admin_flash($problem !== '' ? $problem : 'A 6-digit code was emailed to the super admin (' . super_email_hint($settings['super_email']) . '). Type it below to finish.');
            break;
        case 'super_confirm':
            $s = &$_SESSION['super'];
            if (!is_array($s) || time() > (int) $s['expires']) {
                unset($_SESSION['super']);
                admin_flash('That code has expired. Please start again.');
                break;
            }
            if (sec_limited('super_code_wrong', 10, false)) {
                admin_flash('Too many wrong codes. Please wait an hour and try again.');
                break;
            }
            $s['tries']++;
            if (!hash_equals((string) $s['hash'], sec_code_hash(sec_clean_code($_POST['code'] ?? ''), (string) $s['key']))) {
                sec_limited('super_code_wrong', 10);
                if ($s['tries'] >= SEC_CODE_TRIES) {
                    unset($_SESSION['super']);
                    admin_flash('Too many wrong codes. Nothing was changed: please start again.');
                } else {
                    admin_flash('That code is not right. Please check the newest email.');
                }
                break;
            }
            $step = $s;
            unset($_SESSION['super']);
            if ($step['op'] === 'admin') {
                $settings['salt'] = $step['pw']['salt'];
                $settings['password_sha256'] = $step['pw']['sha'];
                unset($settings['password']);
            } else {
                if ($step['op'] === 'setup' && super_on($settings)) {
                    admin_flash('There is already a super admin.');
                    break;
                }
                $settings['super_salt'] = $step['pw']['salt'];
                $settings['super_sha256'] = $step['pw']['sha'];
                $settings['super_email'] = $step['email'];
            }
            if (!tools_save_settings($settings)) {
                admin_flash('contact-settings.php could not be saved: check its permissions in cPanel → File Manager. Nothing was changed.');
                break;
            }
            if ($step['op'] === 'admin') {
                session_regenerate_id(true);
                sec_password_changed($settings, null);
                sec_log(sec_who(null), 'password', true, 'changed by the super admin');
                admin_flash('The admin password was changed. Use the new one next time you sign in. Every other sign-in and trusted browser was signed out.');
            } else {
                admin_flash($step['op'] === 'setup' ? 'The super admin is set up. From now on only the super admin can change the admin password.'
                                                    : 'The super admin password was changed.');
            }
            break;
    }
    admin_redirect($back);
}

/* The "Change admin password" card (Settings, and My password for the main admin). */
function admin_super_card($csrf, $settings, $idPrefix = 's') {
    $c = '<input type="hidden" name="csrf" value="' . h($csrf) . '">';
    $p = h($idPrefix);
    $step = $_SESSION['super'] ?? null;
    if (is_array($step) && time() > (int) $step['expires']) {
        unset($_SESSION['super']);
        $step = null;
    }
    $on = super_on($settings);
    ob_start(); ?>
              <h2>Change admin password <span class="tag <?= $on ? 'tag-green' : 'tag-orange' ?>"><?= $on ? 'Super admin only' : 'Super admin not set up' ?></span></h2>
              <?php if ($step): ?>
              <p>A 6-digit code was emailed to <strong><?= h(super_email_hint($step['email'])) ?></strong>
                (to <?= h(['admin' => 'change the admin password', 'self' => 'change the super admin password', 'setup' => 'set up the super admin'][$step['op']] ?? '') ?>).
                Type it here within 10 minutes.</p>
              <form method="post" action="admin.php"><?= $c ?>
                <div class="field"><label for="<?= $p ?>-code">Code from the email</label>
                  <input type="text" id="<?= $p ?>-code" name="code" required inputmode="numeric" autocomplete="one-time-code" maxlength="9" placeholder="123456"></div>
                <button class="btn btn-primary" name="action" value="super_confirm">Confirm</button>
                <button class="btn btn-ghost" name="action" value="super_cancel" formnovalidate>Stop</button>
              </form>
              <?php elseif ($on): ?>
              <p class="small muted">Only the super admin can change this password: it needs the super admin password <strong>and</strong>
                a code emailed to the super admin (<?= h(super_email_hint($settings['super_email'])) ?>).</p>
              <form method="post" action="admin.php" autocomplete="off"><?= $c ?>
                <div class="field"><label for="<?= $p ?>-super">Super admin password</label>
                  <input type="password" id="<?= $p ?>-super" name="super" required autocomplete="off"></div>
                <div class="field"><label for="<?= $p ?>-new">New admin password (at least 8 characters)</label>
                  <input type="password" id="<?= $p ?>-new" name="new" required minlength="8" autocomplete="new-password"></div>
                <div class="field"><label for="<?= $p ?>-conf">New admin password again</label>
                  <input type="password" id="<?= $p ?>-conf" name="confirm" required minlength="8" autocomplete="new-password"></div>
                <button class="btn btn-primary" name="action" value="super_pw_send">Email the code to the super admin</button>
              </form>
              <details class="small" style="margin-top:14px"><summary>Change the super admin password</summary>
                <form method="post" action="admin.php" autocomplete="off" style="margin-top:10px"><?= $c ?>
                  <div class="field"><label for="<?= $p ?>-scur">Super admin password now</label>
                    <input type="password" id="<?= $p ?>-scur" name="super" required autocomplete="off"></div>
                  <div class="field"><label for="<?= $p ?>-snew">New super admin password (at least 10 characters)</label>
                    <input type="password" id="<?= $p ?>-snew" name="new" required minlength="10" autocomplete="new-password"></div>
                  <div class="field"><label for="<?= $p ?>-sconf">New super admin password again</label>
                    <input type="password" id="<?= $p ?>-sconf" name="confirm" required minlength="10" autocomplete="new-password"></div>
                  <button class="btn btn-ghost btn-sm" name="action" value="super_self_send">Email the code to the super admin</button>
                </form>
              </details>
              <?php else: ?>
              <p class="small">There is no super admin yet. Set one up once: from then on, only the super admin can change the admin password,
                with their password and a code emailed to them. (The cPanel package can set it up for you.)</p>
              <form method="post" action="admin.php" autocomplete="off"><?= $c ?>
                <div class="field"><label for="<?= $p ?>-cur">Admin password (now)</label>
                  <input type="password" id="<?= $p ?>-cur" name="current" required autocomplete="current-password"></div>
                <div class="field"><label for="<?= $p ?>-mail">Super admin’s email (the codes go here)</label>
                  <input type="email" id="<?= $p ?>-mail" name="email" required maxlength="254" autocomplete="off"></div>
                <div class="field"><label for="<?= $p ?>-snew">Super admin password (at least 10 characters)</label>
                  <input type="password" id="<?= $p ?>-snew" name="new" required minlength="10" autocomplete="new-password"></div>
                <div class="field"><label for="<?= $p ?>-sconf">Super admin password again</label>
                  <input type="password" id="<?= $p ?>-sconf" name="confirm" required minlength="10" autocomplete="new-password"></div>
                <button class="btn btn-primary" name="action" value="super_setup_send">Email a code to set it up</button>
              </form>
              <?php endif; ?>
<?php
    return ob_get_clean();
}
