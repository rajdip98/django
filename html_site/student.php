<?php
/*
 * Student accounts on the website: log in, log out, "My account" (results and exams, and the wallet
 * when that add-on is on), My profile (name, phone, school, parent's email; a new email address after a code
 * sent to it), change password, and "forgot password" (a link by email, valid for one hour).
 * Accounts are created by register.php.
 */

require __DIR__ . '/site-layout.php';

const STUDENT_MAX_WRONG = 20;   // wrong passwords per hour, per visitor

$action = (string) ($_REQUEST['action'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// For the menu on the .html pages: who is signed in.
if (isset($_GET['me'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $student = student_current();
    echo json_encode($student ? ['name' => $student['first_name']] : new stdClass());
    exit;
}

$error = '';
$email = strtolower(form_one_line($_POST['email'] ?? $_GET['email'] ?? '', 254));
$next = site_safe_next($_POST['next'] ?? $_GET['next'] ?? '');

if ($method === 'POST' && $action === 'login') {
    $dir = contact_storage_dir();
    $password = (string) ($_POST['password'] ?? '');
    if (!site_same_origin()) {
        $error = 'Please log in from this website’s own log in page.';
    } elseif ($dir && form_rate_limited($dir, 'student-login', STUDENT_MAX_WRONG, false)) {
        $error = 'Too many wrong passwords. Please wait an hour, or use “Forgot your password?”.';
    } elseif (student_check_password($email, $password)) {
        student_sign_in($email);
        site_redirect($next ?: 'student.php');
    } else {
        if ($dir) {
            form_rate_limited($dir, 'student-login', STUDENT_MAX_WRONG);
        }
        sleep(1);
        // The same answer whether or not the email has an account: the page does not tell strangers who studies here.
        $error = 'Wrong email or password. Please try again. No account yet? Register first.';
    }
    $action = 'login';
} elseif ($method === 'POST' && $action === 'logout') {
    if (student_csrf_ok()) {
        student_sign_out();
    }
    site_redirect('index.html');
} elseif ($method === 'POST' && $action === 'forgot') {
    $dir = contact_storage_dir();
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please type the email address you registered with.';
    } elseif ($dir && form_rate_limited($dir, 'student-forgot', 5)) {
        $error = 'Several requests were sent from here in the last hour. Please try again later.';
    } else {
        if (student_get($email) && ($token = student_reset_token($email))) {
            $settings = contact_settings();
            list($site) = form_site_host();
            $link = (site_https() ? 'https' : 'http') . "://$site/student.php?action=reset&email=" . rawurlencode($email) .
                    '&token=' . $token;
            form_mail($settings, $email, 'Set a new password – Student Cart Online',
                "Hello,\n\nTo set a new password for your Student Cart Online account, open this link within one hour:\n\n" .
                "$link\n\nIf you did not ask for this, ignore this email: your password stays the same.\n");
        }
        site_flash('If an account exists for ' . $email . ', we have emailed it a link to set a new password. ' .
                   'Look in your spam folder too. No email? Ask us on the contact page.');
        site_redirect('student.php?action=forgot');
    }
    $action = 'forgot';
} elseif ($action === 'reset') {
    $token = (string) ($_POST['token'] ?? $_GET['token'] ?? '');
    if (!student_token_ok($email, $token)) {
        $error = 'This link has expired or was already used. Ask for a new one below.';
        $action = 'forgot';
    } elseif ($method === 'POST') {
        $new = (string) ($_POST['password'] ?? '');
        if (strlen($new) < 8) {
            $error = 'The password needs at least 8 characters.';
        } elseif ($new !== (string) ($_POST['password2'] ?? '')) {
            $error = 'The two passwords are not the same.';
        } elseif (student_set_password($email, $new)) {
            student_sign_in($email);
            site_flash('Your new password is set. You are logged in.');
            site_redirect('student.php');
        } else {
            $error = 'The password could not be saved. Please try again.';
        }
    }
} elseif ($method === 'POST' && ($action === 'inbox_read' || $action === 'inbox_reply')) {
    // A message from the teachers: opened (marked read), or answered (the answer goes to the admin's Messages).
    $student = student_current();
    if (!$student || !student_csrf_ok()) {
        site_redirect('login.html');
    }
    $id = (string) ($_POST['id'] ?? '');
    $msg = null;
    foreach (inbox_for($student) as $m) {
        if ($m['id'] === $id) {
            $msg = $m;
        }
    }
    if ($msg) {
        inbox_mark_read($id, $student['email']);
    }
    if ($action === 'inbox_read') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => (bool) $msg]);
        exit;
    }
    $text = text_cut(str_replace("\r", '', trim((string) ($_POST['reply'] ?? ''))), 3000);
    $dir = contact_storage_dir();
    if (!$msg || $text === '') {
        site_flash('Please write your answer first.');
    } elseif ($dir && form_rate_limited($dir, 'inbox-reply', 10)) {
        site_flash('You have sent several answers in the last hour. Please wait a little.');
    } elseif (form_save('messages', [date('Y-m-d H:i:s'), trim($student['first_name'] . ' ' . $student['last_name']), $student['email'],
                                     $student['phone'], text_cut('Re: ' . $msg['subject'], 120), $text])) {
        site_flash('Your answer was sent to your teachers.');
    } else {
        site_flash('Your answer could not be sent. Please try again.');
    }
    site_redirect('student.php#inbox');
} elseif ($method === 'POST' && $action === 'wallet_add') {
    // Add money to the wallet: a top-up order for the amount, paid on its order page (pay-store.php).
    $student = student_current();
    if (!$student || !student_csrf_ok()) {
        site_redirect('login.html');
    }
    $settings = contact_settings();
    $rupees = trim(str_replace([',', '₹', ' '], '', (string) ($_POST['amount'] ?? '')));
    if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/', $rupees)) {
        site_flash('Type the amount to add in rupees, for example 200.');
        site_redirect('student.php#wallet');
    }
    try {
        list($order, $problem) = wallet_topup_start($settings, $student, (int) round((float) $rupees * 100));
    } catch (DbUnavailable | PDOException $e) {
        list($order, $problem) = [null, 'The wallet cannot be used right now. Please try again in a few minutes.'];
    }
    if (!$order) {
        site_flash($problem);
        site_redirect('student.php?add=' . rawurlencode($rupees) . '#wallet');
    }
    site_redirect('order.php?id=' . $order['id']);
} elseif ($method === 'POST' && $action === 'my_class') {
    // My class & subjects: the board and class the Exams page lists exams for, and one subject and chapter ("" for all).
    $student = student_current();
    if (!$student || !student_csrf_ok()) {
        site_redirect('login.html');
    }
    $isSchool = in_array(strtolower((string) ($student['learner_type'] ?? '')), ['school', 'school student'], true);
    if ($isSchool && (trim((string) ($_POST['board'] ?? '')) === '' || trim((string) ($_POST['class_level'] ?? '')) === '')) {
        site_flash('Please choose your board and class: the Exams page lists the exams made for them.');
    } elseif ($row = student_set_choice($student['email'], $_POST, true, (string) $student['class_level'])) {
        $for = exam_for_text($row);
        site_flash('Saved. The Exams page now lists the exams for ' . ($for !== '' ? $for : 'every class') .
                   ($row['subject'] === '' ? ' (all subjects)' : ($row['chapter'] === '' ? ' (all chapters)' : '')) . '.');
    } else {
        site_flash('Your choice could not be saved. Please try again.');
    }
    site_redirect('student.php#my-class');
} elseif ($method === 'POST' && $action === 'profile') {
    // My profile: name, phone, "I am a", school / college and the parent's email.
    $student = student_current();
    if (!$student || !student_csrf_ok()) {
        site_redirect('login.html');
    }
    list($f, $problem) = student_profile_input($_POST, $student);
    if (!$f) {
        site_flash($problem . ' Nothing was changed.');
    } elseif (student_update_profile($student['email'], $f)) {
        $isSchool = $f['learner_type'] === 'school';
        site_flash('Your profile is saved.' . ($isSchool && ($student['board'] === '' || $student['class_level'] === '')
            ? ' Now choose your board and class under “My class & subjects”: your exams are made for them.' : ''));
    } else {
        site_flash('Your profile could not be saved. Please try again.');
    }
    site_redirect('student.php#profile');
} elseif ($method === 'POST' && $action === 'email_code') {
    // A new email address: the student types their password, and a code is sent to the new address to show it is theirs.
    $student = student_current();
    if (!$student || !student_csrf_ok()) {
        site_redirect('login.html');
    }
    $dir = contact_storage_dir();
    $to = strtolower(form_one_line($_POST['new_email'] ?? '', 254));
    if (!password_verify((string) ($_POST['current'] ?? ''), $student['password'])) {
        site_flash('Your password is not right. Your email was not changed.');
    } elseif (!filter_var($to, FILTER_VALIDATE_EMAIL) || strlen($to) > 191) {
        site_flash('Please type a valid new email address.');
    } elseif ($to === $student['email']) {
        site_flash('This is already your email address.');
    } elseif (student_get($to)) {
        site_flash('There is already an account with this email address.');
    } elseif ($dir && form_rate_limited($dir, 'email-change', 5)) {
        site_flash('Several codes were sent from here in the last hour. Please try again later.');
    } else {
        $code = (string) random_int(100000, 999999);
        $_SESSION['email_change'] = ['to' => $to, 'hash' => hash('sha256', $code . '|' . $to), 'until' => time() + 900, 'tries' => 0];
        $sent = form_mail(contact_settings(), $to, 'Your code to change your email – Student Cart Online',
            'Hello ' . $student['first_name'] . ",\n\nYour code to make this your Student Cart Online email address is:\n\n    $code\n\n" .
            "Type it on the My account page within 15 minutes.\nIf you did not ask for this, ignore this email: nothing changes.\n");
        site_flash($sent ? 'We emailed a 6-digit code to ' . $to . '. Type it below to change your email (look in the spam folder too).'
                         : 'The code could not be emailed just now. Please try again later, or ask us on the contact page.');
        if (!$sent) {
            unset($_SESSION['email_change']);
        }
    }
    site_redirect('student.php#profile');
} elseif ($method === 'POST' && $action === 'email_confirm') {
    $student = student_current();
    if (!$student || !student_csrf_ok()) {
        site_redirect('login.html');
    }
    $pending = $_SESSION['email_change'] ?? null;
    $code = preg_replace('/\D+/', '', (string) ($_POST['code'] ?? ''));
    if (!is_array($pending) || (int) $pending['until'] < time()) {
        unset($_SESSION['email_change']);
        site_flash('The code is too old. Please ask for a new one.');
    } elseif (++$_SESSION['email_change']['tries'] > 5) {
        unset($_SESSION['email_change']);
        site_flash('The code was typed wrong too many times. Please ask for a new one.');
    } elseif (!hash_equals((string) $pending['hash'], hash('sha256', $code . '|' . $pending['to']))) {
        site_flash('The code is not right. Please look at the email again.');
    } else {
        $old = $student['email'];
        $problem = student_change_email($old, $pending['to']);
        unset($_SESSION['email_change']);
        if ($problem !== '') {
            site_flash($problem);
        } else {
            student_sync_registration($pending['to']);
            student_sign_in($pending['to']);
            form_mail(contact_settings(), $old, 'Your email was changed – Student Cart Online',
                'Hello ' . $student['first_name'] . ",\n\nThe email address of your Student Cart Online account was changed to " .
                $pending['to'] . ".\nFrom now on, log in with the new address.\n\nIf you did not do this, please tell us at once on the contact page.\n");
            site_flash('Your email is now ' . $pending['to'] . '. Log in with it from now on. Your results, certificates, purchases and wallet are all here.');
        }
    }
    site_redirect('student.php#profile');
} elseif ($method === 'POST' && $action === 'email_cancel') {
    if (student_current() && student_csrf_ok()) {
        unset($_SESSION['email_change']);
    }
    site_redirect('student.php#profile');
} elseif ($method === 'POST' && $action === 'password') {
    $student = student_current();
    if (!$student || !student_csrf_ok()) {
        site_redirect('login.html');
    }
    $new = (string) ($_POST['password'] ?? '');
    if (!password_verify((string) ($_POST['current'] ?? ''), $student['password'])) {
        site_flash('Your current password is not right. Nothing was changed.');
    } elseif (strlen($new) < 8) {
        site_flash('The new password needs at least 8 characters.');
    } elseif ($new !== (string) ($_POST['password2'] ?? '')) {
        site_flash('The two new passwords are not the same.');
    } else {
        student_set_password($student['email'], $new);
        site_flash('Your password was changed.');
    }
    site_redirect('student.php');
}

$student = student_current();
if (!$student && !in_array($action, ['login', 'forgot', 'reset'], true)) {   // any other page needs a signed-in student
    site_redirect('login.html');
}

if ($action === 'login') {
    page_start('Log in', 'login'); ?>
    <section class="page-head"><div class="container"><h1>Student log in</h1>
      <p>Log in to take exams and see your results.</p></div></section>
    <section class="section"><div class="container narrow">
      <div class="card">
        <?php if ($error): ?><p class="notice admin-error" role="alert"><?= h($error) ?></p><?php endif; ?>
        <form method="post" action="student.php">
          <input type="hidden" name="action" value="login">
          <input type="hidden" name="next" value="<?= h($next) ?>">
          <div class="field"><label for="email">Email</label><input id="email" name="email" type="email" required value="<?= h($email) ?>" autocomplete="email"></div>
          <div class="field"><label for="password">Password</label><input id="password" name="password" type="password" required autocomplete="current-password" autofocus></div>
          <button class="btn btn-primary" type="submit">Log in</button>
        </form>
        <p class="small" style="margin-top:16px"><a href="student.php?action=forgot">Forgot your password?</a> ·
          No account yet? <a href="register.html">Register free</a></p>
      </div>
    </div></section>
<?php
    page_end();
    exit;
}

if ($action === 'forgot' || $action === 'reset') {
    $flash = site_flash();
    page_start($action === 'reset' ? 'Set a new password' : 'Forgot your password?', 'login', '',
        'Forgot your Student Cart Online password? Enter your email and we send you a link to set a new one.'); ?>
    <section class="page-head"><div class="container"><h1><?= $action === 'reset' ? 'Set a new password' : 'Forgot your password?' ?></h1></div></section>
    <section class="section"><div class="container narrow"><div class="card">
      <?php if ($flash): ?><p class="notice notice-info" role="status"><?= h($flash) ?></p><?php endif; ?>
      <?php if ($error): ?><p class="notice admin-error" role="alert"><?= h($error) ?></p><?php endif; ?>
      <?php if ($action === 'reset'): ?>
      <form method="post" action="student.php">
        <input type="hidden" name="action" value="reset">
        <input type="hidden" name="email" value="<?= h($email) ?>">
        <input type="hidden" name="token" value="<?= h($_REQUEST['token'] ?? '') ?>">
        <p class="muted">For <strong><?= h($email) ?></strong></p>
        <div class="field"><label for="password">New password (at least 8 characters)</label><input id="password" name="password" type="password" required minlength="8" autocomplete="new-password"></div>
        <div class="field"><label for="password2">New password again</label><input id="password2" name="password2" type="password" required minlength="8" autocomplete="new-password"></div>
        <button class="btn btn-primary" type="submit">Save my new password</button>
      </form>
      <?php else: ?>
      <p class="muted">Type the email address you registered with. We email you a link to set a new password.</p>
      <form method="post" action="student.php">
        <input type="hidden" name="action" value="forgot">
        <div class="field"><label for="email">Email</label><input id="email" name="email" type="email" required value="<?= h($email) ?>" autocomplete="email"></div>
        <button class="btn btn-primary" type="submit">Email me a link</button>
      </form>
      <p class="small muted" style="margin-top:16px">No email? Your teacher can also set a new password for you in the website admin.</p>
      <?php endif; ?>
    </div></div></section>
<?php
    page_end();
    exit;
}

// My account
$flash = site_flash();
$results = results_for($student['email']);
$exams = array_values(array_filter(exams_public($student), function ($e) use ($student) { return exam_public_fits($e, $student); }));
$certs = certs_for_email($student['email']);
$settings = contact_settings();
$inbox = $notices = [];
try {
    $inbox = inbox_for($student);
    $notices = site_addon('notices', $settings) ? array_slice(notices_all(true), 0, 6) : [];
} catch (DbUnavailable | PDOException $e) {
}
$unread = count(array_filter($inbox, function ($m) { return !$m['read']; }));
$certByAttempt = [];
foreach ($certs as $c) {
    if ($c['attempt_id']) {
        $certByAttempt[$c['attempt_id']] = $c['code'];
    }
}
$library = [];
try {
    if (site_addon('library', $settings)) {
        $library = array_slice(array_values(array_filter(library_all(true), function ($it) use ($student) {
            return $it['class_level'] === '' || $student['class_level'] === '' || $it['class_level'] === $student['class_level'];
        })), 0, 3);
    }
} catch (DbUnavailable | PDOException $e) {
}
$certOpts = cert_options($settings);
$certAuto = $certOpts['auto'];
$purchases = [];
try {
    $purchases = shop_orders_of($student['email']);
} catch (DbUnavailable | PDOException $e) {
}
$wallet = null;                                     // the wallet add-on (pay-store.php): balance, latest changes, what may be added
try {
    if (wallet_on($settings)) {
        $wOpt = wallet_options($settings);
        $wallet = ['balance' => wallet_balance($student['email']), 'tx' => wallet_tx_of($student['email'], 20), 'opt' => $wOpt,
                   'can_add' => $wOpt['topup'] && (shop_can_pay($settings) || pay_online_on($settings))];
    }
} catch (DbUnavailable | PDOException $e) {
}
$addRupees = preg_match('/^\d{1,7}(\.\d{1,2})?$/', (string) ($_GET['add'] ?? '')) ? (string) $_GET['add'] : '';
list($mySubjects, $myChapters) = exam_choice_lists(exams_public($student), $student);
$myBoards = EXAM_BOARDS;
if (trim((string) $student['board']) !== '' && !in_array($student['board'], $myBoards, true)) {
    $myBoards[] = $student['board'];
}
$myChapterList = [];
foreach ($myChapters as $s => $list) {
    if (exam_same($s, $student['subject'] ?? '')) {
        $myChapterList = $list;
    }
}
$taken = [];
foreach ($results as $r) {
    $taken[(int) $r['Exam ID']] = true;
}
page_start('My account', 'account'); ?>
    <section class="page-head"><div class="container">
      <h1>Hello, <?= h($student['first_name']) ?></h1>
      <p><?= h($student['email']) ?><?= $student['class_level'] !== '' ? ' · Class ' . h($student['class_level']) . (($student['section'] ?? '') !== '' ? ' – ' . h($student['section']) : '') : '' ?></p>
      <p class="btn-row account-quick">
        <span class="tag tag-id">ID <?= h(student_id_of($student)) ?></span>
        <a class="btn btn-ghost btn-sm" href="marksheet.php">📄 My marksheet</a>
        <?php if (site_addon('library', $settings)): ?><a class="btn btn-ghost btn-sm" href="library.php">📚 Study library</a><?php endif; ?>
        <?php if ($wallet): ?><a class="btn btn-ghost btn-sm" href="#wallet">👛 Wallet <?= h(shop_rupees($wallet['balance'])) ?></a><?php endif; ?>
        <a class="btn btn-ghost btn-sm" href="#profile">✏️ Edit my profile</a>
        <a class="btn btn-ghost btn-sm" href="#my-class">🎓 My class &amp; subjects</a>
        <a class="btn btn-ghost btn-sm" href="#password">🔑 Change password</a>
        <?php if ($unread): ?><a class="btn btn-accent btn-sm" href="#inbox">✉️ <?= $unread ?> new message<?= $unread > 1 ? 's' : '' ?> from your teachers</a><?php endif; ?>
      </p>
    </div></section>
    <section class="section"><div class="container">
      <?php if ($flash): ?><p class="notice notice-info" role="status"><?= h($flash) ?></p><?php endif; ?>
      <div class="grid grid-3 admin-stats">
        <div class="card stat"><span class="admin-num"><?= count($exams) ?></span>Exams open</div>
        <div class="card stat"><span class="admin-num"><?= count($results) ?></span>Exams taken</div>
        <div class="card stat"><span class="admin-num"><?= count(array_filter($results, function ($r) { return $r['Result'] === 'Passed'; })) ?></span>Passed</div>
      </div>

      <div class="grid grid-2 admin-section">
        <div id="inbox">
          <div class="admin-head"><h2>Messages from teachers<?= $unread ? ' <span class="admin-badge">' . $unread . '</span>' : '' ?></h2></div>
          <?php if (!$inbox): ?><p class="muted">No messages yet. When your teachers write to you, it shows here (and comes by email).</p><?php endif; ?>
          <?php foreach (array_slice($inbox, 0, 20) as $m): ?>
          <details class="inbox-item<?= $m['read'] ? '' : ' is-unread' ?>" data-inbox-id="<?= h($m['id']) ?>">
            <summary><strong><?= h($m['subject']) ?></strong><span class="small muted"><?= h($m['sender']) ?> · <?= h(substr((string) $m['created_at'], 0, 16)) ?></span></summary>
            <p class="inbox-body"><?= h($m['body']) ?></p>
            <form method="post" action="student.php">
              <?= site_csrf_field() ?><input type="hidden" name="action" value="inbox_reply"><input type="hidden" name="id" value="<?= h($m['id']) ?>">
              <div class="field"><label for="r-<?= h($m['id']) ?>">Answer your teachers</label>
                <textarea id="r-<?= h($m['id']) ?>" name="reply" rows="2" maxlength="3000" required></textarea></div>
              <button class="btn btn-ghost btn-sm" type="submit">Send answer</button>
            </form>
          </details>
          <?php endforeach; ?>
        </div>
        <div>
          <div class="admin-head"><h2>Notices &amp; events</h2><a href="notices.php">Notice board →</a></div>
          <?php if (!$notices): ?><p class="muted">No notices right now.</p><?php else: ?>
          <div class="notice-list">
            <?php foreach ($notices as $n): ?>
            <div class="notice-card is-<?= h($n['kind']) ?>">
              <span class="tag"><?= h(NOTICE_KINDS[$n['kind']]) ?></span><?= $n['pinned'] ? '<span class="tag tag-orange">📌 Pinned</span>' : '' ?>
              <h3><?= h($n['title']) ?></h3>
              <?php if ($n['date'] !== ''): ?><p class="notice-when">📅 <?= h(notice_when($n)) ?><?= $n['place'] !== '' ? ' · 📍 ' . h($n['place']) : '' ?></p><?php endif; ?>
              <?php if ($n['body'] !== ''): ?><p class="notice-body"><?= h(text_cut($n['body'], 300)) ?></p><?php endif; ?>
            </div>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>
        </div>
      </div>

      <div class="admin-section">
        <div class="admin-head"><h2>Exams you can take</h2><a href="exams.html">All exams →</a></div>
        <?php if (!$exams): ?><p class="muted">No exams are open right now. Please check again soon.</p><?php else: ?>
        <div class="grid grid-3">
          <?php foreach ($exams as $e): ?>
          <div class="card exam">
            <div><?php if ($e['subject'] !== ''): ?><span class="tag"><?= h($e['subject']) ?></span><?php endif; ?><?php if ($e['class_level'] !== ''): ?><span class="tag tag-orange">Class <?= h($e['class_level']) ?></span><?php endif; ?><?php if (isset($taken[$e['id']])): ?><span class="tag tag-green">Taken</span><?php endif; ?></div>
            <h3><?= h($e['title']) ?></h3>
            <div class="meta"><span>⏱️ <?= (int) $e['duration'] ?> min</span><span>❓ <?= (int) $e['questions'] ?> questions</span></div>
            <a class="btn btn-primary btn-sm" href="<?= h($e['url']) ?>">Open exam</a>
          </div>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>
      </div>

      <div class="admin-section">
        <div class="admin-head"><h2>My results</h2></div>
        <?php if (!$results): ?><p class="muted">You have not taken an exam yet.</p><?php else: ?>
        <div class="admin-table" tabindex="0"><table>
          <thead><tr><th>Date</th><th>Exam</th><th>Score</th><th>Grade</th><th>Result</th><th><span class="visually-hidden">Open</span></th></tr></thead>
          <tbody>
          <?php foreach ($results as $r): ?>
            <tr><td class="nowrap"><?= h($r['Date']) ?></td><td><?= h($r['Exam']) ?></td>
              <td class="nowrap"><?= h($r['Score']) ?> / <?= h($r['Out of']) ?> (<?= h($r['Percent']) ?>%)</td>
              <td><strong class="admin-grade"><?= h(grade_for((float) $r['Percent'], $settings)) ?></strong></td>
              <td><span class="tag <?= $r['Result'] === 'Passed' ? 'tag-green' : 'tag-red' ?>"><?= h($r['Result']) ?></span></td>
              <td class="admin-actions"><a class="btn btn-ghost btn-sm" href="exam.php?result=<?= h($r['Attempt']) ?>">See answers</a>
                <?php if (isset($certByAttempt[$r['Attempt']])): ?><a class="btn btn-ghost btn-sm" href="certificate.php?code=<?= h($certByAttempt[$r['Attempt']]) ?>">🏅 Certificate</a>
                <?php elseif ($certAuto && ($r['Result'] === 'Passed' || ($certOpts['participation'] && (int) $r['Correct'] + (int) $r['Wrong'] > 0))): ?><a class="btn btn-ghost btn-sm" href="certificate.php?attempt=<?= h($r['Attempt']) ?>" data-busy="Making it…">🏅 Get certificate</a><?php endif; ?></td></tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
        <?php endif; ?>
      </div>

      <?php if ($library): ?>
      <div class="admin-section" id="library">
        <div class="admin-head"><h2>New in the study library</h2><a href="library.php">All books &amp; notes →</a></div>
        <div class="grid grid-3">
          <?php foreach ($library as $it): ?>
          <div class="card exam library-mini">
            <div><span class="tag tag-<?= h($it['kind']) ?>"><?= h(LIBRARY_KINDS[$it['kind']]) ?></span><?php if ($it['subject'] !== ''): ?><span class="tag"><?= h($it['subject']) ?></span><?php endif; ?></div>
            <h3><?= h($it['title']) ?></h3>
            <div class="meta"><span>📄 PDF · <?= h(shop_size_text($it['file_size'])) ?></span></div>
            <a class="btn btn-primary btn-sm" href="library.php?read=<?= h(rawurlencode($it['id'])) ?>" target="_blank" rel="noopener">📖 Read</a>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
      <?php endif; ?>

      <?php if ($certs): ?>
      <div class="admin-section">
        <div class="admin-head"><h2>My certificates</h2></div>
        <div class="grid grid-3">
          <?php foreach ($certs as $c): ?>
          <div class="card exam">
            <div><span class="tag tag-green">🏅 <?= h($c['title']) ?></span></div>
            <h3><?= h($c['course'] !== '' ? $c['course'] : $c['title']) ?></h3>
            <div class="meta"><span><?= h(cert_date_text($c['issued_on'])) ?></span><span><?= h($c['code']) ?></span></div>
            <a class="btn btn-primary btn-sm" href="certificate.php?code=<?= h($c['code']) ?>">Open certificate</a>
          </div>
          <?php endforeach; ?>
        </div>
      </div>
      <?php endif; ?>

      <?php if ($wallet): ?>
      <div class="admin-section" id="wallet">
        <div class="admin-head"><h2>My wallet</h2></div>
        <div class="grid grid-2">
          <div class="card wallet-card">
            <p class="wallet-balance"><span class="small muted">Money in your wallet</span><strong><?= h(shop_rupees($wallet['balance'])) ?></strong></p>
            <p class="small muted">Pay exam fees<?= site_addon('shop', $settings) ? ' and shop items' : '' ?> from it in one tap: choose “Pay from your wallet” on the payment page.</p>
            <?php if ($wallet['can_add']): ?>
            <form method="post" action="student.php" class="wallet-add">
              <?= site_csrf_field() ?><input type="hidden" name="action" value="wallet_add">
              <div class="field"><label for="w-amount">Add money (₹)</label>
                <input id="w-amount" name="amount" type="number" inputmode="decimal" required step="1"
                       min="<?= h(rtrim(rtrim(number_format($wallet['opt']['min'] / 100, 2, '.', ''), '0'), '.')) ?>"
                       max="<?= h(rtrim(rtrim(number_format($wallet['opt']['max'] / 100, 2, '.', ''), '0'), '.')) ?>"
                       value="<?= h($addRupees) ?>" placeholder="e.g. 200">
                <span class="small muted">From <?= h(shop_rupees($wallet['opt']['min'])) ?> to <?= h(shop_rupees($wallet['opt']['max'])) ?> at a time; a wallet holds up to <?= h(shop_rupees($wallet['opt']['cap'])) ?>.</span></div>
              <button class="btn btn-primary" type="submit">Add money</button>
            </form>
            <?php else: ?>
            <p class="small">To add money, please pay at the school office: they add it to your wallet.</p>
            <?php endif; ?>
          </div>
          <div>
            <?php if (!$wallet['tx']): ?><p class="muted">No money has gone in or out yet.</p><?php else: ?>
            <div class="admin-table" tabindex="0"><table>
              <thead><tr><th>Date</th><th>What</th><th>Amount</th><th>Balance</th></tr></thead>
              <tbody>
              <?php foreach ($wallet['tx'] as $t): ?>
                <tr><td class="nowrap"><?= h(substr($t['created_at'], 0, 10)) ?></td>
                  <td><?= h(WALLET_KINDS[$t['kind']] ?? $t['kind']) ?><?= $t['note'] !== '' ? '<br><span class="small muted">' . h($t['note']) . '</span>' : '' ?></td>
                  <td class="nowrap <?= $t['amount_paise'] < 0 ? 'wallet-out' : 'wallet-in' ?>"><?= $t['amount_paise'] < 0 ? '−' . h(shop_rupees(-$t['amount_paise'])) : '+' . h(shop_rupees($t['amount_paise'])) ?></td>
                  <td class="nowrap"><?= h(shop_rupees($t['balance_paise'])) ?></td></tr>
              <?php endforeach; ?>
              </tbody>
            </table></div>
            <?php endif; ?>
          </div>
        </div>
      </div>
      <?php endif; ?>

      <?php if (site_addon('shop', $settings) || $purchases): ?>
      <div class="admin-section" id="purchases">
        <div class="admin-head"><h2>My purchases &amp; exam fees</h2><?php if (site_addon('shop', $settings)): ?><a href="shop.php">Shop →</a><?php endif; ?></div>
        <?php if (!$purchases): ?><p class="muted">You have not bought anything yet. See our <a href="shop.php">e-books, notes, question banks and video courses</a>.</p><?php else: ?>
        <div class="admin-table" tabindex="0"><table>
          <thead><tr><th>Date</th><th>Item</th><th>Price</th><th>Status</th><th><span class="visually-hidden">Open</span></th></tr></thead>
          <tbody>
          <?php foreach ($purchases as $o): ?>
            <tr><td class="nowrap"><?= h(substr($o['created_at'], 0, 10)) ?></td><td><?= h($o['product_title']) ?></td>
              <td class="nowrap"><?= h(shop_rupees($o['amount_paise'])) ?></td>
              <td><span class="tag <?= shop_status_class($o['status']) ?>"><?= h(shop_status_label($o)) ?></span></td>
              <td class="admin-actions"><?php if ($o['status'] === 'approved' && (shop_is_exam_order($o) || shop_is_topup_order($o))): ?><a class="btn btn-ghost btn-sm" href="order.php?id=<?= h($o['id']) ?>">Open</a>
                <?php elseif ($o['status'] === 'approved' && shop_unlocks($o) === 'the video course'): ?><a class="btn btn-primary btn-sm" href="order.php?id=<?= h($o['id']) ?>#course-video">▶ Watch</a>
                <?php elseif ($o['status'] === 'approved'): ?><a class="btn btn-primary btn-sm" href="order.php?id=<?= h($o['id']) ?>&amp;download=1">⬇ Download</a>
                <?php elseif ($o['status'] === 'awaiting_payment'): ?><a class="btn btn-primary btn-sm" href="order.php?id=<?= h($o['id']) ?>">Pay now</a>
                <?php else: ?><a class="btn btn-ghost btn-sm" href="order.php?id=<?= h($o['id']) ?>">Open</a><?php endif; ?></td></tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <div class="card admin-section" id="profile">
        <h2>My profile</h2>
        <p class="muted">Change your details whenever you like. Your teachers, your parent and the school see them as they are now.
          Your ID number (<?= h(student_id_of($student)) ?>) stays the same.</p>
        <form method="post" action="student.php" data-profile>
          <?= site_csrf_field() ?><input type="hidden" name="action" value="profile">
          <div class="exam-choice-grid exam-choice-grid-2">
            <div class="field"><label for="pf-first">First name</label><input id="pf-first" name="first_name" required maxlength="150" autocomplete="given-name" value="<?= h($student['first_name']) ?>"></div>
            <div class="field"><label for="pf-last">Last name</label><input id="pf-last" name="last_name" required maxlength="150" autocomplete="family-name" value="<?= h($student['last_name']) ?>"></div>
            <div class="field"><label for="pf-phone">Mobile number (optional)</label><input id="pf-phone" name="phone" type="tel" maxlength="30" autocomplete="tel" value="<?= h($student['phone']) ?>"></div>
            <div class="field"><label for="pf-type">I am a</label><select id="pf-type" name="learner_type">
              <?php $myType = (string) $student['learner_type']; foreach (LEARNER_TYPES as $v => $label): ?><option value="<?= h($v) ?>"<?= $myType === $v ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
              <?php if ($myType !== '' && !isset(LEARNER_TYPES[$myType])): ?><option value="<?= h($myType) ?>" selected><?= h($myType) ?></option><?php endif; ?></select></div>
            <div class="field"><label for="pf-school">School / college (optional)</label><input id="pf-school" name="institution" maxlength="200" autocomplete="organization" value="<?= h($student['institution']) ?>"></div>
            <div class="field"><label for="pf-guardian">Parent / guardian email (optional)</label><input id="pf-guardian" name="guardian_email" type="email" maxlength="254" value="<?= h($student['guardian_email']) ?>"></div>
          </div>
          <p class="small muted" style="margin:0 0 10px">Your board, class, subject and chapter are under <a href="#my-class">My class &amp; subjects</a> below.</p>
          <button class="btn btn-primary" type="submit">Save my profile</button>
        </form>
        <?php $emailChange = $_SESSION['email_change'] ?? null; $emailPending = is_array($emailChange) && (int) $emailChange['until'] >= time(); ?>
        <div class="profile-email" id="email">
          <h3>Email address</h3>
          <p class="muted" style="margin-top:0">You log in with <strong><?= h($student['email']) ?></strong>.</p>
          <?php if ($emailPending): ?>
          <form method="post" action="student.php" class="profile-email-code">
            <?= site_csrf_field() ?><input type="hidden" name="action" value="email_confirm">
            <div class="field"><label for="pf-code">Code we emailed to <?= h($emailChange['to']) ?></label>
              <input id="pf-code" name="code" required inputmode="numeric" pattern="[0-9 ]{6,8}" maxlength="8" autocomplete="one-time-code" placeholder="6 digits"></div>
            <p class="btn-row" style="margin:0"><button class="btn btn-primary" type="submit">Change my email</button></p>
          </form>
          <form method="post" action="student.php" style="margin-top:8px"><?= site_csrf_field() ?><input type="hidden" name="action" value="email_cancel">
            <button class="btn btn-ghost btn-sm" type="submit">Cancel – keep my email</button></form>
          <?php else: ?>
          <details>
            <summary class="btn btn-ghost btn-sm">✉️ Change my email</summary>
            <form method="post" action="student.php" style="margin-top:12px">
              <?= site_csrf_field() ?><input type="hidden" name="action" value="email_code">
              <div class="exam-choice-grid exam-choice-grid-2">
                <div class="field"><label for="pf-new-email">New email address</label><input id="pf-new-email" name="new_email" type="email" required maxlength="191" autocomplete="email"></div>
                <div class="field"><label for="pf-current">Your password</label><input id="pf-current" name="current" type="password" required autocomplete="current-password"></div>
              </div>
              <p class="small muted" style="margin:0 0 10px">We email a code to the new address. Your results, certificates, purchases and wallet move with you.</p>
              <button class="btn btn-primary" type="submit">Email me a code</button>
            </form>
          </details>
          <?php endif; ?>
        </div>
      </div>

      <div class="card admin-section" id="my-class">
        <h2>My class &amp; subjects</h2>
        <p class="muted">The Exams page lists only the exams of your board and class. Choose one subject and one chapter, or
          <strong>All subjects</strong> / <strong>All chapters</strong> to see every exam of your class.</p>
        <form method="post" action="student.php" data-my-class data-chapters="<?= h(json_encode($myChapters, JSON_UNESCAPED_UNICODE)) ?>">
          <?= site_csrf_field() ?><input type="hidden" name="action" value="my_class">
          <div class="exam-choice-grid">
            <div class="field"><label for="my-board">Board</label><select id="my-board" name="board">
              <option value="">— choose your board —</option>
              <?php foreach ($myBoards as $b): ?><option<?= exam_same($b, $student['board']) && $student['board'] !== '' ? ' selected' : '' ?>><?= h($b) ?></option><?php endforeach; ?></select></div>
            <div class="field"><label for="my-class-level">Class</label><select id="my-class-level" name="class_level">
              <option value="">— choose your class —</option>
              <?php $mine = (string) $student['class_level']; $known = false; for ($n = 1; $n <= 12; $n++): $sel = $mine !== '' && exam_same($mine, (string) $n); $known = $known || $sel; ?>
              <option value="<?= $n ?>"<?= $sel ? ' selected' : '' ?>>Class <?= $n ?></option><?php endfor; ?>
              <?php if ($mine !== '' && !$known): ?><option value="<?= h($mine) ?>" selected><?= h($mine) ?></option><?php endif; ?></select></div>
            <div class="field"><label for="my-subject">Subject</label><select id="my-subject" name="subject" data-my-subject>
              <option value="">All subjects</option>
              <?php foreach ($mySubjects as $s): ?><option<?= ($student['subject'] ?? '') !== '' && exam_same($s, $student['subject']) ? ' selected' : '' ?>><?= h($s) ?></option><?php endforeach; ?></select></div>
            <div class="field"><label for="my-chapter">Chapter</label><select id="my-chapter" name="chapter" data-my-chapter<?= ($student['subject'] ?? '') === '' ? ' disabled' : '' ?>>
              <option value="">All chapters</option>
              <?php foreach ($myChapterList as $c): ?><option<?= ($student['chapter'] ?? '') !== '' && exam_same($c, $student['chapter']) ? ' selected' : '' ?>><?= h($c) ?></option><?php endforeach; ?></select></div>
          </div>
          <p class="btn-row" style="margin:6px 0 0"><button class="btn btn-primary" type="submit">Save</button>
            <a class="btn btn-ghost" href="exams.html">See my exams</a></p>
        </form>
      </div>

      <div class="grid grid-2 admin-section">
        <div class="card" id="password">
          <h2>Change password</h2>
          <form method="post" action="student.php">
            <?= site_csrf_field() ?><input type="hidden" name="action" value="password">
            <div class="field"><label for="current">Current password</label><input id="current" name="current" type="password" required autocomplete="current-password"></div>
            <div class="field"><label for="np">New password (at least 8 characters)</label><input id="np" name="password" type="password" required minlength="8" autocomplete="new-password"></div>
            <div class="field"><label for="np2">New password again</label><input id="np2" name="password2" type="password" required minlength="8" autocomplete="new-password"></div>
            <button class="btn btn-primary" type="submit">Change password</button>
          </form>
        </div>
        <div class="card">
          <h2>Log out</h2>
          <p class="muted">On a shared phone or computer, log out when you finish.</p>
          <form method="post" action="student.php"><?= site_csrf_field() ?><input type="hidden" name="action" value="logout">
            <button class="btn btn-ghost" type="submit">Log out</button></form>
        </div>
      </div>
    </div></section>
<?php
page_end();
