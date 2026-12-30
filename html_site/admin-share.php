<?php
/*
 * Used by admin.php: sharing exams between teachers (part of the Exam Vault).
 *   - admin.php?view=shared: other people's exams a teacher may ask for (titles only), the exams shared with them,
 *     the requests waiting for their answer, and (for the admins) every exam opened to someone else.
 *   - admin.php?view=shared&id=N: an exam shared with the teacher, to read only (questions, answers, explanations).
 *   - On an exam's page: "Sharing" – the requests, who may open it, its share code and (admins) the lock.
 * The rules are in share-store.php. Not a page of its own.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/share-store.php';

const ADMIN_SHARE_VIEWS = ['shared'];
const ADMIN_SHARE_ACTIONS = ['share_ask', 'share_code', 'share_decide', 'share_give', 'share_set_code'];   // owners and teachers (section Exams)
const ADMIN_SHARE_ADMIN_ACTIONS = ['share_lock', 'share_lock_all'];                                       // the main admin and System admins

function admin_share_titles() {
    return ['shared' => ['🤝 Shared exams', 'Another teacher’s exam, or the admin’s, opens only when its owner or the admin says yes, or with its share code. You may read a shared exam, not change it.']];
}

/* The exam named by the form (share_exam: not "exam", which the Exam Vault keeps to one's own exams). */
function admin_share_exam_posted() {
    $id = $_POST['share_exam'] ?? '';
    return is_scalar($id) && (int) $id > 0 ? exam_get((int) $id) : null;
}

function admin_share_post($action, &$settings) {
    if (!in_array($action, array_merge(ADMIN_SHARE_ACTIONS, ADMIN_SHARE_ADMIN_ACTIONS), true)) {
        return;
    }
    $staff = $GLOBALS['admin_staff'] ?? null;
    $who = sec_who($staff);
    $exam = admin_share_exam_posted();
    $back = function ($exam, $hash = 'sharing') {
        admin_redirect($exam && exam_visible($exam) ? ['view' => 'exam', 'id' => (int) $exam['id'], '#' => $hash] : ['view' => 'shared']);
    };
    switch ($action) {
        case 'share_ask':          // a teacher asks the owner (or an admin) to open an exam
            if (!$staff) {
                admin_flash('You open every exam already.');
                admin_redirect(['view' => 'shared']);
            }
            $problem = share_ask($settings, $exam, $staff, (string) ($_POST['note'] ?? ''));
            admin_flash($problem !== '' ? $problem : 'Asked. The owner of “' . $exam['title'] . '” was told; you get an email when they answer.');
            admin_redirect(['view' => 'shared', '#' => 'catalog']);
        case 'share_code':         // a teacher types an exam's share code
            if (!$staff) {
                admin_flash('You open every exam already.');
                admin_redirect(['view' => 'shared']);
            }
            $problem = share_try_code($exam, $staff, (string) ($_POST['code'] ?? ''));
            if ($problem !== '') {
                admin_flash($problem);
                admin_redirect(['view' => 'shared', '#' => 'catalog']);
            }
            admin_flash('The share code was right: you may read “' . $exam['title'] . '” now.');
            admin_redirect(['view' => 'shared', 'id' => (int) $exam['id']]);
        case 'share_decide':       // the owner or an admin: yes, no, or take it away
            $decision = in_array($_POST['decision'] ?? '', ['open', 'refused', 'remove'], true) ? $_POST['decision'] : '';
            $email = strtolower(trim((string) (is_scalar($_POST['email'] ?? '') ? $_POST['email'] : '')));
            $problem = $decision === '' ? 'Please choose what to do.' : share_decide($settings, $exam, $email, $decision);
            admin_flash($problem !== '' ? $problem : ['open' => 'Done: they may read the exam now (not change it). They were emailed.',
                                                     'refused' => 'Refused. They were emailed.', 'remove' => 'Taken away: they can no longer open the exam.'][$decision]);
            if (($_POST['back'] ?? '') === 'shared') {
                admin_redirect(['view' => 'shared', '#' => 'waiting']);
            }
            $back($exam);
        case 'share_give':         // the owner or an admin opens the exam to a teacher without being asked
            $email = (string) (is_scalar($_POST['email'] ?? '') ? $_POST['email'] : '');
            $problem = share_give($exam, $email);
            admin_flash($problem !== '' ? $problem : 'Done: that teacher may read the exam now (not change it).');
            $back($exam);
        case 'share_set_code':     // the owner or an admin sets (or takes away) the share code
            if (!$exam || !exam_visible($exam)) {
                admin_flash('Only the owner of the exam and the admins can set its share code.');
                admin_redirect(['view' => 'exams']);
            }
            $remove = !empty($_POST['remove']);
            $problem = share_set_code($exam['id'], $remove ? '' : (string) ($_POST['code'] ?? ''));
            if ($problem === '') {
                sec_log($who, 'share_code', true, ($remove ? 'Took away the share code of exam #' : 'Set a share code for exam #') . (int) $exam['id']);
            }
            admin_flash($problem !== '' ? $problem : ($remove ? 'The share code was taken away. Teachers who opened the exam with it still may, until you take that away below.'
                                                              : 'Saved. A teacher who types this code can read the exam. Give it only to the teachers you choose.'));
            $back($exam);
        case 'share_lock':         // an admin locks or unlocks one exam
            if (!$exam || exam_viewer() !== null) {
                admin_flash('Only the admins can lock an exam.');
                admin_redirect(['view' => 'exams']);
            }
            $lock = !empty($_POST['lock']);
            share_set_locked($exam['id'], $lock);
            sec_log($who, 'share_lock', true, ($lock ? 'Locked exam #' : 'Unlocked exam #') . (int) $exam['id']);
            admin_flash($lock ? 'Locked: nobody but its owner and the admins can open it. Requests and share codes do not work while it is locked.'
                              : 'Unlocked: teachers may ask for it again, and those who could open it before can again.');
            $back($exam);
        case 'share_lock_all':     // an admin locks or unlocks every exam of the main admin
            if (exam_viewer() !== null) {
                admin_flash('Only the admins can lock exams.');
                admin_redirect(['view' => 'shared']);
            }
            $lock = !empty($_POST['lock']);
            $n = 0;
            foreach (db_all("SELECT id FROM site_exams WHERE owner = ''") as $r) {
                share_set_locked((int) $r['id'], $lock);
                $n++;
            }
            sec_log($who, 'share_lock', true, ($lock ? 'Locked' : 'Unlocked') . " all $n exams of the main admin");
            admin_flash($n ? ($lock ? "All $n of the admin’s exams are locked: no teacher can ask for them or open them." : "All $n of the admin’s exams are unlocked: teachers may ask for them.")
                           : 'The main admin has no exams yet.');
            admin_redirect(['view' => 'shared', '#' => 'admin-exams']);
    }
}

/* The "Sharing" box on an exam's page, for its owner and the admins. */
function admin_share_box($exam, $csrf) {
    if (empty($exam['id']) || !exam_visible($exam)) {
        return;
    }
    try {
        $s = share_settings($exam['id']);
        $list = share_list($exam['id']);
        $teachers = staff_all();
    } catch (DbUnavailable | PDOException $e) {
        return;
    }
    $isAdmin = exam_viewer() === null;
    $hidden = '<input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="share_exam" value="' . (int) $exam['id'] . '">';
    $taken = array_flip(array_map('strtolower', array_column($list, 'email')));
    $owner = strtolower((string) $exam['owner']);
    $pending = array_values(array_filter($list, function ($r) { return $r['status'] === 'pending'; }));
    ?>
        <details class="card share-box" id="sharing"<?= $pending ? ' open' : '' ?>>
          <summary><strong>🤝 Sharing</strong>
            <?= $s['locked'] ? '<span class="tag tag-red">🔒 Locked by the admin</span>' : '' ?>
            <?= $pending ? '<span class="tag tag-orange">' . count($pending) . ' waiting for your answer</span>' : '' ?>
            <span class="small muted">· <?= count(array_filter($list, function ($r) { return $r['status'] === 'open'; })) ?> other teacher(s) may read it</span></summary>
          <p class="small muted">Other teachers see only this exam’s title. They may read it (not change it, and not see its results) when you say yes,
            or when they type its share code.<?= $s['locked'] ? ' <strong>While it is locked, nobody but its owner and the admins can open it.</strong>' : '' ?></p>
          <div class="grid grid-2">
            <div>
              <h3>Who asked, and who may read it</h3>
              <?php if (!$list): ?><p class="muted small">Nobody yet.</p><?php else: ?>
              <ul class="admin-list share-list">
                <?php foreach ($list as $r): ?>
                <li><strong><?= h($r['name']) ?></strong> <span class="tag <?= $r['status'] === 'open' ? 'tag-green' : ($r['status'] === 'pending' ? 'tag-orange' : '') ?>"><?= h(SHARE_STATUSES[$r['status']] ?? $r['status']) ?></span>
                  <span class="small muted"><?= h(['code' => 'with the share code', 'given' => 'opened for them', 'asked' => 'asked ' . substr((string) $r['asked_at'], 0, 16)][$r['how']] ?? '') ?></span>
                  <?php if ((string) $r['note'] !== ''): ?><br><span class="small">“<?= h($r['note']) ?>”</span><?php endif; ?>
                  <form method="post" action="admin.php" class="share-actions"><?= $hidden ?><input type="hidden" name="email" value="<?= h($r['email']) ?>">
                    <?php if ($r['status'] !== 'open' && !$s['locked']): ?><button class="btn btn-primary btn-sm" name="decision" value="open">Yes, let them read it</button><?php endif; ?>
                    <?php if ($r['status'] === 'pending'): ?><button class="btn btn-ghost btn-sm" name="decision" value="refused">No</button><?php endif; ?>
                    <?php if ($r['status'] !== 'pending'): ?><button class="btn btn-ghost btn-sm admin-danger" name="decision" value="remove"><?= $r['status'] === 'open' ? 'Take it away' : 'Remove' ?></button><?php endif; ?>
                    <input type="hidden" name="action" value="share_decide"></form></li>
                <?php endforeach; ?>
              </ul>
              <?php endif; ?>
              <?php if (!$s['locked']): $choices = array_filter($teachers, function ($t) use ($taken, $owner) { $e = strtolower($t['email']); return $t['active'] && $e !== $owner && !isset($taken[$e]); }); ?>
              <?php if ($choices): ?>
              <form method="post" action="admin.php" class="share-give"><?= $hidden ?>
                <label for="share-give">Let a teacher read it</label>
                <span class="vault-owner-row"><select id="share-give" name="email"><option value="">Choose a teacher…</option>
                  <?php foreach ($choices as $t): ?><option value="<?= h(strtolower($t['email'])) ?>"><?= h($t['name']) ?><?= $t['subject'] !== '' ? ' – ' . h($t['subject']) : '' ?></option><?php endforeach; ?>
                </select> <button class="btn btn-ghost btn-sm" name="action" value="share_give">Let them read it</button></span></form>
              <?php endif; endif; ?>
            </div>
            <div>
              <h3>Share code</h3>
              <p class="small muted"><?= $s['code'] ? '<span class="tag tag-green">A share code is set</span> A teacher who types it can read this exam at once.'
                                                    : 'No share code. You may set one and give it to the teachers you choose: they type it to read this exam without asking.' ?></p>
              <form method="post" action="admin.php" autocomplete="off"><?= $hidden ?>
                <div class="field"><label for="share-code"><?= $s['code'] ? 'New share code' : 'Share code' ?> (at least <?= SHARE_CODE_MIN ?> characters)</label>
                  <input type="text" id="share-code" name="code" minlength="<?= SHARE_CODE_MIN ?>" maxlength="100" autocomplete="off" required></div>
                <button class="btn btn-ghost btn-sm" name="action" value="share_set_code">Save the share code</button>
              </form>
              <?php if ($s['code']): ?>
              <form method="post" action="admin.php" style="margin-top:8px"><?= $hidden ?><input type="hidden" name="remove" value="1">
                <button class="link-btn" name="action" value="share_set_code">Take the share code away</button></form>
              <?php endif; ?>
              <?php if ($isAdmin): ?>
              <h3 style="margin-top:16px">Lock</h3>
              <form method="post" action="admin.php"><?= $hidden ?><input type="hidden" name="lock" value="<?= $s['locked'] ? '' : '1' ?>">
                <p class="small muted"><?= $s['locked'] ? 'Locked: no teacher can ask for it or open it, not even with the share code.' : 'Lock it so that no teacher (other than its owner) can ask for it or open it, not even with the share code.' ?></p>
                <button class="btn <?= $s['locked'] ? 'btn-ghost' : 'btn-primary' ?> btn-sm" name="action" value="share_lock"><?= $s['locked'] ? '🔓 Unlock' : '🔒 Lock this exam' ?></button></form>
              <?php endif; ?>
            </div>
          </div>
        </details>
<?php
}

/* The answer of a question in words (the admin's helper, or the plain answer). */
function admin_share_answer($q) {
    return function_exists('admin_exam_answer_words') ? admin_exam_answer_words($q) : (string) $q['answer'];
}

/* An exam shared with the teacher, to read only. */
function admin_share_read($exam) {
    $names = [];
    foreach (staff_all() as $t) {
        $names[strtolower($t['email'])] = $t['name'];
    }
    $owner = strtolower((string) $exam['owner']);
    $marks = exam_total_marks($exam);
    ?>
        <p><a href="admin.php?view=shared">← Shared exams</a></p>
        <div class="card share-read">
          <h2 style="margin-bottom:4px"><?= h($exam['title']) ?></h2>
          <p class="small muted"><?= h(implode(' · ', array_filter([exam_for_text($exam), count($exam['questions']) . ' questions', $marks ? $marks . ' marks' : '',
              (int) $exam['duration'] . ' minutes', 'by ' . ($owner === '' ? 'the admin' : ($names[$owner] ?? 'a former teacher'))]))) ?></p>
          <p class="notice small">🤝 Shared with you to read only. You cannot change this exam or see its results.</p>
          <?php if (!$exam['questions']): ?><p class="muted">No questions yet.</p><?php endif; ?>
          <ol class="share-questions">
          <?php foreach ($exam['questions'] as $q): $why = exam_question_explanation($q); ?>
            <li><div class="share-q"><span class="small muted share-marks">[<?= (int) $q['marks'] ?> mark<?= $q['marks'] > 1 ? 's' : '' ?>]</span><?= nl2br(h(exam_shown_text($q['text']))) ?></div>
              <?php if ($q['type'] === 'mcq'): ?><ol type="A"><?php foreach ($q['options'] as $o): ?><li><?= h(exam_shown_text($o, true)) ?></li><?php endforeach; ?></ol>
              <?php elseif ($q['type'] === 'true_false'): ?><p class="small muted">True / False</p><?php endif; ?>
              <p class="share-ans"><?= $q['answer'] === null ? '<span class="muted">Answer: waiting for the answer key</span>' : '✅ Answer: ' . h(admin_share_answer($q)) ?></p>
              <?php if ($why !== ''): ?><p class="small">Explanation: <?= h($why) ?></p><?php endif; ?></li>
          <?php endforeach; ?>
          </ol>
        </div>
<?php
}

function admin_share_render($csrf, $settings) {
    $staff = $GLOBALS['admin_staff'] ?? null;
    $me = exam_viewer();
    $isAdmin = $me === null;
    $hidden = '<input type="hidden" name="csrf" value="' . h($csrf) . '">';
    try {
        if (isset($_GET['id'])) {
            $exam = exam_get_readable($_GET['id']);
            if (!$exam) {
                echo '<div class="card"><p>That exam is not shared with you. <a href="admin.php?view=shared">Shared exams</a></p></div>';
                return;
            }
            admin_share_read($exam);
            return;
        }
        $waiting = share_waiting();
        $catalog = $staff ? share_catalog($staff['email']) : [];
        $open = $staff ? share_open_exams($staff['email']) : [];
        $settingsAll = share_settings_all();
    } catch (DbUnavailable | PDOException $e) {
        echo '<div class="card"><p class="notice admin-error">The database cannot be used just now. Please try again later.</p></div>';
        return;
    }
    $names = ['' => 'Admin'];
    foreach (staff_all() as $t) {
        $names[strtolower($t['email'])] = $t['name'];
    }
    ?>
        <div class="grid grid-2 admin-section-first">
          <div class="card" id="waiting">
            <h2>Waiting for your answer (<?= count($waiting) ?>)</h2>
            <p class="small muted"><?= $isAdmin ? 'Requests to open any exam: you, or the exam’s owner, may answer.' : 'Teachers who asked to read one of your exams.' ?></p>
            <?php if (!$waiting): ?><p class="muted small">Nothing is waiting.</p><?php endif; ?>
            <ul class="admin-list share-list">
              <?php foreach ($waiting as $r): ?>
              <li><strong><?= h($r['name']) ?></strong> asks to read <a href="<?= h(admin_url(['view' => 'exam', 'id' => (int) $r['exam_id'], '#' => 'sharing'])) ?>">“<?= h($r['title']) ?>”</a>
                <?php if ($isAdmin): ?><span class="small muted">(<?= h($names[strtolower((string) $r['owner'])] ?? 'a former teacher') ?>’s exam)</span><?php endif; ?>
                <span class="small muted">· <?= h(substr((string) $r['asked_at'], 0, 16)) ?></span>
                <?php if ((string) $r['note'] !== ''): ?><br><span class="small">“<?= h($r['note']) ?>”</span><?php endif; ?>
                <form method="post" action="admin.php" class="share-actions"><?= $hidden ?><input type="hidden" name="share_exam" value="<?= (int) $r['exam_id'] ?>">
                  <input type="hidden" name="email" value="<?= h($r['email']) ?>"><input type="hidden" name="back" value="shared"><input type="hidden" name="action" value="share_decide">
                  <button class="btn btn-primary btn-sm" name="decision" value="open">Yes, let them read it</button>
                  <button class="btn btn-ghost btn-sm" name="decision" value="refused">No</button></form></li>
              <?php endforeach; ?>
            </ul>
          </div>
          <div class="card">
            <h2>How sharing works</h2>
            <ul class="admin-list small">
              <li><strong>Every exam is private.</strong> A teacher sees only the titles of other people’s exams, never their questions, results or students.</li>
              <li><strong>Ask to read it.</strong> The owner (or the admin) is emailed and says yes or no. Yes lets you read the exam, not change it.</li>
              <li><strong>Or type its share code</strong>, if the owner gave it to you. Five wrong codes in an hour stop you for an hour.</li>
              <li><strong>The admin can lock an exam:</strong> then nobody else can ask for it or open it, not even with the code.</li>
              <li>The owner and the admin see who may read an exam and can take it away at any time (on the exam’s page: Sharing).</li>
            </ul>
          </div>
        </div>

        <?php if ($staff): ?>
        <div class="admin-section" id="mine">
          <h2>Shared with me (<?= count($open) ?>)</h2>
          <?php if (!$open): ?><p class="muted small">No exam is shared with you yet. Ask for one below.</p><?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>Exam</th><th>For</th><th>Owner</th><th>How</th><th></th></tr></thead>
            <tbody><?php foreach ($open as $r): ?>
              <tr><td><strong><?= h($r['title']) ?></strong></td><td class="small"><?= h(implode(' · ', array_filter([$r['class_level'], $r['subject']]))) ?></td>
                <td class="small"><?= h($names[strtolower((string) $r['owner'])] ?? 'A former teacher') ?></td>
                <td class="small"><?= h(['code' => 'Share code', 'given' => 'Given', 'asked' => 'Asked'][$r['how']] ?? '') ?></td>
                <td><a class="btn btn-primary btn-sm" href="<?= h(admin_url(['view' => 'shared', 'id' => (int) $r['exam_id']])) ?>">Read</a></td></tr>
            <?php endforeach; ?></tbody>
          </table></div>
          <?php endif; ?>
        </div>

        <div class="admin-section" id="catalog">
          <h2>Other teachers’ and the admin’s exams (<?= count($catalog) ?>)</h2>
          <p class="small muted">Only the titles are shown. Ask the owner to let you read one, or type its share code if they gave it to you.</p>
          <?php if (!$catalog): ?><p class="muted small">There are no other exams you can ask for.</p><?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>Exam</th><th>For</th><th>Owner</th><th>Questions</th><th>Open it</th></tr></thead>
            <tbody><?php foreach ($catalog as $c): ?>
              <tr><td><strong><?= h($c['title']) ?></strong><?= $c['chapter'] !== '' ? '<br><span class="small muted">' . h($c['chapter']) . '</span>' : '' ?></td>
                <td class="small"><?= h(implode(' · ', array_filter([$c['class_level'], $c['subject']]))) ?></td>
                <td class="small"><?= h($c['owner_name']) ?></td><td><?= (int) $c['questions'] ?></td>
                <td class="share-open">
                  <?php if ($c['status'] === 'open'): ?><a class="btn btn-primary btn-sm" href="<?= h(admin_url(['view' => 'shared', 'id' => $c['id']])) ?>">Read</a>
                  <?php elseif ($c['status'] === 'pending'): ?><span class="tag tag-orange">Asked – waiting</span>
                  <?php else: ?>
                    <?php if ($c['status'] === 'refused'): ?><span class="tag">Refused</span><?php endif; ?>
                    <form method="post" action="admin.php" class="share-ask"><?= $hidden ?><input type="hidden" name="share_exam" value="<?= $c['id'] ?>">
                      <input type="text" name="note" maxlength="300" placeholder="Why (optional)" aria-label="Why you ask for “<?= h($c['title']) ?>” (optional)">
                      <button class="btn btn-ghost btn-sm" name="action" value="share_ask">Ask to read it</button></form>
                    <?php if ($c['has_code']): ?>
                    <form method="post" action="admin.php" class="share-ask" autocomplete="off"><?= $hidden ?><input type="hidden" name="share_exam" value="<?= $c['id'] ?>">
                      <input type="password" name="code" maxlength="100" required placeholder="Share code" autocomplete="off" aria-label="Share code of “<?= h($c['title']) ?>”">
                      <button class="btn btn-ghost btn-sm" name="action" value="share_code">Open with the code</button></form>
                    <?php endif; ?>
                  <?php endif; ?></td></tr>
            <?php endforeach; ?></tbody>
          </table></div>
          <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if ($isAdmin):
            try {
                $shared = db_all("SELECT a.*, e.title, e.owner FROM site_exam_access a JOIN site_exams e ON e.id = a.exam_id WHERE a.status = 'open' ORDER BY e.title");
                $adminExams = db_all("SELECT id, title FROM site_exams WHERE owner = '' ORDER BY title");
                $latest = db_all("SELECT id, title, owner, subject, class_level FROM site_exams WHERE owner <> '' ORDER BY id DESC LIMIT 10");
            } catch (DbUnavailable | PDOException $e) {
                $shared = $adminExams = $latest = [];
            }
            $lockedN = count(array_filter($adminExams, function ($e) use ($settingsAll) { return !empty($settingsAll[(int) $e['id']]['locked']); }));
        ?>
        <div class="grid grid-2 admin-section">
          <div class="card" id="admin-exams">
            <h2>🔒 The admin’s exams</h2>
            <p>Teachers do not see the questions of your <?= count($adminExams) ?> exam(s) unless you say yes. Locked: <?= $lockedN ?> of <?= count($adminExams) ?>.</p>
            <p class="small muted">Lock them so that no teacher can even ask for them (or open them with a share code). Lock or unlock one exam on its page (Sharing).</p>
            <div class="btn-row">
              <form method="post" action="admin.php"><?= $hidden ?><input type="hidden" name="lock" value="1"><button class="btn btn-primary btn-sm" name="action" value="share_lock_all">🔒 Lock all my exams</button></form>
              <form method="post" action="admin.php"><?= $hidden ?><input type="hidden" name="lock" value=""><button class="btn btn-ghost btn-sm" name="action" value="share_lock_all">🔓 Unlock all my exams</button></form>
            </div>
          </div>
          <div class="card" id="latest">
            <h2>Latest exams from the teachers</h2>
            <p class="small muted">You can open every teacher’s exam.</p>
            <?php if (!$latest): ?><p class="muted small">No teacher has made an exam yet.</p><?php endif; ?>
            <ul class="admin-list small"><?php foreach ($latest as $e): ?>
              <li><a href="<?= h(admin_url(['view' => 'exam', 'id' => (int) $e['id']])) ?>"><?= h($e['title']) ?></a> · <?= h($names[strtolower((string) $e['owner'])] ?? $e['owner']) ?>
                <span class="muted"><?= h(implode(' · ', array_filter([$e['class_level'], $e['subject']]))) ?></span></li><?php endforeach; ?></ul>
          </div>
        </div>
        <div class="admin-section" id="opened">
          <h2>Exams opened to other teachers (<?= count($shared) ?>)</h2>
          <?php if (!$shared): ?><p class="muted small">No exam is shared yet.</p><?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>Exam</th><th>Owner</th><th>May read it</th><th>How</th><th></th></tr></thead>
            <tbody><?php foreach ($shared as $r): $locked = !empty($settingsAll[(int) $r['exam_id']]['locked']); ?>
              <tr><td><a href="<?= h(admin_url(['view' => 'exam', 'id' => (int) $r['exam_id'], '#' => 'sharing'])) ?>"><?= h($r['title']) ?></a><?= $locked ? ' <span class="tag tag-red">Locked</span>' : '' ?></td>
                <td class="small"><?= h($names[strtolower((string) $r['owner'])] ?? $r['owner']) ?></td>
                <td class="small"><?= h($names[strtolower($r['email'])] ?? $r['email']) ?></td>
                <td class="small"><?= h(['code' => 'Share code', 'given' => 'Given', 'asked' => 'Asked'][$r['how']] ?? '') ?></td>
                <td><form method="post" action="admin.php"><?= $hidden ?><input type="hidden" name="share_exam" value="<?= (int) $r['exam_id'] ?>"><input type="hidden" name="email" value="<?= h($r['email']) ?>">
                  <input type="hidden" name="back" value="shared"><input type="hidden" name="action" value="share_decide">
                  <button class="btn btn-ghost btn-sm admin-danger" name="decision" value="remove">Take it away</button></form></td></tr>
            <?php endforeach; ?></tbody>
          </table></div>
          <?php endif; ?>
        </div>
        <?php endif; ?>
<?php
}
