<?php
/*
 * A student's marksheet (statement of marks): every exam taken, the marks, percentage, grade and result,
 * with the totals. Printable (A4). marksheet.php?student=EMAIL (or the signed-in student's own).
 * Who may open it: the student, a parent whose email is in the child's account, and the admin
 * or a teacher who may see results.
 */

require __DIR__ . '/site-layout.php';

site_security_headers();
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

$want = strtolower(trim((string) ($_GET['student'] ?? '')));
$settings = contact_settings();

/* Who is looking: [kind, email] of the first sign-in that may see $want. */
function marksheet_viewer($want) {
    $s = portal_session_peek('sco_student');
    if (!empty($s['student']) && time() - (int) ($s['seen'] ?? 0) <= STUDENT_IDLE_SECONDS && ($want === '' || $want === $s['student'])) {
        return ['student', $s['student']];
    }
    $p = portal_session_peek('sco_parent');
    if (!empty($p['parent']) && time() - (int) ($p['seen'] ?? 0) <= 4 * 3600 && $want !== '') {
        $parent = parent_get($p['parent']);
        $child = student_get($want);
        if ($parent && $parent['active'] && $child && strtolower(trim($child['guardian_email'])) === $parent['email']) {
            return ['parent', $parent['email']];
        }
    }
    $a = portal_session_peek('sco_admin');
    if (!empty($a['admin']) && time() - (int) ($a['seen'] ?? 0) <= 7200 && $want !== '') {
        if (empty($a['staff'])) {
            return ['admin', ''];
        }
        $staff = staff_get($a['staff']);
        if ($staff && $staff['active'] && ($staff['role'] === 'admin' || array_intersect(['results', 'directory', 'students'], $staff['permissions']))) {
            return ['staff', $staff['email']];
        }
    }
    return null;
}

try {
    $viewer = marksheet_viewer($want);
    $student = $viewer ? student_get($viewer[0] === 'student' ? $viewer[1] : $want) : null;
} catch (DbUnavailable | PDOException $e) {
    $viewer = $student = null;
}

if (!$viewer || !$student) {
    page_start('Marksheet', 'account');
    ?>
    <section class="page-head"><div class="container"><h1>Marksheet</h1><p>Please sign in to see a marksheet.</p></div></section>
    <section class="section"><div class="container narrow"><div class="card">
      <p>Students: <a href="login.html?next=student.php">log in</a> and open <strong>My marksheet</strong> in My account.</p>
      <p>Parents: <a href="parent.php">sign in to the parent portal</a> and open your child’s <strong>Marksheet</strong>.</p>
    </div></div></section>
<?php
    page_end();
    exit;
}

$ms = marksheet_for($student, $settings);
$name = trim($student['first_name'] . ' ' . $student['last_name']);
$site = form_one_line($settings['site_name'] ?? 'Student Cart Online', 80);
list($host) = form_site_host();
$back = ['student' => 'student.php', 'parent' => 'parent.php', 'admin' => 'admin.php?view=students', 'staff' => 'admin.php?view=students'][$viewer[0]];

page_start('Marksheet – ' . $name, 'account', 'marksheet-page'); ?>
    <section class="section marksheet-section"><div class="container">
      <div class="btn-row no-print" style="margin-bottom:16px">
        <a class="btn btn-ghost btn-sm" href="<?= h($back) ?>">← Back</a>
        <button type="button" class="btn btn-primary btn-sm" data-print>🖨️ Print / Save as PDF</button>
      </div>
      <article class="marksheet">
        <header class="marksheet-head">
          <div class="marksheet-logo"><?= site_logo_html($settings) ?></div>
          <div class="marksheet-title"><h1>Statement of Marks</h1><p><?= h($site) ?> · <?= h($host) ?></p></div>
        </header>
        <dl class="marksheet-who">
          <div><dt>Student</dt><dd><?= h($name) ?></dd></div>
          <div><dt>ID number</dt><dd><?= h(student_id_code($student['email'])) ?></dd></div>
          <div><dt>Class</dt><dd><?= h(trim($student['class_level'] . ($student['section'] !== '' ? ' – ' . $student['section'] : '')) ?: '–') ?></dd></div>
          <div><dt>Email</dt><dd><?= h($student['email']) ?></dd></div>
          <?php if (($student['institution'] ?? '') !== ''): ?><div><dt>School / college</dt><dd><?= h($student['institution']) ?></dd></div><?php endif; ?>
          <div><dt>Date of issue</dt><dd><?= h(date('j F Y')) ?></dd></div>
        </dl>
        <?php if (!$ms['rows']): ?>
          <p class="muted">No exams taken yet.</p>
        <?php else: ?>
        <table class="marksheet-table">
          <thead><tr><th>No.</th><th>Date</th><th>Exam</th><th>Subject</th><th>Marks obtained</th><th>Full marks</th><th>%</th><th>Grade</th><th>Result</th></tr></thead>
          <tbody><?php foreach ($ms['rows'] as $i => $r): ?>
            <tr><td><?= $i + 1 ?></td><td class="nowrap"><?= h($r['date']) ?></td><td><?= h($r['exam']) ?></td><td><?= h($r['subject']) ?></td>
              <td><?= h(fmt_num($r['score'])) ?></td><td><?= h(fmt_num($r['total'])) ?></td><td><?= h(fmt_num($r['percent'])) ?></td>
              <td><strong><?= h($r['grade']) ?></strong></td><td class="<?= $r['result'] === 'Passed' ? 'ms-pass' : 'ms-fail' ?>"><?= h($r['result']) ?></td></tr>
          <?php endforeach; ?></tbody>
          <tfoot><tr><th colspan="4">Total</th><th><?= h(fmt_num($ms['score'])) ?></th><th><?= h(fmt_num($ms['total'])) ?></th><th><?= h(fmt_num($ms['percent'])) ?></th>
            <th><?= h($ms['grade']) ?></th><th><?= (int) $ms['passed'] ?> / <?= count($ms['rows']) ?> passed</th></tr></tfoot>
        </table>
        <div class="marksheet-summary">
          <div><span>Overall</span><strong><?= h(fmt_num($ms['percent'])) ?>%</strong></div>
          <div><span>Grade</span><strong><?= h($ms['grade']) ?></strong></div>
          <div><span>Exams passed</span><strong><?= (int) $ms['passed'] ?> of <?= count($ms['rows']) ?></strong></div>
        </div>
        <?php endif; ?>
        <p class="small muted marksheet-scale">Grades: <?= h(implode(', ', array_map(function ($g) { return $g[0] . ' ' . fmt_num($g[1]) . '%+'; }, grade_scale($settings)))) ?>.
          Marks are the online exams taken on <?= h($host) ?>; a later attempt at an exam is listed on its own line.</p>
        <footer class="marksheet-foot">
          <div class="marksheet-sign"><span></span>Class teacher</div>
          <div class="marksheet-sign"><span></span>Principal / Director</div>
        </footer>
      </article>
    </div></section>
<?php
page_end();
