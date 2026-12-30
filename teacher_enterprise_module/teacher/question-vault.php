<?php
/* Teacher: my question banks, banks shared with me, and other teachers'
   bank titles (to ask for access). Content is checked on the server. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/api/question-api.php';
$user = tm_page_guard('teacher');
$t = tm_teacher_id($user);
$bankId = (int) ($_GET['bank'] ?? 0);
$view = in_array($_GET['view'] ?? '', ['mine', 'shared', 'find'], true) ? $_GET['view'] : 'mine';
tm_page_start($user, 'teacher', 'Question vault', 'vault');
if ($bankId > 0):
    $data = tm_list_questions($user, $bankId, $_GET);
    $bank = $data['bank'];
    $list = $data['list'];
    $mine = (int) $bank['teacher_id'] === $t;
    $lock = tm_bank_lock($bank);
    $canManage = tm_bank_can($user, $bank, 'manage');
    $canEdit = tm_bank_can($user, $bank, 'edit');
    $canDownload = tm_bank_can($user, $bank, 'download');
    $editId = (int) ($_GET['edit'] ?? 0);
    $editQ = null;
    if ($editId) {
        list($editQ) = tm_question_require($user, $editId, 'edit');
    }
?>
<p><a href="<?= tm_h(tm_url('teacher/question-vault.php', ['view' => $mine ? 'mine' : 'shared'])) ?>">← Back</a></p>
<?php if ($lock): ?><div class="tm-warning">🔒 This bank is locked by the admin<?= $lock['reason'] ? ': ' . tm_h($lock['reason']) : '' ?>. <?= $mine ? 'You can look at it but not change, share, download or use it.' : '' ?></div><?php endif; ?>
<section class="tm-card">
  <div class="tm-card-head"><h2><?= tm_h($bank['title']) ?></h2>
    <div class="tm-actions">
      <?php if ($canDownload): ?><a class="tm-btn tm-btn-small tm-btn-ghost" href="<?= tm_h(tm_url('api/question-api.php', ['action' => 'download', 'bank_id' => $bank['id']])) ?>">Download CSV</a><?php endif; ?>
      <?php if ($canManage): ?><a class="tm-btn tm-btn-small tm-btn-ghost" href="<?= tm_h(tm_url('teacher/upload-questions.php', ['bank' => $bank['id']])) ?>">Add questions</a>
        <?= tm_button_form('question-api.php', 'bank_archive', ['bank_id' => $bank['id'], 'state' => $bank['status'] === 'active' ? 'archived' : 'active'], $bank['status'] === 'active' ? 'Archive' : 'Restore', 'tm-btn tm-btn-small tm-btn-ghost', $bank['status'] === 'active' ? 'Archive this bank? Teachers you shared it with lose access while it is archived.' : '') ?><?php endif; ?>
    </div></div>
  <p class="tm-muted"><?= $mine ? 'Your bank' : 'Shared with you by ' . tm_h((string) tm_val('SELECT name FROM tm_teacher_profiles WHERE id = ?', [(int) $bank['teacher_id']])) ?> · <?= tm_h((string) $bank['subject']) ?> <?= tm_h((string) $bank['class_level']) ?> · <?= tm_badge($bank['status']) ?></p>
  <?php if (!$data['answers_visible']): ?><p class="tm-help">You have view-only access: answers are hidden.</p><?php endif; ?>
  <?php if ($mine): ?><?= tm_filter_bar($list, ['status' => ['' => 'Every status', 'pending' => 'Waiting for the admin', 'approved' => 'Approved', 'rejected' => 'Rejected']], 'Search questions') ?>
  <?php else: ?><?= tm_filter_bar($list, [], 'Search questions') ?><?php endif; ?>
  <?php if (!$data['rows']): ?><p class="tm-muted">No questions<?= $mine ? ' yet. Use "Add questions".' : ' you can see (only approved questions are shared).' ?></p><?php endif; ?>
  <?php foreach ($data['rows'] as $q): ?>
    <div class="tm-question">
      <div class="tm-question-meta"><?= tm_badge($q['status']) ?> <span class="tm-muted">#<?= (int) $q['id'] ?> · <?= tm_h($q['qtype']) ?> · <?= tm_h($q['difficulty']) ?> · <?= tm_h($q['marks']) ?> marks</span></div>
      <div><?= nl2br(tm_h($q['question_text'])) ?></div>
      <?php if ($q['options']): ?><ol type="A"><?php foreach ($q['options'] as $o): ?><li class="<?= isset($q['correct_answer']) && $o === $q['correct_answer'] ? 'tm-correct' : '' ?>"><?= tm_h($o) ?></li><?php endforeach; ?></ol>
      <?php elseif (isset($q['correct_answer'])): ?><p class="tm-small">Answer: <span class="tm-correct"><?= tm_h($q['correct_answer']) ?></span></p><?php endif; ?>
      <?php if (!empty($q['explanation'])): ?><p class="tm-small tm-muted">Explanation: <?= tm_h($q['explanation']) ?></p><?php endif; ?>
      <?php if ($mine && $q['status'] === 'rejected' && $q['review_note']): ?><p class="tm-small">Admin's note: <?= tm_h($q['review_note']) ?></p><?php endif; ?>
      <?php if ($canEdit): ?><a class="tm-btn tm-btn-small tm-btn-ghost" href="?bank=<?= (int) $bank['id'] ?>&amp;edit=<?= (int) $q['id'] ?>#edit">Edit</a><?php endif; ?>
      <?php if ($canManage): ?><?= tm_button_form('question-api.php', 'question_delete', ['id' => $q['id']], 'Delete', 'tm-btn tm-btn-small tm-btn-ghost', 'Delete this question?') ?><?php endif; ?>
    </div>
  <?php endforeach; ?>
  <?= tm_pager($data['total'], $list) ?>
</section>
<?php if ($editQ): $opts = tm_json_decode($editQ['options_json']) ?: []; ?>
<section class="tm-card" id="edit"><h2>Edit question #<?= (int) $editQ['id'] ?></h2>
  <?php if (!tm_is_admin($user)): ?><p class="tm-help">After a change the question waits for the admin's approval again.</p><?php endif; ?>
  <?= tm_form_open('question-api.php', 'question_update', ['class' => 'tm-form']) ?>
    <input type="hidden" name="id" value="<?= (int) $editQ['id'] ?>">
    <?php $qv = $editQ; $qopts = $opts; require __DIR__ . '/../includes/question-form.php'; ?>
    <div><button class="tm-btn" type="submit">Save</button> <a class="tm-btn tm-btn-ghost" href="?bank=<?= (int) $bank['id'] ?>">Cancel</a></div>
  </form></section>
<?php endif; ?>
<?php elseif ($view === 'find'):
    $data = tm_catalogue($user);
    $list = $data['list'];
?>
<nav class="tm-tabs"><a href="?view=mine">My banks</a><a href="?view=shared">Shared with me</a><a href="?view=find" class="is-active">Find other banks</a></nav>
<div class="tm-help">You see only the titles of other teachers' banks. To see or use their questions, ask for access: the owner or the admin decides. Locked banks are not listed.</div>
<section class="tm-card">
  <?= tm_filter_bar($list, [], 'Title, subject or teacher') ?>
  <ul class="tm-list">
  <?php if (!$data['rows']): ?><li class="tm-muted">No banks found.</li><?php endif; ?>
  <?php foreach ($data['rows'] as $b): ?>
    <li class="tm-catalogue-item"><div><strong><?= tm_h($b['title']) ?></strong> <span class="tm-muted tm-small">by <?= tm_h($b['teacher_name']) ?> · <?= tm_h((string) $b['subject']) ?> <?= tm_h((string) $b['class_level']) ?> · <?= (int) $b['approved_count'] ?> questions</span></div>
      <div><?php if ($b['has_access']): ?><a class="tm-btn tm-btn-small tm-btn-ghost" href="?bank=<?= (int) $b['id'] ?>">Open</a>
      <?php elseif ($b['my_request'] === 'pending'): ?><?= tm_badge('request waiting', 'warn') ?>
      <?php else: ?><a class="tm-btn tm-btn-small" href="<?= tm_h(tm_url('teacher/access-requests.php', ['ask' => $b['id']])) ?>">Ask for access</a><?php endif; ?></div></li>
  <?php endforeach; ?>
  </ul>
  <?= tm_pager($data['total'], $list) ?>
</section>
<?php else:
    $data = tm_list_banks($user, ['scope' => $view] + $_GET);
    $list = $data['list'];
    $rows = $data['rows'];
?>
<nav class="tm-tabs"><a href="?view=mine" class="<?= $view === 'mine' ? 'is-active' : '' ?>">My banks</a><a href="?view=shared" class="<?= $view === 'shared' ? 'is-active' : '' ?>">Shared with me</a><a href="?view=find">Find other banks</a></nav>
<section class="tm-card">
  <?= tm_filter_bar($list, ['status' => ['' => 'Active and archived', 'active' => 'Active', 'archived' => 'Archived']], 'Title or subject') ?>
  <div class="tm-table-wrap"><table class="tm-table">
    <thead><tr><th><?= tm_sort_link('Bank', 'title', $list) ?></th><?= $view === 'shared' ? '<th>Owner</th>' : '' ?><th class="tm-right"><?= tm_sort_link('Questions', 'questions', $list) ?></th><?= $view === 'mine' ? '<th class="tm-right">Waiting</th>' : '' ?><th>Status</th><th>Actions</th></tr></thead>
    <tbody>
    <?php if (!$rows): ?><tr class="tm-empty-row"><td colspan="5"><?= $view === 'mine' ? 'No banks yet — create one below.' : 'Nothing shared with you yet.' ?></td></tr><?php endif; ?>
    <?php foreach ($rows as $b): ?>
      <tr><td><a href="?bank=<?= (int) $b['id'] ?>"><strong><?= tm_h($b['title']) ?></strong></a><br><span class="tm-muted tm-small"><?= tm_h((string) $b['subject']) ?> <?= tm_h((string) $b['class_level']) ?></span></td>
        <?= $view === 'shared' ? '<td>' . tm_h($b['teacher_name']) . '</td>' : '' ?>
        <td class="tm-right"><?= (int) $b['qcount'] ?></td><?= $view === 'mine' ? '<td class="tm-right">' . (int) $b['pending_count'] . '</td>' : '' ?>
        <td><?= tm_badge($b['status']) ?> <?= $b['locked'] ? '<span class="tm-badge tm-badge-bad">🔒 locked</span>' : '' ?></td>
        <td class="tm-actions"><a class="tm-btn tm-btn-small tm-btn-ghost" href="?bank=<?= (int) $b['id'] ?>">Open</a></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <?= tm_pager($data['total'], $list) ?>
</section>
<?php if ($view === 'mine'): ?>
<section class="tm-card"><h2>New question bank</h2>
  <?= tm_form_open('question-api.php', 'bank_create', ['class' => 'tm-form']) ?>
    <div class="tm-form-row"><label>Title <input name="title" required minlength="2" maxlength="160"></label><label>Subject <input name="subject" maxlength="120"></label><label>Class <input name="class_level" maxlength="40"></label></div>
    <label>Description <textarea name="description" maxlength="2000"></textarea></label>
    <div><button class="tm-btn" type="submit">Create bank</button></div>
  </form>
  <p class="tm-muted tm-small">Only you (and the admin) can see your banks. Other teachers see only the title, and need your or the admin's approval to see questions.</p>
</section>
<?php endif; ?>
<?php endif;
tm_page_end(['teacher.js', 'question-vault.js']);
