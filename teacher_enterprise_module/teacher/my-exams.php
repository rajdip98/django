<?php
/* Teacher: my exams — create, add questions, send for approval, publish,
   see attempts. Other teachers never see these exams. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/api/exam-api.php';
$user = tm_page_guard('teacher');
$t = tm_teacher_id($user);
$examId = (int) ($_GET['exam'] ?? 0);
$settings = tm_commission_settings(null, $t);
tm_page_start($user, 'teacher', 'My exams', 'exams');
if ($examId > 0):
    $exam = tm_exam_require($user, $examId, 'view');
    $questions = tm_exam_questions($exam);
    $lock = tm_exam_lock($exam);
    $canEdit = tm_exam_can($user, $exam, 'edit');
    $attempts = tm_list_attempts($user, $examId);
    $inExam = array_flip(array_map('intval', array_column($questions, 'id')));
    // Questions this teacher may put in an exam: own banks and banks with "use in exam" permission.
    $bankIds = tm_readable_bank_ids($t, 'use');
    $pickQ = trim((string) ($_GET['pq'] ?? ''));
    $pickable = [];
    if ($canEdit && $bankIds) {
        $sql = "SELECT q.id, q.question_text, q.qtype, q.marks, b.title bank_title FROM tm_questions q JOIN tm_question_banks b ON b.id = q.bank_id
                WHERE q.status = 'approved' AND q.deleted_at IS NULL AND q.bank_id IN (" . implode(',', array_map('intval', $bankIds)) . ')';
        $params = [];
        if ($pickQ !== '') {
            $sql .= ' AND q.question_text LIKE ?';
            $params[] = tm_like(mb_substr($pickQ, 0, 100));
        }
        $pickable = array_values(array_filter(tm_all($sql . ' ORDER BY b.title, q.id LIMIT 300', $params), function ($q) use ($inExam) { return !isset($inExam[(int) $q['id']]); }));
    }
    $split = tm_commission_split((int) $exam['price_paise'], (int) tm_commission_settings((int) $exam['id'], $t)['teacher_bp']);
?>
<p><a href="<?= tm_h(tm_url('teacher/my-exams.php')) ?>">← All my exams</a></p>
<?php if ($lock): ?><div class="tm-warning">🔒 The admin locked this exam<?= $lock['reason'] ? ': ' . tm_h($lock['reason']) : '' ?>. Students cannot see it and you cannot change it.</div><?php endif; ?>
<section class="tm-card">
  <div class="tm-card-head"><h2><?= tm_h($exam['title']) ?></h2>
    <div class="tm-actions">
      <?php if ($canEdit && in_array($exam['status'], ['draft', 'rejected'], true)): ?><?= tm_button_form('exam-api.php', 'submit', ['id' => $exam['id']], 'Send to admin for approval', 'tm-btn tm-btn-small') ?><?php endif; ?>
      <?php if ($canEdit && $exam['status'] === 'approved'): ?><?= tm_button_form('exam-api.php', 'publish', ['id' => $exam['id'], 'visibility' => $exam['visibility'] === 'published' ? 'private' : 'published'], $exam['visibility'] === 'published' ? 'Unpublish' : 'Publish for students', 'tm-btn tm-btn-small ' . ($exam['visibility'] === 'published' ? 'tm-btn-ghost' : 'tm-btn-ok')) ?><?php endif; ?>
      <?php if (tm_exam_can($user, $exam, 'delete')): ?><?= tm_button_form('exam-api.php', 'exam_delete', ['id' => $exam['id']], 'Delete', 'tm-btn tm-btn-small tm-btn-ghost', 'Delete this exam?') ?><?php endif; ?>
    </div></div>
  <dl class="tm-kv"><dt>Status</dt><dd><?= tm_badge($exam['status']) ?> <?= tm_badge($exam['visibility'], $exam['visibility'] === 'published' ? 'ok' : 'muted') ?></dd>
    <dt>Price</dt><dd><?= tm_h(tm_money($exam['price_paise'])) ?> — you get <?= tm_h(tm_money($split['teacher'])) ?> per paid student</dd>
    <dt>Duration</dt><dd><?= (int) $exam['duration_minutes'] ?> minutes</dd>
    <?php if ($exam['review_note']): ?><dt>Admin's note</dt><dd><?= tm_h($exam['review_note']) ?></dd><?php endif; ?></dl>
  <?php if ($canEdit): ?>
  <details class="tm-details"><summary>Change details</summary>
    <?= tm_form_open('exam-api.php', 'exam_update', ['class' => 'tm-form']) ?><input type="hidden" name="id" value="<?= (int) $exam['id'] ?>">
      <div class="tm-form-row"><label>Title <input name="title" required minlength="3" maxlength="160" value="<?= tm_h($exam['title']) ?>"></label><label>Subject <input name="subject" maxlength="120" value="<?= tm_h((string) $exam['subject']) ?>"></label><label>Class <input name="class_level" maxlength="40" value="<?= tm_h((string) $exam['class_level']) ?>"></label></div>
      <div class="tm-form-row"><label>Price (₹) <input name="price" inputmode="decimal" value="<?= tm_h(number_format($exam['price_paise'] / 100, 2, '.', '')) ?>"></label><label>Minutes <input type="number" name="duration_minutes" min="1" max="600" value="<?= (int) $exam['duration_minutes'] ?>"></label></div>
      <label>Description <textarea name="description" maxlength="3000"><?= tm_h((string) $exam['description']) ?></textarea></label>
      <?php if ($exam['status'] === 'approved'): ?><p class="tm-warning">Saving a change sends the exam back to the admin for approval (students cannot buy it meanwhile).</p><?php endif; ?>
      <div><button class="tm-btn" type="submit">Save</button></div></form>
  </details>
  <?php endif; ?>
</section>
<section class="tm-card"><h2>Questions in this exam (<?= count($questions) ?>)</h2>
  <?php if (!$questions): ?><p class="tm-muted">No questions yet.</p><?php endif; ?>
  <?php foreach ($questions as $q): ?>
    <div class="tm-question"><div class="tm-question-meta"><?= $q['usable'] ? tm_badge('ok', 'ok') : tm_badge('cannot be used now', 'bad') ?> <span class="tm-muted">#<?= (int) $q['id'] ?> · <?= tm_h($q['bank_title']) ?> · <?= tm_h($q['marks']) ?> marks</span></div>
      <div><?= nl2br(tm_h($q['question_text'])) ?></div>
      <?php if ($canEdit): ?><?= tm_button_form('exam-api.php', 'remove_question', ['exam_id' => $exam['id'], 'question_id' => $q['id']], 'Remove', 'tm-btn tm-btn-small tm-btn-ghost') ?><?php endif; ?></div>
  <?php endforeach; ?>
  <p class="tm-muted tm-small">"Cannot be used now" means the question was locked, deleted, or your access to it ended. Students never get such questions.</p>
</section>
<?php if ($canEdit): ?>
<section class="tm-card"><h2>Add questions</h2>
  <form class="tm-filters" method="get"><input type="hidden" name="exam" value="<?= (int) $exam['id'] ?>"><input type="search" name="pq" value="<?= tm_h($pickQ) ?>" placeholder="Search your usable questions" aria-label="Search questions"><button class="tm-btn tm-btn-small" type="submit">Search</button></form>
  <?php if (!$pickable): ?><p class="tm-muted">No approved questions to add. Questions must be approved by the admin, and other teachers' questions need "use in exams" access.</p>
  <?php else: ?>
  <?= tm_form_open('exam-api.php', 'add_questions', ['class' => 'tm-form']) ?><input type="hidden" name="exam_id" value="<?= (int) $exam['id'] ?>">
    <div class="tm-bulkbar"><label class="tm-check"><input type="checkbox" data-select-all="question_ids[]"> Select all</label><button class="tm-btn tm-btn-small" type="submit">Add selected</button></div>
    <ul class="tm-list"><?php foreach ($pickable as $q): ?><li><label class="tm-check"><input type="checkbox" name="question_ids[]" value="<?= (int) $q['id'] ?>"> <span><?= tm_h(mb_substr($q['question_text'], 0, 200)) ?> <span class="tm-muted tm-small">· <?= tm_h($q['bank_title']) ?> · <?= tm_h($q['marks']) ?> marks</span></span></label></li><?php endforeach; ?></ul>
  </form>
  <?php endif; ?>
</section>
<?php endif; ?>
<section class="tm-card"><h2>Students' attempts</h2>
  <div class="tm-table-wrap"><table class="tm-table"><thead><tr><th>Student</th><th>Score</th><th>Started</th><th>Submitted</th></tr></thead><tbody>
  <?php if (!$attempts['rows']): ?><tr class="tm-empty-row"><td colspan="4">No attempts yet.</td></tr><?php endif; ?>
  <?php foreach ($attempts['rows'] as $a): ?><tr><td><?= tm_h($a['student_name']) ?><br><span class="tm-muted tm-small"><?= tm_h($a['student_email']) ?></span></td><td><?= $a['submitted_at'] ? tm_h($a['score'] . ' / ' . $a['total']) : '—' ?></td><td class="tm-small"><?= tm_h(tm_time($a['started_at'])) ?></td><td class="tm-small"><?= tm_h(tm_time($a['submitted_at'])) ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
  <?= tm_pager($attempts['total'], $attempts['list']) ?>
</section>
<?php else:
    $data = tm_list_exams($user, $_GET);
    $list = $data['list'];
?>
<section class="tm-card">
  <?= tm_filter_bar($list, ['status' => ['' => 'Every status', 'draft' => 'Draft', 'pending' => 'Waiting for approval', 'approved' => 'Approved', 'rejected' => 'Rejected']], 'Title or subject') ?>
  <div class="tm-table-wrap"><table class="tm-table">
    <thead><tr><th><?= tm_sort_link('Exam', 'title', $list) ?></th><th class="tm-right"><?= tm_sort_link('Price', 'price', $list) ?></th><th class="tm-right">Questions</th><th class="tm-right">Paid</th><th class="tm-right">Attempts</th><th><?= tm_sort_link('Status', 'status', $list) ?></th><th>Actions</th></tr></thead>
    <tbody>
    <?php if (!$data['rows']): ?><tr class="tm-empty-row"><td colspan="7">No exams yet — create one below.</td></tr><?php endif; ?>
    <?php foreach ($data['rows'] as $e): ?>
      <tr><td><a href="?exam=<?= (int) $e['id'] ?>"><strong><?= tm_h($e['title']) ?></strong></a><br><span class="tm-muted tm-small"><?= tm_h((string) $e['subject']) ?></span></td>
        <td class="tm-right"><?= tm_h(tm_money($e['price_paise'])) ?></td><td class="tm-right"><?= (int) $e['qcount'] ?></td><td class="tm-right"><?= (int) $e['paid_count'] ?></td><td class="tm-right"><?= (int) $e['attempt_count'] ?></td>
        <td><?= tm_badge($e['status']) ?> <?= tm_badge($e['visibility'], $e['visibility'] === 'published' ? 'ok' : 'muted') ?> <?= $e['locked'] ? '<span class="tm-badge tm-badge-bad">🔒</span>' : '' ?></td>
        <td class="tm-actions"><a class="tm-btn tm-btn-small tm-btn-ghost" href="?exam=<?= (int) $e['id'] ?>">Open</a></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <?= tm_pager($data['total'], $list) ?>
</section>
<section class="tm-card"><h2>New exam</h2>
  <?= tm_form_open('exam-api.php', 'exam_create', ['class' => 'tm-form']) ?>
    <div class="tm-form-row"><label>Title <input name="title" required minlength="3" maxlength="160"></label><label>Subject <input name="subject" maxlength="120"></label><label>Class <input name="class_level" maxlength="40"></label></div>
    <div class="tm-form-row"><label>Price (₹, empty = <?= tm_h(tm_money($settings['default_price_paise'])) ?>) <input name="price" inputmode="decimal"></label><label>Minutes <input type="number" name="duration_minutes" min="1" max="600" value="30"></label></div>
    <label>Description <textarea name="description" maxlength="3000"></textarea></label>
    <div><button class="tm-btn" type="submit">Create exam</button></div>
  </form>
  <p class="tm-muted tm-small">Steps: create → add approved questions → send to the admin → after approval, publish. Students must register and pay before they can open it. You get <?= tm_h(tm_percent_text($settings['teacher_bp'])) ?> of each payment.</p>
</section>
<?php endif;
tm_page_end(['teacher.js']);
