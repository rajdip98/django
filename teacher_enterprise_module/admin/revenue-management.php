<?php
/* Admin: revenue — daily chart, totals, per teacher, per exam, exports. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/api/admin-api.php';
$user = tm_page_guard('admin');
$from = tm_v_date($_GET, 'from');
$toEnd = tm_day_end(tm_v_date($_GET, 'to'));
$e = tm_earnings_summary(null);
$byTeacher = tm_revenue_by_teacher($from, $toEnd);
$byExam = tm_earnings_by_exam(null, 50);
$days = in_array((int) ($_GET['days'] ?? 30), [7, 30, 90], true) ? (int) ($_GET['days'] ?? 30) : 30;
$s = tm_admin_stats();
tm_page_start($user, 'admin', 'Revenue', 'revenue');
?>
<div class="tm-stats">
  <?= tm_stat('Today (platform)', tm_money($e['today']['platform']), tm_money($e['today']['gross']) . ' paid by students', 'ok') ?>
  <?= tm_stat('This week (platform)', tm_money($e['week']['platform']), $e['week']['payments'] . ' paid exams') ?>
  <?= tm_stat('This month (platform)', tm_money($e['month']['platform']), tm_money($e['month']['teacher']) . ' to teachers') ?>
  <?= tm_stat('All time (platform)', tm_money($e['lifetime']['platform']), tm_money($e['lifetime']['gross']) . ' gross') ?>
  <?= tm_stat('Paid out to teachers', tm_money($s['payouts_completed_paise']), $s['payouts_completed'] . ' payouts') ?>
  <?= tm_stat('Owed to teachers', tm_money($s['wallet_balance_paise']), 'money in teacher wallets') ?>
</div>
<section class="tm-card">
  <div class="tm-card-head"><h2>Daily revenue</h2>
    <nav class="tm-tabs"><?php foreach ([7, 30, 90] as $d): ?><a href="?days=<?= $d ?>" class="<?= $days === $d ? 'is-active' : '' ?>"><?= $d ?> days</a><?php endforeach; ?></nav></div>
  <div class="tm-grid tm-grid-2">
    <?= tm_chart_bars(array_map(function ($p) { return [$p[0], $p[1]]; }, tm_earnings_daily(null, $days, 'platform_paise')), 'Platform share') ?>
    <?= tm_chart_bars(array_map(function ($p) { return [$p[0], $p[1]]; }, tm_earnings_daily(null, $days, 'teacher_paise')), 'Teachers\' share') ?>
  </div>
  <p class="tm-muted tm-small">Refunds are taken off on the day of the refund. Only verified successful payments count.</p>
</section>
<section class="tm-card">
  <div class="tm-card-head"><h2>By teacher</h2>
    <form class="tm-filters" method="get"><label class="tm-label">From <input type="date" name="from" value="<?= tm_h((string) ($_GET['from'] ?? '')) ?>"></label>
      <label class="tm-label">To <input type="date" name="to" value="<?= tm_h((string) ($_GET['to'] ?? '')) ?>"></label><button class="tm-btn tm-btn-small" type="submit">Show</button>
      <a class="tm-btn tm-btn-small tm-btn-ghost" href="<?= tm_h(tm_url('api/admin-api.php', ['action' => 'export', 'kind' => 'revenue_by_teacher', 'from' => (string) ($_GET['from'] ?? ''), 'to' => (string) ($_GET['to'] ?? '')])) ?>">Download CSV</a></form></div>
  <div class="tm-table-wrap"><table class="tm-table"><thead><tr><th>Teacher</th><th class="tm-right">Paid exams</th><th class="tm-right">Students paid</th><th class="tm-right">Teacher share</th><th class="tm-right">Platform share</th></tr></thead><tbody>
  <?php if (!$byTeacher): ?><tr class="tm-empty-row"><td colspan="5">No revenue in this period.</td></tr><?php endif; ?>
  <?php foreach ($byTeacher as $r): ?><tr><td><?= tm_h($r['name']) ?></td><td class="tm-right"><?= (int) $r['payments'] ?></td><td class="tm-right"><?= tm_h(tm_money($r['gross'])) ?></td><td class="tm-right"><?= tm_h(tm_money($r['teacher'])) ?></td><td class="tm-right"><?= tm_h(tm_money($r['platform'])) ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
</section>
<section class="tm-card"><h2>By exam (top 50)</h2>
  <div class="tm-table-wrap"><table class="tm-table"><thead><tr><th>Exam</th><th>Teacher</th><th class="tm-right">Paid</th><th class="tm-right">Gross</th><th class="tm-right">Teacher</th><th class="tm-right">Platform</th></tr></thead><tbody>
  <?php if (!$byExam): ?><tr class="tm-empty-row"><td colspan="6">No paid exams yet.</td></tr><?php endif; ?>
  <?php foreach ($byExam as $r): ?><tr><td><a href="<?= tm_h(tm_url('admin/exam-management.php', ['exam' => $r['id']])) ?>"><?= tm_h($r['title']) ?></a></td><td><?= tm_h($r['teacher_name']) ?></td><td class="tm-right"><?= (int) $r['payments'] ?></td><td class="tm-right"><?= tm_h(tm_money($r['gross'])) ?></td><td class="tm-right"><?= tm_h(tm_money($r['teacher'])) ?></td><td class="tm-right"><?= tm_h(tm_money($r['platform'])) ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
</section>
<section class="tm-card"><h2>Reports (CSV)</h2>
  <p><?php foreach (['payments' => 'Payments', 'commissions' => 'Commissions', 'withdrawals' => 'Withdrawals', 'audit' => 'Audit log'] as $k => $label): ?>
    <a class="tm-btn tm-btn-ghost tm-btn-small" href="<?= tm_h(tm_url('api/admin-api.php', ['action' => 'export', 'kind' => $k, 'from' => (string) ($_GET['from'] ?? ''), 'to' => (string) ($_GET['to'] ?? '')])) ?>"><?= tm_h($label) ?></a>
  <?php endforeach; ?></p>
  <p class="tm-muted tm-small">Uses the dates chosen above (empty = everything). Every export is written to the audit log.</p>
</section>
<?php tm_page_end();
