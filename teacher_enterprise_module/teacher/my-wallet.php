<?php
/* Teacher: my wallet — balances from the ledger, payout accounts, statement.
   Teachers can never change a balance themselves. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/api/wallet-api.php';
$user = tm_page_guard('teacher');
$t = tm_teacher_id($user);
$w = tm_wallet_summary($t);
$accounts = tm_all("SELECT * FROM tm_payout_accounts WHERE teacher_id = ? AND status = 'active' ORDER BY is_default DESC, id", [$t]);
$recent = tm_list_wallet_transactions($t, ['page' => 1]);
tm_page_start($user, 'teacher', 'My wallet', 'wallet');
?>
<div class="tm-wallet-cards">
  <div class="tm-wallet-card"><span>Available</span><strong><?= tm_h(tm_money($w['available_paise'])) ?></strong><small>You can withdraw this</small></div>
  <div class="tm-wallet-card tm-wc-held"><span>Pending (held)</span><strong><?= tm_h(tm_money($w['reserved_paise'])) ?></strong><small>In withdrawal requests</small></div>
  <div class="tm-wallet-card tm-wc-earned"><span>Total balance</span><strong><?= tm_h(tm_money($w['balance_paise'])) ?></strong><small>Available + held</small></div>
  <div class="tm-wallet-card tm-wc-out"><span>Withdrawn so far</span><strong><?= tm_h(tm_money($w['total_withdrawn_paise'])) ?></strong><small>Earned <?= tm_h(tm_money($w['total_earned_paise'])) ?><?= $w['total_adjusted_paise'] ? ' · adjusted ' . tm_h(tm_money($w['total_adjusted_paise'])) : '' ?></small></div>
</div>
<p><a class="tm-btn" href="<?= tm_h(tm_url('teacher/withdraw.php')) ?>">Withdraw money</a> <a class="tm-btn tm-btn-ghost" href="<?= tm_h(tm_url('api/wallet-api.php', ['action' => 'statement'])) ?>">Download statement (CSV)</a></p>
<div class="tm-grid tm-grid-2">
<section class="tm-card"><h2>Where to send my money</h2>
  <?php if (!$accounts): ?><p class="tm-muted">Add a UPI ID or bank account to withdraw.</p><?php endif; ?>
  <ul class="tm-list">
  <?php foreach ($accounts as $a): ?><li class="tm-catalogue-item"><div><?= tm_h(tm_payout_account_text($a)) ?> <?= $a['label'] ? '<span class="tm-muted tm-small">(' . tm_h($a['label']) . ')</span>' : '' ?> <?= $a['is_default'] ? tm_badge('default', 'ok') : '' ?></div>
    <div class="tm-actions"><?= $a['is_default'] ? '' : tm_button_form('wallet-api.php', 'payout_account_default', ['id' => $a['id']], 'Make default', 'tm-btn tm-btn-small tm-btn-ghost') ?>
      <?= tm_button_form('wallet-api.php', 'payout_account_remove', ['id' => $a['id']], 'Remove', 'tm-btn tm-btn-small tm-btn-ghost', 'Remove this payout account?') ?></div></li><?php endforeach; ?>
  </ul>
</section>
<section class="tm-card"><h2>Add a payout account</h2>
  <?= tm_form_open('wallet-api.php', 'payout_account_add', ['class' => 'tm-form']) ?>
    <label>Method <select name="method" data-show-when><option value="upi">UPI ID</option><option value="bank">Bank account</option></select></label>
    <div data-show-for="upi"><label>UPI ID <input name="upi_id" maxlength="100" placeholder="name@bank" required></label></div>
    <div data-show-for="bank" class="tm-form">
      <label>Name on the account <input name="account_holder" maxlength="120" required></label>
      <div class="tm-form-row"><label>Account number <input name="account_number" inputmode="numeric" maxlength="18" required autocomplete="off"></label><label>Account number again <input name="account_number_confirm" inputmode="numeric" maxlength="18" required autocomplete="off"></label></div>
      <div class="tm-form-row"><label>IFSC <input name="ifsc" maxlength="11" required></label><label>Bank name <input name="bank_name" maxlength="120"></label></div>
    </div>
    <label>Label (optional) <input name="label" maxlength="60" placeholder="e.g. My SBI"></label>
    <div><button class="tm-btn" type="submit">Save account</button></div>
  </form>
  <p class="tm-muted tm-small">Bank account numbers are stored encrypted. Only the payout operator sees the full number when paying you.</p>
</section>
</div>
<section class="tm-card"><div class="tm-card-head"><h2>Latest transactions</h2><a class="tm-btn tm-btn-small tm-btn-ghost" href="<?= tm_h(tm_url('teacher/transactions.php')) ?>">All transactions</a></div>
  <div class="tm-table-wrap"><table class="tm-table"><thead><tr><th>When</th><th>What</th><th class="tm-right">Change</th><th class="tm-right">Balance after</th></tr></thead><tbody>
  <?php if (!$recent['rows']): ?><tr class="tm-empty-row"><td colspan="4">No transactions yet.</td></tr><?php endif; ?>
  <?php foreach (array_slice($recent['rows'], 0, 8) as $r): ?><tr><td class="tm-small tm-nowrap"><?= tm_h(tm_time($r['created_at'])) ?></td><td><?= tm_h(tm_txn_label($r['txn_type'])) ?><br><span class="tm-muted tm-small"><?= tm_h($r['description']) ?></span></td><td class="tm-right"><?= tm_h(tm_money($r['balance_change'])) ?></td><td class="tm-right"><?= tm_h(tm_money($r['balance_after'])) ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
</section>
<?php tm_page_end(['teacher.js', 'wallet.js']);
