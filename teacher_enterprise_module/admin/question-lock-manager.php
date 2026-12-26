<?php
/* Admin: lock or unlock a question bank, an exam, or all of one teacher.
   A lock always wins: other teachers lose access, the owner can only look. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/api/permission-api.php';
$user = tm_page_guard('admin');
$data = tm_list_locks($user);
$list = $data['list'];
$banks = tm_all("SELECT b.id, b.title, t.name FROM tm_question_banks b JOIN tm_teacher_profiles t ON t.id = b.teacher_id ORDER BY t.name, b.title LIMIT 1000");
$exams = tm_all("SELECT e.id, e.title, t.name FROM tm_teacher_exams e JOIN tm_teacher_profiles t ON t.id = e.teacher_id WHERE e.deleted_at IS NULL ORDER BY t.name, e.title LIMIT 1000");
$teachers = tm_all('SELECT id, name, email FROM tm_teacher_profiles ORDER BY name LIMIT 1000');
tm_page_start($user, 'admin', 'Lock manager', 'locks');
?>
<div class="tm-help">What a lock does: other teachers lose all access (even with permission), the owner can only look (no editing, sharing, downloading or using in exams), and a locked exam is hidden from students. Only the admin can unlock.</div>
<div class="tm-grid tm-grid-3">
  <section class="tm-card"><h2>Lock a question bank</h2>
    <?= tm_form_open('permission-api.php', 'lock', ['class' => 'tm-form', 'data-confirm' => 'Lock this question bank?']) ?>
      <input type="hidden" name="target_type" value="bank">
      <label>Question bank <select name="target_id" required><?php foreach ($banks as $b): ?><option value="<?= (int) $b['id'] ?>"><?= tm_h($b['name'] . ' — ' . $b['title']) ?></option><?php endforeach; ?></select></label>
      <label>Reason <input name="reason" maxlength="500"></label>
      <button class="tm-btn tm-btn-danger" type="submit"<?= $banks ? '' : ' disabled' ?>>Lock bank</button>
    </form></section>
  <section class="tm-card"><h2>Lock an exam</h2>
    <?= tm_form_open('permission-api.php', 'lock', ['class' => 'tm-form', 'data-confirm' => 'Lock this exam? Students will not see it.']) ?>
      <input type="hidden" name="target_type" value="exam">
      <label>Exam <select name="target_id" required><?php foreach ($exams as $e): ?><option value="<?= (int) $e['id'] ?>"><?= tm_h($e['name'] . ' — ' . $e['title']) ?></option><?php endforeach; ?></select></label>
      <label>Reason <input name="reason" maxlength="500"></label>
      <button class="tm-btn tm-btn-danger" type="submit"<?= $exams ? '' : ' disabled' ?>>Lock exam</button>
    </form></section>
  <section class="tm-card"><h2>Lock everything of a teacher</h2>
    <?= tm_form_open('permission-api.php', 'lock', ['class' => 'tm-form', 'data-confirm' => 'Lock all banks and exams of this teacher?']) ?>
      <input type="hidden" name="target_type" value="teacher">
      <label>Teacher <select name="target_id" required><?php foreach ($teachers as $t): ?><option value="<?= (int) $t['id'] ?>"><?= tm_h($t['name'] . ' (' . $t['email'] . ')') ?></option><?php endforeach; ?></select></label>
      <label>Reason <input name="reason" maxlength="500"></label>
      <button class="tm-btn tm-btn-danger" type="submit"<?= $teachers ? '' : ' disabled' ?>>Lock teacher</button>
    </form></section>
</div>
<section class="tm-card">
  <div class="tm-card-head"><h2>Locks</h2>
    <nav class="tm-tabs"><a href="?state=active" class="<?= ($_GET['state'] ?? 'active') === 'active' ? 'is-active' : '' ?>">Active</a><a href="?state=all" class="<?= ($_GET['state'] ?? 'active') !== 'active' ? 'is-active' : '' ?>">History</a></nav></div>
  <div class="tm-table-wrap"><table class="tm-table">
    <thead><tr><th>What</th><th>Reason</th><th><?= tm_sort_link('Locked', 'locked', $list) ?></th><th>Unlocked</th><th>Actions</th></tr></thead>
    <tbody>
    <?php if (!$data['rows']): ?><tr class="tm-empty-row"><td colspan="5">No locks.</td></tr><?php endif; ?>
    <?php foreach ($data['rows'] as $l): ?>
      <tr><td><?= tm_badge($l['target_type'], 'muted') ?> <strong><?= tm_h((string) $l['target_name']) ?></strong> <span class="tm-muted">#<?= (int) $l['target_id'] ?></span></td>
        <td><?= tm_h((string) $l['reason']) ?></td>
        <td class="tm-small"><?= tm_h(tm_time($l['locked_at'])) ?><br><span class="tm-muted"><?= tm_h($l['locked_by']) ?></span></td>
        <td class="tm-small"><?= $l['unlocked_at'] ? tm_h(tm_time($l['unlocked_at'])) . '<br><span class="tm-muted">' . tm_h((string) $l['unlocked_by']) . '</span>' : '—' ?></td>
        <td class="tm-actions"><?= $l['active_guard'] ? tm_button_form('permission-api.php', 'unlock', ['lock_id' => $l['id']], 'Unlock', 'tm-btn tm-btn-small tm-btn-ghost', 'Unlock it?') : '' ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <?= tm_pager($data['total'], $list) ?>
</section>
<?php tm_page_end();
