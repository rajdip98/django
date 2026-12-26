<?php
/*
 * The four portals: parents' accounts (parent.php), links that let teachers and parents set their
 * own password, the study library (books, notes and question banks the teachers upload as PDF),
 * the role permissions and add-ons the admin can change, question groups and saved instructions,
 * student ID numbers and the marksheet.
 */

require_once __DIR__ . '/school-store.php';   // cert-store.php, exam-store.php, contact-storage.php
require_once __DIR__ . '/shop-store.php';     // the private files folder and file streaming

const LIBRARY_KINDS = ['book' => 'Book', 'notes' => 'Notes', 'qbank' => 'Question bank'];
const LIBRARY_MAX_BYTES = 1073741824;          // 1 GB a PDF

/* The add-ons (ADDONS, site_addon) are in contact-storage.php: every page may ask whether one is on. */

/* ------------------------------------------------------------ password links ---- */

/* A link to set a password (one hour; only its fingerprint is kept) for a teacher ('site_staff') or a parent ('site_parents'). */
function account_reset_token($table, $email) {
    if (!in_array($table, ['site_staff', 'site_parents'], true)) {
        return null;
    }
    $token = store_id(24);
    return db_update($table, ['reset_hash' => hash('sha256', $token), 'reset_until' => time() + 3600],
                     ['email' => strtolower(trim((string) $email))]) ? $token : null;
}

function account_token_ok($table, $email, $token) {
    if (!in_array($table, ['site_staff', 'site_parents'], true) || $token === '') {
        return false;
    }
    $r = db_one("SELECT reset_hash, reset_until FROM $table WHERE email = ?", [strtolower(trim((string) $email))]);
    return $r && $r['reset_hash'] && (int) $r['reset_until'] >= time() && hash_equals((string) $r['reset_hash'], hash('sha256', $token));
}

function account_link_used($table, $email) {
    if (in_array($table, ['site_staff', 'site_parents'], true)) {
        db_update($table, ['reset_hash' => null, 'reset_until' => null], ['email' => strtolower(trim((string) $email))]);
    }
}

/* The link emailed to set a password: $page is admin.php (teachers) or parent.php (parents). */
function account_link_mail($settings, $page, $email, $token, $name, $first) {
    list($host) = form_site_host();
    $link = (cert_https() ? 'https' : 'http') . "://$host/$page?action=reset&email=" . rawurlencode($email) . '&token=' . $token;
    $site = form_one_line($settings['site_name'] ?? 'Student Cart Online', 80);
    $who = $page === 'parent.php' ? 'parent portal' : 'teacher’s panel';
    return form_mail($settings, $email, ($first ? 'Set your password' : 'Set a new password') . " – $site",
        'Hello' . ($name !== '' ? ' ' . $name : '') . ",\n\n" .
        ($first ? "Your sign-in for the $who of $site is ready. To choose your password, open this link within one hour:"
                : "To set a new password for the $who of $site, open this link within one hour:") .
        "\n\n$link\n\nIf you did not ask for this, ignore this email.\n");
}

/* The link that lets a student set a password (student.php?action=reset), by email. */
function student_link_mail($settings, $email, $token, $first) {
    list($host) = form_site_host();
    $link = (cert_https() ? 'https' : 'http') . "://$host/student.php?action=reset&email=" . rawurlencode($email) . '&token=' . $token;
    $site = form_one_line($settings['site_name'] ?? 'Student Cart Online', 80);
    return form_mail($settings, $email, ($first ? 'Your student account' : 'Set a new password') . " – $site",
        "Hello,\n\n" . ($first ? "Your student account on $site is ready. To choose your password, open this link within one hour:"
                                : "To set a new password for your student account on $site, open this link within one hour:") .
        "\n\n$link\n\nAfter that, log in at https://$host/login.html with this email address.\n");
}

/* ------------------------------------------------------------------ parents ---- */

function parent_from_row($r) {
    if (!$r) {
        return null;
    }
    return ['email' => $r['email'], 'name' => $r['name'], 'phone' => $r['phone'], 'password' => $r['password_hash'],
            'active' => (bool) $r['active'], 'created' => (string) $r['created_at'], 'last_login' => (string) ($r['last_login'] ?? '')];
}

function parent_get($email) {
    return parent_from_row(db_one('SELECT * FROM site_parents WHERE email = ?', [strtolower(trim((string) $email))]));
}

function parent_accounts() {
    $out = [];
    foreach (db_all('SELECT * FROM site_parents ORDER BY name, email') as $r) {
        $out[$r['email']] = parent_from_row($r);
    }
    return $out;
}

/* The students who gave this email as their parent's or guardian's. */
function parent_children($email) {
    $email = strtolower(trim((string) $email));
    return array_values(array_filter(students_all(), function ($s) use ($email) {
        return $email !== '' && strtolower(trim($s['guardian_email'])) === $email;
    }));
}

/*
 * Adds a parent ($new) or saves one. $f: email, name, phone, active. $password: '' makes no password yet
 * (they set it with the emailed link). Returns '' or what is wrong.
 */
function parent_save($f, $password = '', $new = true) {
    $email = school_clean_email($f['email'] ?? '');
    $name = form_one_line($f['name'] ?? '', 150);
    if ($email === '') {
        return 'Please give the parent’s email address.';
    }
    if ($password !== '' && strlen($password) < 8) {
        return 'The password must have at least 8 characters.';
    }
    $row = ['name' => $name, 'phone' => form_one_line($f['phone'] ?? '', 40), 'active' => !isset($f['active']) || $f['active'] ? 1 : 0];
    if (!$new) {
        return db_update('site_parents', $row, ['email' => $email]) || parent_get($email) ? '' : 'That parent is no longer in the list.';
    }
    try {
        db_insert('site_parents', $row + ['email' => $email, 'password_hash' => $password !== '' ? password_hash($password, PASSWORD_DEFAULT) : '',
                                          'created_at' => db_now(), 'last_login' => null, 'reset_hash' => null, 'reset_until' => null]);
    } catch (PDOException $e) {
        if (db_is_duplicate($e)) {
            return 'A parent with this email is already in the list.';
        }
        throw $e;
    }
    return '';
}

function parent_set_password($email, $password) {
    return strlen((string) $password) >= 8 &&
           db_update('site_parents', ['password_hash' => password_hash($password, PASSWORD_DEFAULT), 'reset_hash' => null, 'reset_until' => null],
                     ['email' => strtolower(trim((string) $email))]) > 0;
}

function parent_delete($email) {
    return db_run('DELETE FROM site_parents WHERE email = ?', [strtolower(trim((string) $email))])->rowCount() > 0;
}

function parent_check_password($email, $password) {
    $p = parent_get($email);
    if (!$p || !$p['active'] || $password === '' || $p['password'] === '' || !password_verify($password, $p['password'])) {
        return null;
    }
    db_update('site_parents', ['last_login' => db_now()], ['email' => $p['email']]);
    return $p;
}

/*
 * A parent who asks for a sign-in: an account is made by itself when a student gave this email as the
 * guardian's (so only that email's owner, who gets the link, can set the password). Returns the account or null.
 */
function parent_account_for($email) {
    $email = school_clean_email($email);
    if ($email === '') {
        return null;
    }
    $p = parent_get($email);
    if (!$p && ($kids = parent_children($email))) {
        parent_save(['email' => $email, 'name' => '', 'active' => true], '', true);
        $p = parent_get($email);
    }
    return $p && $p['active'] ? $p : null;
}

/* --------------------------------------------------------- roles and staff ---- */

/* What each role may use: the admin's choice (Administrator → Permission), or the usual. */
function role_perms() {
    $out = [];
    foreach (STAFF_ROLES as $k => $r) {
        $out[$k] = $r[1];
    }
    $saved = json_decode((string) db_meta('role_perms'), true);
    if (is_array($saved)) {
        foreach ($saved as $k => $perms) {
            if (isset($out[$k]) && is_array($perms)) {
                $out[$k] = array_values(array_intersect($perms, array_keys(STAFF_SECTIONS)));
            }
        }
    }
    return $out;
}

function role_perms_save($perms, $applyToStaff) {
    $clean = [];
    foreach (STAFF_ROLES as $k => $r) {
        $clean[$k] = array_values(array_intersect((array) ($perms[$k] ?? []), array_keys(STAFF_SECTIONS)));
    }
    db_meta_set('role_perms', json_encode($clean));
    $changed = 0;
    if ($applyToStaff) {
        foreach (staff_all() as $s) {
            if ($s['role'] !== 'admin') {
                $changed += db_update('site_staff', ['permissions' => implode(',', $clean[$s['role']])], ['email' => $s['email']]);
            }
        }
    }
    return $changed;
}

/* -------------------------------------------------------------- the library ---- */

function library_from_row($r) {
    return ['id' => $r['id'], 'kind' => isset(LIBRARY_KINDS[$r['kind']]) ? $r['kind'] : 'notes', 'title' => $r['title'],
            'subject' => $r['subject'], 'class_level' => $r['class_level'], 'description' => $r['description'],
            'file_name' => $r['file_name'], 'file_path' => $r['file_path'], 'file_size' => (int) $r['file_size'],
            'uploaded_by' => $r['uploaded_by'], 'downloads' => (int) $r['downloads'], 'published' => (bool) $r['published'],
            'created' => (string) $r['created_at'], 'owner' => strtolower((string) ($r['owner'] ?? ''))];
}

/* A library PDF the signed-in person may change (their own; the admin: any), or null. */
function library_get_mine($id) {
    $item = is_scalar($id) ? library_get((string) $id) : null;
    return $item && owner_visible($item['owner']) ? $item : null;
}

function library_all($publishedOnly = false) {
    return array_map('library_from_row', db_all('SELECT * FROM site_library' . ($publishedOnly ? ' WHERE published = 1' : '') .
                                                ' ORDER BY created_at DESC, id'));
}

function library_get($id) {
    $r = db_one('SELECT * FROM site_library WHERE id = ?', [(string) $id]);
    return $r ? library_from_row($r) : null;
}

/* Saves a library item (new when $f['id'] is empty). A new one needs its file. Returns [id, ''] or [null, why]. */
function library_save($f, $by) {
    $title = form_one_line($f['title'] ?? '', 200);
    if ($title === '') {
        return [null, 'Please give the PDF a title.'];
    }
    $row = ['kind' => isset(LIBRARY_KINDS[$f['kind'] ?? '']) ? $f['kind'] : 'notes', 'title' => $title,
            'subject' => form_one_line($f['subject'] ?? '', 100), 'class_level' => form_one_line($f['class_level'] ?? '', 20),
            'description' => text_cut(str_replace("\r", '', (string) ($f['description'] ?? '')), 2000),
            'published' => !empty($f['published']) ? 1 : 0];
    $id = (string) ($f['id'] ?? '');
    if (!empty($f['file_path'])) {
        $row += ['file_name' => shop_clean_file_name($f['file_name'] ?? 'book.pdf'), 'file_path' => (string) $f['file_path'],
                 'file_size' => (int) ($f['file_size'] ?? 0)];
    }
    if ($id !== '') {
        $old = library_get_mine($id);           // a teacher changes only the PDFs they uploaded
        if (!$old) {
            return [null, 'That PDF is no longer in the library.'];
        }
        db_update('site_library', $row, ['id' => $id]);
        if (!empty($f['file_path']) && $old['file_path'] !== $f['file_path'] && ($path = shop_path('files', $old['file_path']))) {
            @unlink($path);
        }
        return [$id, ''];
    }
    if (empty($f['file_path'])) {
        return [null, 'Please choose the PDF.'];
    }
    $id = store_id(10);
    db_insert('site_library', $row + ['id' => $id, 'uploaded_by' => form_one_line($by, 191), 'downloads' => 0, 'created_at' => db_now(),
                                      'owner' => exam_viewer() ?? '']);
    return [$id, ''];
}

function library_delete($id) {
    $item = library_get_mine($id);
    if (!$item) {
        return false;
    }
    db_run('DELETE FROM site_library WHERE id = ?', [$item['id']]);
    if ($path = shop_path('files', $item['file_path'])) {
        @unlink($path);
    }
    return true;
}

/* Whether a file is a PDF (by its first bytes). */
function library_is_pdf($path) {
    return $path && strncmp((string) @file_get_contents($path, false, null, 0, 5), '%PDF-', 5) === 0;
}

/* --------------------------------------------- question groups, instructions ---- */

/* The question groups (topics): the admin's list and every topic the questions have, with counts. [name => [count, levels]] */
function question_groups() {
    $out = [];
    foreach ((array) json_decode((string) db_meta('question_groups'), true) as $g) {
        if (is_string($g) && $g !== '') {
            $out[$g] = ['count' => 0, 'levels' => []];
        }
    }
    foreach (exams_visible() as $e) {        // a teacher counts only their own exams' questions (Exam Vault)
        foreach ($e['questions'] as $q) {
            $t = trim((string) ($q['topic'] ?? ''));
            if ($t === '') {
                continue;
            }
            $out[$t] = $out[$t] ?? ['count' => 0, 'levels' => []];
            $out[$t]['count']++;
            $lv = $q['level'] ?? '';
            if ($lv !== '') {
                $out[$t]['levels'][$lv] = ($out[$t]['levels'][$lv] ?? 0) + 1;
            }
        }
    }
    uksort($out, 'strnatcasecmp');
    return $out;
}

function question_groups_list_save($names) {
    $names = array_values(array_unique(array_filter(array_map(function ($n) { return form_one_line($n, 100); }, $names), 'strlen')));
    db_meta_set('question_groups', json_encode($names));
}

/* Renames a topic in every question that has it (and in the list). Returns how many questions changed. */
function question_group_rename($old, $new) {
    $new = form_one_line($new, 100);
    $n = 0;
    foreach (exams_visible() as $e) {        // a teacher changes only their own exams (Exam Vault)
        $hit = false;
        foreach ($e['questions'] as $q) {
            $hit = $hit || ($q['topic'] ?? '') === $old;
        }
        if ($hit) {
            exam_change($e['id'], function ($exam) use ($old, $new, &$n) {
                foreach ($exam['questions'] as &$q) {
                    if (($q['topic'] ?? '') === $old) {
                        $q['topic'] = $new;
                        $n++;
                    }
                }
                unset($q);
                return $exam;
            });
        }
    }
    $list = (array) json_decode((string) db_meta('question_groups'), true);
    if (exam_viewer() !== null) {            // a teacher: the other teachers' exams keep the old name, so the list keeps it too
        if ($new !== '' && !in_array($new, $list, true)) {
            $list[] = $new;
            question_groups_list_save($list);
        }
        return $n;
    }
    $list = array_map(function ($g) use ($old, $new) { return $g === $old ? $new : $g; }, $list);
    question_groups_list_save($new === '' ? array_diff($list, ['']) : $list);
    return $n;
}

/* Saved instructions for exams: [[id, title, text], …] */
function instructions_all() {
    $list = json_decode((string) db_meta('instructions'), true);
    return is_array($list) ? array_values(array_filter($list, function ($i) { return isset($i['id'], $i['title'], $i['text']); })) : [];
}

function instructions_save($list) {
    db_meta_set('instructions', json_encode(array_values($list)));
}

/* Marks for Easy, Medium and Hard (Online exam → Question level). */
function level_marks($settings) {
    $parts = array_map('intval', explode(',', (string) ($settings['level_marks'] ?? '')));
    $out = LEVEL_MARKS;
    foreach (array_keys(LEVEL_MARKS) as $i => $k) {
        if (isset($parts[$i]) && $parts[$i] >= 1 && $parts[$i] <= 10) {
            $out[$k] = $parts[$i];
        }
    }
    return $out;
}

/* ---------------------------------------------------- ID numbers, marksheet ---- */

/* A student's ID number for the ID card and marksheet (the same every time, from the email). */
function student_id_code($email) {
    return 'SCO-' . strtoupper(substr(base_convert(substr(hash('sha256', strtolower(trim((string) $email))), 0, 12), 16, 36), 0, 6));
}

/* The student's ID number (ID card, marksheet): made from the email, and kept as it was when the email changes. */
function student_id_of($student) {
    $kept = (string) ($student['id_code'] ?? '');
    return $kept !== '' ? $kept : student_id_code($student['email'] ?? '');
}

/* A student's marksheet: every finished exam with marks, percentage, grade and result, and the totals. */
function marksheet_for($student, $settings) {
    $rows = array_reverse(results_for($student['email']));
    $exams = exams_all();
    $out = [];
    $score = $total = 0;
    foreach ($rows as $r) {
        $e = $exams[(int) $r['Exam ID']] ?? null;
        $out[] = ['date' => substr($r['Date'], 0, 10), 'exam' => $r['Exam'], 'subject' => $e['subject'] ?? '',
                  'score' => (float) $r['Score'], 'total' => (float) $r['Out of'], 'percent' => (float) $r['Percent'],
                  'grade' => grade_for((float) $r['Percent'], $settings), 'result' => $r['Result'], 'attempt' => $r['Attempt']];
        $score += (float) $r['Score'];
        $total += (float) $r['Out of'];
    }
    $percent = $total > 0 ? round($score * 100 / $total, 1) : 0;
    return ['rows' => $out, 'score' => $score, 'total' => $total, 'percent' => $percent,
            'grade' => $out ? grade_for($percent, $settings) : '', 'passed' => count(array_filter($out, function ($r) { return $r['result'] === 'Passed'; }))];
}

/* ------------------------------------------------------- sign-ins, peeked ---- */

/*
 * Reads another sign-in's session (sco_student, sco_parent or sco_admin) without changing it, for a page any of
 * them may open (the marksheet). Returns its data, or [] when there is none. The session is closed again after.
 */
function portal_session_peek($name) {
    if (empty($_COOKIE[$name]) || !preg_match('/^[A-Za-z0-9,\-]{20,128}$/', (string) $_COOKIE[$name])) {
        return [];
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    session_name($name);
    session_id((string) $_COOKIE[$name]);
    @session_start(['read_and_close' => true, 'use_cookies' => 0]);   // reads only: sends no cookie (that would drop its HttpOnly)
    $data = is_array($_SESSION ?? null) ? $_SESSION : [];
    $_SESSION = [];
    @session_id('');                                   // the next session_start() reads its own cookie again
    return $data;
}

