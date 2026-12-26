<?php
/*
 * Used by admin.php: the Teacher Enterprise Module (the folder teacher_enterprise_module/) inside the website admin.
 *   - The side menu's "Teacher Enterprise" group opens the module's pages: for the main admin and System admins its
 *     admin console (teachers, question vault, question approval, locks, access permissions, exams, revenue, wallets,
 *     withdrawals, payments, commission, audit log); for teachers who make exams their teacher space (question vault,
 *     uploads, exams, access requests, revenue, wallet, withdrawals, transactions). One sign-in for both:
 *     teacher-module-bridge.php.
 *   - admin.php?view=tmsetup (the main admin and System admins): whether it is ready (the folder, a MySQL database,
 *     its tables, its secret key), "Create the tables", and its payment and payout keys.
 * Not a page of its own.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

const ADMIN_TM_FOLDER = 'teacher_enterprise_module';
const ADMIN_TM_VIEWS = ['tmsetup'];
const ADMIN_TM_SECRETS = ['rzp_key_secret', 'rzp_webhook_secret', 'pp_salt_key', 'rzpx_key_secret', 'rzpx_webhook_secret'];

/* True when the module's folder and the sign-in bridge are on the website. */
function admin_tm_present() {
    return is_file(__DIR__ . '/' . ADMIN_TM_FOLDER . '/includes/installer.php') && is_file(__DIR__ . '/teacher-module-bridge.php');
}

function admin_tm_load() {
    require_once __DIR__ . '/teacher-module-bridge.php';
    require_once __DIR__ . '/' . ADMIN_TM_FOLDER . '/includes/installer.php';
}

/* The side menu's two "Teacher Enterprise" groups (admin_menu() in admin-portal.php): one for the admins, one for teachers. */
function admin_tm_menu() {
    $page = function ($label, $path, $section) {
        return [$label, '', $path[0] === '?' ? ['view' => substr($path, 1)] : ['href' => ADMIN_TM_FOLDER . '/' . $path], $section, [], false];
    };
    return [
        ['Teacher Enterprise', '🏢', null, null, [
            $page('Set up & payment keys', '?tmsetup', 'tmadmin'),
            $page('Dashboard', 'admin/index.php', 'tmadmin'),
            $page('Teachers', 'admin/teachers.php', 'tmadmin'),
            $page('Question vault', 'admin/question-vault.php', 'tmadmin'),
            $page('Question approval', 'admin/question-approval.php', 'tmadmin'),
            $page('Lock manager', 'admin/question-lock-manager.php', 'tmadmin'),
            $page('Access permissions', 'admin/access-permissions.php', 'tmadmin'),
            $page('Exams', 'admin/exam-management.php', 'tmadmin'),
            $page('Revenue', 'admin/revenue-management.php', 'tmadmin'),
            $page('Wallets', 'admin/wallet-management.php', 'tmadmin'),
            $page('Withdrawals', 'admin/withdrawal-requests.php', 'tmadmin'),
            $page('Payments', 'admin/payment-management.php', 'tmadmin'),
            $page('Commission settings', 'admin/commission-settings.php', 'tmadmin'),
            $page('Audit logs', 'admin/audit-logs.php', 'tmadmin'),
        ], false],
        ['Teacher Enterprise', '🏢', null, null, [
            $page('Dashboard', 'teacher/index.php', 'tmteacher'),
            $page('My question vault', 'teacher/question-vault.php', 'tmteacher'),
            $page('Upload questions', 'teacher/upload-questions.php', 'tmteacher'),
            $page('My exams', 'teacher/my-exams.php', 'tmteacher'),
            $page('Access requests', 'teacher/access-requests.php', 'tmteacher'),
            $page('Revenue', 'teacher/revenue-dashboard.php', 'tmteacher'),
            $page('My wallet', 'teacher/my-wallet.php', 'tmteacher'),
            $page('Withdraw money', 'teacher/withdraw.php', 'tmteacher'),
            $page('Transactions', 'teacher/transactions.php', 'tmteacher'),
        ], false],
    ];
}

/* admin_can() for the two groups: the admins see the admin console; teachers who may make exams see the teacher space. */
function admin_tm_can($section, $staff, $present = null) {
    if (!($present ?? admin_tm_present())) {
        return false;
    }
    if ($section === 'tmadmin') {
        return !$staff || $staff['role'] === 'admin';
    }
    return $staff && $staff['role'] !== 'admin' && in_array('exams', (array) $staff['permissions'], true);
}

function admin_tm_titles() {
    return ['tmsetup' => ['🏢 Teacher Enterprise: set up', 'Teachers’ private question vaults, question approval and locks, exams students pay for, each teacher’s share in a wallet, withdrawals and a sealed audit log. Its pages are in the menu under Teacher Enterprise.']];
}

/* Where things stand: the folder, the database, the tables, the secret key, and a few numbers. */
function admin_tm_state() {
    $s = ['folder' => admin_tm_present(), 'mysql' => false, 'db' => '', 'error' => '', 'tables' => 0, 'triggers' => 0,
          'installed' => false, 'protected' => false, 'key' => false, 'counts' => []];
    if (!$s['folder']) {
        return $s;
    }
    admin_tm_load();
    $cfg = db_config();
    $s['db'] = db_describe($cfg);
    $s['mysql'] = $cfg['driver'] === 'mysql';
    $dir = contact_storage_dir();
    $s['key'] = $dir && is_file($dir . '/' . SCO_TM_KEY_FILE);
    if ($s['mysql']) {
        try {
            $s = array_merge($s, tm_install_status(db()));
            if ($s['installed']) {
                $count = function ($sql) { return (int) db()->query($sql)->fetchColumn(); };
                $s['counts'] = [
                    'Teachers waiting for approval' => [$count("SELECT COUNT(*) FROM tm_teacher_profiles WHERE status = 'pending'"), 'admin/teachers.php?status=pending'],
                    'Questions waiting for approval' => [$count("SELECT COUNT(*) FROM tm_questions WHERE status = 'pending' AND deleted_at IS NULL"), 'admin/question-approval.php'],
                    'Exams waiting for approval' => [$count("SELECT COUNT(*) FROM tm_teacher_exams WHERE status = 'pending' AND deleted_at IS NULL"), 'admin/exam-management.php?status=pending'],
                    'UPI payments to check' => [$count("SELECT COUNT(*) FROM tm_exam_payments WHERE status = 'pending_verification'"), 'admin/payment-management.php?status=pending_verification'],
                    'Withdrawals to handle' => [$count("SELECT COUNT(*) FROM tm_withdrawal_requests WHERE status IN ('pending', 'approved', 'processing')"), 'admin/withdrawal-requests.php'],
                ];
            }
        } catch (Throwable $e) {
            $s['error'] = 'The database cannot be read just now.';
        }
    }
    return $s;
}

function admin_tm_post($action, &$settings) {
    if (!in_array($action, ['tm_install', 'tm_settings'], true)) {
        return;
    }
    if (!admin_tm_present()) {
        admin_flash('The folder teacher_enterprise_module is not on the website: upload the full website zip again.');
        admin_redirect(['view' => 'tmsetup']);
    }
    admin_tm_load();
    if ($action === 'tm_install') {
        if (db_config()['driver'] !== 'mysql') {
            admin_flash('Teacher Enterprise needs a MySQL database: connect one in Settings → Database first.');
            admin_redirect(['view' => 'tmsetup']);
        }
        try {
            $result = tm_install_schema(db(), __DIR__ . '/' . ADMIN_TM_FOLDER);
            $key = sco_tm_app_key();
            $after = tm_install_status(db());
            $text = $after['installed'] ? 'Teacher Enterprise is ready: ' . $after['tables'] . ' tables are in the database.' : 'Some tables are still missing (' . $after['tables'] . ' of ' . TM_INSTALL_TABLES . ').';
            if ($result['warnings']) {
                $text .= ' Note: the database did not allow ' . count($result['warnings']) . ' safety triggers (the extra lock that stops anyone changing wallet and audit rows directly in phpMyAdmin). Everything works without them.';
            }
            if ($key === '') {
                $text .= ' The secret key could not be saved in the private folder contact-messages: check its permissions in cPanel → File Manager.';
            }
            sec_log(sec_who($GLOBALS['admin_staff'] ?? null), 'tm_install', $after['installed'], $after['tables'] . ' tables, ' . $after['triggers'] . ' triggers');
            admin_flash($text);
        } catch (Throwable $e) {
            admin_flash('The tables could not be made: ' . form_one_line($e->getMessage(), 300));
        }
        admin_redirect(['view' => 'tmsetup']);
    }
    // tm_settings: payment and payout keys. A secret left empty keeps the saved one; "Remove" clears a gateway.
    $old = sco_tm_saved_settings();
    $new = [];
    $text = function ($key, $max, $pattern = null) use (&$new) {
        $value = form_one_line($_POST[$key] ?? '', $max);
        if ($value !== '' && $pattern !== null && !preg_match($pattern, $value)) {
            return false;
        }
        $new[$key] = $value;
        return true;
    };
    $ok = $text('upi_vpa', 100, '/^[A-Za-z0-9._-]{2,256}@[A-Za-z]{2,64}$/') && $text('upi_name', 60)
        && $text('rzp_key_id', 100, '/^[A-Za-z0-9_]{6,100}$/') && $text('pp_merchant_id', 100, '/^[A-Za-z0-9_-]{4,100}$/')
        && $text('pp_salt_index', 3, '/^[0-9]{1,3}$/') && $text('rzpx_key_id', 100, '/^[A-Za-z0-9_]{6,100}$/')
        && $text('rzpx_account', 30, '/^[0-9]{5,30}$/');
    if (!$ok) {
        admin_flash('Please check what you typed: a UPI ID looks like name@bank, key IDs have only letters, numbers and _, and the account number only digits.');
        admin_redirect(['view' => 'tmsetup', '#' => 'keys']);
    }
    foreach (ADMIN_TM_SECRETS as $key) {
        $typed = trim((string) ($_POST[$key] ?? ''));
        $new[$key] = $typed !== '' ? substr(preg_replace('/\s+/', '', $typed), 0, 200) : (string) ($old[$key] ?? '');
    }
    foreach (['rzp' => ['rzp_key_id', 'rzp_key_secret', 'rzp_webhook_secret'], 'pp' => ['pp_merchant_id', 'pp_salt_key', 'pp_salt_index'],
              'rzpx' => ['rzpx_key_id', 'rzpx_key_secret', 'rzpx_account', 'rzpx_webhook_secret']] as $gateway => $keys) {
        if (!empty($_POST['clear_' . $gateway])) {
            foreach ($keys as $key) {
                $new[$key] = '';
            }
        }
    }
    $new['payout_provider'] = ($_POST['payout_provider'] ?? '') === 'razorpayx' ? 'razorpayx' : 'manual';
    $new['mail'] = !empty($_POST['mail']) ? '1' : '';
    if (sco_tm_save_settings($new)) {
        sec_log(sec_who($GLOBALS['admin_staff'] ?? null), 'tm_settings', true, 'Teacher Enterprise payment keys saved');
        admin_flash('Saved. Teacher Enterprise uses these keys from now on.');
    } else {
        admin_flash('The keys could not be saved in the private folder contact-messages: check its permissions in cPanel → File Manager.');
    }
    admin_redirect(['view' => 'tmsetup', '#' => 'keys']);
}

function admin_tm_render($csrf, $settings) {
    $s = admin_tm_state();
    $hidden = '<input type="hidden" name="csrf" value="' . h($csrf) . '">';
    $mark = function ($good, $yes, $no) { return $good ? '<span class="admin-ok">✅ ' . h($yes) . '</span>' : '<span class="admin-warn">⚠️ ' . h($no) . '</span>'; };
    if (!$s['folder']) {
        echo '<div class="card admin-section-first"><p class="notice admin-error">The folder <code>teacher_enterprise_module</code> is not on the website. Upload the full website zip again (it brings the folder and the file teacher-module-bridge.php).</p></div>';
        return;
    }
    $saved = sco_tm_saved_settings();
    $site = sco_tm_site_settings();
    $host = 'https://' . form_site_host()[0];
    $base = $host . '/' . ADMIN_TM_FOLDER;
    $have = function ($key) use ($saved) { return ($saved[$key] ?? '') !== ''; };
    $ready = $s['mysql'] && $s['installed'] && $s['key'];
    ?>
        <div class="card admin-section-first">
          <h2>Is it ready?</h2>
          <ul class="tm-checks">
            <li><?= $mark(true, 'The module is on the website (teacher_enterprise_module).', '') ?></li>
            <li><?= $mark($s['mysql'], 'Database: ' . $s['db'] . '.', 'It needs a MySQL database; the website now uses ' . $s['db'] . '.') ?>
              <?php if (!$s['mysql']): ?> <a href="admin.php?view=settings#database">Connect MySQL in Settings → Database</a><?php endif; ?></li>
            <?php if ($s['mysql']): ?>
            <li><?= $mark($s['installed'], 'Its tables are made (' . $s['tables'] . ').', 'Its tables are not made yet (' . $s['tables'] . ' of ' . TM_INSTALL_TABLES . '): press “Create the tables”.') ?></li>
            <li><?= $s['protected'] ? '<span class="admin-ok">✅ Wallet and audit rows are locked against direct changes (database triggers).</span>' : '<span class="muted">ℹ️ Database triggers: ' . (int) $s['triggers'] . ' of ' . TM_INSTALL_TRIGGERS . ' (optional extra lock; some hosts do not allow them).</span>' ?></li>
            <?php endif; ?>
            <li><?= $mark($s['key'], 'Its secret key is in the private folder (contact-messages/teacher-module-key.php). Keep that file in your backups.', 'Its secret key is made when you press “Create the tables”.') ?></li>
          </ul>
          <?php if ($s['error'] !== ''): ?><p class="notice admin-error"><?= h($s['error']) ?></p><?php endif; ?>
          <?php if ($s['mysql']): ?>
          <form method="post" action="admin.php"><?= $hidden ?>
            <button class="btn btn-primary" name="action" value="tm_install"><?= $s['installed'] ? 'Check and repair the tables' : 'Create the tables' ?></button>
            <span class="muted small">Only tables whose names start with tm_ are made. The website’s own tables are not touched. Safe to press again.</span>
          </form>
          <?php endif; ?>
        </div>

        <?php if ($ready): ?>
        <div class="grid grid-4 admin-stats">
          <?php foreach ($s['counts'] as $label => $c): ?>
          <a class="card stat" href="<?= h(ADMIN_TM_FOLDER . '/' . $c[1]) ?>"><span class="admin-num<?= $c[0] ? ' admin-warn' : '' ?>"><?= (int) $c[0] ?></span><?= h($label) ?></a>
          <?php endforeach; ?>
        </div>
        <div class="card">
          <h2>How it works</h2>
          <ol>
            <li><strong>Admins</strong> (you and System admins) open every Teacher Enterprise page from the menu. You stay signed in: there is no second password.</li>
            <li><strong>Teachers</strong>: add them in <a href="admin.php?view=teachers">Teacher</a> with a role that may make exams. They sign in at <code>/admin.html</code> as usual and find <em>Teacher Enterprise</em> in their menu. The first time, approve them in <a href="<?= h(ADMIN_TM_FOLDER . '/admin/teachers.php?status=pending') ?>">Teacher Enterprise → Teachers</a>.</li>
            <li>A teacher’s questions are private: other teachers see none of them; you see and open all. Teachers ask for access to each other’s questions; you approve, lock or unlock.</li>
            <li><strong>Students</strong> signed in on the website open <a href="<?= h(ADMIN_TM_FOLDER . '/student/index.php') ?>"><?= h('/' . ADMIN_TM_FOLDER . '/student/index.php') ?></a> to buy and take the teachers’ exams. The teacher’s share of each fee (30% unless you change it in Commission settings) goes into their wallet; they ask for a withdrawal and you approve and pay it.</li>
          </ol>
        </div>
        <?php endif; ?>

        <div class="card" id="keys">
          <h2>Payment and payout keys</h2>
          <p class="muted">How students pay for Teacher Enterprise exams, and how teachers are paid. Keys are kept in the private folder, never shown again here. Leave a key empty to keep the saved one.</p>
          <ul class="tm-checks">
            <li><?= $mark(($saved['upi_vpa'] ?? '') !== '' || $site['upi_id'] !== '', 'UPI payment (the student pays by UPI and types the UTR; you check it in Payments).', 'UPI payment: type a UPI ID below or in Shop → Payment settings.') ?></li>
            <li><?= $mark($have('rzp_key_id') && $have('rzp_key_secret') && $have('rzp_webhook_secret'), 'Razorpay is ready.', 'Razorpay: not set up (optional).') ?></li>
            <li><?= $mark($have('pp_merchant_id') && $have('pp_salt_key'), 'PhonePe is ready.', 'PhonePe: not set up (optional).') ?></li>
            <li><?= ($saved['payout_provider'] ?? 'manual') === 'razorpayx'
                    ? $mark($have('rzpx_key_id') && $have('rzpx_key_secret') && $have('rzpx_account') && $have('rzpx_webhook_secret'), 'Withdrawals are paid automatically by RazorpayX.', 'RazorpayX payouts need all four RazorpayX values.')
                    : '<span class="admin-ok">✅ Withdrawals: you send the money by UPI or bank transfer and confirm it with the UTR.</span>' ?></li>
          </ul>
          <form method="post" action="admin.php" autocomplete="off"><?= $hidden ?>
            <fieldset class="admin-fieldset"><legend>UPI (manual check)</legend>
              <div class="field"><label for="tm-upi">UPI ID students pay to</label><input type="text" id="tm-upi" name="upi_vpa" maxlength="100" value="<?= h($saved['upi_vpa'] ?? '') ?>" placeholder="<?= h($site['upi_id'] !== '' ? $site['upi_id'] . ' (the website’s, from Shop)' : 'name@bank') ?>"></div>
              <div class="field"><label for="tm-upi-name">Name shown to the student</label><input type="text" id="tm-upi-name" name="upi_name" maxlength="60" value="<?= h($saved['upi_name'] ?? '') ?>" placeholder="<?= h($site['upi_name']) ?>"></div>
            </fieldset>
            <fieldset class="admin-fieldset"><legend>Razorpay (online payment)</legend>
              <div class="field"><label for="tm-rzp-id">Key ID</label><input type="text" id="tm-rzp-id" name="rzp_key_id" maxlength="100" value="<?= h($saved['rzp_key_id'] ?? '') ?>" placeholder="rzp_live_…"></div>
              <div class="field"><label for="tm-rzp-secret">Key secret <?= $have('rzp_key_secret') ? '(saved)' : '' ?></label><input type="password" id="tm-rzp-secret" name="rzp_key_secret" maxlength="200"></div>
              <div class="field"><label for="tm-rzp-wh">Webhook secret <?= $have('rzp_webhook_secret') ? '(saved)' : '' ?></label><input type="password" id="tm-rzp-wh" name="rzp_webhook_secret" maxlength="200"></div>
              <p class="small muted">In the Razorpay dashboard → Webhooks, add <code><?= h($base . '/api/payment-api.php?action=webhook_razorpay') ?></code> with the events payment.captured, order.paid, payment.failed and refund.processed, and the same webhook secret.</p>
              <div class="field field-check"><label><input type="checkbox" name="clear_rzp" value="1"> Remove the saved Razorpay keys</label></div>
            </fieldset>
            <fieldset class="admin-fieldset"><legend>PhonePe</legend>
              <div class="field"><label for="tm-pp-id">Merchant ID</label><input type="text" id="tm-pp-id" name="pp_merchant_id" maxlength="100" value="<?= h($saved['pp_merchant_id'] ?? '') ?>"></div>
              <div class="field"><label for="tm-pp-salt">Salt key <?= $have('pp_salt_key') ? '(saved)' : '' ?></label><input type="password" id="tm-pp-salt" name="pp_salt_key" maxlength="200"></div>
              <div class="field"><label for="tm-pp-idx">Salt index</label><input type="text" id="tm-pp-idx" name="pp_salt_index" maxlength="3" value="<?= h($saved['pp_salt_index'] ?? '') ?>" placeholder="1"></div>
              <div class="field field-check"><label><input type="checkbox" name="clear_pp" value="1"> Remove the saved PhonePe keys</label></div>
            </fieldset>
            <fieldset class="admin-fieldset"><legend>Paying teachers</legend>
              <div class="field"><label for="tm-payout">How withdrawals are paid</label>
                <select id="tm-payout" name="payout_provider">
                  <option value="manual"<?= ($saved['payout_provider'] ?? 'manual') !== 'razorpayx' ? ' selected' : '' ?>>I send the money myself (UPI / bank) and confirm with the UTR</option>
                  <option value="razorpayx"<?= ($saved['payout_provider'] ?? '') === 'razorpayx' ? ' selected' : '' ?>>Automatically with RazorpayX Payouts</option>
                </select></div>
              <div class="field"><label for="tm-x-id">RazorpayX key ID</label><input type="text" id="tm-x-id" name="rzpx_key_id" maxlength="100" value="<?= h($saved['rzpx_key_id'] ?? '') ?>"></div>
              <div class="field"><label for="tm-x-secret">RazorpayX key secret <?= $have('rzpx_key_secret') ? '(saved)' : '' ?></label><input type="password" id="tm-x-secret" name="rzpx_key_secret" maxlength="200"></div>
              <div class="field"><label for="tm-x-acc">RazorpayX account number</label><input type="text" id="tm-x-acc" name="rzpx_account" maxlength="30" inputmode="numeric" value="<?= h($saved['rzpx_account'] ?? '') ?>"></div>
              <div class="field"><label for="tm-x-wh">RazorpayX webhook secret <?= $have('rzpx_webhook_secret') ? '(saved)' : '' ?></label><input type="password" id="tm-x-wh" name="rzpx_webhook_secret" maxlength="200"></div>
              <p class="small muted">RazorpayX webhook: <code><?= h($base . '/api/payment-api.php?action=webhook_razorpayx') ?></code> (payout.processed, payout.failed, payout.rejected, payout.reversed).</p>
              <div class="field field-check"><label><input type="checkbox" name="clear_rzpx" value="1"> Remove the saved RazorpayX keys</label></div>
            </fieldset>
            <div class="field field-check"><label><input type="checkbox" name="mail" value="1"<?= ($saved['mail'] ?? '') === '1' ? ' checked' : '' ?>> Email me Teacher Enterprise notices (new teachers, withdrawals) at <?= h($site['to'] !== '' ? explode(',', $site['to'])[0] : 'the address for form emails') ?></label></div>
            <p><button class="btn btn-primary" name="action" value="tm_settings">Save</button></p>
          </form>
        </div>
<?php
}
