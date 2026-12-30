<?php
/* Admin dashboard: everything at a glance (all teachers). */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/api/admin-api.php';
$user = tm_page_guard('admin');
$s = tm_admin_stats();
$e = tm_earnings_summary(null);
$daily = tm_earnings_daily(null, 30, 'platform_paise');
$gross = tm_earnings_daily(null, 14, 'gross_paise');
$notes = tm_notifications_for($user, 8);
$recent = tm_all('SELECT id, actor_type, actor_id, action, target_type, target_id, created_at FROM tm_admin_audit_logs ORDER BY id DESC LIMIT 8');
tm_page_start($user, 'admin', 'Dashboard', 'dashboard');
?>
<div class="tm-stats">
  <?= tm_stat('Teachers', (string) $s['teachers'], $s['teachers_active'] . ' active') ?>
  <?= tm_stat('Waiting teachers', (string) $s['teachers_pending'], 'need approval', $s['teachers_pending'] ? 'warn' : '') ?>
  <?= tm_stat('Question banks', (string) $s['banks'], $s['banks_locked'] . ' locked') ?>
  <?= tm_stat('Questions to approve', (string) $s['questions_pending'], 'of ' . $s['questions'] . ' questions', $s['questions_pending'] ? 'warn' : '') ?>
  <?= tm_stat('Exams', (string) $s['exams'], $s['exams_pending'] . ' waiting for approval') ?>
  <?= tm_stat('Paid exam payments', (string) $s['payments_success'], $s['payments_to_check'] . ' UPI payments to check', $s['payments_to_check'] ? 'warn' : '') ?>
  <?= tm_stat('Platform revenue', tm_money($s['platform_revenue_paise']), 'lifetime, after refunds', 'ok') ?>
  <?= tm_stat('Teacher commissions', tm_money($s['teacher_commission_paise']), 'lifetime, after refunds') ?>
  <?= tm_stat('In teacher wallets', tm_money($s['wallet_balance_paise']), tm_money($s['wallet_reserved_paise']) . ' held for withdrawals') ?>
  <?= tm_stat('Pending withdrawals', (string) $s['withdrawals_pending'], tm_money($s['withdrawals_pending_paise']), $s['withdrawals_pending'] ? 'warn' : '') ?>
  <?= tm_stat('Completed payouts', (string) $s['payouts_completed'], tm_money($s['payouts_completed_paise'])) ?>
  <?= tm_stat('Access requests', (string) $s['access_requests_pending'], 'waiting for an answer') ?>
</div>
<div class="tm-grid tm-grid-2">
  <section class="tm-card"><?= tm_chart_bars(array_map(function ($p) { return [$p[0], $p[1]]; }, $daily), 'Platform revenue, last 30 days') ?></section>
  <section class="tm-card"><?= tm_chart_bars(array_map(function ($p) { return [$p[0], $p[1]]; }, $gross), 'Student payments (gross), last 14 days') ?></section>
</div>
<section class="tm-card">
  <h2>Revenue summary</h2>
  <div class="tm-table-wrap"><table class="tm-table">
    <thead><tr><th>Period</th><th class="tm-right">Paid exams</th><th class="tm-right">Students paid</th><th class="tm-right">Teachers got</th><th class="tm-right">Platform kept</th></tr></thead>
    <tbody>
    <?php foreach (['today' => 'Today', 'week' => 'This week', 'month' => 'This month', 'lifetime' => 'All time'] as $k => $label): ?>
      <tr><td><?= tm_h($label) ?></td><td class="tm-right"><?= (int) $e[$k]['payments'] ?></td><td class="tm-right"><?= tm_h(tm_money($e[$k]['gross'])) ?></td>
      <td class="tm-right"><?= tm_h(tm_money($e[$k]['teacher'])) ?></td><td class="tm-right"><?= tm_h(tm_money($e[$k]['platform'])) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
</section>
<div class="tm-grid tm-grid-2">
  <section class="tm-card" id="notifications">
    <div class="tm-card-head"><h2>Notifications</h2>
      <?= tm_button_form('teacher-api.php', 'notifications_read', [], 'Mark all read', 'tm-btn tm-btn-small tm-btn-ghost') ?></div>
    <?php if (!$notes): ?><p class="tm-muted">Nothing new.</p><?php endif; ?>
    <ul class="tm-list">
    <?php foreach ($notes as $n): ?>
      <li><strong><?= tm_h($n['title']) ?></strong> <?= $n['read_at'] ? '' : tm_badge('new', 'warn') ?><br>
        <span class="tm-small"><?= tm_h($n['body']) ?></span><br>
        <span class="tm-muted tm-small"><?= tm_h(tm_time($n['created_at'])) ?></span>
        <?php if ($n['link'] && preg_match('#^[a-z\-]+/[a-z\-]+\.php(\?[a-z_=&0-9]*)?$#', (string) $n['link'])): ?> · <a class="tm-small" href="<?= tm_h(tm_url($n['link'])) ?>">Open</a><?php endif; ?></li>
    <?php endforeach; ?>
    </ul>
  </section>
  <section class="tm-card">
    <div class="tm-card-head"><h2>Latest activity</h2><a class="tm-btn tm-btn-small tm-btn-ghost" href="<?= tm_h(tm_url('admin/audit-logs.php')) ?>">Audit logs</a></div>
    <ul class="tm-list">
    <?php foreach ($recent as $a): ?>
      <li><strong><?= tm_h(str_replace('_', ' ', $a['action'])) ?></strong> · <?= tm_h($a['target_type'] . ' ' . $a['target_id']) ?><br>
      <span class="tm-muted tm-small"><?= tm_h($a['actor_type'] . ' ' . $a['actor_id']) ?> · <?= tm_h(tm_time($a['created_at'])) ?></span></li>
    <?php endforeach; ?>
    </ul>
  </section>
</div>
<?php tm_page_end();
