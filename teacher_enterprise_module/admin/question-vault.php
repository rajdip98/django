<?php
/* Admin: the whole question vault — every bank and question of every teacher. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/api/question-api.php';
$user = tm_page_guard('admin');
$bankId = (int) ($_GET['bank'] ?? 0);
tm_page_start($user, 'admin', 'Question vault', 'vault');
if ($bankId > 0):
    $data = tm_list_questions($user, $bankId, $_GET);
    $bank = $data['bank'];
    $list = $data['list'];
    $locked = tm_bank_lock($bank);
    $owner = tm_one('SELECT name FROM tm_teacher_profiles WHERE id = ?', [(int) $bank['teacher_id']]);
?>
<p><a href="<?= tm_h(tm_url('admin/question-vault.php')) ?>">← All question banks</a></p>
<section class="tm-card">
  <div class="tm-card-head"><h2><?= tm_h($bank['title']) ?> <?= $locked ? '<span class="tm-lock-chip">🔒 locked</span>' : '' ?></h2>
    <div class="tm-actions">
      <a class="tm-btn tm-btn-small tm-btn-ghost" href="<?= tm_h(tm_url('api/question-api.php', ['action' => 'download', 'bank_id' => $bank['id']])) ?>">Download CSV</a>
      <?php if ($locked && $locked['target_type'] === 'bank'): ?><?= tm_button_form('permission-api.php', 'unlock', ['lock_id' => $locked['id']], 'Unlock bank', 'tm-btn tm-btn-small tm-btn-ghost') ?>
      <?php elseif (!$locked): ?><?= tm_button_form('permission-api.php', 'lock', ['target_type' => 'bank', 'target_id' => $bank['id'], 'reason' => 'Locked by the admin'], 'Lock bank', 'tm-btn tm-btn-small tm-btn-danger', 'Lock this bank? Other teachers lose access and the owner can only look.') ?><?php endif; ?>
    </div></div>
  <p class="tm-muted">Owner: <?= tm_h($owner['name'] ?? '?') ?> · <?= tm_h((string) $bank['subject']) ?> <?= tm_h((string) $bank['class_level']) ?> · <?= tm_badge($bank['status']) ?></p>
  <?= tm_filter_bar($list, ['status' => ['' => 'Every status', 'pending' => 'Waiting', 'approved' => 'Approved', 'rejected' => 'Rejected']], 'Search question text') ?>
  <?php if (!$data['rows']): ?><p class="tm-muted">No questions.</p><?php endif; ?>
  <?php foreach ($data['rows'] as $q): ?>
    <div class="tm-question">
      <div class="tm-question-meta"><?= tm_badge($q['status']) ?> <span class="tm-muted">#<?= (int) $q['id'] ?> · <?= tm_h($q['qtype']) ?> · <?= tm_h($q['difficulty']) ?> · <?= tm_h($q['marks']) ?> marks</span></div>
      <div><?= nl2br(tm_h($q['question_text'])) ?></div>
      <?php if ($q['options']): ?><ol type="A"><?php foreach ($q['options'] as $o): ?><li class="<?= $o === $q['correct_answer'] ? 'tm-correct' : '' ?>"><?= tm_h($o) ?></li><?php endforeach; ?></ol>
      <?php else: ?><p class="tm-small">Answer: <span class="tm-correct"><?= tm_h($q['correct_answer']) ?></span></p><?php endif; ?>
      <?php if ($q['status'] !== 'approved'): ?><?= tm_button_form('question-api.php', 'review', ['ids' => $q['id'], 'decision' => 'approved'], 'Approve', 'tm-btn tm-btn-small tm-btn-ok') ?><?php endif; ?>
      <?= tm_button_form('question-api.php', 'question_delete', ['id' => $q['id']], 'Delete', 'tm-btn tm-btn-small tm-btn-ghost', 'Delete this question?') ?>
    </div>
  <?php endforeach; ?>
  <?= tm_pager($data['total'], $list) ?>
</section>
<?php else:
    $data = tm_list_banks($user, $_GET);
    $list = $data['list'];
    $teachers = tm_all('SELECT id, name FROM tm_teacher_profiles ORDER BY name LIMIT 500');
    $tOptions = ['' => 'Every teacher'];
    foreach ($teachers as $t) {
        $tOptions[(string) $t['id']] = $t['name'];
    }
?>
<div class="tm-help">You see every teacher's question banks. Teachers see only their own banks and banks shared with them. A lock always wins over sharing.</div>
<section class="tm-card">
  <?= tm_filter_bar($list, ['teacher_id' => $tOptions, 'status' => ['' => 'Active and archived', 'active' => 'Active', 'archived' => 'Archived'], 'locked' => ['' => 'Locked or not', '1' => 'Locked only']], 'Title, subject or teacher') ?>
  <div class="tm-table-wrap"><table class="tm-table">
    <thead><tr><th><?= tm_sort_link('Bank', 'title', $list) ?></th><th><?= tm_sort_link('Teacher', 'teacher', $list) ?></th><th class="tm-right"><?= tm_sort_link('Questions', 'questions', $list) ?></th><th class="tm-right">Waiting</th><th>Status</th><th><?= tm_sort_link('Created', 'created', $list) ?></th><th>Actions</th></tr></thead>
    <tbody>
    <?php if (!$data['rows']): ?><tr class="tm-empty-row"><td colspan="7">No question banks.</td></tr><?php endif; ?>
    <?php foreach ($data['rows'] as $b): ?>
      <tr><td><a href="<?= tm_h(tm_url('admin/question-vault.php', ['bank' => $b['id']])) ?>"><strong><?= tm_h($b['title']) ?></strong></a><br><span class="tm-muted tm-small"><?= tm_h((string) $b['subject']) ?> <?= tm_h((string) $b['class_level']) ?></span></td>
        <td><?= tm_h($b['teacher_name']) ?></td><td class="tm-right"><?= (int) $b['qcount'] ?></td><td class="tm-right"><?= (int) $b['pending_count'] ?></td>
        <td><?= tm_badge($b['status']) ?> <?= $b['locked'] ? '<span class="tm-lock-chip">🔒 locked</span>' : '' ?></td>
        <td class="tm-small tm-nowrap"><?= tm_h(tm_time($b['created_at'], 'd M Y')) ?></td>
        <td class="tm-actions"><a class="tm-btn tm-btn-small tm-btn-ghost" href="<?= tm_h(tm_url('admin/question-vault.php', ['bank' => $b['id']])) ?>">Open</a></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
  <?= tm_pager($data['total'], $list) ?>
</section>
<?php endif;
tm_page_end();
