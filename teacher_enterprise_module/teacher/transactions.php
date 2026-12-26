<?php
/* Teacher: every wallet transaction (from the double-entry ledger). */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/api/wallet-api.php';
$user = tm_page_guard('teacher');
$t = tm_teacher_id($user);
$data = tm_list_wallet_transactions($t, $_GET);
$list = $data['list'];
tm_page_start($user, 'teacher', 'Transactions', 'transactions');
?>
<section class="tm-card">
  <form class="tm-filters" method="get">
    <select name="type" aria-label="Type"><?php foreach (['' => 'Every kind', 'commission' => 'Exam earnings', 'commission_reversal' => 'Refunds taken back', 'withdrawal_hold' => 'Withdrawals held', 'withdrawal_release' => 'Withdrawals returned', 'withdrawal_payout' => 'Paid out', 'adjustment' => 'Admin adjustments'] as $k => $v): ?><option value="<?= $k ?>"<?= ($_GET['type'] ?? '') === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select>
    <label class="tm-label">From <input type="date" name="from" value="<?= tm_h((string) ($_GET['from'] ?? '')) ?>"></label>
    <label class="tm-label">To <input type="date" name="to" value="<?= tm_h((string) ($_GET['to'] ?? '')) ?>"></label>
    <button class="tm-btn tm-btn-small" type="submit">Show</button>
    <a class="tm-btn tm-btn-small tm-btn-ghost" href="<?= tm_h(tm_url('api/wallet-api.php', ['action' => 'statement', 'from' => (string) ($_GET['from'] ?? ''), 'to' => (string) ($_GET['to'] ?? '')])) ?>">Statement CSV</a>
  </form>
  <div class="tm-table-wrap"><table class="tm-table"><thead><tr><th><?= tm_sort_link('When', 'created', $list) ?></th><th>What</th><th>Details</th><th class="tm-right"><?= tm_sort_link('Change', 'amount', $list) ?></th><th class="tm-right">Held change</th><th class="tm-right">Balance after</th></tr></thead><tbody>
  <?php if (!$data['rows']): ?><tr class="tm-empty-row"><td colspan="6">No transactions.</td></tr><?php endif; ?>
  <?php foreach ($data['rows'] as $r): ?><tr><td class="tm-small tm-nowrap"><?= tm_h(tm_time($r['created_at'])) ?><br><span class="tm-muted">#<?= (int) $r['id'] ?></span></td><td><?= tm_h(tm_txn_label($r['txn_type'])) ?></td><td class="tm-small"><?= tm_h($r['description']) ?></td>
    <td class="tm-right <?= (int) $r['balance_change'] < 0 ? 'tm-result-bad' : ((int) $r['balance_change'] > 0 ? 'tm-result-ok' : '') ?>"><?= tm_h(tm_money($r['balance_change'])) ?></td><td class="tm-right"><?= tm_h(tm_money($r['reserved_change'])) ?></td><td class="tm-right"><?= tm_h(tm_money($r['balance_after'])) ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
  <?= tm_pager($data['total'], $list) ?>
  <p class="tm-muted tm-small">Every line is written once and can never be changed. Each one has matching double-entry ledger lines, so your balance can always be checked.</p>
</section>
<?php tm_page_end(['teacher.js']);
