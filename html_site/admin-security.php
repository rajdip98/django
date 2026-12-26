<?php
/*
 * Used by admin.php: the "check your email" step of the sign-in, Settings → Security (two-step sign-in with a
 * code emailed to the admin, backup codes, trusted browsers, sign-in alerts, sign out everyone, the sign-in
 * history) and the two-step part of My password. The logic is in security-store.php.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/security-store.php';

const ADMIN_SECURITY_VIEWS = ['security'];
const ADMIN_SECURITY_ACTIONS = ['sec_on_send', 'sec_on_confirm', 'sec_on_cancel', 'sec_off', 'sec_backup_new', 'sec_options',
                                'sec_forget', 'sec_forget_all', 'sec_signout_all'];
const ADMIN_CODE_WRONG_PER_IP = 30;        // wrong codes per hour from one computer

function admin_security_titles() {
    return ['security' => ['Security', 'Two-step sign-in: after the password, a code sent to your email. Trusted browsers, sign-in alerts and the sign-in history.']];
}

/* ------------------------------------------------------------ the emailed code ---- */

function admin_tfa_post($action, $settings, $dir, $pending) {
    if (!$pending) {
        admin_flash('That sign-in step has expired. Please sign in again.');
        admin_redirect();
    }
    if (!admin_csrf_ok()) {
        admin_flash('That form had expired. Please try again.');
        admin_redirect();
    }
    $staff = sec_pending_staff($pending);
    if ($staff === false || !hash_equals((string) $pending['pwtag'], sec_pw_tag($settings, $staff))) {
        sec_pending_end();
        admin_flash($staff === false ? 'Your sign-in was turned off. Please ask the website owner.' : 'The password was changed. Please sign in again.');
        admin_redirect();
    }
    if ($action === 'tfa_cancel') {
        sec_pending_end();
        admin_flash('Sign-in cancelled.');
        admin_redirect();
    }
    if ($action === 'tfa_resend') {
        $problem = sec_pending_send($settings, $staff);
        admin_flash($problem ?: 'A new code was sent. Only the newest code works.');
        admin_redirect();
    }
    if ($dir && form_rate_limited($dir, 'admin-code', ADMIN_CODE_WRONG_PER_IP, false)) {
        admin_flash('Too many wrong codes from this computer. Please wait an hour.');
        admin_redirect();
    }
    list($ok, $message, $backup) = sec_pending_check($settings, (string) ($_POST['code'] ?? ''));
    if (!$ok) {
        if ($dir) {
            form_rate_limited($dir, 'admin-code', ADMIN_CODE_WRONG_PER_IP);
        }
        sleep(1);
        admin_flash($message);
        admin_redirect();
    }
    $trust = !empty($_POST['trust']) && sec_trust_allowed($settings);
    sec_sign_in($settings, $staff, $backup ? 'backup' : 'code');
    if ($trust) {
        sec_trust_add($settings, $staff);
    }
    $left = $backup ? sec_backup_left(contact_settings_fresh()) : 0;
    admin_flash($backup ? 'You signed in with a backup code; it will not work again. ' . $left . ' backup code' . ($left === 1 ? '' : 's') . ' left' .
                          ($left <= 3 ? ': make new ones in Settings → Security.' : '.')
                        : ($trust ? 'Signed in. This browser is trusted for ' . SEC_TRUST_DAYS . ' days: here, the password will be enough.' : 'Signed in.'));
    admin_redirect();
}

/* The "check your email" card shown after the right password. */
function admin_tfa_page($csrf, $settings, $pending, $flash) {
    $error = (string) ($_SESSION['tfa_error'] ?? '');
    unset($_SESSION['tfa_error']);
    $staff = sec_pending_staff($pending);
    $to = $staff === false ? '' : sec_mask_email(sec_email_for($settings, $staff));
    $owner = (string) $pending['staff'] === '';
    $wait = sec_resend_wait($pending);
    ?>
        <div class="card admin-login" id="tfa">
          <h1>Check your email</h1>
          <p>The password was right. To finish signing in, type the 6-digit code we emailed<?= $to !== '' ? ' to <strong>' . h($to) . '</strong>' : '' ?>.
            It works for 10 minutes.</p>
          <?php if ($flash): ?><p class="notice notice-info" role="status"><?= h($flash) ?></p><?php endif; ?>
          <?php if ($error): ?><p class="notice admin-error" role="alert"><?= h($error) ?></p><?php endif; ?>
          <form method="post" action="admin.php">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <div class="field"><label for="tfa-code"><?= $owner ? 'Code from the email (or a backup code)' : 'Code from the email' ?></label>
              <input type="text" id="tfa-code" name="code" required autofocus inputmode="<?= $owner ? 'text' : 'numeric' ?>" autocomplete="one-time-code"
                     maxlength="20" pattern="<?= $owner ? '[0-9A-Za-z \-]{6,20}' : '[0-9 \-]{6,9}' ?>" spellcheck="false" autocapitalize="off" placeholder="123456"></div>
            <?php if (sec_trust_allowed($settings)): ?>
            <div class="field field-check"><label><input type="checkbox" name="trust" value="1">
              Trust this browser for <?= SEC_TRUST_DAYS ?> days (only on your own computer or phone)</label></div>
            <?php endif; ?>
            <button class="btn btn-primary" name="action" value="tfa_code">Verify and sign in</button>
          </form>
          <div class="admin-actions" style="margin-top:14px">
            <form method="post" action="admin.php"><input type="hidden" name="csrf" value="<?= h($csrf) ?>">
              <button class="btn btn-ghost btn-sm" name="action" value="tfa_resend"<?= $wait ? ' title="You can ask again in ' . $wait . ' seconds"' : '' ?>>Email me a new code</button></form>
            <form method="post" action="admin.php"><input type="hidden" name="csrf" value="<?= h($csrf) ?>">
              <button class="btn btn-ghost btn-sm" name="action" value="tfa_cancel">Cancel</button></form>
          </div>
          <details class="small" style="margin-top:16px">
            <summary>No email? Locked out?</summary>
            <p>Look in the spam folder, and wait a minute: emails can be slow. Only the newest code works.</p>
            <?php if ($owner): ?>
            <p>No access to that inbox? Type one of your <strong>backup codes</strong> (like <code>abcd-2345</code>) in the box above.
              No backup codes either? The website owner can turn two-step sign-in off in cPanel → File Manager: open
              <code>contact-settings.php</code> (next to public_html, or in it) and change <code>'tfa_owner' =&gt; '1'</code> to
              <code>'tfa_owner' =&gt; '0'</code>.</p>
            <?php else: ?>
            <p>No access to your inbox? Ask the main admin: they can turn off codes for staff for a while, or change your email.</p>
            <?php endif; ?>
          </details>
        </div>
<?php
}

/* -------------------------------------------------------- Settings → Security ---- */

function admin_security_password_ok($settings) {
    if (contact_password_ok($settings, (string) ($_POST['password'] ?? ''))) {
        return true;
    }
    sleep(1);
    admin_flash('Your admin password is not right. Nothing was changed.');
    sec_log('owner', 'tfa_change', false, 'Wrong password on the Security page');
    return false;
}

function admin_security_post($action, $settings) {
    $back = ['view' => 'security'];
    if ($action === 'me_forget') {                 // My password: one of my own trusted browsers
        $who = sec_who($GLOBALS['admin_staff'] ?? null);
        $all = ($_POST['id'] ?? '') === 'all';
        $n = sec_trust_forget($all ? null : (string) ($_POST['id'] ?? ''), $who);
        sec_log($who, 'forget', true, $n . ' trusted browser(s)');
        admin_flash($n ? ($all ? 'All your trusted browsers were forgotten.' : 'That browser was forgotten: it needs the emailed code again.') : 'That browser was already forgotten.');
        admin_redirect(['view' => 'me']);
    }
    if (!in_array($action, ADMIN_SECURITY_ACTIONS, true)) {
        return;
    }
    switch ($action) {
        case 'sec_on_send':                        // step 1: the address gets a code, to prove that emails arrive
            if (!admin_security_password_ok($settings)) {
                break;
            }
            $mail = form_one_line($_POST['email'] ?? '', 254);
            if (!filter_var($mail, FILTER_VALIDATE_EMAIL)) {
                admin_flash('Please type a valid email address.');
                break;
            }
            $problem = sec_setup_send($settings, $mail);
            admin_flash($problem ?: 'A code was sent to ' . $mail . '. Type it below to finish.');
            break;
        case 'sec_on_cancel':
            unset($_SESSION['tfa_setup']);
            break;
        case 'sec_on_confirm':                     // step 2: the code from that email
            list($ok, $result) = sec_setup_check((string) ($_POST['code'] ?? ''));
            if (!$ok) {
                admin_flash($result);
                break;
            }
            unset($_SESSION['tfa_setup']);
            $wasOn = sec_on($settings, 'tfa_owner');
            $settings['tfa_owner'] = '1';
            $settings['tfa_email'] = $result;
            $codes = [];
            if (!$wasOn || sec_backup_left($settings) === 0) {
                list($settings, $codes) = sec_backup_new($settings);
            }
            if (!tools_save_settings($settings)) {
                admin_flash('contact-settings.php could not be saved: check its permissions in cPanel → File Manager. Nothing was changed.');
                break;
            }
            $_SESSION['tfa_codes'] = $codes;
            sec_log('owner', $wasOn ? 'tfa_change' : 'tfa_on', true, 'Codes go to ' . sec_mask_email($result));
            admin_flash($wasOn ? 'Saved: codes now go to ' . $result . '.'
                               : 'Two-step sign-in is on. From now on, signing in needs your password and a code sent to ' . $result . '.');
            break;
        case 'sec_off':
            if (!admin_security_password_ok($settings)) {
                break;
            }
            $settings['tfa_owner'] = '0';
            unset($settings['tfa_backup'], $settings['tfa_backup_salt']);
            if (!tools_save_settings($settings)) {
                admin_flash('contact-settings.php could not be saved: check its permissions in cPanel → File Manager.');
                break;
            }
            sec_trust_forget(null);
            sec_log('owner', 'tfa_off', true, 'Turned off on the Security page');
            $to = sec_owner_email($settings);
            if ($to !== '') {
                form_mail($settings, $to, 'Two-step sign-in was turned off',
                    "Two-step sign-in for the website admin (" . form_site_host()[0] . ") was turned off on " . date('j M Y, H:i') .
                    " from " . sec_browser(sec_agent()) . " (" . sec_ip() . ").\n\nIf this was not you, sign in, change the admin password and turn it on again.\n");
            }
            admin_flash('Two-step sign-in is off: the password alone signs in. Turn it on again soon.');
            break;
        case 'sec_backup_new':
            if (!admin_security_password_ok($settings)) {
                break;
            }
            list($settings, $codes) = sec_backup_new($settings);
            if (!tools_save_settings($settings)) {
                admin_flash('contact-settings.php could not be saved: check its permissions in cPanel → File Manager.');
                break;
            }
            $_SESSION['tfa_codes'] = $codes;
            sec_log('owner', 'backup_new', true, SEC_BACKUP_COUNT . ' new backup codes; the old ones stopped working');
            admin_flash('New backup codes are below. The old ones no longer work.');
            break;
        case 'sec_options':
            if (!admin_security_password_ok($settings)) {
                break;
            }
            $settings['tfa_staff'] = empty($_POST['tfa_staff']) ? '0' : '1';
            $settings['tfa_trust'] = empty($_POST['tfa_trust']) ? '0' : '1';
            $settings['tfa_alert'] = in_array($_POST['tfa_alert'] ?? '', ['off', 'own', 'all'], true) ? $_POST['tfa_alert'] : 'own';
            if (!tools_save_settings($settings)) {
                admin_flash('contact-settings.php could not be saved: check its permissions in cPanel → File Manager.');
                break;
            }
            if ($settings['tfa_trust'] === '0') {
                sec_trust_forget(null);
            }
            sec_log('owner', 'tfa_change', true, 'Staff codes ' . ($settings['tfa_staff'] === '1' ? 'on' : 'off') . ', trusted browsers ' .
                    ($settings['tfa_trust'] === '1' ? 'allowed' : 'not allowed') . ', alerts: ' . $settings['tfa_alert']);
            admin_flash('Saved.');
            break;
        case 'sec_forget':
            $n = sec_trust_forget((string) ($_POST['id'] ?? ''));
            sec_log('owner', 'forget', true, $n . ' trusted browser(s)');
            admin_flash($n ? 'That browser was forgotten: it needs the emailed code again.' : 'That browser was already forgotten.');
            break;
        case 'sec_forget_all':
            $n = sec_trust_forget(null);
            sec_log('owner', 'forget', true, 'All: ' . $n . ' trusted browser(s)');
            admin_flash('All trusted browsers were forgotten (' . $n . ').');
            break;
        case 'sec_signout_all':
            admin_flash(sec_signout_all($settings) ? 'Everyone else was signed out, and every trusted browser was forgotten. You stay signed in here.'
                                                   : 'contact-settings.php could not be saved: check its permissions in cPanel → File Manager.');
            break;
    }
    admin_redirect($back);
}

function admin_security_password_field($id) {
    return '<div class="field"><label for="' . h($id) . '">Your admin password</label>' .
           '<input type="password" id="' . h($id) . '" name="password" required autocomplete="current-password"></div>';
}

function admin_security_when($value) {
    $t = strtotime((string) $value);
    return $t ? date('j M Y, H:i', $t) : '';
}

function admin_security_render($view, $csrf, $settings) {
    $on = sec_on($settings, 'tfa_owner');
    $setup = $_SESSION['tfa_setup'] ?? null;
    $codes = $_SESSION['tfa_codes'] ?? [];
    unset($_SESSION['tfa_codes']);
    $email = sec_owner_email($settings);
    $c = '<input type="hidden" name="csrf" value="' . h($csrf) . '">';
    ?>
        <?php if ($codes): ?>
        <div class="card admin-section-first" id="backup-codes">
          <h2>Your backup codes</h2>
          <p><strong>Write these down or print this page now: they are shown only once.</strong> Each one signs you in once,
            instead of the emailed code, when you cannot open your email. Keep them somewhere safe, away from your password.</p>
          <pre class="admin-codes"><?= h(implode("\n", $codes)) ?></pre>
        </div>
        <?php endif; ?>

        <div class="card <?= $codes ? '' : 'admin-section-first' ?>" id="two-step">
          <h2>Two-step sign-in <?= $on ? '<span class="tag tag-green">On</span>' : '<span class="tag tag-orange">Off</span>' ?></h2>
          <?php if ($on): ?>
          <p>Signing in to the admin needs your password <strong>and</strong> a 6-digit code emailed to
            <strong><?= h($email) ?></strong>. Someone who learns your password still cannot get in.</p>
          <p class="small muted">Backup codes left: <strong><?= sec_backup_left($settings) ?></strong> of <?= SEC_BACKUP_COUNT ?>.</p>
          <?php else: ?>
          <p>With two-step sign-in, signing in needs your password <strong>and</strong> a 6-digit code sent to your email each time.
            Someone who learns or guesses your password still cannot get in. <strong>Recommended.</strong></p>
          <?php endif; ?>

          <?php if ($setup): ?>
          <form method="post" action="admin.php" class="admin-db-form">
            <?= $c ?>
            <p class="notice notice-info">We emailed a code to <strong><?= h($setup['email']) ?></strong>. Type it here to <?= $on ? 'use that address' : 'turn two-step sign-in on' ?>.</p>
            <div class="field"><label for="sec-code">Code from the email</label>
              <input type="text" id="sec-code" name="code" required inputmode="numeric" autocomplete="one-time-code" maxlength="9" placeholder="123456"></div>
            <button class="btn btn-primary" name="action" value="sec_on_confirm"><?= $on ? 'Use this address' : 'Turn on' ?></button>
            <button class="btn btn-ghost" name="action" value="sec_on_cancel" formnovalidate>Cancel</button>
          </form>
          <?php else: ?>
          <form method="post" action="admin.php" class="admin-db-form">
            <?= $c ?>
            <div class="grid grid-2">
              <div class="field"><label for="sec-email"><?= $on ? 'Send the codes to another address' : 'Send the codes to' ?></label>
                <input type="email" id="sec-email" name="email" required maxlength="254" value="<?= h($email) ?>" autocomplete="email"></div>
              <?= admin_security_password_field('sec-pass-on') ?>
            </div>
            <p class="small muted">First we email a code to that address, to be sure that emails arrive, so you cannot lock yourself out.
              Use an inbox only you can open.</p>
            <button class="btn btn-primary" name="action" value="sec_on_send"><?= $on ? 'Email a code to this address' : 'Email me a code to turn it on' ?></button>
          </form>
          <?php endif; ?>

          <?php if ($on && !$setup): ?>
          <div class="grid grid-2" style="margin-top:20px">
            <form method="post" action="admin.php" data-confirm="Make new backup codes? The old ones stop working.">
              <?= $c ?>
              <h3>New backup codes</h3>
              <?= admin_security_password_field('sec-pass-backup') ?>
              <button class="btn btn-ghost" name="action" value="sec_backup_new">Make new backup codes</button>
            </form>
            <form method="post" action="admin.php" data-confirm="Turn two-step sign-in off? The password alone will sign in.">
              <?= $c ?>
              <h3>Turn it off</h3>
              <?= admin_security_password_field('sec-pass-off') ?>
              <button class="btn btn-ghost admin-danger" name="action" value="sec_off">Turn two-step sign-in off</button>
            </form>
          </div>
          <?php endif; ?>
        </div>

        <div class="card" id="options" style="margin-top:24px">
          <h2>Options</h2>
          <form method="post" action="admin.php">
            <?= $c ?>
            <div class="field field-check"><label><input type="checkbox" name="tfa_staff" value="1"<?= sec_on($settings, 'tfa_staff') ? ' checked' : '' ?>>
              System admins and teachers need a code too (sent to their own email), while two-step sign-in is on</label></div>
            <div class="field field-check"><label><input type="checkbox" name="tfa_trust" value="1"<?= sec_trust_allowed($settings) ? ' checked' : '' ?>>
              Allow “Trust this browser for <?= SEC_TRUST_DAYS ?> days” (then only the password is asked in that browser; untick to forget them all)</label></div>
            <div class="field"><label for="sec-alert">Email when someone signs in</label>
              <select id="sec-alert" name="tfa_alert">
                <?php foreach (['own' => 'Each person gets an email when they sign in', 'all' => 'Each person, and you for every staff sign-in too', 'off' => 'No emails'] as $k => $label): ?>
                <option value="<?= $k ?>"<?= sec_alert_mode($settings) === $k ? ' selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
              </select><span class="small muted">Sent while two-step sign-in is on.</span></div>
            <?= admin_security_password_field('sec-pass-opt') ?>
            <button class="btn btn-primary" name="action" value="sec_options">Save options</button>
          </form>
        </div>

        <?php $trusted = sec_trusted_list(); ?>
        <div class="admin-section" id="trusted">
          <div class="admin-head"><h2>Trusted browsers (<?= count($trusted) ?>)</h2>
            <?php if ($trusted): ?>
            <form method="post" action="admin.php" data-confirm="Forget every trusted browser? Each will need the emailed code again."><?= $c ?>
              <button class="btn btn-ghost btn-sm admin-danger" name="action" value="sec_forget_all">Forget all</button></form>
            <?php endif; ?></div>
          <?php if (!$trusted): ?>
          <p class="muted">None. When someone ticks “Trust this browser” while signing in, it is listed here.</p>
          <?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>Who</th><th>Browser</th><th>Trusted on</th><th>Last used</th><th>Until</th><th><span class="visually-hidden">Forget</span></th></tr></thead>
            <tbody><?php foreach ($trusted as $t): ?>
              <tr><td><?= h(sec_who_label($t['who'])) ?></td>
                <td><?= h(sec_browser($t['agent'])) ?><?= sec_trust_is_this($t) ? ' <span class="tag tag-green">This browser</span>' : '' ?><br><span class="small muted"><?= h($t['ip']) ?></span></td>
                <td class="nowrap"><?= h(admin_security_when($t['created_at'])) ?></td><td class="nowrap"><?= h(admin_security_when($t['last_used'])) ?></td>
                <td class="nowrap"><?= h(admin_security_when($t['expires_at'])) ?></td>
                <td><form method="post" action="admin.php"><?= $c ?><input type="hidden" name="id" value="<?= h($t['id']) ?>">
                  <button class="btn btn-ghost btn-sm" name="action" value="sec_forget">Forget</button></form></td></tr>
            <?php endforeach; ?></tbody>
          </table></div>
          <?php endif; ?>
        </div>

        <div class="card" id="signout-all" style="margin-top:24px">
          <h2>Sign out everyone</h2>
          <p>Ends every other admin sign-in at once (yours on other computers and phones, system admins and teachers) and forgets all
            trusted browsers. Use it if a computer or phone was lost, or you think someone else got in. You stay signed in here.
            Changing a password also signs out everyone who used the old one.</p>
          <form method="post" action="admin.php" data-confirm="Sign everyone else out now?"><?= $c ?>
            <button class="btn btn-ghost admin-danger" name="action" value="sec_signout_all">Sign out everyone now</button></form>
        </div>

        <?php $history = sec_history(100); ?>
        <div class="admin-section" id="history">
          <div class="admin-head"><h2>Sign-in history</h2><span class="muted small">The last 100 events: sign-ins, wrong passwords and codes, and changes here.</span></div>
          <?php if (!$history): ?>
          <p class="muted">Nothing yet.</p>
          <?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>When</th><th>Who</th><th>What</th><th>Browser</th><th>Details</th></tr></thead>
            <tbody><?php foreach ($history as $e): ?>
              <tr><td class="nowrap"><?= h(admin_security_when($e['created_at'])) ?></td><td><?= h(sec_who_label($e['who'])) ?></td>
                <td><span class="tag <?= (int) $e['ok'] ? 'tag-green' : 'tag-red' ?>"><?= h(SEC_EVENTS[$e['event']] ?? $e['event']) ?></span></td>
                <td><?= h(sec_browser($e['agent'])) ?><br><span class="small muted"><?= h($e['ip']) ?></span></td><td class="small"><?= h($e['detail']) ?></td></tr>
            <?php endforeach; ?></tbody>
          </table></div>
          <?php endif; ?>
        </div>

        <div class="card" id="locked-out" style="margin-top:24px">
          <h2>Locked out?</h2>
          <ul class="small">
            <li>No email? Type one of your backup codes instead of the emailed code.</li>
            <li>No backup codes either: in cPanel → File Manager, open <code>contact-settings.php</code> and change
              <code>'tfa_owner' =&gt; '1'</code> to <code>'tfa_owner' =&gt; '0'</code>. The password alone then signs in; turn it on again here.</li>
            <li>A teacher without their email: untick “System admins and teachers need a code too” above, or change their email under Teachers.</li>
          </ul>
        </div>
<?php
}

/* The two-step part of My password: whether codes are asked, and this person's trusted browsers. */
function admin_security_me($csrf, $settings) {
    $staff = $GLOBALS['admin_staff'] ?? null;
    $on = sec_needs_code($settings, $staff);
    $trusted = sec_trusted_list(sec_who($staff));
    $c = '<input type="hidden" name="csrf" value="' . h($csrf) . '">';
    ?>
        <div class="card" id="my-two-step" style="margin-top:24px">
          <h2>Two-step sign-in <?= $on ? '<span class="tag tag-green">On</span>' : '<span class="tag tag-orange">Off</span>' ?></h2>
          <?php if ($on): ?>
          <p class="small">After your password, a code is emailed to <strong><?= h(sec_mask_email(sec_email_for($settings, $staff))) ?></strong>.</p>
          <?php elseif ($staff): ?>
          <p class="small muted">Only your password is asked. The main admin can turn on emailed codes for everyone.</p>
          <?php else: ?>
          <p class="small">Only your password is asked. <a href="admin.php?view=security">Turn on two-step sign-in →</a></p>
          <?php endif; ?>
          <?php if (!$staff && $on): ?><p class="small"><a href="admin.php?view=security">Settings → Security →</a></p><?php endif; ?>
          <h3>My trusted browsers (<?= count($trusted) ?>)</h3>
          <?php if (!$trusted): ?>
          <p class="small muted">None.</p>
          <?php else: ?>
          <ul class="small">
            <?php foreach ($trusted as $t): ?>
            <li><?= h(sec_browser($t['agent'])) ?><?= sec_trust_is_this($t) ? ' (this browser)' : '' ?>, until <?= h(admin_security_when($t['expires_at'])) ?>
              <form method="post" action="admin.php" style="display:inline"><?= $c ?><input type="hidden" name="id" value="<?= h($t['id']) ?>">
                <button class="btn btn-ghost btn-sm" name="action" value="me_forget">Forget</button></form></li>
            <?php endforeach; ?>
          </ul>
          <form method="post" action="admin.php"><?= $c ?><input type="hidden" name="id" value="all">
            <button class="btn btn-ghost btn-sm admin-danger" name="action" value="me_forget">Forget all my browsers</button></form>
          <?php endif; ?>
        </div>
<?php
}

/* A reminder on the main admin's dashboard while two-step sign-in is off. */
function admin_security_nudge($settings) {
    if (($GLOBALS['admin_staff'] ?? null) || sec_on($settings, 'tfa_owner')) {
        return;
    }
    echo '<p class="notice notice-info admin-alert" id="tfa-nudge"><strong>Protect your admin:</strong> turn on two-step sign-in, so that signing in ',
         'needs your password and a code sent to your email. <a href="admin.php?view=security">Settings → Security →</a></p>';
}
