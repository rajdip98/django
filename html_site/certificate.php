<?php
/*
 * Certificates on the website:
 *   certificate.php?code=SCO-XXXX-XXXX   the certificate (print it, or save it as a PDF), and proof that it is genuine
 *   certificate.php                      "Check a certificate": type its code
 *   certificate.php?attempt=ID           a student who passed an exam gets their certificate (when the admin
 *                                        allows it: Admin → Certificates → Design), then sees it
 * Certificates are made in cert-store.php and kept in the website's database.
 */

require __DIR__ . '/site-layout.php';
require_once __DIR__ . '/cert-store.php';

student_session_start();
$settings = contact_settings();
$opts = cert_options($settings);

/* A student's own passed attempt → its certificate. */
if (isset($_GET['attempt'])) {
    $student = student_current();
    if (!$student) {
        site_redirect('student.php?action=login');
    }
    $attempt = attempt_id_ok((string) $_GET['attempt']) ? attempt_get((string) $_GET['attempt']) : null;
    if (!$attempt || strtolower($attempt['email']) !== strtolower($student['email'])) {
        site_redirect('student.php');
    }
    $have = cert_for_attempt($attempt['id']);
    if ($have && !$have['revoked']) {
        site_redirect('certificate.php?code=' . rawurlencode($have['code']));
    }
    if (!$have && $opts['auto'] && cert_attempt_earns($attempt, $opts)) {
        list($code) = cert_issue_for_attempt($attempt, $opts, $settings);   // at once; the AI polishes its wording after the page is sent
        site_redirect('certificate.php?code=' . rawurlencode($code));
    }
    site_flash($have ? 'This certificate was cancelled. Please contact us if you think this is a mistake.'
                     : 'Certificates are given to students who pass. Please contact us about a certificate for this exam.');
    site_redirect('exam.php?result=' . rawurlencode($attempt['id']));
}

$typed = trim((string) ($_GET['code'] ?? ''));
$cert = $typed !== '' ? cert_get($typed) : null;

/* The certificate page asks, every few seconds, whether the AI has finished its wording (then it reloads). */
if ($cert && isset($_GET['ready'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ready' => $cert['ai_name'] !== '' || $cert['revoked']]);
    exit;
}

if (!$cert) {
    if ($typed !== '') {
        http_response_code(404);
    }
    $GLOBALS['page_public'] = $typed === '';
    page_start('Check a certificate', '', '', 'Check that a Student Cart Online certificate is real: enter the code printed on it.'); ?>
    <section class="page-head"><div class="container">
      <h1>Check a certificate</h1>
      <p>Every certificate from <?= h($opts['org']) ?> has a number such as SCO-7K3M-Q9XP. Type it to see the certificate.</p>
    </div></section>
    <section class="section"><div class="container narrow"><div class="card">
      <?php if ($typed !== ''): ?><p class="notice admin-error" role="alert">No certificate has the number
        “<?= h(text_cut($typed, 40)) ?>”. Please check it and try again.</p><?php endif; ?>
      <form method="get" action="certificate.php">
        <div class="field"><label for="code">Certificate number</label>
          <input type="text" id="code" name="code" required maxlength="40" placeholder="SCO-XXXX-XXXX" value="<?= h(text_cut($typed, 40)) ?>" autocapitalize="characters"></div>
        <button class="btn btn-primary" type="submit">Check</button>
      </form>
    </div></div></section>
<?php
    page_end();
    exit;
}

site_security_headers();
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
list($site) = form_site_host();
// A new certificate whose wording the AI is still writing (it was made a moment ago, plain): the page updates by itself.
$aiWriting = !$cert['revoked'] && $cert['ai_name'] === '' && $opts['ai'] && ai_keys($settings) && function_exists('curl_init')
             && strtotime((string) $cert['created_at']) > time() - 180;
?><!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <meta name="description" content="<?= h(text_cut('Certificate ' . $cert['code'] . ' given by ' . $opts['org'] . ' to ' . $cert['name'] . ': check that it is genuine.', 160)) ?>">
  <title><?= h($cert['title'] . ' – ' . $cert['name']) ?> – <?= h($opts['org']) ?></title>
  <meta name="theme-color" content="#22248f">
  <link rel="icon" href="assets/favicon.svg" type="image/svg+xml">
  <link rel="manifest" href="manifest.webmanifest">
  <link rel="apple-touch-icon" href="assets/apple-touch-icon.png">
  <meta name="apple-mobile-web-app-title" content="Student Cart">
  <link rel="stylesheet" href="assets/style.css?v=20271213">
  <style>@page { size: A4 landscape; margin: 0; }</style>
</head>
<body class="cert-page">
  <header class="cert-bar no-print">
    <a class="logo" href="index.html"><?= site_logo_html($settings) ?></a>
    <span class="cert-bar-actions">
      <?php if (!$cert['revoked']): ?><button class="btn btn-primary btn-sm" type="button" data-print>🖨️ Print / Save as PDF</button><?php endif; ?>
      <a class="btn btn-light btn-sm" href="<?= student_current() ? 'student.php' : 'certificate.php' ?>"><?= student_current() ? 'My account' : 'Check another' ?></a>
    </span>
  </header>
  <main id="main" class="cert-main">
    <h1 class="visually-hidden"><?= h($cert['title'] . ' – ' . $cert['name']) ?></h1>
    <?php if ($cert['revoked']): ?>
    <p class="notice admin-error cert-check no-print" role="alert">✖ This certificate (<?= h($cert['code']) ?>) was <strong>cancelled</strong>
      by <?= h($opts['org']) ?><?= $cert['revoked_at'] ? ' on ' . h(cert_date_text(substr($cert['revoked_at'], 0, 10))) : '' ?>. It is not valid.</p>
    <?php else: ?>
    <p class="notice admin-ok cert-check no-print" role="status">✔ Genuine: <?= h($opts['org']) ?> gave this certificate to
      <strong><?= h($cert['name']) ?></strong> on <?= h(cert_date_text($cert['issued_on'])) ?> (number <?= h($cert['code']) ?>).
      To save it as a PDF, click “Print / Save as PDF” and choose “Save as PDF”.</p>
    <?php endif; ?>
    <?php if ($aiWriting): ?>
    <p class="notice cert-check cert-wait no-print" role="status" data-cert-wait="<?= h($cert['code']) ?>">✨ Your certificate is ready. The AI is now writing
      its wording and choosing its design: this page updates by itself in a few seconds.</p>
    <?php endif; ?>
    <?= cert_render($cert, $opts) ?>
    <p class="small muted center no-print">Anyone can check this certificate at <?= h($site) ?>/certificate.php with its number.</p>
  </main>
  <script src="assets/site.js?v=20271213"></script>
</body>
</html>
