<?php
/*
 * Admin pages for running the school (used by admin.php):
 *   School      – classes, sections and subjects; students by class; groups of students; parents
 *   Teachers    – staff who sign in with their email, and what each may use (the owner only)
 *   Notices     – the notice board and events (notices.php shows them; students see theirs in My account)
 *   Inbox       – messages to students (all, a class, a group or one), in My account and by email
 *   Reports     – six reports, each with a chart, printing and a spreadsheet (CSV)
 * and the role-wise permissions every admin page goes through.
 */

require_once __DIR__ . '/portal-store.php';    // school-store.php and the portals' data
require_once __DIR__ . '/admin-portal.php';    // the side menu and its pages
require_once __DIR__ . '/admin-security.php';  // Security (two-step sign-in): the main admin only
require_once __DIR__ . '/admin-vault.php';     // Exam Vault: its actions are for everyone signed in
require_once __DIR__ . '/admin-share.php';     // shared exams: their actions belong to Exams
require_once __DIR__ . '/admin-earn.php';      // teacher earnings: each teacher's own, and the admins' payouts

const ADMIN_SCHOOL_VIEWS = ['school', 'teachers', 'notices', 'inbox', 'reports'];

/* ------------------------------------------------------------- permissions ---- */

/* The part of the admin a page belongs to ('' = everyone signed in; 'owner' = the owner only). */
function admin_view_section($view) {
    return [
        'overview' => '', 'exams' => 'exams', 'exam' => 'exams', 'results' => 'results', 'result' => 'results',
        'reports' => 'reports', 'certificates' => 'certificates', 'shop' => 'shop', 'courses' => 'shop', 'messages' => 'messages',
        'registrations' => 'students', 'school' => 'students', 'notices' => 'notices', 'inbox' => 'inbox',
        'teachers' => 'directory', 'wallet' => 'shop', 'security' => 'main', 'vault' => '',
        'shared' => 'exams', 'earnings' => '', 'payouts' => 'owner', 'timing' => 'results', 'timing_one' => 'results',
    ][$view] ?? admin_portal_view_section($view);
}

/* The part of the admin an action belongs to. An action not listed here is for the owner only. */
function admin_action_section($action, $post) {
    static $map = null;
    if ($map === null) {
        $map = ['logout' => ''];
        foreach (['exam_save', 'exam_publish', 'exam_delete', 'q_add', 'q_save', 'q_delete', 'q_delete_all', 'import_text', 'upload_chunk',
                  'import_ai', 'answers_ai', 'answers_text', 'q_marks_by_level', 'save_grades'] as $a) {
            $map[$a] = 'exams';
        }
        $map['result_delete'] = 'results';
        foreach (['cert_create', 'cert_from_result', 'cert_exam_passed', 'cert_email', 'cert_revoke', 'cert_restore', 'cert_reword',
                  'cert_delete', 'cert_settings'] as $a) {
            $map[$a] = 'certificates';
        }
        foreach (['reply_ai', 'reply_ai_waiting', 'reply_send', 'reply_discard', 'answered', 'waiting'] as $a) {
            $map[$a] = 'messages';
        }
        foreach (['shop_chunk', 'shop_product_save', 'shop_product_remove', 'shop_product_sale', 'shop_test_mail', 'shop_resend',
                  'shop_approve', 'shop_reject', 'shop_payment', 'wallet_adjust', 'gw_sync'] as $a) {
            $map[$a] = 'shop';
        }
        foreach (['student_password', 'school_item_add', 'school_item_delete', 'student_class', 'group_save', 'group_delete', 'group_add',
                  'group_add_class', 'group_remove', 'parent_report', 'parents_report'] as $a) {
            $map[$a] = 'students';
        }
        foreach (['notice_save', 'notice_delete'] as $a) {
            $map[$a] = 'notices';
        }
        foreach (['inbox_send', 'inbox_delete'] as $a) {
            $map[$a] = 'inbox';
        }
        foreach (ADMIN_SECURITY_ACTIONS as $a) {
            $map[$a] = 'main';                       // Security: the main admin only, not even a System admin
        }
        $map['me_forget'] = '';                      // anyone may forget their own trusted browsers
        foreach (ADMIN_VAULT_ACTIONS as $a) {
            $map[$a] = '';                           // Exam Vault: everyone looks after their own vault password
        }
        $map['vault_clear'] = 'owner';               // clearing a teacher's: the main admin and System admins
        $map['exam_owner'] = 'owner';                // handing an exam to a teacher: the same
        foreach (ADMIN_SHARE_ACTIONS as $a) {
            $map[$a] = 'exams';                      // sharing: teachers who make exams (each only with their own exams, share-store.php)
        }
        foreach (ADMIN_SHARE_ADMIN_ACTIONS as $a) {
            $map[$a] = 'owner';                      // locking exams: the main admin and System admins
        }
        foreach (ADMIN_EARN_TEACHER_ACTIONS as $a) {
            $map[$a] = '';                           // every teacher looks after their own earnings and payouts
        }
        foreach (ADMIN_EARN_ADMIN_ACTIONS as $a) {
            $map[$a] = 'owner';                      // approving and paying payouts, the teacher's share: the admins
        }
    }
    if ($action === 'delete') {
        return ($post['kind'] ?? '') === 'messages' ? 'messages' : 'students';
    }
    if ($action === 'shop_refund') {                 // money back into the wallet: Shop; to the bank (real money leaves): the owner
        return ($post['to'] ?? '') === 'wallet' ? 'shop' : 'owner';
    }
    return $map[$action] ?? admin_portal_action_section($action) ?? 'owner';
}

/* Whether the person signed in may use that part: the owner may use everything. */
function admin_can($section) {
    $staff = $GLOBALS['admin_staff'] ?? null;
    if ($section === 'tmadmin' || $section === 'tmteacher') {   // Teacher Enterprise's admin console / teacher space (admin-tm.php)
        return admin_tm_can($section, $staff);
    }
    if ($section === 'earnmenu') {          // "My earnings" in the menu: every teacher (the main admin keeps the rest of the fees: no wallet)
        return (bool) $staff && site_addon('earnings');
    }
    if (!$staff) {
        return true;
    }
    if ($section === 'main') {
        return false;                       // the main admin's own security settings
    }
    if ($section === 'vaultmenu') {         // the Exam Vault in the menu: for those who make exams or see results and reports
        return $staff['role'] === 'admin' || (bool) array_intersect(['exams', 'results', 'reports'], $staff['permissions']);
    }
    if ($staff['role'] === 'admin') {
        return true;                        // a System admin may do everything, like the owner
    }
    if ($section === 'directory' && array_intersect(['students', 'directory'], $staff['permissions'])) {
        return true;
    }
    return $section === '' || ($section !== 'owner' && in_array($section, $staff['permissions'], true));
}

/* Who is signed in, for messages and notices: the teacher's name, or the website's name. */
function admin_sender_name($settings) {
    $staff = $GLOBALS['admin_staff'] ?? null;
    return $staff ? $staff['name'] : (form_one_line($settings['site_name'] ?? '', 80) ?: 'Student Cart Online');
}

/* ------------------------------------------------------------------ titles ---- */

function admin_school_titles() {
    return [
        'school' => ['School', 'Classes, sections and subjects; students by class; groups of students; and parents.'],
        'teachers' => ['Teachers', 'Teachers and other staff sign in at admin.html with their email and password, and see only the parts you allow.'],
        'notices' => ['Notice board & events', 'Notices, events, holidays and exam dates. Everyone sees them on the Notices page; students also see them in My account.'],
        'inbox' => ['Message students', 'Send a message to all students, a class, a group or one student. They read it in My account, and get it by email.'],
        'reports' => ['Reports', 'Reports on exams, students, classes, questions, answers, groups, days, certificates and payments. Print them or download them as a spreadsheet.'],
    ];
}

/* ------------------------------------------------------------------ actions ---- */

function admin_school_post($action, $settings) {
    switch ($action) {
        case 'school_item_add':
        case 'school_item_delete':
            $kind = (string) ($_POST['kind'] ?? '');
            $name = (string) ($_POST['name'] ?? '');
            $ok = school_item_change($kind, $name, $action === 'school_item_add');
            admin_flash($ok ? ($action === 'school_item_add' ? '“' . form_one_line($name, 100) . '” was added.' : '“' . form_one_line($name, 100) . '” was removed from the list.')
                            : ($action === 'school_item_add' ? 'Nothing was added: the name is empty or already in the list.' : 'That name was not in the list.'));
            admin_redirect(['view' => 'school', '#' => 'lists']);
        case 'student_class':
            $ok = student_set_class((string) ($_POST['email'] ?? ''), (string) ($_POST['class_level'] ?? ''), (string) ($_POST['section'] ?? ''));
            admin_flash($ok ? 'Saved: ' . form_one_line($_POST['email'] ?? '', 191) . ' is in class ' . form_one_line($_POST['class_level'] ?? '', 20) .
                              (trim((string) ($_POST['section'] ?? '')) !== '' ? ', section ' . form_one_line($_POST['section'], 40) : '') . '.'
                            : 'That student account no longer exists.');
            admin_redirect(['view' => 'school', 'class' => $_POST['filter_class'] ?? '', '#' => 'students']);
        case 'group_save':
            $id = group_save((int) ($_POST['group'] ?? 0), (string) ($_POST['name'] ?? ''), (string) ($_POST['note'] ?? ''));
            admin_flash($id ? 'The group “' . form_one_line($_POST['name'] ?? '', 100) . '” was saved. Add its students below.' : 'Please give the group a name.');
            admin_redirect(['view' => 'school', '#' => $id ? 'group-' . $id : 'groups']);
        case 'group_delete':
            $ok = group_delete((int) ($_POST['group'] ?? 0));
            admin_flash($ok ? 'The group was deleted (its students keep their accounts).' : 'That group was already gone.');
            admin_redirect(['view' => 'school', '#' => 'groups']);
        case 'group_add':
            $id = (int) ($_POST['group'] ?? 0);
            $emails = preg_split('/[\s,;]+/', (string) ($_POST['emails'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
            $emails = array_merge($emails, (array) ($_POST['pick'] ?? []));
            list($added, $unknown) = group_add_members($id, $emails);
            admin_flash("$added student(s) added to the group." . ($unknown ? ' Not student accounts (they need to register first): ' . implode(', ', array_slice($unknown, 0, 10)) . '.' : ''));
            admin_redirect(['view' => 'school', '#' => 'group-' . $id]);
        case 'group_add_class':
            $id = (int) ($_POST['group'] ?? 0);
            $emails = array_column(inbox_recipients('class', (string) ($_POST['class_value'] ?? '')), 'email');
            list($added) = group_add_members($id, $emails);
            admin_flash("$added student(s) of " . inbox_to_text('class', (string) ($_POST['class_value'] ?? '')) . ' added to the group.');
            admin_redirect(['view' => 'school', '#' => 'group-' . $id]);
        case 'group_remove':
            $id = (int) ($_POST['group'] ?? 0);
            group_remove_member($id, (string) ($_POST['email'] ?? ''));
            admin_flash('Taken out of the group.');
            admin_redirect(['view' => 'school', '#' => 'group-' . $id]);
        case 'parent_report':
        case 'parents_report':
            $parents = parents_all();
            if ($action === 'parent_report') {
                $one = strtolower((string) ($_POST['parent'] ?? ''));
                $parents = isset($parents[$one]) ? [$one => $parents[$one]] : [];
            }
            $sent = 0;
            @set_time_limit(300);
            $site = form_one_line($settings['site_name'] ?? 'Student Cart Online', 80);
            foreach ($parents as $p) {
                list($text) = parent_report($settings, $p);
                $sent += form_mail($settings, $p['email'], 'Exam results – ' . $site, $text) ? 1 : 0;
            }
            admin_flash($parents ? "$sent of " . count($parents) . ' parent(s) were emailed their child’s results.' : 'No parent email to send to.');
            admin_redirect(['view' => 'school', '#' => 'parents']);

        case 'staff_add':
        case 'staff_save':
            $new = $action === 'staff_add';
            $backView = ($_POST['back_view'] ?? '') === 'admins' ? 'admins' : 'teachers';
            $password = trim((string) ($_POST['password'] ?? ''));
            $byLink = $new && $password === '' && !empty($_POST['send_email']);    // they choose their own password with an emailed link
            $made = $new && $password === '' && !$byLink;
            if ($made || $byLink) {
                $password = $byLink ? bin2hex(random_bytes(16)) : staff_new_password();
            }
            $f = ['email' => $_POST['email'] ?? '', 'name' => $_POST['name'] ?? '', 'phone' => $_POST['phone'] ?? '', 'subject' => $_POST['subject'] ?? '',
                  'role' => $_POST['role'] ?? 'teacher', 'permissions' => (array) ($_POST['perm'] ?? []), 'active' => empty($_POST['off'])];
            $problem = staff_save($f, $new ? $password : null, $new);
            if ($problem) {
                admin_flash($problem);
                admin_redirect(['view' => $backView]);
            }
            $email = school_clean_email($f['email']);
            $mailed = false;
            if ($byLink) {
                $token = account_reset_token('site_staff', $email);
                $sent = $token && account_link_mail($settings, 'admin.php', $email, $token, form_one_line($f['name'], 150), true);
                admin_flash(form_one_line($f['name'], 150) . ' was added. ' . ($sent ? 'We emailed ' . $email . ' a link to choose their own password (valid for one hour; “New password link” sends another).'
                                                                                   : 'The email could not be sent: use “New password” to make one for them.'));
                admin_redirect(['view' => $backView]);
            }
            if ($new && !empty($_POST['send_email'])) {
                $mailed = admin_staff_welcome($settings, $email, form_one_line($f['name'], 150), $password);
            }
            admin_flash($new ? form_one_line($f['name'], 150) . ' can now sign in at admin.html with ' . $email .
                               ($made ? ' and the password ' . $password . ' (write it down: it is not shown again).' : ' and the password you typed.') .
                               ($mailed ? ' The sign-in details were emailed to them.' : '')
                             : 'Saved.');
            admin_redirect(['view' => $backView]);
        case 'staff_link':
            $s = staff_get((string) ($_POST['email'] ?? ''));
            $token = $s ? account_reset_token('site_staff', $s['email']) : null;
            admin_flash($token && account_link_mail($settings, 'admin.php', $s['email'], $token, $s['name'], false)
                        ? 'We emailed ' . $s['email'] . ' a link to choose a new password (valid for one hour).' : 'The email could not be sent.');
            admin_redirect(['view' => ($_POST['back_view'] ?? '') === 'admins' ? 'admins' : 'teachers']);
        case 'staff_password':
            $email = (string) ($_POST['email'] ?? '');
            $password = staff_new_password();
            $ok = staff_set_password($email, $password);
            $mailed = $ok && !empty($_POST['send_email']) && ($s = staff_get($email)) && admin_staff_welcome($settings, $s['email'], $s['name'], $password);
            admin_flash($ok ? 'New password for ' . $email . ': ' . $password . ($mailed ? ' (emailed to them).' : ' (write it down: it is not shown again).')
                            : 'That teacher is no longer in the list.');
            admin_redirect(['view' => ($_POST['back_view'] ?? '') === 'admins' ? 'admins' : 'teachers']);
        case 'staff_delete':
            if (($GLOBALS['admin_staff']['email'] ?? '') === strtolower((string) ($_POST['email'] ?? ''))) {
                admin_flash('You cannot remove your own sign-in.');
                admin_redirect(['view' => 'admins']);
            }
            admin_flash(staff_delete((string) ($_POST['email'] ?? '')) ? 'Removed: they can no longer sign in.' : 'That person was already gone.');
            admin_redirect(['view' => ($_POST['back_view'] ?? '') === 'admins' ? 'admins' : 'teachers']);

        case 'notice_save':
            list($id, $why) = notice_save($_POST, admin_sender_name($settings));
            admin_flash($id ? (empty($_POST['id']) ? 'The notice is on the board.' : 'The notice was saved.') : $why);
            admin_redirect(['view' => 'notices']);
        case 'notice_delete':
            admin_flash(notice_delete((string) ($_POST['id'] ?? '')) ? 'The notice was taken off the board.' : 'That notice was already gone.');
            admin_redirect(['view' => 'notices']);

        case 'inbox_send':
            $kind = (string) ($_POST['to_kind'] ?? '');
            $value = ['class' => trim((string) ($_POST['to_class'] ?? '')) . (trim((string) ($_POST['to_section'] ?? '')) !== '' ? '|' . trim((string) $_POST['to_section']) : ''),
                      'group' => (string) ($_POST['to_group'] ?? ''), 'student' => (string) ($_POST['to_student'] ?? '')][$kind] ?? '';
            list($id, $n) = inbox_send($settings, admin_sender_name($settings), $kind, $value, (string) ($_POST['subject'] ?? ''),
                                       (string) ($_POST['body'] ?? ''), !empty($_POST['send_email']));
            if (!$id) {
                $_SESSION['inbox_form'] = array_intersect_key($_POST, array_flip(['to_kind', 'to_class', 'to_section', 'to_group', 'to_student', 'subject', 'body']));
            }
            admin_flash($id ? "Sent to $n student(s): they see it in My account" . (!empty($_POST['send_email']) ? ', and get it by email in a minute.' : '.') : $n);
            admin_redirect(['view' => 'inbox']);
        case 'inbox_delete':
            admin_flash(inbox_delete((string) ($_POST['id'] ?? '')) ? 'The message was deleted: students no longer see it.' : 'That message was already gone.');
            admin_redirect(['view' => 'inbox']);

        case 'q_marks_by_level':
            $id = (int) ($_POST['exam'] ?? 0);
            $changed = 0;
            $lm = level_marks($settings);
            exam_get_visible($id) && exam_change($id, function ($exam) use (&$changed, $lm) {   // Exam Vault: only their own exam
                foreach ($exam['questions'] as &$q) {
                    if (isset($lm[$q['level'] ?? ''])) {
                        $changed += (int) $q['marks'] !== $lm[$q['level']];
                        $q['marks'] = $lm[$q['level']];
                    }
                }
                unset($q);
                return $exam;
            });
            admin_flash("Marks set by level (Easy {$lm['easy']}, Medium {$lm['medium']}, Hard {$lm['hard']}): $changed question(s) changed. Questions without a level keep their marks.");
            admin_redirect(['view' => 'exam', 'id' => $id, '#' => 'questions']);
        case 'save_grades':
            $text = form_one_line($_POST['grade_scale'] ?? '', 300);
            $test = grade_scale(['grade_scale' => $text]);
            $settings['grade_scale'] = $text;
            $saved = tools_save_settings($settings);
            admin_flash(!$saved ? 'contact-settings.php could not be saved: check its permissions in cPanel → File Manager.'
                       : 'Saved. Grades: ' . implode(', ', array_map(function ($g) { return $g[0] . ' from ' . fmt_num($g[1]) . '%'; }, $test)) . '.');
            admin_redirect(['view' => 'exams', '#' => 'grades']);
    }
}

/* Emails a teacher how to sign in. */
function admin_staff_welcome($settings, $email, $name, $password) {
    list($host) = form_site_host();
    $site = form_one_line($settings['site_name'] ?? 'Student Cart Online', 80);
    $url = (cert_https() ? 'https://' : 'http://') . $host . '/admin.html';
    return form_mail($settings, $email, 'Your sign-in for ' . $site,
        "Dear $name,\n\nYou can now sign in to the $site admin:\n\n$url\n\nEmail: $email\nPassword: $password\n\n" .
        "Please keep the password safe. Ask the website owner for a new one if you forget it.\n\n$site\n");
}

/* The spreadsheet of a report (admin.php?download=report&report=…). */
function admin_report_download($settings) {
    $kinds = admin_report_kinds();
    $kind = isset($kinds[$_GET['report'] ?? '']) ? $_GET['report'] : 'exams';
    list($from, $to) = admin_report_dates();
    $r = report_build($kind, $settings, $from, $to, (int) ($_GET['exam'] ?? 0));
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="report-' . $kind . '-' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, $r['columns'], ',', '"', '\\');
    foreach ($r['rows'] as $row) {
        fputcsv($out, array_map('form_csv_safe', array_map('strval', $row)), ',', '"', '\\');
    }
    exit;
}

function admin_report_dates() {
    $ok = function ($d) { return preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d) && strtotime($d) ? (string) $d : ''; };
    return [$ok($_GET['from'] ?? ''), $ok($_GET['to'] ?? '')];
}

/* ------------------------------------------------------------------- pages ---- */

/* Bars, 0–100 (or counts, scaled to the largest): [[label, value], …]. */
function admin_bars($items, $suffix = '%', $max = null) {
    if (!$items) {
        return '';
    }
    $max = $max ?: max(1, max(array_map(function ($i) { return (float) $i[1]; }, $items)));
    $out = '<div class="admin-bars" role="img" aria-label="Chart">';
    foreach ($items as list($label, $value)) {
        $pct = max(0, min(100, (float) $value / $max * 100));
        $out .= '<div class="admin-bar"><span class="admin-bar-label" title="' . h($label) . '">' . h(text_cut($label, 28)) . '</span>' .
                '<span class="admin-bar-track"><span class="admin-bar-fill" style="width:' . round($pct, 1) . '%"></span></span>' .
                '<span class="admin-bar-value">' . h(fmt_num($value)) . $suffix . '</span></div>';
    }
    return $out . '</div>';
}

function admin_school_render($view, $csrf, $settings) {
    $form = function ($action, $fields, $button, $class = 'btn btn-ghost btn-sm', $confirm = '') use ($csrf) {
        $out = '<form method="post" action="admin.php" class="admin-inline"' . ($confirm !== '' ? ' data-confirm="' . h($confirm) . '"' : '') . '>' .
               '<input type="hidden" name="csrf" value="' . h($csrf) . '">';
        foreach ($fields as $k => $v) {
            $out .= '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">';
        }
        return $out . '<button class="' . h($class) . '" name="action" value="' . h($action) . '">' . $button . '</button></form>';
    };
    $items = school_items();
    if ($view === 'school') {
        admin_school_page($csrf, $settings, $items, $form);
    } elseif ($view === 'teachers') {
        admin_teachers_page($csrf, $form);
    } elseif ($view === 'notices') {
        admin_notices_page($csrf, $form);
    } elseif ($view === 'inbox') {
        admin_inbox_page($csrf, $items, $form);
    } else {
        admin_reports_page($settings);
    }
}

function admin_school_page($csrf, $settings, $items, $form) {
    $students = students_all();
    $groups = groups_all();
    $parents = parents_all();
    $filter = form_one_line($_GET['class'] ?? '', 20);
    $find = form_one_line($_GET['q'] ?? '', 100);
    $shown = array_filter($students, function ($s) use ($filter, $find) {
        return ($filter === '' || ($filter === '-' ? $s['class_level'] === '' : strcasecmp($s['class_level'], $filter) === 0)) &&
               ($find === '' || stripos($s['first_name'] . ' ' . $s['last_name'] . ' ' . $s['email'], $find) !== false);
    });
    uasort($shown, function ($a, $b) { return [$a['class_level'], $a['section'], $a['first_name']] <=> [$b['class_level'], $b['section'], $b['first_name']]; });
    $classOptions = function ($selected) use ($items) {
        $out = '<option value="">–</option>';
        foreach (array_unique(array_merge($items['class'], $selected !== '' ? [$selected] : [])) as $c) {
            $out .= '<option' . (strcasecmp($c, $selected) === 0 ? ' selected' : '') . '>' . h($c) . '</option>';
        }
        return $out;
    };
    $sectionOptions = function ($selected) use ($items) {
        $out = '<option value="">–</option>';
        foreach (array_unique(array_merge($items['section'], $selected !== '' ? [$selected] : [])) as $c) {
            $out .= '<option' . (strcasecmp($c, $selected) === 0 ? ' selected' : '') . '>' . h($c) . '</option>';
        }
        return $out;
    };
    ?>
        <nav class="admin-tabs" aria-label="On this page">
          <a href="#lists">Classes, sections &amp; subjects</a><a href="#students">Students by class</a>
          <a href="#groups">Groups (<?= count($groups) ?>)</a><a href="#parents">Parents (<?= count($parents) ?>)</a>
          <?php if (admin_can('owner')): ?><a href="admin.php?view=teachers">Teachers →</a><?php endif; ?>
        </nav>

        <div class="card admin-section" id="lists">
          <h2>Classes, sections &amp; subjects</h2>
          <p class="muted small">These lists fill the choices in the forms: a student’s class and section, an exam’s class and subject, and whom a message is for.</p>
          <div class="grid grid-3">
            <?php foreach (SCHOOL_KINDS as $kind => $label): ?>
            <div>
              <h3><?= h($label) ?></h3>
              <div class="admin-chips"><?php foreach ($items[$kind] as $name): ?>
                <div class="admin-chip"><?= h($name) ?><?= $form('school_item_delete', ['kind' => $kind, 'name' => $name], '×', 'admin-chip-x', 'Remove “' . $name . '” from the list?') ?></div>
              <?php endforeach; ?><?php if (!$items[$kind]): ?><span class="muted small">None yet.</span><?php endif; ?></div>
              <form method="post" action="admin.php" class="admin-add-row">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="kind" value="<?= $kind ?>">
                <label class="visually-hidden" for="add-<?= $kind ?>">New <?= $kind ?></label>
                <input type="text" id="add-<?= $kind ?>" name="name" maxlength="100" required placeholder="<?= ['class' => 'e.g. 9 or LKG', 'section' => 'e.g. D or Morning', 'subject' => 'e.g. Sanskrit'][$kind] ?>">
                <button class="btn btn-primary btn-sm" name="action" value="school_item_add">Add</button>
              </form>
            </div>
            <?php endforeach; ?>
          </div>
        </div>

        <div class="admin-section" id="students">
          <div class="admin-head"><h2>Students by class</h2>
            <a href="admin.php?view=inbox">✉️ Message students</a></div>
          <form method="get" action="admin.php" class="admin-filter">
            <input type="hidden" name="view" value="school">
            <div class="field"><label for="f-class">Class</label>
              <select id="f-class" name="class"><option value="">All classes</option><option value="-"<?= $filter === '-' ? ' selected' : '' ?>>No class</option>
                <?php foreach ($items['class'] as $c): ?><option<?= strcasecmp($c, $filter) === 0 ? ' selected' : '' ?>><?= h($c) ?></option><?php endforeach; ?></select></div>
            <div class="field"><label for="f-q">Name or email</label><input id="f-q" type="search" name="q" value="<?= h($find) ?>"></div>
            <button class="btn btn-ghost btn-sm">Show</button>
          </form>
          <?php if (!$shown): ?><p class="muted"><?= $students ? 'No student matches.' : 'No student accounts yet: students register on the website.' ?></p><?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>Student</th><th>Class and section</th><th>Groups</th><th>Parent</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody>
            <?php foreach (array_slice($shown, 0, 200) as $s): $inGroups = array_filter($groups, function ($g) use ($s) { return in_array(strtolower($s['email']), $g['members'], true); }); ?>
              <tr><td><strong><?= h(trim($s['first_name'] . ' ' . $s['last_name'])) ?></strong><br><span class="small muted"><?= h($s['email']) ?></span></td>
                <td><form method="post" action="admin.php" class="admin-class-form">
                  <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="email" value="<?= h($s['email']) ?>">
                  <input type="hidden" name="filter_class" value="<?= h($filter) ?>">
                  <label class="visually-hidden" for="c-<?= h(md5($s['email'])) ?>">Class</label>
                  <select id="c-<?= h(md5($s['email'])) ?>" name="class_level"><?= $classOptions($s['class_level']) ?></select>
                  <label class="visually-hidden" for="s-<?= h(md5($s['email'])) ?>">Section</label>
                  <select id="s-<?= h(md5($s['email'])) ?>" name="section"><?= $sectionOptions($s['section']) ?></select>
                  <button class="btn btn-ghost btn-sm" name="action" value="student_class">Save</button></form></td>
                <td><?php foreach ($inGroups as $g): ?><span class="tag"><?= h($g['name']) ?></span><?php endforeach; ?></td>
                <td class="small"><?= $s['guardian_email'] !== '' ? '<a href="mailto:' . h(rawurlencode($s['guardian_email'])) . '">' . h($s['guardian_email']) . '</a>' : '<span class="muted">–</span>' ?></td>
                <td class="admin-actions"><a class="btn btn-ghost btn-sm" href="admin.php?view=inbox&amp;to=<?= h(rawurlencode($s['email'])) ?>">Message</a>
                  <a class="btn btn-ghost btn-sm" href="admin.php?view=reports&amp;report=students&amp;q=<?= h(rawurlencode($s['email'])) ?>">Report</a></td></tr>
            <?php endforeach; ?>
            </tbody></table></div>
          <p class="muted small"><?= count($shown) ?> student(s)<?= count($shown) > 200 ? ', the first 200 shown: choose a class' : '' ?>.</p>
          <?php endif; ?>
        </div>

        <div class="admin-section" id="groups">
          <div class="admin-head"><h2>Student groups</h2></div>
          <p class="muted small">A group is any set of students: a batch, a coaching group, a house, the students of one teacher…
            An exam can be for some groups only (Exams → the exam’s settings), and a message can go to a group.</p>
          <div class="grid grid-2">
            <div class="card">
              <h3>New group</h3>
              <form method="post" action="admin.php">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                <div class="field"><label for="g-name">Name</label><input type="text" id="g-name" name="name" required maxlength="100" placeholder="Class 10 – Science batch"></div>
                <div class="field"><label for="g-note">Note (optional)</label><input type="text" id="g-note" name="note" maxlength="255" placeholder="Saturday classes, 4 pm"></div>
                <button class="btn btn-primary btn-sm" name="action" value="group_save">Create the group</button>
              </form>
            </div>
            <?php foreach ($groups as $g): ?>
            <div class="card" id="group-<?= (int) $g['id'] ?>">
              <div class="admin-head"><h3 style="margin:0"><?= h($g['name']) ?> <span class="tag"><?= count($g['members']) ?> student(s)</span></h3>
                <?= $form('group_delete', ['group' => $g['id']], 'Delete group', 'btn btn-ghost btn-sm admin-danger', 'Delete the group “' . $g['name'] . '”? Its students keep their accounts.') ?></div>
              <?php if ($g['note'] !== ''): ?><p class="small muted"><?= h($g['note']) ?></p><?php endif; ?>
              <div class="admin-chips"><?php foreach ($g['members'] as $m): $st = $students[$m] ?? null; ?>
                <div class="admin-chip"><?= h($st ? trim($st['first_name'] . ' ' . $st['last_name']) : $m) ?><?= $form('group_remove', ['group' => $g['id'], 'email' => $m], '×', 'admin-chip-x') ?></div>
              <?php endforeach; ?><?php if (!$g['members']): ?><span class="muted small">No students yet.</span><?php endif; ?></div>
              <details<?= $g['members'] ? '' : ' open' ?>><summary class="small">Add students</summary>
                <form method="post" action="admin.php" style="margin-top:10px">
                  <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="group" value="<?= (int) $g['id'] ?>">
                  <div class="field"><label for="ga-<?= (int) $g['id'] ?>">Their emails (one per line, or separated by commas)</label>
                    <textarea id="ga-<?= (int) $g['id'] ?>" name="emails" rows="3" placeholder="rina@example.com"></textarea></div>
                  <button class="btn btn-primary btn-sm" name="action" value="group_add">Add</button>
                </form>
                <form method="post" action="admin.php" class="admin-add-row" style="margin-top:10px">
                  <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="group" value="<?= (int) $g['id'] ?>">
                  <label for="gc-<?= (int) $g['id'] ?>" class="small">Or a whole class:</label>
                  <select id="gc-<?= (int) $g['id'] ?>" name="class_value"><?php foreach ($items['class'] as $c): ?><option value="<?= h($c) ?>">Class <?= h($c) ?></option>
                    <?php foreach ($items['section'] as $sec): ?><option value="<?= h($c . '|' . $sec) ?>">Class <?= h($c) ?> – <?= h($sec) ?></option><?php endforeach; ?><?php endforeach; ?></select>
                  <button class="btn btn-ghost btn-sm" name="action" value="group_add_class">Add the class</button>
                </form>
                <p class="small" style="margin:10px 0 0"><a href="admin.php?view=inbox&amp;group=<?= (int) $g['id'] ?>">✉️ Message this group</a> ·
                  <a href="admin.php?view=reports&amp;report=groups">Group report</a></p>
              </details>
            </div>
            <?php endforeach; ?>
          </div>
        </div>

        <div class="admin-section" id="parents">
          <div class="admin-head"><h2>Parents</h2>
            <?php if ($parents): ?><?= $form('parents_report', [], '📧 Email every parent their child’s results', 'btn btn-primary btn-sm', 'Email all ' . count($parents) . ' parent(s) the latest results of their children?') ?><?php endif; ?></div>
          <p class="muted small">The parent’s or guardian’s email that students give when they register.</p>
          <?php if (!$parents): ?><p class="muted">No parent emails yet.</p><?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>Parent</th><th>Children</th><th>Exams taken</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody><?php foreach ($parents as $p): $taken = 0; foreach ($p['children'] as $c) { $taken += count(results_for($c['email'])); } ?>
              <tr><td><a href="mailto:<?= h(rawurlencode($p['email'])) ?>"><?= h($p['email']) ?></a></td>
                <td><?php foreach ($p['children'] as $c): ?><div><?= h(trim($c['first_name'] . ' ' . $c['last_name'])) ?>
                  <span class="small muted"><?= $c['class_level'] !== '' ? 'class ' . h($c['class_level'] . ($c['section'] !== '' ? '-' . $c['section'] : '')) : '' ?></span></div><?php endforeach; ?></td>
                <td><?= $taken ?></td>
                <td class="admin-actions"><?= $form('parent_report', ['parent' => $p['email']], 'Email results') ?></td></tr>
            <?php endforeach; ?></tbody></table></div>
          <?php endif; ?>
        </div>
<?php
}

function admin_staff_perm_boxes($prefix, $selected) {
    $out = '<fieldset class="admin-fieldset"><legend>May use</legend><div class="admin-perms">';
    foreach (STAFF_SECTIONS as $key => $label) {
        $out .= '<label class="field-check"><input type="checkbox" name="perm[]" value="' . $key . '" data-perm="' . $key . '"' .
                (in_array($key, $selected, true) ? ' checked' : '') . '> ' . h($label) . '</label>';
    }
    return $out . '</div><p class="small muted" style="margin:6px 0 0">Settings, the website check and this Teachers page are for you only.</p></fieldset>';
}

function admin_teachers_page($csrf, $form) {
    $staff = array_values(array_filter(staff_all(), function ($s) { return $s['role'] !== 'admin'; }));   // System admins: their own page
    $perms = role_perms();
    $owner = admin_can('owner');
    $roles = function ($selected) use ($perms) {
        $out = '';
        foreach (STAFF_ROLES as $k => $r) {
            if ($k !== 'admin') {
                $out .= '<option value="' . $k . '" data-perms="' . h(implode(',', $perms[$k])) . '"' . ($k === $selected ? ' selected' : '') . '>' . h($r[0]) . '</option>';
            }
        }
        return $out;
    };
    ?>
        <?php if ($owner): ?>
        <div class="grid grid-2 admin-section">
          <div class="card">
            <h2>Add a teacher</h2>
            <form method="post" action="admin.php" data-staff-form>
              <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
              <div class="admin-form-row">
                <div class="field"><label for="t-name">Name</label><input type="text" id="t-name" name="name" required maxlength="150"></div>
                <div class="field"><label for="t-email">Email (they sign in with it)</label><input id="t-email" name="email" type="email" required maxlength="191"></div>
              </div>
              <div class="admin-form-row">
                <div class="field"><label for="t-phone">Phone (optional)</label><input type="text" id="t-phone" name="phone" maxlength="40"></div>
                <div class="field"><label for="t-subject">Subject (optional)</label><input type="text" id="t-subject" name="subject" maxlength="100" list="subjects"></div>
                <div class="field"><label for="t-role">Role</label><select id="t-role" name="role" data-role-select><?= $roles('teacher') ?></select></div>
              </div>
              <?= admin_staff_perm_boxes('new', $perms['teacher']) ?>
              <div class="field"><label for="t-pass">Password (optional)</label>
                <input id="t-pass" name="password" type="text" minlength="8" maxlength="100" autocomplete="off" placeholder="Leave empty: they choose it (emailed link)">
              </div>
              <div class="field field-check"><label><input type="checkbox" name="send_email" value="1" checked> Email them how to sign in (no password typed: a link to choose their own)</label></div>
              <button class="btn btn-primary" name="action" value="staff_add">Add the teacher</button>
            </form>
          </div>
          <div class="card">
            <h2>How it works</h2>
            <ul class="admin-list">
              <li>Teachers sign in at <a href="admin.html">admin.html</a>: they type their <strong>email</strong> and password.</li>
              <li>They see only the parts you tick. A <strong>Teacher</strong> can write exams, see results and reports, put notices up and message students.</li>
              <li>Messages and notices they write show their name.</li>
              <li>Turn a teacher off, or give a new password, at any time. Your own sign-in (the admin password) is not changed.</li>
              <li>Leave the password empty and tick the email box: they get a link to <strong>choose their own password</strong>.</li>
              <li>What each role may use by default: <a href="admin.php?view=permissions">Administrator → Permission</a>.</li>
            </ul>
          </div>
        </div>
        <?php endif; ?>
        <div class="admin-section">
          <div class="admin-head"><h2>Teachers and staff (<?= count($staff) ?>)</h2></div>
          <?php if (!$staff): ?><p class="muted">No teachers yet.</p><?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>Name</th><th>Role</th><?php if ($owner): ?><th>May use</th><th>Last sign-in</th><th><span class="visually-hidden">Actions</span></th><?php endif; ?></tr></thead>
            <tbody><?php foreach ($staff as $s): $mine = $owner || owner_visible($s['email']); // a teacher sees other teachers' names and subjects, not their email or phone ?>
              <tr><td><strong><?= h($s['name']) ?></strong> <?= $s['active'] ? '' : '<span class="tag tag-orange">Off</span>' ?>
                  <?php if ($mine): ?><br><span class="small"><a href="mailto:<?= h(rawurlencode($s['email'])) ?>"><?= h($s['email']) ?></a><?= $s['phone'] !== '' ? ' · ' . h($s['phone']) : '' ?></span><?php endif; ?>
                  <?= $s['subject'] !== '' ? '<br><span class="small muted">' . h($s['subject']) . '</span>' : '' ?></td>
                <td><?= h(STAFF_ROLES[$s['role']][0]) ?></td>
                <?php if ($owner): ?>
                <td><?php foreach ($s['permissions'] as $p): ?><span class="tag"><?= h(STAFF_SECTIONS[$p]) ?></span><?php endforeach; ?>
                  <?php if (!$s['permissions']): ?><span class="muted small">Nothing yet</span><?php endif; ?></td>
                <td class="small nowrap"><?= $s['last_login'] !== '' ? h($s['last_login']) : '<span class="muted">never</span>' ?></td>
                <?php endif; ?>
                <?php if ($owner): ?><td class="admin-actions">
                  <details><summary class="btn btn-ghost btn-sm">Edit</summary>
                    <form method="post" action="admin.php" data-staff-form style="margin-top:10px;min-width:280px">
                      <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="email" value="<?= h($s['email']) ?>">
                      <div class="field"><label>Name<input type="text" name="name" required maxlength="150" value="<?= h($s['name']) ?>"></label></div>
                      <div class="field"><label>Phone<input type="text" name="phone" maxlength="40" value="<?= h($s['phone']) ?>"></label></div>
                      <div class="field"><label>Subject<input type="text" name="subject" maxlength="100" value="<?= h($s['subject']) ?>"></label></div>
                      <div class="field"><label>Role<select name="role" data-role-select><?= $roles($s['role']) ?></select></label></div>
                      <?= admin_staff_perm_boxes($s['email'], $s['permissions']) ?>
                      <div class="field field-check"><label><input type="checkbox" name="off" value="1"<?= $s['active'] ? '' : ' checked' ?>> Turned off (cannot sign in)</label></div>
                      <button class="btn btn-primary btn-sm" name="action" value="staff_save">Save</button>
                    </form>
                  </details>
                  <?= $form('staff_password', ['email' => $s['email'], 'send_email' => '1'], 'New password', 'btn btn-ghost btn-sm', 'Make a new password for ' . $s['name'] . ' and email it to them? The old one stops working.') ?>
                  <?= $form('staff_link', ['email' => $s['email']], 'Password link', 'btn btn-ghost btn-sm', 'Email ' . $s['name'] . ' a link to choose a new password themselves?') ?>
                  <?= $form('staff_delete', ['email' => $s['email']], 'Remove', 'btn btn-ghost btn-sm admin-danger', 'Remove ' . $s['name'] . '? They can no longer sign in.') ?>
                </td><?php endif; ?></tr>
            <?php endforeach; ?></tbody></table></div>
          <?php endif; ?>
        </div>
        <datalist id="subjects"><?php foreach (school_items()['subject'] as $sub): ?><option value="<?= h($sub) ?>"></option><?php endforeach; ?></datalist>
<?php
}

function admin_notice_form($csrf, $n = null) {
    $id = $n['id'] ?? '';
    $f = $id !== '' ? 'n' . substr($id, 0, 8) : 'nn';
    ?>
            <form method="post" action="admin.php">
              <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><?php if ($id !== ''): ?><input type="hidden" name="id" value="<?= h($id) ?>"><?php endif; ?>
              <div class="admin-form-row">
                <div class="field"><label for="<?= $f ?>-kind">Kind</label><select id="<?= $f ?>-kind" name="kind"><?php foreach (NOTICE_KINDS as $k => $label): ?>
                  <option value="<?= $k ?>"<?= ($n['kind'] ?? 'notice') === $k ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select></div>
                <div class="field"><label for="<?= $f ?>-aud">Who sees it</label><select id="<?= $f ?>-aud" name="audience">
                  <option value="all">Everyone (Notices page)</option><option value="students"<?= ($n['audience'] ?? '') === 'students' ? ' selected' : '' ?>>Students only (My account)</option></select></div>
              </div>
              <div class="field"><label for="<?= $f ?>-title">Title</label><input type="text" id="<?= $f ?>-title" name="title" required maxlength="200" value="<?= h($n['title'] ?? '') ?>" placeholder="Unit test 2 starts on Monday"></div>
              <div class="admin-form-row">
                <div class="field"><label for="<?= $f ?>-date">Date (events, holidays, exam dates)</label><input id="<?= $f ?>-date" name="date" type="date" value="<?= h($n['date'] ?? '') ?>"></div>
                <div class="field"><label for="<?= $f ?>-time">Time (optional)</label><input id="<?= $f ?>-time" name="time" type="time" value="<?= h($n['time'] ?? '') ?>"></div>
                <div class="field"><label for="<?= $f ?>-place">Place (optional)</label><input type="text" id="<?= $f ?>-place" name="place" maxlength="200" value="<?= h($n['place'] ?? '') ?>" placeholder="Online / School hall"></div>
              </div>
              <div class="field"><label for="<?= $f ?>-body">Details</label><textarea id="<?= $f ?>-body" name="body" rows="4" maxlength="4000"><?= h($n['body'] ?? '') ?></textarea></div>
              <div class="field field-check"><label><input type="checkbox" name="pinned" value="1"<?= !empty($n['pinned']) ? ' checked' : '' ?>> 📌 Pin it at the top</label></div>
              <button class="btn btn-primary btn-sm" name="action" value="notice_save"><?= $id !== '' ? 'Save' : 'Put it on the board' ?></button>
            </form>
<?php
}

function admin_notices_page($csrf, $form) {
    $all = notices_all(true);
    $kind = isset(NOTICE_KINDS[$_GET['kind'] ?? '']) ? $_GET['kind'] : '';
    if ($kind !== '') {
        $all = array_values(array_filter($all, function ($n) use ($kind) { return $n['kind'] === $kind; }));
    }
    ?>
        <div class="grid grid-2 admin-section">
          <div class="card"><h2><?= $kind === 'event' ? 'New event' : ($kind === 'notice' ? 'New notice' : 'New notice or event') ?></h2><?php admin_notice_form($csrf, $kind !== '' ? ['kind' => $kind] : null); ?></div>
          <div class="card">
            <h2>Coming up</h2>
            <?php $up = notices_upcoming(true, 8); if (!$up): ?><p class="muted">Nothing with a date from today on.</p><?php else: ?>
            <ul class="admin-list"><?php foreach ($up as $n): ?>
              <li><strong><?= h(notice_when($n)) ?></strong> · <?= h($n['title']) ?> <span class="tag"><?= h(NOTICE_KINDS[$n['kind']]) ?></span></li><?php endforeach; ?></ul>
            <?php endif; ?>
            <p class="btn-row" style="margin-top:14px"><a class="btn btn-ghost btn-sm" href="notices.php" target="_blank" rel="noopener">See the Notices page</a></p>
          </div>
        </div>
        <div class="admin-section">
          <div class="admin-head"><h2><?= $kind !== '' ? h(NOTICE_KINDS[$kind]) . 's' : 'On the board' ?> (<?= count($all) ?>)</h2>
            <nav class="admin-tabs" style="margin:0" aria-label="Show"><a href="admin.php?view=notices"<?= $kind === '' ? ' aria-current="page"' : '' ?>>All</a><?php foreach (NOTICE_KINDS as $k => $label): ?><a href="admin.php?view=notices&amp;kind=<?= $k ?>"<?= $kind === $k ? ' aria-current="page"' : '' ?>><?= h($label) ?></a><?php endforeach; ?></nav></div>
          <?php if (!$all): ?><p class="muted">No notices yet.</p><?php endif; ?>
          <?php foreach ($all as $n): ?>
          <div class="card admin-notice">
            <div class="admin-head"><h3 style="margin:0"><?= $n['pinned'] ? '📌 ' : '' ?><?= h($n['title']) ?></h3>
              <span><span class="tag"><?= h(NOTICE_KINDS[$n['kind']]) ?></span><?= $n['audience'] === 'students' ? '<span class="tag tag-orange">Students only</span>' : '' ?></span></div>
            <p class="small muted" style="margin:4px 0 8px"><?= h(implode(' · ', array_filter([notice_when($n), $n['place'], 'by ' . $n['author'] . ', ' . substr($n['created'], 0, 10)]))) ?></p>
            <?php if ($n['body'] !== ''): ?><p style="margin:0 0 10px"><?= nl2br(h($n['body'])) ?></p><?php endif; ?>
            <?php if (owner_visible($n['owner'])): // a teacher changes only the notices they wrote (everyone sees the board) ?>
            <details><summary class="small">Edit</summary><?php admin_notice_form($csrf, $n); ?></details>
            <?= $form('notice_delete', ['id' => $n['id']], 'Take it off the board', 'btn btn-ghost btn-sm admin-danger', 'Take “' . $n['title'] . '” off the board?') ?>
            <?php endif; ?>
          </div>
          <?php endforeach; ?>
        </div>
<?php
}

function admin_inbox_page($csrf, $items, $form) {
    $groups = groups_all();
    $students = students_all();
    $old = $_SESSION['inbox_form'] ?? [];
    unset($_SESSION['inbox_form']);
    $to = school_clean_email($_GET['to'] ?? '');
    $kind = $old['to_kind'] ?? ($to !== '' ? 'student' : (isset($_GET['group']) ? 'group' : 'all'));
    $sent = inbox_all();
    ?>
        <div class="grid grid-2 admin-section">
          <div class="card">
            <h2>New message</h2>
            <form method="post" action="admin.php" data-inbox-form>
              <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
              <fieldset class="admin-fieldset"><legend>To</legend>
                <?php foreach (INBOX_KINDS as $k => $label): ?>
                <label class="field-check admin-radio"><input type="radio" name="to_kind" value="<?= $k ?>"<?= $kind === $k ? ' checked' : '' ?>> <?= h($label) ?></label>
                <?php endforeach; ?>
                <div class="admin-form-row" data-to="class">
                  <div class="field"><label for="i-class">Class</label><select id="i-class" name="to_class"><?php foreach ($items['class'] as $c): ?><option<?= ($old['to_class'] ?? '') === $c ? ' selected' : '' ?>><?= h($c) ?></option><?php endforeach; ?></select></div>
                  <div class="field"><label for="i-section">Section</label><select id="i-section" name="to_section"><option value="">All sections</option><?php foreach ($items['section'] as $c): ?><option<?= ($old['to_section'] ?? '') === $c ? ' selected' : '' ?>><?= h($c) ?></option><?php endforeach; ?></select></div>
                </div>
                <div class="field" data-to="group"><label for="i-group">Group</label><select id="i-group" name="to_group"><?php foreach ($groups as $g): ?>
                  <option value="<?= (int) $g['id'] ?>"<?= (int) ($old['to_group'] ?? ($_GET['group'] ?? 0)) === $g['id'] ? ' selected' : '' ?>><?= h($g['name']) ?> (<?= count($g['members']) ?>)</option><?php endforeach; ?></select>
                  <?php if (!$groups): ?><span class="small muted">No groups yet: make them in <a href="admin.php?view=school#groups">School → Groups</a>.</span><?php endif; ?></div>
                <div class="field" data-to="student"><label for="i-student">Student’s email</label>
                  <input id="i-student" name="to_student" type="email" list="student-emails" value="<?= h($old['to_student'] ?? $to) ?>"></div>
              </fieldset>
              <div class="field"><label for="i-subject">Subject</label><input type="text" id="i-subject" name="subject" required maxlength="200" value="<?= h($old['subject'] ?? '') ?>" placeholder="Homework for Monday"></div>
              <div class="field"><label for="i-body">Message</label><textarea id="i-body" name="body" required rows="6" maxlength="6000"><?= h($old['body'] ?? '') ?></textarea></div>
              <div class="field field-check"><label><input type="checkbox" name="send_email" value="1" checked> Also email it to each student (at the address they registered with)</label></div>
              <button class="btn btn-primary" name="action" value="inbox_send" data-busy="Sending…">Send</button>
            </form>
            <datalist id="student-emails"><?php foreach ($students as $s): ?><option value="<?= h($s['email']) ?>"><?= h(trim($s['first_name'] . ' ' . $s['last_name'])) ?></option><?php endforeach; ?></datalist>
          </div>
          <div class="card">
            <h2>How students read it</h2>
            <ul class="admin-list">
              <li>It shows at once in <strong>My account → Messages</strong>, with a red count until they open it.</li>
              <li>A message to a class or a group also reaches students who join it later.</li>
              <li>Here you see how many students read each message.</li>
              <li>Students can answer with “Reply”: their answer comes to <a href="admin.php?view=messages">Messages</a>.</li>
            </ul>
          </div>
        </div>
        <div class="admin-section">
          <div class="admin-head"><h2>Sent (<?= count($sent) ?>)</h2></div>
          <?php if (!$sent): ?><p class="muted">No messages sent yet.</p><?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>Date</th><th>To</th><th>Message</th><th>Read</th><th><span class="visually-hidden">Delete</span></th></tr></thead>
            <tbody><?php foreach ($sent as $m): ?>
              <tr><td class="nowrap small"><?= h($m['created_at']) ?><br><span class="muted">by <?= h($m['sender']) ?></span></td>
                <td><?= h($m['to_text']) ?><br><span class="small muted"><?= (int) $m['students'] ?> student(s)<?= $m['emailed'] ? ' · ' . (int) $m['emailed'] . ' emailed' : '' ?></span></td>
                <td class="admin-text"><strong><?= h($m['subject']) ?></strong><br><?= h(text_cut($m['body'], 300)) ?></td>
                <td class="nowrap"><?= (int) $m['reads'] ?> / <?= (int) $m['students'] ?></td>
                <td class="admin-actions"><?= $form('inbox_delete', ['id' => $m['id']], 'Delete', 'btn btn-ghost btn-sm admin-danger', 'Delete “' . $m['subject'] . '”? Students no longer see it.') ?></td></tr>
            <?php endforeach; ?></tbody></table></div>
          <?php endif; ?>
        </div>
<?php
}

/* The reports this person may see (the payment history needs the shop). */
function admin_report_kinds() {
    return array_filter(REPORTS, function ($k) { return $k !== 'payments' || admin_can('shop'); }, ARRAY_FILTER_USE_KEY);
}

function admin_reports_page($settings) {
    $kinds = admin_report_kinds();
    $kind = isset($kinds[$_GET['report'] ?? '']) ? $_GET['report'] : 'exams';
    $needExam = in_array($kind, ['questions', 'answers'], true);
    list($from, $to) = admin_report_dates();
    $examId = (int) ($_GET['exam'] ?? 0);
    $exams = exams_visible();          // Exam Vault: a teacher reports on their own exams
    if ($needExam && !$examId && $exams) {
        $examId = (int) array_key_first($exams);
    }
    $r = report_build($kind, $settings, $from, $to, $examId);
    $find = form_one_line($_GET['q'] ?? '', 100);
    $rows = $find === '' ? $r['rows'] : array_values(array_filter($r['rows'], function ($row) use ($find) { return stripos(implode(' ', $row), $find) !== false; }));
    $params = array_filter(['view' => 'reports', 'report' => $kind, 'from' => $from, 'to' => $to, 'exam' => $needExam ? $examId : '', 'q' => $find]);
    ?>
        <nav class="admin-tabs no-print" aria-label="Reports">
          <?php $i = 0; foreach ($kinds as $k => $info): $i++; ?><a href="<?= h(admin_url(array_filter(['view' => 'reports', 'report' => $k, 'from' => $from, 'to' => $to]))) ?>"<?= $k === $kind ? ' aria-current="page"' : '' ?>><?= $i ?>. <?= h($info[0]) ?></a><?php endforeach; ?>
        </nav>
        <div class="card admin-section">
          <div class="admin-head"><h2 style="margin:0"><?= h(REPORTS[$kind][0]) ?></h2>
            <span class="btn-row no-print"><button type="button" class="btn btn-ghost btn-sm" data-print>🖨️ Print</button>
              <a class="btn btn-ghost btn-sm" href="<?= h(admin_url(['download' => 'report'] + $params)) ?>">⬇ Spreadsheet (CSV)</a></span></div>
          <p class="muted small"><?= h(REPORTS[$kind][1]) ?><?= $from !== '' || $to !== '' ? ' From ' . h($from ?: 'the start') . ' to ' . h($to ?: 'today') . '.' : '' ?></p>
          <form method="get" action="admin.php" class="admin-filter no-print">
            <input type="hidden" name="view" value="reports"><input type="hidden" name="report" value="<?= h($kind) ?>">
            <?php if ($needExam): ?>
            <div class="field"><label for="r-exam">Exam</label><select id="r-exam" name="exam"><?php foreach ($exams as $e): ?>
              <option value="<?= (int) $e['id'] ?>"<?= (int) $e['id'] === $examId ? ' selected' : '' ?>><?= h($e['title']) ?></option><?php endforeach; ?></select></div>
            <?php endif; ?>
            <div class="field"><label for="r-from">From</label><input id="r-from" type="date" name="from" value="<?= h($from) ?>"></div>
            <div class="field"><label for="r-to">To</label><input id="r-to" type="date" name="to" value="<?= h($to) ?>"></div>
            <div class="field"><label for="r-q">Find</label><input id="r-q" type="search" name="q" value="<?= h($find) ?>" placeholder="Name, class, exam…"></div>
            <button class="btn btn-primary btn-sm">Show</button>
          </form>
          <?php if (!empty($r['chart'])): ?>
          <h3 class="small muted" style="margin:18px 0 8px"><?= ['questions' => 'Answered right', 'answers' => 'Right answers (each attempt)', 'payments' => 'Money received each month (₹)'][$kind] ?? 'Average score' ?></h3>
          <?= !empty($r['money']) ? admin_bars(array_slice($r['chart'], -24), '', null) : admin_bars(array_slice($r['chart'], 0, 40), '%', 100) ?>
          <?php endif; ?>
          <?php if (!empty($r['need_exam'])): ?><p class="muted">No exams yet.</p>
          <?php elseif (!$rows): ?><p class="muted">Nothing to show yet<?= $find !== '' ? ' for “' . h($find) . '”' : '' ?>.</p>
          <?php else: ?>
          <div class="admin-table" tabindex="0" style="margin-top:16px"><table class="admin-report">
            <thead><tr><?php foreach ($r['columns'] as $c): ?><th><?= h($c) ?></th><?php endforeach; ?></tr></thead>
            <tbody><?php foreach ($rows as $row): ?><tr><?php foreach ($row as $cell): ?><td><?= h($cell) ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody>
          </table></div>
          <p class="muted small"><?= count($rows) ?> row(s). Grades: <?= h(implode(', ', array_map(function ($g) { return $g[0] . ' ' . fmt_num($g[1]) . '%+'; }, grade_scale($settings)))) ?>.</p>
          <?php endif; ?>
        </div>
<?php
}

/* The dashboard on the Overview: exams taken over two weeks, the average, the pass rate, the best students and what is coming up. */
function admin_dashboard_panel($settings) {
    $d = dashboard_stats($settings);
    $up = notices_upcoming(true, 5);
    $labels = array_map(function ($day, $n) { return [date('D j', strtotime($day)), $n]; }, array_keys($d['days']), $d['days']);
    ?>
        <div class="grid grid-2 admin-section admin-dashboard">
          <div class="card">
            <div class="admin-head"><h2 style="margin:0">Exams taken – last 14 days</h2>
              <span class="small muted">Average <?= h(fmt_num($d['avg'])) ?>%<?= $d['grade'] !== '' ? ' (grade ' . h($d['grade']) . ')' : '' ?> · passed <?= h($d['pass']) ?></span></div>
            <div class="admin-columns" role="img" aria-label="Exams taken on each of the last 14 days">
              <?php $max = max(1, max($d['days'])); foreach ($labels as list($label, $n)): ?>
              <div class="admin-col"><span class="admin-col-n"><?= $n ?: '' ?></span><span class="admin-col-bar" style="height:<?= round($n / $max * 100) ?>%"></span><span class="admin-col-label"><?= h($label) ?></span></div>
              <?php endforeach; ?>
            </div>
            <p class="small" style="margin:10px 0 0"><a href="admin.php?view=reports&amp;report=dates">Day-by-day report →</a></p>
          </div>
          <div class="card">
            <h2>Top students</h2>
            <?php if (!$d['top']): ?><p class="muted">No results yet.</p><?php else: ?>
            <ol class="admin-top"><?php foreach ($d['top'] as $t): ?>
              <li><strong><?= h($t['name']) ?></strong> <span class="small muted"><?= h(fmt_num($t['avg'])) ?>% average · <?= (int) $t['exams'] ?> exam(s) · grade <?= h(grade_for($t['avg'], $settings)) ?></span></li>
            <?php endforeach; ?></ol><?php endif; ?>
            <h2 style="margin-top:18px">Coming up</h2>
            <?php if (!$up): ?><p class="muted">Nothing on the calendar. <a href="admin.php?view=notices">Add an event</a></p><?php else: ?>
            <ul class="admin-list"><?php foreach ($up as $n): ?><li><strong><?= h(notice_when($n)) ?></strong> · <?= h($n['title']) ?></li><?php endforeach; ?></ul><?php endif; ?>
          </div>
        </div>
<?php
}
