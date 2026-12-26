<?php
/* Admin: every access request and permission between teachers. The admin
   can answer any request, give access directly, or remove it. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/api/permission-api.php';
$user = tm_page_guard('admin');
$view = ($_GET['view'] ?? 'requests') === 'permissions' ? 'permissions' : 'requests';
tm_page_start($user, 'admin', 'Access permissions', 'access');
?>
<nav class="tm-tabs"><a href="?view=requests" class="<?= $view === 'requests' ? 'is-active' : '' ?>">Requests</a><a href="?view=permissions" class="<?= $view === 'permissions' ? 'is-active' : '' ?>">Permissions</a></nav>
<?php if ($view === 'requests'): $data = tm_list_requests($user); $list = $data['list']; ?>
<section class="tm-card">
  <?= tm_filter_bar($list, ['status' => ['' => 'Every status', 'pending' => 'Waiting', 'approved' => 'Approved', 'rejected' => 'Rejected', 'cancelled' => 'Cancelled']], 'Bank or teacher') ?>
  <div class="tm-table-wrap"><table class="tm-table">
    <thead><tr><th>Bank (owner)</th><th>Asked by</th><th>Wants</th><th>For</th><th>Message</th><th><?= tm_sort_link('Asked', 'created', $list) ?></th><th>Status</th><th>Actions</th></tr></thead>
    <tbody>
    <?php if (!$data['rows']): ?><tr class="tm-empty-row"><td colspan="8">No requests.</td></tr><?php endif; ?>
    <?php foreach ($data['rows'] as $r): ?>
      <tr><td><strong><?= tm_h($r['bank_title']) ?></strong><br><span class="tm-muted tm-small"><?= tm_h($r['owner_name']) ?></span></td>
        <td><?= tm_h($r['requester_name']) ?></td><td class="tm-small"><?= tm_h(tm_perm_text($r, 'want_')) ?></td>
        <td class="tm-small"><?= $r['duration_days'] ? (int) $r['duration_days'] . ' days' : 'always' ?></td>
        <td class="tm-small"><?= tm_h((string) $r['message']) ?></td><td class="tm-small tm-nowrap"><?= tm_h(tm_time($r['created_at'])) ?></td>
        <td><?= tm_badge($r['status']) ?><?= $r['decided_by_type'] ? '<br><span class="tm-muted tm-small">by ' . tm_h($r['decided_by_type']) . '</span>' : '' ?></td>
        <td class="tm-actions"><?php if ($r['status'] === 'pending'): ?>
          <?= tm_button_form('permission-api.php', 'request_decide', ['id' => $r['id'], 'decision' => 'approved'], 'Approve', 'tm-btn tm-btn-small tm-btn-ok') ?>
          <?= tm_button_form('permission-api.php', 'request_decide', ['id' => $r['id'], 'decision' => 'rejected'], 'Reject', 'tm-btn tm-btn-small tm-btn-danger', 'Reject this request?') ?>
        <?php endif; ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <?= tm_pager($data['total'], $list) ?>
</section>
<?php else: $data = tm_list_permissions($user); $list = $data['list']; $banks = tm_all('SELECT b.id, b.title, t.name FROM tm_question_banks b JOIN tm_teacher_profiles t ON t.id = b.teacher_id ORDER BY t.name, b.title LIMIT 1000'); ?>
<section class="tm-card">
  <form class="tm-filters" method="get"><input type="hidden" name="view" value="permissions">
    <input type="search" name="q" value="<?= tm_h($list['q']) ?>" placeholder="Bank or teacher" aria-label="Search">
    <select name="state" aria-label="State"><?php foreach (['active' => 'In force', 'ended' => 'Ended (revoked / expired)', 'all' => 'All'] as $k => $v): ?><option value="<?= $k ?>"<?= ($_GET['state'] ?? 'active') === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select>
    <button class="tm-btn tm-btn-small" type="submit">Filter</button></form>
  <div class="tm-table-wrap"><table class="tm-table">
    <thead><tr><th>Bank (owner)</th><th>Given to</th><th>May</th><th>Given by</th><th><?= tm_sort_link('Expires', 'expires', $list) ?></th><th>State</th><th>Actions</th></tr></thead>
    <tbody>
    <?php if (!$data['rows']): ?><tr class="tm-empty-row"><td colspan="7">No permissions.</td></tr><?php endif; ?>
    <?php foreach ($data['rows'] as $p): ?>
      <tr><td><strong><?= tm_h($p['bank_title']) ?></strong><br><span class="tm-muted tm-small"><?= tm_h($p['owner_name']) ?></span></td>
        <td><?= tm_h($p['grantee_name']) ?></td><td class="tm-small"><?= tm_h(tm_perm_text($p)) ?></td>
        <td class="tm-small"><?= tm_h($p['granted_by_type']) ?></td><td class="tm-small"><?= $p['expires_at'] ? tm_h(tm_time($p['expires_at'])) : 'never' ?></td>
        <td><?= tm_badge($p['state']) ?> <?= $p['locked'] ? '<span class="tm-lock-chip">🔒 bank locked</span>' : '' ?></td>
        <td class="tm-actions"><?= $p['state'] === 'active' ? tm_button_form('permission-api.php', 'revoke', ['id' => $p['id'], 'reason' => 'Removed by the admin'], 'Revoke', 'tm-btn tm-btn-small tm-btn-danger', 'Remove this access now?') : '' ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <?= tm_pager($data['total'], $list) ?>
</section>
<section class="tm-card"><h2>Give access directly</h2>
  <?= tm_form_open('permission-api.php', 'grant', ['class' => 'tm-form']) ?>
    <div class="tm-form-row">
      <label>Question bank <select name="bank_id" required><?php foreach ($banks as $b): ?><option value="<?= (int) $b['id'] ?>"><?= tm_h($b['name'] . ' — ' . $b['title']) ?></option><?php endforeach; ?></select></label>
      <label>Teacher's email <input type="email" name="email" required></label>
      <label>Days (0 = always) <input type="number" name="duration_days" min="0" max="3650" value="0"></label>
    </div>
    <div class="tm-form-row">
      <label class="tm-check"><input type="checkbox" name="can_view" value="1" checked> View</label>
      <label class="tm-check"><input type="checkbox" name="can_use" value="1"> Use in exams</label>
      <label class="tm-check"><input type="checkbox" name="can_edit" value="1"> Edit</label>
      <label class="tm-check"><input type="checkbox" name="can_download" value="1"> Download</label>
    </div>
    <div><button class="tm-btn" type="submit">Give access</button></div>
  </form></section>
<?php endif;
tm_page_end();
