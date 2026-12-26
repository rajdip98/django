<?php
/* Shared question fields (used by the upload and edit forms).
   Expects $qv (question row or []) and $qopts (options list). */
declare(strict_types=1);
if (!defined('TM_ROOT')) {
    http_response_code(404);
    exit;
}
$qv = isset($qv) && is_array($qv) ? $qv : [];
$qopts = isset($qopts) && is_array($qopts) ? $qopts : [];
$type = (string) ($qv['qtype'] ?? 'mcq');
?>
<div class="tm-form-row">
  <label>Type <select name="qtype"><?php foreach (['mcq' => 'Multiple choice', 'true_false' => 'True / False', 'short_answer' => 'Short answer'] as $k => $v): ?><option value="<?= $k ?>"<?= $type === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
  <label>Marks <input name="marks" inputmode="decimal" value="<?= tm_h((string) ($qv['marks'] ?? '1')) ?>" required></label>
  <label>Difficulty <select name="difficulty"><?php foreach (['easy' => 'Easy', 'medium' => 'Medium', 'hard' => 'Hard'] as $k => $v): ?><option value="<?= $k ?>"<?= ($qv['difficulty'] ?? 'medium') === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
</div>
<label>Question <textarea name="question_text" required minlength="5" maxlength="5000"><?= tm_h((string) ($qv['question_text'] ?? '')) ?></textarea></label>
<div data-mcq-options class="tm-form-row">
  <?php for ($i = 0; $i < 6; $i++): ?><label>Option <?= chr(65 + $i) ?><?= $i < 2 ? '' : ' (optional)' ?> <input name="options[]" maxlength="500" value="<?= tm_h((string) ($qopts[$i] ?? '')) ?>"></label><?php endfor; ?>
</div>
<p data-tf-hint class="tm-muted tm-small tm-hidden">Write True or False as the correct answer.</p>
<div class="tm-form-row">
  <label>Correct answer (option letter or text) <input name="correct_answer" required maxlength="500" value="<?= tm_h((string) ($qv['correct_answer'] ?? '')) ?>"></label>
  <label>Explanation (optional) <input name="explanation" maxlength="2000" value="<?= tm_h((string) ($qv['explanation'] ?? '')) ?>"></label>
</div>
