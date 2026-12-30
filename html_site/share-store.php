<?php
/*
 * Exam sharing (part of the Exam Vault): a teacher opens another teacher's exam, or one of the main admin's,
 * only when its owner or an admin lets them, or with the share code its owner gave them.
 *   - Teachers see the titles of the exams they may ask for (never their questions, results or students).
 *   - "Ask to open": the owner (or an admin) is emailed and says yes or no. Yes opens the exam to read only.
 *   - Share code: the owner may set a code; a teacher who types it can read the exam at once.
 *   - An admin may lock an exam: nobody else can ask for it or open it, codes stop working,
 *     and teachers who could open it before cannot while it stays locked.
 *   - Owners and admins see who may open their exam, and take that away at any time.
 * A shared exam is only read: changing it, its results and its students stay with its owner and the admins.
 * Used by admin.php (admin-vault.php). Not a page of its own.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/school-store.php';     // exam-store.php, staff_get(), staff_all()
require_once __DIR__ . '/security-store.php';   // sec_limited(), sec_log(), sec_who()

const SHARE_CODE_MIN = 6;
const SHARE_MAX_WRONG = 5;       // wrong share codes in an hour, per person
const SHARE_ASKS_PER_HOUR = 20;  // requests to open exams, per person
const SHARE_STATUSES = ['pending' => 'Waiting for an answer', 'open' => 'May open it', 'refused' => 'Refused'];

/* ------------------------------------------------------------------ the exam's own settings ---- */

/* An exam's sharing settings: ['locked' => bool, 'code' => bool (a share code is set), 'hash' => …]. */
function share_settings($examId) {
    $r = db_one('SELECT * FROM site_exam_share WHERE exam_id = ?', [(int) $examId]);
    return ['locked' => $r && (int) $r['locked'] === 1, 'code' => $r && (string) $r['code_hash'] !== '',
            'hash' => $r ? (string) $r['code_hash'] : '', 'updated_by' => $r ? (string) $r['updated_by'] : ''];
}

/* Every exam's sharing settings at once, by exam id (only the exams that have any). */
function share_settings_all() {
    $out = [];
    foreach (db_all('SELECT * FROM site_exam_share') as $r) {
        $out[(int) $r['exam_id']] = ['locked' => (int) $r['locked'] === 1, 'code' => (string) $r['code_hash'] !== ''];
    }
    return $out;
}

function share_settings_write($examId, $changes) {
    $examId = (int) $examId;
    $changes += ['updated_at' => db_now(), 'updated_by' => sec_who($GLOBALS['admin_staff'] ?? null)];
    db_tx(function ($pdo) use ($examId, $changes) {
        if (db_one('SELECT exam_id FROM site_exam_share WHERE exam_id = ?' . db_for_update($pdo), [$examId], $pdo)) {
            db_update('site_exam_share', $changes, ['exam_id' => $examId], $pdo);
        } else {
            db_insert('site_exam_share', $changes + ['exam_id' => $examId, 'locked' => 0, 'code_hash' => ''], $pdo);
        }
    });
}

/* Whether the exam is locked by an admin (nobody but its owner and the admins can open it). */
function share_is_locked($examId) {
    return share_settings($examId)['locked'];
}

/* An admin locks or unlocks an exam. */
function share_set_locked($examId, $locked) {
    share_settings_write($examId, ['locked' => $locked ? 1 : 0]);
}

/* The owner (or an admin) sets the exam's share code; '' takes it away. Returns '' or what is wrong. */
function share_set_code($examId, $code) {
    $code = trim((string) $code);
    if ($code === '') {
        share_settings_write($examId, ['code_hash' => '']);
        return '';
    }
    if (strlen($code) < SHARE_CODE_MIN || strlen($code) > 100) {
        return 'The share code needs at least ' . SHARE_CODE_MIN . ' letters or numbers (at most 100).';
    }
    share_settings_write($examId, ['code_hash' => password_hash($code, PASSWORD_DEFAULT)]);
    return '';
}

/* ------------------------------------------------------------------ who may open what ---- */

/* Whether $email may read this exam because it was shared with them (and it is not locked now). */
function share_open_for($examId, $email) {
    $email = strtolower((string) $email);
    if ($email === '') {
        return false;
    }
    $r = db_one('SELECT status FROM site_exam_access WHERE exam_id = ? AND email = ?', [(int) $examId, $email]);
    return $r && $r['status'] === 'open' && !share_is_locked($examId);
}

/* Whether the person signed in may read this exam: theirs (or an admin), or shared with them. */
function exam_can_read($exam) {
    if (exam_visible($exam)) {
        return true;
    }
    $id = is_array($exam) ? (int) ($exam['id'] ?? 0) : (int) $exam;
    return $id > 0 && share_open_for($id, exam_viewer());
}

/* exam_get(), but null unless the person signed in may read it. */
function exam_get_readable($id) {
    $exam = is_scalar($id) ? exam_get((int) $id) : null;
    return $exam && exam_can_read($exam) ? $exam : null;
}

/* The row for this teacher and exam, or null. */
function share_row($examId, $email) {
    return db_one('SELECT * FROM site_exam_access WHERE exam_id = ? AND email = ?', [(int) $examId, strtolower((string) $email)]);
}

function share_write($examId, $email, $status, $how, $note = null, $decidedBy = '') {
    $examId = (int) $examId;
    $email = strtolower((string) $email);
    db_tx(function ($pdo) use ($examId, $email, $status, $how, $note, $decidedBy) {
        $old = db_one('SELECT * FROM site_exam_access WHERE exam_id = ? AND email = ?' . db_for_update($pdo), [$examId, $email], $pdo);
        $row = ['status' => $status, 'how' => $how];
        if ($note !== null) {
            $row['note'] = text_cut(form_one_line($note, 300), 300);
        }
        if ($status === 'pending') {
            $row += ['asked_at' => db_now(), 'decided_at' => null, 'decided_by' => ''];
        } else {
            $row += ['decided_at' => db_now(), 'decided_by' => text_cut($decidedBy, 191)];
        }
        if ($old) {
            db_update('site_exam_access', $row, ['exam_id' => $examId, 'email' => $email], $pdo);
        } else {
            db_insert('site_exam_access', $row + ['exam_id' => $examId, 'email' => $email, 'note' => $row['note'] ?? '',
                                                   'asked_at' => $row['asked_at'] ?? db_now()], $pdo);
        }
    });
}

/* The owner's email to tell about a request: the teacher's, or the website's address for the main admin's exams. */
function share_owner_email($settings, $exam) {
    $owner = strtolower((string) ($exam['owner'] ?? ''));
    if ($owner !== '') {
        return $owner;
    }
    $to = trim((string) ($settings['to'] ?? ''));
    return filter_var($to, FILTER_VALIDATE_EMAIL) ? $to : '';
}

/* A teacher asks to open someone else's exam. Returns '' or what is wrong. */
function share_ask($settings, $exam, $staff, $note) {
    $email = strtolower((string) ($staff['email'] ?? ''));
    if (!$exam || $email === '') {
        return 'That exam no longer exists.';
    }
    if (exam_visible($exam)) {
        return 'That exam is yours: you can open it already.';
    }
    if (share_is_locked($exam['id'])) {
        return 'That exam is locked by the admin: nobody else can open it.';
    }
    $old = share_row($exam['id'], $email);
    if ($old && $old['status'] === 'open') {
        return 'You may open that exam already.';
    }
    if ($old && $old['status'] === 'pending') {
        return 'You asked already. The owner of the exam has been told; you get an email when they answer.';
    }
    if (sec_limited('share_ask|' . $email, SHARE_ASKS_PER_HOUR)) {
        return 'You asked for many exams in the last hour. Please wait a while and try again.';
    }
    share_write($exam['id'], $email, 'pending', 'asked', $note);
    sec_log(sec_who($staff), 'share_ask', true, 'Asked to open exam #' . (int) $exam['id']);
    $to = share_owner_email($settings, $exam);
    if ($to !== '') {
        list($site) = form_site_host();
        $why = trim(form_one_line($note, 300));
        form_mail($settings, $to, 'A teacher asks to open your exam “' . form_one_line($exam['title'], 120) . '”',
            $staff['name'] . ' (' . $email . ') asks to open your exam “' . $exam['title'] . "” on $site.\n" .
            ($why !== '' ? "\nThey wrote: $why\n" : '') .
            "\nOnly you and the admins can say yes. Yes lets them read the exam and its questions (not change it, and not see its results).\n" .
            "Answer in the admin: Online Exam → the exam → Sharing, or the Exam Vault page.\n");
    }
    return '';
}

/* The owner or an admin says yes or no to a request (or takes a yes back). Returns '' or what is wrong. */
function share_decide($settings, $exam, $email, $decision) {
    $email = strtolower((string) $email);
    if (!$exam || !exam_visible($exam)) {
        return 'Only the owner of the exam and the admins can decide who opens it.';
    }
    $row = share_row($exam['id'], $email);
    if ($decision === 'remove') {
        if ($row) {
            db_run('DELETE FROM site_exam_access WHERE exam_id = ? AND email = ?', [(int) $exam['id'], $email]);
            sec_log(sec_who($GLOBALS['admin_staff'] ?? null), 'share_refuse', true, 'Exam #' . (int) $exam['id'] . ' taken away from ' . $email);
        }
        return '';
    }
    if (!$row) {
        return 'That teacher has not asked for this exam.';
    }
    $yes = $decision === 'open';
    if ($yes && share_is_locked($exam['id'])) {
        return 'The exam is locked. An admin must unlock it before anyone else can open it.';
    }
    $by = sec_who($GLOBALS['admin_staff'] ?? null);
    share_write($exam['id'], $email, $yes ? 'open' : 'refused', $row['how'] === 'code' ? 'code' : 'asked', null, $by);
    sec_log($by, $yes ? 'share_open' : 'share_refuse', true, 'Exam #' . (int) $exam['id'] . ($yes ? ' opened to ' : ' refused to ') . $email);
    list($site) = form_site_host();
    form_mail($settings, $email, ($yes ? 'You may open the exam “' : 'Your request for the exam “') . form_one_line($exam['title'], 120) . ($yes ? '”' : '” was not accepted'),
        $yes ? "Your request was accepted: you may now read the exam “" . $exam['title'] . "” on $site.\n\nOpen it in the admin: Online Exam → Shared with me.\n"
             : "The owner of the exam “" . $exam['title'] . "” on $site did not accept your request to open it.\n");
    return '';
}

/* The owner or an admin lets a teacher open the exam at once (without being asked). Returns '' or what is wrong. */
function share_give($exam, $email) {
    $email = strtolower(trim((string) $email));
    if (!$exam || !exam_visible($exam)) {
        return 'Only the owner of the exam and the admins can decide who opens it.';
    }
    $target = $email !== '' ? staff_get($email) : null;
    if (!$target) {
        return 'Please choose a teacher.';
    }
    if ($email === strtolower((string) $exam['owner'])) {
        return 'That teacher owns the exam already.';
    }
    if (share_is_locked($exam['id'])) {
        return 'The exam is locked. An admin must unlock it before anyone else can open it.';
    }
    $by = sec_who($GLOBALS['admin_staff'] ?? null);
    share_write($exam['id'], $email, 'open', 'given', null, $by);
    sec_log($by, 'share_open', true, 'Exam #' . (int) $exam['id'] . ' opened to ' . $email);
    return '';
}

/* A teacher types an exam's share code. Returns '' (they may open it now) or what is wrong. */
function share_try_code($exam, $staff, $code) {
    $email = strtolower((string) ($staff['email'] ?? ''));
    $who = sec_who($staff);
    if (!$exam || $email === '') {
        return 'That exam no longer exists.';
    }
    if (exam_visible($exam)) {
        return 'That exam is yours: you can open it already.';
    }
    if (sec_limited('share_code|' . $email, SHARE_MAX_WRONG, false)) {
        return 'Too many wrong share codes. Please wait an hour and try again.';
    }
    $s = share_settings($exam['id']);
    if ($s['locked']) {
        return 'That exam is locked by the admin: nobody else can open it.';
    }
    if (!$s['code'] || !password_verify(trim((string) $code), $s['hash'])) {
        sec_limited('share_code|' . $email, SHARE_MAX_WRONG);
        sec_log($who, 'share_code', false, 'Wrong share code for exam #' . (int) $exam['id']);
        usleep(500000);
        return $s['code'] ? 'That share code is not right.' : 'That exam has no share code. Ask its owner to open it for you instead.';
    }
    share_write($exam['id'], $email, 'open', 'code', null, 'code');
    sec_log($who, 'share_code', true, 'Opened exam #' . (int) $exam['id'] . ' with its share code');
    return '';
}

/* ------------------------------------------------------------------ lists ---- */

/* The people who asked for, or may open, this exam: rows of site_exam_access with the teacher's name. */
function share_list($examId) {
    $out = [];
    foreach (db_all('SELECT * FROM site_exam_access WHERE exam_id = ? ORDER BY asked_at DESC', [(int) $examId]) as $r) {
        $s = staff_get($r['email']);
        $out[] = $r + ['name' => $s ? $s['name'] : $r['email']];
    }
    return $out;
}

/*
 * Exams of other people the signed-in teacher may ask for: not theirs and not locked. Only what is needed to ask
 * (title, class, subject, the owner's name, how many questions) and the teacher's own request, if any.
 */
function share_catalog($email) {
    $email = strtolower((string) $email);
    $settings = share_settings_all();
    $mine = [];
    foreach (db_all('SELECT exam_id, status FROM site_exam_access WHERE email = ?', [$email]) as $r) {
        $mine[(int) $r['exam_id']] = $r['status'];
    }
    $names = [];
    foreach (staff_all() as $s) {
        $names[strtolower($s['email'])] = $s['name'];
    }
    $counts = [];
    foreach (db_all('SELECT exam_id, COUNT(*) AS n FROM site_questions GROUP BY exam_id') as $r) {
        $counts[(int) $r['exam_id']] = (int) $r['n'];
    }
    $out = [];
    foreach (db_all('SELECT id, title, subject, class_level, chapter, owner FROM site_exams ORDER BY id DESC') as $r) {
        $id = (int) $r['id'];
        $owner = strtolower((string) $r['owner']);
        if ($owner === $email || !empty($settings[$id]['locked'])) {
            continue;
        }
        $out[] = ['id' => $id, 'title' => $r['title'], 'subject' => $r['subject'], 'class_level' => $r['class_level'],
                  'chapter' => (string) $r['chapter'], 'owner_name' => $owner === '' ? 'Admin' : ($names[$owner] ?? 'A former teacher'),
                  'questions' => $counts[$id] ?? 0, 'has_code' => !empty($settings[$id]['code']), 'status' => $mine[$id] ?? ''];
    }
    return $out;
}

/* Requests waiting for the signed-in person's answer: on their own exams (an admin: on every exam). */
function share_waiting() {
    $who = exam_viewer();
    $rows = db_all("SELECT a.*, e.title, e.owner FROM site_exam_access a JOIN site_exams e ON e.id = a.exam_id WHERE a.status = 'pending'" .
                   ($who !== null ? ' AND e.owner = ?' : '') . ' ORDER BY a.asked_at', $who !== null ? [$who] : []);
    $locked = share_settings_all();
    $out = [];
    foreach ($rows as $r) {
        if (!empty($locked[(int) $r['exam_id']]['locked'])) {
            continue;
        }
        $s = staff_get($r['email']);
        $out[] = $r + ['name' => $s ? $s['name'] : $r['email']];
    }
    return $out;
}

/* How many requests wait for the signed-in person's answer. */
function share_waiting_count() {
    try {
        return count(share_waiting());
    } catch (DbUnavailable | PDOException $e) {
        return 0;
    }
}

/* Exams shared with this teacher that they may open now (not locked). */
function share_open_exams($email) {
    $locked = share_settings_all();
    $out = [];
    foreach (db_all("SELECT a.exam_id, a.how, a.decided_at, e.title, e.subject, e.class_level, e.owner FROM site_exam_access a " .
                    "JOIN site_exams e ON e.id = a.exam_id WHERE a.email = ? AND a.status = 'open' ORDER BY e.title",
                    [strtolower((string) $email)]) as $r) {
        if (empty($locked[(int) $r['exam_id']]['locked'])) {
            $out[] = $r;
        }
    }
    return $out;
}

/* An exam is deleted: its sharing goes with it. */
function share_forget_exam($examId) {
    db_run('DELETE FROM site_exam_access WHERE exam_id = ?', [(int) $examId]);
    db_run('DELETE FROM site_exam_share WHERE exam_id = ?', [(int) $examId]);
}
