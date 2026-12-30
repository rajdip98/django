<?php
/*
 * Used by admin.php: Exam timing (Online Exam → Exam timing). Only students' exams.
 *   - admin.php?view=timing: every finished exam: which student, which exam, when they started and finished
 *     (date and time), how long it took against the time limit, and the score; each exam's average, fastest
 *     and slowest time and the average time on a question; with one exam chosen, the time students spend on
 *     each of its questions. Students taking an exam right now are listed at the top, with their time so far.
 *     Filters: exam, student, dates; sort: newest, fastest, slowest.
 *   - admin.php?view=timing_one&id=ATTEMPT: one student's exam, question by question: the time spent on it,
 *     when it was answered, how often the answer changed, how often it was shown, right or wrong.
 *   - admin.php?download=timing (&kind=questions for one row per question): the same as a spreadsheet (CSV).
 * The times are recorded while students take the exam (timing-store.php). A teacher sees only their own
 * exams' students (Exam Vault); the page needs the Results permission. Not a page of its own.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/timing-store.php';

const ADMIN_TIMING_VIEWS = ['timing', 'timing_one'];
const ADMIN_TIMING_LIVE = 50;          // students taking an exam now, shown at most
const ADMIN_TIMING_SAMPLE = 500;       // finished exams read for the time of each question of one exam

function admin_timing_titles() {
    return [
        'timing' => ['⏱️ Exam timing', 'When each student finished each exam, how long it took them, and how long they spent on each question.'],
        'timing_one' => ['⏱️ Time per question', 'How long the student spent on each question, and when they answered it.'],
    ];
}

/* The filters of the page (and of its downloads). */
function admin_timing_filters() {
    $day = function ($v) {
        $v = is_string($v) ? trim($v) : '';
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v . ' 00:00:00') ? $v : '';
    };
    $sort = (string) ($_GET['sort'] ?? '');
    return [
        'exam' => max(0, (int) (is_scalar($_GET['exam'] ?? null) ? $_GET['exam'] : 0)),
        'q' => form_one_line(is_string($_GET['q'] ?? null) ? $_GET['q'] : '', 100),
        'from' => $day($_GET['from'] ?? ''), 'to' => $day($_GET['to'] ?? ''),
        'sort' => in_array($sort, ['fast', 'slow'], true) ? $sort : 'new',
    ];
}

/* The filters as link parameters (only those set). */
function admin_timing_params($f) {
    $p = [];
    foreach (['exam', 'q', 'from', 'to'] as $k) {
        if (!empty($f[$k])) {
            $p[$k] = $f[$k];
        }
    }
    if ($f['sort'] !== 'new') {
        $p['sort'] = $f['sort'];
    }
    return $p;
}

/* SQL for the finished exams the person signed in may see that match the filters: [where, params]. */
function admin_timing_where($f) {
    $where = ["status = 'done'", 'submitted IS NOT NULL'];
    $params = [];
    $ids = exam_visible_ids();                    // Exam Vault: a teacher sees only their own exams' students
    if ($ids !== null) {
        $where[] = $ids ? 'exam_id IN (' . implode(', ', array_map('intval', $ids)) . ')' : '1 = 0';
    }
    if ($f['exam']) {
        $where[] = 'exam_id = ?';
        $params[] = (int) $f['exam'];
    }
    if ($f['q'] !== '') {
        $like = '%' . strtr(function_exists('mb_strtolower') ? mb_strtolower($f['q']) : strtolower($f['q']), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
        $where[] = "(LOWER(name) LIKE ? ESCAPE '!' OR LOWER(email) LIKE ? ESCAPE '!' OR LOWER(exam_title) LIKE ? ESCAPE '!')";
        array_push($params, $like, $like, $like);
    }
    if ($f['from'] !== '') {
        $where[] = 'submitted >= ?';
        $params[] = strtotime($f['from'] . ' 00:00:00');
    }
    if ($f['to'] !== '') {
        $where[] = 'submitted < ?';
        $params[] = strtotime($f['to'] . ' 00:00:00') + 86400;
    }
    return [implode(' AND ', $where), $params];
}

const ADMIN_TIMING_COLUMNS = 'id, exam_id, exam_title, name, email, started, deadline, submitted, score, total_marks, percentage, passed, note, correct, wrong, unanswered, one_by_one';

function admin_timing_order($sort) {
    return ['new' => 'submitted DESC, id DESC', 'fast' => '(submitted - started) ASC, submitted DESC', 'slow' => '(submitted - started) DESC, submitted DESC'][$sort];
}

/* "4 min 05 s of 30 min" */
function admin_timing_limit_words($taken, $limit) {
    return timing_words($taken) . ($limit > 0 ? ' of ' . timing_words($limit) : '');
}

/* A thin bar: $part of $whole. */
function admin_timing_bar($part, $whole, $label = '') {
    $pct = $whole > 0 ? max(0, min(100, round($part / $whole * 100))) : 0;
    return '<span class="timing-bar" role="img" aria-label="' . h($label !== '' ? $label : $pct . '%') . '"><span style="width:' . $pct . '%"></span></span>';
}

/* --------------------------------------------------------------- downloads ---- */

/* admin.php?download=timing: the finished exams (or, with kind=questions, one row per question) as a spreadsheet. */
function admin_timing_download() {
    $f = admin_timing_filters();
    $perQuestion = ($_GET['kind'] ?? '') === 'questions';
    $attemptId = is_string($_GET['attempt'] ?? null) ? (string) $_GET['attempt'] : '';
    list($where, $params) = admin_timing_where($f);
    if ($attemptId !== '') {
        $where .= ' AND id = ?';
        $params[] = $attemptId;
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="exam-timing-' . ($perQuestion ? 'questions-' : '') . ($f['exam'] ? 'exam-' . $f['exam'] . '-' : '') . date('Y-m-d') . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    $put = function ($row) use ($out) {
        fputcsv($out, array_map(function ($v) { return form_csv_safe((string) $v); }, $row), ',', '"', '\\');
    };
    if (!$perQuestion) {
        $put(['Student', 'Email', 'Exam ID', 'Exam', 'Started', 'Finished', 'Time taken (seconds)', 'Time taken', 'Time limit (minutes)',
              'Questions', 'Average per question (seconds)', 'Score', 'Out of', 'Percent', 'Result', 'Note', 'Attempt']);
        $st = db_run('SELECT ' . ADMIN_TIMING_COLUMNS . " FROM site_attempts WHERE $where ORDER BY " . admin_timing_order($f['sort']), $params);
        while ($r = $st->fetch()) {
            $taken = max(0, (int) $r['submitted'] - (int) $r['started']);
            $count = (int) $r['correct'] + (int) $r['wrong'] + (int) $r['unanswered'];
            $put([$r['name'], $r['email'], (int) $r['exam_id'], $r['exam_title'], date('Y-m-d H:i:s', (int) $r['started']),
                  date('Y-m-d H:i:s', (int) $r['submitted']), $taken, timing_clock($taken), round(max(0, (int) $r['deadline'] - (int) $r['started']) / 60),
                  $count, $count ? round($taken / $count) : '', 0 + (float) $r['score'], (int) $r['total_marks'], 0 + (float) $r['percentage'],
                  $r['passed'] ? 'Passed' : 'Not passed', (string) $r['note'], $r['id']]);
        }
        exit;
    }
    $put(['Student', 'Email', 'Exam ID', 'Exam', 'Finished', 'Question number', 'Question', 'Marks', 'Time spent (seconds)', 'Time spent',
          'First answered (seconds after the start)', 'Last changed (seconds after the start)', 'Answers given', 'Times shown', 'Result', 'Attempt']);
    $st = db_run("SELECT * FROM site_attempts WHERE $where ORDER BY " . admin_timing_order($f['sort']), $params);
    while ($r = $st->fetch()) {
        $a = db_attempt_from_row($r);
        foreach (timing_questions($a) as $q) {
            $put([$a['name'], $a['email'], $a['exam_id'], $a['exam_title'], date('Y-m-d H:i:s', $a['submitted']), $q['n'],
                  text_cut(exam_shown_text($q['text']), 300), $q['marks'], $q['seconds'] === null ? '' : $q['seconds'],
                  $q['seconds'] === null ? 'not recorded' : timing_clock($q['seconds']), $q['answered_at'] ?? '', $q['changed_at'] ?? '',
                  $q['answers'], $a['one_by_one'] ? $q['visits'] : '',
                  ['right' => 'Right', 'wrong' => 'Wrong', 'none' => 'Not answered'][$q['result']] ?? '', $a['id']]);
        }
    }
    exit;
}

/* ----------------------------------------------------------------- the page ---- */

function admin_timing_render($view, $csrf, $settings) {
    try {
        $view === 'timing_one' ? admin_timing_render_one() : admin_timing_render_list();
    } catch (DbUnavailable | PDOException $e) {
        echo '<div class="card"><p class="notice notice-warn">The database cannot be used just now: ', h($e->getMessage()), '</p></div>';
    }
}

/* Students taking an exam right now (of the exams the person signed in may see). */
function admin_timing_live() {
    $where = "status = 'open' AND deadline >= ?";
    $params = [time() - EXAM_GRACE_SECONDS];
    $ids = exam_visible_ids();
    if ($ids !== null) {
        $where .= $ids ? ' AND exam_id IN (' . implode(', ', array_map('intval', $ids)) . ')' : ' AND 1 = 0';
    }
    return array_map('db_attempt_from_row', db_all("SELECT * FROM site_attempts WHERE $where ORDER BY started DESC LIMIT " . ADMIN_TIMING_LIVE, $params));
}

function admin_timing_render_list() {
    $f = admin_timing_filters();
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $exams = exams_visible();
    list($where, $params) = admin_timing_where($f);
    $stats = db_one("SELECT COUNT(*) AS n, AVG(submitted - started) AS avg_t, MIN(submitted - started) AS min_t, MAX(submitted - started) AS max_t,
                            COUNT(DISTINCT email) AS students FROM site_attempts WHERE $where", $params);
    $total = (int) $stats['n'];
    $pages = max(1, (int) ceil($total / ADMIN_PER_PAGE));
    $page = min($page, $pages);
    $rows = db_all('SELECT ' . ADMIN_TIMING_COLUMNS . ", questions, q_times FROM site_attempts WHERE $where ORDER BY " . admin_timing_order($f['sort']) .
                   ' LIMIT ' . ADMIN_PER_PAGE . ' OFFSET ' . (($page - 1) * ADMIN_PER_PAGE), $params);
    $live = admin_timing_live();
    $link = admin_timing_params($f);
    $download = function ($kind) use ($link) {
        return admin_url(['download' => 'timing'] + ($kind ? ['kind' => $kind] : []) + $link);
    };
    ?>
    <p class="small muted">Every exam a student finished: when they started and finished it, how long it took them, and the time on each question
      (press <strong>Time per question</strong>). Exams taken before this page was added show only the time of the whole exam.
      <a href="admin.php?view=results">Results</a> has the answers.</p>
    <form class="admin-filter" method="get" action="admin.php" role="search">
      <input type="hidden" name="view" value="timing">
      <label class="visually-hidden" for="t-exam">Exam</label>
      <select id="t-exam" name="exam"><option value="">All exams</option>
        <?php foreach ($exams as $e): ?><option value="<?= (int) $e['id'] ?>"<?= $f['exam'] === (int) $e['id'] ? ' selected' : '' ?>><?= h($e['title']) ?></option><?php endforeach; ?></select>
      <label class="visually-hidden" for="t-q">Student</label>
      <input type="search" id="t-q" name="q" value="<?= h($f['q']) ?>" placeholder="Student name or email…">
      <label class="small" for="t-from">From</label><input type="date" id="t-from" name="from" value="<?= h($f['from']) ?>">
      <label class="small" for="t-to">To</label><input type="date" id="t-to" name="to" value="<?= h($f['to']) ?>">
      <label class="visually-hidden" for="t-sort">Order</label>
      <select id="t-sort" name="sort">
        <?php foreach (['new' => 'Newest first', 'fast' => 'Fastest first', 'slow' => 'Slowest first'] as $k => $label): ?>
        <option value="<?= $k ?>"<?= $f['sort'] === $k ? ' selected' : '' ?>><?= $label ?></option><?php endforeach; ?></select>
      <button class="btn btn-primary btn-sm" type="submit">Show</button>
      <a class="btn btn-ghost btn-sm admin-download" href="<?= h($download('')) ?>">Download (CSV)</a>
      <a class="btn btn-ghost btn-sm admin-download" href="<?= h($download('questions')) ?>">Download each question (CSV)</a>
    </form>

    <div class="grid grid-4 admin-stats timing-stats" style="margin-bottom:20px">
      <div class="card stat"><span class="admin-num"><?= $total ?></span>Finished exams<?php if ($total): ?><br><span class="small muted"><?= (int) $stats['students'] ?> student<?= (int) $stats['students'] === 1 ? '' : 's' ?></span><?php endif; ?></div>
      <div class="card stat"><span class="admin-num"><?= $total ? h(timing_clock((float) $stats['avg_t'])) : '–' ?></span>Average time</div>
      <div class="card stat"><span class="admin-num"><?= $total ? h(timing_clock((int) $stats['min_t'])) : '–' ?></span>Fastest</div>
      <div class="card stat"><span class="admin-num"><?= $total ? h(timing_clock((int) $stats['max_t'])) : '–' ?></span>Slowest</div>
    </div>

    <div class="card admin-section" id="now">
      <h2 style="margin-top:0">🟢 Taking an exam now <span class="tag"><?= count($live) ?></span></h2>
      <?php if (!$live): ?>
        <p class="muted" style="margin:0">Nobody is taking an exam just now. <a href="<?= h(admin_url(['view' => 'timing'] + $link + ['#' => 'now'])) ?>">Look again</a></p>
      <?php else: $now = time(); ?>
      <p class="small muted">The time so far, at <?= h(date('H:i:s', $now)) ?>. <a href="<?= h(admin_url(['view' => 'timing'] + $link + ['#' => 'now'])) ?>">Look again</a></p>
      <div class="admin-table" tabindex="0"><table>
        <thead><tr><th>Student and exam</th><th>Time so far</th><th>Time left</th><th>Now</th><th>Answered</th><th>Started</th></tr></thead>
        <tbody><?php foreach ($live as $a):
          $count = count($a['questions']);
          $used = max(0, min($now, $a['deadline']) - $a['started']);
          $limit = max(1, $a['deadline'] - $a['started']);
          $state = (array) $a['lock_state'];
          $doing = !empty($a['lock']) && empty($state['in']) ? 'Reading the rules' : (!empty($state['away']) ? '⚠️ Out of the exam' :
                   (!empty($a['one_by_one']) ? ((int) $a['position'] < $count ? 'On question ' . ((int) $a['position'] + 1) . ' of ' . $count : 'At the end, not sent yet') : 'Answering'));
          ?>
          <tr><td><strong><?= h($a['name']) ?></strong><br><span class="small muted"><?= h($a['email']) ?></span><br><span class="small"><?= h($a['exam_title']) ?></span></td>
            <td class="nowrap"><strong><?= h(timing_clock($used)) ?></strong><?= admin_timing_bar($used, $limit, timing_words($used) . ' of ' . timing_words($limit)) ?></td>
            <td class="nowrap"><?= $now > $a['deadline'] ? 'Time is up' : h(timing_clock($a['deadline'] - $now)) ?></td>
            <td class="small"><?= h($doing) ?><?= !empty($a['lock']) && $a['leaves'] ? '<br><span class="muted">left ' . (int) $a['leaves'] . '×</span>' : '' ?></td>
            <td class="nowrap"><?= count((array) $a['answers']) ?> / <?= $count ?></td>
            <td class="nowrap"><?= h(date('d M Y', $a['started'])) ?><br><span class="small"><?= h(date('H:i:s', $a['started'])) ?></span></td></tr>
        <?php endforeach; ?></tbody>
      </table></div>
      <?php endif; ?>
    </div>

    <?php if ($f['exam'] && ($exam = exam_get_visible($f['exam']))): admin_timing_render_exam_questions($exam, $f); ?>
    <?php elseif (!$f['exam'] && $total): admin_timing_render_exams($where, $params); endif; ?>

    <div class="admin-section">
      <h2>Finished exams</h2>
      <?php if (!$rows): ?>
        <div class="card"><p class="muted" style="margin:0"><?= $f === ['exam' => 0, 'q' => '', 'from' => '', 'to' => '', 'sort' => $f['sort']]
            ? 'No exam has been finished yet. Each one appears here the moment a student finishes it.' : 'Nothing matches.' ?></p></div>
      <?php else: ?>
      <div class="admin-table" tabindex="0"><table>
        <thead><tr><th>Student and exam</th><th>Time taken</th><th>Finished</th><th>Started</th><th>Longest question</th><th>Score</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
        <tbody><?php foreach ($rows as $r):
          $taken = max(0, (int) $r['submitted'] - (int) $r['started']);
          $limit = max(0, (int) $r['deadline'] - (int) $r['started']);
          $count = (int) $r['correct'] + (int) $r['wrong'] + (int) $r['unanswered'];
          $a = ['questions' => json_decode((string) $r['questions'], true) ?: [], 'q_times' => json_decode((string) ($r['q_times'] ?? ''), true) ?: []];
          $longest = null;
          if (timing_of($a)['m'] !== '') {
              foreach (timing_questions(['answers' => [], 'status' => 'done-list', 'deadline' => (int) $r['deadline'], 'started' => (int) $r['started']] + $a) as $q) {
                  if ($longest === null || $q['seconds'] > $longest['seconds']) {
                      $longest = $q;
                  }
              }
          }
          ?>
          <tr><td><strong><?= h($r['name']) ?></strong><br><a class="small" href="mailto:<?= h($r['email']) ?>"><?= h($r['email']) ?></a>
              <br><span class="small"><?= h($r['exam_title']) ?></span><br><span class="small muted"><?= $count ?> question<?= $count === 1 ? '' : 's' ?><?= $r['one_by_one'] ? ' · one at a time' : '' ?></span></td>
            <td class="nowrap"><strong><?= h(timing_clock($taken)) ?></strong> <span class="small muted">of <?= h(timing_words($limit)) ?></span>
              <?= admin_timing_bar($taken, $limit, admin_timing_limit_words($taken, $limit)) ?>
              <span class="small muted"><?= $count ? h(timing_words($taken / $count)) . ' a question' : '' ?></span>
              <?php if ((string) $r['note'] !== ''): ?><br><span class="small muted"><?= h($r['note']) ?></span><?php endif; ?></td>
            <td class="nowrap"><?= h(date('d M Y', (int) $r['submitted'])) ?><br><span class="small"><strong><?= h(date('H:i:s', (int) $r['submitted'])) ?></strong></span></td>
            <td class="nowrap"><?= h(date('d M Y', (int) $r['started'])) ?><br><span class="small"><?= h(date('H:i:s', (int) $r['started'])) ?></span></td>
            <td class="small"><?= $longest && $longest['seconds'] ? 'Q' . (int) $longest['n'] . ' · ' . h(timing_words($longest['seconds'])) : '<span class="muted">not recorded</span>' ?></td>
            <td class="nowrap"><?= h((string) (0 + (float) $r['score'])) ?> / <?= (int) $r['total_marks'] ?><br>
              <span class="tag <?= $r['passed'] ? 'tag-green' : 'tag-red' ?>"><?= h((string) (0 + (float) $r['percentage'])) ?>%</span></td>
            <td class="admin-actions"><a class="btn btn-primary btn-sm" href="admin.php?view=timing_one&amp;id=<?= h($r['id']) ?>">Time per question</a>
              <a class="btn btn-ghost btn-sm" href="admin.php?view=result&amp;id=<?= h($r['id']) ?>">Answers</a></td></tr>
        <?php endforeach; ?></tbody>
      </table></div>
      <?= admin_pages($total, $page, ['view' => 'timing'] + $link) ?>
      <?php endif; ?>
    </div>
    <?php
}

/* Each exam: how many finished it, and the average, fastest and slowest time (all exams on the page). */
function admin_timing_render_exams($where, $params) {
    $rows = db_all("SELECT exam_id, MAX(exam_title) AS title, COUNT(*) AS n, AVG(submitted - started) AS avg_t, MIN(submitted - started) AS min_t,
                           MAX(submitted - started) AS max_t, MAX(deadline - started) AS lim,
                           AVG((submitted - started) * 1.0 / (CASE WHEN correct + wrong + unanswered > 0 THEN correct + wrong + unanswered ELSE NULL END)) AS per_q,
                           MAX(submitted) AS last_at
                    FROM site_attempts WHERE $where GROUP BY exam_id ORDER BY MAX(submitted) DESC LIMIT 100", $params);
    ?>
    <div class="admin-section">
      <h2>Each exam</h2>
      <div class="admin-table" tabindex="0"><table>
        <thead><tr><th>Exam</th><th>Finished</th><th>Time limit</th><th>Average time</th><th>Fastest</th><th>Slowest</th><th>Average a question</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
        <tbody><?php foreach ($rows as $r): ?>
          <tr><td><strong><?= h($r['title']) ?></strong></td>
            <td><?= (int) $r['n'] ?></td>
            <td class="nowrap"><?= h(timing_words((int) $r['lim'])) ?></td>
            <td class="nowrap"><strong><?= h(timing_clock((float) $r['avg_t'])) ?></strong><?= admin_timing_bar((float) $r['avg_t'], (int) $r['lim']) ?></td>
            <td class="nowrap"><?= h(timing_clock((int) $r['min_t'])) ?></td>
            <td class="nowrap"><?= h(timing_clock((int) $r['max_t'])) ?></td>
            <td class="nowrap"><?= $r['per_q'] !== null ? h(timing_words((float) $r['per_q'])) : '–' ?></td>
            <td class="admin-actions"><a class="btn btn-ghost btn-sm" href="admin.php?view=timing&amp;exam=<?= (int) $r['exam_id'] ?>">Each question</a></td></tr>
        <?php endforeach; ?></tbody>
      </table></div>
    </div>
    <?php
}

/* One exam chosen: the time students spend on each of its questions (the latest finished exams). */
function admin_timing_render_exam_questions($exam, $f) {
    list($where, $params) = admin_timing_where($f);
    $attempts = db_all("SELECT questions, answers, q_times, started, deadline, submitted, status FROM site_attempts WHERE $where ORDER BY submitted DESC LIMIT " . ADMIN_TIMING_SAMPLE, $params);
    $byId = [];
    $order = [];
    foreach (array_values((array) $exam['questions']) as $q) {
        $order[(string) $q['id']] = count($order);
        $byId[(string) $q['id']] = ['text' => $q['text'], 'times' => [], 'right' => 0, 'answered' => 0, 'seen' => 0];
    }
    $timed = 0;
    foreach ($attempts as $r) {
        $a = ['questions' => json_decode((string) $r['questions'], true) ?: [], 'answers' => json_decode((string) $r['answers'], true) ?: [],
              'q_times' => json_decode((string) ($r['q_times'] ?? ''), true) ?: [], 'status' => 'done',
              'started' => (int) $r['started'], 'deadline' => (int) $r['deadline']];
        $hasTimes = timing_of($a)['m'] !== '';
        $timed += $hasTimes ? 1 : 0;
        foreach (timing_questions($a) as $q) {
            if (!isset($byId[$q['id']])) {
                $byId[$q['id']] = ['text' => $q['text'], 'times' => [], 'right' => 0, 'answered' => 0, 'seen' => 0];
                $order[$q['id']] = 100000 + count($order);         // a question taken out of the exam since
            }
            $s = &$byId[$q['id']];
            $s['seen']++;
            if ($q['result'] !== 'none') {
                $s['answered']++;
            }
            if ($q['result'] === 'right') {
                $s['right']++;
            }
            if ($hasTimes) {
                $s['times'][] = (int) $q['seconds'];
            }
            unset($s);
        }
    }
    uksort($byId, function ($x, $y) use ($order) { return $order[$x] <=> $order[$y]; });
    $max = 1;
    foreach ($byId as $s) {
        if ($s['times']) {
            $max = max($max, array_sum($s['times']) / count($s['times']));
        }
    }
    ?>
    <div class="admin-section">
      <h2>Each question of “<?= h($exam['title']) ?>”</h2>
      <?php if (!$attempts): ?>
        <div class="card"><p class="muted" style="margin:0">Nobody has finished this exam yet<?= $f['q'] !== '' || $f['from'] !== '' || $f['to'] !== '' ? ' (with these filters)' : '' ?>.</p></div>
      <?php elseif (!$timed): ?>
        <div class="card"><p class="muted" style="margin:0">These students took the exam before the time of each question was recorded. The next students’ times show here.</p></div>
      <?php else: ?>
      <p class="small muted">From the <?= $timed ?> latest student<?= $timed === 1 ? '' : 's' ?> whose times were recorded<?= count($attempts) >= ADMIN_TIMING_SAMPLE ? ' (the latest ' . ADMIN_TIMING_SAMPLE . ' finished exams)' : '' ?>.
        A question that takes much longer than the others may be hard, or unclear.</p>
      <div class="admin-table" tabindex="0"><table>
        <thead><tr><th>#</th><th>Question</th><th>Average time</th><th>Fastest</th><th>Slowest</th><th>Right</th></tr></thead>
        <tbody><?php $n = 0; foreach ($byId as $id => $s): $n++;
          $avg = $s['times'] ? array_sum($s['times']) / count($s['times']) : null; ?>
          <tr><td><?= $n ?></td>
            <td><?= h(text_cut(exam_shown_text($s['text']), 140)) ?></td>
            <td class="nowrap"><?= $avg === null ? '–' : '<strong>' . h(timing_words($avg)) . '</strong>' . admin_timing_bar($avg, $max) ?></td>
            <td class="nowrap"><?= $s['times'] ? h(timing_words(min($s['times']))) : '–' ?></td>
            <td class="nowrap"><?= $s['times'] ? h(timing_words(max($s['times']))) : '–' ?></td>
            <td class="nowrap"><?= $s['seen'] ? round($s['right'] / $s['seen'] * 100) . '%' : '–' ?> <span class="small muted">(<?= $s['right'] ?>/<?= $s['seen'] ?>)</span></td></tr>
        <?php endforeach; ?></tbody>
      </table></div>
      <?php endif; ?>
    </div>
    <?php
}

/* One student's exam, question by question. */
function admin_timing_render_one() {
    $attempt = attempt_get(is_string($_GET['id'] ?? null) ? $_GET['id'] : '');
    if ($attempt && !exam_visible((int) $attempt['exam_id'])) {
        $attempt = null;                          // Exam Vault: someone else's exam
    }
    if (!$attempt) {
        echo '<div class="card"><p>This exam is not available. <a href="admin.php?view=timing">Exam timing</a></p></div>';
        return;
    }
    $done = $attempt['status'] === 'done';
    $now = time();
    $end = $done ? $attempt['submitted'] : min($now, $attempt['deadline']);
    $taken = max(0, $end - $attempt['started']);
    $limit = max(0, $attempt['deadline'] - $attempt['started']);
    $rows = timing_questions($attempt);
    $recorded = timing_of($attempt)['m'] !== '';
    $sum = 0;
    $max = 1;
    foreach ($rows as $q) {
        $sum += (int) $q['seconds'];
        $max = max($max, (int) $q['seconds']);
    }
    $one = !empty($attempt['one_by_one']);
    ?>
    <p><a href="admin.php?view=timing&amp;exam=<?= (int) $attempt['exam_id'] ?>">← Exam timing of this exam</a></p>
    <div class="card">
      <h2 style="margin-top:0"><?= h($attempt['name']) ?> – <?= h($attempt['exam_title']) ?></h2>
      <p><a href="mailto:<?= h($attempt['email']) ?>"><?= h($attempt['email']) ?></a><?= (int) $attempt['try_number'] > 1 ? ' · retest ' . ((int) $attempt['try_number'] - 1) : '' ?></p>
      <div class="grid grid-4 admin-stats timing-stats">
        <div class="card stat"><span class="admin-num timing-when"><?= h(date('H:i:s', $attempt['started'])) ?></span>Started<br><span class="small muted"><?= h(date('d M Y', $attempt['started'])) ?></span></div>
        <div class="card stat"><span class="admin-num timing-when"><?= $done ? h(date('H:i:s', $attempt['submitted'])) : '…' ?></span><?= $done ? 'Finished' : 'Still taking it' ?><br><span class="small muted"><?= $done ? h(date('d M Y', $attempt['submitted'])) : 'the time so far below' ?></span></div>
        <div class="card stat"><span class="admin-num"><?= h(timing_clock($taken)) ?></span>Time taken<br><span class="small muted">of <?= h(timing_words($limit)) ?></span></div>
        <div class="card stat"><span class="admin-num"><?= $done ? h((string) (0 + (float) $attempt['score'])) . '/' . (int) $attempt['total'] : count((array) $attempt['answers']) . '/' . count($rows) ?></span><?= $done ? 'Score (' . h((string) (0 + (float) $attempt['percent'])) . '%)' : 'Answered' ?></div>
      </div>
      <p class="small" style="margin-bottom:0"><?= admin_timing_bar($taken, $limit, admin_timing_limit_words($taken, $limit)) ?>
        <?= h(admin_timing_limit_words($taken, $limit)) ?><?= $done && $attempt['note'] !== '' ? ' · ' . h($attempt['note']) : '' ?></p>
    </div>
    <div class="card admin-section">
      <h3 style="margin-top:0">Each question</h3>
      <p class="small muted"><?= h(timing_method_words($attempt)) ?></p>
      <?php if ($recorded): ?>
      <div class="admin-table" tabindex="0"><table>
        <thead><tr><th>#</th><th>Question</th><th>Time spent</th><th>Answered</th><?= $one ? '<th>Shown</th>' : '' ?><th>Result</th></tr></thead>
        <tbody><?php foreach ($rows as $q): ?>
          <tr><td><?= (int) $q['n'] ?></td>
            <td><?= h(text_cut(exam_shown_text($q['text']), 160)) ?><br><span class="small muted"><?= (int) $q['marks'] ?> mark<?= $q['marks'] == 1 ? '' : 's' ?></span></td>
            <td class="nowrap"><strong><?= h(timing_words((int) $q['seconds'])) ?></strong><?= admin_timing_bar((int) $q['seconds'], $max) ?></td>
            <td class="small"><?php if ($q['answered_at'] === null): ?><span class="muted">never</span><?php else: ?>
              at <?= h(date('H:i:s', $attempt['started'] + $q['answered_at'])) ?> <span class="muted">(<?= h(timing_clock($q['answered_at'])) ?> in)</span>
              <?php if ($q['answers'] > 1): ?><br>changed <?= (int) $q['answers'] - 1 ?>× · last at <?= h(date('H:i:s', $attempt['started'] + (int) $q['changed_at'])) ?><?php endif; ?>
              <?php if ($q['result'] === 'none' && $q['answers'] > 0): ?><br><span class="muted">cleared at <?= h(date('H:i:s', $attempt['started'] + (int) $q['changed_at'])) ?></span><?php endif; ?>
            <?php endif; ?></td>
            <?= $one ? '<td class="nowrap">' . (int) $q['visits'] . '×</td>' : '' ?>
            <td><?= ['right' => '<span class="tag tag-green">✓ Right</span>', 'wrong' => '<span class="tag tag-red">✗ Wrong</span>',
                     'none' => '<span class="tag">Not answered</span>'][$q['result']] ?? '<span class="muted small">—</span>' ?></td></tr>
        <?php endforeach; ?></tbody>
        <tfoot><tr><td></td><td><strong>All questions</strong><br><span class="small muted">Time not on a question (the rules, out of full screen, the end page): <?= h(timing_words(max(0, $taken - $sum))) ?></span></td>
          <td class="nowrap"><strong><?= h(timing_words($sum)) ?></strong></td><td colspan="<?= $one ? 3 : 2 ?>"></td></tr></tfoot>
      </table></div>
      <p style="margin-bottom:0"><a class="btn btn-ghost btn-sm admin-download" href="<?= h(admin_url(['download' => 'timing', 'kind' => 'questions', 'attempt' => $attempt['id']])) ?>">Download (CSV)</a>
        <a class="btn btn-ghost btn-sm" href="admin.php?view=result&amp;id=<?= h($attempt['id']) ?>">See the answers</a></p>
      <?php endif; ?>
    </div>
    <?php
}
