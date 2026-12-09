<?php
/*
 * Used by admin.php: the wallet and online payment add-ons (pay-store.php).
 *   Wallet           every student's balance, the money in all wallets, every change; add or take money
 *                    (cash paid at the office, a prize, a correction); the wallet's settings
 *   Online payment   the Instamojo keys and Private Salt, "online only", a test of the keys, the payments made
 *                    online and those still open
 * Refunds are on the orders, in Shop (admin-shop.php: shop_refund). Not a page of its own.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/shop-store.php';

const ADMIN_PAY_VIEWS = ['wallet', 'gateway'];
const ADMIN_PAY_ADDONS = ['wallet' => 'wallet', 'gateway' => 'gateway', 'automation' => 'automation'];   // add-on → its admin page

function admin_pay_titles() {
    return [
        'wallet' => ['Wallet', 'Students add money once and pay exam fees and shop items from it in one tap. Add or take money here: cash paid at the office, a prize, a correction.'],
        'gateway' => ['Online payment', 'Instamojo: buyers pay by UPI, card, net banking or a wallet app on Instamojo’s page, and the exam or download unlocks by itself as soon as the money arrives.'],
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
              <div class="field field-check"><label><input type="checkbox" name="wallet_topup" value="1"<?= $opt['topup'] ? ' checked' : '' ?>> Students may add money themselves (paid by UPI<?= gw_on($settings) ? ' or online' : '' ?>, checked like any payment)</label></div>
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
                <td class="small"><?= h(['student' => 'The student', 'ai' => 'The AI', 'online' => 'Instamojo', 'admin' => 'Admin'][$t['created_by']] ?? $t['created_by']) ?></td></tr>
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
    $open = array_map('shop_order_from_row', db_all("SELECT * FROM site_orders WHERE status IN ('awaiting_payment', 'submitted') AND gw_link <> '' ORDER BY created_at DESC LIMIT 30"));
    $sum = (int) db_value("SELECT COALESCE(SUM(amount_paise), 0) FROM site_orders WHERE pay_method = 'online' AND status = 'approved' AND decided_at >= ?", [date('Y-m-01 00:00:00')]);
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
          <p class="small muted"><?= site_addon('automation', $settings) ? 'The AI automation asks Instamojo about these every few minutes.' : 'Turn on the AI automation (Administrator → Add-ons) to have these checked every few minutes.' ?></p>
          <?php endif; ?>
        </div>

        <div class="admin-section" id="paid">
          <div class="admin-head"><h2>Paid online</h2><a href="admin.php?view=reports&amp;report=payments">Payment report →</a></div>
          <?php if (!$paid): ?><p class="muted">No online payments yet.</p><?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>Paid</th><th>Order</th><th>Buyer</th><th>Item</th><th>Amount</th><th>Instamojo</th><th>Status</th></tr></thead>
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
          <p class="small muted">To give money back, open the order in Shop → All orders and press “Refund to bank” (Instamojo sends it back to the buyer’s account; banks take 5–7 working days) or “Refund to wallet”.</p>
          <?php endif; ?>
        </div>
<?php
}
