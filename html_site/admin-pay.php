<?php
/*
 * Used by admin.php: the wallet and online payment add-ons (pay-store.php).
 *   Wallet           every student's balance, the money in all wallets, every change; add or take money
 *                    (cash paid at the office, a prize, a correction); the wallet's settings
 *   Online payment   the Instamojo keys and Private Salt, "online only", a test of the keys, the payments made
 *                    online and those still open
 *   PhonePe          the same for PhonePe (phonepe-store.php)
 *   Auto check       the automatic transaction check: on/off, how often, the last run, "Check everything now",
 *                    the cron command, and its log (refund-store.php)
 *   Refunds          refunds & returns: the settings, requests waiting, refunds to pay back by hand, bank refunds
 *                    that failed, every refund made, and cancelling an exam with its fees
 * Refunds of single orders are also on the orders, in Shop (admin-shop.php: shop_refund). Not a page of its own.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/shop-store.php';

const ADMIN_PAY_VIEWS = ['wallet', 'gateway', 'phonepe', 'autocheck', 'refunds'];
const ADMIN_PAY_ADDONS = ['wallet' => 'wallet', 'gateway' => 'gateway', 'phonepe' => 'phonepe', 'automation' => 'automation'];   // add-on → its admin page

function admin_pay_titles() {
    return [
        'wallet' => ['Wallet', 'Students add money once and pay exam fees and shop items from it in one tap. Add or take money here: cash paid at the office, a prize, a correction.'],
        'gateway' => ['Online payment (Instamojo)', 'Instamojo: buyers pay by UPI, card, net banking or a wallet app on Instamojo’s page, and the exam or download unlocks by itself as soon as the money arrives.'],
        'phonepe' => ['PhonePe payment', 'PhonePe: buyers pay by UPI, card or net banking on PhonePe’s page, and the exam or download unlocks by itself as soon as PhonePe confirms the money.'],
        'autocheck' => ['Auto transaction check', 'Every few minutes the website checks every online payment, refund and cancelled exam by itself, and fixes what it can.'],
        'refunds' => ['Refunds & returns', 'Money given back: for a cancelled exam, a download that does not work, or a payment made twice. Most go back by themselves.'],
    ];
}

/* "250", "250.50", "₹ 1,000" → paise; null when it is not an amount. */
function admin_pay_paise($text) {
    $t = trim(str_replace([',', '₹', ' ', 'Rs.', 'Rs'], '', (string) $text));
    return preg_match('/^\d{1,7}(\.\d{1,2})?$/', $t) ? (int) round((float) $t * 100) : null;
}

function admin_pay_rupees_field($paise) {
    return rtrim(rtrim(number_format($paise / 100, 2, '.', ''), '0'), '.');
}

/* ------------------------------------------------------------------ actions ---- */

function admin_pay_post($action, $settings) {
    switch ($action) {
        case 'addon_switch':                      // an add-on turned on (or off) from its own page
            $key = is_string($_POST['addon'] ?? null) ? $_POST['addon'] : '';
            if (isset(ADMIN_PAY_ADDONS[$key])) {
                $settings['addon_' . $key] = empty($_POST['on']) ? '0' : '1';
                admin_flash(tools_save_settings($settings) ? ADDONS[$key][0] . (empty($_POST['on']) ? ' is off.' : ' is on.')
                                                           : 'contact-settings.php could not be saved: check its permissions in cPanel → File Manager.');
            }
            admin_redirect(['view' => ADMIN_PAY_ADDONS[$key] ?? 'addons']);
            return;

        case 'wallet_adjust':
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $paise = admin_pay_paise($_POST['amount'] ?? '');
            if ($paise === null || $paise === 0) {
                admin_flash('Type the amount in rupees, for example 100.');
            } else {
                $paise = ($_POST['dir'] ?? 'add') === 'take' ? -$paise : $paise;
                list(, $message) = wallet_adjust($settings, $email, $paise, (string) ($_POST['note'] ?? ''), admin_sender_name($settings));
                admin_flash($message);
            }
            admin_redirect(['view' => 'wallet', 'q' => $email, '#' => 'history']);
            return;

        case 'wallet_settings':
            $min = admin_pay_paise($_POST['wallet_min'] ?? '');
            $max = admin_pay_paise($_POST['wallet_max'] ?? '');
            $cap = admin_pay_paise($_POST['wallet_cap'] ?? '');
            if (!$min || !$max || !$cap || $min > $max || $max > $cap) {
                admin_flash('Please check the amounts: the smallest top-up ≤ the biggest top-up ≤ the most a wallet may hold, each at least ₹1. Nothing was saved.');
                admin_redirect(['view' => 'wallet', '#' => 'wallet-settings']);
            }
            $settings['wallet_min'] = admin_pay_rupees_field($min);
            $settings['wallet_max'] = admin_pay_rupees_field($max);
            $settings['wallet_cap'] = admin_pay_rupees_field($cap);
            $settings['wallet_topup'] = empty($_POST['wallet_topup']) ? '0' : '1';
            admin_flash(tools_save_settings($settings) ? 'Saved.' : 'contact-settings.php could not be saved: check its permissions in cPanel → File Manager.');
            admin_redirect(['view' => 'wallet', '#' => 'wallet-settings']);
            return;

        case 'gw_save':
            $id = trim((string) ($_POST['gw_client_id'] ?? ''));
            if ($id !== '' && !gw_valid_key_id($id)) {
                admin_flash('The Client ID does not look right: copy it from Instamojo dashboard → API & Plugins → Generate credentials. Nothing was saved.');
                admin_redirect(['view' => 'gateway', '#' => 'keys']);
            }
            $secret = trim((string) ($_POST['gw_client_secret'] ?? ''));
            $salt = trim((string) ($_POST['gw_salt'] ?? ''));
            if (preg_match('/\s/', $secret . $salt) || strlen($secret) > 200 || strlen($salt) > 100) {
                admin_flash('A secret or salt has no spaces and is at most 200 letters long. Nothing was saved.');
                admin_redirect(['view' => 'gateway', '#' => 'keys']);
            }
            $mode = ($_POST['gw_mode'] ?? '') === 'live' ? 'live' : 'test';
            $changedKey = $id !== ($settings['gw_client_id'] ?? '') || $mode !== gw_mode($settings);
            $settings['gw_client_id'] = $id;
            $settings['gw_mode'] = $mode;
            if ($secret !== '' || $id === '' || !empty($_POST['gw_secret_clear'])) {
                $settings['gw_client_secret'] = $id === '' || !empty($_POST['gw_secret_clear']) ? '' : $secret;
            } elseif ($changedKey && ($settings['gw_client_secret'] ?? '') !== '') {
                admin_flash('You changed the Client ID or the mode: paste the Client Secret that goes with it too (test and live have their own). Nothing was saved.');
                admin_redirect(['view' => 'gateway', '#' => 'keys']);
            }
            if ($salt !== '' || !empty($_POST['gw_salt_clear'])) {
                $settings['gw_salt'] = !empty($_POST['gw_salt_clear']) ? '' : $salt;
            }
            $settings['gw_only'] = empty($_POST['gw_only']) ? '0' : '1';
            $settings['gw_mail'] = empty($_POST['gw_mail']) ? '0' : '1';
            if (!tools_save_settings($settings)) {
                admin_flash('contact-settings.php could not be saved: check its permissions in cPanel → File Manager.');
            } elseif ($settings['gw_client_id'] !== '' && ($settings['gw_client_secret'] ?? '') !== '' && function_exists('curl_init')) {
                list($ok, $message) = gw_test($settings);
                admin_flash('Saved. ' . ($ok ? '✓ ' : '⚠ ') . $message);
            } else {
                admin_flash('Saved.' . ($settings['gw_client_id'] === '' ? ' Without keys, buyers cannot pay online.' : ''));
            }
            admin_redirect(['view' => 'gateway', '#' => 'keys']);
            return;

        case 'gw_test':
            list($ok, $message) = gw_test($settings);
            admin_flash(($ok ? '✓ ' : '⚠ ') . $message);
            admin_redirect(['view' => 'gateway']);
            return;

        case 'pp_save':
            $id = trim((string) ($_POST['pp_client_id'] ?? ''));
            if ($id !== '' && !pp_valid_client_id($id)) {
                admin_flash('The Client ID does not look right: copy it from PhonePe Business dashboard → Developer Settings → API Keys. Nothing was saved.');
                admin_redirect(['view' => 'phonepe', '#' => 'keys']);
            }
            $secret = trim((string) ($_POST['pp_client_secret'] ?? ''));
            $version = trim((string) ($_POST['pp_client_version'] ?? '1'));
            $user = trim((string) ($_POST['pp_hook_user'] ?? ''));
            $pass = (string) ($_POST['pp_hook_pass'] ?? '');
            if (preg_match('/\s/', $secret . $user . $pass) || strlen($secret) > 200 || !preg_match('/^\d{1,4}$/', $version) || strlen($user) > 100 || strlen($pass) > 100
                || ($user !== '' && !preg_match('/^[A-Za-z0-9_.@\-]+$/', $user))) {
                admin_flash('Check the keys: no spaces, the Client Version is a number (usually 1), the webhook username has only letters, digits and . _ - @. Nothing was saved.');
                admin_redirect(['view' => 'phonepe', '#' => 'keys']);
            }
            $mode = ($_POST['pp_mode'] ?? '') === 'live' ? 'live' : 'test';
            $changedKey = $id !== ($settings['pp_client_id'] ?? '') || $mode !== pp_mode($settings);
            $settings['pp_client_id'] = $id;
            $settings['pp_mode'] = $mode;
            $settings['pp_client_version'] = $version;
            if ($secret !== '' || $id === '' || !empty($_POST['pp_secret_clear'])) {
                $settings['pp_client_secret'] = $id === '' || !empty($_POST['pp_secret_clear']) ? '' : $secret;
            } elseif ($changedKey && ($settings['pp_client_secret'] ?? '') !== '') {
                admin_flash('You changed the Client ID or the mode: paste the Client Secret that goes with it too (test and live have their own). Nothing was saved.');
                admin_redirect(['view' => 'phonepe', '#' => 'keys']);
            }
            $settings['pp_hook_user'] = $user;
            if ($pass !== '' || $user === '' || !empty($_POST['pp_pass_clear'])) {
                $settings['pp_hook_pass'] = $user === '' || !empty($_POST['pp_pass_clear']) ? '' : $pass;
            }
            $settings['gw_only'] = empty($_POST['gw_only']) ? '0' : '1';
            if (!tools_save_settings($settings)) {
                admin_flash('contact-settings.php could not be saved: check its permissions in cPanel → File Manager.');
            } elseif ($settings['pp_client_id'] !== '' && ($settings['pp_client_secret'] ?? '') !== '' && function_exists('curl_init')) {
                list($ok, $message) = pp_test($settings);
                admin_flash('Saved. ' . ($ok ? '✓ ' : '⚠ ') . $message);
            } else {
                admin_flash('Saved.' . ($settings['pp_client_id'] === '' ? ' Without keys, buyers cannot pay with PhonePe.' : ''));
            }
            admin_redirect(['view' => 'phonepe', '#' => 'keys']);
            return;

        case 'pp_test':
            list($ok, $message) = pp_test($settings);
            admin_flash(($ok ? '✓ ' : '⚠ ') . $message);
            admin_redirect(['view' => 'phonepe']);
            return;

        case 'pp_sync':
            if (!pp_on($settings)) {
                admin_flash(pp_ready($settings)[1]);
            } else {
                $paid = pp_sync_open($settings, 30);
                admin_flash('Asked PhonePe about the open payments: ' . ($paid ? $paid . ' were paid and are unlocked now.' : 'none was paid yet.'));
            }
            admin_redirect(['view' => 'phonepe', '#' => 'open']);
            return;

        case 'ac_save':
            $every = (int) ($_POST['ac_every'] ?? 5);
            $settings['ac_on'] = empty($_POST['ac_on']) ? '0' : '1';
            $settings['ac_every'] = (string) (in_array($every, AC_EVERY_MINUTES, true) ? $every : 5);
            $settings['ac_mail'] = empty($_POST['ac_mail']) ? '0' : '1';
            $settings['ac_dupe'] = empty($_POST['ac_dupe']) ? '0' : '1';
            admin_flash(tools_save_settings($settings) ? 'Saved.' : 'contact-settings.php could not be saved: check its permissions in cPanel → File Manager.');
            admin_redirect(['view' => 'autocheck', '#' => 'settings']);
            return;

        case 'ac_run':
            $lines = ac_run($settings, true);
            admin_flash('✓ Checked everything. ' . ($lines ? implode(' ', $lines) : 'Nothing new: every payment and refund is as it should be.'));
            admin_redirect(['view' => 'autocheck']);
            return;

        case 'rf_save':
            $wait = (int) ($_POST['rf_wait'] ?? 0);
            $days = (int) ($_POST['rf_days'] ?? 7);
            $settings['rf_exam_cancel'] = empty($_POST['rf_exam_cancel']) ? '0' : '1';
            $settings['rf_download'] = empty($_POST['rf_download']) ? '0' : '1';
            $settings['rf_wait'] = (string) (in_array($wait, REFUND_WAIT_HOURS, true) ? $wait : 0);
            $settings['rf_to'] = ($_POST['rf_to'] ?? '') === 'wallet' ? 'wallet' : 'source';
            $settings['rf_days'] = (string) max(0, min(365, $days));
            $settings['rf_trust'] = empty($_POST['rf_trust']) ? '0' : '1';
            admin_flash(tools_save_settings($settings) ? 'Saved.' : 'contact-settings.php could not be saved: check its permissions in cPanel → File Manager.');
            admin_redirect(['view' => 'refunds', '#' => 'settings']);
            return;

        case 'rf_decide':
            $refund = refund_get((string) ($_POST['id'] ?? ''));
            $to = in_array($_POST['to'] ?? '', ['wallet', 'bank'], true) ? $_POST['to'] : 'auto';
            list(, $message) = refund_decide($settings, $refund, ($_POST['decision'] ?? '') === 'refund', $to, (string) ($_POST['note'] ?? ''), admin_sender_name($settings));
            admin_flash($message);
            admin_redirect(['view' => 'refunds', '#' => 'open']);
            return;

        case 'rf_manual':
            list(, $message) = refund_manual_done($settings, refund_get((string) ($_POST['id'] ?? '')), (string) ($_POST['note'] ?? ''), admin_sender_name($settings));
            admin_flash($message);
            admin_redirect(['view' => 'refunds', '#' => 'open']);
            return;

        case 'rf_wallet':
            list(, $message) = refund_to_wallet_instead($settings, refund_get((string) ($_POST['id'] ?? '')), admin_sender_name($settings));
            admin_flash($message);
            admin_redirect(['view' => 'refunds', '#' => 'all']);
            return;

        case 'rf_poll':
            $refund = refund_get((string) ($_POST['id'] ?? ''));
            $state = $refund ? refund_poll($settings, $refund) : '';
            admin_flash($state === '' ? 'The gateway could not say just now. Please try again later.'
                                      : 'The refund is ' . ['pending' => 'still on its way to the bank.', 'done' => 'done: the money reached the buyer’s bank.', 'failed' => 'FAILED at the bank.'][$state]);
            admin_redirect(['view' => 'refunds', '#' => 'all']);
            return;

        case 'gw_sync':
            if (!gw_on($settings)) {
                admin_flash(gw_ready($settings)[1]);
            } else {
                $open = (int) db_value("SELECT COUNT(*) FROM site_orders WHERE status IN ('awaiting_payment', 'submitted') AND gw_link <> '' AND gw_until > ?", [time() - 86400]);
                $paid = gw_sync_open($settings, 30);
                admin_flash('Asked Instamojo about ' . min($open, 30) . ' open online payment(s): ' . ($paid ? $paid . ' were paid and are unlocked now.' : 'none was paid yet.'));
            }
            admin_redirect(['view' => 'gateway', '#' => 'open']);
            return;
    }
}

/* ------------------------------------------------------------------ pages ---- */

function admin_pay_render($view, $csrf, $settings, $q, $page) {
    if ($view === 'wallet') {
        admin_pay_page_wallet($csrf, $settings, $q, $page);
    } elseif ($view === 'phonepe') {
        admin_pay_page_phonepe($csrf, $settings);
    } elseif ($view === 'autocheck') {
        admin_pay_page_autocheck($csrf, $settings);
    } elseif ($view === 'refunds') {
        admin_pay_page_refunds($csrf, $settings);
    } else {
        admin_pay_page_gateway($csrf, $settings);
    }
}

/* "The wallet is off" with the owner's switch. */
function admin_pay_addon_notice($csrf, $settings, $key, $what) {
    if (site_addon($key, $settings)) {
        return;
    } ?>
        <div class="notice admin-error admin-alert admin-section-first">
          <strong><?= h(ADDONS[$key][0]) ?> is off.</strong> <?= h($what) ?>
          <?php if (admin_can('owner')): ?>
          <form method="post" action="admin.php" class="inline-form"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="addon" value="<?= h($key) ?>"><input type="hidden" name="on" value="1">
            <button class="btn btn-primary btn-sm" name="action" value="addon_switch">Turn it on</button></form>
          <?php endif; ?>
        </div>
<?php
}

function admin_pay_page_wallet($csrf, $settings, $q, $page) {
    $opt = wallet_options($settings);
    list($withMoney, $total, $added, $spent) = wallet_totals();
    $wallets = wallet_list();
    $listed = $q === '' ? $wallets : array_values(array_filter($wallets, function ($w) use ($q) {
        return stripos(implode(' ', [$w['email'], $w['first_name'] ?? '', $w['last_name'] ?? '', $w['class_level'] ?? '']), $q) !== false;
    }));
    $pages = max(1, (int) ceil(count($listed) / ADMIN_PER_PAGE));
    $shown = array_slice($listed, (min($page, $pages) - 1) * ADMIN_PER_PAGE, ADMIN_PER_PAGE);
    $history = wallet_tx_all($q, 200);
    $prefill = filter_var($q, FILTER_VALIDATE_EMAIL) ? $q : '';
    admin_pay_addon_notice($csrf, $settings, 'wallet', 'Students do not see their wallet and cannot pay from it. Money already in wallets stays there.'); ?>
        <div class="grid grid-4 admin-stats">
          <div class="card stat"><span class="admin-num"><?= h(shop_rupees($total)) ?></span>Money in all wallets</div>
          <div class="card stat"><span class="admin-num"><?= (int) $withMoney ?></span>Wallets with money</div>
          <div class="card stat"><span class="admin-num"><?= h(shop_rupees($added)) ?></span>Added this month</div>
          <div class="card stat"><span class="admin-num"><?= h(shop_rupees($spent)) ?></span>Spent this month</div>
        </div>

        <div class="grid grid-2 admin-section">
          <div class="card" id="adjust">
            <h2>Add or take money</h2>
            <p class="small muted">For cash paid at the school office, a prize, or a correction. The student gets an email, and sees it in My account → Wallet.</p>
            <form method="post" action="admin.php" data-confirm="Change this student’s wallet?">
              <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
              <div class="field"><label for="w-email">Student’s email</label>
                <input id="w-email" name="email" type="email" required maxlength="191" value="<?= h($prefill) ?>" placeholder="student@example.com" autocomplete="off"></div>
              <div class="field"><label for="w-amt">Amount (₹)</label><input id="w-amt" name="amount" type="text" inputmode="decimal" required maxlength="12" placeholder="100" style="max-width:12em"></div>
              <fieldset class="admin-fieldset"><legend>What to do</legend>
                <div class="field field-check"><label><input type="radio" name="dir" value="add" checked> Add it to the wallet</label></div>
                <div class="field field-check"><label><input type="radio" name="dir" value="take"> Take it from the wallet</label></div>
              </fieldset>
              <div class="field"><label for="w-note">Note (the student sees it)</label>
                <input id="w-note" name="note" type="text" maxlength="300" placeholder="Cash paid at the office on <?= h(date('j M')) ?>"></div>
              <button class="btn btn-primary" name="action" value="wallet_adjust">Save</button>
            </form>
          </div>
          <div class="card" id="wallet-settings">
            <h2>Settings</h2>
            <?php if (admin_can('owner')): ?>
            <form method="post" action="admin.php">
              <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
              <div class="grid grid-2">
                <div class="field"><label for="w-min">Smallest top-up (₹)</label><input id="w-min" name="wallet_min" type="text" inputmode="decimal" required maxlength="10" value="<?= h(admin_pay_rupees_field($opt['min'])) ?>"></div>
                <div class="field"><label for="w-max">Biggest top-up (₹)</label><input id="w-max" name="wallet_max" type="text" inputmode="decimal" required maxlength="10" value="<?= h(admin_pay_rupees_field($opt['max'])) ?>"></div>
              </div>
              <div class="field"><label for="w-cap">The most a wallet may hold (₹)</label><input id="w-cap" name="wallet_cap" type="text" inputmode="decimal" required maxlength="10" value="<?= h(admin_pay_rupees_field($opt['cap'])) ?>"></div>
              <div class="field field-check"><label><input type="checkbox" name="wallet_topup" value="1"<?= $opt['topup'] ? ' checked' : '' ?>> Students may add money themselves (paid by UPI<?= pay_online_on($settings) ? ' or online' : '' ?>, checked like any payment)</label></div>
              <button class="btn btn-primary" name="action" value="wallet_settings">Save settings</button>
            </form>
            <?php else: ?><p class="muted small">Only the website owner changes these.</p><?php endif; ?>
            <p class="small muted" style="margin-top:12px">How it works: a top-up is an order like any other (Shop → Payments to check, or paid online), and its money goes into the
              wallet when it is approved. Paying from the wallet unlocks the exam or download at once. To give an order’s money back, open it in
              <a href="admin.php?view=shop#orders">Shop → All orders</a> and press “Refund to wallet”.</p>
          </div>
        </div>

        <div class="admin-section" id="wallets">
          <div class="admin-head"><h2>Wallets</h2>
            <form class="admin-search" method="get" action="admin.php"><input type="hidden" name="view" value="wallet">
              <input type="search" name="q" value="<?= h($q) ?>" placeholder="Name, email, class" aria-label="Search wallets"><button class="btn btn-ghost btn-sm">Search</button></form></div>
          <?php if (!$shown): ?><p class="muted"><?= $wallets ? 'No wallet matches.' : 'No student has used the wallet yet.' ?></p><?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>Student</th><th>Class</th><th>Balance</th><th>Last change</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody>
            <?php foreach ($shown as $w): ?>
              <tr><td><?= h(trim(($w['first_name'] ?? '') . ' ' . ($w['last_name'] ?? '')) ?: '(no account)') ?><br><span class="small muted"><?= h($w['email']) ?></span></td>
                <td><?= h((string) ($w['class_level'] ?? '')) ?></td>
                <td class="nowrap"><strong class="<?= (int) $w['balance_paise'] < 0 ? 'wallet-out' : '' ?>"><?= h(shop_rupees((int) $w['balance_paise'])) ?></strong></td>
                <td class="nowrap"><?= h(substr((string) $w['updated_at'], 0, 16)) ?></td>
                <td class="admin-actions"><a class="btn btn-ghost btn-sm" href="admin.php?view=wallet&amp;q=<?= h(rawurlencode($w['email'])) ?>#history">History</a>
                  <a class="btn btn-ghost btn-sm" href="admin.php?view=wallet&amp;q=<?= h(rawurlencode($w['email'])) ?>#adjust">Add / take</a></td></tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
          <?= admin_pages(count($listed), $page, ['view' => 'wallet', 'q' => $q, '#' => 'wallets']) ?>
          <?php endif; ?>
        </div>

        <div class="admin-section" id="history">
          <div class="admin-head"><h2>History<?= $q !== '' ? ' – ' . h($q) : '' ?></h2><?php if ($q !== ''): ?><a href="admin.php?view=wallet#history">Everyone →</a><?php endif; ?></div>
          <?php if (!$history): ?><p class="muted">No money has gone in or out<?= $q !== '' ? ' for this search' : '' ?> yet.</p><?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>Date</th><th>Student</th><th>What</th><th>Amount</th><th>Balance</th><th>By</th></tr></thead>
            <tbody>
            <?php foreach ($history as $t): ?>
              <tr><td class="nowrap"><?= h(substr($t['created_at'], 0, 16)) ?></td><td><?= h($t['email']) ?></td>
                <td><?= h(WALLET_KINDS[$t['kind']] ?? $t['kind']) ?><?= $t['note'] !== '' ? '<br><span class="small muted">' . h($t['note']) . '</span>' : '' ?>
                  <?= $t['ref'] !== '' ? '<br><a class="small" href="admin.php?view=shop&amp;q=' . h(rawurlencode(shop_order_code($t['ref']))) . '#orders">' . h(shop_order_code($t['ref'])) . '</a>' : '' ?></td>
                <td class="nowrap <?= $t['amount_paise'] < 0 ? 'wallet-out' : 'wallet-in' ?>"><?= $t['amount_paise'] < 0 ? '−' . h(shop_rupees(-$t['amount_paise'])) : '+' . h(shop_rupees($t['amount_paise'])) ?></td>
                <td class="nowrap"><?= h(shop_rupees($t['balance_paise'])) ?></td>
                <td class="small"><?= h(['student' => 'The student', 'ai' => 'The AI', 'online' => 'Online payment', 'admin' => 'Admin'][$t['created_by']] ?? $t['created_by']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
          <?php endif; ?>
        </div>
<?php
}

function admin_pay_page_gateway($csrf, $settings) {
    $k = gw_keys($settings);
    list($ready, $why) = gw_ready($settings);
    $mode = gw_mode($settings);
    $hookUrl = shop_site_url('payment-webhook.php');
    $paid = array_map('shop_order_from_row', db_all("SELECT * FROM site_orders WHERE pay_method = 'online' ORDER BY decided_at DESC LIMIT 30"));
    $open = array_map('shop_order_from_row', db_all("SELECT * FROM site_orders WHERE status IN ('awaiting_payment', 'submitted') AND gw_link <> '' AND gw_via <> 'phonepe' ORDER BY created_at DESC LIMIT 30"));
    $sum = (int) db_value("SELECT COALESCE(SUM(amount_paise), 0) FROM site_orders WHERE pay_method = 'online' AND gw_via <> 'phonepe' AND status = 'approved' AND decided_at >= ?", [date('Y-m-01 00:00:00')]);
    admin_pay_addon_notice($csrf, $settings, 'gateway', 'Buyers do not see “Pay online”. Payments already made stay as they are.'); ?>
        <div class="grid grid-4 admin-stats">
          <div class="card stat"><span class="admin-num"><?= $ready ? '<span class="tag tag-green">Ready</span>' : '<span class="tag tag-orange">Not ready</span>' ?></span><?= $ready ? 'Buyers can pay online' : h($why) ?></div>
          <div class="card stat"><span class="admin-num"><?= $k['id'] === '' ? '–' : ($mode === 'live' ? '<span class="tag tag-red">LIVE</span>' : '<span class="tag">TEST</span>') ?></span><?= $mode === 'live' ? 'Real money' : 'Test mode: no real money' ?></div>
          <div class="card stat"><span class="admin-num"><?= h(shop_rupees($sum)) ?></span>Paid online this month</div>
          <a class="card stat" href="#open"><span class="admin-num"><?= count($open) ?></span>Started, not paid yet</a>
        </div>

        <div class="grid grid-2 admin-section">
          <div class="card" id="keys">
            <h2>Instamojo keys</h2>
            <form method="post" action="admin.php" autocomplete="off">
              <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
              <div class="field field-check"><label><input type="radio" name="gw_mode" value="test"<?= $mode === 'test' ? ' checked' : '' ?>> Test mode (test.instamojo.com account: no real money)</label></div>
              <div class="field field-check"><label><input type="radio" name="gw_mode" value="live"<?= $mode === 'live' ? ' checked' : '' ?>> Live mode (instamojo.com account: real payments)</label></div>
              <div class="field"><label for="g-id">Client ID</label>
                <input id="g-id" name="gw_client_id" type="text" maxlength="80" value="<?= h($k['id']) ?>" placeholder="From API &amp; Plugins → Generate credentials" spellcheck="false"></div>
              <div class="field"><label for="g-secret">Client Secret</label>
                <input id="g-secret" name="gw_client_secret" type="password" maxlength="200" placeholder="<?= $k['secret'] !== '' ? '(saved – leave empty to keep it)' : 'Shown with the Client ID' ?>" autocomplete="new-password">
                <?php if ($k['secret'] !== ''): ?><label class="field-check small"><input type="checkbox" name="gw_secret_clear" value="1"> Remove the saved Client Secret</label><?php endif; ?></div>
              <div class="field"><label for="g-hook">Private Salt (recommended)</label>
                <input id="g-hook" name="gw_salt" type="password" maxlength="100" placeholder="<?= $k['webhook'] !== '' ? '(saved – leave empty to keep it)' : 'API & Plugins → Private Salt: it signs Instamojo’s webhook' ?>" autocomplete="new-password">
                <?php if ($k['webhook'] !== ''): ?><label class="field-check small"><input type="checkbox" name="gw_salt_clear" value="1"> Remove the saved Private Salt</label><?php endif; ?></div>
              <div class="field field-check"><label><input type="checkbox" name="gw_only" value="1"<?= ($settings['gw_only'] ?? '0') === '1' ? ' checked' : '' ?>> Online only: hide “pay by UPI and send the UTR” while online payment works</label></div>
              <div class="field field-check"><label><input type="checkbox" name="gw_mail" value="1"<?= ($settings['gw_mail'] ?? '1') !== '0' ? ' checked' : '' ?>> Email the admins about each online payment (<?= h(shop_admin_emails($settings) ?: 'no admin email set') ?>)</label></div>
              <button class="btn btn-primary" name="action" value="gw_save">Save<?= function_exists('curl_init') ? ' and test the keys' : '' ?></button>
            </form>
            <?php if ($k['id'] !== '' && $k['secret'] !== ''): ?>
            <form method="post" action="admin.php" style="margin-top:10px"><input type="hidden" name="csrf" value="<?= h($csrf) ?>">
              <button class="btn btn-ghost btn-sm" name="action" value="gw_test">Test the keys again</button></form>
            <?php endif; ?>
            <p class="small muted" style="margin-top:12px">The keys stay in the private settings file, never on the website. The Client Secret and Private Salt are never shown again here.</p>
          </div>
          <div class="card">
            <h2>Set it up (10 minutes)</h2>
            <ol class="small admin-steps">
              <li>Make a free account at <strong>instamojo.com</strong>. To try it first without real money, make a separate account at <strong>test.instamojo.com</strong>; for real payments Instamojo first checks your business (KYC).</li>
              <li>Instamojo dashboard → <strong>API &amp; Plugins</strong> → Generate credentials (choose a platform such as “Website”). Paste the <strong>Client ID</strong> and <strong>Client Secret</strong> here, pick Test or Live to match the account, and press Save: the page says whether they work.</li>
              <li>Recommended: from the same page copy the <strong>Private Salt</strong> and paste it here. Instamojo then signs its messages to
                <br><code class="admin-copy"><?= h($hookUrl) ?></code>
                <br>(each payment tells Instamojo this address by itself: there is nothing to set up there), so a payment is unlocked even if the buyer closes the page before coming back.</li>
              <li>Test: turn the add-on on, open an exam with a fee or a shop item as a student, and press <strong>Pay online</strong>. On Instamojo’s test page use the test card or test details Instamojo’s documentation gives for test.instamojo.com.</li>
              <li>Going live: after Instamojo approves your account, make credentials on the live dashboard, paste them here and choose <strong>Live</strong>.</li>
            </ol>
            <p class="small muted">Each payment makes an Instamojo <strong>payment request</strong> for the order (the buyer can pay it for 2 days). The order is unlocked only after the website asks Instamojo’s API that it was paid in full; what a browser sends back is never trusted on its own. Instamojo charges its fee per payment (see instamojo.com/pricing).</p>
          </div>
        </div>

        <div class="admin-section" id="open">
          <div class="admin-head"><h2>Started, not paid yet</h2>
            <?php if ($open && $ready): ?><form method="post" action="admin.php"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><button class="btn btn-ghost btn-sm" name="action" value="gw_sync" data-busy="Asking Instamojo…">Ask Instamojo about them now</button></form><?php endif; ?></div>
          <?php if (!$open): ?><p class="muted">None. When a buyer goes to Instamojo’s page and has not paid yet, the order shows here.</p><?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>Order made</th><th>Order</th><th>Buyer</th><th>Item</th><th>Amount</th><th>Payment page until</th></tr></thead>
            <tbody>
            <?php foreach ($open as $o): ?>
              <tr><td class="nowrap"><?= h(substr($o['created_at'], 0, 16)) ?></td><td class="nowrap"><a href="admin.php?view=shop&amp;q=<?= h(rawurlencode(shop_order_code($o['id']))) ?>#orders"><?= h(shop_order_code($o['id'])) ?></a></td>
                <td><?= h($o['name']) ?><br><span class="small muted"><?= h($o['email']) ?></span></td><td><?= h($o['product_title']) ?></td>
                <td class="nowrap"><?= h(shop_rupees($o['amount_paise'])) ?></td>
                <td class="nowrap"><?= $o['gw_until'] ? h(date('Y-m-d H:i', $o['gw_until'])) . ($o['gw_until'] < time() ? ' <span class="tag">expired</span>' : '') : '–' ?></td></tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
          <p class="small muted"><?= ac_options($settings)['on'] ? 'The <a href="admin.php?view=autocheck">automatic transaction check</a> asks Instamojo about these every ' . (int) ac_options($settings)['every'] . ' minutes.' : 'Turn on the <a href="admin.php?view=autocheck">automatic transaction check</a> to have these checked every few minutes.' ?></p>
          <?php endif; ?>
        </div>

        <div class="admin-section" id="paid">
          <div class="admin-head"><h2>Paid online</h2><a href="admin.php?view=reports&amp;report=payments">Payment report →</a></div>
          <?php if (!$paid): ?><p class="muted">No online payments yet.</p><?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>Paid</th><th>Order</th><th>Buyer</th><th>Item</th><th>Amount</th><th>Gateway</th><th>Status</th></tr></thead>
            <tbody>
            <?php foreach ($paid as $o): ?>
              <tr><td class="nowrap"><?= h(substr($o['decided_at'], 0, 16)) ?></td><td class="nowrap"><a href="admin.php?view=shop&amp;q=<?= h(rawurlencode(shop_order_code($o['id']))) ?>#orders"><?= h(shop_order_code($o['id'])) ?></a></td>
                <td><?= h($o['name']) ?><br><span class="small muted"><?= h($o['email']) ?></span></td><td><?= h($o['product_title']) ?></td>
                <td class="nowrap"><?= h(shop_rupees($o['amount_paise'])) ?></td>
                <td class="small"><?= h(pay_via_name($o)) ?><br><?= h($o['gw_payment'] !== '' ? $o['gw_payment'] : $o['gw_link']) ?></td>
                <td><span class="tag <?= shop_status_class($o['status']) ?>"><?= h(SHOP_STATUSES[$o['status']]) ?></span></td></tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
          <p class="small muted">Both gateways are listed here. To give money back, open the order in Shop → All orders and press “Refund to bank” (the gateway sends it back to the buyer’s account; banks take 5–7 working days) or “Refund to wallet”.</p>
          <?php endif; ?>
        </div>
<?php
}

function admin_pay_page_phonepe($csrf, $settings) {
    $k = pp_keys($settings);
    list($ready, $why) = pp_ready($settings);
    $mode = pp_mode($settings);
    $hookUrl = shop_site_url('payment-webhook.php?via=phonepe');
    $open = array_map('shop_order_from_row', db_all("SELECT * FROM site_orders WHERE status IN ('awaiting_payment', 'submitted') AND gw_via = 'phonepe' AND gw_link <> '' ORDER BY created_at DESC LIMIT 30"));
    $paid = array_map('shop_order_from_row', db_all("SELECT * FROM site_orders WHERE pay_method = 'online' AND gw_via = 'phonepe' ORDER BY decided_at DESC LIMIT 30"));
    $sum = (int) db_value("SELECT COALESCE(SUM(amount_paise), 0) FROM site_orders WHERE pay_method = 'online' AND gw_via = 'phonepe' AND status = 'approved' AND decided_at >= ?", [date('Y-m-01 00:00:00')]);
    $ac = ac_options($settings);
    admin_pay_addon_notice($csrf, $settings, 'phonepe', 'Buyers do not see “Pay with PhonePe”. Payments already made stay as they are.'); ?>
        <div class="grid grid-4 admin-stats">
          <div class="card stat"><span class="admin-num"><?= $ready ? '<span class="tag tag-green">Ready</span>' : '<span class="tag tag-orange">Not ready</span>' ?></span><?= $ready ? 'Buyers can pay with PhonePe' : h($why) ?></div>
          <div class="card stat"><span class="admin-num"><?= $k['id'] === '' ? '–' : ($mode === 'live' ? '<span class="tag tag-red">LIVE</span>' : '<span class="tag">TEST</span>') ?></span><?= $mode === 'live' ? 'Real money' : 'Test mode (sandbox): no real money' ?></div>
          <div class="card stat"><span class="admin-num"><?= h(shop_rupees($sum)) ?></span>Paid with PhonePe this month</div>
          <a class="card stat" href="#open"><span class="admin-num"><?= count($open) ?></span>Started, not paid yet</a>
        </div>

        <div class="grid grid-2 admin-section">
          <div class="card" id="keys">
            <h2>PhonePe keys</h2>
            <form method="post" action="admin.php" autocomplete="off">
              <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
              <div class="field field-check"><label><input type="radio" name="pp_mode" value="test"<?= $mode === 'test' ? ' checked' : '' ?>> Test mode (PhonePe sandbox: no real money)</label></div>
              <div class="field field-check"><label><input type="radio" name="pp_mode" value="live"<?= $mode === 'live' ? ' checked' : '' ?>> Live mode (real payments)</label></div>
              <div class="field"><label for="p-id">Client ID</label>
                <input id="p-id" name="pp_client_id" type="text" maxlength="80" value="<?= h($k['id']) ?>" placeholder="From Developer Settings → API Keys" spellcheck="false"></div>
              <div class="field"><label for="p-secret">Client Secret</label>
                <input id="p-secret" name="pp_client_secret" type="password" maxlength="200" placeholder="<?= $k['secret'] !== '' ? '(saved – leave empty to keep it)' : 'Shown with the Client ID' ?>" autocomplete="new-password">
                <?php if ($k['secret'] !== ''): ?><label class="field-check small"><input type="checkbox" name="pp_secret_clear" value="1"> Remove the saved Client Secret</label><?php endif; ?></div>
              <div class="field"><label for="p-ver">Client Version</label>
                <input id="p-ver" name="pp_client_version" type="text" inputmode="numeric" maxlength="4" value="<?= h($k['version'] !== '' ? $k['version'] : '1') ?>" style="max-width:8em"></div>
              <fieldset class="admin-fieldset"><legend>Webhook (recommended)</legend>
                <div class="field"><label for="p-user">Username</label>
                  <input id="p-user" name="pp_hook_user" type="text" maxlength="100" value="<?= h($k['hook_user']) ?>" placeholder="Choose one, and type the same in PhonePe" autocomplete="off" spellcheck="false"></div>
                <div class="field"><label for="p-pass">Password</label>
                  <input id="p-pass" name="pp_hook_pass" type="password" maxlength="100" placeholder="<?= $k['hook_pass'] !== '' ? '(saved – leave empty to keep it)' : 'Choose one, and type the same in PhonePe' ?>" autocomplete="new-password">
                  <?php if ($k['hook_pass'] !== ''): ?><label class="field-check small"><input type="checkbox" name="pp_pass_clear" value="1"> Remove the saved password</label><?php endif; ?></div>
              </fieldset>
              <div class="field field-check"><label><input type="checkbox" name="gw_only" value="1"<?= ($settings['gw_only'] ?? '0') === '1' ? ' checked' : '' ?>> Online only: hide “pay by UPI and send the UTR” while online payment works (the same switch as on the Instamojo page)</label></div>
              <button class="btn btn-primary" name="action" value="pp_save">Save<?= function_exists('curl_init') ? ' and test the keys' : '' ?></button>
            </form>
            <?php if ($k['id'] !== '' && $k['secret'] !== ''): ?>
            <form method="post" action="admin.php" style="margin-top:10px"><input type="hidden" name="csrf" value="<?= h($csrf) ?>">
              <button class="btn btn-ghost btn-sm" name="action" value="pp_test">Test the keys again</button></form>
            <?php endif; ?>
            <p class="small muted" style="margin-top:12px">The keys stay in the private settings file, never on the website. The Client Secret and webhook password are never shown again here.</p>
          </div>
          <div class="card">
            <h2>Set it up (10 minutes)</h2>
            <ol class="small admin-steps">
              <li>Sign up for the <strong>PhonePe Payment Gateway</strong> at <strong>business.phonepe.com</strong> and finish its business check (KYC). PhonePe also gives test (sandbox) keys to try it first.</li>
              <li>PhonePe Business dashboard → <strong>Developer Settings → API Keys</strong>: copy the <strong>Client ID</strong>, <strong>Client Secret</strong> and <strong>Client Version</strong>, paste them here, pick Test or Live to match, and press Save: the page says whether they work.</li>
              <li>Recommended: in the dashboard → <strong>Developer Settings → Webhook</strong>, add this address:
                <br><code class="admin-copy"><?= h($hookUrl) ?></code>
                <br>with a username and password you choose (type the same two here), and tick the events “checkout.order.completed”, “checkout.order.failed”, “pg.refund.completed” and “pg.refund.failed”. Then a payment unlocks even if the buyer closes the page early.</li>
              <li>Test: turn the add-on on, open an exam with a fee or a shop item as a student, and press <strong>Pay with PhonePe</strong>. In test mode use PhonePe’s test UPI or test card from its developer documentation.</li>
              <li>Going live: when PhonePe has approved your account, paste the live keys and choose <strong>Live</strong>.</li>
            </ol>
            <p class="small muted">Each payment makes a PhonePe order for the order (it can be paid for 1 hour). The order unlocks only after the website asks PhonePe’s API that it was paid in full; what a browser or a webhook sends is never trusted on its own. Instamojo and PhonePe can both be on: buyers then choose.</p>
          </div>
        </div>

        <div class="admin-section" id="open">
          <div class="admin-head"><h2>Started, not paid yet</h2>
            <?php if ($open && $ready): ?><form method="post" action="admin.php"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><button class="btn btn-ghost btn-sm" name="action" value="pp_sync" data-busy="Asking PhonePe…">Ask PhonePe about them now</button></form><?php endif; ?></div>
          <?php if (!$open): ?><p class="muted">None. When a buyer goes to PhonePe’s page and has not paid yet, the order shows here.</p><?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>Order made</th><th>Order</th><th>Buyer</th><th>Item</th><th>Amount</th><th>Payment page until</th></tr></thead>
            <tbody>
            <?php foreach ($open as $o): ?>
              <tr><td class="nowrap"><?= h(substr($o['created_at'], 0, 16)) ?></td><td class="nowrap"><a href="admin.php?view=shop&amp;q=<?= h(rawurlencode(shop_order_code($o['id']))) ?>#orders"><?= h(shop_order_code($o['id'])) ?></a></td>
                <td><?= h($o['name']) ?><br><span class="small muted"><?= h($o['email']) ?></span></td><td><?= h($o['product_title']) ?></td>
                <td class="nowrap"><?= h(shop_rupees($o['amount_paise'])) ?></td>
                <td class="nowrap"><?= $o['gw_until'] ? h(date('Y-m-d H:i', $o['gw_until'])) . ($o['gw_until'] < time() ? ' <span class="tag">expired</span>' : '') : '–' ?></td></tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
          <p class="small muted"><?= $ac['on'] ? 'The <a href="admin.php?view=autocheck">automatic transaction check</a> asks PhonePe about these every ' . (int) $ac['every'] . ' minutes.' : 'Turn on the <a href="admin.php?view=autocheck">automatic transaction check</a> to have these checked every few minutes.' ?></p>
          <?php endif; ?>
        </div>

        <div class="admin-section" id="paid">
          <div class="admin-head"><h2>Paid with PhonePe</h2><a href="admin.php?view=reports&amp;report=payments">Payment report →</a></div>
          <?php if (!$paid): ?><p class="muted">No PhonePe payments yet.</p><?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>Paid</th><th>Order</th><th>Buyer</th><th>Item</th><th>Amount</th><th>PhonePe</th><th>Status</th></tr></thead>
            <tbody>
            <?php foreach ($paid as $o): ?>
              <tr><td class="nowrap"><?= h(substr($o['decided_at'], 0, 16)) ?></td><td class="nowrap"><a href="admin.php?view=shop&amp;q=<?= h(rawurlencode(shop_order_code($o['id']))) ?>#orders"><?= h(shop_order_code($o['id'])) ?></a></td>
                <td><?= h($o['name']) ?><br><span class="small muted"><?= h($o['email']) ?></span></td><td><?= h($o['product_title']) ?></td>
                <td class="nowrap"><?= h(shop_rupees($o['amount_paise'])) ?></td>
                <td class="small"><?= h($o['gw_payment'] !== '' ? $o['gw_payment'] : $o['gw_link']) ?></td>
                <td><span class="tag <?= shop_status_class($o['status']) ?>"><?= h(SHOP_STATUSES[$o['status']]) ?></span></td></tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
          <p class="small muted">To give money back, open the order in Shop → All orders and press “Refund to bank” (PhonePe sends it back to the buyer’s account) or “Refund to wallet”.</p>
          <?php endif; ?>
        </div>
<?php
}

function admin_pay_page_autocheck($csrf, $settings) {
    $opt = ac_options($settings);
    $state = ac_state();
    $hidden = '<input type="hidden" name="csrf" value="' . h($csrf) . '">';
    $open = (int) db_value("SELECT COUNT(*) FROM site_orders WHERE status IN ('awaiting_payment', 'submitted') AND gw_link <> '' AND gw_until > ?", [time() - 86400]);
    $pendingRefunds = (int) db_value("SELECT COUNT(*) FROM site_refunds WHERE status = 'refunded' AND refund_to = 'bank' AND gw_state = 'pending'");
    $problems = (int) db_value("SELECT COUNT(*) FROM site_auto_log WHERE job IN ('paycheck', 'refunds') AND status = 'error' AND created_at >= ?", [date('Y-m-d H:i:s', time() - 86400)]);
    $log = db_all("SELECT * FROM site_auto_log WHERE job IN ('paycheck', 'refunds', 'payments') ORDER BY created_at DESC, id DESC LIMIT 100");
    $key = (string) ($settings['auto_key'] ?? '');
    $ago = function ($ts) { return function_exists('admin_auto_ago') ? admin_auto_ago($ts) : ($ts ? date('j M, H:i', (int) $ts) : 'never'); };
    $gateways = array_keys(array_filter(['Instamojo' => gw_on($settings), 'PhonePe' => pp_on($settings)])); ?>
        <?php if (!$opt['on']): ?>
        <div class="notice admin-error admin-alert admin-section-first"><strong>The automatic transaction check is off.</strong> Online payments are then only checked when the buyer comes back or the gateway sends its webhook.</div>
        <?php endif; ?>
        <div class="grid grid-4 admin-stats">
          <div class="card stat"><span class="admin-num"><?= $opt['on'] ? '<span class="tag tag-green">On</span>' : '<span class="tag tag-orange">Off</span>' ?></span><?= $opt['on'] ? 'Every ' . (int) $opt['every'] . ' minutes' : 'Not running' ?></div>
          <div class="card stat"><span class="admin-num"><?= h($ago($state['last'] ?? 0)) ?></span>Last check</div>
          <div class="card stat"><span class="admin-num"><?= $open ?></span>Online payments started, not paid</div>
          <a class="card stat" href="#log"><span class="admin-num<?= $problems ? ' admin-warn' : '' ?>"><?= $problems ?></span>Problems in the last day</a>
        </div>

        <div class="grid grid-2 admin-section">
          <div class="card">
            <h2>What it checks</h2>
            <ol class="small admin-steps">
              <li><strong>Online payments</strong> started but not unlocked (<?= $gateways ? h(implode(' and ', $gateways)) : 'no gateway is on now' ?>): it asks the gateway and unlocks each one that was paid, even when the buyer closed the page and no webhook came.</li>
              <li><strong>Payments made twice</strong> for the same order: the second one is given back to the buyer’s bank<?= $opt['dupe'] ? '' : ' (off: you are emailed instead)' ?>.</li>
              <li><strong>Refunds sent to banks</strong> (<?= $pendingRefunds ?> on their way): it asks how each is going, and emails you when one fails.</li>
              <li><strong>Cancelled exams</strong>: a fee paid or approved after the exam was cancelled is given back.</li>
              <li><strong>Downloads that do not work</strong>: when the file did not come back in time, the money is given back; when it did, the student is told.</li>
            </ol>
            <p class="small muted">UPI payments with a UTR are checked when the student sends them (the AI check in Shop → Payments to check). Every change is written in the log below.</p>
            <form method="post" action="admin.php"><?= $hidden ?><button class="btn btn-primary" name="action" value="ac_run" data-busy="Checking every payment and refund…">Check everything now</button></form>
            <?php if (!empty($state['lines'])): ?><p class="small muted" style="margin-top:10px">Last check found: <?= h(implode(' ', (array) $state['lines'])) ?></p><?php endif; ?>
          </div>
          <div class="card" id="settings">
            <h2>Settings</h2>
            <form method="post" action="admin.php"><?= $hidden ?>
              <div class="field field-check"><label><input type="checkbox" name="ac_on" value="1"<?= $opt['on'] ? ' checked' : '' ?>> Check by itself</label></div>
              <div class="field"><label for="ac-every">How often</label>
                <select id="ac-every" name="ac_every"><?php foreach (AC_EVERY_MINUTES as $m): ?><option value="<?= $m ?>"<?= $opt['every'] === $m ? ' selected' : '' ?>>Every <?= $m ?> minutes</option><?php endforeach; ?></select></div>
              <div class="field field-check"><label><input type="checkbox" name="ac_dupe" value="1"<?= $opt['dupe'] ? ' checked' : '' ?>> Give back a second payment of the same order by itself</label></div>
              <div class="field field-check"><label><input type="checkbox" name="ac_mail" value="1"<?= $opt['mail'] ? ' checked' : '' ?>> Email the admins about problems and refunds (<?= h(shop_admin_emails($settings) ?: 'no admin email set') ?>)</label></div>
              <button class="btn btn-primary" name="action" value="ac_save">Save</button>
            </form>
            <h3 style="margin-top:18px">Run it even when nobody visits</h3>
            <p class="small muted">The check runs when someone opens a page. To run it on time at night too, add a cron job in cPanel → Cron Jobs, every 5 minutes:</p>
            <p class="small"><code class="admin-copy">php -q <?= h(__DIR__ . '/cron.php') ?></code></p>
            <?php if ($key !== ''): ?><p class="small">or <code class="admin-copy">wget -q -O /dev/null "<?= h(shop_site_url('cron.php?key=' . $key)) ?>"</code></p>
            <?php else: ?><p class="small muted">(For the wget form, make a key in <a href="admin.php?view=automation#cron">AI Automation</a>.)</p><?php endif; ?>
          </div>
        </div>

        <div class="admin-section" id="log">
          <div class="admin-head"><h2>Log</h2><a href="admin.php?view=refunds">Refunds & returns →</a></div>
          <?php if (!$log): ?><p class="muted">Nothing yet: each payment found, refund made or problem is written here.</p><?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>When</th><th>What</th><th>Details</th></tr></thead>
            <tbody>
            <?php foreach ($log as $l): ?>
              <tr><td class="nowrap"><?= h(substr($l['created_at'], 0, 16)) ?></td>
                <td><?= $l['status'] === 'error' ? '<span class="tag tag-red">problem</span> ' : ($l['status'] === 'ok' ? '<span class="tag tag-green">done</span> ' : '') ?><?= h($l['title']) ?></td>
                <td class="small"><?= nl2br(h(text_cut($l['detail'], 600))) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
          <?php endif; ?>
        </div>
<?php
}

function admin_pay_page_refunds($csrf, $settings) {
    $opt = refund_options($settings);
    $hidden = '<input type="hidden" name="csrf" value="' . h($csrf) . '">';
    $open = refund_list('requested,waiting,manual', 100);
    $all = refund_list('', 200);
    list($asked, $byHand, $failed) = refund_waiting_counts();
    $month = (int) db_value("SELECT COALESCE(SUM(amount_paise), 0) FROM site_refunds WHERE status = 'refunded' AND decided_at >= ?", [date('Y-m-01 00:00:00')]);
    $cancelled = refund_cancelled_exams();
    $orders = [];
    foreach (array_merge($open, $all) as $r) {
        $orders[$r['order_id']] = $orders[$r['order_id']] ?? shop_order($r['order_id']);
    }
    $toText = function ($r) {
        return ['wallet' => 'to the wallet', 'bank' => 'to the bank (' . ($r['gw_via'] === 'phonepe' ? 'PhonePe' : 'Instamojo') . ')', 'hand' => 'by hand'][$r['refund_to']] ?? '';
    }; ?>
        <div class="grid grid-4 admin-stats">
          <a class="card stat" href="#open"><span class="admin-num<?= $asked ? ' admin-warn' : '' ?>"><?= $asked ?></span>Requests waiting for you</a>
          <a class="card stat" href="#open"><span class="admin-num<?= $byHand ? ' admin-warn' : '' ?>"><?= $byHand ?></span>To pay back by hand</a>
          <a class="card stat" href="#all"><span class="admin-num<?= $failed ? ' admin-warn' : '' ?>"><?= $failed ?></span>Bank refunds that failed</a>
          <div class="card stat"><span class="admin-num"><?= h(shop_rupees($month)) ?></span>Given back this month</div>
        </div>

        <div class="admin-section" id="open">
          <h2>Waiting</h2>
          <?php if (!$open): ?><p class="muted">Nothing is waiting. Requests from students, and refunds that cannot go back by themselves, show here.</p><?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>Asked</th><th>Order</th><th>Why</th><th>Amount</th><th>Status</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody>
            <?php foreach ($open as $r): $o = $orders[$r['order_id']] ?? null; ?>
              <tr><td class="nowrap"><?= h(substr($r['created_at'], 0, 16)) ?></td>
                <td><?php if ($o): ?><a href="admin.php?view=shop&amp;q=<?= h(rawurlencode(shop_order_code($o['id']))) ?>#orders"><?= h(shop_order_code($o['id'])) ?></a><br><?= h($o['product_title']) ?><br><span class="small muted"><?= h($o['name']) ?> · <?= h($o['email']) ?> · <?= h(SHOP_PAID_BY[$o['pay_method']] ?? '') ?><?= $o['pay_method'] === 'online' ? ' (' . h(pay_via_name($o)) . ')' : '' ?> · downloads: <?= (int) $o['downloads'] ?></span><?php else: ?><?= h($r['email']) ?><?php endif; ?></td>
                <td><?= h(REFUND_REASONS[$r['reason']]) ?><?= $r['message'] !== '' ? '<br><span class="small muted">“' . h($r['message']) . '”</span>' : '' ?><?= $r['note'] !== '' ? '<br><span class="small">' . h($r['note']) . '</span>' : '' ?>
                  <?= $o && $r['reason'] === 'download' ? '<br><span class="small">' . (refund_download_broken($o) ? '⚠ The file is not on the website.' : '✓ The file is on the website.') . '</span>' : '' ?></td>
                <td class="nowrap"><?= h(shop_rupees($r['amount_paise'])) ?></td>
                <td><span class="tag <?= $r['status'] === 'manual' ? 'tag-orange' : '' ?>"><?= h(REFUND_STATUSES[$r['status']]) ?></span></td>
                <td class="admin-actions">
                  <?php if (in_array($r['status'], ['requested', 'waiting'], true) && $o && $o['status'] === 'approved'): ?>
                  <form method="post" action="admin.php" data-confirm="Give back <?= h(shop_rupees($r['amount_paise'])) ?> and lock <?= h(shop_unlocks($o)) ?>?"><?= $hidden ?><input type="hidden" name="id" value="<?= h($r['id']) ?>"><input type="hidden" name="decision" value="refund">
                    <select name="to" aria-label="Where to"><option value="auto">Where it came from</option><?php if (wallet_on($settings) && !shop_is_topup_order($o)): ?><option value="wallet">To the wallet</option><?php endif; ?><?php if ($o['pay_method'] === 'online'): ?><option value="bank">To the bank</option><?php endif; ?></select>
                    <button class="btn btn-primary btn-sm" name="action" value="rf_decide">↩ Refund</button></form>
                  <form method="post" action="admin.php"><?= $hidden ?><input type="hidden" name="id" value="<?= h($r['id']) ?>"><input type="hidden" name="decision" value="decline">
                    <input type="text" name="note" maxlength="300" placeholder="Why not (the student reads it)" aria-label="Why not">
                    <button class="btn btn-ghost btn-sm" name="action" value="rf_decide">Decline</button></form>
                  <?php endif; ?>
                  <form method="post" action="admin.php" data-confirm="Did you pay back <?= h(shop_rupees($r['amount_paise'])) ?> yourself? The order is then refunded and locked."><?= $hidden ?><input type="hidden" name="id" value="<?= h($r['id']) ?>">
                    <button class="btn btn-ghost btn-sm" name="action" value="rf_manual">Paid back by hand</button></form>
                </td></tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
          <?php endif; ?>
        </div>

        <div class="grid grid-2 admin-section">
          <div class="card" id="settings">
            <h2>Settings</h2>
            <form method="post" action="admin.php"><?= $hidden ?>
              <fieldset class="admin-fieldset"><legend>Where the money goes back</legend>
                <div class="field field-check"><label><input type="radio" name="rf_to" value="source"<?= $opt['to'] === 'source' ? ' checked' : '' ?>> The way it came: online → the bank; wallet or UPI → the wallet</label></div>
                <div class="field field-check"><label><input type="radio" name="rf_to" value="wallet"<?= $opt['to'] === 'wallet' ? ' checked' : '' ?>> Always into the student’s wallet (store credit)<?= wallet_on($settings) ? '' : ' – the wallet add-on is off' ?></label></div>
              </fieldset>
              <div class="field field-check"><label><input type="checkbox" name="rf_exam_cancel" value="1"<?= $opt['exam_cancel'] ? ' checked' : '' ?>> Deleting an exam gives back the fees paid for it and not used (as “Cancel the exam” does)</label></div>
              <div class="field field-check"><label><input type="checkbox" name="rf_download" value="1"<?= $opt['download'] ? ' checked' : '' ?>> A note, PDF, e-book or question bank whose file is missing is refunded by itself when the buyer reports it</label></div>
              <div class="field"><label for="rf-wait">First give me time to put the file back</label>
                <select id="rf-wait" name="rf_wait"><?php foreach (REFUND_WAIT_HOURS as $hh): ?><option value="<?= $hh ?>"<?= $opt['wait'] === $hh ? ' selected' : '' ?>><?= $hh ? $hh . ' hours' : 'No: refund at once' ?></option><?php endforeach; ?></select></div>
              <div class="field"><label for="rf-days">Students may say “the download does not work” for (days after buying, 0 = never)</label>
                <input id="rf-days" name="rf_days" type="number" min="0" max="365" value="<?= (int) $opt['days'] ?>" style="max-width:8em"></div>
              <div class="field field-check"><label><input type="checkbox" name="rf_trust" value="1"<?= $opt['trust'] ? ' checked' : '' ?>> Refund such a request by itself when the file was never downloaded (else you decide)</label></div>
              <button class="btn btn-primary" name="action" value="rf_save">Save</button>
            </form>
          </div>
          <div class="card" id="exams">
            <h2>Cancelled exams</h2>
            <p class="small muted">To cancel an exam and give back its fees, open it in <a href="admin.php?view=exams">Online Exam</a> and press “Cancel the exam and refund the fees”. Fees paid for it later are given back by the automatic check.</p>
            <?php if (!$cancelled): ?><p class="muted small">No exam is cancelled.</p><?php else: ?>
            <ul class="small">
              <?php foreach ($cancelled as $eid => $c): ?>
              <li><a href="admin.php?view=exam&amp;id=<?= (int) $eid ?>#cancel"><?= h((string) ($c['title'] ?? 'Exam ' . $eid)) ?></a> – <?= h(substr((string) ($c['at'] ?? ''), 0, 16)) ?><?= ($c['reason'] ?? '') !== '' ? ': ' . h($c['reason']) : '' ?><?= !empty($c['taken']) ? ' (with the fees already used)' : '' ?></li>
              <?php endforeach; ?>
            </ul>
            <?php endif; ?>
          </div>
        </div>

        <div class="admin-section" id="all">
          <h2>Every refund</h2>
          <?php if (!$all): ?><p class="muted">No refunds yet.</p><?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>Date</th><th>Order</th><th>Why</th><th>Amount</th><th>Status</th><th>By</th></tr></thead>
            <tbody>
            <?php foreach ($all as $r): $o = $orders[$r['order_id']] ?? null; ?>
              <tr><td class="nowrap"><?= h(substr($r['decided_at'] !== '' ? $r['decided_at'] : $r['created_at'], 0, 16)) ?></td>
                <td><?php if ($o): ?><a href="admin.php?view=shop&amp;q=<?= h(rawurlencode(shop_order_code($o['id']))) ?>#orders"><?= h(shop_order_code($o['id'])) ?></a> <?= h($o['product_title']) ?><br><?php endif; ?><span class="small muted"><?= h($r['email']) ?></span></td>
                <td><?= h(REFUND_REASONS[$r['reason']]) ?><?= $r['message'] !== '' ? '<br><span class="small muted">' . h(text_cut($r['message'], 120)) . '</span>' : '' ?></td>
                <td class="nowrap"><?= h(shop_rupees($r['amount_paise'])) ?></td>
                <td><span class="tag <?= $r['status'] === 'refunded' ? 'tag-green' : '' ?>"><?= h(REFUND_STATUSES[$r['status']]) ?></span> <?= h($toText($r)) ?>
                  <?php if ($r['refund_to'] === 'bank' && $r['status'] === 'refunded'): ?>
                  <br><span class="small"><?= h($r['gw_refund']) ?> · <?= h(['pending' => 'on its way', 'done' => '✓ reached the bank', 'failed' => '⚠ FAILED'][$r['gw_state']] ?? $r['gw_state']) ?></span>
                  <?php if ($r['gw_state'] === 'pending'): ?><form method="post" action="admin.php" class="inline-form"><?= $hidden ?><input type="hidden" name="id" value="<?= h($r['id']) ?>"><button class="btn btn-ghost btn-sm" name="action" value="rf_poll">Ask now</button></form><?php endif; ?>
                  <?php if ($r['gw_state'] === 'failed'): ?>
                  <?php if (wallet_on($settings)): ?><form method="post" action="admin.php" class="inline-form" data-confirm="Put <?= h(shop_rupees($r['amount_paise'])) ?> into <?= h($r['email']) ?>’s wallet instead?"><?= $hidden ?><input type="hidden" name="id" value="<?= h($r['id']) ?>"><button class="btn btn-ghost btn-sm" name="action" value="rf_wallet">To the wallet instead</button></form><?php endif; ?>
                  <?php endif; ?>
                  <?php endif; ?></td>
                <td class="small"><?= $r['auto'] ? '🤖 Automatic' : h($r['decided_by']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
          <?php endif; ?>
        </div>
<?php
}
