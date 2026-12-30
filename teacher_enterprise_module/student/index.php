<?php
/* Students: published exams, payment (UPI / Razorpay / PhonePe / test),
   taking a paid exam and the result. An exam opens only after the payment
   has been verified on the server. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/api/exam-api.php';
if (tm_config('payments.razorpay.key_id') && tm_config('payments.razorpay.key_secret')) {
    $GLOBALS['tm_csp_gateway'] = 'razorpay';   // lets Razorpay Checkout load on this page only
}
$user = tm_page_guard('student');
$sid = (int) $user['id'];
$examId = (int) ($_GET['exam'] ?? 0);
$extraScripts = [];
if ($examId <= 0):
    $exams = tm_student_exam_list($user);
    tm_page_start($user, 'student', 'Exams', 'exams');
    if (empty($user['registered'])): ?><div class="tm-warning">Please complete your registration before paying for an exam.</div><?php endif; ?>
<section class="tm-card"><h2>Exams you can take</h2>
  <?php if (!$exams): ?><p class="tm-muted">No exams are open right now.</p><?php endif; ?>
  <ul class="tm-list">
  <?php foreach ($exams as $e): ?>
    <li class="tm-student-exam"><div><strong><?= tm_h($e['title']) ?></strong> <span class="tm-muted tm-small">by <?= tm_h($e['teacher_name']) ?> · <?= tm_h((string) $e['subject']) ?> <?= tm_h((string) $e['class_level']) ?> · <?= (int) $e['duration_minutes'] ?> min</span><br>
      <?= (int) $e['price_paise'] ? tm_h(tm_money($e['price_paise'])) : 'Free' ?> <?= $e['paid'] && (int) $e['price_paise'] ? tm_badge('paid', 'ok') : '' ?> <?= $e['waiting'] ? tm_badge('payment being checked', 'warn') : '' ?>
      <?= $e['last_score'] ? '<span class="tm-small">Last score: ' . tm_h($e['last_score']['score'] . ' / ' . $e['last_score']['total']) . '</span>' : '' ?></div>
      <a class="tm-btn tm-btn-small" href="?exam=<?= (int) $e['id'] ?>"><?= $e['paid'] ? 'Open' : 'Pay and take' ?></a></li>
  <?php endforeach; ?>
  </ul>
</section>
<?php
else:
    $exam = tm_student_exam($user, $examId);
    $open = tm_one('SELECT * FROM tm_exam_attempts WHERE exam_id = ? AND student_id = ? AND submitted_at IS NULL AND started_at > ? ORDER BY id DESC LIMIT 1',
        [$examId, $sid, tm_now(-((int) $exam['duration_minutes'] + 5) * 60)]);
    $free = (int) $exam['price_paise'] === 0;
    $paid = $free || tm_student_paid_payment($sid, $examId) !== null;
    $pending = tm_one("SELECT * FROM tm_exam_payments WHERE exam_id = ? AND student_id = ? AND status IN ('created', 'pending_verification') AND created_at > ? ORDER BY id DESC LIMIT 1",
        [$examId, $sid, tm_now(-30 * 60)]);
    $last = tm_one('SELECT * FROM tm_exam_attempts WHERE exam_id = ? AND student_id = ? AND submitted_at IS NOT NULL ORDER BY id DESC LIMIT 1', [$examId, $sid]);
    $providers = tm_payment_providers();
    tm_page_start($user, 'student', $exam['title'], 'exams');
?>
<p><a href="<?= tm_h(tm_url('student/index.php')) ?>">← All exams</a></p>
<?php if ($open):
    $qids = array_map('intval', tm_json_decode($open['question_ids_json']));
    $qs = $qids ? tm_all('SELECT id, qtype, question_text, options_json, marks FROM tm_questions WHERE id IN (' . implode(',', $qids) . ')') : [];
    $byId = [];
    foreach ($qs as $q) {
        $byId[(int) $q['id']] = $q;
    }
    $end = gmdate('Y-m-d\TH:i:s\Z', strtotime($open['started_at'] . ' UTC') + (int) $exam['duration_minutes'] * 60);
    $extraScripts[] = 'student.js';
?>
<section class="tm-card"><div class="tm-card-head"><h2>Answer the questions</h2><strong id="tm-timer" data-end="<?= tm_h($end) ?>" aria-live="polite"></strong></div>
  <?= tm_form_open('exam-api.php', 'student_submit', ['class' => 'tm-form', 'id' => 'tm-exam-form', 'data-confirm' => 'Submit your answers? You cannot change them afterwards.']) ?>
    <input type="hidden" name="attempt_id" value="<?= (int) $open['id'] ?>">
    <?php $n = 0; foreach ($qids as $qid): if (!isset($byId[$qid])) { continue; } $q = $byId[$qid]; $n++; $opts = tm_json_decode($q['options_json']) ?: []; ?>
      <fieldset class="tm-question"><legend><strong><?= $n ?>.</strong> <?= nl2br(tm_h($q['question_text'])) ?> <span class="tm-muted tm-small">(<?= tm_h($q['marks']) ?> marks)</span></legend>
        <?php if ($q['qtype'] === 'short_answer'): ?><input name="answers[<?= (int) $qid ?>]" maxlength="500" aria-label="Your answer">
        <?php else: foreach (($q['qtype'] === 'true_false' ? ['True', 'False'] : $opts) as $i => $o): ?>
          <label class="tm-option"><input type="radio" name="answers[<?= (int) $qid ?>]" value="<?= tm_h($o) ?>"> <?= $q['qtype'] === 'mcq' ? chr(65 + $i) . '. ' : '' ?><?= tm_h($o) ?></label>
        <?php endforeach; endif; ?>
      </fieldset>
    <?php endforeach; ?>
    <div><button class="tm-btn" type="submit">Submit answers</button></div>
  </form>
</section>
<?php elseif ($paid): ?>
<section class="tm-card"><h2><?= $free ? 'Free exam' : 'Your payment is confirmed' ?></h2>
  <p><?= (int) $exam['duration_minutes'] ?> minutes. The timer starts when you press Start. <?= $free ? '' : 'One payment = one attempt.' ?></p>
  <?= tm_button_form('exam-api.php', 'student_start', ['exam_id' => $examId], 'Start the exam', 'tm-btn tm-btn-ok') ?>
</section>
<?php else: ?>
<section class="tm-card"><h2>Pay <?= tm_h(tm_money($exam['price_paise'])) ?> to take this exam</h2>
  <?php if ($exam['description']): ?><p><?= nl2br(tm_h($exam['description'])) ?></p><?php endif; ?>
  <?php if ($pending && $pending['status'] === 'pending_verification'): ?>
    <div class="tm-help">We received your UPI transaction ID (<span class="tm-mono"><?= tm_h((string) $pending['utr']) ?></span>). The admin is checking it; the exam opens as soon as it is confirmed.</div>
  <?php elseif ($pending && isset($providers[$pending['provider']])):
      $p = $pending; ?>
    <div class="tm-help">Payment #<?= (int) $p['id'] ?> started with <?= tm_h($providers[$p['provider']]) ?>.</div>
    <?php if ($p['provider'] === 'mock'): ?>
      <p class="tm-warning">Test mode: no real money moves.</p>
      <?= tm_button_form('payment-api.php', 'mock_pay', ['payment_id' => $p['id'], 'outcome' => 'success'], 'Pay (test, succeeds)', 'tm-btn tm-btn-ok') ?>
      <?= tm_button_form('payment-api.php', 'mock_pay', ['payment_id' => $p['id'], 'outcome' => 'failed'], 'Pay (test, fails)', 'tm-btn tm-btn-ghost') ?>
    <?php elseif ($p['provider'] === 'upi'): $c = tm_payment_checkout_data($p, $exam, $user); ?>
      <ol><li>Pay exactly <strong><?= tm_h($c['amount_text']) ?></strong> to UPI ID <strong class="tm-mono"><?= tm_h($c['upi']['vpa']) ?></strong> (<?= tm_h($c['upi']['payee']) ?>) <button type="button" class="tm-btn tm-btn-small tm-btn-ghost" data-copy="<?= tm_h($c['upi']['vpa']) ?>">Copy</button>
        — on a phone: <a href="<?= tm_h($c['upi']['link']) ?>">open your UPI app</a>.</li>
        <li><?= tm_h($c['upi']['next']) ?></li></ol>
      <?= tm_form_open('payment-api.php', 'upi_utr', ['class' => 'tm-form']) ?><input type="hidden" name="payment_id" value="<?= (int) $p['id'] ?>">
        <label>UPI transaction ID (UTR, 12 digits) <input name="utr" required inputmode="numeric" pattern="[0-9]{12}" maxlength="12"></label>
        <div><button class="tm-btn" type="submit">I have paid</button></div></form>
    <?php elseif ($p['provider'] === 'razorpay'): $c = tm_payment_checkout_data($p, $exam, $user); $extraScripts[] = 'student.js'; ?>
      <button type="button" class="tm-btn" id="tm-razorpay" data-options="<?= tm_h(tm_json_encode($c['razorpay'])) ?>">Pay <?= tm_h($c['amount_text']) ?> with Razorpay</button>
      <?= tm_form_open('payment-api.php', 'razorpay_verify', ['id' => 'tm-razorpay-done', 'class' => 'tm-hidden']) ?><input type="hidden" name="razorpay_order_id"><input type="hidden" name="razorpay_payment_id"><input type="hidden" name="razorpay_signature"></form>
      <script src="https://checkout.razorpay.com/v1/checkout.js" defer></script>
    <?php elseif ($p['provider'] === 'phonepe'): ?>
      <?= tm_button_form('payment-api.php', 'create', ['exam_id' => $examId, 'provider' => 'phonepe'], 'Continue to PhonePe', 'tm-btn') ?>
    <?php endif; ?>
    <p class="tm-small tm-muted">Want another way? Choose below (this payment is then left unused).</p>
  <?php endif; ?>
  <?php if (!$pending || $pending['status'] === 'created'): ?>
    <h3>Choose how to pay</h3>
    <p><?php foreach ($providers as $key => $label): ?><?= tm_button_form('payment-api.php', 'create', ['exam_id' => $examId, 'provider' => $key], $label, 'tm-btn tm-btn-ghost') ?> <?php endforeach; ?></p>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php if ($last && !$open):
    $answers = tm_json_decode($last['answers_json']) ?: [];
    $qids = array_map('intval', tm_json_decode($last['question_ids_json']));
    $qs = $qids ? tm_all('SELECT id, qtype, question_text, correct_answer, explanation FROM tm_questions WHERE id IN (' . implode(',', $qids) . ')') : []; ?>
<section class="tm-card"><h2>Your last result: <?= tm_h($last['score'] . ' / ' . $last['total']) ?></h2>
  <?php foreach ($qs as $q): $given = (string) ($answers[$q['id']] ?? ''); $ok = tm_score_answer($q, $given); ?>
    <div class="tm-question"><div><?= nl2br(tm_h($q['question_text'])) ?></div>
      <p class="tm-small"><?= $ok ? '<span class="tm-result-ok">✓ Correct</span>' : '<span class="tm-result-bad">✗ Wrong</span>' ?> · Your answer: <?= tm_h($given !== '' ? $given : '—') ?> · Correct: <strong><?= tm_h($q['correct_answer']) ?></strong></p>
      <?php if ($q['explanation']): ?><p class="tm-small tm-muted"><?= tm_h($q['explanation']) ?></p><?php endif; ?></div>
  <?php endforeach; ?>
</section>
<?php endif;
endif;
tm_page_end($extraScripts);
