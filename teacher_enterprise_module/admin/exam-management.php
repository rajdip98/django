<?php
/* Admin: every teacher's exams — approve, reject, lock, unpublish, attempts. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/api/exam-api.php';
$user = tm_page_guard('admin');
$examId = (int) ($_GET['exam'] ?? 0);
tm_page_start($user, 'admin', 'Exams', 'exams');
if ($examId > 0):
    $exam = tm_exam_require($user, $examId, 'view');
    $questions = tm_exam_questions($exam);
    $attempts = tm_list_attempts($user, $examId);
    $lock = tm_exam_lock($exam);
    $teacher = tm_one('SELECT name FROM tm_teacher_profiles WHERE id = ?', [(int) $exam['teacher_id']]);
?>
<p><a href="<?= tm_h(tm_url('admin/exam-management.php')) ?>">← All exams</a></p>
<section class="tm-card">
  <div class="tm-card-head"><h2><?= tm_h($exam['title']) ?> <?= $lock ? '<span class="tm-lock-chip">🔒 locked</span>' : '' ?></h2>
    <div class="tm-actions">
      <?php if ($exam['status'] !== 'approved'): ?><?= tm_button_form('exam-api.php', 'review', ['id' => $exam['id'], 'decision' => 'approved'], 'Approve', 'tm-btn tm-btn-small tm-btn-ok') ?><?php endif; ?>
      <?php if ($exam['status'] !== 'rejected'): ?><?= tm_form_open('exam-api.php', 'review', ['class' => 'tm-inline', 'data-confirm' => 'Reject this exam?']) ?><input type="hidden" name="id" value="<?= (int) $exam['id'] ?>"><input type="hidden" name="decision" value="rejected"><input name="note" required maxlength="500" placeholder="Why?" aria-label="Reason"> <button class="tm-btn tm-btn-small tm-btn-danger" type="submit">Reject</button></form><?php endif; ?>
      <?php if ($exam['visibility'] === 'published'): ?><?= tm_button_form('exam-api.php', 'publish', ['id' => $exam['id'], 'visibility' => 'private'], 'Unpublish', 'tm-btn tm-btn-small tm-btn-ghost') ?><?php endif; ?>
      <?php if ($lock && $lock['target_type'] === 'exam'): ?><?= tm_button_form('permission-api.php', 'unlock', ['lock_id' => $lock['id']], 'Unlock', 'tm-btn tm-btn-small tm-btn-ghost') ?>
      <?php elseif (!$lock): ?><?= tm_button_form('permission-api.php', 'lock', ['target_type' => 'exam', 'target_id' => $exam['id'], 'reason' => 'Locked by the admin'], 'Lock', 'tm-btn tm-btn-small tm-btn-danger', 'Lock this exam? Students will not see it and the teacher cannot change it.') ?><?php endif; ?>
    </div></div>
  <dl class="tm-kv"><dt>Teacher</dt><dd><?= tm_h($teacher['name'] ?? '?') ?></dd><dt>Status</dt><dd><?= tm_badge($exam['status']) ?> <?= tm_badge($exam['visibility'], $exam['visibility'] === 'published' ? 'ok' : 'muted') ?></dd>
    <dt>Price</dt><dd><?= tm_h(tm_money($exam['price_paise'])) ?></dd><dt>Duration</dt><dd><?= (int) $exam['duration_minutes'] ?> minutes</dd>
    <dt>Note</dt><dd><?= tm_h((string) $exam['review_note']) ?: '—' ?></dd></dl>
</section>
<section class="tm-card"><h2>Questions (<?= count($questions) ?>)</h2>
  <?php foreach ($questions as $q): ?>
    <div class="tm-question"><div class="tm-question-meta"><?= tm_badge($q['status']) ?> <?= $q['usable'] ? '' : tm_badge('not usable now', 'bad') ?> <span class="tm-muted">#<?= (int) $q['id'] ?> · <?= tm_h($q['bank_title']) ?> · <?= tm_h($q['marks']) ?> marks</span></div>
      <div><?= nl2br(tm_h($q['question_text'])) ?></div>
      <?php if ($q['options']): ?><ol type="A"><?php foreach ($q['options'] as $o): ?><li class="<?= $o === $q['correct_answer'] ? 'tm-correct' : '' ?>"><?= tm_h($o) ?></li><?php endforeach; ?></ol><?php else: ?><p class="tm-small">Answer: <span class="tm-correct"><?= tm_h($q['correct_answer']) ?></span></p><?php endif; ?></div>
  <?php endforeach; ?>
</section>
<section class="tm-card"><h2>Attempts</h2>
  <div class="tm-table-wrap"><table class="tm-table"><thead><tr><th>Student</th><th>Paid</th><th>Score</th><th>Started</th><th>Submitted</th></tr></thead><tbody>
  <?php if (!$attempts['rows']): ?><tr class="tm-empty-row"><td colspan="5">No attempts yet.</td></tr><?php endif; ?>
  <?php foreach ($attempts['rows'] as $a): ?>
    <tr><td><?= tm_h($a['student_name']) ?><br><span class="tm-muted tm-small"><?= tm_h($a['student_email']) ?></span></td><td><?= $a['amount_paise'] ? tm_h(tm_money($a['amount_paise']) . ' ' . $a['provider']) : 'free' ?></td>
      <td><?= $a['submitted_at'] ? tm_h($a['score'] . ' / ' . $a['total']) : '—' ?></td><td class="tm-small"><?= tm_h(tm_time($a['started_at'])) ?></td><td class="tm-small"><?= tm_h(tm_time($a['submitted_at'])) ?></td></tr>
  <?php endforeach; ?></tbody></table></div>
  <?= tm_pager($attempts['total'], $attempts['list']) ?>
</section>
<?php else:
    $data = tm_list_exams($user, $_GET);
    $list = $data['list'];
?>
<section class="tm-card">
  <?= tm_filter_bar($list, ['status' => ['' => 'Every status', 'draft' => 'Draft', 'pending' => 'Waiting for approval', 'approved' => 'Approved', 'rejected' => 'Rejected']], 'Title, subject or teacher') ?>
  <div class="tm-table-wrap"><table class="tm-table">
    <thead><tr><th><?= tm_sort_link('Exam', 'title', $list) ?></th><th><?= tm_sort_link('Teacher', 'teacher', $list) ?></th><th class="tm-right"><?= tm_sort_link('Price', 'price', $list) ?></th><th class="tm-right">Questions</th><th class="tm-right">Paid</th><th class="tm-right">Attempts</th><th><?= tm_sort_link('Status', 'status', $list) ?></th><th>Actions</th></tr></thead>
    <tbody>
    <?php if (!$data['rows']): ?><tr class="tm-empty-row"><td colspan="8">No exams.</td></tr><?php endif; ?>
    <?php foreach ($data['rows'] as $e): ?>
      <tr><td><a href="<?= tm_h(tm_url('admin/exam-management.php', ['exam' => $e['id']])) ?>"><strong><?= tm_h($e['title']) ?></strong></a><br><span class="tm-muted tm-small"><?= tm_h((string) $e['subject']) ?></span></td>
        <td><?= tm_h($e['teacher_name']) ?></td><td class="tm-right"><?= tm_h(tm_money($e['price_paise'])) ?></td><td class="tm-right"><?= (int) $e['qcount'] ?></td>
        <td class="tm-right"><?= (int) $e['paid_count'] ?></td><td class="tm-right"><?= (int) $e['attempt_count'] ?></td>
        <td><?= tm_badge($e['status']) ?> <?= tm_badge($e['visibility'], $e['visibility'] === 'published' ? 'ok' : 'muted') ?> <?= $e['locked'] ? '<span class="tm-lock-chip">🔒</span>' : '' ?></td>
        <td class="tm-actions"><a class="tm-btn tm-btn-small tm-btn-ghost" href="<?= tm_h(tm_url('admin/exam-management.php', ['exam' => $e['id']])) ?>">Open</a>
          <?php if ($e['status'] === 'pending'): ?><?= tm_button_form('exam-api.php', 'review', ['id' => $e['id'], 'decision' => 'approved'], 'Approve', 'tm-btn tm-btn-small tm-btn-ok') ?><?php endif; ?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <?= tm_pager($data['total'], $list) ?>
</section>
<?php endif;
tm_page_end();
