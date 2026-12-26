<?php
/* Admin: approve or reject questions uploaded by teachers (in bulk). */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/api/question-api.php';
$user = tm_page_guard('admin');
$data = tm_pending_questions($user);
$list = $data['list'];
tm_page_start($user, 'admin', 'Question approval', 'approval');
?>
<div class="tm-help">Teachers' new and changed questions wait here. Other teachers never see a question before you approve it; a rejected question stays private to its owner.</div>
<section class="tm-card">
  <?= tm_filter_bar($list, ['status' => ['pending' => 'Waiting', 'approved' => 'Approved', 'rejected' => 'Rejected']], 'Question, teacher or bank') ?>
  <?= tm_form_open('question-api.php', 'review', ['class' => 'tm-form']) ?>
    <div class="tm-bulkbar">
      <label class="tm-check"><input type="checkbox" data-select-all="ids[]"> Select all on this page</label>
      <input type="text" name="note" maxlength="500" placeholder="Note to the teacher (needed when rejecting)">
      <button class="tm-btn tm-btn-small tm-btn-ok" type="submit" name="decision" value="approved">Approve selected</button>
      <button class="tm-btn tm-btn-small tm-btn-danger" type="submit" name="decision" value="rejected">Reject selected</button>
    </div>
    <?php if (!$data['rows']): ?><p class="tm-muted">Nothing here.</p><?php endif; ?>
    <?php foreach ($data['rows'] as $q): $opts = tm_json_decode($q['options_json']); ?>
      <div class="tm-question">
        <div class="tm-question-meta"><label class="tm-check"><input type="checkbox" name="ids[]" value="<?= (int) $q['id'] ?>"> #<?= (int) $q['id'] ?></label>
          <?= tm_badge($q['status']) ?> <span class="tm-muted"><?= tm_h($q['teacher_name']) ?> · <?= tm_h($q['bank_title']) ?> · <?= tm_h($q['qtype']) ?> · <?= tm_h($q['marks']) ?> marks · <?= tm_h(tm_time($q['created_at'])) ?></span></div>
        <div><?= nl2br(tm_h($q['question_text'])) ?></div>
        <?php if ($opts): ?><ol type="A"><?php foreach ($opts as $o): ?><li class="<?= $o === $q['correct_answer'] ? 'tm-correct' : '' ?>"><?= tm_h($o) ?></li><?php endforeach; ?></ol>
        <?php else: ?><p class="tm-small">Answer: <span class="tm-correct"><?= tm_h($q['correct_answer']) ?></span></p><?php endif; ?>
        <?php if ($q['explanation']): ?><p class="tm-small tm-muted">Explanation: <?= tm_h($q['explanation']) ?></p><?php endif; ?>
        <?php if ($q['review_note']): ?><p class="tm-small">Note: <?= tm_h($q['review_note']) ?></p><?php endif; ?>
      </div>
    <?php endforeach; ?>
  </form>
  <?= tm_pager($data['total'], $list) ?>
</section>
<?php tm_page_end();
