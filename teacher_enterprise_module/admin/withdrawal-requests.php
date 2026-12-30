<?php
/* Admin: teachers' withdrawal requests — approve, refuse, send, confirm. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/api/withdrawal-api.php';
$user = tm_page_guard('admin');
$details = null;
if (!empty($_GET['details']) && ctype_digit((string) $_GET['details'])) {
    $details = tm_withdrawal_payout_details($user, (int) $_GET['details']);   // audited; payout operators only
    $details['id'] = (int) $_GET['details'];
}
$filters = $_GET + ['status' => 'open'];
$data = tm_list_withdrawals($user, $filters);
$list = $data['list'];
$provider = (string) tm_config('payouts.provider', 'manual');
$operator = tm_is_payout_operator($user);
tm_page_start($user, 'admin', 'Withdrawal requests', 'withdrawals');
?>
<div class="tm-help">Steps: <strong>1.</strong> Approve (or refuse) — <strong>2.</strong> Send the money (by hand in your bank / UPI app<?= $provider === 'razorpayx' ? ', or through RazorpayX' : '' ?>) — <strong>3.</strong> Confirm with the bank reference (UTR). The money stays held in the teacher's wallet until the transfer is confirmed; it leaves the wallet only then. If the transfer fails, mark it failed and the money goes back to "available".</div>
<?php if (!$operator): ?><div class="tm-warning">You are not on the payout operator list (TM_PAYOUT_OPERATORS), so you can approve but not see full bank details or confirm transfers.</div><?php endif; ?>
<?php if ($details): ?>
<section class="tm-card"><h2>Pay request #<?= (int) $details['id'] ?></h2>
  <dl class="tm-kv"><dt>Amount</dt><dd><?= tm_h($details['amount']) ?></dd><dt>Method</dt><dd><?= tm_h(strtoupper($details['method'])) ?></dd>
  <?php if ($details['method'] === 'upi'): ?><dt>UPI ID</dt><dd class="tm-mono"><?= tm_h((string) $details['upi_id']) ?> <button type="button" class="tm-btn tm-btn-small tm-btn-ghost" data-copy="<?= tm_h((string) $details['upi_id']) ?>">Copy</button></dd>
  <?php else: ?><dt>Account holder</dt><dd><?= tm_h((string) $details['account_holder']) ?></dd><dt>Account number</dt><dd class="tm-mono"><?= tm_h((string) $details['account_number']) ?> <button type="button" class="tm-btn tm-btn-small tm-btn-ghost" data-copy="<?= tm_h((string) $details['account_number']) ?>">Copy</button></dd>
    <dt>IFSC</dt><dd class="tm-mono"><?= tm_h((string) $details['ifsc']) ?></dd><dt>Bank</dt><dd><?= tm_h((string) $details['bank_name']) ?></dd><?php endif; ?></dl>
  <p class="tm-muted tm-small">Viewing these details was written to the audit log.</p>
</section>
<?php endif; ?>
<section class="tm-card">
  <?= tm_filter_bar($list, ['status' => ['open' => 'Open (to do)', '' => 'Every status', 'pending' => 'Waiting', 'approved' => 'Approved', 'processing' => 'Being sent', 'paid' => 'Paid', 'rejected' => 'Refused', 'cancelled' => 'Cancelled', 'failed' => 'Failed']], 'Teacher, reference or account') ?>
  <div class="tm-table-wrap"><table class="tm-table">
    <thead><tr><th><?= tm_sort_link('Teacher', 'teacher', $list) ?></th><th class="tm-right"><?= tm_sort_link('Amount', 'amount', $list) ?></th><th>Pay to</th><th><?= tm_sort_link('Asked', 'created', $list) ?></th><th><?= tm_sort_link('Status', 'status', $list) ?></th><th>Notes</th><th>Actions</th></tr></thead>
    <tbody>
    <?php if (!$data['rows']): ?><tr class="tm-empty-row"><td colspan="7">Nothing to show.</td></tr><?php endif; ?>
    <?php foreach ($data['rows'] as $w): ?>
      <tr><td><strong><?= tm_h($w['teacher_name']) ?></strong><br><span class="tm-muted tm-small">#<?= (int) $w['id'] ?></span></td>
        <td class="tm-right"><strong><?= tm_h(tm_money($w['amount_paise'])) ?></strong></td>
        <td class="tm-small"><?= tm_h((string) $w['account_snapshot']) ?></td>
        <td class="tm-small tm-nowrap"><?= tm_h(tm_time($w['created_at'])) ?></td>
        <td><?= tm_badge($w['status']) ?><?= $w['payout_provider'] ? '<br><span class="tm-muted tm-small">' . tm_h($w['payout_provider'] . ': ' . $w['payout_status']) . '</span>' : '' ?>
          <?= $w['reference_id'] ? '<br><span class="tm-small tm-mono">Ref ' . tm_h($w['reference_id']) . '</span>' : '' ?></td>
        <td class="tm-small"><?= $w['teacher_note'] ? 'Teacher: ' . tm_h($w['teacher_note']) . '<br>' : '' ?><?= $w['admin_note'] ? 'Admin: ' . tm_h($w['admin_note']) : '' ?></td>
        <td class="tm-actions">
        <?php if ($w['status'] === 'pending'): ?>
          <?= tm_button_form('withdrawal-api.php', 'approve', ['id' => $w['id']], 'Approve', 'tm-btn tm-btn-small tm-btn-ok') ?>
          <?= tm_form_open('withdrawal-api.php', 'reject', ['class' => 'tm-inline', 'data-confirm' => 'Refuse this request? The money goes back to the teacher\'s available balance.']) ?><input type="hidden" name="id" value="<?= (int) $w['id'] ?>"><input name="note" required maxlength="255" placeholder="Reason" aria-label="Reason"> <button class="tm-btn tm-btn-small tm-btn-danger" type="submit">Refuse</button></form>
        <?php elseif ($w['status'] === 'approved'): ?>
          <?php if ($operator): ?><a class="tm-btn tm-btn-small tm-btn-ghost" href="?details=<?= (int) $w['id'] ?>">Bank details</a><?php endif; ?>
          <?= tm_button_form('withdrawal-api.php', 'start_payout', ['id' => $w['id'], 'provider' => 'manual'], 'I am sending it by hand', 'tm-btn tm-btn-small') ?>
          <?php if ($provider === 'razorpayx'): ?><?= tm_button_form('withdrawal-api.php', 'start_payout', ['id' => $w['id'], 'provider' => 'razorpayx'], 'Send with RazorpayX', 'tm-btn tm-btn-small', 'Send this money now through RazorpayX?') ?><?php endif; ?>
          <?php if ($provider === 'mock' && !tm_is_production()): ?><?= tm_button_form('withdrawal-api.php', 'start_payout', ['id' => $w['id'], 'provider' => 'mock'], 'Test payout (mock)', 'tm-btn tm-btn-small tm-btn-ghost') ?><?php endif; ?>
          <?= tm_form_open('withdrawal-api.php', 'reject', ['class' => 'tm-inline', 'data-confirm' => 'Refuse this request?']) ?><input type="hidden" name="id" value="<?= (int) $w['id'] ?>"><input name="note" required maxlength="255" placeholder="Reason" aria-label="Reason"> <button class="tm-btn tm-btn-small tm-btn-danger" type="submit">Refuse</button></form>
        <?php elseif ($w['status'] === 'processing'): ?>
          <?php if ($operator): ?><a class="tm-btn tm-btn-small tm-btn-ghost" href="?details=<?= (int) $w['id'] ?>">Bank details</a>
          <?php if ($w['payout_provider'] === 'manual'): ?>
          <?= tm_form_open('withdrawal-api.php', 'confirm_paid', ['class' => 'tm-inline', 'data-confirm' => 'Confirm the money has reached the teacher? Their wallet will go down by this amount.']) ?><input type="hidden" name="id" value="<?= (int) $w['id'] ?>"><input name="reference" required minlength="6" maxlength="40" placeholder="UTR / bank reference" aria-label="Bank reference"> <button class="tm-btn tm-btn-small tm-btn-ok" type="submit">Confirm paid</button></form>
          <?php else: ?><span class="tm-muted tm-small">Waiting for <?= tm_h((string) $w['payout_provider']) ?> to confirm.</span><?php endif; ?>
          <?= tm_form_open('withdrawal-api.php', 'mark_failed', ['class' => 'tm-inline', 'data-confirm' => 'Mark this transfer as failed? The money goes back to the teacher\'s available balance.']) ?><input type="hidden" name="id" value="<?= (int) $w['id'] ?>"><input name="reason" required maxlength="255" placeholder="What went wrong" aria-label="Reason"> <button class="tm-btn tm-btn-small tm-btn-danger" type="submit">Failed</button></form>
          <?php endif; ?>
        <?php endif; ?>
        </td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <?= tm_pager($data['total'], $list) ?>
</section>
<?php tm_page_end(['withdrawal.js']);
