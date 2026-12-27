<?php
/*
 * Exams on the website:
 *   exam.php?list=1        the open exams, for the Exams page (JSON, no answers): for a signed-in student only
 *                          those of their board and class (from registration), with their subject and chapter
 *                          ("" for all), which they choose on the Exams page
 *   exam.php?id=N          one exam: details, the fee (paid on order.php) and the Start button
 *   exam.php?attempt=ID    taking the exam (timer; one question at a time; answers are saved as the student goes)
 *   exam.php?result=ID     the result, with the marked answers and the Retest button
 * Exams are written in the website admin (admin.php → Exams). Each attempt of an exam with a fee
 * is paid once (Admin → Settings → Payment → Exam fee; an exam can have its own fee).
 */

require __DIR__ . '/site-layout.php';

if (isset($_GET['list'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    $me = student_current();
    $out = ['exams' => exams_public($me), 'boards' => EXAM_BOARDS];
    if ($me) {
        $out['me'] = ['board' => $me['board'], 'class_level' => $me['class_level'], 'subject' => $me['subject'] ?? '',
                      'chapter' => $me['chapter'] ?? '', 'for' => exam_for_text(['board' => $me['board'], 'class_level' => $me['class_level'],
                      'subject' => '', 'chapter' => '']), 'csrf' => $_SESSION['csrf'] ?? ''];
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$action = (string) ($_POST['action'] ?? '');
$student = student_current();

function exam_owned_attempt($student, $id) {
    $attempt = attempt_get($id);
    if (!$attempt || !$student || $attempt['email'] !== strtolower($student['email'])) {
        return null;
    }
    return $attempt;
}

/* One question of the exam page. */
function exam_question_html($q, $n, $count, $given) {
    ob_start(); ?>
        <fieldset class="card q-card" id="q<?= $n + 1 ?>" data-qid="<?= h($q['id']) ?>">
          <legend class="q-head"><span class="q-num">Question <?= $n + 1 ?> of <?= $count ?></span>
            <span class="tag"><?= (int) $q['marks'] ?> mark<?= $q['marks'] > 1 ? 's' : '' ?></span></legend>
          <p class="q-text"><?= nl2br(h(exam_shown_text($q['text']))) ?></p>
          <?php if ($q['type'] === 'fill_blank'): ?>
            <label class="visually-hidden" for="a-<?= h($q['id']) ?>">Your answer</label>
            <input type="text" id="a-<?= h($q['id']) ?>" name="q[<?= h($q['id']) ?>]" value="<?= h($given ?? '') ?>" maxlength="300" autocomplete="off" placeholder="Type your answer">
          <?php else: ?>
            <div class="q-options">
            <?php foreach ($q['order'] as $i): ?>
              <label class="q-option"><input type="radio" name="q[<?= h($q['id']) ?>]" value="<?= (int) $i ?>"<?= $given !== null && (int) $given === (int) $i ? ' checked' : '' ?>>
                <span><?= h(exam_shown_text($q['options'][$i], true)) ?></span></label>
            <?php endforeach; ?>
            </div>
            <button type="button" class="btn-link small" data-clear>Clear answer</button>
          <?php endif; ?>
        </fieldset>
<?php
    return ob_get_clean();
}

/*
 * One question at a time: the question the student is on, with "Save & next" and "Skip";
 * after the last one, the end of the exam with "Submit exam".
 */
function exam_step_html($attempt) {
    $count = count($attempt['questions']);
    $pos = (int) $attempt['position'];
    $answers = (array) $attempt['answers'];
    ob_start();
    if ($pos < $count):
        $q = $attempt['questions'][$pos];
        $before = count(array_filter(array_slice($attempt['questions'], 0, $pos), function ($x) use ($answers) { return array_key_exists($x['id'], $answers); }));
        $last = $pos + 1 >= $count; ?>
        <div data-step-q data-pos="<?= $pos ?>" data-before="<?= $before ?>">
          <div class="exam-progress" aria-hidden="true"><span style="width:<?= round($pos / max(1, $count) * 100, 1) ?>%"></span></div>
          <?= exam_question_html($q, $pos, $count, $answers[$q['id']] ?? null) ?>
          <div class="exam-step-nav">
            <?php if ($pos > 0): ?><button class="btn btn-ghost" type="submit" name="go" value="back" formaction="exam.php?step=1" data-step="back">◀ Previous</button><?php endif; ?>
            <button class="btn btn-primary" type="submit" name="go" value="save" formaction="exam.php?step=1" data-step="save"><?= $last ? 'Save &amp; finish' : 'Save &amp; next ➜' ?></button>
            <button class="btn btn-ghost" type="submit" name="go" value="skip" formaction="exam.php?step=1" data-step="skip"><?= $last ? 'Skip &amp; finish' : 'Skip ➜' ?></button>
          </div>
          <p class="small muted center" data-step-note>Answer the question and press <strong>Save &amp; next</strong>, or press <strong>Skip</strong>.
            Pressed by mistake? <strong>◀ Previous</strong> takes you back to change an answer.</p>
        </div>
    <?php else: $answered = count(array_filter($attempt['questions'], function ($x) use ($answers) { return array_key_exists($x['id'], $answers); })); ?>
        <div data-step-q data-pos="<?= $count ?>" data-before="<?= $answered ?>">
          <div class="exam-progress" aria-hidden="true"><span style="width:100%"></span></div>
          <div class="card exam-submit exam-end">
            <h2>You have seen every question</h2>
            <p>You answered <strong><?= $answered ?> of <?= $count ?></strong> question<?= $count == 1 ? '' : 's' ?>. Submit the exam to see your result.</p>
            <p class="btn-row"><button class="btn btn-ghost" type="submit" name="go" value="back" formaction="exam.php?step=1" data-step="back">◀ Back to the last question</button>
              <button class="btn btn-primary btn-lg" type="submit">Submit exam</button></p>
          </div>
        </div>
    <?php endif;
    return ob_get_clean();
}

if ($method === 'POST') {
    if ($action === 'choose') {
        // The Exams page: the student's subject and chapter ("" for all), kept with their account (their board and
        // class come from registration and change on the account page).
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        $chosen = $student && student_csrf_ok() ? student_set_choice($student['email'], $_POST) : null;
        http_response_code($chosen ? 200 : 403);
        echo json_encode(['ok' => (bool) $chosen, 'me' => $chosen], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    if ($action === 'step' || isset($_GET['step'])) {
        // One question at a time: "Save & next" / "Skip". With JavaScript the next question comes back
        // as HTML (the page stays in full screen); without, the page opens again on the next question.
        $ajax = ($_POST['ajax'] ?? '') === '1';
        $attempt = $student && student_csrf_ok() ? exam_owned_attempt($student, $_POST['attempt'] ?? '') : null;
        if ($attempt) {
            $attempt = attempt_finish_if_expired($attempt);
            $go = (string) ($_POST['go'] ?? '');
            list(, $attempt) = attempt_step($attempt, (array) ($_POST['q'] ?? []), in_array($go, ['save', 'skip'], true), $go === 'skip', $go === 'back');
        }
        if (!$ajax) {
            site_redirect($attempt ? 'exam.php?attempt=' . $attempt['id'] : 'student.php');
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        if (!$attempt) {
            http_response_code(409);
            echo json_encode(['ok' => false]);
            exit;
        }
        echo json_encode(['ok' => true, 'finished' => $attempt['status'] !== 'open', 'result' => 'exam.php?result=' . $attempt['id'],
                          'position' => (int) $attempt['position'], 'answered' => count((array) $attempt['answers']),
                          'html' => $attempt['status'] === 'open' ? exam_step_html($attempt) : ''], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    if ($action === 'save') {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        $attempt = $student && student_csrf_ok() ? exam_owned_attempt($student, $_POST['attempt'] ?? '') : null;
        $ok = $attempt && attempt_save_answers($attempt, (array) ($_POST['q'] ?? []), is_string($_POST['qt'] ?? null) ? $_POST['qt'] : null);
        http_response_code($ok ? 200 : 409);
        echo json_encode(['ok' => (bool) $ok]);
        exit;
    }
    if ($action === 'lock') {
        // A full-screen exam: the student left it, or is back in full screen.
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        $attempt = $student && student_csrf_ok() ? exam_owned_attempt($student, $_POST['attempt'] ?? '') : null;
        if (!$attempt) {
            http_response_code(409);
            echo json_encode(['ok' => false]);
            exit;
        }
        $attempt = attempt_finish_if_expired($attempt);
        list($attempt, $finished) = attempt_lock_event($attempt, (string) ($_POST['event'] ?? ''), (string) ($_POST['why'] ?? ''),
                                                       (array) ($_POST['q'] ?? []), is_string($_POST['qt'] ?? null) ? $_POST['qt'] : null);
        echo json_encode(['ok' => true, 'leaves' => (int) ($attempt['leaves'] ?? 0), 'limit' => (int) ($attempt['lock_limit'] ?? 0),
                          'finished' => $finished, 'result' => 'exam.php?result=' . $attempt['id']]);
        exit;
    }
    if (!$student) {
        site_redirect('student.php?action=login');
    }
    if (!student_csrf_ok()) {
        site_flash('That page had expired. Please try again.');
        site_redirect('student.php');
    }
    if ($action === 'start') {
        $exam = exam_get($_POST['exam'] ?? 0);
        list($attempt, $why) = attempt_start($exam, $student);
        if (!$attempt && $why === 'pay') {
            // The fee of this attempt is not paid yet: the payment page (the wallet, online, or the UPI QR code and the UTR).
            list($order, $why) = exam_fee_start($exam, $student, contact_settings());
            if ($order) {
                site_redirect('order.php?id=' . $order['id']);
            }
        }
        if (!$attempt) {
            site_flash($why);
            site_redirect($exam ? 'exam.php?id=' . (int) $exam['id'] : 'exams.html');
        }
        if ($exam && $exam['subject'] !== '') {
            // The exams page opens on this subject and chapter next time.
            db_update('site_students', ['subject' => text_cut($exam['subject'], 100), 'chapter' => text_cut($exam['chapter'], 150)],
                      ['email' => strtolower($student['email'])]);
        }
        site_redirect('exam.php?attempt=' . $attempt['id']);
    }
    if ($action === 'submit') {
        $attempt = exam_owned_attempt($student, $_POST['attempt'] ?? '');
        if (!$attempt) {
            site_redirect('student.php');
        }
        $attempt = attempt_finish($attempt, (array) ($_POST['q'] ?? []), '', is_string($_POST['qt'] ?? null) ? $_POST['qt'] : null);
        site_redirect('exam.php?result=' . $attempt['id']);
    }
    site_redirect('exams.html');
}

/* ---- Taking the exam ---- */
if (isset($_GET['attempt'])) {
    if (!$student) {
        site_redirect('student.php?action=login');
    }
    $attempt = exam_owned_attempt($student, $_GET['attempt']);
    if (!$attempt) {
        site_redirect('student.php');
    }
    $attempt = attempt_finish_if_expired($attempt);
    if ($attempt['status'] === 'open' && !empty($attempt['lock'])) {
        list($attempt) = attempt_lock_event($attempt, 'reopen');   // opening the page again while the exam runs is a time out
    }
    if ($attempt['status'] !== 'open') {
        site_redirect('exam.php?result=' . $attempt['id']);
    }
    $left = max(0, $attempt['deadline'] - time());
    $answers = (array) $attempt['answers'];
    $count = count($attempt['questions']);
    $lock = !empty($attempt['lock']);
    $lockState = (array) $attempt['lock_state'] + ['in' => false, 'away' => false];
    $one = !empty($attempt['one_by_one']);
    $leaves = (int) $attempt['leaves'];
    $limit = (int) $attempt['lock_limit'];
    page_start($attempt['exam_title'], 'exams', 'taking-exam' . ($lock ? ' exam-locked exam-away' : '')); ?>
    <div class="exam-bar">
      <div class="container exam-bar-in">
        <div><strong><?= h($attempt['exam_title']) ?></strong><br>
          <span class="small"><span data-answered><?= count($answers) ?></span> / <?= $count ?> answered</span></div>
        <div class="exam-bar-end">
          <div class="exam-timer" role="timer" aria-live="off" data-seconds-left="<?= $left ?>" title="Time left"><?= sprintf('%02d:%02d', intdiv($left, 60), $left % 60) ?></div>
          <button class="btn btn-light btn-sm" type="submit" form="exam-form">Finish exam</button>
        </div>
      </div>
    </div>
    <?php if ($lock): ?>
    <div class="exam-lock" data-lock-screen role="dialog" aria-modal="true" aria-labelledby="lock-title">
      <div class="card exam-lock-box">
        <h2 id="lock-title" data-lock-title><?= $lockState['in'] ? 'You left the exam' : 'This exam runs in full screen' ?></h2>
        <p class="notice notice-warn" data-lock-warn<?= $lockState['in'] && $leaves ? '' : ' hidden' ?>><?php if ($lockState['in'] && $leaves): ?>You have left the exam
          <?= $leaves ?> time<?= $leaves == 1 ? '' : 's' ?><?= $limit ? ' of ' . $limit . '. At ' . $limit . ', your exam is sent by itself' : '' ?>.<?php endif; ?></p>
        <ul class="exam-lock-rules">
          <li>The questions show only in full screen. Stay in it until you finish the exam.</li>
          <li><strong>Leaving counts</strong>: pressing Esc, going to another tab, window or app, or opening this page again.<?php if ($limit): ?>
            After <strong><?= $limit ?> time<?= $limit == 1 ? '' : 's' ?></strong>, your exam is sent by itself with the answers you gave.<?php endif; ?></li>
          <li>The Back button is turned off until you press <strong>Finish exam</strong> or the time is up.</li>
          <li>The timer keeps running while you are out. Your answers are saved as you go.</li>
          <li>Copying, right-click and printing are turned off. Press <strong>Finish exam</strong> when you are done.</li>
        </ul>
        <p class="small muted" data-lock-note></p>
        <noscript><p class="notice notice-warn">Turn on JavaScript in your browser to take this exam.</p></noscript>
        <p class="btn-row"><button class="btn btn-primary btn-lg" type="button" data-lock-go><?= $lockState['in'] ? 'Back to the exam in full screen' : 'Start the exam in full screen' ?></button></p>
      </div>
    </div>
    <?php endif; ?>
    <div class="exam-ask" data-exam-ask hidden role="dialog" aria-modal="true" aria-labelledby="ask-title">
      <div class="card exam-lock-box">
        <h2 id="ask-title">Submit your answers?</h2>
        <p data-ask-text></p>
        <p class="btn-row"><button class="btn btn-primary" type="button" data-ask-yes>Submit exam</button>
          <button class="btn btn-ghost" type="button" data-ask-no>Back to the questions</button></p>
      </div>
    </div>
    <section class="section"><div class="container narrow">
      <p class="notice notice-info small">The timer keeps running if you leave this page. Your answers are saved as you go,
        and the exam is sent by itself when the time is up.<?= $one ? ' One question shows at a time.' : '' ?></p>
      <form method="post" action="exam.php" id="exam-form" data-exam-form<?= $one ? ' data-one="1" data-count="' . $count . '"' : '' ?><?php if ($lock): ?> data-lock="1" data-lock-in="<?= $lockState['in'] ? 1 : 0 ?>"
            data-leaves="<?= $leaves ?>" data-lock-limit="<?= $limit ?>"<?php endif; ?>>
        <?= site_csrf_field() ?>
        <input type="hidden" name="attempt" value="<?= h($attempt['id']) ?>">
        <input type="hidden" name="action" value="submit">
        <?php if (!$one): ?><input type="hidden" name="qt" value="" data-qt><?php endif; ?>
        <?php if ($one): ?>
        <div data-step-box><?= exam_step_html($attempt) ?></div>
        <?php else: ?>
        <?php foreach ($attempt['questions'] as $n => $q): ?>
        <?= exam_question_html($q, $n, $count, $answers[$q['id']] ?? null) ?>
        <?php endforeach; ?>
        <div class="card exam-submit">
          <p data-unanswered-note class="muted"></p>
          <button class="btn btn-primary btn-lg" type="submit">Submit exam</button>
        </div>
        <?php endif; ?>
      </form>
    </div></section>
<?php
    page_end();
    exit;
}

/* ---- The AI's feedback on a result, once it is written (asked by the result page while it waits) ---- */
if (isset($_GET['feedback'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $attempt = $student ? exam_owned_attempt($student, $_GET['feedback']) : null;
    $fb = $attempt && $attempt['status'] === 'done' ? auto_feedback_for($attempt) : null;
    echo json_encode(['ready' => is_array($fb), 'waiting' => $fb === false, 'body' => is_array($fb) ? (string) $fb['body'] : '']);
    exit;
}

/* ---- Result ---- */
if (isset($_GET['result'])) {
    if (!$student) {
        site_redirect('student.php?action=login');
    }
    $attempt = exam_owned_attempt($student, $_GET['result']);
    if (!$attempt) {
        site_redirect('student.php');
    }
    $attempt = attempt_finish_if_expired($attempt);
    if ($attempt['status'] === 'open') {
        site_redirect('exam.php?attempt=' . $attempt['id']);
    }
    $exam = exam_get($attempt['exam_id']);
    $taken = max(0, $attempt['submitted'] - $attempt['started']);
    $tries = count(results_for($student['email'], $attempt['exam_id']));
    $canRetest = $exam && $exam['published'] && exam_ready_questions($exam) && exam_for_student($exam, $student) &&
                 exam_fits_student($exam, $student) && ($exam['attempts'] == 0 || $tries < $exam['attempts']);
    $retestFee = $exam ? exam_fee_paise($exam, contact_settings()) : 0;
    $retestPaid = $canRetest && $retestFee > 0 && exam_fee_ticket($exam, $student['email']);
    page_start('Result – ' . $attempt['exam_title'], 'exams'); ?>
    <section class="page-head"><div class="container">
      <h1><?= h($attempt['exam_title']) ?></h1>
      <p>Submitted <?= h(date('d M Y, H:i', $attempt['submitted'])) ?> · Time taken <?= intdiv($taken, 60) ?> min <?= $taken % 60 ?> s<?=
        (int) ($attempt['try_number'] ?? 1) > 1 ? ' · Retest ' . ((int) $attempt['try_number'] - 1) : '' ?></p>
    </div></section>
    <section class="section"><div class="container narrow">
      <div class="card result-card">
        <div class="result-score <?= $attempt['passed'] ? 'is-pass' : 'is-fail' ?>">
          <span class="result-percent"><?= fmt_num($attempt['percent']) ?>%</span>
          <span><?= $attempt['passed'] ? 'Passed' : 'Not passed' ?><?= ($grade = grade_for($attempt['percent'], contact_settings())) !== '' ? ' · Grade ' . h($grade) : '' ?></span>
        </div>
        <div class="grid grid-4 result-stats">
          <div><strong><?= fmt_num($attempt['score']) ?> / <?= (int) $attempt['total'] ?></strong><span>Score</span></div>
          <div><strong class="text-green"><?= (int) $attempt['correct'] ?></strong><span>Correct</span></div>
          <div><strong class="text-red"><?= (int) $attempt['wrong'] ?></strong><span>Wrong</span></div>
          <div><strong><?= (int) $attempt['unanswered'] ?></strong><span>Not answered</span></div>
        </div>
        <?php if (!empty($attempt['lock']) && $attempt['leaves'] > 0): ?><p class="notice notice-warn small center"><?=
          strpos((string) $attempt['note'], 'sent by itself') === 0 ? 'Your exam was sent by itself because you left full screen ' . (int) $attempt['leaves'] . ' time' . ($attempt['leaves'] == 1 ? '' : 's') . '.'
            : 'You left full screen ' . (int) $attempt['leaves'] . ' time' . ($attempt['leaves'] == 1 ? '' : 's') . ' during the exam.' ?></p><?php endif; ?>
        <?php if ($attempt['negative'] > 0): ?><p class="small muted center"><?= fmt_num($attempt['negative']) ?> mark(s) taken off for each wrong answer. Pass mark: <?= (int) $attempt['pass_percent'] ?>%.</p>
        <?php else: ?><p class="small muted center">Pass mark: <?= (int) $attempt['pass_percent'] ?>%.</p><?php endif; ?>
        <?php $certFlash = site_flash(); $cert = cert_for_attempt($attempt['id']); $certOpts = cert_options(contact_settings());
              $certOpen = $cert ? !$cert['revoked'] : ($certOpts['auto'] && cert_attempt_earns($attempt, $certOpts));
              $certMailed = $cert && !$cert['revoked'] && $certOpts['mail'] && $cert['email'] !== '' && time() - strtotime($cert['created_at']) < 900; ?>
        <?php if ($certFlash): ?><p class="notice notice-info" role="status"><?= h($certFlash) ?></p><?php endif; ?>
        <?php if ($certMailed): ?><p class="notice notice-info center" role="status">🏅 Your <?= h($cert['title']) ?> is ready, and we are emailing it to <strong><?= h($cert['email']) ?></strong>.</p><?php endif; ?>
        <p class="btn-row center">
          <?php if ($certOpen): ?><a class="btn btn-primary" href="certificate.php?attempt=<?= h($attempt['id']) ?>"<?= $cert ? '' : ' data-busy="Making your certificate…"' ?>>🏅 <?= $cert ? 'Your certificate' : 'Get your certificate' ?></a><?php endif; ?>
          <a class="btn <?= $certOpen ? 'btn-ghost' : 'btn-primary' ?>" href="student.php">My account</a>
          <a class="btn btn-ghost" href="exams.html">More exams</a></p>
        <?php if ($canRetest): ?>
        <form method="post" action="exam.php" class="retest-box">
          <?= site_csrf_field() ?><input type="hidden" name="exam" value="<?= (int) $exam['id'] ?>">
          <p><strong><?= $attempt['passed'] ? 'Want a better score?' : 'You did not pass this time – try again.' ?></strong>
            In a retest you get the same questions in a new order: the first question goes to the end and every other question moves up one place.</p>
          <button class="btn <?= $attempt['passed'] ? 'btn-ghost' : 'btn-primary' ?>" name="action" value="start" data-retest>🔁 Retest<?=
            $retestFee > 0 ? ($retestPaid ? ' (paid)' : ' – pay ' . h(shop_rupees($retestFee))) : '' ?></button>
          <?php if ($exam['attempts'] > 0): ?><span class="small muted">&nbsp; <?= (int) $exam['attempts'] - $tries ?> attempt(s) left</span><?php endif; ?>
        </form>
        <?php endif; ?>
      </div>
      <?php $feedback = auto_feedback_for($attempt); ?>
      <?php if (is_array($feedback)): ?>
      <div class="card feedback-card" id="feedback">
        <h2>💬 Feedback on this exam</h2>
        <p class="feedback-body"><?= h($feedback['body']) ?></p>
        <p class="small muted">Written by the AI from your answers. Ask your teacher if something is not clear.</p>
      </div>
      <?php elseif ($feedback === false): ?>
      <div class="card feedback-card" id="feedback" data-feedback-wait="<?= h($attempt['id']) ?>">
        <h2>💬 Feedback on this exam</h2>
        <p class="feedback-body" data-feedback-text>✍️ The AI is reading your answers and writing you a short note. It appears here in a moment…</p>
      </div>
      <?php endif; ?>
      <h2 class="section-title" style="margin-top:36px">Your answers</h2>
      <?php render_review($attempt, $attempt['show_answers']); ?>
    </div></section>
<?php
    page_end();
    exit;
}

/* ---- One exam ---- */
$exam = exam_get($_GET['id'] ?? 0);
if (!$exam || !$exam['published'] || !exam_ready_questions($exam)) {
    http_response_code(404);
    page_start('Exam not found', 'exams'); ?>
    <section class="section"><div class="container narrow"><div class="card">
      <h1>This exam is not open</h1><p class="muted">It may have closed, or the link is not complete.</p>
      <p><a class="btn btn-primary" href="exams.html">See the open exams</a></p></div></div></section>
<?php
    page_end();
    exit;
}
$flash = site_flash();
$past = $student ? results_for($student['email'], $exam['id']) : [];
$open = $student ? ($student['open'][(string) $exam['id']] ?? null) : null;
$openAttempt = $open ? attempt_get($open) : null;
$canResume = $openAttempt && $openAttempt['status'] === 'open' && time() <= $openAttempt['deadline'] + EXAM_GRACE_SECONDS;
$left = $exam['attempts'] > 0 ? max(0, $exam['attempts'] - count($past)) : null;
$marks = exam_total_marks($exam);
$fee = exam_fee_paise($exam, contact_settings());
$ticket = $student && $fee > 0 ? exam_fee_ticket($exam, $student['email']) : null;
$paying = $student && $fee > 0 && !$ticket ? exam_fee_pending($exam, $student['email']) : null;
$fits = exam_fits_student($exam, $student);
page_start($exam['title'], 'exams', '', ($exam['description'] ?? '') !== '' ? $exam['description']
    : $exam['title'] . ': an online exam at Student Cart Online. Log in, take the test and see your result at once.'); ?>
    <section class="page-head"><div class="container">
      <h1><?= h($exam['title']) ?></h1>
      <p><?= h(exam_for_text($exam)) ?></p>
    </div></section>
    <section class="section"><div class="container narrow">
      <?php if ($flash): ?><p class="notice notice-info" role="status"><?= h($flash) ?></p><?php endif; ?>
      <div class="card">
        <?php if ($exam['description'] !== ''): ?><p><?= nl2br(h($exam['description'])) ?></p><?php endif; ?>
        <ul class="exam-facts">
          <li>⏱️ <strong><?= (int) $exam['duration'] ?> minutes</strong></li>
          <li>❓ <strong><?= exam_question_count($exam) ?> questions</strong><?= $marks ? ', ' . $marks . ' marks' : '' ?></li>
          <li>✅ Pass mark: <strong><?= (int) $exam['pass_percent'] ?>%</strong></li>
          <?php if ($exam['negative'] > 0): ?><li>➖ <?= fmt_num($exam['negative']) ?> mark(s) off for each wrong answer</li><?php endif; ?>
          <li>🔁 <?= $exam['attempts'] > 0 ? 'Attempts allowed: ' . (int) $exam['attempts'] : 'You can take it as often as you like' ?>.
            A retest has the same questions in a new order (the first question goes to the end).</li>
          <li>💳 <?= $fee > 0 ? 'Fee: <strong>' . h(shop_rupees($fee)) . '</strong> for each attempt' . (($ways = pay_ways_text(contact_settings())) !== '' ? '. ' . h($ways) : '') : 'Free' ?></li>
          <?php if ($exam['one_by_one']): ?><li>📝 One question at a time: answer it and press <strong>Save &amp; next</strong>, or <strong>Skip</strong>. <strong>◀ Previous</strong> goes back to change an answer.</li><?php endif; ?>
        </ul>
        <h2>Before you start</h2>
        <ul class="muted">
          <li>The timer starts when you click <strong>Start exam</strong> and keeps running if you leave the page.</li>
          <li>Your answers are saved as you go; the exam is sent by itself when the time is up.</li>
          <li>You see your score the moment you submit.</li>
          <li><strong>Full screen:</strong> the exam opens in full screen. Leaving it (Esc, another tab, window or app)
            is counted<?= $exam['lock_limit'] ? '; after ' . (int) $exam['lock_limit'] . ' time' . ($exam['lock_limit'] == 1 ? '' : 's') . ' your exam is sent by itself' : '' ?>.
            Close other tabs and apps before you start.</li>
          <li><strong>No going back:</strong> the Back button is turned off until you press <strong>Finish exam</strong> or the time is up.</li>
        </ul>
        <?php if (!$student): ?>
          <p class="notice notice-info">Log in or register (free) to take this exam.</p>
          <p class="btn-row"><a class="btn btn-primary" href="student.php?action=login&amp;next=<?= rawurlencode('exam.php?id=' . (int) $exam['id']) ?>">Log in</a>
            <a class="btn btn-ghost" href="register.html">Register free</a></p>
        <?php elseif (!$canResume && !exam_for_student($exam, $student)): ?>
          <p class="notice notice-info">This exam is for a group of students only. Please ask your teacher to add you to the group.</p>
        <?php elseif (!$canResume && !$fits): ?>
          <p class="notice notice-info">This exam is for <strong><?= h(exam_for_text(['board' => $exam['board'], 'class_level' => $exam['class_level'], 'subject' => '', 'chapter' => ''])) ?></strong> students.
            Your account is for <?= h(exam_for_text(['board' => $student['board'], 'class_level' => $student['class_level'], 'subject' => '', 'chapter' => ''])) ?: 'no board and class yet' ?>.</p>
          <p class="btn-row"><a class="btn btn-primary" href="exams.html">The exams of my class</a>
            <a class="btn btn-ghost" href="student.php#my-class">Wrong class? Change it</a></p>
        <?php elseif ($canResume || $left === null || $left > 0): ?>
          <?php if (!$canResume && $paying && $paying['status'] === 'submitted'): ?>
          <p class="notice notice-info">⏳ Your payment of <?= h(shop_rupees($paying['amount_paise'])) ?> (UTR <?= h($paying['utr']) ?>) is being checked.
            The exam opens as soon as it is approved: you get an email.</p>
          <p><a class="btn btn-ghost" href="order.php?id=<?= h($paying['id']) ?>">See my payment</a></p>
          <?php else: ?>
          <form method="post" action="exam.php">
            <?= site_csrf_field() ?><input type="hidden" name="exam" value="<?= (int) $exam['id'] ?>">
            <button class="btn btn-primary btn-lg" name="action" value="start"><?= $canResume ? 'Resume exam' : ($fee > 0 && !$ticket
                ? 'Pay ' . h(shop_rupees($fee)) . ' and start' . ($past ? ' the retest' : '') : ($past ? '🔁 Start the retest' : 'Start exam')) ?></button>
            <?php if ($ticket && !$canResume): ?><span class="tag tag-green">✓ Fee paid</span><?php endif; ?>
            <?php if ($left !== null && !$canResume): ?><span class="small muted">&nbsp; <?= $left ?> attempt(s) left</span><?php endif; ?>
          </form>
          <?php if (!$canResume && $fee > 0 && !$ticket): ?><p class="small muted"><?= h(pay_ways_text(contact_settings()) ?: 'You pay on the next page') ?>. The exam opens as soon as the payment is confirmed.</p><?php endif; ?>
          <?php endif; ?>
        <?php else: ?>
          <p class="notice notice-info">You have already taken this exam<?= $exam['attempts'] > 1 ? ' ' . (int) $exam['attempts'] . ' times' : '' ?>.</p>
        <?php endif; ?>
      </div>
      <?php if ($past): ?>
      <div class="admin-section">
        <h2>Your results for this exam</h2>
        <div class="admin-table" tabindex="0"><table>
          <thead><tr><th>Date</th><th>Score</th><th>Grade</th><th>Result</th><th><span class="visually-hidden">Open</span></th></tr></thead>
          <tbody><?php foreach ($past as $r): ?>
            <tr><td><?= h($r['Date']) ?></td><td><?= h($r['Score']) ?> / <?= h($r['Out of']) ?> (<?= h($r['Percent']) ?>%)</td>
              <td><strong class="admin-grade"><?= h(grade_for((float) $r['Percent'], contact_settings())) ?></strong></td>
              <td><span class="tag <?= $r['Result'] === 'Passed' ? 'tag-green' : 'tag-red' ?>"><?= h($r['Result']) ?></span></td>
              <td><a class="btn btn-ghost btn-sm" href="exam.php?result=<?= h($r['Attempt']) ?>">See answers</a></td></tr>
          <?php endforeach; ?></tbody>
        </table></div>
      </div>
      <?php endif; ?>
    </div></section>
<?php
page_end();
