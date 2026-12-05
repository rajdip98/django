<?php
/*
 * Website admin: read and answer contact messages, see the students who registered
 * on the website, delete entries and download everything as a spreadsheet (CSV).
 *
 * Sign in at /admin.html (or here) with the password from contact-settings.php
 * ("password", or "password_sha256" + "salt" as the cPanel package writes it).
 * The data stays in the private contact-messages folder next to public_html.
 * The exam portal has its own admin panel (portal address + /admin/).
 */

require __DIR__ . '/contact-storage.php';

const ADMIN_IDLE_SECONDS = 7200;      // signed out after 2 hours without a click
const ADMIN_MAX_WRONG = 10;           // wrong passwords per hour, per visitor
const ADMIN_PER_PAGE = 50;
const ADMIN_VIEWS = ['overview', 'messages', 'registrations'];

header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; " .
       "img-src 'self' data:; connect-src 'self' https:; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

function h($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }

function admin_https() {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'
        || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
}

function admin_session_start() {
    session_name('sco_admin');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => admin_https(), 'httponly' => true,
                               'samesite' => 'Lax']);
    session_start();
    if (!empty($_SESSION['admin']) && time() - ($_SESSION['seen'] ?? 0) > ADMIN_IDLE_SECONDS) {
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['flash'] = 'You were signed out after two hours without activity. Please sign in again.';
    }
    if (!empty($_SESSION['admin'])) {
        $_SESSION['seen'] = time();
    }
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
}

/* A form sent from another website (its Origin header names another host) is refused. */
function admin_same_origin() {
    if (!isset($_SERVER['HTTP_ORIGIN'])) {
        return true;    // older browsers send no Origin; the form token still protects every change
    }
    $parts = parse_url((string) $_SERVER['HTTP_ORIGIN']);
    if (empty($parts['host'])) {
        return false;
    }
    list($site) = form_site_host();
    return strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '') === $site;
}

function admin_csrf_ok() {
    return hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['csrf'] ?? '')) && admin_same_origin();
}

/* Query parameters without the empty ones (and without page 1). */
function admin_params($params) {
    return array_filter($params, function ($v, $k) {
        return $v !== '' && $v !== null && !($k === 'page' && (int) $v === 1);
    }, ARRAY_FILTER_USE_BOTH);
}

function admin_url($params) {
    $params = admin_params($params);
    return 'admin.php' . ($params ? '?' . http_build_query($params) : '');
}

function admin_redirect($params = []) {
    header('Location: ' . admin_url($params), true, 303);
    exit;
}

function admin_flash($text) { $_SESSION['flash'] = $text; }

/* ---- Data: the CSV files written by contact.php and register.php ---- */

function admin_row_id($cells) { return substr(hash('sha256', implode("\x1f", $cells)), 0, 24); }

function admin_plain($v) {
    $v = (string) $v;
    return $v !== '' && $v[0] === "'" ? substr($v, 1) : $v;   // undo the spreadsheet formula guard
}

function admin_rows($file, $width) {
    $rows = [];
    if ($file && is_file($file) && ($fh = fopen($file, 'r'))) {
        flock($fh, LOCK_SH);
        fgetcsv($fh, null, ',', '"', '\\');
        while (($row = fgetcsv($fh, null, ',', '"', '\\')) !== false) {
            if ($row === [null]) {
                continue;
            }
            $row = array_pad($row, $width, '');
            $rows[] = ['id' => admin_row_id($row), 'c' => array_map('admin_plain', $row)];
        }
        flock($fh, LOCK_UN);
        fclose($fh);
    }
    return array_reverse($rows);    // newest first
}

function admin_delete_row($file, $width, $id) {
    if (!$file || !is_file($file) || !($fh = fopen($file, 'r+'))) {
        return false;
    }
    flock($fh, LOCK_EX);
    $header = fgetcsv($fh, null, ',', '"', '\\');
    $keep = [];
    $removed = false;
    while (($row = fgetcsv($fh, null, ',', '"', '\\')) !== false) {
        if ($row === [null]) {
            continue;
        }
        if (!$removed && admin_row_id(array_pad($row, $width, '')) === $id) {
            $removed = true;
            continue;
        }
        $keep[] = $row;
    }
    if ($removed) {
        ftruncate($fh, 0);
        rewind($fh);
        fputcsv($fh, $header ?: [], ',', '"', '\\');
        foreach ($keep as $row) {
            fputcsv($fh, $row, ',', '"', '\\');
        }
        fflush($fh);
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    return $removed;
}

/* Which messages were answered: admin-state.json in the private folder. */
function admin_state($dir, $change = null) {
    $state = ['answered' => []];
    if (!$dir || !($fh = @fopen($dir . '/admin-state.json', 'c+'))) {
        return $state;
    }
    flock($fh, $change ? LOCK_EX : LOCK_SH);
    $data = json_decode(stream_get_contents($fh), true);
    if (is_array($data) && isset($data['answered']) && is_array($data['answered'])) {
        $state = $data;
    }
    if ($change) {
        $state = $change($state);
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($state));
        fflush($fh);
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    @chmod($dir . '/admin-state.json', 0600);
    return $state;
}

function admin_matches($row, $q) {
    return $q === '' || stripos(implode(' ', $row['c']), $q) !== false;
}

function admin_recent($row, $days) {
    $t = strtotime($row['c'][0]);
    return $t && $t >= time() - $days * 86400;
}

/* The exam portal's address, from the website settings in assets/site.js. */
function admin_portal_url() {
    $js = @file_get_contents(__DIR__ . '/assets/site.js');
    return $js && preg_match('/portalUrl:\s*"(https?:\/\/[^"\s]+)"/', $js, $m) ? rtrim($m[1], '/') : '';
}

/* ---- Requests ---- */

admin_session_start();
$settings = contact_settings();
$hasPassword = contact_password_set($settings);
$dir = contact_storage_dir();
$files = $dir ? ['messages' => $dir . '/messages.csv', 'registrations' => $dir . '/registrations.csv'] : [];
$widths = ['messages' => count(MESSAGE_HEADER), 'registrations' => count(REGISTRATION_HEADER)];
$signedIn = !empty($_SESSION['admin']);
$error = '';

$view = in_array($_REQUEST['view'] ?? '', ADMIN_VIEWS, true) ? $_REQUEST['view'] : 'overview';
$q = form_one_line($_REQUEST['q'] ?? '', 100);
$status = in_array($_REQUEST['status'] ?? '', ['waiting', 'answered'], true) ? $_REQUEST['status'] : '';
$page = max(1, (int) ($_REQUEST['page'] ?? 1));
$back = ['view' => $view === 'overview' ? '' : $view, 'q' => $q, 'status' => $status, 'page' => $page];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'login') {
        $given = (string) ($_POST['password'] ?? '');
        if (!$hasPassword) {
            $error = 'No admin password is set yet (see below).';
        } elseif (!admin_same_origin()) {
            $error = 'Please sign in from this website’s own admin page.';
        } elseif ($dir && form_rate_limited($dir, 'admin-login', ADMIN_MAX_WRONG, false)) {
            $error = 'Too many wrong passwords. Please wait an hour and try again.';
        } elseif (contact_password_ok($settings, $given)) {
            session_regenerate_id(true);
            $_SESSION['admin'] = true;
            $_SESSION['seen'] = time();
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            admin_redirect();
        } else {
            if ($dir) {
                form_rate_limited($dir, 'admin-login', ADMIN_MAX_WRONG);
            }
            sleep(1);   // slows down guessing
            $error = 'Wrong password. Please try again.';
        }
        http_response_code($error ? 400 : 200);
    } elseif (!$signedIn) {
        admin_flash('Please sign in again.');
        admin_redirect();
    } elseif (!admin_csrf_ok()) {
        admin_flash('That form had expired. Please try again.');
        admin_redirect($back);
    } elseif ($action === 'logout') {
        $_SESSION = [];
        session_regenerate_id(true);
        admin_flash('You are signed out.');
        admin_redirect();
    } elseif (in_array($action, ['answered', 'waiting'], true)) {
        $id = (string) ($_POST['id'] ?? '');
        admin_state($dir, function ($s) use ($id, $action) {
            if ($action === 'answered') {
                $s['answered'][$id] = time();
            } else {
                unset($s['answered'][$id]);
            }
            return $s;
        });
        admin_flash($action === 'answered' ? 'Marked as answered.' : 'Marked as waiting for a reply.');
        admin_redirect($back);
    } elseif ($action === 'delete' && isset($files[$_POST['kind'] ?? ''])) {
        $kind = $_POST['kind'];
        $id = (string) ($_POST['id'] ?? '');
        $done = admin_delete_row($files[$kind], $widths[$kind], $id);
        if ($done && $kind === 'messages') {
            admin_state($dir, function ($s) use ($id) { unset($s['answered'][$id]); return $s; });
        }
        admin_flash($done ? ($kind === 'messages' ? 'The message was deleted.' : 'The registration was deleted.')
                          : 'That entry was already gone.');
        admin_redirect($back);
    } else {
        admin_redirect($back);
    }
}

// Download a spreadsheet of all messages or registrations.
if ($signedIn && isset($files[$_GET['download'] ?? ''])) {
    $kind = $_GET['download'];
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $kind . '-' . date('Y-m-d') . '.csv"');
    if (is_file($files[$kind])) {
        readfile($files[$kind]);
    } else {
        echo implode(',', $kind === 'messages' ? MESSAGE_HEADER : REGISTRATION_HEADER), "\n";
    }
    exit;
}

$flash = $_SESSION['flash'] ?? '';
unset($_SESSION['flash']);
$csrf = $_SESSION['csrf'];
list($site, $domain) = form_site_host();
$portal = admin_portal_url();

if ($signedIn) {
    $answered = admin_state($dir)['answered'];
    $messages = admin_rows($files['messages'] ?? null, $widths['messages']);
    foreach ($messages as &$m) {
        $m['answered'] = isset($answered[$m['id']]);
    }
    unset($m);
    $registrations = admin_rows($files['registrations'] ?? null, $widths['registrations']);
    $waiting = count(array_filter($messages, function ($m) { return !$m['answered']; }));
    $newRegs = count(array_filter($registrations, function ($r) { return admin_recent($r, 7); }));
}

function admin_hidden($csrf, $back) {
    $out = '<input type="hidden" name="csrf" value="' . h($csrf) . '">';
    foreach (admin_params($back) as $k => $v) {
        $out .= '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">';
    }
    return $out;
}

function admin_pages($total, $page, $params) {
    $pages = (int) ceil($total / ADMIN_PER_PAGE);
    if ($pages <= 1) {
        return '';
    }
    $out = '<nav class="admin-pages" aria-label="Pages">';
    if ($page > 1) {
        $out .= '<a class="btn btn-ghost btn-sm" href="' . h(admin_url($params + ['page' => $page - 1])) . '">← Newer</a>';
    }
    $out .= '<span class="muted small">Page ' . min($page, $pages) . ' of ' . $pages . '</span>';
    if ($page < $pages) {
        $out .= '<a class="btn btn-ghost btn-sm" href="' . h(admin_url($params + ['page' => $page + 1])) . '">Older →</a>';
    }
    return $out . '</nav>';
}

function admin_message_rows($rows, $csrf, $back, $actions = true) {
    foreach ($rows as $m) {
        list($date, $name, $email, $phone, $topic, $text) = $m['c'];
        $reply = 'mailto:' . rawurlencode($email) . '?subject=' . rawurlencode('Re: ' . $topic);
        echo '<tr><td class="nowrap">', h($date), '</td>';
        echo '<td><strong>', h($name), '</strong><br><a href="', h($reply), '">', h($email), '</a>',
             $phone !== '' ? '<br><a href="tel:' . h(preg_replace('/[^\d+]/', '', $phone)) . '">' . h($phone) . '</a>' : '',
             '</td><td>', h($topic), '</td><td class="admin-text">', h($text), '</td>';
        echo '<td>', $m['answered'] ? '<span class="tag tag-green">Answered</span>' : '<span class="tag tag-orange">Waiting</span>', '</td>';
        if ($actions) {
            echo '<td class="admin-actions"><a class="btn btn-primary btn-sm" href="', h($reply), '">Reply</a>',
                 '<form method="post" action="admin.php">', admin_hidden($csrf, $back),
                 '<input type="hidden" name="id" value="', h($m['id']), '">',
                 '<button class="btn btn-ghost btn-sm" name="action" value="', $m['answered'] ? 'waiting' : 'answered', '">',
                 $m['answered'] ? 'Mark waiting' : 'Mark answered', '</button></form>',
                 '<form method="post" action="admin.php" data-confirm="Delete this message from ', h($name), '? This cannot be undone.">',
                 admin_hidden($csrf, $back), '<input type="hidden" name="kind" value="messages">',
                 '<input type="hidden" name="id" value="', h($m['id']), '">',
                 '<button class="btn btn-ghost btn-sm admin-danger" name="action" value="delete">Delete</button></form></td>';
        }
        echo '</tr>';
    }
}

function admin_registration_rows($rows, $csrf, $back, $actions = true) {
    foreach ($rows as $r) {
        list($date, $first, $last, $email, $phone, $type, $board, $class, $school, $guardian) = $r['c'];
        echo '<tr><td class="nowrap">', h($date), '</td><td><strong>', h(trim("$first $last")), '</strong></td>';
        echo '<td><a href="mailto:', h(rawurlencode($email)), '">', h($email), '</a>',
             $phone !== '' ? '<br><a href="tel:' . h(preg_replace('/[^\d+]/', '', $phone)) . '">' . h($phone) . '</a>' : '', '</td>';
        echo '<td>', h(ucfirst($type)), '</td><td>', h(trim($board . ($class !== '' ? ', class ' . $class : ''), ', ')), '</td>';
        echo '<td>', h($school), '</td>';
        if ($actions) {
            echo '<td>', $guardian !== '' ? '<a href="mailto:' . h(rawurlencode($guardian)) . '">' . h($guardian) . '</a>' : '', '</td>';
            echo '<td class="admin-actions"><form method="post" action="admin.php" data-confirm="Delete the registration of ',
                 h(trim("$first $last")), '? This cannot be undone.">', admin_hidden($csrf, $back),
                 '<input type="hidden" name="kind" value="registrations"><input type="hidden" name="id" value="', h($r['id']), '">',
                 '<button class="btn btn-ghost btn-sm admin-danger" name="action" value="delete">Delete</button></form></td>';
        }
        echo '</tr>';
    }
}
?><!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title><?= $signedIn ? h(ucfirst($view)) . ' – ' : '' ?>Admin – Student Cart Online</title>
  <meta name="theme-color" content="#22248f">
  <link rel="icon" href="assets/favicon.svg" type="image/svg+xml">
  <link rel="stylesheet" href="assets/style.css">
</head>
<body class="admin">
  <a class="skip-link" href="#main">Skip to content</a>
  <header class="site-header">
    <div class="container nav">
      <a class="logo" href="index.html"><svg viewBox="0 0 64 64" aria-hidden="true"><rect width="64" height="64" rx="14" fill="#fff"/><path d="M32 14 8 25l24 11 18-8.3V40h4V25L32 14Z" fill="#3b3fd8"/><path d="M18 33v8c0 4 6.3 8 14 8s14-4 14-8v-8l-14 6.4L18 33Z" fill="#8f93f0"/></svg><span>Student Cart Online</span></a>
<?php if ($signedIn): ?>
      <button class="menu-toggle" type="button" aria-controls="nav-links" aria-expanded="false" aria-label="Open menu">&#9776; Menu</button>
      <ul class="nav-links" id="nav-links">
        <li><a href="admin.php"<?= $view === 'overview' ? ' aria-current="page"' : '' ?>>Overview</a></li>
        <li><a href="admin.php?view=messages"<?= $view === 'messages' ? ' aria-current="page"' : '' ?>>Messages<?= $waiting ? ' <span class="admin-badge">' . $waiting . '</span>' : '' ?></a></li>
        <li><a href="admin.php?view=registrations"<?= $view === 'registrations' ? ' aria-current="page"' : '' ?>>Registrations</a></li>
        <li><a href="index.html">View website</a></li>
        <li><form method="post" action="admin.php"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><button class="btn btn-light btn-sm" name="action" value="logout">Sign out</button></form></li>
      </ul>
<?php else: ?>
      <ul class="nav-links" id="nav-links"><li><a href="index.html">← Back to the website</a></li></ul>
<?php endif; ?>
    </div>
  </header>

  <main id="main">
<?php if (!$signedIn): ?>
    <section class="section">
      <div class="container narrow">
        <div class="card admin-login">
          <h1>Website admin</h1>
          <p class="muted">Contact messages and student registrations.</p>
          <?php if ($flash): ?><p class="notice notice-info" role="status"><?= h($flash) ?></p><?php endif; ?>
          <?php if ($error): ?><p class="notice admin-error" role="alert"><?= h($error) ?></p><?php endif; ?>
          <?php if (!$hasPassword): ?>
            <p class="notice notice-info">No admin password is set yet. In cPanel → File Manager, open
              <code>public_html/contact-settings.php</code> and add a line such as
              <code>"password" =&gt; "choose-a-long-password",</code> then save and reload this page.</p>
          <?php else: ?>
            <form method="post" action="admin.php">
              <input type="hidden" name="action" value="login">
              <div class="field"><label for="password">Admin password</label>
                <input type="password" id="password" name="password" required autofocus autocomplete="current-password"></div>
              <button class="btn btn-primary" type="submit">Sign in</button>
            </form>
          <?php endif; ?>
        </div>
        <?php if ($portal): ?>
        <p class="small muted center" style="margin-top:20px">Exams, students and results are managed in the exam portal’s own
          admin panel: <a href="<?= h($portal) ?>/admin/"><?= h(preg_replace('#^https?://#', '', $portal)) ?>/admin/</a></p>
        <?php endif; ?>
      </div>
    </section>
<?php else: ?>
    <section class="page-head">
      <div class="container">
        <h1><?= ['overview' => 'Website admin', 'messages' => 'Contact messages', 'registrations' => 'Registrations'][$view] ?></h1>
        <p><?= ['overview' => 'Everything sent through the website’s forms, in one place.',
                 'messages' => 'Sent with the form on the contact page. Reply by email, then mark them answered.',
                 'registrations' => 'Students who registered on the website while the exam portal was not running.'][$view] ?></p>
      </div>
    </section>
    <section class="section">
      <div class="container">
        <?php if ($flash): ?><p class="notice notice-info" role="status"><?= h($flash) ?></p><?php endif; ?>
        <?php if (!$dir): ?><p class="notice admin-error">The private <code>contact-messages</code> folder could not be
          created next to <code>public_html</code>. Create it in cPanel → File Manager (permissions 700).</p><?php endif; ?>

<?php if ($view === 'overview'): ?>
        <div class="grid grid-4 admin-stats">
          <a class="card stat" href="admin.php?view=messages"><span class="admin-num"><?= count($messages) ?></span>Contact messages</a>
          <a class="card stat" href="admin.php?view=messages&amp;status=waiting"><span class="admin-num<?= $waiting ? ' admin-warn' : '' ?>"><?= $waiting ?></span>Waiting for a reply</a>
          <a class="card stat" href="admin.php?view=registrations"><span class="admin-num"><?= count($registrations) ?></span>Registrations</a>
          <a class="card stat" href="admin.php?view=registrations"><span class="admin-num"><?= $newRegs ?></span>New in the last 7 days</a>
        </div>

        <div class="grid grid-2" style="margin-top:28px">
          <div class="card">
            <h2>Exam portal</h2>
            <?php if ($portal): ?>
              <p data-portal-status data-portal-url="<?= h($portal) ?>"><span class="tag">Checking…</span></p>
              <p class="muted small">Exams, questions, students, payments and results are managed in the portal’s admin panel.
                While it is not running, students register here and get their account automatically when it starts.</p>
              <p class="btn-row"><a class="btn btn-primary" href="<?= h($portal) ?>/admin/">Open the exam portal admin</a></p>
            <?php else: ?>
              <p class="muted">No exam portal address is set. Add it as <code>portalUrl</code> in <code>assets/site.js</code>.</p>
            <?php endif; ?>
          </div>
          <div class="card">
            <h2>Settings</h2>
            <ul class="admin-list">
              <li><strong>Form emails go to:</strong>
                <?= trim((string) ($settings['to'] ?? '')) !== '' ? h($settings['to'])
                    : '<span class="tag tag-orange">not set</span> add <code>"to" =&gt; "you@example.com"</code> to <code>contact-settings.php</code>' ?></li>
              <li><strong>Saved in:</strong> <code><?= h($dir ? basename(dirname($dir)) . '/' . basename($dir) : '–') ?></code> (private, cPanel → File Manager)</li>
              <li><strong>Download:</strong> <a href="admin.php?download=messages">messages.csv</a> ·
                <a href="admin.php?download=registrations">registrations.csv</a></li>
              <li><strong>Hosting:</strong> <a href="https://<?= h($domain) ?>/cpanel" rel="noopener">cPanel</a> ·
                <a href="contact.html">Contact page</a> · <a href="register.html">Register page</a></li>
            </ul>
          </div>
        </div>

        <div class="admin-section">
          <div class="admin-head"><h2>Latest messages</h2><a href="admin.php?view=messages">See all →</a></div>
          <?php if (!$messages): ?><p class="muted">No messages yet.</p><?php else: ?>
          <div class="admin-table"><table>
            <thead><tr><th>Date</th><th>From</th><th>Topic</th><th>Message</th><th>Status</th></tr></thead>
            <tbody><?php admin_message_rows(array_slice($messages, 0, 5), $csrf, $back, false); ?></tbody>
          </table></div><?php endif; ?>
        </div>
        <div class="admin-section">
          <div class="admin-head"><h2>Latest registrations</h2><a href="admin.php?view=registrations">See all →</a></div>
          <?php if (!$registrations): ?><p class="muted">No registrations yet.</p><?php else: ?>
          <div class="admin-table"><table>
            <thead><tr><th>Date</th><th>Name</th><th>Email / phone</th><th>I am a</th><th>Board / class</th><th>School / college</th></tr></thead>
            <tbody><?php admin_registration_rows(array_slice($registrations, 0, 5), $csrf, $back, false); ?></tbody>
          </table></div><?php endif; ?>
        </div>

<?php else:
    $all = $view === 'messages' ? $messages : $registrations;
    $rows = array_values(array_filter($all, function ($r) use ($q, $status) {
        return admin_matches($r, $q) && ($status === '' || ($status === 'answered') === !empty($r['answered']));
    }));
    $shown = array_slice($rows, (min($page, max(1, (int) ceil(count($rows) / ADMIN_PER_PAGE))) - 1) * ADMIN_PER_PAGE, ADMIN_PER_PAGE);
    $params = ['view' => $view, 'q' => $q, 'status' => $status]; ?>
        <form class="admin-filter" method="get" action="admin.php" role="search">
          <input type="hidden" name="view" value="<?= h($view) ?>">
          <label class="visually-hidden" for="q">Search</label>
          <input type="search" id="q" name="q" value="<?= h($q) ?>" placeholder="Search name, email, phone, text…">
          <?php if ($view === 'messages'): ?>
          <label class="visually-hidden" for="status">Show</label>
          <select id="status" name="status">
            <option value="">All messages</option>
            <option value="waiting"<?= $status === 'waiting' ? ' selected' : '' ?>>Waiting for a reply</option>
            <option value="answered"<?= $status === 'answered' ? ' selected' : '' ?>>Answered</option>
          </select>
          <?php endif; ?>
          <button class="btn btn-primary btn-sm" type="submit">Search</button>
          <?php if ($q !== '' || $status !== ''): ?><a class="btn btn-ghost btn-sm" href="admin.php?view=<?= h($view) ?>">Clear</a><?php endif; ?>
          <a class="btn btn-ghost btn-sm admin-download" href="admin.php?download=<?= h($view) ?>">Download all (CSV)</a>
        </form>
        <p class="muted small"><?= count($rows) ?> of <?= count($all) ?> <?= $view === 'messages' ? 'message(s)' : 'registration(s)' ?>, newest first.</p>
        <?php if (!$rows): ?>
          <div class="card"><p class="muted" style="margin:0"><?= $all ? 'Nothing matches your search.' : ($view === 'messages' ? 'No messages yet. They appear here as soon as someone uses the contact form.' : 'No registrations yet.') ?></p></div>
        <?php elseif ($view === 'messages'): ?>
          <div class="admin-table"><table>
            <thead><tr><th>Date</th><th>From</th><th>Topic</th><th>Message</th><th>Status</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody><?php admin_message_rows($shown, $csrf, $back); ?></tbody>
          </table></div>
        <?php else: ?>
          <div class="admin-table"><table>
            <thead><tr><th>Date</th><th>Name</th><th>Email / phone</th><th>I am a</th><th>Board / class</th><th>School / college</th><th>Guardian email</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody><?php admin_registration_rows($shown, $csrf, $back); ?></tbody>
          </table></div>
          <p class="small muted">When the exam portal starts, each of these students gets an account and an email with a
            link to set their password. Nothing to do here.</p>
        <?php endif; ?>
        <?= admin_pages(count($rows), $page, $params) ?>
<?php endif; ?>
      </div>
    </section>
<?php endif; ?>
  </main>

  <footer class="site-footer">
    <div class="container">
      <div class="footer-bottom">
        <span>&copy; <?= date('Y') ?> Student Cart Online – website admin</span>
        <span><?= h($domain) ?></span>
      </div>
    </div>
  </footer>
  <script src="assets/site.js"></script>
</body>
</html>
