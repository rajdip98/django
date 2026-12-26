<?php
/* Admin: all teacher wallets, one wallet's ledger, adjustments, reconciliation. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/api/wallet-api.php';
$user = tm_page_guard('admin');
$teacherId = (int) ($_GET['teacher_id'] ?? 0);
tm_page_start($user, 'admin', 'Wallets', 'wallets');
if ($teacherId > 0):
    $t = tm_one('SELECT id, name, email, status FROM tm_teacher_profiles WHERE id = ?', [$teacherId]);
    if (!$t) {
        throw new TmNotFound('Teacher not found.');
    }
    $w = tm_wallet_summary($teacherId);
    $tx = tm_list_wallet_transactions($teacherId, $_GET);
    $problems = tm_wallet_reconcile($teacherId);
?>
<p><a href="<?= tm_h(tm_url('admin/wallet-management.php')) ?>">← All wallets</a></p>
<h2><?= tm_h($t['name']) ?> <span class="tm-muted tm-small"><?= tm_h($t['email']) ?></span></h2>
<?php if ($problems): ?><div class="tm-warning">This wallet does not match its ledger. Please check the audit log.</div><?php endif; ?>
<div class="tm-stats">
  <?= tm_stat('Balance', tm_money($w['balance_paise']), 'owned by the teacher', 'ok') ?>
  <?= tm_stat('Available', tm_money($w['available_paise']), 'can be withdrawn') ?>
  <?= tm_stat('Held', tm_money($w['reserved_paise']), 'for open withdrawals', $w['reserved_paise'] ? 'warn' : '') ?>
  <?= tm_stat('Earned', tm_money($w['total_earned_paise']), 'after refunds') ?>
  <?= tm_stat('Withdrawn', tm_money($w['total_withdrawn_paise']), 'paid out') ?>
  <?= tm_stat('Adjusted', tm_money($w['total_adjusted_paise']), 'by the admin') ?>
</div>
<section class="tm-card"><h2>Adjust this wallet</h2>
  <div class="tm-warning">Use only to correct a mistake. The reason, the amount and your name are saved in the audit log and shown to the teacher.</div>
  <?= tm_form_open('wallet-api.php', 'adjust', ['class' => 'tm-form', 'data-confirm' => 'Change this teacher\'s wallet?']) ?>
    <input type="hidden" name="teacher_id" value="<?= (int) $teacherId ?>">
    <div class="tm-form-row">
      <label>Direction <select name="direction"><option value="credit">Add money</option><option value="debit">Take money</option></select></label>
      <label>Amount (₹) <input name="amount" required inputmode="decimal" data-adjust></label>
      <label>Reason (required) <input name="reason" required minlength="5" maxlength="200"></label>
    </div>
    <p id="tm-adjust-hint" class="tm-muted tm-small" aria-live="polite"></p>
    <div><button class="tm-btn" type="submit">Save adjustment</button></div>
  </form></section>
<section class="tm-card"><div class="tm-card-head"><h2>Ledger transactions</h2>
  <a class="tm-btn tm-btn-small tm-btn-ghost" href="<?= tm_h(tm_url('api/wallet-api.php', ['action' => 'statement', 'teacher_id' => $teacherId])) ?>">Statement CSV</a></div>
  <div class="tm-table-wrap"><table class="tm-table"><thead><tr><th>When</th><th>Type</th><th>Description</th><th class="tm-right">Change</th><th class="tm-right">Held</th><th class="tm-right">Balance after</th><th>By</th></tr></thead><tbody>
  <?php if (!$tx['rows']): ?><tr class="tm-empty-row"><td colspan="7">No transactions yet.</td></tr><?php endif; ?>
  <?php foreach ($tx['rows'] as $r): ?><tr><td class="tm-small tm-nowrap"><?= tm_h(tm_time($r['created_at'])) ?></td><td><?= tm_h(tm_txn_label($r['txn_type'])) ?></td><td class="tm-small"><?= tm_h($r['description']) ?></td>
    <td class="tm-right"><?= tm_h(tm_money($r['balance_change'])) ?></td><td class="tm-right"><?= tm_h(tm_money($r['reserved_change'])) ?></td><td class="tm-right"><?= tm_h(tm_money($r['balance_after'])) ?></td><td class="tm-small tm-muted"><?= tm_h($r['created_by']) ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
  <?= tm_pager($tx['total'], $tx['list']) ?>
</section>
<?php else:
    $data = tm_list_wallets($user);
    $list = $data['list'];
    $check = isset($_GET['check']) ? tm_wallet_reconcile() : null;
    if ($check !== null) {
        tm_audit('wallet_reconcile', 'wallets', 'all', ['problems' => count($check)], $user);
    }
?>
<div class="tm-stats">
  <?= tm_stat('In all wallets', tm_money($data['totals']['balance']), 'owed to teachers', 'ok') ?>
  <?= tm_stat('Held for withdrawals', tm_money($data['totals']['reserved'])) ?>
  <?= tm_stat('Earned by teachers', tm_money($data['totals']['earned']), 'lifetime') ?>
  <?= tm_stat('Paid out', tm_money($data['totals']['withdrawn']), 'lifetime') ?>
</div>
<section class="tm-card">
  <div class="tm-card-head"><h2>Teacher wallets</h2><a class="tm-btn tm-btn-small tm-btn-ghost" href="?check=1">Check every wallet against the ledger</a></div>
  <?php if ($check !== null): ?><div class="<?= $check ? 'tm-warning' : 'tm-flash tm-flash-ok' ?>"><?= $check ? count($check) . ' problem(s): ' . tm_h(tm_json_encode(array_slice($check, 0, 5))) : 'Every wallet matches the double-entry ledger, and the ledger balances.' ?></div><?php endif; ?>
  <?= tm_filter_bar($list, [], 'Teacher name or email') ?>
  <div class="tm-table-wrap"><table class="tm-table"><thead><tr><th><?= tm_sort_link('Teacher', 'teacher', $list) ?></th><th class="tm-right"><?= tm_sort_link('Balance', 'balance', $list) ?></th><th class="tm-right"><?= tm_sort_link('Held', 'reserved', $list) ?></th><th class="tm-right"><?= tm_sort_link('Earned', 'earned', $list) ?></th><th class="tm-right">Withdrawn</th><th class="tm-right">Adjusted</th><th>Actions</th></tr></thead><tbody>
  <?php if (!$data['rows']): ?><tr class="tm-empty-row"><td colspan="7">No teachers.</td></tr><?php endif; ?>
  <?php foreach ($data['rows'] as $r): ?><tr><td><strong><?= tm_h($r['name']) ?></strong> <?= tm_badge($r['status']) ?><br><span class="tm-muted tm-small"><?= tm_h($r['email']) ?></span></td>
    <td class="tm-right"><?= tm_h(tm_money($r['balance'])) ?></td><td class="tm-right"><?= tm_h(tm_money($r['reserved'])) ?></td><td class="tm-right"><?= tm_h(tm_money($r['earned'])) ?></td>
    <td class="tm-right"><?= tm_h(tm_money($r['withdrawn'])) ?></td><td class="tm-right"><?= tm_h(tm_money($r['adjusted'])) ?></td>
    <td class="tm-actions"><a class="tm-btn tm-btn-small tm-btn-ghost" href="?teacher_id=<?= (int) $r['teacher_id'] ?>">Open</a></td></tr><?php endforeach; ?>
  </tbody></table></div>
  <?= tm_pager($data['total'], $list) ?>
</section>
<?php endif;
tm_page_end(['wallet.js']);
