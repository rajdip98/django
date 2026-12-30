<?php
/* Admin: every student payment — check UPI payments, refund, export. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/api/payment-api.php';
$user = tm_page_guard('admin');
$data = tm_list_payments($user, $_GET);
$list = $data['list'];
$providers = tm_payment_providers();
tm_page_start($user, 'admin', 'Payments', 'payments');
?>
<div class="tm-help">A teacher's commission is created only when a payment is verified as successful — by the gateway's signed notification (Razorpay, PhonePe) or by you for UPI (check the UTR in your bank app first). The same payment can never pay a commission twice. A refund takes the teacher's share back once.</div>
<section class="tm-card"><h2>Payment methods</h2>
  <p><?php foreach (['upi' => 'UPI', 'razorpay' => 'Razorpay', 'phonepe' => 'PhonePe', 'mock' => 'Test payments'] as $key => $label): ?><?= tm_badge($label . (isset($providers[$key]) ? ' — on' : ' — off'), isset($providers[$key]) ? 'ok' : 'muted') ?> <?php endforeach; ?></p>
  <?php if (!tm_config('payments.upi.vpa')): ?><p class="tm-small tm-muted">UPI: set TM_UPI_VPA (your UPI ID) so students get a QR code / UPI link.</p><?php endif; ?>
  <p class="tm-muted tm-small">Switch a method on by putting its keys in the server's environment (see INSTALLATION.md). The test method works only outside production.</p>
</section>
<section class="tm-card">
  <form class="tm-filters" method="get">
    <input type="search" name="q" value="<?= tm_h($list['q']) ?>" placeholder="Order, payment id, UTR, student, exam" aria-label="Search">
    <select name="status" aria-label="Status"><?php foreach (['' => 'Every status', 'pending_verification' => 'UPI to check', 'success' => 'Successful', 'failed' => 'Failed', 'refunded' => 'Refunded', 'created' => 'Started, not paid'] as $k => $v): ?><option value="<?= $k ?>"<?= ($_GET['status'] ?? '') === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select>
    <select name="provider" aria-label="Method"><?php foreach (['' => 'Every method', 'upi' => 'UPI', 'razorpay' => 'Razorpay', 'phonepe' => 'PhonePe', 'mock' => 'Test'] as $k => $v): ?><option value="<?= $k ?>"<?= ($_GET['provider'] ?? '') === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select>
    <label class="tm-label">From <input type="date" name="from" value="<?= tm_h((string) ($_GET['from'] ?? '')) ?>"></label>
    <label class="tm-label">To <input type="date" name="to" value="<?= tm_h((string) ($_GET['to'] ?? '')) ?>"></label>
    <button class="tm-btn tm-btn-small" type="submit">Filter</button>
    <a class="tm-btn tm-btn-small tm-btn-ghost" href="<?= tm_h(tm_url('api/admin-api.php', ['action' => 'export', 'kind' => 'payments', 'from' => (string) ($_GET['from'] ?? ''), 'to' => (string) ($_GET['to'] ?? '')])) ?>">CSV</a>
  </form>
  <div class="tm-table-wrap"><table class="tm-table">
    <thead><tr><th><?= tm_sort_link('When', 'created', $list) ?></th><th>Student</th><th><?= tm_sort_link('Exam', 'exam', $list) ?> (teacher)</th><th class="tm-right"><?= tm_sort_link('Amount', 'amount', $list) ?></th><th>Method / reference</th><th><?= tm_sort_link('Status', 'status', $list) ?></th><th class="tm-right">Teacher got</th><th>Actions</th></tr></thead>
    <tbody>
    <?php if (!$data['rows']): ?><tr class="tm-empty-row"><td colspan="8">No payments.</td></tr><?php endif; ?>
    <?php foreach ($data['rows'] as $p): ?>
      <tr><td class="tm-small tm-nowrap"><?= tm_h(tm_time($p['created_at'])) ?><br><span class="tm-muted">#<?= (int) $p['id'] ?></span></td>
        <td><?= tm_h($p['student_name']) ?></td><td><?= tm_h($p['exam_title']) ?><br><span class="tm-muted tm-small"><?= tm_h($p['teacher_name']) ?></span></td>
        <td class="tm-right"><?= tm_h(tm_money($p['amount_paise'])) ?><?= (int) $p['refunded_paise'] ? '<br><span class="tm-small tm-muted">refunded ' . tm_h(tm_money($p['refunded_paise'])) . '</span>' : '' ?></td>
        <td class="tm-small"><?= tm_h($p['provider']) ?><br><span class="tm-mono"><?= tm_h((string) ($p['utr'] ?: $p['provider_payment_id'] ?: $p['provider_order_id'])) ?></span></td>
        <td><?= tm_badge($p['status'] === 'pending_verification' ? 'to check' : $p['status']) ?><?= $p['failure_reason'] ? '<br><span class="tm-small tm-muted">' . tm_h($p['failure_reason']) . '</span>' : '' ?></td>
        <td class="tm-right"><?= $p['teacher_share'] !== null ? tm_h(tm_money($p['teacher_share'])) : '—' ?></td>
        <td class="tm-actions">
        <?php if ($p['status'] === 'pending_verification'): ?>
          <?= tm_button_form('payment-api.php', 'verify_upi', ['id' => $p['id'], 'decision' => 'approve'], 'UTR is in my bank — approve', 'tm-btn tm-btn-small tm-btn-ok', 'Did you find this UTR and amount in your bank statement?') ?>
          <?= tm_form_open('payment-api.php', 'verify_upi', ['class' => 'tm-inline']) ?><input type="hidden" name="id" value="<?= (int) $p['id'] ?>"><input type="hidden" name="decision" value="reject"><input name="note" maxlength="255" required placeholder="Why not?" aria-label="Reason"> <button class="tm-btn tm-btn-small tm-btn-danger" type="submit">Reject</button></form>
        <?php elseif ($p['status'] === 'success' && (int) $p['refunded_paise'] < (int) $p['amount_paise']): ?>
          <?= tm_form_open('payment-api.php', 'refund', ['class' => 'tm-inline', 'data-confirm' => 'Refund this payment? The teacher\'s share of the refund is taken back from their wallet.']) ?><input type="hidden" name="id" value="<?= (int) $p['id'] ?>"><input name="amount" inputmode="decimal" placeholder="₹ (empty = all)" aria-label="Amount" class="tm-small"> <input name="reason" required maxlength="255" placeholder="Reason" aria-label="Reason"> <button class="tm-btn tm-btn-small tm-btn-ghost" type="submit">Refund</button></form>
        <?php endif; ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <?= tm_pager($data['total'], $list) ?>
</section>
<?php tm_page_end();
