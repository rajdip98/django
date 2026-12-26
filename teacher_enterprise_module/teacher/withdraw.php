<?php
/* Teacher: ask for a withdrawal. The amount is held at once (so it cannot
   be spent twice) and leaves the wallet only when the transfer is confirmed. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/api/withdrawal-api.php';
require_once dirname(__DIR__) . '/api/wallet-api.php';
$user = tm_page_guard('teacher');
$t = tm_teacher_id($user);
$w = tm_wallet_summary($t);
$min = (int) $w['settings']['min_withdrawal_paise'];
$accounts = tm_all("SELECT * FROM tm_payout_accounts WHERE teacher_id = ? AND status = 'active' ORDER BY is_default DESC, id", [$t]);
$data = tm_list_withdrawals($user, $_GET);
$list = $data['list'];
$open = (int) tm_val("SELECT COUNT(*) FROM tm_withdrawal_requests WHERE teacher_id = ? AND status IN ('pending', 'approved', 'processing')", [$t]);
tm_page_start($user, 'teacher', 'Withdraw', 'withdraw');
?>
<div class="tm-wallet-cards">
  <div class="tm-wallet-card"><span>Available</span><strong><?= tm_h(tm_money($w['available_paise'])) ?></strong><small>Smallest withdrawal <?= tm_h(tm_money($min)) ?></small></div>
  <div class="tm-wallet-card tm-wc-held"><span>Held</span><strong><?= tm_h(tm_money($w['reserved_paise'])) ?></strong><small><?= $open ?> open request(s), at most <?= TM_WITHDRAWAL_MAX_OPEN ?></small></div>
</div>
<section class="tm-card"><h2>New withdrawal</h2>
<?php if (!$accounts): ?>
  <p>First add a UPI ID or bank account in <a href="<?= tm_h(tm_url('teacher/my-wallet.php')) ?>">My wallet</a>.</p>
<?php elseif ($w['available_paise'] < $min): ?>
  <p class="tm-muted">You need at least <?= tm_h(tm_money($min)) ?> available to withdraw.</p>
<?php else: ?>
  <?= tm_form_open('withdrawal-api.php', 'request', ['class' => 'tm-form', 'data-confirm' => 'Send this withdrawal request?']) ?>
    <input type="hidden" name="idempotency_key" value="" data-auto>
    <div class="tm-form-row">
      <label>Amount (₹) <input id="tm-withdraw-amount" name="amount" required inputmode="decimal" placeholder="<?= tm_h(number_format($min / 100, 2, '.', '')) ?>"></label>
      <label>Send to <select name="payout_account_id" required><?php foreach ($accounts as $a): ?><option value="<?= (int) $a['id'] ?>"><?= tm_h(tm_payout_account_text($a)) ?></option><?php endforeach; ?></select></label>
    </div>
    <p><button type="button" class="tm-btn tm-btn-small tm-btn-ghost" data-fill-amount="<?= tm_h(number_format($w['available_paise'] / 100, 2, '.', '')) ?>" data-target="tm-withdraw-amount">Everything available</button></p>
    <p id="tm-withdraw-left" class="tm-muted tm-small" data-available="<?= tm_h(number_format($w['available_paise'] / 100, 2, '.', '')) ?>" aria-live="polite"></p>
    <label>Note to the admin (optional) <input name="note" maxlength="255"></label>
    <div><button class="tm-btn" type="submit">Request withdrawal</button></div>
  </form>
  <p class="tm-muted tm-small">What happens: the amount is held now → the admin approves → the admin sends it to your UPI / bank → once the bank confirms (reference number), it leaves your wallet. If the request is refused or the transfer fails, the money comes back to "available".</p>
<?php endif; ?>
</section>
<section class="tm-card"><h2>My withdrawals</h2>
  <?= tm_filter_bar($list, ['status' => ['' => 'Every status', 'open' => 'Open', 'paid' => 'Paid', 'rejected' => 'Refused', 'cancelled' => 'Cancelled', 'failed' => 'Failed']], 'Reference') ?>
  <div class="tm-table-wrap"><table class="tm-table"><thead><tr><th><?= tm_sort_link('Asked', 'created', $list) ?></th><th class="tm-right"><?= tm_sort_link('Amount', 'amount', $list) ?></th><th>To</th><th><?= tm_sort_link('Status', 'status', $list) ?></th><th>Reference / note</th><th>Actions</th></tr></thead><tbody>
  <?php if (!$data['rows']): ?><tr class="tm-empty-row"><td colspan="6">No withdrawals yet.</td></tr><?php endif; ?>
  <?php foreach ($data['rows'] as $r): ?><tr><td class="tm-small tm-nowrap"><?= tm_h(tm_time($r['created_at'])) ?></td><td class="tm-right"><?= tm_h(tm_money($r['amount_paise'])) ?></td><td class="tm-small"><?= tm_h((string) $r['account_snapshot']) ?></td>
    <td><?= tm_badge($r['status']) ?><?= $r['paid_at'] ? '<br><span class="tm-small tm-muted">' . tm_h(tm_time($r['paid_at'])) . '</span>' : '' ?></td>
    <td class="tm-small"><?= $r['reference_id'] ? '<span class="tm-mono">' . tm_h($r['reference_id']) . '</span><br>' : '' ?><?= tm_h((string) $r['admin_note']) ?></td>
    <td class="tm-actions"><?= $r['status'] === 'pending' ? tm_button_form('withdrawal-api.php', 'cancel', ['id' => $r['id']], 'Cancel', 'tm-btn tm-btn-small tm-btn-ghost', 'Cancel this request? The money goes back to available.') : '' ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
  <?= tm_pager($data['total'], $list) ?>
</section>
<?php tm_page_end(['teacher.js', 'wallet.js', 'withdrawal.js']);
