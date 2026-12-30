<?php
/* Teacher: add questions one by one or from a CSV file. Every question
   waits for the admin's approval before other teachers can see it. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/api/question-api.php';
$user = tm_page_guard('teacher');
$t = tm_teacher_id($user);
$banks = array_values(array_filter(tm_all("SELECT * FROM tm_question_banks WHERE teacher_id = ? AND status = 'active' ORDER BY title", [$t]), function ($b) use ($user) {
    return tm_bank_can($user, $b, 'manage');
}));
$selected = (int) ($_GET['bank'] ?? ($banks[0]['id'] ?? 0));
$result = $_SESSION['tm']['result'] ?? null;
unset($_SESSION['tm']['result']);
tm_page_start($user, 'teacher', 'Upload questions', 'upload');
?>
<?php if (!$banks): ?>
<div class="tm-empty"><h2>No question bank to add to</h2><p>Create a question bank first (locked and archived banks cannot take new questions).</p>
  <a class="tm-btn" href="<?= tm_h(tm_url('teacher/question-vault.php')) ?>">Go to the question vault</a></div>
<?php else: ?>
<div class="tm-help">New questions are private to you until the admin approves them. Even then, other teachers only see them if you or the admin give them access.</div>
<?php if ($result && $result['action'] === 'upload_csv'): ?>
<section class="tm-card"><h2>File check</h2>
  <?php if ($result['errors']): ?><h3>Rows with problems</h3><ul class="tm-list"><?php foreach ($result['errors'] as $e): ?><li>Row <?= (int) $e['row'] ?>: <?= tm_h((string) $e['error']) ?></li><?php endforeach; ?></ul><?php endif; ?>
  <?php if ($result['preview']): ?><h3>First rows that are ready</h3>
    <div class="tm-table-wrap"><table class="tm-table"><thead><tr><th>Row</th><th>Question</th><th>Type</th><th>Options</th><th>Answer</th><th>Marks</th></tr></thead><tbody>
    <?php foreach ($result['preview'] as $p): ?><tr><td><?= (int) $p['row'] ?></td><td><?= tm_h(mb_substr((string) $p['question_text'], 0, 160)) ?></td><td><?= tm_h((string) $p['qtype']) ?></td><td class="tm-small"><?= tm_h(implode(' | ', (array) $p['options'])) ?></td><td><?= tm_h((string) $p['correct_answer']) ?></td><td><?= tm_h((string) $p['marks']) ?></td></tr><?php endforeach; ?>
    </tbody></table></div><p class="tm-muted tm-small">Nothing was saved yet. Upload again without "Only check" to add them.</p><?php endif; ?>
</section>
<?php endif; ?>
<div class="tm-grid tm-grid-2">
<section class="tm-card"><h2>Add one question</h2>
  <?= tm_form_open('question-api.php', 'question_create', ['class' => 'tm-form']) ?>
    <label>Question bank <select name="bank_id" required><?php foreach ($banks as $b): ?><option value="<?= (int) $b['id'] ?>"<?= (int) $b['id'] === $selected ? ' selected' : '' ?>><?= tm_h($b['title']) ?></option><?php endforeach; ?></select></label>
    <?php $qv = []; $qopts = []; require dirname(__DIR__) . '/includes/question-form.php'; ?>
    <div><button class="tm-btn" type="submit">Add question</button></div>
  </form>
</section>
<section class="tm-card"><h2>Upload a CSV file</h2>
  <?= tm_form_open('question-api.php', 'upload_csv', ['class' => 'tm-form', 'enctype' => 'multipart/form-data']) ?>
    <label>Question bank <select name="bank_id" required><?php foreach ($banks as $b): ?><option value="<?= (int) $b['id'] ?>"<?= (int) $b['id'] === $selected ? ' selected' : '' ?>><?= tm_h($b['title']) ?></option><?php endforeach; ?></select></label>
    <label>CSV file (up to 2 MB, <?= (int) tm_config('uploads.max_csv_rows', 500) ?> rows) <input type="file" name="file" accept=".csv,text/csv" required data-csv-preview></label>
    <p id="tm-csv-preview" class="tm-muted tm-small" aria-live="polite"></p>
    <label class="tm-check"><input type="checkbox" name="preview" value="1"> Only check the file (save nothing)</label>
    <div><button class="tm-btn" type="submit">Upload</button></div>
  </form>
  <details class="tm-details"><summary>How to make the file</summary>
    <p class="tm-small">First row (column names): <code>question,type,option_a,option_b,option_c,option_d,answer,marks,difficulty,explanation</code></p>
    <p class="tm-small">type is <code>mcq</code>, <code>true_false</code> or <code>short_answer</code>. answer can be the option letter (A, B …) or its text. You can also put all options in one <code>options</code> column separated by <code>|</code>. Save as "CSV UTF-8" from Excel or Google Sheets.</p>
    <p class="tm-small">Example row: <code>"What is 2 + 2?",mcq,3,4,5,6,B,1,easy,"2 + 2 = 4"</code></p>
  </details>
</section>
</div>
<?php endif;
tm_page_end(['teacher.js', 'question-vault.js']);
