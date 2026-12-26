<?php
/*
 * Shared by the website's PHP pages for students (student.php, exam.php, register.php):
 * the student's sign-in session, and the page header and footer (the same as the .html pages).
 * Not a page of its own.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/exam-store.php';
require_once __DIR__ . '/cert-store.php';
require_once __DIR__ . '/shop-store.php';
require_once __DIR__ . '/portal-store.php';   // notices, messages, groups, grades, parents, the study library
require_once __DIR__ . '/auto-store.php';     // the AI automation (an add-on): its jobs start after a page is sent

const STUDENT_IDLE_SECONDS = 4 * 3600;

if (!function_exists('h')) {
    function h($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }
}

function site_https() {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'
        || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443';
}

function site_security_headers() {
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; " .
           "img-src 'self' data:; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
}

/* A session cookie that PHP would refuse (forged, too long, odd characters, a list) is dropped, so a new session
   starts quietly instead of PHP writing a warning for every such request. */
function site_session_cookie_check($name) {
    if (isset($_COOKIE[$name]) && (!is_string($_COOKIE[$name]) || !preg_match('/^[A-Za-z0-9,-]{16,128}$/', $_COOKIE[$name]))) {
        unset($_COOKIE[$name]);
    }
}

function student_session_start() {
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name('sco_student');
    site_session_cookie_check('sco_student');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => site_https(), 'httponly' => true,
                               'samesite' => 'Lax']);
    session_start();
    if (!empty($_SESSION['student']) && time() - ($_SESSION['seen'] ?? 0) > STUDENT_IDLE_SECONDS) {
        $_SESSION = [];
        session_regenerate_id(true);
    }
    if (!empty($_SESSION['student'])) {
        $_SESSION['seen'] = time();
    }
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
}

/* The signed-in student's account, or null. */
function student_current() {
    student_session_start();
    if (empty($_SESSION['student'])) {
        return null;
    }
    $student = student_get($_SESSION['student']);
    if (!$student) {
        $_SESSION = [];
    }
    return $student;
}

function student_sign_in($email) {
    student_session_start();
    session_regenerate_id(true);
    $_SESSION['student'] = strtolower($email);
    $_SESSION['seen'] = time();
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    // Lets the menu on the .html pages show "My account" (holds nothing secret).
    setcookie('sco_in', '1', ['expires' => 0, 'path' => '/', 'secure' => site_https(), 'samesite' => 'Lax']);
}

function student_sign_out() {
    student_session_start();
    $_SESSION = [];
    session_regenerate_id(true);
    setcookie('sco_in', '', ['expires' => time() - 3600, 'path' => '/', 'secure' => site_https(), 'samesite' => 'Lax']);
}

/* A form sent from another website (its Origin header names another host) is refused. */
function site_same_origin() {
    if (!isset($_SERVER['HTTP_ORIGIN'])) {
        return true;
    }
    $parts = parse_url((string) $_SERVER['HTTP_ORIGIN']);
    if (empty($parts['host'])) {
        return false;
    }
    list($site) = form_site_host();
    return strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '') === $site;
}

function student_csrf_ok() {
    student_session_start();
    return hash_equals($_SESSION['csrf'] ?? '', (string) ($_POST['csrf'] ?? '')) && site_same_origin();
}

function site_csrf_field() {
    student_session_start();
    return '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">';
}

/* Only this website's own exam, shop and account pages may be the "next" page after signing in. */
function site_safe_next($next) {
    $next = (string) $next;
    return preg_match('/^(exam\.php\?id=\d+|student\.php|exams\.html|library\.php|marksheet\.php|shop\.php(\?id=[a-f0-9]{16})?|order\.php\?id=[a-f0-9]{24})$/', $next) ? $next : '';
}

function site_redirect($url) {
    header('Location: ' . $url, true, 303);
    exit;
}

function site_flash($text = null) {
    student_session_start();
    if ($text !== null) {
        $_SESSION['flash'] = $text;
        return '';
    }
    $flash = $_SESSION['flash'] ?? '';
    unset($_SESSION['flash']);
    return $flash;
}

/* The search-engine summary of a page (meta description): plain text on one line, at most 160 characters. */
const SITE_DESCRIPTIONS = [
    'exams' => 'Take online exams for your board, class, subject and chapter, see your result and download your certificate at Student Cart Online.',
    'notices' => 'Notices, events, holidays and exam dates from the teachers of Student Cart Online.',
    'shop' => 'E-books, notes, question banks and video courses for your class and subject, from Student Cart Online.',
    'login' => 'Log in to your Student Cart Online account to take exams, see your results and use the study library.',
    'account' => 'Your Student Cart Online account: exams, results, certificates and the study library.',
    'parent' => 'The Student Cart Online parent portal: see your child\'s exams, results and notices.',
    '' => 'Student Cart Online is an online examination portal for learners of every age.',
];

function site_meta_description($text, $active = '') {
    $text = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $text)));
    if ($text === '') {
        $text = SITE_DESCRIPTIONS[$active] ?? SITE_DESCRIPTIONS[''];
    }
    if (function_exists('mb_strlen') && mb_strlen($text, 'UTF-8') > 160) {
        $text = rtrim(mb_substr($text, 0, 157, 'UTF-8')) . '…';
    } elseif (!function_exists('mb_strlen') && strlen($text) > 160) {
        $text = rtrim(substr($text, 0, 157)) . '...';
    }
    return $text;
}

const SITE_LOGO = SITE_LOGO_SVG;   // the drawn cap; site_logo_html() shows the uploaded logo instead, when there is one

function page_start($title, $active = '', $bodyClass = '', $description = '') {
    site_security_headers();
    header('Cache-Control: no-store');
    $student = student_current();
    // Search engines may list the public pages (notice board, shop, "Check a certificate"), never a person's own page or an error.
    $robots = (in_array($active, ['notices', 'shop'], true) || !empty($GLOBALS['page_public'])) && http_response_code() < 400
        && empty($GLOBALS['page_private']) ? 'index, follow' : 'noindex';
    $nav = [['index.html', 'Home', ''], ['exams.html', 'Exams', 'exams'], ['notices.php', 'Notices', 'notices'], ['about.html', 'About', ''],
            ['shop.php', 'Shop', 'shop'], ['faq.html', 'FAQ', ''], ['contact.html', 'Contact', '']];
    ?><!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="<?= $robots ?>">
  <title><?= h($title) ?> – Student Cart Online</title>
  <meta name="description" content="<?= h(site_meta_description($description, $active)) ?>">
  <meta name="theme-color" content="#22248f">
  <meta name="site-rev" content="<?= h(site_rev()) ?>"<?= ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? ' data-post' : '' ?>>
  <link rel="icon" href="assets/favicon.svg" type="image/svg+xml">
  <link rel="manifest" href="manifest.webmanifest">
  <link rel="apple-touch-icon" href="assets/apple-touch-icon.png">
  <meta name="apple-mobile-web-app-title" content="Student Cart">
  <style>img{max-width:100%;height:auto}body{overflow-wrap:break-word}</style><!-- two rules of the style sheet: the page fits a phone even if the style sheet does not arrive -->
  <link rel="stylesheet" href="assets/style.css?v=20271222">
</head>
<body<?= $bodyClass ? ' class="' . h($bodyClass) . '"' : '' ?>>
  <a class="skip-link" href="#main">Skip to content</a>
  <header class="site-header">
    <div class="container nav">
      <a class="logo" href="index.html"><?= site_logo_html() ?></a>
      <button class="menu-toggle" type="button" aria-controls="nav-links" aria-expanded="false" aria-label="Open menu">&#9776; Menu</button>
      <ul class="nav-links" id="nav-links">
<?php foreach ($nav as list($href, $label, $key)): ?>
        <li><a href="<?= $href ?>"<?= $active === $key && $key !== '' ? ' aria-current="page"' : '' ?>><?= $label ?></a></li>
<?php endforeach; ?>
<?php if (!$student && session_name() === 'sco_parent' && !empty($_SESSION['parent'])): ?>
        <li><a class="btn btn-light btn-sm" href="parent.php"<?= $active === 'parent' ? ' aria-current="page"' : '' ?>>Parent portal</a></li>
<?php elseif ($student): ?>
        <li><a class="btn btn-light btn-sm" href="student.php"<?= $active === 'account' ? ' aria-current="page"' : '' ?>>My account</a></li>
<?php else: ?>
        <li><a href="login.html"<?= $active === 'login' ? ' aria-current="page"' : '' ?>>Log in</a></li>
        <li><a class="btn btn-light btn-sm" href="register.html">Register free</a></li>
<?php endif; ?>
      </ul>
    </div>
  </header>
  <main id="main">
<?php
}

function page_end() {
    ?>
  </main>
  <footer class="site-footer">
    <div class="container">
      <div class="footer-bottom">
        <span>&copy; <span data-year><?= date('Y') ?></span> Student Cart Online. All rights reserved.</span>
        <span><a href="exams.html">Exams</a> · <a href="shop.php">Shop</a> · <a href="faq.html">Help</a> · <a href="contact.html">Contact</a> ·
          <a href="privacy.html">Privacy</a> · <a href="terms.html">Terms</a></span>
        <span data-developer hidden>Website developed by <strong data-developer-name></strong><span data-developer-phone-wrap> · 📞 <a data-developer-phone href="#"></a></span></span>
      </div>
    </div>
  </footer>
  <script src="assets/site.js?v=20271222"></script>
</body>
</html>
<?php
    // The automatic jobs (AI automation, transaction check) start from tick.php, which the browser asks
    // for after this page has loaded (assets/site.js), so this page never waits for them.
}

function fmt_num($n) {
    return rtrim(rtrim(number_format((float) $n, 2, '.', ''), '0'), '.');
}

/*
 * The marked answers of a finished attempt (shown to the student, and to the admin): ✅ by a right answer and
 * ❌ by a wrong one, and, when the exam shows the answers, ✅ by the right option of every question.
 */
function render_review($attempt, $showAnswers = true) {
    $answers = (array) $attempt['answers'];
    $mark = function ($state) {
        return ['right' => '<span class="q-mark" aria-hidden="true">✅</span> ', 'wrong' => '<span class="q-mark" aria-hidden="true">❌</span> '][$state] ?? '';
    };
    echo '<div class="review">';
    if (!$showAnswers) {
        echo '<p class="small muted">The right answers of this exam are not shown: ✅ marks your right answers and ❌ your wrong ones.</p>';
    }
    foreach ($attempt['questions'] as $n => $q) {
        $given = array_key_exists($q['id'], $answers) ? $answers[$q['id']] : null;
        if ($q['type'] === 'fill_blank') {
            $ok = $given !== null && exam_text_answer_ok($given, $q['answer']);
        } else {
            $ok = $given !== null && (int) $given === (int) $q['answer'];
        }
        $state = $given === null ? 'skipped' : ($ok ? 'right' : 'wrong');
        echo '<div class="card q-card q-', $state, '">';
        echo '<div class="q-head"><span class="q-num">Question ', $n + 1, '</span><span class="tag ',
             ['right' => 'tag-green', 'wrong' => 'tag-red', 'skipped' => ''][$state], '">',
             ['right' => '✅ Right', 'wrong' => '❌ Wrong', 'skipped' => 'Not answered'][$state], '</span></div>';
        echo '<p class="q-text">', nl2br(h(exam_shown_text($q['text']))), '</p>';
        if ($q['type'] === 'fill_blank') {
            echo '<p class="q-review-line', $given === null ? '' : ($ok ? ' is-correct' : ' is-wrong'), '">', $given === null ? '' : $mark($state),
                 'Your answer: <strong>', $given === null ? '–' : h($given), '</strong></p>';
            if ($showAnswers && !$ok) {
                echo '<p class="q-review-line is-correct">', $mark('right'), 'Right answer: <strong>', h(str_replace('|', ' / ', $q['answer'])), '</strong></p>';
            }
        } else {
            echo '<ul class="q-review-options">';
            foreach ($q['order'] ?? array_keys($q['options']) as $i) {
                $mine = $given !== null && (int) $i === (int) $given;
                $right = (int) $i === (int) $q['answer'];
                if ($mine) {
                    $class = $ok ? 'is-correct' : 'is-wrong';
                    $note = $ok ? 'your answer: right' : 'your answer: wrong';
                } elseif ($showAnswers && $right) {
                    $class = 'is-correct';
                    $note = 'the right answer';
                } else {
                    $class = $note = '';
                }
                echo '<li', $class !== '' ? ' class="' . $class . '"' : '', '>', $class === 'is-correct' ? $mark('right') : ($class === 'is-wrong' ? $mark('wrong') : ''),
                     h(exam_shown_text($q['options'][$i] ?? '', true)), $note !== '' ? ' <span class="small">(' . $note . ')</span>' : '', '</li>';
            }
            echo '</ul>';
        }
        $why = exam_question_explanation($q);
        if ($showAnswers && $why !== '') {
            echo '<p class="q-explain">', h($why), '</p>';
        }
        echo '</div>';
    }
    echo '</div>';
}
