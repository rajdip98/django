<?php
/*
 * Used by admin.php: the side menu of the admin and the teacher's panel, and their pages:
 *   Online exam   – Question level, Import question, Instruction, Question bank, Question group
 *   People        – Students, Parents (their sign-ins), Academic (classes, sections, subjects)
 *   Report        – ID cards
 *   Study library – PDFs of books, notes and question banks (teachers upload them)
 *   Administrator – Import, System admin, Reset password, Permission, Add-ons, Update
 *   My password   – everyone who signs in changes their own password here
 * Not a page of its own.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/portal-store.php';
require_once __DIR__ . '/admin-tm.php';        // Teacher Enterprise: its menu groups and Set up page

const ADMIN_PORTAL_VIEWS = ['qbank', 'qlevels', 'qgroups', 'instructions', 'import_q', 'students', 'parents', 'academic', 'idcards',
                            'library', 'import', 'admins', 'passwords', 'permissions', 'addons', 'update', 'me'];
const ADMIN_IMPORT_KINDS = ['students' => 'Students', 'parents' => 'Parents', 'teachers' => 'Teachers'];
const ADMIN_IMPORT_MAX_ROWS = 2000;

/* ------------------------------------------------------------- permissions ---- */

function admin_portal_view_section($view) {
    return ['qbank' => 'exams', 'qlevels' => 'exams', 'qgroups' => 'exams', 'instructions' => 'exams', 'students' => 'directory',
            'parents' => 'directory', 'academic' => 'directory', 'idcards' => 'reports', 'library' => 'library', 'me' => ''][$view] ?? 'owner';
}

function admin_portal_action_section($action) {
    static $map = null;
    if ($map === null) {
        $map = ['me_password' => ''];
        foreach (['level_marks_save', 'qgroup_add', 'qgroup_rename', 'qgroup_remove', 'instruction_save', 'instruction_delete', 'qbank_delete'] as $a) {
            $map[$a] = 'exams';
        }
        foreach (['student_add', 'student_edit', 'student_newpass', 'student_link', 'student_delete', 'parent_add', 'parent_edit',
                  'parent_newpass', 'parent_link', 'parent_delete', 'parents_invite', 'academic_add', 'academic_delete'] as $a) {
            $map[$a] = 'students';
        }
        foreach (['library_chunk', 'library_save', 'library_delete', 'library_publish'] as $a) {
            $map[$a] = 'library';
        }
    }
    return $map[$action] ?? null;
}

function admin_portal_titles() {
    return [
        'qbank' => ['Question bank', 'Every question of every exam in one place: find them by exam, level, group or type.'],
        'qlevels' => ['Question level', 'Easy, Medium and Hard: how many questions each level has, and the marks each level gives.'],
        'qgroups' => ['Question group', 'Questions grouped by topic (Atoms, Algebra…): how many each group has; rename or remove a group.'],
        'instructions' => ['Instruction', 'Instructions you write once and choose for any exam: rules, timing and marking.'],
        'import_q' => ['Import question', 'Add many questions to an exam at once: paste a question paper, or upload a spreadsheet (CSV).'],
        'students' => ['Students', 'Every student account: add students, change their class, give a new password or remove an account.'],
        'parents' => ['Parents', 'Parents sign in at parent.php to see their children’s results, marksheets and certificates.'],
        'academic' => ['Academic', 'The classes, sections and subjects used by exams, student accounts, the library and reports.'],
        'idcards' => ['ID card report', 'Print the ID cards of a class, a section or one student.'],
        'library' => ['Study library', 'Books, notes and question banks as PDF. Signed-in students read and download them free.'],
        'import' => ['Import', 'Add many students, parents or teachers at once from a spreadsheet (CSV).'],
        'admins' => ['System admin', 'People who may use the whole admin, like you. Each signs in with their own email and password.'],
        'passwords' => ['Reset password', 'Give anyone a new password: a system admin, a teacher, a student or a parent.'],
        'permissions' => ['Permission', 'What each role may use in the teacher’s panel.'],
        'addons' => ['Add-ons', 'Turn parts of the website on or off.'],
        'update' => ['Update', 'The website’s version and its database, and a check that everything is up to date.'],
        'me' => ['My password', 'Change the password you sign in with.'],
    ];
}

/* -------------------------------------------------------------------- menu ---- */

/*
 * The side menu: [label, icon, link (admin.php query), section, children, admin only].
 * Items marked admin only are left out of the teacher's panel (System admins and the owner see them).
 */
function admin_menu() {
    $i = function ($label, $params, $section, $adminOnly = false) { return [$label, '', $params, $section, [], $adminOnly]; };
    return admin_menu_insert([
        ['Dashboard', '🏠', ['view' => ''], '', [], false],
        ['Online Exam', '📝', null, null, [
            $i('Question Level', ['view' => 'qlevels'], 'exams'),
            $i('Import Question', ['view' => 'import_q'], 'owner'),
            $i('Instruction', ['view' => 'instructions'], 'exams'),
            $i('Online Exam', ['view' => 'exams', 'also' => 'exam'], 'exams'),
            $i('Shared exams', ['view' => 'shared'], 'exams'),
            $i('Question Bank', ['view' => 'qbank'], 'exams'),
            $i('Question Group', ['view' => 'qgroups'], 'exams'),
            $i('Results', ['view' => 'results', 'also' => 'result'], 'results'),
            $i('Exam timing ⏱️', ['view' => 'timing', 'also' => 'timing_one'], 'results'),
        ], false],
        ['Exam Vault', '🔐', ['view' => 'vault'], 'vaultmenu', [], false],
        ['My earnings', '💰', ['view' => 'earnings'], 'earnmenu', [], false],
        ['Ask for approval (withdraw)', '🙋', ['href' => 'teacher_withdrawal_system.php?mode=me'], 'earnmenu', [], false],
        ['Teacher earnings', '💸', ['view' => 'payouts'], site_addon('earnings') ? 'owner' : 'main', [], true],
        ['Withdrawal approvals', '✅', ['href' => 'teacher_withdrawal_system.php'], site_addon('earnings') ? 'owner' : 'main', [], true],
        ['Student', '🎓', null, null, [
            $i('Student', ['view' => 'students'], 'directory'),
            $i('Registrations', ['view' => 'registrations'], 'students', true),
        ], false],
        ['Parents', '👪', ['view' => 'parents'], 'directory', [], false],
        ['Teacher', '👩‍🏫', ['view' => 'teachers'], 'directory', [], false],
        ['Academic', '🏫', null, null, [
            $i('Class', ['view' => 'academic', 'kind' => 'class'], 'directory', true),
            $i('Section', ['view' => 'academic', 'kind' => 'section'], 'directory', true),
            $i('Subject', ['view' => 'academic', 'kind' => 'subject'], 'directory'),
            $i('Classes & students', ['view' => 'school'], 'students', true),
        ], false],
        ['Message', '✉️', null, null, [
            $i('Message', ['view' => 'inbox'], 'inbox'),
            $i('Contact messages', ['view' => 'messages'], 'messages'),
        ], false],
        ['Announcement', '📢', null, null, [
            $i('Notice', ['view' => 'notices', 'kind' => 'notice'], 'notices'),
            $i('Event', ['view' => 'notices', 'kind' => 'event'], 'notices'),
            $i('All notices & holidays', ['view' => 'notices', 'kind' => ''], 'notices', true),
        ], false],
        ['Report', '📈', null, null, [
            $i('Student Report', ['view' => 'reports', 'report' => 'students'], 'reports', true),
            $i('ID Card Report', ['view' => 'idcards'], 'reports'),
            $i('Payment History Report', ['view' => 'reports', 'report' => 'payments'], 'shop', true),
            $i('Online Exam Report', ['view' => 'reports', 'report' => 'exams'], 'reports'),
            $i('Online Exam Question Report', ['view' => 'reports', 'report' => 'questions'], 'reports'),
            $i('Online Exam Question Answer Report', ['view' => 'reports', 'report' => 'answers'], 'reports'),
            $i('Certificate Report', ['view' => 'reports', 'report' => 'certificates'], 'reports'),
            $i('Class, group & day reports', ['view' => 'reports', 'report' => 'classes'], 'reports', true),
        ], false],
        ['Study Library', '📚', ['view' => 'library'], 'library', [], false],
        ['Certificates', '🏅', ['view' => 'certificates'], 'certificates', [], false],
        ['Shop', '🛒', null, null, [
            $i('Shop', ['view' => 'shop'], 'shop'),
            $i('Video courses', ['view' => 'courses'], 'shop'),
            $i('Wallet', ['view' => 'wallet'], site_addon('wallet') ? 'shop' : 'owner'),
            $i('Online payment (Razorpay)', ['view' => 'gateway'], 'owner'),
            $i('PhonePe payment', ['view' => 'phonepe'], 'owner'),
            $i('Auto transaction check', ['view' => 'autocheck'], 'owner'),
            $i('Refunds & returns', ['view' => 'refunds'], 'owner'),
        ], false],
        ['AI Assistant', '🤖', null, null, [
            $i('AI keys (Gemini, Claude, OpenRouter, free AI)', ['view' => 'settings', '#' => 'ai'], 'owner'),
            $i('Website chat', ['view' => 'chats'], 'owner'),
            $i('AI Automation', ['view' => 'automation'], 'owner'),
        ], false],
        ['Administrator', '🛡️', null, null, [
            $i('Student Group', ['view' => 'school', '#' => 'groups'], 'owner'),
            $i('Certificate Template', ['view' => 'certificates', '#' => 'design'], 'owner'),
            $i('Import', ['view' => 'import'], 'owner'),
            $i('System Admin', ['view' => 'admins'], 'owner'),
            $i('Reset Password', ['view' => 'passwords'], 'owner'),
            $i('Backup', ['download' => 'database'], 'owner'),
            $i('Permission', ['view' => 'permissions'], 'owner'),
            $i('Addons', ['view' => 'addons'], 'owner'),
            $i('Update', ['view' => 'update'], 'owner'),
            $i('Website check', ['view' => 'check'], 'owner'),
        ], false],
        ['Settings', '⚙️', null, null, [
            $i('General Settings', ['view' => 'settings'], 'owner'),
            $i('Home page sliders', ['view' => 'sliders'], 'owner'),
            $i('Payment Settings', ['view' => 'shop', '#' => 'payment'], 'owner'),
            $i('Online Payment Settings', ['view' => 'gateway', '#' => 'keys'], 'owner'),
            $i('PhonePe Settings', ['view' => 'phonepe', '#' => 'keys'], 'owner'),
            $i('Email Settings', ['view' => 'settings', '#' => 'email-settings'], 'owner'),
            $i('Security (two-step sign-in)', ['view' => 'security'], 'main'),
        ], false],
        ['My Password', '🔑', ['view' => 'me'], '', [], false],
    ], 'Exam Vault', admin_tm_menu());   // Teacher Enterprise (admin-tm.php): its admin console, and teachers' own space, after Exam Vault
}

/* The menu with $more put in after the item labelled $after. */
function admin_menu_insert($menu, $after, $more) {
    foreach ($menu as $n => $item) {
        if ($item[0] === $after) {
            array_splice($menu, $n + 1, 0, $more);
            return $menu;
        }
    }
    return array_merge($menu, $more);
}

/* The menu this person sees: items they may use; a group with one item left shows as that item. */
function admin_menu_visible() {
    $isAdmin = admin_can('owner');
    $ok = function ($item) use ($isAdmin) { return admin_can($item[3]) && ($isAdmin || !$item[5]); };
    $out = [];
    foreach (admin_menu() as $item) {
        if ($item[4]) {
            $kids = array_values(array_filter($item[4], $ok));
            if (count($kids) === 1) {
                $out[] = [$kids[0][0], $item[1], $kids[0][2], $kids[0][3], [], false];
            } elseif ($kids) {
                $item[4] = $kids;
                $out[] = $item;
            }
        } elseif ($ok($item)) {
            $out[] = $item;
        }
    }
    return $out;
}

function admin_menu_url($params) {
    if (isset($params['href'])) {
        return $params['href'];                  // a page outside admin.php (Teacher Enterprise)
    }
    $anchor = $params['#'] ?? '';
    unset($params['#'], $params['also']);
    if (($params['view'] ?? null) === '') {
        unset($params['view']);
    }
    return 'admin.php' . ($params ? '?' . http_build_query($params) : '') . ($anchor !== '' ? '#' . $anchor : '');
}

/* Whether a menu link is the page open now (links to a part of a page never are). */
function admin_menu_current($params, $view) {
    if ($params === null || isset($params['#']) || isset($params['download']) || isset($params['href'])) {
        return false;
    }
    $v = $params['view'] === '' ? 'overview' : $params['view'];
    if ($v !== $view && ($params['also'] ?? '') !== $view) {
        return false;
    }
    foreach ($params as $k => $want) {
        if ($k === 'view' || $k === 'also') {
            continue;
        }
        $have = (string) ($_GET[$k] ?? '');
        if ($k === 'kind' && $view === 'academic' && $have === '') {
            $have = 'class';
        }
        if ($k === 'report' && $have === '') {
            $have = 'exams';
        }
        if ($k === 'report' && $want === 'classes' && in_array($have, ['groups', 'dates'], true)) {
            $have = 'classes';
        }
        if ($have !== (string) $want) {
            return false;
        }
    }
    return true;
}

/* The side menu. $badges: [view => number] shown next to the links. */
function admin_sidebar($view, $badges) {
    $badge = function ($params) use ($badges) {
        $n = $params ? ($badges[$params['view'] ?? ''] ?? 0) : 0;
        return $n ? ' <span class="admin-badge' . (($params['view'] ?? '') === 'messages' ? '' : ' admin-badge-red') . '">' . (int) $n . '</span>' : '';
    };
    $link = function ($item, $icon) use ($view, $badge) {
        $here = admin_menu_current($item[2], $view);
        return '<a class="side-link" href="' . h(admin_menu_url($item[2])) . '"' . ($here ? ' aria-current="page"' : '') .
               (isset($item[2]['download']) ? ' download' : '') . '>' .
               ($icon !== '' ? '<span class="side-icon" aria-hidden="true">' . $icon . '</span>' : '') .
               '<span>' . h($item[0]) . '</span>' . $badge($item[2]) . '</a>';
    };
    $out = '<ul class="side-menu">';
    foreach (admin_menu_visible() as $item) {
        if (!$item[4]) {
            $out .= '<li>' . $link($item, $item[1]) . '</li>';
            continue;
        }
        $open = false;
        $sum = 0;
        foreach ($item[4] as $kid) {
            $open = $open || admin_menu_current($kid[2], $view);
            $sum += $kid[2] ? ($badges[$kid[2]['view'] ?? ''] ?? 0) : 0;
        }
        $out .= '<li><details class="side-group"' . ($open ? ' open' : '') . '><summary class="side-link"><span class="side-icon" aria-hidden="true">' .
                $item[1] . '</span><span>' . h($item[0]) . '</span>' . ($sum && !$open ? ' <span class="admin-badge admin-badge-red">' . (int) $sum . '</span>' : '') .
                '</summary><ul>';
        foreach ($item[4] as $kid) {
            $out .= '<li>' . $link($kid, '') . '</li>';
        }
        $out .= '</ul></details></li>';
    }
    return $out . '</ul>';
}

/* A teacher's start page: a tile for each part of the panel they may use. */
function admin_staff_tiles($staff) {
    ?>
        <p class="lead">Welcome, <?= h($staff['name']) ?>. <span class="muted small">(<?= h(STAFF_ROLES[$staff['role']][0] ?? 'Teacher') ?>)</span></p>
        <div class="grid grid-3 admin-section admin-tiles">
          <?php $n = 0; foreach (admin_menu_visible() as $item): if (in_array($item[0], ['Dashboard', 'My Password'], true)) { continue; } $n++; ?>
          <div class="card admin-tile">
            <span class="admin-tile-icon" aria-hidden="true"><?= $item[1] ?></span>
            <?php if (!$item[4]): ?>
              <a class="admin-tile-title" href="<?= h(admin_menu_url($item[2])) ?>"><?= h($item[0]) ?></a>
            <?php else: ?>
              <strong class="admin-tile-title"><?= h($item[0]) ?></strong>
              <ul class="admin-tile-links"><?php foreach ($item[4] as $kid): ?><li><a href="<?= h(admin_menu_url($kid[2])) ?>"><?= h($kid[0]) ?></a></li><?php endforeach; ?></ul>
            <?php endif; ?>
          </div>
          <?php endforeach; ?>
          <?php if (!$n): ?><p class="muted">The owner has not given you any part of the panel yet.</p><?php endif; ?>
        </div>
<?php
}

/* ------------------------------------------------------------------ actions ---- */

/* The password typed in the form, or a new one made up. [password, made up?] */
function admin_portal_password($field = 'password') {
    $typed = trim((string) ($_POST[$field] ?? ''));
    return $typed !== '' ? [$typed, false] : [staff_new_password(), true];
}

function admin_portal_back() {
    return array_filter(['view' => (string) ($_POST['back_view'] ?? ''), 'q' => (string) ($_POST['back_q'] ?? ''),
                         'class' => (string) ($_POST['back_class'] ?? '')], 'strlen');
}

function admin_portal_post($action, $settings) {
    switch ($action) {
        /* ---- my password ---- */
        case 'me_password':
            $staff = $GLOBALS['admin_staff'] ?? null;
            $new = (string) ($_POST['new'] ?? '');
            if (!$staff) {
                admin_flash('Please use the form for the admin password.');
            } elseif (!password_verify((string) ($_POST['current'] ?? ''), $staff['password'])) {
                sleep(1);
                admin_flash('The current password is not right. The password was not changed.');
            } elseif (strlen($new) < 8) {
                admin_flash('The new password needs at least 8 characters.');
            } elseif ($new !== (string) ($_POST['confirm'] ?? '')) {
                admin_flash('The two new passwords are not the same.');
            } else {
                staff_set_password($staff['email'], $new);
                session_regenerate_id(true);
                if ($fresh = staff_get($staff['email'])) {
                    sec_password_changed($settings, $fresh);   // this sign-in goes on; the others end
                }
                admin_flash('Your password was changed. Use the new one next time you sign in.');
            }
            admin_redirect(['view' => 'me']);

        /* ---- online exam ---- */
        case 'level_marks_save':
            $marks = [];
            foreach (array_keys(LEVEL_MARKS) as $k) {
                $marks[] = max(1, min(10, (int) ($_POST['marks_' . $k] ?? LEVEL_MARKS[$k])));
            }
            $settings['level_marks'] = implode(',', $marks);
            admin_flash(tools_save_settings($settings) ? 'Saved: Easy ' . $marks[0] . ', Medium ' . $marks[1] . ' and Hard ' . $marks[2] .
                        ' mark(s). “Marks by level” in an exam now gives these.' : 'contact-settings.php could not be saved: check its permissions in cPanel → File Manager.');
            admin_redirect(['view' => 'qlevels']);
        case 'qgroup_add':
            $name = form_one_line($_POST['name'] ?? '', 100);
            $list = (array) json_decode((string) db_meta('question_groups'), true);
            if ($name !== '') {
                $list[] = $name;
                question_groups_list_save($list);
            }
            admin_flash($name !== '' ? '“' . $name . '” was added. Choose it as the topic of a question (Online Exam → a question → Topic).' : 'Please type a name.');
            admin_redirect(['view' => 'qgroups']);
        case 'qgroup_rename':
            $old = (string) ($_POST['old'] ?? '');
            $new = form_one_line($_POST['name'] ?? '', 100);
            if ($new === '') {
                admin_flash('Please type the new name.');
                admin_redirect(['view' => 'qgroups']);
            }
            $n = question_group_rename($old, $new);
            admin_flash('Renamed to “' . $new . '”' . ($n ? " in $n question(s)." : '.'));
            admin_redirect(['view' => 'qgroups']);
        case 'qgroup_remove':
            $n = question_group_rename((string) ($_POST['old'] ?? ''), '');
            admin_flash('The group was removed' . ($n ? "; $n question(s) now have no topic (they stay in their exams)." : '.'));
            admin_redirect(['view' => 'qgroups']);
        case 'instruction_save':
            $title = form_one_line($_POST['title'] ?? '', 120);
            $text = text_cut(str_replace("\r", '', (string) ($_POST['text'] ?? '')), 1500);
            if ($title === '' || trim($text) === '') {
                admin_flash('Please give the instruction a name and its text.');
                admin_redirect(['view' => 'instructions']);
            }
            $id = (string) ($_POST['id'] ?? '');
            $list = instructions_all();
            $found = false;
            foreach ($list as &$ins) {
                if ($id !== '' && $ins['id'] === $id) {
                    $ins['title'] = $title;
                    $ins['text'] = $text;
                    $found = true;
                }
            }
            unset($ins);
            if (!$found) {
                $list[] = ['id' => store_id(4), 'title' => $title, 'text' => $text];
            }
            instructions_save($list);
            admin_flash($found ? 'The instruction was saved.' : 'The instruction was added. Choose it in an exam’s settings (“Instructions for students”).');
            admin_redirect(['view' => 'instructions']);
        case 'instruction_delete':
            $id = (string) ($_POST['id'] ?? '');
            instructions_save(array_filter(instructions_all(), function ($i) use ($id) { return $i['id'] !== $id; }));
            admin_flash('The instruction was deleted (exams that used it keep their text).');
            admin_redirect(['view' => 'instructions']);
        case 'qbank_delete':
            $examId = (int) ($_POST['exam'] ?? 0);
            $qid = (string) ($_POST['qid'] ?? '');
            $done = false;
            exam_get_visible($examId) && exam_change($examId, function ($exam) use ($qid, &$done) {   // Exam Vault: only their own exam
                $before = count($exam['questions']);
                $exam['questions'] = array_values(array_filter($exam['questions'], function ($q) use ($qid) { return $q['id'] !== $qid; }));
                $done = count($exam['questions']) < $before;
                if (!$exam['questions']) {
                    $exam['published'] = false;
                }
                return $done ? $exam : null;
            });
            admin_flash($done ? 'The question was deleted.' : 'That question was already gone.');
            admin_redirect(array_filter(['view' => 'qbank', 'exam' => $_POST['f_exam'] ?? '', 'level' => $_POST['f_level'] ?? '',
                                         'topic' => $_POST['f_topic'] ?? '', 'q' => $_POST['f_q'] ?? ''], 'strlen'));
        case 'q_import_csv':
            $examId = (int) ($_POST['exam'] ?? 0);
            $exam = exam_get_visible($examId);
            $text = admin_portal_csv_text();
            if (!$exam || $text === '') {
                admin_flash(!$exam ? 'Please choose the exam.' : 'Please choose the spreadsheet (CSV) or paste its rows.');
                admin_redirect(['view' => 'import_q']);
            }
            $items = [];
            foreach (admin_portal_csv_rows($text) as $r) {
                $options = [];
                foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $l) {
                    $o = trim((string) ($r["option $l"] ?? $r[$l] ?? ''));
                    if ($o !== '') {
                        $options[] = $o;
                    }
                }
                $type = strtolower(trim((string) ($r['type'] ?? '')));
                $items[] = ['question' => $r['question'] ?? '', 'options' => $options, 'answer' => $r['answer'] ?? '',
                            'type' => $type !== '' ? $type : ($options ? 'mcq' : 'fill_blank'), 'marks' => (int) ($r['marks'] ?? 1) ?: 1,
                            'level' => $r['level'] ?? '', 'topic' => $r['topic'] ?? $r['group'] ?? '', 'explanation' => $r['explanation'] ?? ''];
            }
            list($added, $problems) = exam_add_items($examId, $items);
            admin_flash(trim(($added ? "$added question(s) added to “" . $exam['title'] . '”.' : 'No questions were added. Check the column names (question, a, b, c, d, answer).') .
                             ' ' . admin_problem_text($problems)));
            admin_redirect($added ? ['view' => 'exam', 'id' => $examId, '#' => 'questions'] : ['view' => 'import_q']);

        /* ---- students ---- */
        case 'student_add':
            $f = admin_portal_student_fields();
            $email = school_clean_email($_POST['email'] ?? '');
            $byLink = trim((string) ($_POST['password'] ?? '')) === '' && !empty($_POST['send_link']);
            list($password, $made) = admin_portal_password();
            if ($email === '' || $f['first_name'] === '') {
                admin_flash('Please give the student’s first name and a valid email address.');
            } elseif (strlen($password) < 8) {
                admin_flash('The password needs at least 8 characters.');
            } else {
                $why = student_create($f + ['email' => $email, 'learner_type' => 'School student'], $byLink ? bin2hex(random_bytes(16)) : $password);
                if ($why === 'exists') {
                    admin_flash('There is already an account for ' . $email . '. Use “New password” in the list.');
                } elseif ($why !== '') {
                    admin_flash($why);
                } elseif ($byLink) {
                    $token = student_reset_token($email);
                    admin_flash('The account for ' . $email . ' was made. ' . ($token && student_link_mail($settings, $email, $token, true)
                        ? 'We emailed them a link to choose their own password (valid for one hour).' : 'The email could not be sent: use “New password”.'));
                } else {
                    admin_flash('The account for ' . $email . ' was made. ' . ($made ? 'Password: ' . $password . ' (write it down: it is not shown again).'
                                                                                     : 'They log in with the password you typed.'));
                }
            }
            admin_redirect(['view' => 'students', 'q' => $email]);
        case 'student_edit':
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $f = admin_portal_student_fields();
            $ok = $f['first_name'] !== '' && student_get($email) && (db_update('site_students', $f, ['email' => $email]) || true);
            admin_flash($ok ? 'Saved.' : ($f['first_name'] === '' ? 'Please give the first name.' : 'That student account no longer exists.'));
            admin_redirect(admin_portal_back() ?: ['view' => 'students']);
        case 'student_newpass':
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            list($password, $made) = admin_portal_password();
            if (strlen($password) < 8) {
                admin_flash('The password needs at least 8 characters.');
            } else {
                admin_flash(student_get($email) && student_set_password($email, $password)
                    ? 'New password for ' . $email . ': ' . ($made ? $password . ' – give it to the student; they can change it in My account.' : 'the one you typed.')
                    : 'That student account no longer exists.');
            }
            admin_redirect(admin_portal_back() ?: ['view' => 'students']);
        case 'student_link':
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            $token = student_get($email) ? student_reset_token($email) : null;
            admin_flash($token && student_link_mail($settings, $email, $token, false) ? 'We emailed ' . $email . ' a link to choose a new password (valid for one hour).'
                                                                                     : 'The email could not be sent.');
            admin_redirect(admin_portal_back() ?: ['view' => 'students']);
        case 'student_delete':
            $email = strtolower(trim((string) ($_POST['email'] ?? '')));
            admin_flash(student_delete($email) ? 'The account of ' . $email . ' was removed. Their results stay in Results.' : 'That account was already gone.');
            admin_redirect(['view' => 'students']);

        /* ---- parents ---- */
        case 'parent_add':
            $email = school_clean_email($_POST['email'] ?? '');
            $typed = trim((string) ($_POST['password'] ?? ''));
            $problem = parent_save(['email' => $email, 'name' => $_POST['name'] ?? '', 'phone' => $_POST['phone'] ?? '', 'active' => true], $typed);
            if ($problem !== '') {
                admin_flash($problem);
            } elseif ($typed === '') {
                $token = account_reset_token('site_parents', $email);
                admin_flash('The parent’s sign-in for ' . $email . ' was made. ' .
                            ($token && account_link_mail($settings, 'parent.php', $email, $token, form_one_line($_POST['name'] ?? '', 150), true)
                                ? 'We emailed them a link to choose their password (valid for one hour).' : 'The email could not be sent: use “New password”.'));
            } else {
                admin_flash('The parent can now sign in at parent.php with ' . $email . ' and the password you typed.');
            }
            admin_redirect(['view' => 'parents']);
        case 'parent_edit':
            $p = parent_get((string) ($_POST['email'] ?? ''));
            $problem = $p ? parent_save(['email' => $p['email'], 'name' => $_POST['name'] ?? $p['name'], 'phone' => $_POST['phone'] ?? $p['phone'],
                                         'active' => empty($_POST['off'])], '', false) : 'That parent is no longer in the list.';
            admin_flash($problem ?: 'Saved.');
            admin_redirect(['view' => 'parents']);
        case 'parent_newpass':
            $p = parent_get((string) ($_POST['email'] ?? ''));
            list($password, $made) = admin_portal_password();
            admin_flash(!$p ? 'That parent is no longer in the list.' : (strlen($password) < 8 ? 'The password needs at least 8 characters.'
                : (parent_set_password($p['email'], $password) ? 'New password for ' . $p['email'] . ': ' . ($made ? $password . ' (write it down: it is not shown again).' : 'the one you typed.')
                                                               : 'The password could not be saved.')));
            admin_redirect(['view' => 'parents']);
        case 'parent_link':
            $p = parent_get((string) ($_POST['email'] ?? ''));
            $token = $p ? account_reset_token('site_parents', $p['email']) : null;
            admin_flash($token && account_link_mail($settings, 'parent.php', $p['email'], $token, $p['name'], $p['password'] === '')
                        ? 'We emailed ' . $p['email'] . ' a link to choose a password (valid for one hour).' : 'The email could not be sent.');
            admin_redirect(['view' => 'parents']);
        case 'parent_delete':
            admin_flash(parent_delete((string) ($_POST['email'] ?? '')) ? 'The parent’s sign-in was removed (the children’s accounts stay).' : 'That parent was already gone.');
            admin_redirect(['view' => 'parents']);
        case 'parents_invite':
            @set_time_limit(300);
            $accounts = parent_accounts();
            $made = $sent = 0;
            foreach (parents_all() as $email => $g) {
                if (isset($accounts[$email])) {
                    continue;
                }
                if (parent_save(['email' => $email, 'name' => '', 'active' => true], '') === '') {
                    $made++;
                    $token = account_reset_token('site_parents', $email);
                    $sent += $token && account_link_mail($settings, 'parent.php', $email, $token, '', true) ? 1 : 0;
                }
            }
            admin_flash($made ? "$made parent sign-in(s) made; $sent email(s) with a link to choose the password were sent." : 'Every parent email already has a sign-in.');
            admin_redirect(['view' => 'parents']);

        /* ---- academic ---- */
        case 'academic_add':
        case 'academic_delete':
            $kind = isset(SCHOOL_KINDS[$_POST['kind'] ?? '']) ? $_POST['kind'] : 'class';
            $name = (string) ($_POST['name'] ?? '');
            $ok = school_item_change($kind, $name, $action === 'academic_add');
            admin_flash($ok ? ($action === 'academic_add' ? '“' . form_one_line($name, 100) . '” was added.' : '“' . form_one_line($name, 100) . '” was removed from the list.')
                            : ($action === 'academic_add' ? 'Nothing was added: the name is empty or already in the list.' : 'That name was not in the list.'));
            admin_redirect(['view' => 'academic', 'kind' => $kind]);

        /* ---- the library ---- */
        case 'library_chunk':
            admin_shop_chunk();
            return;
        case 'library_save':
            $id = (string) ($_POST['id'] ?? '');
            $f = ['id' => $id, 'kind' => $_POST['kind'] ?? '', 'title' => $_POST['title'] ?? '', 'subject' => $_POST['subject'] ?? '',
                  'class_level' => $_POST['class_level'] ?? '', 'description' => $_POST['description'] ?? '', 'published' => !empty($_POST['published'])];
            $upload = (string) ($_POST['upload'] ?? '');
            $newFile = '';
            if ($upload !== '') {
                list($newFile, $size, $problem) = admin_shop_take_upload($upload, $_POST['upload_name'] ?? '');
                $path = $newFile !== '' ? shop_path('files', $newFile) : null;
                if ($problem === '' && !library_is_pdf($path)) {
                    @unlink($path);
                    $problem = 'That file is not a PDF. Only PDF files can go into the library.';
                }
                if ($problem !== '') {
                    admin_flash($problem);
                    admin_redirect(['view' => 'library', 'edit' => $id, '#' => 'pdf']);
                }
                $f += ['file_path' => $newFile, 'file_size' => $size, 'file_name' => $_POST['upload_name'] ?? 'book.pdf'];
            }
            $staff = $GLOBALS['admin_staff'] ?? null;
            list($saved, $problem) = library_save($f, $staff ? $staff['name'] : 'Admin');
            if (!$saved && $newFile !== '' && ($path = shop_path('files', $newFile))) {
                @unlink($path);
            }
            admin_flash($saved ? ($id !== '' ? 'Saved.' : 'The PDF is in the library.') . (!empty($_POST['published']) ? ' Students can read it now.' : ' It is hidden from students until you tick “Students can see it”.')
                               : $problem);
            admin_redirect(['view' => 'library', '#' => $saved ? 'list' : 'pdf'] + ($saved ? [] : ['edit' => $id]));
        case 'library_publish':
            $item = library_get_mine($_POST['id'] ?? '');
            if ($item) {
                db_update('site_library', ['published' => $item['published'] ? 0 : 1], ['id' => $item['id']]);
            }
            admin_flash(!$item ? 'That PDF is no longer in the library.' : ($item['published'] ? 'Hidden from students.' : 'Students can see it now.'));
            admin_redirect(['view' => 'library', '#' => 'list']);
        case 'library_delete':
            admin_flash(library_delete((string) ($_POST['id'] ?? '')) ? 'The PDF was deleted from the library.' : 'That PDF was already gone.');
            admin_redirect(['view' => 'library', '#' => 'list']);

        /* ---- administrator ---- */
        case 'import_csv':
            admin_portal_import($settings);
        case 'reset_any':
            admin_portal_reset_any($settings);
        case 'perms_save':
            $perms = [];
            foreach (STAFF_ROLES as $k => $r) {
                $perms[$k] = (array) ($_POST['perm'][$k] ?? []);
            }
            $n = role_perms_save($perms, !empty($_POST['apply']));
            admin_flash('Saved. New teachers get these.' . (!empty($_POST['apply']) ? " $n teacher(s) were changed to match their role." : ''));
            admin_redirect(['view' => 'permissions']);
        case 'addons_save':
            foreach (ADDONS as $k => $a) {
                $settings['addon_' . $k] = empty($_POST['addon'][$k]) ? '0' : '1';
            }
            admin_flash(tools_save_settings($settings) ? 'Saved. Parts that are off are hidden from the website and their pages say they are closed.'
                                                       : 'contact-settings.php could not be saved: check its permissions in cPanel → File Manager.');
            admin_redirect(['view' => 'addons']);
        case 'db_check':
            try {
                db_upgrade(db());
                admin_flash('The database is up to date (version ' . DB_SCHEMA_VERSION . '): every table and column is in place.');
            } catch (DbUnavailable | PDOException $e) {
                admin_flash('The database could not be updated: ' . $e->getMessage());
            }
            admin_redirect(['view' => 'update']);
    }
}

function admin_portal_student_fields() {
    return ['first_name' => form_one_line($_POST['first_name'] ?? '', 150), 'last_name' => form_one_line($_POST['last_name'] ?? '', 150),
            'phone' => form_one_line($_POST['phone'] ?? '', 40), 'class_level' => form_one_line($_POST['class_level'] ?? '', 20),
            'section' => form_one_line($_POST['section'] ?? '', 40), 'guardian_email' => school_clean_email($_POST['guardian_email'] ?? '')];
}

/* The text of the CSV file sent with the form (or pasted). */
function admin_portal_csv_text() {
    $f = $_FILES['csv'] ?? null;
    if ($f && ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK && is_uploaded_file($f['tmp_name']) && $f['size'] <= 5 * 1024 * 1024) {
        $text = (string) file_get_contents($f['tmp_name']);
    } else {
        $text = (string) ($_POST['csv_text'] ?? '');
    }
    $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);       // Excel's mark at the start
    return trim(str_replace("\r\n", "\n", $text));
}

/* CSV rows as [column name (small letters) => value], from the first row's names. */
function admin_portal_csv_rows($text) {
    $lines = [];
    $fh = fopen('php://memory', 'w+');
    fwrite($fh, $text);
    rewind($fh);
    $first = strtok($text, "\n");
    $sep = substr_count((string) $first, ';') > substr_count((string) $first, ',') ? ';' : (strpos((string) $first, "\t") !== false ? "\t" : ',');
    $head = null;
    while (($row = fgetcsv($fh, 0, $sep, '"', '\\')) !== false && count($lines) < ADMIN_IMPORT_MAX_ROWS) {
        if ($row === [null] || !array_filter($row, 'strlen')) {
            continue;
        }
        if ($head === null) {
            $head = array_map(function ($c) { return strtolower(trim(preg_replace('/[^a-z0-9 ]+/i', ' ', (string) $c))); }, $row);
            continue;
        }
        $r = [];
        foreach ($head as $i => $name) {
            if ($name !== '') {
                // a downloaded sheet: the ' a spreadsheet download puts before =, +, - and @ (form_csv_safe) comes off again
                $r[$name] = preg_replace("/^'(?=[=+\-@])/", '', trim((string) ($row[$i] ?? '')));
            }
        }
        $lines[] = $r;
    }
    fclose($fh);
    return $lines;
}

/* Administrator → Import: students, parents or teachers from a CSV. What happened to each row is shown once. */
function admin_portal_import($settings) {
    $kind = isset(ADMIN_IMPORT_KINDS[$_POST['kind'] ?? '']) ? $_POST['kind'] : 'students';
    $text = admin_portal_csv_text();
    if ($text === '') {
        admin_flash('Please choose the spreadsheet (CSV) or paste its rows.');
        admin_redirect(['view' => 'import']);
    }
    @set_time_limit(600);
    $links = !empty($_POST['send_link']);
    $out = [];
    $done = 0;
    foreach (admin_portal_csv_rows($text) as $n => $r) {
        $email = school_clean_email($r['email'] ?? $r['email address'] ?? '');
        $name = trim(($r['name'] ?? '') !== '' ? $r['name'] : trim(($r['first name'] ?? '') . ' ' . ($r['last name'] ?? '')));
        $typed = (string) ($r['password'] ?? '');
        $password = $typed !== '' ? $typed : staff_new_password();
        $note = '';
        if ($email === '') {
            $out[] = [$n + 2, $r['email'] ?? '', 'Not added: no valid email address'];
            continue;
        }
        if ($kind === 'students') {
            $first = $r['first name'] ?? '';
            $last = $r['last name'] ?? '';
            if ($first === '' && $name !== '') {
                $parts = preg_split('/\s+/', $name, 2);
                $first = $parts[0];
                $last = $parts[1] ?? '';
            }
            $why = $first === '' ? 'no name' : student_create([
                'email' => $email, 'first_name' => form_one_line($first, 150), 'last_name' => form_one_line($last, 150),
                'phone' => form_one_line($r['phone'] ?? '', 40), 'class_level' => form_one_line($r['class'] ?? $r['class level'] ?? '', 20),
                'section' => form_one_line($r['section'] ?? '', 40), 'learner_type' => 'School student',
                'guardian_email' => school_clean_email($r['guardian email'] ?? $r['parent email'] ?? ''),
            ], $links && $typed === '' ? bin2hex(random_bytes(16)) : $password);
            if ($why === '' && $links && $typed === '') {
                $token = student_reset_token($email);
                $note = $token && student_link_mail($settings, $email, $token, true) ? 'link emailed' : 'email not sent';
            }
        } elseif ($kind === 'parents') {
            $why = parent_save(['email' => $email, 'name' => $name, 'phone' => $r['phone'] ?? '', 'active' => true], $links && $typed === '' ? '' : $password);
            if ($why === '' && $links && $typed === '') {
                $token = account_reset_token('site_parents', $email);
                $note = $token && account_link_mail($settings, 'parent.php', $email, $token, $name, true) ? 'link emailed' : 'email not sent';
            }
        } else {
            $role = strtolower(str_replace(' ', '_', trim((string) ($r['role'] ?? 'teacher'))));
            $role = isset(STAFF_ROLES[$role]) && $role !== 'admin' ? $role : 'teacher';
            $why = $name === '' ? 'no name' : staff_save(['email' => $email, 'name' => $name, 'phone' => $r['phone'] ?? '', 'subject' => $r['subject'] ?? '',
                                                           'role' => $role, 'permissions' => role_perms()[$role], 'active' => true],
                                                          $links && $typed === '' ? bin2hex(random_bytes(16)) : $password, true);
            if ($why === '' && $links && $typed === '') {
                $token = account_reset_token('site_staff', $email);
                $note = $token && account_link_mail($settings, 'admin.php', $email, $token, $name, true) ? 'link emailed' : 'email not sent';
            }
        }
        if ($why === '') {
            $done++;
            $out[] = [$n + 2, $email, 'Added – ' . ($note !== '' ? $note : ($typed !== '' ? 'password from the file' : 'password: ' . $password))];
        } else {
            $out[] = [$n + 2, $email, 'Not added: ' . ($why === 'exists' ? 'already has an account' : $why)];
        }
    }
    $_SESSION['import_result'] = ['kind' => $kind, 'rows' => array_slice($out, 0, ADMIN_IMPORT_MAX_ROWS)];
    admin_flash("$done of " . count($out) . ' ' . strtolower(ADMIN_IMPORT_KINDS[$kind]) . ' added. The list below shows each row (it is shown only once: copy the passwords now).');
    admin_redirect(['view' => 'import', '#' => 'result']);
}

/* Administrator → Reset password: anyone's password, typed, made up or chosen by them with an emailed link. */
function admin_portal_reset_any($settings) {
    $who = (string) ($_POST['who'] ?? '');
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    $how = (string) ($_POST['how'] ?? 'make');
    list($password, $made) = $how === 'type' ? [trim((string) ($_POST['password'] ?? '')), false] : [staff_new_password(), true];
    $exists = ['staff' => function ($e) { return staff_get($e); }, 'student' => function ($e) { return student_get($e); },
               'parent' => function ($e) { return parent_get($e); }];
    if (!isset($exists[$who]) || !$exists[$who]($email)) {
        admin_flash('There is no ' . (['staff' => 'teacher or system admin', 'student' => 'student', 'parent' => 'parent'][$who] ?? 'account') . ' with the email ' . $email . '.');
        admin_redirect(['view' => 'passwords']);
    }
    if ($how === 'link') {
        if ($who === 'student') {
            $token = student_reset_token($email);
            $ok = $token && student_link_mail($settings, $email, $token, false);
        } else {
            $table = $who === 'staff' ? 'site_staff' : 'site_parents';
            $token = account_reset_token($table, $email);
            $ok = $token && account_link_mail($settings, $who === 'staff' ? 'admin.php' : 'parent.php', $email, $token, '', false);
        }
        admin_flash($ok ? "We emailed $email a link to choose a new password (valid for one hour)." : 'The email could not be sent.');
        admin_redirect(['view' => 'passwords']);
    }
    if (strlen($password) < 8) {
        admin_flash('The password needs at least 8 characters.');
        admin_redirect(['view' => 'passwords']);
    }
    $ok = ['staff' => 'staff_set_password', 'student' => 'student_set_password', 'parent' => 'parent_set_password'][$who]($email, $password);
    admin_flash($ok ? "New password for $email: " . ($made ? $password . ' (write it down: it is not shown again).' : 'the one you typed.') : 'The password could not be saved.');
    admin_redirect(['view' => 'passwords']);
}

/* -------------------------------------------------------------------- pages ---- */

function admin_portal_render($view, $csrf, $settings) {
    $form = function ($action, $fields, $button, $class = 'btn btn-ghost btn-sm', $confirm = '') use ($csrf) {
        $out = '<form method="post" action="admin.php" class="admin-inline"' . ($confirm !== '' ? ' data-confirm="' . h($confirm) . '"' : '') . '>' .
               '<input type="hidden" name="csrf" value="' . h($csrf) . '">';
        foreach ($fields as $k => $v) {
            $out .= '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">';
        }
        return $out . '<button class="' . h($class) . '" name="action" value="' . h($action) . '">' . $button . '</button></form>';
    };
    $fn = 'admin_portal_page_' . $view;
    $fn($csrf, $settings, $form);
}

function admin_portal_csrf($csrf) {
    return '<input type="hidden" name="csrf" value="' . h($csrf) . '">';
}

/* ---- Online exam ---- */

function admin_portal_page_qbank($csrf, $settings, $form) {
    $exams = exams_visible();          // Exam Vault: a teacher sees only their own exams' questions
    $fExam = (int) ($_GET['exam'] ?? 0);
    $fLevel = (string) ($_GET['level'] ?? '');
    $fTopic = form_one_line($_GET['topic'] ?? '', 100);
    $fType = (string) ($_GET['type'] ?? '');
    $find = form_one_line($_GET['q'] ?? '', 100);
    $rows = [];
    foreach ($exams as $e) {
        if ($fExam && (int) $e['id'] !== $fExam) {
            continue;
        }
        foreach ($e['questions'] as $n => $q) {
            if (($fLevel !== '' && ($q['level'] ?? '') !== ($fLevel === 'none' ? '' : $fLevel)) || ($fTopic !== '' && ($q['topic'] ?? '') !== $fTopic) ||
                ($fType !== '' && $q['type'] !== $fType) || ($find !== '' && stripos($q['text'] . ' ' . implode(' ', $q['options']), $find) === false)) {
                continue;
            }
            $rows[] = [$e, $n + 1, $q];
        }
    }
    $total = array_sum(array_map(function ($e) { return count($e['questions']); }, $exams));
    $shown = array_slice($rows, 0, 300);
    ?>
        <form method="get" action="admin.php" class="admin-filter card admin-section-first">
          <input type="hidden" name="view" value="qbank">
          <div class="field"><label for="b-exam">Exam</label><select id="b-exam" name="exam"><option value="">All exams</option>
            <?php foreach ($exams as $e): ?><option value="<?= (int) $e['id'] ?>"<?= (int) $e['id'] === $fExam ? ' selected' : '' ?>><?= h($e['title']) ?></option><?php endforeach; ?></select></div>
          <div class="field"><label for="b-level">Level</label><select id="b-level" name="level"><option value="">All</option>
            <?php foreach (QUESTION_LEVELS + ['none' => 'No level'] as $k => $l): ?><option value="<?= h($k) ?>"<?= $k === $fLevel ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
          <div class="field"><label for="b-topic">Question group</label><select id="b-topic" name="topic"><option value="">All</option>
            <?php foreach (question_groups() as $g => $info): ?><option value="<?= h($g) ?>"<?= $g === $fTopic ? ' selected' : '' ?>><?= h($g) ?> (<?= (int) $info['count'] ?>)</option><?php endforeach; ?></select></div>
          <div class="field"><label for="b-type">Type</label><select id="b-type" name="type"><option value="">All</option>
            <?php foreach (EXAM_TYPES as $k => $l): ?><option value="<?= h($k) ?>"<?= $k === $fType ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
          <div class="field"><label for="b-q">Find</label><input id="b-q" type="search" name="q" value="<?= h($find) ?>" placeholder="Words in the question"></div>
          <button class="btn btn-primary btn-sm">Show</button>
        </form>
        <div class="admin-head"><h2 style="margin:0"><?= count($rows) ?> of <?= $total ?> question(s)</h2>
          <span class="btn-row"><a class="btn btn-ghost btn-sm" href="admin.php?view=exam">+ New exam</a>
          <?php if (admin_can('owner')): ?><a class="btn btn-ghost btn-sm" href="admin.php?view=import_q">Import questions</a><?php endif; ?>
          <?php if ($total): ?><a class="btn btn-ghost btn-sm" href="admin.php?download=questions&amp;exam=<?= (int) $fExam ?>" title="The questions and answers of <?= $fExam ? 'this exam' : 'every exam' ?> as a spreadsheet">⬇ CSV</a>
          <a class="btn btn-ghost btn-sm" href="admin.php?print=questions&amp;exam=<?= (int) $fExam ?>&amp;auto=1" target="_blank" rel="noopener" title="The questions and answers of <?= $fExam ? 'this exam' : 'every exam' ?> to save as a PDF">⬇ PDF</a><?php endif; ?></span></div>
        <?php if (!$rows): ?><p class="muted">No questions<?= $total ? ' match these choices' : ' yet: write an exam and add its questions' ?>.</p><?php else: ?>
        <div class="admin-table" tabindex="0"><table>
          <thead><tr><th>Question</th><th>Exam</th><th>Type</th><th>Level</th><th>Group</th><th>Marks</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
          <tbody><?php foreach ($shown as list($e, $n, $q)): ?>
            <tr><td><?= h(text_cut(exam_shown_text($q['text']), 160)) ?>
                <?php if ($q['type'] === 'mcq'): ?><br><span class="small muted"><?php foreach ($q['options'] as $i => $o): ?><?= $i === (int) $q['answer'] && $q['answer'] !== null ? '<strong>' : '' ?><?= chr(65 + $i) ?>) <?= h(text_cut(exam_shown_text($o, true), 40)) ?><?= $i === (int) $q['answer'] && $q['answer'] !== null ? ' ✓</strong>' : '' ?> &nbsp;<?php endforeach; ?></span>
                <?php else: ?><br><span class="small muted">Answer: <?= h(report_answer_text($q, $q['answer'])) ?></span><?php endif; ?></td>
              <td class="small"><a href="admin.php?view=exam&amp;id=<?= (int) $e['id'] ?>#questions"><?= h($e['title']) ?></a> · Q<?= $n ?></td>
              <td class="small"><?= h(EXAM_TYPES[$q['type']] ?? $q['type']) ?></td>
              <td><?= ($q['level'] ?? '') !== '' ? '<span class="tag tag-level-' . h($q['level']) . '">' . h(QUESTION_LEVELS[$q['level']] ?? $q['level']) . '</span>' : '' ?></td>
              <td><?= ($q['topic'] ?? '') !== '' ? '<span class="tag tag-topic">' . h($q['topic']) . '</span>' : '' ?></td>
              <td><?= (int) $q['marks'] ?></td>
              <td class="admin-actions"><a class="btn btn-ghost btn-sm" href="admin.php?view=exam&amp;id=<?= (int) $e['id'] ?>#questions">Edit</a>
                <?= $form('qbank_delete', ['exam' => $e['id'], 'qid' => $q['id'], 'f_exam' => $fExam ?: '', 'f_level' => $fLevel, 'f_topic' => $fTopic, 'f_q' => $find],
                          'Delete', 'btn btn-ghost btn-sm admin-danger', 'Delete this question from “' . $e['title'] . '”?') ?></td></tr>
          <?php endforeach; ?></tbody></table></div>
        <?php if (count($rows) > count($shown)): ?><p class="small muted">The first <?= count($shown) ?> are shown: choose an exam or a group to see the others.</p><?php endif; ?>
        <?php endif; ?>
<?php
}

function admin_portal_page_qlevels($csrf, $settings, $form) {
    $marks = level_marks($settings);
    $count = array_fill_keys(array_keys(QUESTION_LEVELS), 0) + ['' => 0];
    foreach (exams_visible() as $e) {
        foreach ($e['questions'] as $q) {
            $count[$q['level'] ?? ''] = ($count[$q['level'] ?? ''] ?? 0) + 1;
        }
    }
    ?>
        <div class="grid grid-3 admin-section-first">
          <?php foreach (QUESTION_LEVELS as $k => $label): ?>
          <a class="card stat level-card level-<?= h($k) ?>" href="admin.php?view=qbank&amp;level=<?= h($k) ?>"><span class="admin-num"><?= (int) $count[$k] ?></span>
            <?= h($label) ?> question(s) · <?= (int) $marks[$k] ?> mark(s) each</a>
          <?php endforeach; ?>
        </div>
        <div class="grid grid-2 admin-section">
          <div class="card">
            <h2>Marks for each level</h2>
            <form method="post" action="admin.php">
              <?= admin_portal_csrf($csrf) ?>
              <div class="admin-form-row">
                <?php foreach (QUESTION_LEVELS as $k => $label): ?>
                <div class="field"><label for="lm-<?= $k ?>"><?= h($label) ?></label>
                  <input id="lm-<?= $k ?>" name="marks_<?= $k ?>" type="number" min="1" max="10" value="<?= (int) $marks[$k] ?>"></div>
                <?php endforeach; ?>
              </div>
              <button class="btn btn-primary" name="action" value="level_marks_save">Save the marks</button>
            </form>
          </div>
          <div class="card">
            <h2>How levels work</h2>
            <ul class="admin-list">
              <li>Give each question a level when you add or edit it (Online Exam → an exam → its questions).</li>
              <li><strong>Marks by level</strong> in an exam gives every question the marks of its level, as set here.</li>
              <li><?= (int) $count[''] ?> question(s) have no level yet: <a href="admin.php?view=qbank&amp;level=none">see them</a>.</li>
              <li>The Online Exam Question Report shows, for each question, how many students got it right.</li>
            </ul>
          </div>
        </div>
<?php
}

function admin_portal_page_qgroups($csrf, $settings, $form) {
    $groups = question_groups();
    ?>
        <div class="card admin-section-first">
          <h2>Add a question group</h2>
          <form method="post" action="admin.php" class="admin-add-row">
            <?= admin_portal_csrf($csrf) ?>
            <div class="field" style="flex:1"><label for="g-name">Name</label><input type="text" id="g-name" name="name" required maxlength="100" placeholder="Atoms and molecules"></div>
            <button class="btn btn-primary btn-sm" name="action" value="qgroup_add">Add</button>
          </form>
          <p class="small muted" style="margin:10px 0 0">A question belongs to a group through its <strong>topic</strong>. Type the group’s name as the topic when you add a question, or pick it from the list.</p>
        </div>
        <div class="admin-section">
          <h2><?= count($groups) ?> group(s)</h2>
          <?php if (!$groups): ?><p class="muted">No groups yet.</p><?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>Group</th><th>Questions</th><th>Levels</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody><?php foreach ($groups as $name => $g): ?>
              <tr><td><strong><?= h($name) ?></strong></td>
                <td><a href="admin.php?view=qbank&amp;topic=<?= h(rawurlencode($name)) ?>"><?= (int) $g['count'] ?></a></td>
                <td><?php foreach ($g['levels'] as $lv => $n): ?><span class="tag tag-level-<?= h($lv) ?>"><?= h(QUESTION_LEVELS[$lv] ?? $lv) ?> <?= (int) $n ?></span><?php endforeach; ?></td>
                <td class="admin-actions">
                  <details><summary class="btn btn-ghost btn-sm">Rename</summary>
                    <form method="post" action="admin.php" class="admin-add-row" style="margin-top:8px">
                      <?= admin_portal_csrf($csrf) ?><input type="hidden" name="old" value="<?= h($name) ?>">
                      <input type="text" name="name" required maxlength="100" value="<?= h($name) ?>" aria-label="New name">
                      <button class="btn btn-primary btn-sm" name="action" value="qgroup_rename">Save</button>
                    </form></details>
                  <?= $form('qgroup_remove', ['old' => $name], 'Remove', 'btn btn-ghost btn-sm admin-danger',
                            'Remove the group “' . $name . '”? Its ' . $g['count'] . ' question(s) stay in their exams, without a topic.') ?></td></tr>
            <?php endforeach; ?></tbody></table></div>
          <?php endif; ?>
        </div>
<?php
}

function admin_portal_page_instructions($csrf, $settings, $form) {
    $list = instructions_all();
    $edit = null;
    foreach ($list as $i) {
        if ($i['id'] === ($_GET['edit'] ?? '')) {
            $edit = $i;
        }
    }
    ?>
        <div class="grid grid-2 admin-section-first">
          <div class="card" id="instruction">
            <h2><?= $edit ? 'Edit the instruction' : 'Add an instruction' ?></h2>
            <form method="post" action="admin.php">
              <?= admin_portal_csrf($csrf) ?><input type="hidden" name="id" value="<?= h($edit['id'] ?? '') ?>">
              <div class="field"><label for="i-title">Name</label><input type="text" id="i-title" name="title" required maxlength="120" value="<?= h($edit['title'] ?? '') ?>" placeholder="Unit test rules"></div>
              <div class="field"><label for="i-text">Instructions for students</label>
                <textarea id="i-text" name="text" rows="7" required maxlength="1500" placeholder="1. The exam has 20 questions and lasts 30 minutes.&#10;2. Each right answer gives 1 mark; there are no marks off.&#10;3. Do not leave the full screen."><?= h($edit['text'] ?? '') ?></textarea></div>
              <button class="btn btn-primary" name="action" value="instruction_save"><?= $edit ? 'Save' : 'Add the instruction' ?></button>
              <?php if ($edit): ?><a class="btn btn-ghost" href="admin.php?view=instructions">Cancel</a><?php endif; ?>
            </form>
          </div>
          <div class="card">
            <h2>How to use them</h2>
            <ul class="admin-list">
              <li>Write the usual rules once here.</li>
              <li>In an exam’s settings, choose one under <strong>Instructions for students</strong>: its text is filled in, and you can still change it for that exam.</li>
              <li>Students read the instructions before they start the exam.</li>
            </ul>
          </div>
        </div>
        <div class="admin-section">
          <h2><?= count($list) ?> instruction(s)</h2>
          <?php if (!$list): ?><p class="muted">None yet.</p><?php else: ?>
          <div class="grid grid-2"><?php foreach ($list as $i): ?>
            <div class="card"><h3 style="margin-top:0"><?= h($i['title']) ?></h3><p class="small" style="white-space:pre-line"><?= h($i['text']) ?></p>
              <div class="btn-row"><a class="btn btn-ghost btn-sm" href="admin.php?view=instructions&amp;edit=<?= h(rawurlencode($i['id'])) ?>#instruction">Edit</a>
                <?= $form('instruction_delete', ['id' => $i['id']], 'Delete', 'btn btn-ghost btn-sm admin-danger', 'Delete the instruction “' . $i['title'] . '”?') ?></div></div>
          <?php endforeach; ?></div>
          <?php endif; ?>
        </div>
<?php
}

function admin_portal_page_import_q($csrf, $settings, $form) {
    $exams = exams_visible();
    $pick = function ($id) use ($exams) {
        $out = '<select id="' . $id . '" name="exam" required><option value="">Choose the exam</option>';
        foreach ($exams as $e) {
            $out .= '<option value="' . (int) $e['id'] . '">' . h($e['title']) . ' (' . count($e['questions']) . ')</option>';
        }
        return $out . '</select>';
    };
    ?>
        <?php if (!$exams): ?><p class="notice notice-info admin-section-first">Make an exam first: <a href="admin.php?view=exam">+ New exam</a>. Then import its questions here.</p><?php endif; ?>
        <div class="grid grid-2 admin-section-first">
          <div class="card">
            <h2>1. From a spreadsheet (CSV)</h2>
            <form method="post" action="admin.php" enctype="multipart/form-data">
              <?= admin_portal_csrf($csrf) ?>
              <div class="field"><label for="iq-exam">Exam</label><?= $pick('iq-exam') ?></div>
              <div class="field"><label for="iq-file">The CSV file (save the sheet as “CSV UTF-8” in Excel or Google Sheets)</label>
                <input id="iq-file" type="file" name="csv" accept=".csv,text/csv,text/plain"></div>
              <div class="field"><label for="iq-text">…or paste the rows</label>
                <textarea id="iq-text" name="csv_text" rows="5" placeholder="question,a,b,c,d,answer,marks,level,topic,explanation&#10;What is H2O?,Salt,Water,Gold,Air,B,1,easy,Chemistry,H2O is water"></textarea></div>
              <button class="btn btn-primary" name="action" value="q_import_csv" data-busy="Importing…">Import the questions</button>
            </form>
            <p class="small muted" style="margin:12px 0 0">Columns: <code>question</code>, the options <code>a</code> to <code>f</code>, <code>answer</code>
              (the letter, or True/False, or the missing word), and if you like <code>type</code> (mcq, true_false, fill_blank), <code>marks</code>,
              <code>level</code> (easy, medium, hard), <code>topic</code> and <code>explanation</code>.</p>
          </div>
          <div class="card">
            <h2>2. Paste a question paper</h2>
            <form method="post" action="admin.php">
              <?= admin_portal_csrf($csrf) ?>
              <div class="field"><label for="ip-exam">Exam</label><?= $pick('ip-exam') ?></div>
              <div class="field"><label for="ip-text">The questions</label>
                <textarea id="ip-text" name="text" rows="9" required placeholder="1. What is the capital of India?&#10;(a) Mumbai (b) New Delhi (c) Kolkata (d) Chennai&#10;Answer: b"></textarea></div>
              <div class="field field-check"><label><input type="checkbox" name="answers_later" value="1"> The answers come later (an answer key)</label></div>
              <button class="btn btn-primary" name="action" value="import_text" data-busy="Reading…">Add the questions</button>
            </form>
            <p class="small muted" style="margin:12px 0 0">To read a PDF question paper with the AI, open the exam: Online Exam → the exam → Add questions → PDF.</p>
          </div>
          <div class="card" id="download-questions">
            <h2>3. Download questions &amp; answers</h2>
            <form method="get" action="admin.php">
              <div class="field"><label for="dq-exam">Exam</label><select id="dq-exam" name="exam">
                <option value="0">All exams</option>
                <?php foreach ($exams as $e): ?><option value="<?= (int) $e['id'] ?>"><?= h($e['title']) ?> (<?= count($e['questions']) ?>)</option><?php endforeach; ?></select></div>
              <input type="hidden" name="auto" value="1">
              <p class="btn-row" style="margin:0"><button class="btn btn-primary" name="download" value="questions">⬇ CSV (spreadsheet)</button>
                <button class="btn btn-ghost" name="print" value="questions" formtarget="_blank">⬇ PDF</button></p>
            </form>
            <p class="small muted" style="margin:12px 0 0">The CSV opens in Excel or Google Sheets and has the columns of box 1, so you can
              change it and import it again. The PDF opens a print window: choose <strong>Save as PDF</strong> (the answers come after each
              question; an answer key at the end, or the questions only, are one click away).</p>
          </div>
        </div>
<?php
}

/* ---- people ---- */

function admin_portal_page_students($csrf, $settings, $form) {
    $students = students_all();
    $edit = admin_can('students');
    $find = form_one_line($_GET['q'] ?? '', 100);
    $class = form_one_line($_GET['class'] ?? '', 20);
    $items = school_items();
    $rows = array_values(array_filter($students, function ($s) use ($find, $class) {
        return ($class === '' || $s['class_level'] === $class) &&
               ($find === '' || stripos(implode(' ', [$s['first_name'], $s['last_name'], $s['email'], $s['phone'], $s['guardian_email'], student_id_of($s)]), $find) !== false);
    }));
    $page = max(1, (int) ($_GET['page'] ?? 1));
    $shown = array_slice(array_reverse($rows), ($page - 1) * ADMIN_PER_PAGE, ADMIN_PER_PAGE);
    $back = ['back_view' => 'students', 'back_q' => $find, 'back_class' => $class];
    ?>
        <datalist id="p-classes"><?php foreach ($items['class'] as $v): ?><option value="<?= h($v) ?>"></option><?php endforeach; ?></datalist>
        <datalist id="p-sections"><?php foreach ($items['section'] as $v): ?><option value="<?= h($v) ?>"></option><?php endforeach; ?></datalist>
        <?php if ($edit): ?>
        <details class="card admin-section-first" id="add"<?= $students ? '' : ' open' ?>>
          <summary><strong>+ Add a student</strong></summary>
          <form method="post" action="admin.php" style="margin-top:14px">
            <?= admin_portal_csrf($csrf) ?>
            <div class="admin-form-row">
              <div class="field"><label for="s-first">First name</label><input type="text" id="s-first" name="first_name" required maxlength="150"></div>
              <div class="field"><label for="s-last">Last name</label><input type="text" id="s-last" name="last_name" maxlength="150"></div>
              <div class="field"><label for="s-email">Email (they log in with it)</label><input id="s-email" name="email" type="email" required maxlength="191"></div>
            </div>
            <div class="admin-form-row">
              <div class="field"><label for="s-phone">Phone</label><input type="text" id="s-phone" name="phone" maxlength="40"></div>
              <div class="field"><label for="s-class">Class</label><input type="text" id="s-class" name="class_level" maxlength="20" list="p-classes"></div>
              <div class="field"><label for="s-section">Section</label><input type="text" id="s-section" name="section" maxlength="40" list="p-sections"></div>
              <div class="field"><label for="s-guard">Parent’s email</label><input id="s-guard" name="guardian_email" type="email" maxlength="191"></div>
            </div>
            <div class="admin-form-row">
              <div class="field"><label for="s-pass">Password (optional)</label><input id="s-pass" name="password" type="text" minlength="8" maxlength="100" autocomplete="off" placeholder="Empty: one is made up, or they choose it"></div>
              <div class="field field-check" style="align-self:end"><label><input type="checkbox" name="send_link" value="1"> No password typed: email them a link to choose their own</label></div>
            </div>
            <button class="btn btn-primary" name="action" value="student_add">Add the student</button>
          </form>
        </details>
        <?php endif; ?>
        <form method="get" action="admin.php" class="admin-filter<?= $edit ? '' : ' admin-section-first' ?>">
          <input type="hidden" name="view" value="students">
          <div class="field"><label for="f-class">Class</label><select id="f-class" name="class"><option value="">All classes</option>
            <?php foreach ($items['class'] as $c): ?><option value="<?= h($c) ?>"<?= $c === $class ? ' selected' : '' ?>><?= h($c) ?></option><?php endforeach; ?></select></div>
          <div class="field"><label for="f-q">Find</label><input id="f-q" type="search" name="q" value="<?= h($find) ?>" placeholder="Name, email, phone or ID"></div>
          <button class="btn btn-primary btn-sm">Show</button>
          <?php if (admin_can('students')): ?><a class="btn btn-ghost btn-sm" href="admin.php?download=registrations">⬇ Spreadsheet</a><?php endif; ?>
        </form>
        <h2><?= count($rows) ?> student(s)</h2>
        <?php if (!$rows): ?><p class="muted">No students<?= $find !== '' || $class !== '' ? ' match' : ' yet' ?>.</p><?php else: ?>
        <div class="admin-table" tabindex="0"><table>
          <thead><tr><th>Student</th><th>ID</th><th>Class</th><th>Parent’s email</th><th>Joined</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
          <tbody><?php foreach ($shown as $s): $name = trim($s['first_name'] . ' ' . $s['last_name']); ?>
            <tr><td><strong><?= h($name) ?></strong><br><span class="small"><a href="mailto:<?= h(rawurlencode($s['email'])) ?>"><?= h($s['email']) ?></a><?= $s['phone'] !== '' ? ' · ' . h($s['phone']) : '' ?></span></td>
              <td class="small nowrap"><?= h(student_id_of($s)) ?></td>
              <td><?= h(trim($s['class_level'] . ($s['section'] !== '' ? ' – ' . $s['section'] : ''))) ?></td>
              <td class="small"><?= h($s['guardian_email']) ?></td>
              <td class="small nowrap"><?= h(substr($s['created'], 0, 10)) ?></td>
              <td class="admin-actions">
                <a class="btn btn-ghost btn-sm" href="marksheet.php?student=<?= h(rawurlencode($s['email'])) ?>" target="_blank" rel="noopener">Marksheet</a>
                <?php if ($edit): ?>
                <details><summary class="btn btn-ghost btn-sm">Edit</summary>
                  <form method="post" action="admin.php" style="margin-top:10px;min-width:260px">
                    <?= admin_portal_csrf($csrf) ?><input type="hidden" name="email" value="<?= h($s['email']) ?>">
                    <?php foreach ($back as $k => $v): ?><input type="hidden" name="<?= $k ?>" value="<?= h($v) ?>"><?php endforeach; ?>
                    <div class="field"><label>First name<input type="text" name="first_name" required maxlength="150" value="<?= h($s['first_name']) ?>"></label></div>
                    <div class="field"><label>Last name<input type="text" name="last_name" maxlength="150" value="<?= h($s['last_name']) ?>"></label></div>
                    <div class="field"><label>Phone<input type="text" name="phone" maxlength="40" value="<?= h($s['phone']) ?>"></label></div>
                    <div class="field"><label>Class<input type="text" name="class_level" maxlength="20" list="p-classes" value="<?= h($s['class_level']) ?>"></label></div>
                    <div class="field"><label>Section<input type="text" name="section" maxlength="40" list="p-sections" value="<?= h($s['section']) ?>"></label></div>
                    <div class="field"><label>Parent’s email<input name="guardian_email" type="email" maxlength="191" value="<?= h($s['guardian_email']) ?>"></label></div>
                    <button class="btn btn-primary btn-sm" name="action" value="student_edit">Save</button>
                  </form>
                </details>
                <?= $form('student_newpass', ['email' => $s['email']] + $back, 'New password', 'btn btn-ghost btn-sm', 'Make a new password for ' . $name . '? The old one stops working.') ?>
                <?= $form('student_link', ['email' => $s['email']] + $back, 'Password link', 'btn btn-ghost btn-sm', 'Email ' . $name . ' a link to choose a new password?') ?>
                <?= $form('student_delete', ['email' => $s['email']], 'Remove', 'btn btn-ghost btn-sm admin-danger', 'Remove the account of ' . $name . '? They can no longer log in. Their results stay.') ?>
                <?php endif; ?></td></tr>
          <?php endforeach; ?></tbody></table></div>
        <?= admin_pages(count($rows), $page, ['view' => 'students', 'q' => $find, 'class' => $class]) ?>
        <?php endif; ?>
<?php
}

function admin_portal_page_parents($csrf, $settings, $form) {
    $edit = admin_can('students');
    $accounts = parent_accounts();
    $guardians = parents_all();
    $all = [];
    foreach ($guardians as $email => $g) {
        $all[$email] = ['email' => $email, 'children' => $g['children'], 'account' => $accounts[$email] ?? null];
    }
    foreach ($accounts as $email => $p) {
        $all[$email] = $all[$email] ?? ['email' => $email, 'children' => [], 'account' => $p];
    }
    ksort($all);
    $missing = count(array_filter($all, function ($p) { return !$p['account']; }));
    ?>
        <?php if (!site_addon('parents', $settings)): ?><p class="notice admin-error admin-section-first">The parent portal is turned off (Administrator → Addons): parents cannot sign in.</p><?php endif; ?>
        <div class="grid grid-2 admin-section-first">
          <?php if ($edit): ?>
          <div class="card">
            <h2>Add a parent</h2>
            <form method="post" action="admin.php">
              <?= admin_portal_csrf($csrf) ?>
              <div class="admin-form-row">
                <div class="field"><label for="pa-name">Name</label><input type="text" id="pa-name" name="name" maxlength="150"></div>
                <div class="field"><label for="pa-email">Email</label><input id="pa-email" name="email" type="email" required maxlength="191"></div>
              </div>
              <div class="admin-form-row">
                <div class="field"><label for="pa-phone">Phone</label><input type="text" id="pa-phone" name="phone" maxlength="40"></div>
                <div class="field"><label for="pa-pass">Password (optional)</label><input id="pa-pass" name="password" type="text" minlength="8" maxlength="100" autocomplete="off" placeholder="Empty: they get a link to choose it"></div>
              </div>
              <button class="btn btn-primary" name="action" value="parent_add">Add the parent</button>
            </form>
            <p class="small muted" style="margin:10px 0 0">A child is linked to a parent by the <strong>parent’s email</strong> in the child’s account (Student → Edit).</p>
          </div>
          <?php endif; ?>
          <div class="card">
            <h2>The parent portal</h2>
            <ul class="admin-list">
              <li>Parents sign in at <a href="parent.php" target="_blank" rel="noopener">parent.php</a> (also on the Log in page).</li>
              <li>They see each child’s results, marksheet, certificates and the notices.</li>
              <li>A parent whose email a student gave can ask for a sign-in link there by themselves.</li>
              <?php if ($edit && $missing): ?><li><?= $form('parents_invite', [], 'Make sign-ins for all ' . $missing . ' and email the links', 'btn btn-primary btn-sm',
                  'Make a sign-in for each of the ' . $missing . ' parent email(s) without one, and email each a link to choose a password?') ?></li><?php endif; ?>
            </ul>
          </div>
        </div>
        <h2 class="admin-section"><?= count($all) ?> parent(s)</h2>
        <?php if (!$all): ?><p class="muted">No parents yet. When students give a parent’s email, it shows here.</p><?php else: ?>
        <div class="admin-table" tabindex="0"><table>
          <thead><tr><th>Parent</th><th>Children</th><th>Sign-in</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
          <tbody><?php foreach ($all as $email => $p): $a = $p['account']; ?>
            <tr><td><?= $a && $a['name'] !== '' ? '<strong>' . h($a['name']) . '</strong><br>' : '' ?><span class="small"><a href="mailto:<?= h(rawurlencode($email)) ?>"><?= h($email) ?></a><?= $a && $a['phone'] !== '' ? ' · ' . h($a['phone']) : '' ?></span></td>
              <td class="small"><?php foreach ($p['children'] as $c): ?><?= h(trim($c['first_name'] . ' ' . $c['last_name'])) ?><?= $c['class_level'] !== '' ? ' (' . h($c['class_level']) . ')' : '' ?><br><?php endforeach; ?>
                <?= $p['children'] ? '' : '<span class="muted">None linked yet</span>' ?></td>
              <td class="small"><?php if (!$a): ?><span class="tag tag-orange">No sign-in</span>
                <?php else: ?><?= $a['active'] ? '<span class="tag tag-green">On</span>' : '<span class="tag tag-orange">Off</span>' ?>
                  <?= $a['password'] === '' ? '<br><span class="muted">Password not chosen yet</span>' : '' ?>
                  <br><span class="muted">Last sign-in: <?= $a['last_login'] !== '' ? h($a['last_login']) : 'never' ?></span><?php endif; ?></td>
              <td class="admin-actions"><?php if ($edit): ?>
                <?php if (!$a): ?>
                  <?= $form('parent_add', ['email' => $email], 'Make sign-in', 'btn btn-primary btn-sm', 'Make a sign-in for ' . $email . ' and email a link to choose the password?') ?>
                <?php else: ?>
                  <details><summary class="btn btn-ghost btn-sm">Edit</summary>
                    <form method="post" action="admin.php" style="margin-top:10px;min-width:240px">
                      <?= admin_portal_csrf($csrf) ?><input type="hidden" name="email" value="<?= h($email) ?>">
                      <div class="field"><label>Name<input type="text" name="name" maxlength="150" value="<?= h($a['name']) ?>"></label></div>
                      <div class="field"><label>Phone<input type="text" name="phone" maxlength="40" value="<?= h($a['phone']) ?>"></label></div>
                      <div class="field field-check"><label><input type="checkbox" name="off" value="1"<?= $a['active'] ? '' : ' checked' ?>> Turned off (cannot sign in)</label></div>
                      <button class="btn btn-primary btn-sm" name="action" value="parent_edit">Save</button>
                    </form></details>
                  <?= $form('parent_newpass', ['email' => $email], 'New password', 'btn btn-ghost btn-sm', 'Make a new password for ' . $email . '?') ?>
                  <?= $form('parent_link', ['email' => $email], 'Password link', 'btn btn-ghost btn-sm', 'Email ' . $email . ' a link to choose a password?') ?>
                  <?= $form('parent_delete', ['email' => $email], 'Remove', 'btn btn-ghost btn-sm admin-danger', 'Remove the sign-in of ' . $email . '? The children’s accounts stay.') ?>
                <?php endif; ?>
              <?php endif; ?></td></tr>
          <?php endforeach; ?></tbody></table></div>
        <?php endif; ?>
<?php
}

function admin_portal_page_academic($csrf, $settings, $form) {
    $kind = isset(SCHOOL_KINDS[$_GET['kind'] ?? '']) ? $_GET['kind'] : 'class';
    $items = school_items();
    $edit = admin_can('students');
    $students = students_all();
    $count = [];
    foreach ($students as $s) {
        $key = $kind === 'class' ? $s['class_level'] : ($kind === 'section' ? $s['section'] : '');
        $count[$key] = ($count[$key] ?? 0) + 1;
    }
    $examCount = [];
    foreach (exams_visible() as $e) {
        $key = $kind === 'subject' ? $e['subject'] : ($kind === 'class' ? $e['class_level'] : '');
        $examCount[$key] = ($examCount[$key] ?? 0) + 1;
    }
    $one = ['class' => 'class', 'section' => 'section', 'subject' => 'subject'][$kind];
    ?>
        <nav class="admin-tabs admin-section-first" aria-label="Academic">
          <?php foreach (SCHOOL_KINDS as $k => $label): if (!admin_can('owner') && $k !== 'subject') { continue; } ?>
          <a href="admin.php?view=academic&amp;kind=<?= $k ?>"<?= $k === $kind ? ' aria-current="page"' : '' ?>><?= h($label) ?> (<?= count($items[$k]) ?>)</a><?php endforeach; ?>
          <?php if (admin_can('students')): ?><a href="admin.php?view=school">Classes &amp; students</a><?php endif; ?>
        </nav>
        <div class="grid grid-2">
          <div class="card">
            <h2><?= h(SCHOOL_KINDS[$kind]) ?></h2>
            <?php if (!$items[$kind]): ?><p class="muted">None yet.</p><?php else: ?>
            <div class="admin-table" tabindex="0"><table>
              <thead><tr><th><?= h(ucfirst($one)) ?></th><?php if ($kind !== 'subject'): ?><th>Students</th><?php endif; ?><?php if ($kind !== 'section'): ?><th>Exams</th><?php endif; ?><?php if ($edit): ?><th><span class="visually-hidden">Remove</span></th><?php endif; ?></tr></thead>
              <tbody><?php foreach ($items[$kind] as $name): ?>
                <tr><td><strong><?= h($name) ?></strong></td>
                  <?php if ($kind !== 'subject'): ?><td><?php if ($kind === 'class'): ?><a href="admin.php?view=students&amp;class=<?= h(rawurlencode($name)) ?>"><?= (int) ($count[$name] ?? 0) ?></a><?php else: ?><?= (int) ($count[$name] ?? 0) ?><?php endif; ?></td><?php endif; ?>
                  <?php if ($kind !== 'section'): ?><td><?= (int) ($examCount[$name] ?? 0) ?></td><?php endif; ?>
                  <?php if ($edit): ?><td class="admin-actions"><?= $form('academic_delete', ['kind' => $kind, 'name' => $name], 'Remove', 'btn btn-ghost btn-sm admin-danger',
                      'Take “' . $name . '” off the list? Students and exams keep what they have.') ?></td><?php endif; ?></tr>
              <?php endforeach; ?></tbody></table></div>
            <?php endif; ?>
          </div>
          <?php if ($edit): ?>
          <div class="card">
            <h2>Add a <?= h($one) ?></h2>
            <form method="post" action="admin.php" class="admin-add-row">
              <?= admin_portal_csrf($csrf) ?><input type="hidden" name="kind" value="<?= h($kind) ?>">
              <div class="field" style="flex:1"><label for="ac-name">Name</label><input type="text" id="ac-name" name="name" required maxlength="100"
                placeholder="<?= h(['class' => '10', 'section' => 'A', 'subject' => 'Physical Science'][$kind]) ?>"></div>
              <button class="btn btn-primary btn-sm" name="action" value="academic_add">Add</button>
            </form>
            <p class="small muted" style="margin:10px 0 0">The lists are offered when you add students, exams, library PDFs and teachers.</p>
          </div>
          <?php endif; ?>
        </div>
<?php
}

/* ---- reports: ID cards ---- */

function admin_portal_page_idcards($csrf, $settings, $form) {
    $items = school_items();
    $class = form_one_line($_GET['class'] ?? '', 20);
    $section = form_one_line($_GET['section'] ?? '', 40);
    $find = form_one_line($_GET['q'] ?? '', 100);
    $year = form_one_line($_GET['year'] ?? date('Y') . '–' . (date('y') + 1), 20);
    $students = array_values(array_filter(students_all(), function ($s) use ($class, $section, $find) {
        return ($class === '' || $s['class_level'] === $class) && ($section === '' || $s['section'] === $section) &&
               ($find === '' || stripos($s['first_name'] . ' ' . $s['last_name'] . ' ' . $s['email'] . ' ' . student_id_of($s), $find) !== false);
    }));
    usort($students, function ($a, $b) { return strnatcasecmp($a['first_name'] . $a['last_name'], $b['first_name'] . $b['last_name']); });
    $students = array_slice($students, 0, 300);
    list($host) = form_site_host();
    $site = form_one_line($settings['site_name'] ?? 'Student Cart Online', 80);
    ?>
        <form method="get" action="admin.php" class="admin-filter admin-section-first no-print">
          <input type="hidden" name="view" value="idcards">
          <div class="field"><label for="id-class">Class</label><select id="id-class" name="class"><option value="">All</option>
            <?php foreach ($items['class'] as $c): ?><option value="<?= h($c) ?>"<?= $c === $class ? ' selected' : '' ?>><?= h($c) ?></option><?php endforeach; ?></select></div>
          <div class="field"><label for="id-sec">Section</label><select id="id-sec" name="section"><option value="">All</option>
            <?php foreach ($items['section'] as $c): ?><option value="<?= h($c) ?>"<?= $c === $section ? ' selected' : '' ?>><?= h($c) ?></option><?php endforeach; ?></select></div>
          <div class="field"><label for="id-q">Student</label><input id="id-q" type="search" name="q" value="<?= h($find) ?>" placeholder="Name, email or ID"></div>
          <div class="field"><label for="id-year">Session</label><input type="text" id="id-year" name="year" value="<?= h($year) ?>" maxlength="20" style="max-width:9em"></div>
          <button class="btn btn-primary btn-sm">Show</button>
          <button type="button" class="btn btn-ghost btn-sm" data-print>🖨️ Print the cards</button>
        </form>
        <p class="muted small no-print"><?= count($students) ?> card(s). Print on A4: 8 cards a page; cut along the lines.</p>
        <?php if (!$students): ?><p class="muted">No students match.</p><?php else: ?>
        <div class="id-cards">
          <?php foreach ($students as $s): $name = trim($s['first_name'] . ' ' . $s['last_name']); ?>
          <div class="id-card">
            <div class="id-card-top"><?= site_logo_html($settings) ?></div>
            <div class="id-card-body">
              <div class="id-card-photo" aria-hidden="true"><?= h(strtoupper(substr($s['first_name'], 0, 1) . substr($s['last_name'], 0, 1))) ?></div>
              <div>
                <strong class="id-card-name"><?= h($name) ?></strong>
                <dl>
                  <dt>ID</dt><dd><?= h(student_id_of($s)) ?></dd>
                  <dt>Class</dt><dd><?= h(trim($s['class_level'] . ($s['section'] !== '' ? ' – ' . $s['section'] : '')) ?: '–') ?></dd>
                  <?php if ($s['phone'] !== ''): ?><dt>Phone</dt><dd><?= h($s['phone']) ?></dd><?php endif; ?>
                  <dt>Session</dt><dd><?= h($year) ?></dd>
                </dl>
              </div>
            </div>
            <div class="id-card-foot"><?= h($site) ?> · <?= h($host) ?></div>
          </div>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>
<?php
}

/* ---- the study library ---- */

function admin_portal_page_library($csrf, $settings, $form) {
    $items = array_values(array_filter(library_all(), function ($it) { return owner_visible($it['owner']); }));   // a teacher: only their own PDFs
    $edit = isset($_GET['edit']) ? library_get_mine($_GET['edit']) : null;
    $lists = school_items();
    $staff = $GLOBALS['admin_staff'] ?? null;
    ?>
        <?php if (!site_addon('library', $settings)): ?><p class="notice admin-error admin-section-first">The study library is turned off (Administrator → Addons): students do not see it.</p><?php endif; ?>
        <datalist id="l-subjects"><?php foreach ($lists['subject'] as $v): ?><option value="<?= h($v) ?>"></option><?php endforeach; ?></datalist>
        <datalist id="l-classes"><?php foreach ($lists['class'] as $v): ?><option value="<?= h($v) ?>"></option><?php endforeach; ?></datalist>
        <div class="grid grid-2 admin-section-first">
          <div class="card" id="pdf" data-shop-upload data-chunk-action="library_chunk" data-max-bytes="<?= LIBRARY_MAX_BYTES ?>" data-chunk-bytes="<?= admin_chunk_bytes(ADMIN_BIG_CHUNK_MAX) ?>">
            <h2><?= $edit ? 'Edit “' . h($edit['title']) . '”' : 'Upload a PDF' ?></h2>
            <form method="post" action="admin.php">
              <?= admin_portal_csrf($csrf) ?><input type="hidden" name="action" value="library_save">
              <input type="hidden" name="id" value="<?= h($edit['id'] ?? '') ?>">
              <input type="hidden" name="upload" value="" data-upload-id><input type="hidden" name="upload_name" value="" data-upload-name>
              <div class="admin-form-row">
                <div class="field"><label for="l-kind">What is it?</label><select id="l-kind" name="kind"><?php foreach (LIBRARY_KINDS as $k => $l): ?>
                  <option value="<?= $k ?>"<?= ($edit['kind'] ?? '') === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
                <div class="field"><label for="l-subject">Subject</label><input type="text" id="l-subject" name="subject" maxlength="100" list="l-subjects" value="<?= h($edit['subject'] ?? ($staff['subject'] ?? '')) ?>"></div>
                <div class="field"><label for="l-class">Class</label><input type="text" id="l-class" name="class_level" maxlength="20" list="l-classes" value="<?= h($edit['class_level'] ?? '') ?>"></div>
              </div>
              <div class="field"><label for="l-title">Title</label><input type="text" id="l-title" name="title" required maxlength="200" value="<?= h($edit['title'] ?? '') ?>" placeholder="Class 10 Physical Science – Chapter 2 notes"></div>
              <div class="field"><label for="l-desc">A few words for students (optional)</label><textarea id="l-desc" name="description" rows="2" maxlength="2000"><?= h($edit['description'] ?? '') ?></textarea></div>
              <div class="field"><label for="l-file"><?= $edit ? 'A new PDF (optional: keeps the old one when empty)' : 'The PDF (up to ' . h(shop_size_text(LIBRARY_MAX_BYTES)) . ')' ?></label>
                <input id="l-file" type="file" accept="application/pdf,.pdf" data-upload-file<?= $edit ? '' : ' required' ?>>
                <div class="shop-progress" hidden data-upload-bar><div></div></div>
                <p class="small" role="status" aria-live="polite" data-upload-status></p></div>
              <div class="field field-check"><label><input type="checkbox" name="published" value="1"<?= !$edit || $edit['published'] ? ' checked' : '' ?>> Students can see it</label></div>
              <button class="btn btn-primary" type="submit" data-upload-submit><?= $edit ? 'Save' : 'Upload to the library' ?></button>
              <?php if ($edit): ?><a class="btn btn-ghost" href="admin.php?view=library">Cancel</a><?php endif; ?>
            </form>
          </div>
          <div class="card">
            <h2>How the library works</h2>
            <ul class="admin-list">
              <li>Only <strong>PDF</strong> files: books, notes and question banks.</li>
              <li>Big PDFs upload in small parts, so a slow connection is fine. Keep the page open until it says “Saved”.</li>
              <li>Signed-in students see the library in <a href="library.php" target="_blank" rel="noopener">library.php</a> and in My account, and read or download free.</li>
              <li>To sell a PDF instead, put it in the Shop.</li>
            </ul>
          </div>
        </div>
        <div class="admin-section" id="list">
          <h2><?= count($items) ?> PDF(s)</h2>
          <?php if (!$items): ?><p class="muted">Nothing in the library yet.</p><?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>Title</th><th>Type</th><th>Subject / class</th><th>Size</th><th>Downloads</th><th>Uploaded</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody><?php foreach ($items as $it): ?>
              <tr><td><strong><?= h($it['title']) ?></strong> <?= $it['published'] ? '<span class="tag tag-green">Shown</span>' : '<span class="tag tag-orange">Hidden</span>' ?>
                  <?= $it['description'] !== '' ? '<br><span class="small muted">' . h(text_cut($it['description'], 120)) . '</span>' : '' ?></td>
                <td><span class="tag tag-<?= h($it['kind']) ?>"><?= h(LIBRARY_KINDS[$it['kind']]) ?></span></td>
                <td class="small"><?= h(trim($it['subject'] . ($it['class_level'] !== '' ? ' · Class ' . $it['class_level'] : ''), ' ·')) ?></td>
                <td class="small nowrap"><?= h(shop_size_text($it['file_size'])) ?></td>
                <td><?= (int) $it['downloads'] ?></td>
                <td class="small"><?= h(substr($it['created'], 0, 10)) ?><br><span class="muted"><?= h($it['uploaded_by']) ?></span></td>
                <td class="admin-actions">
                  <a class="btn btn-ghost btn-sm" href="admin.php?view=library&amp;file=<?= h(rawurlencode($it['id'])) ?>" target="_blank" rel="noopener">Open</a>
                  <a class="btn btn-ghost btn-sm" href="admin.php?view=library&amp;edit=<?= h(rawurlencode($it['id'])) ?>#pdf">Edit</a>
                  <?= $form('library_publish', ['id' => $it['id']], $it['published'] ? 'Hide' : 'Show', 'btn btn-ghost btn-sm') ?>
                  <?= $form('library_delete', ['id' => $it['id']], 'Delete', 'btn btn-ghost btn-sm admin-danger', 'Delete “' . $it['title'] . '” from the library? The PDF is removed from the server.') ?></td></tr>
            <?php endforeach; ?></tbody></table></div>
          <?php endif; ?>
        </div>
<?php
}

/* Opens a library PDF for the admin (admin.php?view=library&file=…). */
function admin_portal_get($view) {
    if ($view === 'library' && isset($_GET['file'])) {
        $it = library_get((string) $_GET['file']);
        $path = $it ? shop_path('files', $it['file_path']) : null;
        if (!$path) {
            http_response_code(404);
            exit;
        }
        session_write_close();
        shop_stream_file($path, shop_clean_file_name($it['file_name']), true);
    }
}

/* ---- administrator ---- */

function admin_portal_page_import($csrf, $settings, $form) {
    $result = $_SESSION['import_result'] ?? null;
    unset($_SESSION['import_result']);
    $examples = [
        'students' => "first name,last name,email,phone,class,section,guardian email,password\nRiya,Das,riya@example.com,9800000000,10,A,parent@example.com,",
        'parents' => "name,email,phone,password\nAnita Das,parent@example.com,9800000001,",
        'teachers' => "name,email,phone,subject,role,password\nS. Roy,roy@example.com,9800000002,Mathematics,teacher,",
    ];
    ?>
        <?php if ($result): ?>
        <div class="card admin-section-first" id="result">
          <div class="admin-head"><h2 style="margin:0">What was imported (<?= h(ADMIN_IMPORT_KINDS[$result['kind']]) ?>)</h2>
            <button type="button" class="btn btn-ghost btn-sm" data-print>🖨️ Print</button></div>
          <div class="admin-table" tabindex="0"><table><thead><tr><th>Row</th><th>Email</th><th>Result</th></tr></thead>
            <tbody><?php foreach ($result['rows'] as $r): ?><tr><td><?= (int) $r[0] ?></td><td><?= h($r[1]) ?></td><td><?= h($r[2]) ?></td></tr><?php endforeach; ?></tbody></table></div>
        </div>
        <?php endif; ?>
        <div class="grid grid-2 <?= $result ? 'admin-section' : 'admin-section-first' ?>">
          <div class="card">
            <h2>Import from a spreadsheet</h2>
            <form method="post" action="admin.php" enctype="multipart/form-data">
              <?= admin_portal_csrf($csrf) ?>
              <div class="field"><label for="im-kind">Who</label><select id="im-kind" name="kind"><?php foreach (ADMIN_IMPORT_KINDS as $k => $l): ?><option value="<?= $k ?>"><?= h($l) ?></option><?php endforeach; ?></select></div>
              <div class="field"><label for="im-file">The CSV file</label><input id="im-file" type="file" name="csv" accept=".csv,text/csv,text/plain"></div>
              <div class="field"><label for="im-text">…or paste the rows (the first row has the column names)</label><textarea id="im-text" name="csv_text" rows="6"></textarea></div>
              <div class="field field-check"><label><input type="checkbox" name="send_link" value="1"> Rows without a password: email each person a link to choose their own (else a password is made up and shown once)</label></div>
              <button class="btn btn-primary" name="action" value="import_csv" data-busy="Importing…">Import</button>
            </form>
          </div>
          <div class="card">
            <h2>Column names</h2>
            <?php foreach ($examples as $k => $ex): ?>
            <h3 class="small" style="margin:12px 0 4px"><?= h(ADMIN_IMPORT_KINDS[$k]) ?></h3>
            <pre class="admin-code"><?= h($ex) ?></pre>
            <?php endforeach; ?>
            <p class="small muted">Save the sheet as “CSV UTF-8”. Up to <?= ADMIN_IMPORT_MAX_ROWS ?> rows at a time. People who already have an account are skipped.
              Teachers’ roles: teacher, class_teacher, office, manager.</p>
          </div>
        </div>
<?php
}

function admin_portal_page_admins($csrf, $settings, $form) {
    $admins = array_values(array_filter(staff_all(), function ($s) { return $s['role'] === 'admin'; }));
    $me = $GLOBALS['admin_staff']['email'] ?? '';
    ?>
        <div class="grid grid-2 admin-section-first">
          <div class="card">
            <h2>Add a system admin</h2>
            <form method="post" action="admin.php">
              <?= admin_portal_csrf($csrf) ?><input type="hidden" name="role" value="admin"><input type="hidden" name="back_view" value="admins">
              <?php foreach (array_keys(STAFF_SECTIONS) as $p): ?><input type="hidden" name="perm[]" value="<?= h($p) ?>"><?php endforeach; ?>
              <div class="admin-form-row">
                <div class="field"><label for="ad-name">Name</label><input type="text" id="ad-name" name="name" required maxlength="150"></div>
                <div class="field"><label for="ad-email">Email (they sign in with it)</label><input id="ad-email" name="email" type="email" required maxlength="191"></div>
              </div>
              <div class="admin-form-row">
                <div class="field"><label for="ad-phone">Phone (optional)</label><input type="text" id="ad-phone" name="phone" maxlength="40"></div>
                <div class="field"><label for="ad-pass">Password (optional)</label><input id="ad-pass" name="password" type="text" minlength="8" maxlength="100" autocomplete="off" placeholder="Empty: they choose it"></div>
              </div>
              <div class="field field-check"><label><input type="checkbox" name="send_email" value="1" checked> Email them how to sign in (no password typed: a link to choose their own)</label></div>
              <button class="btn btn-primary" name="action" value="staff_add">Add the system admin</button>
            </form>
          </div>
          <div class="card">
            <h2>About system admins</h2>
            <ul class="admin-list">
              <li>A system admin can do everything you can: exams, people, passwords, settings and backups.</li>
              <li>They sign in at admin.html with their <strong>email</strong> and password.</li>
              <li>The main admin password (Settings → Change admin password) stays yours.</li>
              <li>For teachers who should see only some parts, use <a href="admin.php?view=teachers">Teacher</a> instead.</li>
            </ul>
          </div>
        </div>
        <h2 class="admin-section"><?= count($admins) ?> system admin(s)</h2>
        <?php if (!$admins): ?><p class="muted">Only you so far.</p><?php else: ?>
        <div class="admin-table" tabindex="0"><table>
          <thead><tr><th>Name</th><th>Last sign-in</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
          <tbody><?php foreach ($admins as $s): ?>
            <tr><td><strong><?= h($s['name']) ?></strong> <?= $s['active'] ? '' : '<span class="tag tag-orange">Off</span>' ?><br><span class="small"><?= h($s['email']) ?><?= $s['phone'] !== '' ? ' · ' . h($s['phone']) : '' ?></span></td>
              <td class="small"><?= $s['last_login'] !== '' ? h($s['last_login']) : '<span class="muted">never</span>' ?></td>
              <td class="admin-actions">
                <?= $form('staff_password', ['email' => $s['email'], 'send_email' => '1', 'back_view' => 'admins'], 'New password', 'btn btn-ghost btn-sm', 'Make a new password for ' . $s['name'] . ' and email it to them?') ?>
                <?= $form('staff_link', ['email' => $s['email'], 'back_view' => 'admins'], 'Password link', 'btn btn-ghost btn-sm', 'Email ' . $s['name'] . ' a link to choose a new password?') ?>
                <?php if ($s['email'] !== $me): ?><?= $form('staff_delete', ['email' => $s['email'], 'back_view' => 'admins'], 'Remove', 'btn btn-ghost btn-sm admin-danger', 'Remove ' . $s['name'] . '? They can no longer sign in.') ?><?php endif; ?></td></tr>
          <?php endforeach; ?></tbody></table></div>
        <?php endif; ?>
<?php
}

function admin_portal_page_passwords($csrf, $settings, $form) {
    ?>
        <div class="grid grid-2 admin-section-first">
          <div class="card">
            <h2>Give someone a new password</h2>
            <form method="post" action="admin.php" data-reset-form>
              <?= admin_portal_csrf($csrf) ?>
              <div class="admin-form-row">
                <div class="field"><label for="rp-who">Who</label><select id="rp-who" name="who">
                  <option value="staff">Teacher or system admin</option><option value="student">Student</option><option value="parent">Parent</option></select></div>
                <div class="field"><label for="rp-email">Their email</label><input id="rp-email" name="email" type="email" required maxlength="191" list="rp-emails"></div>
              </div>
              <fieldset class="admin-fieldset"><legend>How</legend>
                <div class="field field-check"><label><input type="radio" name="how" value="make" checked> Make up a password and show it to me</label></div>
                <div class="field field-check"><label><input type="radio" name="how" value="type"> I type the password:</label>
                  <input name="password" type="text" minlength="8" maxlength="100" autocomplete="off" aria-label="The new password" style="margin-top:6px"></div>
                <div class="field field-check"><label><input type="radio" name="how" value="link"> Email them a link to choose their own</label></div>
              </fieldset>
              <button class="btn btn-primary" name="action" value="reset_any" data-busy="Saving…">Set the password</button>
            </form>
            <datalist id="rp-emails"><?php foreach (array_merge(array_column(staff_all(), 'email'), array_keys(students_all()), array_keys(parent_accounts())) as $e): ?><option value="<?= h($e) ?>"></option><?php endforeach; ?></datalist>
          </div>
          <div class="card">
            <h2>Passwords on this website</h2>
            <ul class="admin-list">
              <li><strong>Main admin</strong> (you): <a href="admin.php?view=settings#password">Settings → Change admin password</a>.</li>
              <li><strong>System admins and teachers</strong> sign in at admin.html; they change their own password in <em>My Password</em>.</li>
              <li><strong>Students</strong> log in at login.html and change theirs in My account (or “Forgot your password?”).</li>
              <li><strong>Parents</strong> sign in at parent.php and change theirs there (or “First time / forgot”).</li>
              <li>Remove a person: <a href="admin.php?view=admins">System Admin</a>, <a href="admin.php?view=teachers">Teacher</a>,
                <a href="admin.php?view=students">Student</a> or <a href="admin.php?view=parents">Parents</a> → Remove.</li>
            </ul>
          </div>
        </div>
<?php
}

function admin_portal_page_permissions($csrf, $settings, $form) {
    $perms = role_perms();
    ?>
        <form method="post" action="admin.php" class="card admin-section-first">
          <?= admin_portal_csrf($csrf) ?>
          <div class="admin-table" tabindex="0"><table class="admin-perms">
            <thead><tr><th>May use</th><?php foreach (STAFF_ROLES as $k => $r): if ($k === 'admin') { continue; } ?><th><?= h($r[0]) ?></th><?php endforeach; ?></tr></thead>
            <tbody><?php foreach (STAFF_SECTIONS as $sec => $label): ?>
              <tr><td><?= h($label) ?></td><?php foreach (STAFF_ROLES as $k => $r): if ($k === 'admin') { continue; } ?>
                <td><input type="checkbox" name="perm[<?= h($k) ?>][]" value="<?= h($sec) ?>"<?= in_array($sec, $perms[$k], true) ? ' checked' : '' ?> aria-label="<?= h($r[0] . ': ' . $label) ?>"></td><?php endforeach; ?></tr>
            <?php endforeach; ?></tbody></table></div>
          <div class="field field-check"><label><input type="checkbox" name="apply" value="1"> Also change everyone who has these roles now (else only new teachers get them; each teacher can still be changed in Teacher → Edit)</label></div>
          <button class="btn btn-primary" name="action" value="perms_save">Save permissions</button>
          <p class="small muted" style="margin:12px 0 0">System admins may use everything. Teachers never see Settings, Administrator, or the passwords of others.</p>
        </form>
<?php
}

function admin_portal_page_addons($csrf, $settings, $form) {
    ?>
        <form method="post" action="admin.php" class="admin-section-first">
          <?= admin_portal_csrf($csrf) ?>
          <div class="grid grid-2">
            <?php foreach (ADDONS as $k => $a): $on = site_addon($k, $settings); ?>
            <label class="card addon-card">
              <span class="addon-switch"><input type="checkbox" name="addon[<?= h($k) ?>]" value="1"<?= $on ? ' checked' : '' ?>> <strong><?= h($a[0]) ?></strong></span>
              <span class="small muted"><?= h($a[1]) ?></span>
              <span class="tag <?= $on ? 'tag-green' : 'tag-orange' ?>"><?= $on ? 'On' : 'Off' ?></span>
            </label>
            <?php endforeach; ?>
          </div>
          <button class="btn btn-primary" name="action" value="addons_save" style="margin-top:18px">Save add-ons</button>
        </form>
<?php
}

function admin_portal_page_update($csrf, $settings, $form) {
    $schema = '';
    $counts = [];
    $problem = '';
    try {
        $schema = (string) db_meta('schema');
        $counts = db_counts();
    } catch (DbUnavailable | PDOException $e) {
        $problem = $e->getMessage();
    }
    $check = tools_check($settings);
    $up = $schema === DB_SCHEMA_VERSION;
    ?>
        <div class="grid grid-3 admin-stats admin-section-first">
          <div class="card stat"><span class="admin-num">v<?= h(DB_SCHEMA_VERSION) ?></span>Website version (database layout)</div>
          <div class="card stat"><span class="admin-num<?= $up ? '' : ' admin-warn' ?>"><?= $up ? '✓' : '!' ?></span><?= $up ? 'The database is up to date' : 'The database needs updating' ?></div>
          <div class="card stat"><span class="admin-num<?= $check['problems'] ? ' admin-warn' : '' ?>"><?= (int) $check['problems'] ?></span>Problems with the website’s files</div>
        </div>
        <div class="grid grid-2 admin-section">
          <div class="card">
            <h2>Database</h2>
            <?php if ($problem): ?><p class="notice admin-error"><?= h($problem) ?></p><?php endif; ?>
            <p class="small"><?= h(db_describe(db_config($settings))) ?> · PHP <?= h(PHP_VERSION) ?></p>
            <?php if ($counts): ?><p class="small muted"><?= h(db_count_text($counts)) ?>.</p><?php endif; ?>
            <form method="post" action="admin.php"><?= admin_portal_csrf($csrf) ?>
              <button class="btn btn-primary" name="action" value="db_check" data-busy="Checking…">Check and update the database</button></form>
            <p class="small muted" style="margin:12px 0 0">Adds any table or column a newer version of the website needs. Nothing is deleted. A backup first:
              <a href="admin.php?download=database">Backup (download)</a>.</p>
          </div>
          <div class="card">
            <h2>Updating the website</h2>
            <ol class="admin-list">
              <li>Download a backup of the database (above).</li>
              <li>In cPanel → File Manager, upload the new website zip into public_html and extract it (replace the old files). Your settings and data stay.</li>
              <li>Open this page again: the database is updated by itself; the button above does it at once.</li>
              <li>Then open the <a href="admin.php?view=check">Website check</a>.</li>
            </ol>
          </div>
        </div>
<?php
}

function admin_portal_page_me($csrf, $settings, $form) {
    $staff = $GLOBALS['admin_staff'] ?? null;
    ?>
        <div class="grid grid-2 admin-section-first">
          <?php if (!$staff): ?>
          <div class="card" id="password">
<?= admin_super_card($csrf, $settings, 'me') ?>
          </div>
          <?php else: ?>
          <div class="card">
            <h2>Change my password</h2>
            <form method="post" action="admin.php">
              <?= admin_portal_csrf($csrf) ?>
              <div class="field"><label for="me-cur">Current password</label><input type="password" id="me-cur" name="current" required autocomplete="current-password"></div>
              <div class="field"><label for="me-new">New password (at least 8 characters)</label><input type="password" id="me-new" name="new" required minlength="8" autocomplete="new-password"></div>
              <div class="field"><label for="me-conf">New password again</label><input type="password" id="me-conf" name="confirm" required minlength="8" autocomplete="new-password"></div>
              <button class="btn btn-primary" name="action" value="me_password">Change password</button>
            </form>
          </div>
          <?php endif; ?>
          <div class="card">
            <h2><?= $staff ? h($staff['name']) : 'Main admin' ?></h2>
            <?php if ($staff): ?>
            <p class="small"><?= h($staff['email']) ?> · <?= h(STAFF_ROLES[$staff['role']][0] ?? '') ?></p>
            <p class="small muted">Forgot it? Ask the admin for a new one, or for a link to choose it yourself.</p>
            <p class="small">🔐 Your exams have a second password of their own: <a href="admin.php?view=vault">Exam Vault</a>.</p>
            <?php else: ?>
            <p class="small muted">This is the main admin password from contact-settings.php. System admins and teachers sign in with their own email and password.</p>
            <p class="small">🔐 The exams have a second password of their own: <a href="admin.php?view=vault">Exam Vault</a>.</p>
            <?php endif; ?>
          </div>
        </div>
<?php admin_security_me($csrf, $settings); ?>
<?php
}

/* --------------------------------------------- a teacher sets their password ---- */

/* The page that opens from the emailed link (admin.php?action=reset&email=…&token=…). */
function admin_reset_page($csrf, $error) {
    $email = strtolower(trim((string) ($_POST['email'] ?? $_GET['email'] ?? '')));
    $token = (string) ($_POST['token'] ?? $_GET['token'] ?? '');
    $ok = false;
    try {
        $ok = account_token_ok('site_staff', $email, $token);
    } catch (DbUnavailable | PDOException $e) {
        $ok = false;
    }
    ?>
        <div class="card admin-login">
          <h1>Choose your password</h1>
          <?php if ($error): ?><p class="notice admin-error" role="alert"><?= h($error) ?></p><?php endif; ?>
          <?php if (!$ok): ?>
            <p class="notice admin-error">This link has expired or was already used. Ask the admin for a new one.</p>
            <p><a class="btn btn-ghost" href="admin.php">Sign in</a></p>
          <?php else: ?>
            <p class="muted">For <?= h($email) ?>. You sign in with this email at admin.html.</p>
            <form method="post" action="admin.php">
              <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="staff_reset">
              <input type="hidden" name="email" value="<?= h($email) ?>"><input type="hidden" name="token" value="<?= h($token) ?>">
              <div class="field"><label for="r-new">New password (at least 8 characters)</label><input type="password" id="r-new" name="new" required minlength="8" autocomplete="new-password" autofocus></div>
              <div class="field"><label for="r-conf">New password again</label><input type="password" id="r-conf" name="confirm" required minlength="8" autocomplete="new-password"></div>
              <button class="btn btn-primary" type="submit">Save my password</button>
            </form>
          <?php endif; ?>
        </div>
<?php
}

/* Saves the password from that page. Returns what is wrong, or signs them in and opens the panel. */
function admin_reset_post() {
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    $token = (string) ($_POST['token'] ?? '');
    $new = (string) ($_POST['new'] ?? '');
    if (!admin_csrf_ok() || !admin_same_origin()) {
        return 'That form had expired. Please open the link again.';
    }
    if (!account_token_ok('site_staff', $email, $token)) {
        return 'This link has expired or was already used. Ask the admin for a new one.';
    }
    if (strlen($new) < 8) {
        return 'The password needs at least 8 characters.';
    }
    if ($new !== (string) ($_POST['confirm'] ?? '')) {
        return 'The two passwords are not the same.';
    }
    staff_set_password($email, $new);
    account_link_used('site_staff', $email);
    $s = staff_check_password($email, $new);
    if (!$s) {
        admin_flash('Your password was saved, but your sign-in is turned off. Please ask the admin.');
        admin_redirect();
    }
    $_SESSION['flash'] = 'Your password was saved. Welcome!';
    sec_sign_in(contact_settings(), $s, 'link');    // the emailed link proved the email, so no code is asked for here
    admin_redirect();
}
