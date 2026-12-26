<?php
/* Teacher: my earnings — today, week, month, all time, per day, per exam,
   and the paid payments behind them (student names masked). */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/api/payment-api.php';
$user = tm_page_guard('teacher');
$t = tm_teacher_id($user);
$e = tm_earnings_summary($t);
$days = in_array((int) ($_GET['days'] ?? 30), [7, 30, 90], true) ? (int) ($_GET['days'] ?? 30) : 30;
$byExam = tm_earnings_by_exam($t, 100);
$settings = tm_commission_settings(null, $t);
$payments = tm_list_payments($user, $_GET);
$list = $payments['list'];
$split = tm_commission_split((int) $settings['default_price_paise'], (int) $settings['teacher_bp']);
tm_page_start($user, 'teacher', 'Revenue', 'revenue');
?>
<div class="tm-help">You get <strong><?= tm_h(tm_percent_text($settings['teacher_bp'])) ?></strong> of every verified student payment for your exams (for a <?= tm_h(tm_money($settings['default_price_paise'])) ?> exam: <?= tm_h(tm_money($split['teacher'])) ?> to you, <?= tm_h(tm_money($split['platform'])) ?> to the platform). It goes into your wallet automatically. If a payment is refunded, your share of it is taken back.</div>
<div class="tm-stats">
  <?= tm_stat('Today', tm_money($e['today']['teacher']), $e['today']['payments'] . ' paid exams', 'ok') ?>
  <?= tm_stat('This week', tm_money($e['week']['teacher']), $e['week']['payments'] . ' paid exams') ?>
  <?= tm_stat('This month', tm_money($e['month']['teacher']), $e['month']['payments'] . ' paid exams') ?>
  <?= tm_stat('All time', tm_money($e['lifetime']['teacher']), $e['lifetime']['payments'] . ' paid exams') ?>
</div>
<section class="tm-card">
  <div class="tm-card-head"><h2>Daily earnings</h2><nav class="tm-tabs"><?php foreach ([7, 30, 90] as $d): ?><a href="?days=<?= $d ?>" class="<?= $days === $d ? 'is-active' : '' ?>"><?= $d ?> days</a><?php endforeach; ?></nav></div>
  <?= tm_chart_bars(array_map(function ($p) { return [$p[0], $p[1]]; }, tm_earnings_daily($t, $days, 'teacher_paise')), 'Your share per day') ?>
</section>
<section class="tm-card"><h2>By exam</h2>
  <div class="tm-table-wrap"><table class="tm-table"><thead><tr><th>Exam</th><th class="tm-right">Paid students</th><th class="tm-right">Students paid</th><th class="tm-right">Your share</th></tr></thead><tbody>
  <?php if (!$byExam): ?><tr class="tm-empty-row"><td colspan="4">No paid exams yet.</td></tr><?php endif; ?>
  <?php foreach ($byExam as $r): ?><tr><td><a href="<?= tm_h(tm_url('teacher/my-exams.php', ['exam' => $r['id']])) ?>"><?= tm_h($r['title']) ?></a></td><td class="tm-right"><?= (int) $r['payments'] ?></td><td class="tm-right"><?= tm_h(tm_money($r['gross'])) ?></td><td class="tm-right"><strong><?= tm_h(tm_money($r['teacher'])) ?></strong></td></tr><?php endforeach; ?>
  </tbody></table></div>
</section>
<section class="tm-card"><h2>Paid payments</h2>
  <form class="tm-filters" method="get"><input type="hidden" name="days" value="<?= $days ?>">
    <label class="tm-label">From <input type="date" name="from" value="<?= tm_h((string) ($_GET['from'] ?? '')) ?>"></label>
    <label class="tm-label">To <input type="date" name="to" value="<?= tm_h((string) ($_GET['to'] ?? '')) ?>"></label>
    <button class="tm-btn tm-btn-small" type="submit">Show</button></form>
  <div class="tm-table-wrap"><table class="tm-table"><thead><tr><th><?= tm_sort_link('When', 'created', $list) ?></th><th><?= tm_sort_link('Exam', 'exam', $list) ?></th><th>Student</th><th class="tm-right"><?= tm_sort_link('Paid', 'amount', $list) ?></th><th class="tm-right">Your share</th><th>Status</th></tr></thead><tbody>
  <?php if (!$payments['rows']): ?><tr class="tm-empty-row"><td colspan="6">No paid payments.</td></tr><?php endif; ?>
  <?php foreach ($payments['rows'] as $p): ?><tr><td class="tm-small tm-nowrap"><?= tm_h(tm_time($p['created_at'])) ?></td><td><?= tm_h($p['exam_title']) ?></td><td><?= tm_h($p['student_name']) ?></td><td class="tm-right"><?= tm_h(tm_money($p['amount_paise'])) ?></td><td class="tm-right"><?= $p['teacher_share'] !== null ? tm_h(tm_money($p['teacher_share'])) : '—' ?></td><td><?= tm_badge($p['status']) ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
  <?= tm_pager($payments['total'], $list) ?>
</section>
<?php tm_page_end(['teacher.js']);
