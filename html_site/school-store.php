<?php
/*
 * The school's own lists and people, in the website's database (site-db.php):
 *   classes, sections and subjects (the lists in the forms); groups of students (an exam or a
 *   message can be for a group); teachers and other staff (they sign in to the admin with their
 *   email and see only the parts the owner allows); the notice board (notices and events);
 *   messages to students (their inbox in "My account", and by email); parents (the guardian
 *   email students give); grades; and six reports.
 */

require_once __DIR__ . '/cert-store.php';   // exam-store.php, contact-storage.php, form_mail_html, site_after_response

const SCHOOL_KINDS = ['class' => 'Classes', 'section' => 'Sections', 'subject' => 'Subjects'];
const SCHOOL_DEFAULTS = [
    'class' => ['5', '6', '7', '8', '9', '10', '11', '12'],
    'section' => ['A', 'B', 'C'],
    'subject' => ['Bengali', 'English', 'Maths', 'Science', 'Physics', 'Chemistry', 'Biology', 'History', 'Geography', 'Computer'],
];

/* The parts of the admin a teacher may be allowed to use (the owner can always use everything). */
const STAFF_SECTIONS = [
    'exams' => 'Online exams and questions',
    'results' => 'Results',
    'reports' => 'Reports',
    'certificates' => 'Certificates',
    'library' => 'Study library (upload PDFs)',
    'directory' => 'See the lists of students, parents and teachers',
    'students' => 'Change students, parents, classes and groups',
    'notices' => 'Notices and events',
    'inbox' => 'Messages to students',
    'messages' => 'Contact messages',
    'shop' => 'Shop and payments',
];
/* Roles: [name, the parts they may use]. A System admin may use everything, like the owner. */
const STAFF_ROLES = [
    'teacher' => ['Teacher', ['exams', 'results', 'reports', 'certificates', 'library', 'directory', 'notices', 'inbox']],
    'class_teacher' => ['Class teacher', ['exams', 'results', 'reports', 'certificates', 'library', 'directory', 'students', 'notices', 'inbox']],
    'office' => ['Office staff', ['directory', 'students', 'notices', 'inbox', 'messages', 'shop', 'certificates']],
    'manager' => ['Manager', ['exams', 'results', 'reports', 'certificates', 'library', 'directory', 'students', 'notices', 'inbox', 'messages', 'shop']],
    'admin' => ['System admin', ['exams', 'results', 'reports', 'certificates', 'library', 'directory', 'students', 'notices', 'inbox', 'messages', 'shop']],
];

const GRADE_DEFAULT = 'A+ 90, A 80, B+ 70, B 60, C 50, D 33, E 0';
const NOTICE_KINDS = ['notice' => 'Notice', 'event' => 'Event', 'holiday' => 'Holiday', 'exam' => 'Exam date'];

function school_clean_email($email) {
    $email = strtolower(trim((string) $email));
    return filter_var($email, FILTER_VALIDATE_EMAIL) && strlen($email) <= 191 ? $email : '';
}

/* ------------------------------------------------ classes, sections, subjects ---- */

/* The lists, by kind: until the admin changes one, the usual ones. */
function school_items() {
    $out = SCHOOL_DEFAULTS;
    if (db_meta('school_lists') === null) {
        return $out;
    }
    $out = array_fill_keys(array_keys(SCHOOL_KINDS), []);
    foreach (db_all('SELECT kind, name FROM site_school_items ORDER BY kind, sort_order, name') as $r) {
        if (isset($out[$r['kind']])) {
            $out[$r['kind']][] = $r['name'];
        }
    }
    return $out;
}

/* Changes one list: $add a name, or $delete one. The usual lists are saved the first time. */
function school_item_change($kind, $name, $add) {
    $name = form_one_line($name, 100);
    if (!isset(SCHOOL_KINDS[$kind]) || $name === '') {
        return false;
    }
    return db_tx(function ($pdo) use ($kind, $name, $add) {
        if (db_meta('school_lists', $pdo) === null) {
            foreach (SCHOOL_DEFAULTS as $k => $names) {
                foreach ($names as $i => $n) {
                    db_insert('site_school_items', ['kind' => $k, 'name' => $n, 'sort_order' => $i + 1], $pdo);
                }
            }
            db_meta_set('school_lists', '1', $pdo);
        }
        $have = db_value('SELECT COUNT(*) FROM site_school_items WHERE kind = ? AND LOWER(name) = ?', [$kind, strtolower($name)], $pdo);
        if ($add) {
            if ($have) {
                return false;
            }
            $next = (int) db_value('SELECT MAX(sort_order) FROM site_school_items WHERE kind = ?', [$kind], $pdo) + 1;
            db_insert('site_school_items', ['kind' => $kind, 'name' => $name, 'sort_order' => $next], $pdo);
            return true;
        }
        return db_run('DELETE FROM site_school_items WHERE kind = ? AND LOWER(name) = ?', [$kind, strtolower($name)], $pdo)->rowCount() > 0;
    });
}

/* A student's class and section, as the admin sets them. */
function student_set_class($email, $class, $section) {
    return db_update('site_students', ['class_level' => form_one_line($class, 20), 'section' => form_one_line($section, 40)],
                     ['email' => strtolower((string) $email)]) > 0;
}

/* -------------------------------------------------------------------- groups ---- */

/* All groups by id, each with its members' emails. */
function groups_all() {
    $groups = [];
    foreach (db_all('SELECT * FROM site_groups ORDER BY name') as $r) {
        $groups[(int) $r['id']] = ['id' => (int) $r['id'], 'name' => $r['name'], 'note' => $r['note'], 'members' => []];
    }
    foreach (db_all('SELECT group_id, email FROM site_group_members ORDER BY email') as $r) {
        if (isset($groups[(int) $r['group_id']])) {
            $groups[(int) $r['group_id']]['members'][] = $r['email'];
        }
    }
    return $groups;
}

/* A new group, or a new name for one. Returns its id, or 0. */
function group_save($id, $name, $note) {
    $name = form_one_line($name, 100);
    if ($name === '') {
        return 0;
    }
    $note = form_one_line($note, 255);
    return db_tx(function ($pdo) use ($id, $name, $note) {
        if ($id) {
            return db_update('site_groups', ['name' => $name, 'note' => $note], ['id' => (int) $id], $pdo) ? (int) $id
                 : ((int) db_value('SELECT COUNT(*) FROM site_groups WHERE id = ?', [(int) $id], $pdo) ? (int) $id : 0);
        }
        // The highest id, locked (PostgreSQL refuses FOR UPDATE together with MAX()).
        $new = (int) db_value('SELECT id FROM site_groups ORDER BY id DESC LIMIT 1' . db_for_update($pdo), [], $pdo) + 1;
        db_insert('site_groups', ['id' => $new, 'name' => $name, 'note' => $note, 'created_at' => db_now()], $pdo);
        return $new;
    });
}

/* Deletes a group: its members stay students; exams that were for it are for its other groups (or everyone). */
function group_delete($id) {
    $id = (int) $id;
    $done = db_tx(function ($pdo) use ($id) {
        db_run('DELETE FROM site_group_members WHERE group_id = ?', [$id], $pdo);
        return db_run('DELETE FROM site_groups WHERE id = ?', [$id], $pdo)->rowCount() > 0;
    });
    foreach (exams_all() as $exam) {
        if (in_array($id, $exam['groups'], true)) {
            exam_change($exam['id'], function ($e) use ($id) {
                $e['groups'] = array_values(array_diff($e['groups'], [$id]));
                return $e;
            });
        }
    }
    return $done;
}

/* Adds students (emails of student accounts) to a group. Returns [added, not students]. */
function group_add_members($id, $emails) {
    $added = 0;
    $unknown = [];
    foreach (array_unique(array_filter(array_map('school_clean_email', (array) $emails))) as $email) {
        if (!student_get($email)) {
            $unknown[] = $email;
            continue;
        }
        try {
            db_insert('site_group_members', ['group_id' => (int) $id, 'email' => $email]);
            $added++;
        } catch (PDOException $e) {
            if (!db_is_duplicate($e)) {
                throw $e;
            }
        }
    }
    return [$added, $unknown];
}

function group_remove_member($id, $email) {
    return db_run('DELETE FROM site_group_members WHERE group_id = ? AND email = ?', [(int) $id, strtolower((string) $email)])->rowCount() > 0;
}

/* The ids of the groups a student is in. */
function groups_of($email) {
    return array_map('intval', array_column(db_all('SELECT group_id FROM site_group_members WHERE email = ?', [strtolower((string) $email)]), 'group_id'));
}

/* --------------------------------------------------------------------- staff ---- */

function staff_from_row($r) {
    if (!$r) {
        return null;
    }
    $perms = array_values(array_intersect(explode(',', (string) $r['permissions']), array_keys(STAFF_SECTIONS)));
    return ['email' => $r['email'], 'name' => $r['name'], 'phone' => $r['phone'], 'subject' => $r['subject'],
            'role' => isset(STAFF_ROLES[$r['role']]) ? $r['role'] : 'teacher', 'permissions' => $perms,
            'password' => $r['password_hash'], 'active' => (bool) $r['active'], 'created' => (string) $r['created_at'],
            'last_login' => (string) ($r['last_login'] ?? '')];
}

function staff_all() {
    return array_map('staff_from_row', db_all('SELECT * FROM site_staff ORDER BY name, email'));
}

function staff_get($email) {
    return staff_from_row(db_one('SELECT * FROM site_staff WHERE email = ?', [strtolower(trim((string) $email))]));
}

/*
 * Adds a teacher, or saves one ($new false). $f: email, name, phone, subject, role, permissions (list).
 * A new one needs $password. Returns '' or what is wrong.
 */
function staff_save($f, $password = null, $new = true) {
    $email = school_clean_email($f['email'] ?? '');
    $name = form_one_line($f['name'] ?? '', 150);
    if ($email === '' || $name === '') {
        return 'Please give the teacher’s name and a valid email address.';
    }
    $role = isset(STAFF_ROLES[$f['role'] ?? '']) ? $f['role'] : 'teacher';
    $perms = array_values(array_intersect((array) ($f['permissions'] ?? STAFF_ROLES[$role][1]), array_keys(STAFF_SECTIONS)));
    $row = ['name' => $name, 'phone' => form_one_line($f['phone'] ?? '', 40), 'subject' => form_one_line($f['subject'] ?? '', 100),
            'role' => $role, 'permissions' => implode(',', $perms), 'active' => !isset($f['active']) || $f['active'] ? 1 : 0];
    if ($new) {
        if (strlen((string) $password) < 8) {
            return 'The password must have at least 8 characters.';
        }
        try {
            db_insert('site_staff', $row + ['email' => $email, 'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                                            'created_at' => db_now(), 'last_login' => null]);
        } catch (PDOException $e) {
            if (db_is_duplicate($e)) {
                return 'A teacher with this email is already in the list.';
            }
            throw $e;
        }
        return '';
    }
    return db_update('site_staff', $row, ['email' => $email]) || staff_get($email) ? '' : 'That teacher is no longer in the list.';
}

function staff_set_password($email, $password) {
    return strlen((string) $password) >= 8 &&
           db_update('site_staff', ['password_hash' => password_hash($password, PASSWORD_DEFAULT)], ['email' => strtolower((string) $email)]) > 0;
}

function staff_delete($email) {
    return db_run('DELETE FROM site_staff WHERE email = ?', [strtolower((string) $email)])->rowCount() > 0;
}

/* The staff member when the email and password are right and the account is on; else null. */
function staff_check_password($email, $password) {
    $s = staff_get($email);
    if (!$s || !$s['active'] || $password === '' || !password_verify($password, $s['password'])) {
        return null;
    }
    db_update('site_staff', ['last_login' => db_now()], ['email' => $s['email']]);
    return $s;
}

/* A password that is easy to read out: 3 words of letters and digits. */
function staff_new_password() {
    $abc = 'abcdefghjkmnpqrstuvwxyz23456789';
    $out = [];
    for ($i = 0; $i < 3; $i++) {
        $w = '';
        for ($j = 0; $j < 4; $j++) {
            $w .= $abc[random_int(0, strlen($abc) - 1)];
        }
        $out[] = $w;
    }
    return implode('-', $out);
}

/* --------------------------------------------------------- the notice board ---- */

function notice_from_row($r) {
    return ['id' => $r['id'], 'kind' => isset(NOTICE_KINDS[$r['kind']]) ? $r['kind'] : 'notice', 'title' => $r['title'], 'body' => $r['body'],
            'date' => $r['event_date'], 'time' => $r['event_time'], 'place' => $r['place'],
            'audience' => $r['audience'] === 'students' ? 'students' : 'all', 'pinned' => (bool) $r['pinned'],
            'author' => $r['author'], 'created' => (string) $r['created_at'], 'owner' => strtolower((string) ($r['owner'] ?? ''))];
}

/* Pinned first, then the newest. $students: also the notices for students only. */
function notices_all($students = true) {
    $rows = db_all('SELECT * FROM site_notices' . ($students ? '' : " WHERE audience = 'all'") . ' ORDER BY pinned DESC, created_at DESC, id');
    return array_map('notice_from_row', $rows);
}

/* Events, holidays and exam dates from today on, soonest first. */
function notices_upcoming($students = true, $limit = 10) {
    $today = date('Y-m-d');
    $list = array_values(array_filter(notices_all($students), function ($n) use ($today) {
        return $n['date'] !== '' && $n['date'] >= $today;
    }));
    usort($list, function ($a, $b) { return strcmp($a['date'] . $a['time'], $b['date'] . $b['time']); });
    return array_slice($list, 0, $limit);
}

/* Saves a notice (new when $f['id'] is empty). Returns [id, ''] or [null, what is wrong]. */
function notice_save($f, $author) {
    $title = form_one_line($f['title'] ?? '', 200);
    if ($title === '') {
        return [null, 'Please give the notice a title.'];
    }
    $date = (string) ($f['date'] ?? '');
    if ($date !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !strtotime($date))) {
        return [null, 'The date is not valid.'];
    }
    $time = preg_match('/^\d{2}:\d{2}$/', (string) ($f['time'] ?? '')) ? $f['time'] : '';
    $row = ['kind' => isset(NOTICE_KINDS[$f['kind'] ?? '']) ? $f['kind'] : 'notice', 'title' => $title,
            'body' => text_cut(str_replace("\r", '', (string) ($f['body'] ?? '')), 4000), 'event_date' => $date, 'event_time' => $time,
            'place' => form_one_line($f['place'] ?? '', 200), 'audience' => ($f['audience'] ?? '') === 'students' ? 'students' : 'all',
            'pinned' => !empty($f['pinned']) ? 1 : 0];
    $id = (string) ($f['id'] ?? '');
    if ($id !== '' && preg_match('/^[a-f0-9]{20}$/', $id)) {
        $old = db_one('SELECT id, owner FROM site_notices WHERE id = ?', [$id]);
        if (!$old || !owner_visible($old['owner'] ?? '')) {      // a teacher changes only the notices they wrote
            return [null, 'That notice is no longer on the board.'];
        }
        db_update('site_notices', $row, ['id' => $id]);
        return [$id, ''];
    }
    $id = store_id(10);
    db_insert('site_notices', $row + ['id' => $id, 'author' => form_one_line($author, 150), 'created_at' => db_now(), 'owner' => exam_viewer() ?? '']);
    return [$id, ''];
}

function notice_delete($id) {
    $old = is_scalar($id) ? db_one('SELECT id, owner FROM site_notices WHERE id = ?', [(string) $id]) : null;
    if (!$old || !owner_visible($old['owner'] ?? '')) {
        return false;
    }
    return db_run('DELETE FROM site_notices WHERE id = ?', [(string) $id])->rowCount() > 0;
}

/* "Mon 12 Jan 2027 · 10:30" */
function notice_when($n) {
    if ($n['date'] === '') {
        return '';
    }
    $t = strtotime($n['date'] . ' ' . ($n['time'] ?: '12:00'));
    return date('D j M Y', $t) . ($n['time'] !== '' ? ' · ' . date('g:i a', $t) : '');
}

/* -------------------------------------------------------- messages to students ---- */

const INBOX_KINDS = ['all' => 'All students', 'class' => 'A class (and section)', 'group' => 'A group', 'student' => 'One student'];

/* The students a message is for: all, a class ("9" or "9|A"), a group (its id) or one student (the email). */
function inbox_recipients($kind, $value) {
    $students = students_all();
    if ($kind === 'all') {
        return array_values($students);
    }
    if ($kind === 'class') {
        list($class, $section) = array_pad(explode('|', (string) $value, 2), 2, '');
        return array_values(array_filter($students, function ($s) use ($class, $section) {
            return strcasecmp($s['class_level'], $class) === 0 && ($section === '' || strcasecmp($s['section'], $section) === 0);
        }));
    }
    if ($kind === 'group') {
        $members = array_column(db_all('SELECT email FROM site_group_members WHERE group_id = ?', [(int) $value]), 'email');
        return array_values(array_intersect_key($students, array_flip($members)));
    }
    $one = $students[strtolower((string) $value)] ?? null;
    return $one ? [$one] : [];
}

/* Whom a message is for, in words. */
function inbox_to_text($kind, $value, $groups = null) {
    if ($kind === 'all') {
        return 'All students';
    }
    if ($kind === 'class') {
        list($class, $section) = array_pad(explode('|', (string) $value, 2), 2, '');
        return 'Class ' . $class . ($section !== '' ? ', section ' . $section : '');
    }
    if ($kind === 'group') {
        $groups = $groups ?? groups_all();
        return 'Group: ' . ($groups[(int) $value]['name'] ?? 'deleted group');
    }
    return (string) $value;
}

/*
 * Sends a message to students: it shows in their "My account" at once; with $email, each also gets
 * it by email (after the page is sent). Returns [id, number of students] or [null, what is wrong].
 */
function inbox_send($settings, $sender, $kind, $value, $subject, $body, $email) {
    $subject = form_one_line($subject, 200);
    $body = text_cut(str_replace("\r", '', (string) $body), 6000);
    if (!isset(INBOX_KINDS[$kind])) {
        return [null, 'Please choose who gets the message.'];
    }
    if ($subject === '' || trim($body) === '') {
        return [null, 'Please write a subject and a message.'];
    }
    if ($kind === 'student') {
        $value = school_clean_email($value);
    } elseif ($kind === 'group') {
        $value = (string) (int) $value;
    } elseif ($kind === 'class') {
        $value = form_one_line($value, 70);
    } else {
        $value = '';
    }
    $to = inbox_recipients($kind, $value);
    if (!$to) {
        return [null, 'No student account matches “' . inbox_to_text($kind, $value) . '”.'];
    }
    $id = store_id(10);
    db_insert('site_inbox', ['id' => $id, 'created_at' => db_now(), 'sender' => form_one_line($sender, 150), 'to_kind' => $kind,
                             'to_value' => $value, 'subject' => $subject, 'body' => $body, 'emailed' => 0, 'owner' => exam_viewer() ?? '']);
    if ($email) {
        $emails = array_column($to, 'email');
        site_after_response(function () use ($settings, $id, $emails, $subject, $body, $sender) {
            @set_time_limit(600);
            $sent = 0;
            foreach ($emails as $address) {
                $sent += inbox_email_one($settings, $address, $subject, $body, $sender) ? 1 : 0;
            }
            db_update('site_inbox', ['emailed' => $sent], ['id' => $id]);
        });
    }
    return [$id, count($to)];
}

function inbox_email_one($settings, $to, $subject, $body, $sender) {
    $site = form_one_line($settings['site_name'] ?? 'Student Cart Online', 80);
    list($host) = form_site_host();
    $link = (cert_https() ? 'https://' : 'http://') . $host . '/student.php#inbox';
    $e = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    $text = $body . "\n\n— " . $sender . ", " . $site . "\n\nRead it (and your other messages) in My account:\n" . $link . "\n";
    $html = '<!DOCTYPE html><html><body style="margin:0;background:#eef1f8;padding:24px 12px;font-family:Arial,Helvetica,sans-serif">' .
        '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center">' .
        '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#fff;border-radius:14px;overflow:hidden">' .
        '<tr><td style="background:#22248f;padding:20px 26px;color:#fff"><div style="font-size:13px;letter-spacing:2px;text-transform:uppercase;opacity:.85">' . $e($site) .
        '</div><div style="font-size:20px;font-weight:700;margin-top:4px">✉️ ' . $e($subject) . '</div></td></tr>' .
        '<tr><td style="padding:22px 26px;color:#1d2433;font-size:15px;line-height:1.6">' . nl2br($e($body)) .
        '<p style="margin:18px 0 0;color:#5b6477">— ' . $e($sender) . '</p>' .
        '<p style="margin:22px 0 0;text-align:center"><a href="' . $e($link) . '" style="display:inline-block;background:#22248f;color:#fff;text-decoration:none;font-weight:700;padding:12px 24px;border-radius:999px">Open My account</a></p>' .
        '</td></tr></table></td></tr></table></body></html>';
    return form_mail_html($settings, $to, $subject . ' – ' . $site, $text, $html);
}

/* Whether the message is for this student. */
function inbox_is_for($m, $student) {
    switch ($m['to_kind']) {
        case 'all':
            return true;
        case 'class':
            list($class, $section) = array_pad(explode('|', $m['to_value'], 2), 2, '');
            return strcasecmp($student['class_level'], $class) === 0 && ($section === '' || strcasecmp($student['section'] ?? '', $section) === 0);
        case 'group':
            return in_array((int) $m['to_value'], groups_of($student['email']), true);
        default:
            return strtolower($m['to_value']) === strtolower($student['email']);
    }
}

/* A student's messages, newest first, each with 'read'. */
function inbox_for($student) {
    $read = array_flip(array_column(db_all('SELECT message_id FROM site_inbox_read WHERE email = ?', [strtolower($student['email'])]), 'message_id'));
    $out = [];
    foreach (db_all('SELECT * FROM site_inbox ORDER BY created_at DESC, id') as $m) {
        if (inbox_is_for($m, $student)) {
            $m['read'] = isset($read[$m['id']]);
            $out[] = $m;
        }
    }
    return $out;
}

function inbox_mark_read($id, $email) {
    try {
        db_insert('site_inbox_read', ['message_id' => (string) $id, 'email' => strtolower((string) $email), 'read_at' => db_now()]);
    } catch (PDOException $e) {
        if (!db_is_duplicate($e)) {
            throw $e;
        }
    }
}

/* Every message sent, newest first, with how many students it is for and how many read it. */
function inbox_all() {
    $reads = [];
    foreach (db_all('SELECT message_id, COUNT(*) AS n FROM site_inbox_read GROUP BY message_id') as $r) {
        $reads[$r['message_id']] = (int) $r['n'];
    }
    $groups = groups_all();
    return array_map(function ($m) use ($reads, $groups) {
        $m['to_text'] = inbox_to_text($m['to_kind'], $m['to_value'], $groups);
        $m['students'] = count(inbox_recipients($m['to_kind'], $m['to_value']));
        $m['reads'] = $reads[$m['id']] ?? 0;
        return $m;
    }, array_values(array_filter(db_all('SELECT * FROM site_inbox ORDER BY created_at DESC, id'), function ($m) {
        return owner_visible($m['owner'] ?? '');               // a teacher: only the messages they sent
    })));
}

function inbox_delete($id) {
    $old = is_scalar($id) ? db_one('SELECT id, owner FROM site_inbox WHERE id = ?', [(string) $id]) : null;
    if (!$old || !owner_visible($old['owner'] ?? '')) {
        return false;
    }
    db_run('DELETE FROM site_inbox_read WHERE message_id = ?', [(string) $id]);
    return db_run('DELETE FROM site_inbox WHERE id = ?', [(string) $id])->rowCount() > 0;
}

/* -------------------------------------------------------------------- grades ---- */

/* The grade scale: [[grade, lowest percent], …], highest first. "A+ 90, A 80, …" in Settings. */
function grade_scale($settings) {
    $text = trim((string) ($settings['grade_scale'] ?? '')) ?: GRADE_DEFAULT;
    $scale = [];
    foreach (preg_split('/[,;\n]+/', $text) as $part) {
        if (preg_match('/^\s*(\S{1,4})\s*[:=\-]?\s*(\d{1,3}(?:\.\d+)?)\s*%?\s*$/u', $part, $m) && (float) $m[2] <= 100) {
            $scale[] = [$m[1], (float) $m[2]];
        }
    }
    usort($scale, function ($a, $b) { return $b[1] <=> $a[1]; });
    return $scale ?: grade_scale(['grade_scale' => GRADE_DEFAULT]);
}

function grade_for($percent, $settings) {
    foreach (grade_scale($settings) as list($grade, $from)) {
        if ((float) $percent >= $from) {
            return $grade;
        }
    }
    return '';
}

/* ------------------------------------------------------------------- parents ---- */

/* Parents (the guardian email students gave), each with their children: [email => [email, children => [student, …]]]. */
function parents_all() {
    $out = [];
    foreach (students_all() as $s) {
        $g = strtolower(trim($s['guardian_email']));
        if ($g === '' || !filter_var($g, FILTER_VALIDATE_EMAIL)) {
            continue;
        }
        $out[$g] = $out[$g] ?? ['email' => $g, 'children' => []];
        $out[$g]['children'][] = $s;
    }
    ksort($out);
    return $out;
}

/* A parent's report: each child's latest results (with grades). [plain text, number of results]. */
function parent_report($settings, $parent) {
    $site = form_one_line($settings['site_name'] ?? 'Student Cart Online', 80);
    $text = "Dear parent,\n\nHere are the latest exam results on $site.\n";
    $count = 0;
    foreach ($parent['children'] as $child) {
        $name = trim($child['first_name'] . ' ' . $child['last_name']);
        $results = array_slice(results_for($child['email']), 0, 10);
        $text .= "\n" . $name . ($child['class_level'] !== '' ? ' (class ' . $child['class_level'] . ($child['section'] !== '' ? '-' . $child['section'] : '') . ')' : '') . ":\n";
        if (!$results) {
            $text .= "  No exams taken yet.\n";
        }
        foreach ($results as $r) {
            $count++;
            $text .= '  ' . substr($r['Date'], 0, 10) . '  ' . $r['Exam'] . ': ' . $r['Score'] . ' / ' . $r['Out of'] . ' (' . $r['Percent'] . '%, grade ' .
                     grade_for($r['Percent'], $settings) . ') ' . ($r['Result'] === 'Passed' ? 'Passed' : 'Not passed') . "\n";
        }
    }
    $text .= "\nBest wishes,\n$site\n";
    return [$text, $count];
}

/* ------------------------------------------------------------------- reports ---- */

const REPORTS = [
    'exams' => ['Exam report', 'Every exam: how many took it, the average, the highest and lowest score and how many passed.'],
    'students' => ['Student report', 'Every student: exams taken, average, best score, passes, grade and certificates.'],
    'classes' => ['Class report', 'Each class and section: students, exams taken, average and pass rate.'],
    'questions' => ['Question report', 'One exam, question by question: how many answered it right, wrong or not at all, and the wrong answer chosen most.'],
    'groups' => ['Group report', 'Each student group: members, exams taken, average and pass rate.'],
    'dates' => ['Day-by-day report', 'Exams taken on each day: how many, the average and how many passed.'],
    'answers' => ['Question answer report', 'One exam, student by student: each question, the answer given, the right answer and the marks.'],
    'certificates' => ['Certificate report', 'Every certificate: the student, the exam or course, the marks, the date and whether it is valid.'],
    'payments' => ['Payment history report', 'Every shop order: the buyer, the item, the amount, the UPI reference and what was decided.'],
];

/* An answer as the student sees it: the option's letter and text, True / False, or the words typed. */
function report_answer_text($q, $answer) {
    if ($answer === null || $answer === '') {
        return '';
    }
    if ($q['type'] === 'fill_blank') {
        return (string) $answer;
    }
    if ($q['type'] === 'true_false') {
        return (int) $answer === 0 ? 'True' : 'False';
    }
    $i = (int) $answer;
    return chr(65 + $i) . (isset($q['options'][$i]) ? ') ' . text_cut($q['options'][$i], 60) : '');
}

/* Results between two dates (Y-m-d, '' = no limit). */
function report_results($from = '', $to = '') {
    return array_values(array_filter(results_visible(results_all()), function ($r) use ($from, $to) {   // a teacher: their own exams' (Exam Vault)
        $day = substr($r['Date'], 0, 10);
        return ($from === '' || $day >= $from) && ($to === '' || $day <= $to);
    }));
}

function report_avg($rows) {
    return $rows ? round(array_sum(array_map(function ($r) { return (float) $r['Percent']; }, $rows)) / count($rows), 1) : 0;
}

function report_pass_rate($rows) {
    return $rows ? round(count(array_filter($rows, function ($r) { return $r['Result'] === 'Passed'; })) / count($rows) * 100) . '%' : '–';
}

/* One report: ['columns' => [...], 'rows' => [[...], …], 'chart' => [[label, value 0–100], …] (optional)]. */
function report_build($kind, $settings, $from = '', $to = '', $examId = 0) {
    $results = report_results($from, $to);
    $students = students_all();
    $num = function ($v) { return (string) (0 + round((float) $v, 1)); };
    switch ($kind) {
        case 'exams':
            $by = [];
            foreach ($results as $r) {
                $by[(int) $r['Exam ID']][] = $r;
            }
            $exams = exams_all();
            $rows = [];
            $chart = [];
            foreach ($by as $id => $rs) {
                $p = array_map(function ($r) { return (float) $r['Percent']; }, $rs);
                $title = $exams[$id]['title'] ?? $rs[0]['Exam'];
                $rows[] = [$title, $exams[$id]['subject'] ?? '', $exams[$id]['class_level'] ?? '', count($rs),
                           count(array_unique(array_column($rs, 'Email'))), $num(report_avg($rs)) . '%', $num(max($p)) . '%', $num(min($p)) . '%',
                           report_pass_rate($rs)];
                $chart[] = [$title, report_avg($rs)];
            }
            return ['columns' => ['Exam', 'Subject', 'Class', 'Taken', 'Students', 'Average', 'Highest', 'Lowest', 'Passed'], 'rows' => $rows, 'chart' => $chart];
        case 'students':
            $by = [];
            foreach ($results as $r) {
                $by[strtolower($r['Email'])][] = $r;
            }
            $certs = [];
            if (exam_viewer() === null) {
                foreach (db_all('SELECT email, COUNT(*) AS n FROM site_certificates WHERE revoked_at IS NULL GROUP BY email') as $c) {
                    $certs[strtolower($c['email'])] = (int) $c['n'];
                }
            } else {                                    // a teacher: the certificates of their own exams, and those made by hand (Exam Vault)
                foreach (certs_visible(db_all('SELECT email, exam_id FROM site_certificates WHERE revoked_at IS NULL')) as $c) {
                    $certs[strtolower($c['email'])] = ($certs[strtolower($c['email'])] ?? 0) + 1;
                }
            }
            $rows = [];
            foreach ($students + array_fill_keys(array_keys($by), null) as $email => $s) {
                $rs = $by[$email] ?? [];
                $avg = report_avg($rs);
                $rows[] = [$s ? trim($s['first_name'] . ' ' . $s['last_name']) : ($rs[0]['Name'] ?? $email), $email,
                           $s['class_level'] ?? '', $s['section'] ?? '', count($rs), $rs ? $num($avg) . '%' : '–',
                           $rs ? $num(max(array_map(function ($r) { return (float) $r['Percent']; }, $rs))) . '%' : '–',
                           count(array_filter($rs, function ($r) { return $r['Result'] === 'Passed'; })), $rs ? grade_for($avg, $settings) : '–',
                           $certs[$email] ?? 0];
            }
            usort($rows, function ($a, $b) { return [$b[4] > 0, (float) $b[5]] <=> [$a[4] > 0, (float) $a[5]]; });
            return ['columns' => ['Student', 'Email', 'Class', 'Section', 'Exams', 'Average', 'Best', 'Passed', 'Grade', 'Certificates'], 'rows' => $rows];
        case 'classes':
            $by = [];
            foreach ($students as $s) {
                $key = $s['class_level'] === '' ? 'No class' : 'Class ' . $s['class_level'] . ($s['section'] !== '' ? ' – ' . $s['section'] : '');
                $by[$key] = $by[$key] ?? ['students' => 0, 'results' => []];
                $by[$key]['students']++;
            }
            foreach ($results as $r) {
                $s = $students[strtolower($r['Email'])] ?? null;
                $key = !$s || $s['class_level'] === '' ? 'No class' : 'Class ' . $s['class_level'] . ($s['section'] !== '' ? ' – ' . $s['section'] : '');
                $by[$key] = $by[$key] ?? ['students' => 0, 'results' => []];
                $by[$key]['results'][] = $r;
            }
            uksort($by, 'strnatcasecmp');
            $rows = [];
            $chart = [];
            foreach ($by as $key => $b) {
                $rows[] = [$key, $b['students'], count($b['results']), $b['results'] ? $num(report_avg($b['results'])) . '%' : '–',
                           report_pass_rate($b['results'])];
                if ($b['results']) {
                    $chart[] = [$key, report_avg($b['results'])];
                }
            }
            return ['columns' => ['Class', 'Students', 'Exams taken', 'Average', 'Passed'], 'rows' => $rows, 'chart' => $chart];
        case 'questions':
            $exam = exam_get($examId);
            if (!$exam || !exam_visible($exam)) {
                return ['columns' => [], 'rows' => [], 'need_exam' => true];
            }
            $stats = [];
            foreach ($exam['questions'] as $n => $q) {
                $stats[$q['id']] = ['n' => $n + 1, 'q' => $q, 'asked' => 0, 'right' => 0, 'wrong' => 0, 'blank' => 0, 'picked' => []];
            }
            $params = [(int) $exam['id']];
            $sql = "SELECT questions, answers, submitted FROM site_attempts WHERE exam_id = ? AND status = 'done'";
            foreach (db_all($sql, $params) as $a) {
                $day = date('Y-m-d', (int) $a['submitted']);
                if (($from !== '' && $day < $from) || ($to !== '' && $day > $to)) {
                    continue;
                }
                $answers = json_decode($a['answers'], true) ?: [];
                foreach (json_decode($a['questions'], true) ?: [] as $q) {
                    if (!isset($stats[$q['id']])) {
                        continue;
                    }
                    $st = &$stats[$q['id']];
                    $st['asked']++;
                    if (!array_key_exists($q['id'], $answers)) {
                        $st['blank']++;
                    } else {
                        $given = $answers[$q['id']];
                        $ok = $q['type'] === 'fill_blank' ? exam_text_answer_ok($given, $q['answer']) : (int) $given === (int) $q['answer'];
                        $st[$ok ? 'right' : 'wrong']++;
                        if (!$ok) {
                            $label = $q['type'] === 'fill_blank' ? strtolower(trim((string) $given)) : ($q['options'][(int) $given] ?? '');
                            $st['picked'][$label] = ($st['picked'][$label] ?? 0) + 1;
                        }
                    }
                    unset($st);
                }
            }
            $rows = [];
            $chart = [];
            foreach ($stats as $st) {
                arsort($st['picked']);
                $pct = $st['asked'] ? round($st['right'] / $st['asked'] * 100) : 0;
                $rows[] = [$st['n'], text_cut($st['q']['text'], 120), QUESTION_LEVELS[$st['q']['level'] ?? ''] ?? '', $st['q']['topic'] ?? '',
                           $st['asked'], $st['asked'] ? $pct . '%' : '–', $st['wrong'], $st['blank'],
                           $st['picked'] ? text_cut((string) array_key_first($st['picked']), 60) . ' (' . reset($st['picked']) . ')' : ''];
                if ($st['asked']) {
                    $chart[] = ['Q' . $st['n'], $pct];
                }
            }
            return ['columns' => ['No.', 'Question', 'Level', 'Topic', 'Asked', 'Right', 'Wrong', 'Not answered', 'Wrong answer chosen most'],
                    'rows' => $rows, 'chart' => $chart, 'exam' => $exam];
        case 'answers':
            $exam = exam_get($examId);
            if (!$exam || !exam_visible($exam)) {
                return ['columns' => [], 'rows' => [], 'need_exam' => true];
            }
            $rows = [];
            $chart = [];
            $sql = "SELECT name, email, questions, answers, submitted FROM site_attempts WHERE exam_id = ? AND status = 'done' ORDER BY submitted DESC";
            foreach (db_all($sql, [(int) $exam['id']]) as $a) {
                $day = date('Y-m-d', (int) $a['submitted']);
                if (($from !== '' && $day < $from) || ($to !== '' && $day > $to)) {
                    continue;
                }
                $answers = json_decode($a['answers'], true) ?: [];
                $right = 0;
                $qs = json_decode($a['questions'], true) ?: [];
                foreach ($qs as $n => $q) {
                    $has = array_key_exists($q['id'], $answers);
                    $given = $has ? $answers[$q['id']] : null;
                    $ok = $has && ($q['type'] === 'fill_blank' ? exam_text_answer_ok($given, $q['answer']) : (int) $given === (int) $q['answer']);
                    $right += $ok ? 1 : 0;
                    $rows[] = [$day, $a['name'], $a['email'], $n + 1, text_cut($q['text'], 100), $has ? report_answer_text($q, $given) : '–',
                               report_answer_text($q, $q['answer']), $has ? ($ok ? 'Right' : 'Wrong') : 'Not answered',
                               $ok ? fmt_num($q['marks'] ?? 1) : '0'];
                }
                if ($qs) {
                    $chart[] = [text_cut($a['name'], 30) . ' ' . substr($day, 5), round($right / count($qs) * 100)];
                }
            }
            return ['columns' => ['Date', 'Student', 'Email', 'No.', 'Question', 'Answer given', 'Right answer', 'Result', 'Marks'],
                    'rows' => $rows, 'chart' => $chart, 'exam' => $exam];
        case 'certificates':
            $rows = [];
            foreach (certs_visible(certs_all()) as $c) {
                $day = substr((string) $c['issued_on'], 0, 10);
                if (($from !== '' && $day < $from) || ($to !== '' && $day > $to)) {
                    continue;
                }
                $rows[] = [$c['code'], $c['name'], $c['email'], $c['title'], $c['course'], $c['score'] !== '' ? $c['score'] : $c['percent'],
                           $day, $c['revoked'] ? 'Cancelled' : 'Valid'];
            }
            return ['columns' => ['Code', 'Name', 'Email', 'Certificate', 'Exam / course', 'Score', 'Issued on', 'Status'], 'rows' => $rows, 'chart' => []];
        case 'payments':
            $rows = [];
            $chart = [];
            foreach (shop_orders_all() as $o) {
                $day = substr($o['created_at'], 0, 10);
                if (($from !== '' && $day < $from) || ($to !== '' && $day > $to)) {
                    continue;
                }
                $rows[] = [$day, shop_order_code($o['id']), $o['name'], $o['email'], $o['product_title'], shop_rupees($o['amount_paise']),
                           $o['utr'], SHOP_STATUSES[$o['status']] ?? $o['status'], substr($o['decided_at'], 0, 16)];
                if ($o['status'] === 'approved') {
                    $chart[substr($day, 0, 7)] = ($chart[substr($day, 0, 7)] ?? 0) + $o['amount_paise'] / 100;
                }
            }
            ksort($chart);
            return ['columns' => ['Date', 'Order', 'Buyer', 'Email', 'Item', 'Amount', 'UPI reference (UTR)', 'Status', 'Decided'],
                    'rows' => $rows, 'chart' => array_map(null, array_keys($chart), array_values($chart)), 'money' => true];
        case 'groups':
            $rows = [];
            $chart = [];
            foreach (groups_all() as $g) {
                $members = array_flip($g['members']);
                $rs = array_values(array_filter($results, function ($r) use ($members) { return isset($members[strtolower($r['Email'])]); }));
                $rows[] = [$g['name'], count($g['members']), count($rs), $rs ? $num(report_avg($rs)) . '%' : '–', report_pass_rate($rs)];
                if ($rs) {
                    $chart[] = [$g['name'], report_avg($rs)];
                }
            }
            return ['columns' => ['Group', 'Members', 'Exams taken', 'Average', 'Passed'], 'rows' => $rows, 'chart' => $chart];
        case 'dates':
        default:
            $by = [];
            foreach ($results as $r) {
                $by[substr($r['Date'], 0, 10)][] = $r;
            }
            krsort($by);
            $rows = [];
            foreach ($by as $day => $rs) {
                $rows[] = [$day, count($rs), count(array_unique(array_column($rs, 'Email'))), $num(report_avg($rs)) . '%',
                           count(array_filter($rs, function ($r) { return $r['Result'] === 'Passed'; }))];
            }
            $chart = array_map(function ($row) { return [substr($row[0], 5), (float) $row[3]]; }, array_reverse(array_slice($rows, 0, 31)));
            return ['columns' => ['Day', 'Exams taken', 'Students', 'Average', 'Passed'], 'rows' => $rows, 'chart' => $chart];
    }
}

/* The dashboard's numbers: exams taken on each of the last 14 days, the average, the pass rate, the best students. */
function dashboard_stats($settings) {
    $results = results_visible(results_all());   // a teacher: their own exams' results (Exam Vault)
    $days = [];
    for ($i = 13; $i >= 0; $i--) {
        $days[date('Y-m-d', strtotime("-$i days"))] = 0;
    }
    foreach ($results as $r) {
        $d = substr($r['Date'], 0, 10);
        if (isset($days[$d])) {
            $days[$d]++;
        }
    }
    $by = [];
    foreach ($results as $r) {
        $by[strtolower($r['Email'])][] = $r;
    }
    $top = [];
    foreach ($by as $email => $rs) {
        $top[] = ['name' => $rs[0]['Name'], 'email' => $email, 'exams' => count($rs), 'avg' => report_avg($rs)];
    }
    usort($top, function ($a, $b) { return [$b['avg'], $b['exams']] <=> [$a['avg'], $a['exams']]; });
    return ['days' => $days, 'avg' => report_avg($results), 'pass' => report_pass_rate($results), 'top' => array_slice($top, 0, 5),
            'grade' => $results ? grade_for(report_avg($results), $settings) : ''];
}
