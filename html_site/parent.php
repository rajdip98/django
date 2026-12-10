<?php
/*
 * The parent portal: parents sign in with their email to see each child's results, marksheet,
 * certificates and the notices. A child is linked by the parent's email in the child's account.
 * First time (or forgot the password): a link by email to choose it (valid for one hour).
 */

require __DIR__ . '/site-layout.php';

const PARENT_MAX_WRONG = 20;
const PARENT_IDLE_SECONDS = 4 * 3600;

function parent_session_start() {
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name('sco_parent');
    site_session_cookie_check('sco_parent');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => site_https(), 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
    if (!empty($_SESSION['parent']) && time() - ($_SESSION['seen'] ?? 0) > PARENT_IDLE_SECONDS) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    if (!empty($_SESSION['parent'])) {
        $_SESSION['seen'] = time();
    }
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
}

function parent_current() {
    parent_session_start();
    if (empty($_SESSION['parent'])) {
        return null;
    }
    $p = null;
    try {
        $p = parent_get($_SESSION['parent']);
    } catch (DbUnavailable | PDOException $e) {
    }
    if (!$p || !$p['active']) {
        $_SESSION = [];
        return null;
    }
    return $p;
}

function parent_sign_in($email) {
    parent_session_start();
    session_regenerate_id(true);
    $_SESSION['parent'] = strtolower($email);
    $_SESSION['seen'] = time();
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

function parent_csrf_ok() {
    parent_session_start();
    return hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['csrf'] ?? '')) && site_same_origin();
}

function parent_flash($text = null) {
    parent_session_start();
    if ($text !== null) {
        $_SESSION['pflash'] = $text;
        return '';
    }
    $f = $_SESSION['pflash'] ?? '';
    unset($_SESSION['pflash']);
    return $f;
}

$settings = contact_settings();
$action = (string) ($_REQUEST['action'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$email = strtolower(form_one_line($_POST['email'] ?? $_GET['email'] ?? '', 254));
$error = '';

if (!site_addon('parents', $settings)) {
    page_start('Parent portal', 'login', '', SITE_DESCRIPTIONS['parent']);
    ?>
    <section class="page-head"><div class="container"><h1>Parent portal</h1><p>The parent portal is closed just now. Please ask the school.</p></div></section>
    <section class="section"><div class="container narrow"><p><a class="btn btn-primary" href="index.html">Home</a></p></div></section>
<?php
    page_end();
    exit;
}

parent_session_start();
$dir = contact_storage_dir();

if ($method === 'POST' && $action === 'login') {
    $password = (string) ($_POST['password'] ?? '');
    if (!site_same_origin()) {
        $error = 'Please sign in from this website’s own page.';
    } elseif ($dir && form_rate_limited($dir, 'parent-login', PARENT_MAX_WRONG, false)) {
        $error = 'Too many wrong passwords. Please wait an hour, or use “First time here or forgot your password?”.';
    } else {
        $p = null;
        try {
            $p = parent_check_password($email, $password);
        } catch (DbUnavailable | PDOException $e) {
            $error = 'The website cannot sign you in just now. Please try again later.';
        }
        if ($p) {
            parent_sign_in($p['email']);
            site_redirect('parent.php');
        }
        if (!$error) {
            if ($dir) {
                form_rate_limited($dir, 'parent-login', PARENT_MAX_WRONG);
            }
            sleep(1);
            $error = 'Wrong email or password. First time here? Use “First time here or forgot your password?” below.';
        }
    }
    $action = 'login';
} elseif ($method === 'POST' && $action === 'forgot') {
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please type your email address.';
    } elseif (!site_same_origin() || ($dir && form_rate_limited($dir, 'parent-forgot', 5))) {
        $error = 'Several requests were sent from here in the last hour. Please try again later.';
    } else {
        try {
            $p = parent_account_for($email);
            $token = $p ? account_reset_token('site_parents', $p['email']) : null;
            if ($token) {
                account_link_mail($settings, 'parent.php', $p['email'], $token, $p['name'], $p['password'] === '');
            }
        } catch (DbUnavailable | PDOException $e) {
        }
        parent_flash('If ' . $email . ' is the parent’s email in a student’s account (or the school added it), we have emailed it a link ' .
                     'to choose your password. Look in the spam folder too. No email? Ask the school.');
        site_redirect('parent.php?action=forgot');
    }
    $action = 'forgot';
} elseif ($action === 'reset') {
    $token = (string) ($_POST['token'] ?? $_GET['token'] ?? '');
    if (!account_token_ok('site_parents', $email, $token)) {
        $error = 'This link has expired or was already used. Ask for a new one below.';
        $action = 'forgot';
    } elseif ($method === 'POST') {
        $new = (string) ($_POST['password'] ?? '');
        if (!site_same_origin()) {
            $error = 'Please use the form on this website.';
        } elseif (strlen($new) < 8) {
            $error = 'The password needs at least 8 characters.';
        } elseif ($new !== (string) ($_POST['password2'] ?? '')) {
            $error = 'The two passwords are not the same.';
        } elseif (parent_set_password($email, $new)) {
            parent_sign_in($email);
            parent_flash('Your password is set. You are signed in.');
            site_redirect('parent.php');
        } else {
            $error = 'The password could not be saved. Please try again.';
        }
    }
} elseif ($method === 'POST' && $action === 'logout') {
    if (parent_csrf_ok()) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    site_redirect('parent.php');
} elseif ($method === 'POST' && $action === 'password') {
    $p = parent_current();
    if (!$p || !parent_csrf_ok()) {
        site_redirect('parent.php');
    }
    $new = (string) ($_POST['password'] ?? '');
    if (!password_verify((string) ($_POST['current'] ?? ''), $p['password'])) {
        parent_flash('Your current password is not right. Nothing was changed.');
    } elseif (strlen($new) < 8) {
        parent_flash('The new password needs at least 8 characters.');
    } elseif ($new !== (string) ($_POST['password2'] ?? '')) {
        parent_flash('The two new passwords are not the same.');
    } else {
        parent_set_password($p['email'], $new);
        parent_flash('Your password was changed.');
    }
    site_redirect('parent.php#password');
}

$parent = parent_current();
$csrf = $_SESSION['csrf'] ?? '';

/* ---- not signed in: sign in, first time / forgot, set the password ---- */
if (!$parent || in_array($action, ['forgot', 'reset'], true)) {
    $flash = parent_flash();
    $title = ['forgot' => 'First time here or forgot your password?', 'reset' => 'Choose your password'][$action] ?? 'Parent sign in';
    page_start($title, 'login', '', SITE_DESCRIPTIONS['parent']); ?>
    <section class="page-head page-head-parent"><div class="container">
      <h1><?= h($title) ?></h1>
      <p>See your children’s results, marksheets and certificates, and the school’s notices.</p>
    </div></section>
    <section class="section"><div class="container">
      <div class="grid grid-2 portal-login">
        <div class="card">
          <?php if ($flash): ?><p class="notice notice-info" role="status"><?= h($flash) ?></p><?php endif; ?>
          <?php if ($error): ?><p class="notice admin-error" role="alert"><?= h($error) ?></p><?php endif; ?>
          <?php if ($action === 'reset'): ?>
          <form method="post" action="parent.php">
            <input type="hidden" name="action" value="reset"><input type="hidden" name="email" value="<?= h($email) ?>">
            <input type="hidden" name="token" value="<?= h($_REQUEST['token'] ?? '') ?>">
            <p class="muted">For <strong><?= h($email) ?></strong></p>
            <div class="field"><label for="pp">Password (at least 8 characters)</label><input id="pp" name="password" type="password" required minlength="8" autocomplete="new-password" autofocus></div>
            <div class="field"><label for="pp2">Password again</label><input id="pp2" name="password2" type="password" required minlength="8" autocomplete="new-password"></div>
            <button class="btn btn-primary" type="submit">Save my password</button>
          </form>
          <?php elseif ($action === 'forgot'): ?>
          <p class="muted">Type the email address you gave the school (the parent’s email in your child’s account). We email you a link to choose your password.</p>
          <form method="post" action="parent.php">
            <input type="hidden" name="action" value="forgot">
            <div class="field"><label for="pe">Email</label><input id="pe" name="email" type="email" required value="<?= h($email) ?>" autocomplete="email"></div>
            <button class="btn btn-primary" type="submit">Email me a link</button>
          </form>
          <p class="small" style="margin-top:16px"><a href="parent.php">← Back to sign in</a></p>
          <?php else: ?>
          <h2>Sign in</h2>
          <form method="post" action="parent.php">
            <input type="hidden" name="action" value="login">
            <div class="field"><label for="pe">Email</label><input id="pe" name="email" type="email" required value="<?= h($email) ?>" autocomplete="username"></div>
            <div class="field"><label for="pw">Password</label><input id="pw" name="password" type="password" required autocomplete="current-password"></div>
            <button class="btn btn-primary" type="submit">Sign in</button>
          </form>
          <p class="small" style="margin-top:16px"><a href="parent.php?action=forgot">First time here or forgot your password?</a></p>
          <?php endif; ?>
        </div>
        <div class="card portal-side-card">
          <img class="portal-side-art" src="assets/login-study.svg" alt="" width="720" height="540">
          <h2>For parents</h2>
          <ul class="tick-list">
            <li>Every exam your child takes: marks, grade and result</li>
            <li>A printable marksheet</li>
            <li>Certificates to view and download</li>
            <li>Notices, events and holidays</li>
          </ul>
          <p class="small muted">Are you a student? <a href="login.html">Student log in</a></p>
        </div>
      </div>
    </div></section>
<?php
    page_end();
    exit;
}

/* ---- signed in ---- */
$flash = parent_flash();
$children = [];
$notices = [];
try {
    $children = parent_children($parent['email']);
    $notices = site_addon('notices', $settings) ? array_slice(notices_all(true), 0, 5) : [];
} catch (DbUnavailable | PDOException $e) {
    $flash = 'The website cannot show your children’s results just now. Please try again later.';
}

page_start('Parent portal', 'parent', 'portal-parent'); ?>
    <section class="page-head page-head-parent"><div class="container">
      <h1>Hello<?= $parent['name'] !== '' ? ', ' . h($parent['name']) : '' ?></h1>
      <p><?= h($parent['email']) ?> · <?= count($children) ?> child<?= count($children) === 1 ? '' : 'ren' ?></p>
      <form method="post" action="parent.php" class="btn-row" style="margin-top:12px">
        <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="logout">
        <a class="btn btn-ghost btn-sm" href="#password">Change password</a>
        <button class="btn btn-light btn-sm" type="submit">Sign out</button>
      </form>
    </div></section>
    <section class="section"><div class="container">
      <?php if ($flash): ?><p class="notice notice-info" role="status"><?= h($flash) ?></p><?php endif; ?>
      <?php if (!$children): ?>
        <div class="card"><h2>No child linked yet</h2>
          <p class="muted">A child shows here when their student account has your email (<?= h($parent['email']) ?>) as the parent’s email.
            Ask the school to add it, or your child can add it when they register.</p></div>
      <?php endif; ?>
      <?php foreach ($children as $c):
          $name = trim($c['first_name'] . ' ' . $c['last_name']);
          $ms = marksheet_for($c, $settings);
          $certs = certs_for_email($c['email']); ?>
      <div class="card child-card admin-section-first">
        <div class="child-head">
          <span class="child-avatar" aria-hidden="true"><?= h(strtoupper(substr($c['first_name'], 0, 1))) ?></span>
          <div><h2 style="margin:0"><?= h($name) ?></h2>
            <p class="small muted" style="margin:0">ID <?= h(student_id_code($c['email'])) ?><?= $c['class_level'] !== '' ? ' · Class ' . h($c['class_level']) . ($c['section'] !== '' ? ' – ' . h($c['section']) : '') : '' ?></p></div>
          <a class="btn btn-primary btn-sm" href="marksheet.php?student=<?= h(rawurlencode($c['email'])) ?>">📄 Marksheet</a>
        </div>
        <div class="grid grid-4 admin-stats" style="margin-top:16px">
          <div class="card stat"><span class="admin-num"><?= count($ms['rows']) ?></span>Exams taken</div>
          <div class="card stat"><span class="admin-num"><?= h(fmt_num($ms['percent'])) ?>%</span>Overall</div>
          <div class="card stat"><span class="admin-num"><?= h($ms['grade'] !== '' ? $ms['grade'] : '–') ?></span>Grade</div>
          <div class="card stat"><span class="admin-num"><?= count($certs) ?></span>Certificates</div>
        </div>
        <h3 style="margin-top:20px">Results</h3>
        <?php if (!$ms['rows']): ?><p class="muted">No exams taken yet.</p><?php else: ?>
        <div class="admin-table" tabindex="0"><table>
          <thead><tr><th>Date</th><th>Exam</th><th>Marks</th><th>%</th><th>Grade</th><th>Result</th></tr></thead>
          <tbody><?php foreach (array_reverse($ms['rows']) as $r): ?>
            <tr><td class="nowrap"><?= h($r['date']) ?></td><td><?= h($r['exam']) ?><?= $r['subject'] !== '' ? '<br><span class="small muted">' . h($r['subject']) . '</span>' : '' ?></td>
              <td class="nowrap"><?= h(fmt_num($r['score'])) ?> / <?= h(fmt_num($r['total'])) ?></td><td><?= h(fmt_num($r['percent'])) ?>%</td>
              <td><strong class="admin-grade"><?= h($r['grade']) ?></strong></td>
              <td><span class="tag <?= $r['result'] === 'Passed' ? 'tag-green' : 'tag-red' ?>"><?= h($r['result']) ?></span></td></tr>
          <?php endforeach; ?></tbody></table></div>
        <?php endif; ?>
        <h3 style="margin-top:20px">Certificates</h3>
        <?php if (!$certs): ?><p class="muted">No certificates yet.</p><?php else: ?>
        <div class="grid grid-3">
          <?php foreach ($certs as $ct): ?>
          <div class="card exam"><div><span class="tag tag-green">🏅 <?= h($ct['title']) ?></span></div>
            <h4 style="margin:8px 0"><?= h($ct['course'] !== '' ? $ct['course'] : $ct['title']) ?></h4>
            <div class="meta"><span><?= h(cert_date_text($ct['issued_on'])) ?></span><span><?= h($ct['code']) ?></span></div>
            <a class="btn btn-ghost btn-sm" href="certificate.php?code=<?= h($ct['code']) ?>" target="_blank" rel="noopener">Open certificate</a></div>
          <?php endforeach; ?>
        </div>
        <?php endif; ?>
      </div>
      <?php endforeach; ?>

      <div class="grid grid-2 admin-section">
        <div>
          <div class="admin-head"><h2>Notices &amp; events</h2><?php if (site_addon('notices', $settings)): ?><a href="notices.php">Notice board →</a><?php endif; ?></div>
          <?php if (!$notices): ?><p class="muted">No notices right now.</p><?php else: ?>
          <div class="notice-list"><?php foreach ($notices as $n): ?>
            <div class="notice-card is-<?= h($n['kind']) ?>"><span class="tag"><?= h(NOTICE_KINDS[$n['kind']]) ?></span>
              <h3><?= h($n['title']) ?></h3>
              <?php if ($n['date'] !== ''): ?><p class="notice-when">📅 <?= h(notice_when($n)) ?></p><?php endif; ?>
              <?php if ($n['body'] !== ''): ?><p class="notice-body"><?= h(text_cut($n['body'], 240)) ?></p><?php endif; ?></div>
          <?php endforeach; ?></div>
          <?php endif; ?>
        </div>
        <div class="card" id="password">
          <h2>Change password</h2>
          <form method="post" action="parent.php">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="password">
            <div class="field"><label for="cur">Current password</label><input id="cur" name="current" type="password" required autocomplete="current-password"></div>
            <div class="field"><label for="np">New password (at least 8 characters)</label><input id="np" name="password" type="password" required minlength="8" autocomplete="new-password"></div>
            <div class="field"><label for="np2">New password again</label><input id="np2" name="password2" type="password" required minlength="8" autocomplete="new-password"></div>
            <button class="btn btn-primary" type="submit">Change password</button>
          </form>
        </div>
      </div>
    </div></section>
<?php
page_end();
