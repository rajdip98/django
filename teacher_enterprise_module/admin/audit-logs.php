<?php
/* Admin: the tamper-evident audit log (every sensitive action). */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/api/admin-api.php';
$user = tm_page_guard('admin');
$data = tm_list_audit($_GET);
$list = $data['list'];
$actions = tm_all('SELECT DISTINCT action FROM tm_admin_audit_logs ORDER BY action LIMIT 300');
$aOptions = ['' => 'Every action'];
foreach ($actions as $a) {
    $aOptions[$a['action']] = str_replace('_', ' ', $a['action']);
}
tm_page_start($user, 'admin', 'Audit logs', 'audit');
?>
<div class="tm-help">Every entry is chained to the one before it with a secret key (HMAC), and the database refuses to change or delete entries. "Check the chain" proves nothing was edited or removed.</div>
<section class="tm-card">
  <div class="tm-card-head"><h2>Entries</h2>
    <div class="tm-actions"><?= tm_button_form('admin-api.php', 'audit_verify', [], 'Check the chain', 'tm-btn tm-btn-small') ?>
    <a class="tm-btn tm-btn-small tm-btn-ghost" href="<?= tm_h(tm_url('api/admin-api.php', ['action' => 'export', 'kind' => 'audit', 'from' => (string) ($_GET['from'] ?? ''), 'to' => (string) ($_GET['to'] ?? '')])) ?>">CSV</a></div></div>
  <form class="tm-filters" method="get">
    <input type="search" name="q" value="<?= tm_h($list['q']) ?>" placeholder="Who, target or details" aria-label="Search">
    <select name="actor_type" aria-label="Who"><?php foreach (['' => 'Everyone', 'admin' => 'Admins', 'teacher' => 'Teachers', 'student' => 'Students', 'system' => 'System / gateways', 'service' => 'API tokens'] as $k => $v): ?><option value="<?= $k ?>"<?= ($_GET['actor_type'] ?? '') === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select>
    <select name="event" aria-label="Action"><?php foreach ($aOptions as $k => $v): ?><option value="<?= tm_h($k) ?>"<?= ($_GET['event'] ?? '') === $k ? ' selected' : '' ?>><?= tm_h($v) ?></option><?php endforeach; ?></select>
    <label class="tm-label">From <input type="date" name="from" value="<?= tm_h((string) ($_GET['from'] ?? '')) ?>"></label>
    <label class="tm-label">To <input type="date" name="to" value="<?= tm_h((string) ($_GET['to'] ?? '')) ?>"></label>
    <button class="tm-btn tm-btn-small" type="submit">Filter</button>
  </form>
  <div class="tm-table-wrap"><table class="tm-table">
    <thead><tr><th><?= tm_sort_link('When', 'time', $list) ?></th><th>Who</th><th><?= tm_sort_link('Action', 'action', $list) ?></th><th>Target</th><th>Details</th><th>IP</th></tr></thead>
    <tbody>
    <?php if (!$data['rows']): ?><tr class="tm-empty-row"><td colspan="6">No entries.</td></tr><?php endif; ?>
    <?php foreach ($data['rows'] as $a): ?>
      <tr><td class="tm-small tm-nowrap"><?= tm_h(tm_time($a['created_at'], 'd M Y H:i:s')) ?><br><span class="tm-muted">#<?= (int) $a['id'] ?></span></td>
        <td class="tm-small"><?= tm_h($a['actor_type']) ?><br><span class="tm-muted"><?= tm_h((string) $a['actor_id']) ?></span></td>
        <td><strong><?= tm_h(str_replace('_', ' ', $a['action'])) ?></strong></td>
        <td class="tm-small"><?= tm_h((string) $a['target_type']) ?> <?= tm_h((string) $a['target_id']) ?></td>
        <td class="tm-small tm-mono"><?= tm_h(mb_substr((string) $a['details'], 0, 400)) ?></td>
        <td class="tm-small"><?= tm_h((string) $a['ip']) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <?= tm_pager($data['total'], $list) ?>
</section>
<?php tm_page_end();
