<?php
/*
 * Used by admin.php: the Exam Vault page (admin.php?view=vault), in every panel.
 *   - Choose, change or reset your own vault password; open and lock the vault.
 *   - "Forgot my vault password": a 6-digit code to your email, then a new vault password.
 *   - The main admin and System admins: who owns how many exams, and clearing a teacher's vault password.
 * The rules themselves are in vault-store.php (the password) and exam-store.php (who may open which exam).
 * Not a page of its own.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/vault-store.php';

const ADMIN_VAULT_VIEWS = ['vault'];
const ADMIN_VAULT_ACTIONS = ['vault_create', 'vault_unlock', 'vault_lock', 'vault_change', 'vault_forgot', 'vault_code'];

function admin_vault_titles() {
    return ['vault' => ['🔐 Exam Vault', 'Your exams are yours: only you and the admin can open the exams you make. Your own vault password keeps them locked, even when someone else is signed in on this computer.']];
}

/* A person's name for the list of owners: the main admin, a teacher, or an email no longer in the list. */
function admin_vault_owner_label($owner, $staffByEmail) {
    if ($owner === '') {
        return 'Main admin';
    }
    return isset($staffByEmail[$owner]) ? $staffByEmail[$owner]['name'] . ' (' . $owner . ')' : $owner . ' (no longer a teacher)';
}

/* Who may own an exam: the main admin ('') and every teacher, by email => label. */
function admin_vault_owner_choices() {
    $out = ['' => 'Main admin'];
    try {
        foreach (staff_all() as $s) {
            $out[strtolower($s['email'])] = $s['name'] . ' (' . $s['email'] . ')' . ($s['active'] ? '' : ' – turned off');
        }
    } catch (DbUnavailable | PDOException $e) {
        // only the main admin
    }
    return $out;
}

function admin_vault_post($action, &$settings) {
    $staff = $GLOBALS['admin_staff'] ?? null;
    $who = sec_who($staff);
    switch ($action) {
        case 'vault_create':       // the first vault password: with the sign-in password, so a borrowed session cannot choose it
            if (vault_hash_of($settings, $staff) !== '') {
                admin_flash('You already have a vault password. Type it to open the vault, or change it below.');
                admin_redirect(['view' => 'vault']);
            }
            if (sec_limited('vault|' . $who, VAULT_MAX_WRONG, false)) {
                admin_flash('Too many wrong passwords. Please wait an hour and try again.');
                admin_redirect(['view' => 'vault']);
            }
            if (!vault_is_sign_in_password($settings, $staff, (string) ($_POST['signin'] ?? ''))) {
                sec_limited('vault|' . $who, VAULT_MAX_WRONG);
                sleep(1);
                admin_flash('Your sign-in password is not right. The vault password was not saved.');
                admin_redirect(['view' => 'vault']);
            }
            $problem = vault_new_password_problem($settings, $staff, (string) ($_POST['new'] ?? ''), (string) ($_POST['confirm'] ?? ''));
            if ($problem === '' && !vault_save_hash($settings, $staff, (string) $_POST['new'])) {
                $problem = $staff ? 'The vault password could not be saved just now. Please try again later.'
                                  : 'contact-settings.php could not be saved: check its permissions in cPanel → File Manager.';
            }
            if ($problem !== '') {
                admin_flash($problem);
                admin_redirect(['view' => 'vault']);
            }
            vault_open_now($settings, $staff);
            sec_log($who, 'vault_set', true, 'Vault password chosen');
            admin_flash('Your Exam Vault password is saved, and the vault is open. It locks by itself after 30 minutes without opening an exam, and when you sign out.');
            admin_redirect(vault_take_next());
        case 'vault_unlock':
            $problem = vault_unlock($settings, $staff, (string) ($_POST['vault_password'] ?? ''));
            if ($problem !== '') {
                admin_flash($problem);
                admin_redirect(['view' => 'vault']);
            }
            admin_flash('The Exam Vault is open. It locks by itself after 30 minutes without opening an exam, and when you sign out.');
            admin_redirect(vault_take_next());
        case 'vault_lock':
            vault_lock();
            admin_flash('The Exam Vault is locked. Your vault password opens it again.');
            admin_redirect(['view' => 'vault']);
        case 'vault_change':
            $hash = vault_hash_of($settings, $staff);
            if ($hash === '') {
                admin_redirect(['view' => 'vault']);
            }
            if (vault_too_many($staff)) {
                admin_flash('Too many wrong vault passwords. Please wait an hour, or use “Forgot my vault password”.');
                admin_redirect(['view' => 'vault']);
            }
            if (!password_verify((string) ($_POST['current'] ?? ''), $hash)) {
                sec_limited('vault|' . $who, VAULT_MAX_WRONG);
                sec_log($who, 'vault_wrong', false, 'Wrong vault password (change)');
                sleep(1);
                admin_flash('The current vault password is not right. Nothing was changed.');
                admin_redirect(['view' => 'vault', '#' => 'change']);
            }
            $problem = vault_new_password_problem($settings, $staff, (string) ($_POST['new'] ?? ''), (string) ($_POST['confirm'] ?? ''));
            if ($problem === '' && !vault_save_hash($settings, $staff, (string) $_POST['new'])) {
                $problem = $staff ? 'The vault password could not be saved just now. Please try again later.'
                                  : 'contact-settings.php could not be saved: check its permissions in cPanel → File Manager.';
            }
            if ($problem !== '') {
                admin_flash($problem);
                admin_redirect(['view' => 'vault', '#' => 'change']);
            }
            vault_open_now($settings, $staff);
            sec_log($who, 'vault_set', true, 'Vault password changed');
            admin_flash('Your vault password was changed. Use the new one from now on.');
            admin_redirect(['view' => 'vault']);
        case 'vault_forgot':
            $problem = vault_code_send($settings, $staff);
            admin_flash($problem !== '' ? $problem : 'A 6-digit code was emailed to ' . sec_mask_email(vault_email_for($settings, $staff)) .
                                                     '. Type it below with your new vault password (it works for 10 minutes).');
            admin_redirect(['view' => 'vault', '#' => 'forgot']);
        case 'vault_code':
            $problem = vault_code_reset($settings, $staff, (string) ($_POST['code'] ?? ''), (string) ($_POST['new'] ?? ''), (string) ($_POST['confirm'] ?? ''));
            if ($problem !== '') {
                admin_flash($problem);
                admin_redirect(['view' => 'vault', '#' => 'forgot']);
            }
            admin_flash('Your new vault password is saved, and the vault is open.');
            admin_redirect(vault_take_next());
        case 'vault_clear':        // the main admin or a System admin clears a teacher's vault password
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $target = $email !== '' ? staff_get($email) : null;
            if (!$target || ($staff && strtolower($staff['email']) === $email)) {
                admin_flash(!$target ? 'That teacher is no longer in the list.' : 'Use “Forgot my vault password” for your own.');
                admin_redirect(['view' => 'vault', '#' => 'teachers']);
            }
            $done = vault_clear_staff($email);
            sec_log($who, 'vault_reset', true, 'Cleared the vault password of ' . $email);
            admin_flash($done ? 'The vault password of ' . $target['name'] . ' was cleared: they choose a new one (with their sign-in password) the next time they open their exams.'
                              : $target['name'] . ' had no vault password yet.');
            admin_redirect(['view' => 'vault', '#' => 'teachers']);
        case 'exam_owner':         // hands an exam to a teacher (or back to the main admin)
            $id = (int) ($_POST['exam'] ?? 0);
            $owner = strtolower(trim((string) ($_POST['owner'] ?? '')));
            $choices = admin_vault_owner_choices();
            if (exam_viewer() !== null || !isset($choices[$owner])) {
                admin_flash('Please choose who the exam belongs to.');
                admin_redirect(['view' => 'exam', 'id' => $id]);
            }
            $saved = exam_change($id, function ($exam) use ($owner) {
                $exam['owner'] = $owner;
                return $exam;
            });
            if ($saved) {
                sec_log($who, 'exam_owner', true, 'Exam #' . $id . ' given to ' . ($owner === '' ? 'the main admin' : $owner));
            }
            admin_flash($saved ? 'The exam now belongs to ' . $choices[$owner] . '. Only they and the admins can open it.' : 'That exam no longer exists.');
            admin_redirect($saved ? ['view' => 'exam', 'id' => $id] : ['view' => 'exams']);
    }
}

/* The "Who owns this exam" box on an exam's page: the main admin and System admins hand it to a teacher. */
function admin_vault_owner_box($exam, $csrf) {
    if (empty($exam['id'])) {
        return;
    }
    $choices = admin_vault_owner_choices();
    $owner = strtolower((string) ($exam['owner'] ?? ''));
    $label = $choices[$owner] ?? $owner . ' (no longer a teacher)';
    if (exam_viewer() !== null) {
        echo '<p class="small muted vault-owner">🔐 Exam Vault: this exam is yours. Only you and the admin can open it.</p>';
        return;
    }
    if (!isset($choices[$owner])) {
        $choices[$owner] = $label;
    }
    echo '<form method="post" action="admin.php" class="vault-owner card-soft">',
         '<input type="hidden" name="csrf" value="', h($csrf), '"><input type="hidden" name="exam" value="', (int) $exam['id'], '">',
         '<label for="exam-owner"><strong>🔐 Who owns this exam</strong> <span class="small muted">(Exam Vault: only the owner and the admins can open it)</span></label>',
         '<span class="vault-owner-row"><select id="exam-owner" name="owner">';
    foreach ($choices as $email => $name) {
        echo '<option value="', h($email), '"', $email === $owner ? ' selected' : '', '>', h($name), '</option>';
    }
    echo '</select> <button class="btn btn-ghost btn-sm" name="action" value="exam_owner">Give the exam</button></span></form>';
}

function admin_vault_render($csrf, $settings) {
    $staff = $GLOBALS['admin_staff'] ?? null;
    $on = vault_on($settings);
    $hash = vault_hash_of($settings, $staff);
    $open = $on && vault_is_open($settings, $staff);
    $codeWaiting = vault_code_waiting($staff);
    $seesAll = exam_viewer() === null;
    $mail = vault_email_for($settings, $staff);
    $hidden = '<input type="hidden" name="csrf" value="' . h($csrf) . '">';
    try {
        $exams = exams_visible();
    } catch (DbUnavailable | PDOException $e) {
        $exams = [];
    }
    ?>
        <div class="grid grid-2 admin-section-first vault-page">
          <div class="card vault-card">
            <?php if (!$on): ?>
              <h2>🔓 The vault password is turned off</h2>
              <p>Exams are still kept apart: <?= $seesAll ? 'each teacher opens only the exams they made; you open every exam.' : 'you open only the exams you made.' ?></p>
              <p class="muted small"><?= $staff ? 'The website owner turned the vault password off in Add-ons.' : 'Turn it on again in <a href="admin.php?view=addons">Administrator → Addons</a> (“Exam Vault password”).' ?></p>
            <?php elseif ($hash === ''): ?>
              <h2>🔐 Choose your vault password</h2>
              <p class="muted small">Your exams, results and reports open only with this second password. Make it different from your
                sign-in password, and do not tell anyone. It locks again by itself after 30 minutes without use, and when you sign out.</p>
              <form method="post" action="admin.php" autocomplete="off">
                <?= $hidden ?>
                <div class="field"><label for="v-signin">Your sign-in password <span class="small muted">(to show it is you)</span></label>
                  <input type="password" id="v-signin" name="signin" required autocomplete="current-password"></div>
                <div class="field"><label for="v-new">New vault password (at least <?= VAULT_MIN_LENGTH ?> characters)</label>
                  <input type="password" id="v-new" name="new" required minlength="<?= VAULT_MIN_LENGTH ?>" maxlength="200" autocomplete="new-password"></div>
                <div class="field"><label for="v-conf">Vault password again</label>
                  <input type="password" id="v-conf" name="confirm" required minlength="<?= VAULT_MIN_LENGTH ?>" maxlength="200" autocomplete="new-password"></div>
                <button class="btn btn-primary" name="action" value="vault_create">Save and open the vault</button>
              </form>
            <?php elseif (!$open): ?>
              <h2>🔒 The Exam Vault is locked</h2>
              <p class="muted small">Type your vault password to open your exams, results and reports.</p>
              <form method="post" action="admin.php" autocomplete="off">
                <?= $hidden ?>
                <div class="field"><label for="v-pass">Vault password</label>
                  <input type="password" id="v-pass" name="vault_password" required autofocus autocomplete="off"></div>
                <button class="btn btn-primary" name="action" value="vault_unlock">Open the vault</button>
              </form>
            <?php else: ?>
              <h2>🔓 The Exam Vault is open</h2>
              <p>You can open <?= $seesAll ? 'every exam' : 'your exams' ?>, results and reports. It locks by itself after 30 minutes without use, and when you sign out.</p>
              <div class="vault-actions"><a class="btn btn-primary" href="admin.php?view=exams">Open <?= $seesAll ? 'the exams' : 'my exams' ?></a>
                <form method="post" action="admin.php"><?= $hidden ?><button class="btn btn-ghost" name="action" value="vault_lock">🔒 Lock now</button></form></div>
            <?php endif; ?>
          </div>

          <div class="card">
            <h2>How the Exam Vault works</h2>
            <ul class="admin-list small">
              <li><strong>Your exams are yours.</strong> An exam belongs to the person who makes it. A teacher sees and opens only their own exams,
                their results and their reports; another teacher’s exam, or the admin’s, stays closed to them, even with its link.</li>
              <li><strong>The admin opens every exam</strong>, and can give an exam to a teacher (on the exam’s page: “Who owns this exam”).</li>
              <li><strong>A second password.</strong> Everyone has their own vault password, apart from the sign-in password. Five wrong tries
                lock the vault for an hour.</li>
              <li><strong>Forgot it?</strong> A code is emailed to <?= $mail !== '' ? h(sec_mask_email($mail)) : 'your email' ?>; <?= $staff ? 'or ask the admin to clear it.' : 'or delete the line <code>vault_hash</code> in <code>contact-settings.php</code> in cPanel.' ?></li>
            </ul>
          </div>
        </div>

        <?php if ($on && $hash !== ''): ?>
        <div class="grid grid-2 admin-section">
          <?php if ($open): ?>
          <div class="card" id="change">
            <h2>Change my vault password</h2>
            <form method="post" action="admin.php" autocomplete="off">
              <?= $hidden ?>
              <div class="field"><label for="vc-cur">Current vault password</label><input type="password" id="vc-cur" name="current" required autocomplete="off"></div>
              <div class="field"><label for="vc-new">New vault password (at least <?= VAULT_MIN_LENGTH ?> characters)</label>
                <input type="password" id="vc-new" name="new" required minlength="<?= VAULT_MIN_LENGTH ?>" maxlength="200" autocomplete="new-password"></div>
              <div class="field"><label for="vc-conf">New vault password again</label>
                <input type="password" id="vc-conf" name="confirm" required minlength="<?= VAULT_MIN_LENGTH ?>" maxlength="200" autocomplete="new-password"></div>
              <button class="btn btn-primary" name="action" value="vault_change">Change vault password</button>
            </form>
          </div>
          <?php endif; ?>
          <div class="card" id="forgot">
            <h2>Forgot my vault password</h2>
            <?php if (!$codeWaiting): ?>
              <p class="muted small">We email a 6-digit code to <?= $mail !== '' ? h(sec_mask_email($mail)) : 'your email address' ?>. With it you choose a new vault password.</p>
              <form method="post" action="admin.php"><?= $hidden ?><button class="btn btn-ghost" name="action" value="vault_forgot">Email me a code</button></form>
            <?php else: ?>
              <p class="muted small">The code was emailed to <?= h(sec_mask_email($mail)) ?>. It works for 10 minutes.</p>
              <form method="post" action="admin.php" autocomplete="off">
                <?= $hidden ?>
                <div class="field"><label for="vf-code">6-digit code</label>
                  <input type="text" id="vf-code" name="code" required inputmode="numeric" maxlength="9" autocomplete="one-time-code"></div>
                <div class="field"><label for="vf-new">New vault password (at least <?= VAULT_MIN_LENGTH ?> characters)</label>
                  <input type="password" id="vf-new" name="new" required minlength="<?= VAULT_MIN_LENGTH ?>" maxlength="200" autocomplete="new-password"></div>
                <div class="field"><label for="vf-conf">New vault password again</label>
                  <input type="password" id="vf-conf" name="confirm" required minlength="<?= VAULT_MIN_LENGTH ?>" maxlength="200" autocomplete="new-password"></div>
                <button class="btn btn-primary" name="action" value="vault_code">Save the new vault password</button>
              </form>
              <form method="post" action="admin.php" style="margin-top:10px"><?= $hidden ?><button class="link-btn" name="action" value="vault_forgot">Send a new code</button></form>
            <?php endif; ?>
          </div>
        </div>
        <?php endif; ?>

<?php if ($seesAll):
    try {
        $staffList = staff_all();
        $withPassword = vault_staff_with_password();
    } catch (DbUnavailable | PDOException $e) {
        $staffList = [];
        $withPassword = [];
    }
    $byEmail = [];
    foreach ($staffList as $s) {
        $byEmail[strtolower($s['email'])] = $s;
    }
    $count = [];
    foreach ($exams as $e) {
        $count[$e['owner']] = ($count[$e['owner']] ?? 0) + 1;
    }
    ?>
        <div class="admin-section" id="teachers">
          <div class="admin-head"><h2>Who owns the exams</h2><a href="admin.php?view=teachers">Teachers →</a></div>
          <p class="muted small">Each teacher opens only their own exams. To give an exam to another teacher, open the exam and use “Who owns this exam”.
            Clearing a vault password makes that teacher choose a new one (with their sign-in password) the next time they open their exams.</p>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>Who</th><th>Exams</th><th>Vault password</th><th></th></tr></thead>
            <tbody>
              <tr><td><strong>Main admin</strong></td><td><?= (int) ($count[''] ?? 0) ?></td>
                <td><?= (string) ($settings['vault_hash'] ?? '') !== '' ? '<span class="tag tag-green">Chosen</span>' : '<span class="tag">Not yet</span>' ?></td><td></td></tr>
              <?php foreach ($staffList as $s): $em = strtolower($s['email']); ?>
              <tr><td><strong><?= h($s['name']) ?></strong><br><span class="small muted"><?= h($s['email']) ?> · <?= h(STAFF_ROLES[$s['role']][0] ?? '') ?></span></td>
                <td><?= (int) ($count[$em] ?? 0) ?><?php if (!empty($count[$em])): ?> <a class="small" href="<?= h(admin_url(['view' => 'exams', 'owner' => $em])) ?>">see</a><?php endif; ?></td>
                <td><?= isset($withPassword[$em]) ? '<span class="tag tag-green">Chosen</span>' : '<span class="tag">Not yet</span>' ?></td>
                <td class="admin-actions"><?php if (isset($withPassword[$em]) && !($staff && strtolower($staff['email']) === $em)): ?>
                  <form method="post" action="admin.php" data-confirm="Clear the vault password of <?= h($s['name']) ?>? They choose a new one the next time they open their exams.">
                    <?= $hidden ?><input type="hidden" name="email" value="<?= h($s['email']) ?>">
                    <button class="btn btn-ghost btn-sm" name="action" value="vault_clear">Clear vault password</button></form>
                <?php endif; ?></td></tr>
              <?php endforeach; ?>
              <?php foreach ($count as $owner => $n): if ($owner === '' || isset($byEmail[$owner])) { continue; } ?>
              <tr><td><?= h(admin_vault_owner_label($owner, $byEmail)) ?></td><td><?= (int) $n ?> <a class="small" href="<?= h(admin_url(['view' => 'exams', 'owner' => $owner])) ?>">see</a></td><td>–</td><td></td></tr>
              <?php endforeach; ?>
            </tbody>
          </table></div>
        </div>
<?php endif;
}
