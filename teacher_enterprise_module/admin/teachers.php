<?php
/* Admin: every teacher — approve, suspend, lock all their content, add. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/api/teacher-api.php';
$user = tm_page_guard('admin');
$data = tm_list_teachers($user, $_GET);
$list = $data['list'];
tm_page_start($user, 'admin', 'Teachers', 'teachers');
?>
<section class="tm-card">
  <div class="tm-card-head"><h2>All teachers</h2></div>
  <?= tm_filter_bar($list, ['status' => ['' => 'Every status', 'pending' => 'Waiting for approval', 'active' => 'Active', 'suspended' => 'Suspended']], 'Name, email or subject') ?>
  <div class="tm-table-wrap"><table class="tm-table">
    <thead><tr><th><?= tm_sort_link('Teacher', 'name', $list) ?></th><th><?= tm_sort_link('Status', 'status', $list) ?></th>
      <th class="tm-right"><?= tm_sort_link('Questions', 'questions', $list) ?></th><th class="tm-right">Exams</th>
      <th class="tm-right"><?= tm_sort_link('Earned', 'earned', $list) ?></th><th class="tm-right">Wallet</th><th><?= tm_sort_link('Joined', 'created', $list) ?></th><th>Actions</th></tr></thead>
    <tbody>
    <?php if (!$data['rows']): ?><tr class="tm-empty-row"><td colspan="8">No teachers found.</td></tr><?php endif; ?>
    <?php foreach ($data['rows'] as $t): ?>
      <tr>
        <td><strong><?= tm_h($t['name']) ?></strong><br><span class="tm-muted tm-small"><?= tm_h($t['email']) ?><?= $t['subject'] ? ' · ' . tm_h($t['subject']) : '' ?></span></td>
        <td><?= tm_badge($t['status']) ?> <?= $t['locked'] ? '<span class="tm-lock-chip">🔒 locked</span>' : '' ?></td>
        <td class="tm-right"><?= (int) $t['qcount'] ?></td><td class="tm-right"><?= (int) $t['ecount'] ?></td>
        <td class="tm-right"><?= tm_h(tm_money($t['earned'])) ?></td><td class="tm-right"><?= tm_h(tm_money($t['balance'])) ?></td>
        <td class="tm-nowrap tm-small"><?= tm_h(tm_time($t['created_at'], 'd M Y')) ?></td>
        <td class="tm-actions">
          <?php if ($t['status'] !== 'active'): ?><?= tm_button_form('teacher-api.php', 'set_status', ['id' => $t['id'], 'status' => 'active'], $t['status'] === 'pending' ? 'Approve' : 'Reactivate', 'tm-btn tm-btn-small tm-btn-ok') ?><?php endif; ?>
          <?php if ($t['status'] !== 'suspended'): ?><?= tm_button_form('teacher-api.php', 'set_status', ['id' => $t['id'], 'status' => 'suspended'], 'Suspend', 'tm-btn tm-btn-small tm-btn-danger', 'Suspend this teacher? They cannot sign in or use anything until reactivated.') ?><?php endif; ?>
          <?php if ($t['locked']): ?><?= tm_button_form('permission-api.php', 'unlock', ['target_type' => 'teacher', 'target_id' => $t['id']], 'Unlock all', 'tm-btn tm-btn-small tm-btn-ghost') ?>
          <?php else: ?><?= tm_button_form('permission-api.php', 'lock', ['target_type' => 'teacher', 'target_id' => $t['id'], 'reason' => 'Locked by the admin'], 'Lock all', 'tm-btn tm-btn-small tm-btn-ghost', 'Lock every question bank and exam of this teacher? Other teachers lose access; the teacher can only look.') ?><?php endif; ?>
          <a class="tm-btn tm-btn-small tm-btn-ghost" href="<?= tm_h(tm_url('admin/question-vault.php', ['teacher_id' => $t['id']])) ?>">Vault</a>
          <a class="tm-btn tm-btn-small tm-btn-ghost" href="<?= tm_h(tm_url('admin/wallet-management.php', ['teacher_id' => $t['id']])) ?>">Wallet</a>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <?= tm_pager($data['total'], $list) ?>
</section>
<section class="tm-card">
  <h2>Add a teacher</h2>
  <?= tm_form_open('teacher-api.php', 'create', ['class' => 'tm-form']) ?>
    <div class="tm-form-row">
      <label>Name <input name="name" required maxlength="120"></label>
      <label>Email <input type="email" name="email" required maxlength="191"></label>
      <label>Subject <input name="subject" maxlength="120"></label>
      <label>Password (optional, 10+ letters and numbers) <input type="password" name="password" minlength="10" maxlength="200" autocomplete="new-password"></label>
    </div>
    <div><button class="tm-btn" type="submit">Add teacher (active)</button></div>
    <p class="tm-muted tm-small">Leave the password empty when teachers sign in through the portal (session or callback adapter).</p>
  </form>
</section>
<?php tm_page_end();
