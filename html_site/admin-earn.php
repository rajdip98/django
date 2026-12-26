<?php
/*
 * Used by admin.php: teacher earnings and payouts.
 *   - admin.php?view=earnings: a teacher's dashboard – what they earned today, this month and in all from the exam fees
 *     of their exams, day by day and exam by exam, their wallet, where to send their money, and asking for a payout.
 *     The admins open any teacher's with &teacher=email (to look only).
 *   - admin.php?view=payouts (the main admin and System admins): the teacher's share, payout requests to approve,
 *     refuse or mark paid (with a UPI link that opens a UPI app on a phone), every teacher's wallet, and the history.
 * The rules are in earn-store.php. Not a page of its own.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/earn-store.php';

const ADMIN_EARN_VIEWS = ['earnings', 'payouts'];
const ADMIN_EARN_TEACHER_ACTIONS = ['earn_details', 'earn_ask', 'earn_cancel'];                          // every teacher, for themselves
const ADMIN_EARN_ADMIN_ACTIONS = ['payout_approve', 'payout_reject', 'payout_paid', 'earn_settings'];    // the main admin and System admins

function admin_earn_titles() {
    return [
        'earnings' => ['💰 My earnings', 'Your share of every exam fee students pay for your exams goes into your wallet by itself. Press “Ask for approval” when you want it: after the admin approves, the money comes to your UPI (PhonePe, Google Pay) or bank account.'],
        'payouts' => ['💸 Teacher earnings', 'Each teacher’s share of the exam fees, their wallets, and the payouts they ask for: approve them, send the money by UPI or bank transfer, and mark them paid.'],
    ];
}

function admin_earn_post($action, &$settings) {
    if (!in_array($action, array_merge(ADMIN_EARN_TEACHER_ACTIONS, ADMIN_EARN_ADMIN_ACTIONS), true)) {
        return;
    }
    $staff = $GLOBALS['admin_staff'] ?? null;
    $isAdmin = !$staff || $staff['role'] === 'admin';
    if (in_array($action, ADMIN_EARN_TEACHER_ACTIONS, true) && !$staff) {
        admin_flash('The main admin has no earnings: teachers’ wallets are in Teacher earnings.');
        admin_redirect(['view' => 'payouts']);
    }
    if (in_array($action, ADMIN_EARN_ADMIN_ACTIONS, true) && !$isAdmin) {
        admin_flash('Only the admins can do that.');
        admin_redirect(['view' => 'earnings']);
    }
    switch ($action) {
        case 'earn_details':       // where the teacher's payouts go
            $problem = payout_details_save($staff['email'], ['upi' => $_POST['upi'] ?? '', 'name' => $_POST['account_name'] ?? '',
                'account' => $_POST['account_number'] ?? '', 'ifsc' => $_POST['ifsc'] ?? '', 'bank' => $_POST['bank'] ?? '']);
            admin_flash($problem !== '' ? $problem : 'Saved. Your payouts go there.');
            admin_redirect(['view' => 'earnings', '#' => 'details']);
        case 'earn_ask':
            earn_sync_quietly($settings);
            list($id, $problem) = payout_ask($settings, $staff, (string) ($_POST['amount'] ?? ''), (string) ($_POST['method'] ?? ''), (string) ($_POST['note'] ?? ''));
            admin_flash($id ? 'Asked. The amount is held from your wallet; the admin was told. You get an email when it is approved and when the money is sent.' : $problem);
            admin_redirect(['view' => 'earnings', '#' => $id ? 'payouts' : 'ask']);
        case 'earn_cancel':
            $problem = payout_cancel($staff, $_POST['payout'] ?? '');
            admin_flash($problem !== '' ? $problem : 'Cancelled. The money is back in your wallet.');
            admin_redirect(['view' => 'earnings', '#' => 'payouts']);
        case 'payout_approve':
        case 'payout_paid':
        case 'payout_reject':
            $decision = ['payout_approve' => 'approve', 'payout_paid' => 'paid', 'payout_reject' => 'reject'][$action];
            $problem = payout_decide($settings, $_POST['payout'] ?? '', $decision, (string) ($_POST['reference'] ?? ''), (string) ($_POST['admin_note'] ?? ''));
            $paidNow = $decision === 'paid' || ($decision === 'approve' && trim((string) ($_POST['reference'] ?? '')) !== '');
            admin_flash($problem !== '' ? $problem : ($decision === 'reject' ? 'Refused. The money is back in the teacher’s wallet; they were emailed.'
                : ($paidNow ? 'Marked paid. The teacher was emailed with the reference.' : 'Approved: it left the teacher’s wallet. Send the money, then press “Mark paid” with the UTR.')));
            admin_redirect(['view' => 'payouts', '#' => 'requests']);
        case 'earn_settings':
            $pct = trim((string) ($_POST['teacher_share'] ?? ''));
            $min = trim((string) ($_POST['payout_min'] ?? ''));
            if (!preg_match('/^\d{1,3}$/', $pct) || (int) $pct > 100) {
                admin_flash('The teacher’s share is a whole number from 0 to 100 (percent).');
                admin_redirect(['view' => 'payouts', '#' => 'share']);
            }
            if (!preg_match('/^\d{1,6}$/', $min) || (int) $min < 1) {
                admin_flash('The smallest payout is a whole number of rupees, at least 1.');
                admin_redirect(['view' => 'payouts', '#' => 'share']);
            }
            earn_sync_quietly($settings);            // fees approved so far keep the share they had
            $settings['teacher_share'] = (string) (int) $pct;
            $settings['payout_min'] = (string) (int) $min;
            $saved = tools_save_settings($settings);
            if ($saved) {
                sec_log(sec_who($staff), 'earn_settings', true, 'Teacher share ' . (int) $pct . '%, smallest payout ₹' . (int) $min);
            }
            admin_flash($saved ? 'Saved. From now on each teacher gets ' . (int) $pct . '% of the fee of every exam of theirs that a student pays for. Fees counted before keep their old share.'
                               : 'contact-settings.php could not be saved: check its permissions in cPanel → File Manager.');
            admin_redirect(['view' => 'payouts', '#' => 'share']);
    }
}

/* A payout's status as a coloured tag. */
function admin_earn_status($status) {
    return '<span class="tag ' . h(PAYOUT_STATUS_CLASSES[$status] ?? '') . '">' . h(PAYOUT_STATUSES[$status] ?? $status) . '</span>';
}

/* The teacher's dashboard (theirs, or – for an admin – the teacher named in the link). */
function admin_earn_dashboard($csrf, $settings, $email, $own) {
    $t = earn_totals($email);
    $daily = earn_daily($email, 30);
    $byExam = earn_by_exam($email);
    $recent = earn_recent($email, 30);
    $payouts = payouts_for($email, 30);
    $row = payout_staff_row($email) ?: [];
    $d = payout_details($row);
    $pct = earn_percent($settings);
    $fee = exam_site_fee_paise($settings);
    $min = earn_min_paise($settings);
    $open = array_values(array_filter($payouts, function ($p) { return $p['status'] === 'requested'; }));
    $hidden = '<input type="hidden" name="csrf" value="' . h($csrf) . '">';
    $chart = array_map(function ($r) { return [date('j M', strtotime($r[0])), round($r[1] / 100, 2)]; }, $daily);
    $since = substr(earn_since(), 0, 10);
    ?>
        <?php if (!$own): ?><p><a href="admin.php?view=payouts">← Teacher earnings</a></p><h2><?= h(($row['name'] ?? '') ?: $email) ?></h2><?php endif; ?>
        <div class="grid grid-4 admin-stats admin-section-first earn-stats">
          <div class="card stat"><span class="admin-num"><?= h(earn_money($t['today'])) ?></span>Today<?= $t['students_today'] ? ' · ' . (int) $t['students_today'] . ' paid exam' . ($t['students_today'] > 1 ? 's' : '') : '' ?></div>
          <div class="card stat"><span class="admin-num"><?= h(earn_money($t['month'])) ?></span>This month</div>
          <div class="card stat"><span class="admin-num"><?= h(earn_money($t['earned'])) ?></span>Earned in all</div>
          <div class="card stat earn-wallet"><span class="admin-num"><?= h(earn_money($t['balance'])) ?></span>💰 In your wallet now</div>
        </div>
        <p class="small muted">Your share: <strong><?= $pct ?>%</strong> of every exam fee a student pays for one of your exams<?= $fee > 0 ? ' (an exam fee of ' . h(shop_rupees($fee)) . ' gives you ' . h(earn_money((int) floor($fee * $pct / 100))) . ')' : '' ?>.
          It goes into your wallet by itself when the payment is approved, and goes back out if the fee is given back to the student. Fees paid from <?= h($since) ?> on count.
          <?php if ($t['requested'] + $t['approved']): ?> <?= h(earn_money($t['requested'] + $t['approved'])) ?> is held for payouts on their way.<?php endif; ?>
          Paid to you in all: <?= h(earn_money($t['paid'])) ?>.</p>

        <div class="grid grid-2 admin-section">
          <div class="card">
            <h2>The last 30 days (₹)</h2>
            <?= array_sum(array_column($daily, 1)) ? admin_bars($chart, '', null) : '<p class="muted small">No exam fees in the last 30 days yet.</p>' ?>
          </div>
          <div class="card">
            <h2>Exam by exam</h2>
            <?php if (!$byExam): ?><p class="muted small">Nothing earned yet. When a student pays for one of your exams, your share shows here.</p><?php else: ?>
            <div class="admin-table" tabindex="0"><table>
              <thead><tr><th>Exam</th><th>Paid exams</th><th>Fees</th><th>Your share</th></tr></thead>
              <tbody><?php foreach ($byExam as $r): ?>
                <tr><td><?= h($r['title']) ?></td><td><?= (int) $r['fees'] ?></td><td><?= h(earn_money($r['paid'])) ?></td><td><strong><?= h(earn_money($r['share'])) ?></strong></td></tr>
              <?php endforeach; ?></tbody>
            </table></div>
            <?php endif; ?>
          </div>
        </div>

        <?php if ($own): ?>
        <div class="grid grid-2 admin-section">
          <div class="card earn-ask" id="ask">
            <h2>🙋 Ask for approval</h2>
            <p class="small">Ask the admin to pay you. The admin approves it, sends the money to your UPI (PhonePe, Google Pay or any UPI app), your UPI QR code or your bank account, then marks it paid with the transaction number. You see every step.</p>
            <?php if ($open): ?>
              <p>You asked for <strong><?= h(earn_money($open[0]['amount_paise'])) ?></strong> on <?= h(substr((string) $open[0]['requested_at'], 0, 16)) ?>. It waits for the admin’s approval.</p>
              <form method="post" action="admin.php" data-confirm="Cancel this payout? The money goes back to your wallet."><?= $hidden ?><input type="hidden" name="payout" value="<?= h($open[0]['id']) ?>">
                <button class="btn btn-ghost btn-sm" name="action" value="earn_cancel">Cancel it</button></form>
            <?php elseif ($t['balance'] < $min): ?>
              <p><span class="btn btn-primary btn-lg earn-ask-btn" aria-disabled="true" title="Not yet: see why below" style="opacity:.5;cursor:not-allowed">🙋 Ask for approval</span></p>
              <p class="muted">Your wallet has <?= h(earn_money($t['balance'])) ?>. You can ask for approval from <?= h(shop_rupees($min)) ?> (the smallest amount the admin allows).</p>
              <p class="small"><a href="teacher_withdrawal_system.php?mode=me">Your withdrawals and where to be paid →</a></p>
            <?php else: ?>
              <p><a class="btn btn-primary btn-lg earn-ask-btn" href="teacher_withdrawal_system.php?mode=me#ask">🙋 Ask for approval</a></p>
              <p class="small muted">Up to <?= h(earn_money($t['balance'])) ?>. You choose the amount and how to be paid (PhonePe, Google Pay, any UPI app, QR code or bank transfer). The amount is held in your wallet at once, so it cannot be asked for twice.</p>
            <?php endif; ?>
          </div>
          <div class="card" id="details">
            <h2>Where to send your money</h2>
            <p class="small muted">Only you and the admins see this.</p>
            <form method="post" action="admin.php" autocomplete="off"><?= $hidden ?>
              <div class="field"><label for="e-upi">UPI ID</label><input type="text" id="e-upi" name="upi" maxlength="100" placeholder="name@okaxis" value="<?= h($d['upi']) ?>"></div>
              <p class="small muted">And / or a bank account:</p>
              <div class="field"><label for="e-name">Name on the account</label><input type="text" id="e-name" name="account_name" maxlength="150" value="<?= h($d['name']) ?>"></div>
              <div class="field"><label for="e-acc">Account number</label><input type="text" id="e-acc" name="account_number" inputmode="numeric" maxlength="20" value="<?= h($d['account']) ?>"></div>
              <div class="field"><label for="e-ifsc">IFSC code</label><input type="text" id="e-ifsc" name="ifsc" maxlength="11" placeholder="SBIN0001234" value="<?= h($d['ifsc']) ?>"></div>
              <div class="field"><label for="e-bank">Bank and branch (optional)</label><input type="text" id="e-bank" name="bank" maxlength="100" value="<?= h($d['bank']) ?>"></div>
              <button class="btn btn-ghost" name="action" value="earn_details">Save</button>
            </form>
          </div>
        </div>
        <?php endif; ?>

        <div class="admin-section" id="payouts">
          <h2>Payouts</h2>
          <?php if (!$payouts): ?><p class="muted small">No payouts yet.</p><?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>Asked</th><th>Amount</th><th>To</th><th>Status</th><th>Reference</th></tr></thead>
            <tbody><?php foreach ($payouts as $p): ?>
              <tr><td class="small nowrap"><?= h(substr((string) $p['requested_at'], 0, 16)) ?></td><td><strong><?= h(earn_money($p['amount_paise'])) ?></strong></td>
                <td class="small"><?= h(payout_to_text($p)) ?></td><td><?= admin_earn_status($p['status']) ?><?= (string) $p['admin_note'] !== '' ? '<br><span class="small">' . h($p['admin_note']) . '</span>' : '' ?></td>
                <td class="small"><?= h((string) $p['reference']) ?><?= $p['paid_at'] ? '<br><span class="muted">' . h(substr((string) $p['paid_at'], 0, 10)) . '</span>' : '' ?></td></tr>
            <?php endforeach; ?></tbody>
          </table></div>
          <?php endif; ?>
        </div>

        <div class="admin-section">
          <h2>Latest exam fees</h2>
          <?php if (!$recent): ?><p class="muted small">None yet.</p><?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>When</th><th>Exam</th><th>Student</th><th>Fee</th><th>Your share</th></tr></thead>
            <tbody><?php foreach ($recent as $r): ?>
              <tr><td class="small nowrap"><?= h(substr((string) $r['earned_at'], 0, 16)) ?></td><td><?= h($r['title']) ?></td>
                <td class="small"><?= h((string) $r['student_name'] !== '' ? $r['student_name'] : sec_mask_email($r['student'])) ?></td>
                <td><?= h(earn_money($r['paid_paise'])) ?></td>
                <td><strong><?= h(earn_money($r['share_paise'])) ?></strong><?= $r['kind'] === 'back' ? ' <span class="tag">fee given back</span>' : ' <span class="small muted">(' . (int) $r['percent'] . '%)</span>' ?></td></tr>
            <?php endforeach; ?></tbody>
          </table></div>
          <?php endif; ?>
        </div>
<?php
}

/* Requests waiting on the withdrawal approvals page (teacher_withdrawal_system.php), or 0 before its first visit. */
function admin_earn_open_requests() {
    static $n = null;
    if ($n === null) {
        try {
            $n = (int) db()->query("SELECT COUNT(*) FROM teacher_withdrawal_requests WHERE status IN ('PENDING', 'UNDER_REVIEW', 'APPROVED', 'PAYMENT_PROCESSING')")->fetchColumn();
        } catch (Throwable $e) {
            $n = 0;                                  // its tables are made on its first visit
        }
    }
    return $n;
}

/* The admins' page: the share, payout requests, every teacher's wallet and the history. */
function admin_earn_payouts($csrf, $settings) {
    $teachers = earn_teachers();
    $payouts = payouts_all(200);
    $sum = earn_site_summary(30);
    $names = [];
    foreach ($teachers as $t) {
        $names[$t['email']] = $t['name'];
    }
    $waiting = array_values(array_filter($payouts, function ($p) { return in_array($p['status'], ['requested', 'approved'], true); }));
    $done = array_values(array_filter($payouts, function ($p) { return !in_array($p['status'], ['requested', 'approved'], true); }));
    $hidden = '<input type="hidden" name="csrf" value="' . h($csrf) . '">';
    $owed = array_sum(array_map(function ($t) { return max(0, $t['balance']); }, $teachers));
    $pct = earn_percent($settings);
    ?>
        <?php if (!earn_on($settings)): ?><p class="notice admin-error admin-section-first">Teacher earnings are turned off (Administrator → Addons): no new shares go into the teachers’ wallets.</p><?php endif; ?>
        <div class="grid grid-4 admin-stats admin-section-first">
          <a class="card stat" href="#requests"><span class="admin-num<?= $waiting ? ' admin-warn' : '' ?>"><?= count($waiting) ?></span>Payouts waiting for you</a>
          <div class="card stat"><span class="admin-num"><?= h(earn_money($owed)) ?></span>In the teachers’ wallets</div>
          <div class="card stat"><span class="admin-num"><?= h(earn_money($sum['paid'])) ?></span>Teachers’ exam fees, last 30 days</div>
          <div class="card stat"><span class="admin-num"><?= h(earn_money($sum['share'])) ?></span>Their share, last 30 days</div>
        </div>

        <div class="card admin-section earn-approvals">
          <h2>✅ Withdrawal approvals</h2>
          <p>Teachers press <strong>🙋 Ask for approval</strong> on their My earnings page. Their requests wait for you on the approvals page: <strong>Accept</strong>, <strong>Hold</strong> or <strong>Reject</strong>.
            After you accept, it shows the teacher’s UPI ID, UPI number, QR code and bank account, with buttons that open PhonePe, Google Pay or any UPI app with the amount filled in.
            Send the money, then type the transaction number (UTR) and mark it <strong>Paid</strong>. The teacher sees each step.</p>
          <p><a class="btn btn-primary" href="teacher_withdrawal_system.php">Open withdrawal approvals<?= admin_earn_open_requests() ? ' (' . admin_earn_open_requests() . ' waiting)' : '' ?></a></p>
        </div>

        <div class="admin-section" id="requests">
          <h2>Payout requests (<?= count($waiting) ?>)</h2>
          <p class="small muted">Send the money yourself by UPI or bank transfer (on a phone, “Pay by UPI” opens your UPI app with the amount filled in),
            then type the UTR / reference number and press “Mark paid”. The teacher is emailed at each step. Refusing puts the money back in their wallet.</p>
          <?php if (!$waiting): ?><p class="muted small">No payout is waiting.</p><?php endif; ?>
          <?php foreach ($waiting as $p): $name = $names[$p['email']] ?? $p['email']; $link = payout_upi_link($p, $name); $bal = earn_totals($p['email']); ?>
          <div class="card payout-card">
            <div class="admin-head"><h3 style="margin:0"><?= h(earn_money($p['amount_paise'])) ?> for <?= h($name) ?></h3><?= admin_earn_status($p['status']) ?></div>
            <p class="small muted" style="margin:4px 0"><?= h($p['email']) ?> · asked <?= h(substr((string) $p['requested_at'], 0, 16)) ?> · left in the wallet after this: <?= h(earn_money($bal['balance'])) ?>
              · <a href="<?= h(admin_url(['view' => 'earnings', 'teacher' => $p['email']])) ?>">their earnings</a></p>
            <p class="payout-to"><strong>Send to:</strong> <?= h(payout_to_text($p, true)) ?></p>
            <?php if ((string) $p['note'] !== ''): ?><p class="small">They wrote: “<?= h($p['note']) ?>”</p><?php endif; ?>
            <?php if ($link !== ''): ?><p><a class="btn btn-ghost btn-sm" href="<?= h($link) ?>">📱 Pay by UPI (on a phone)</a></p><?php endif; ?>
            <form method="post" action="admin.php" class="payout-form" autocomplete="off"><?= $hidden ?><input type="hidden" name="payout" value="<?= h($p['id']) ?>">
              <div class="grid grid-2">
                <div class="field"><label for="ref-<?= h($p['id']) ?>">UTR / reference number of the money you sent</label><input type="text" id="ref-<?= h($p['id']) ?>" name="reference" maxlength="60"></div>
                <div class="field"><label for="note-<?= h($p['id']) ?>">Note for the teacher (optional)</label><input type="text" id="note-<?= h($p['id']) ?>" name="admin_note" maxlength="300"></div>
              </div>
              <div class="btn-row">
                <button class="btn btn-primary btn-sm" name="action" value="payout_paid">✅ Mark paid</button>
                <?php if ($p['status'] === 'requested'): ?><button class="btn btn-ghost btn-sm" name="action" value="payout_approve">Approve (I send it later)</button><?php endif; ?>
              </div>
            </form>
            <form method="post" action="admin.php" class="payout-refuse" data-confirm="Refuse this payout? The money goes back to the teacher’s wallet."><?= $hidden ?>
              <input type="hidden" name="payout" value="<?= h($p['id']) ?>">
              <input type="text" name="admin_note" maxlength="300" placeholder="Why (optional)" aria-label="Why you refuse it (optional)">
              <button class="btn btn-ghost btn-sm admin-danger" name="action" value="payout_reject">Refuse</button>
            </form>
          </div>
          <?php endforeach; ?>
        </div>

        <div class="grid grid-2 admin-section">
          <div class="card" id="share">
            <h2>The teacher’s share</h2>
            <form method="post" action="admin.php"><?= $hidden ?>
              <div class="field"><label for="es-pct">Teacher’s share of each exam fee (%)</label>
                <input type="number" id="es-pct" name="teacher_share" min="0" max="100" step="1" required value="<?= $pct ?>"></div>
              <div class="field"><label for="es-min">Smallest payout a teacher may ask for (₹)</label>
                <input type="number" id="es-min" name="payout_min" min="1" step="1" required value="<?= (int) (earn_min_paise($settings) / 100) ?>"></div>
              <button class="btn btn-primary" name="action" value="earn_settings">Save</button>
            </form>
            <p class="small muted">For example, an exam fee of ₹10 gives the teacher who made the exam ₹<?= h(fmt_num(10 * $pct / 100)) ?>, and the rest stays with you.
              Exams of the main admin earn nothing for anyone. Fees paid from <?= h(substr(earn_since(), 0, 10)) ?> on count.</p>
          </div>
          <div class="card">
            <h2>Teachers’ wallets</h2>
            <?php if (!$teachers): ?><p class="muted small">No teachers yet.</p><?php else: ?>
            <div class="admin-table" tabindex="0"><table>
              <thead><tr><th>Teacher</th><th>Today</th><th>Earned</th><th>Paid</th><th>Wallet</th></tr></thead>
              <tbody><?php foreach ($teachers as $t): ?>
                <tr><td><a href="<?= h(admin_url(['view' => 'earnings', 'teacher' => $t['email']])) ?>"><?= h($t['name']) ?></a></td>
                  <td><?= h(earn_money($t['today'])) ?></td><td><?= h(earn_money($t['earned'])) ?></td><td><?= h(earn_money($t['paid'])) ?></td>
                  <td><strong><?= h(earn_money($t['balance'])) ?></strong></td></tr>
              <?php endforeach; ?></tbody>
            </table></div>
            <?php endif; ?>
          </div>
        </div>

        <div class="admin-section" id="history">
          <h2>Payout history</h2>
          <?php if (!$done): ?><p class="muted small">None yet.</p><?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>Asked</th><th>Teacher</th><th>Amount</th><th>To</th><th>Status</th><th>Reference</th></tr></thead>
            <tbody><?php foreach ($done as $p): ?>
              <tr><td class="small nowrap"><?= h(substr((string) $p['requested_at'], 0, 16)) ?></td><td><?= h($names[$p['email']] ?? $p['email']) ?></td>
                <td><?= h(earn_money($p['amount_paise'])) ?></td><td class="small"><?= h(payout_to_text($p)) ?></td><td><?= admin_earn_status($p['status']) ?></td>
                <td class="small"><?= h((string) $p['reference']) ?><?= $p['paid_at'] ? '<br><span class="muted">' . h(substr((string) $p['paid_at'], 0, 16)) . '</span>' : '' ?></td></tr>
            <?php endforeach; ?></tbody>
          </table></div>
          <?php endif; ?>
        </div>
<?php
}

function admin_earn_render($view, $csrf, $settings) {
    $staff = $GLOBALS['admin_staff'] ?? null;
    $isAdmin = !$staff || $staff['role'] === 'admin';
    try {
        earn_sync($settings);
        if ($view === 'payouts') {
            admin_earn_payouts($csrf, $settings);
            return;
        }
        $teacher = is_scalar($_GET['teacher'] ?? null) ? strtolower(trim((string) $_GET['teacher'])) : '';
        if ($isAdmin && $teacher !== '') {
            admin_earn_dashboard($csrf, $settings, $teacher, false);       // an admin looks at a teacher's earnings
            return;
        }
        if (!$staff) {
            echo '<div class="card admin-section-first"><p>The main admin keeps the rest of every exam fee, so there is no wallet here. ',
                 'The teachers’ earnings and payouts are in <a href="admin.php?view=payouts">Teacher earnings</a>.</p></div>';
            return;
        }
        if (!earn_on($settings)) {
            echo '<p class="notice admin-section-first">Teacher earnings are turned off by the website owner. What is already in your wallet stays there.</p>';
        }
        admin_earn_dashboard($csrf, $settings, $staff['email'], true);
    } catch (DbUnavailable | PDOException $e) {
        echo '<div class="card"><p class="notice admin-error">The database cannot be used just now. Please try again later.</p></div>';
    }
}
