<?php
/*
 * Certificates: made by the admin (Admin → Certificates: by hand, from a result, or for everyone who
 * passed an exam), or by a student who passed an exam (the result page: "Get your certificate", when
 * the admin allows it). Each one has a code such as SCO-7K3M-Q9XP: certificate.php?code=… shows it
 * (print it, or save it as a PDF from the browser), and anyone can check a code there.
 * Kept in the table site_certificates (site-db.php).
 *
 * Used by certificate.php, exam.php, student.php, admin.php and reply-store.php. Not a page of its own.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/contact-storage.php';

const CERT_DESIGNS = ['classic' => 'Classic blue', 'gold' => 'Gold', 'green' => 'Green', 'modern' => 'Purple'];
const CERT_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';     // no 0/O or 1/I: easy to read out and type
const CERT_TITLES = ['Certificate of Achievement', 'Certificate of Excellence', 'Certificate of Merit',
                     'Certificate of Participation', 'Certificate of Completion', 'Certificate of Appreciation'];
const CERT_LOGO = '<svg viewBox="0 0 64 64" aria-hidden="true"><rect width="64" height="64" rx="14" fill="#fff"/><path d="M32 14 8 25l24 11 18-8.3V40h4V25L32 14Z" fill="#3b3fd8"/><path d="M18 33v8c0 4 6.3 8 14 8s14-4 14-8v-8l-14 6.4L18 33Z" fill="#8f93f0"/></svg>';

/* The admin's choices for certificates (Admin → Certificates → Design), with their defaults. */
function cert_options($settings) {
    $design = (string) ($settings['cert_design'] ?? 'classic');
    $org = trim((string) ($settings['cert_org'] ?? ''));
    return [
        'org' => $org !== '' ? $org : form_one_line($settings['site_name'] ?? 'Student Cart Online', 80),
        'title' => trim((string) ($settings['cert_title'] ?? '')) ?: CERT_TITLES[0],
        'signer' => trim((string) ($settings['cert_signer'] ?? '')),
        'signer_role' => trim((string) ($settings['cert_signer_role'] ?? '')) ?: 'Director',
        'design' => isset(CERT_DESIGNS[$design]) ? $design : 'classic',
        'auto' => (string) ($settings['cert_auto'] ?? '1') !== '0',
    ];
}

function cert_new_code() {
    $pick = function () {
        $out = '';
        for ($i = 0; $i < 4; $i++) {
            $out .= CERT_ALPHABET[random_int(0, strlen(CERT_ALPHABET) - 1)];
        }
        return $out;
    };
    return 'SCO-' . $pick() . '-' . $pick();
}

/* A code as typed ("sco 7k3m q9xp", "SCO7K3MQ9XP") in its stored form, or '' when it cannot be one. */
function cert_code_clean($code) {
    $plain = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) $code));
    if (strpos($plain, 'SCO') === 0) {
        $plain = substr($plain, 3);
    }
    return preg_match('/^[' . CERT_ALPHABET . ']{8}$/', $plain) ? 'SCO-' . substr($plain, 0, 4) . '-' . substr($plain, 4) : '';
}

function cert_from_row($r) {
    return $r ? [
        'code' => $r['code'], 'email' => $r['email'], 'name' => $r['name'], 'title' => $r['title'], 'line' => $r['line'],
        'course' => $r['course'], 'score' => $r['score'], 'issued_on' => $r['issued_on'], 'design' => $r['design'],
        'signer' => $r['signer'], 'signer_role' => $r['signer_role'], 'attempt_id' => $r['attempt_id'],
        'exam_id' => $r['exam_id'] !== null ? (int) $r['exam_id'] : null, 'revoked' => $r['revoked_at'] !== null,
        'revoked_at' => $r['revoked_at'], 'created_at' => $r['created_at'],
    ] : null;
}

function cert_get($code) {
    $code = cert_code_clean($code);
    return $code === '' ? null : cert_from_row(db_one('SELECT * FROM site_certificates WHERE code = ?', [$code]));
}

/* Every certificate, newest first. */
function certs_all() {
    return array_map('cert_from_row', db_all('SELECT * FROM site_certificates ORDER BY created_at DESC, code'));
}

/* A student's certificates (not the cancelled ones), newest first. */
function certs_for_email($email) {
    return array_map('cert_from_row', db_all('SELECT * FROM site_certificates WHERE email = ? AND revoked_at IS NULL ORDER BY created_at DESC',
                                             [strtolower(trim((string) $email))]));
}

function cert_for_attempt($attemptId) {
    return cert_from_row(db_one('SELECT * FROM site_certificates WHERE attempt_id = ? ORDER BY created_at LIMIT 1', [(string) $attemptId]));
}

/* The certificates of an exam's attempts: [attempt id => code]. */
function cert_codes_by_attempt() {
    $out = [];
    foreach (db_all('SELECT code, attempt_id FROM site_certificates WHERE attempt_id IS NOT NULL') as $r) {
        $out[$r['attempt_id']] = $r['code'];
    }
    return $out;
}

/* Checks what the admin typed. Returns [fields, ''] or [null, what is wrong]. */
function cert_clean_fields($in, $opts) {
    $f = [
        'name' => form_one_line($in['name'] ?? '', 200),
        'email' => strtolower(form_one_line($in['email'] ?? '', 191)),
        'title' => form_one_line($in['title'] ?? '', 120) ?: $opts['title'],
        'line' => form_one_line($in['line'] ?? '', 400),
        'course' => form_one_line($in['course'] ?? '', 200),
        'score' => form_one_line($in['score'] ?? '', 80),
        'issued_on' => form_one_line($in['issued_on'] ?? '', 10) ?: date('Y-m-d'),
        'design' => isset(CERT_DESIGNS[$in['design'] ?? '']) ? $in['design'] : $opts['design'],
        'signer' => form_one_line($in['signer'] ?? $opts['signer'], 100),
        'signer_role' => form_one_line($in['signer_role'] ?? $opts['signer_role'], 100),
    ];
    if ($f['name'] === '') {
        return [null, 'Please write the name to put on the certificate.'];
    }
    if ($f['email'] !== '' && !filter_var($f['email'], FILTER_VALIDATE_EMAIL)) {
        return [null, 'The email address is not valid (leave it empty if the person has none).'];
    }
    $d = DateTime::createFromFormat('!Y-m-d', $f['issued_on']);
    if (!$d || $d->format('Y-m-d') !== $f['issued_on']) {
        return [null, 'Please choose the date of the certificate.'];
    }
    return [$f, ''];
}

/* Saves a new certificate. Returns its code. */
function cert_create($f) {
    for ($try = 0; ; $try++) {
        $code = cert_new_code();
        try {
            db_insert('site_certificates', [
                'code' => $code, 'email' => strtolower((string) ($f['email'] ?? '')), 'name' => (string) $f['name'],
                'title' => (string) $f['title'], 'line' => (string) ($f['line'] ?? ''), 'course' => (string) ($f['course'] ?? ''),
                'score' => (string) ($f['score'] ?? ''), 'issued_on' => (string) ($f['issued_on'] ?? date('Y-m-d')),
                'design' => (string) ($f['design'] ?? 'classic'), 'signer' => (string) ($f['signer'] ?? ''),
                'signer_role' => (string) ($f['signer_role'] ?? ''), 'attempt_id' => $f['attempt_id'] ?? null,
                'exam_id' => isset($f['exam_id']) ? (int) $f['exam_id'] : null, 'revoked_at' => null, 'created_at' => db_now(),
            ]);
            return $code;
        } catch (PDOException $e) {
            if (!db_is_duplicate($e) || $try >= 5) {
                throw $e;
            }
        }
    }
}

function cert_num($n) {
    return rtrim(rtrim(number_format((float) $n, 2, '.', ''), '0'), '.');
}

/* The certificate of a passed attempt, as cert_create takes it. */
function cert_fields_from_attempt($attempt, $opts) {
    return [
        'name' => (string) $attempt['name'], 'email' => (string) $attempt['email'], 'title' => $opts['title'],
        'line' => 'for successfully passing the online exam', 'course' => (string) $attempt['exam_title'],
        'score' => cert_num($attempt['percent']) . '% (' . cert_num($attempt['score']) . ' / ' . (int) $attempt['total'] . ' marks)',
        'issued_on' => date('Y-m-d', (int) ($attempt['submitted'] ?? time())), 'design' => $opts['design'],
        'signer' => $opts['signer'], 'signer_role' => $opts['signer_role'],
        'attempt_id' => (string) $attempt['id'], 'exam_id' => (int) $attempt['exam_id'],
    ];
}

/* The certificate of a passed attempt: the one it has, or a new one. Returns [code, new?] or [null, false]. */
function cert_issue_for_attempt($attempt, $opts) {
    if (($attempt['status'] ?? '') !== 'done' || empty($attempt['passed'])) {
        return [null, false];
    }
    $have = cert_for_attempt($attempt['id']);
    if ($have) {
        return [$have['code'], false];
    }
    return [cert_create(cert_fields_from_attempt($attempt, $opts)), true];
}

function cert_set_revoked($code, $revoked) {
    return db_update('site_certificates', ['revoked_at' => $revoked ? db_now() : null], ['code' => (string) $code]) > 0;
}

function cert_delete($code) {
    return db_run('DELETE FROM site_certificates WHERE code = ?', [(string) $code])->rowCount() > 0;
}

function cert_url($code) {
    list($site) = form_site_host();
    return (cert_https() ? 'https://' : 'http://') . $site . '/certificate.php?code=' . rawurlencode($code);
}

function cert_https() {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'
        || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443'
        || !isset($_SERVER['HTTP_HOST']);
}

/* Emails the certificate's link to the person. */
function cert_email($settings, $cert, $opts) {
    if ($cert['email'] === '') {
        return false;
    }
    $first = preg_split('/\s+/', trim($cert['name']))[0] ?? '';
    return form_mail($settings, $cert['email'], $cert['title'] . ' – ' . $opts['org'],
        "Dear $first,\n\nCongratulations! " . $opts['org'] . " has given you a certificate" .
        ($cert['course'] !== '' ? ' for “' . $cert['course'] . '”' : '') . ".\n\n" .
        "Open it here (print it, or save it as a PDF):\n" . cert_url($cert['code']) . "\n\n" .
        "Certificate number: " . $cert['code'] . "\n\nWell done, and best wishes,\n" . $opts['org'] . "\n");
}

function cert_date_text($ymd) {
    $t = strtotime($ymd . ' 12:00:00');
    return $t ? date('j F Y', $t) : $ymd;
}

/* The certificate itself (HTML). The styles are .cert… in assets/style.css. */
function cert_render($c, $opts) {
    $e = function ($v) { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); };
    list($site) = form_site_host();
    $design = isset(CERT_DESIGNS[$c['design']]) ? $c['design'] : 'classic';
    $seal = '<svg viewBox="0 0 120 120" aria-hidden="true"><g class="cert-seal-rays">' .
            implode('', array_map(function ($i) { return '<path d="M60 4 66 22 54 22Z" transform="rotate(' . ($i * 15) . ' 60 60)"/>'; }, range(0, 23))) .
            '</g><circle cx="60" cy="60" r="40" class="cert-seal-disc"/><circle cx="60" cy="60" r="33" class="cert-seal-ring"/>' .
            '<path d="m60 38 6.5 13.2 14.5 2.1-10.5 10.2 2.5 14.5L60 71.2l-13 6.8 2.5-14.5L39 53.3l14.5-2.1Z" class="cert-seal-star"/></svg>';
    ob_start(); ?>
<div class="cert cert-<?= $design ?><?= $c['revoked'] ? ' cert-revoked' : '' ?>">
  <div class="cert-frame">
    <div class="cert-inner">
      <div class="cert-top"><span class="cert-logo"><?= CERT_LOGO ?></span><span class="cert-org"><?= $e($opts['org']) ?></span></div>
      <p class="cert-title"><?= $e($c['title']) ?></p>
      <p class="cert-small">This is proudly presented to</p>
      <p class="cert-name"><?= $e($c['name']) ?></p>
      <?php if ($c['line'] !== ''): ?><p class="cert-line"><?= $e($c['line']) ?></p><?php endif; ?>
      <?php if ($c['course'] !== ''): ?><p class="cert-course"><?= $e($c['course']) ?></p><?php endif; ?>
      <?php if ($c['score'] !== ''): ?><p class="cert-score">with a score of <strong><?= $e($c['score']) ?></strong></p><?php endif; ?>
      <div class="cert-foot">
        <div class="cert-sign"><span class="cert-sign-name"><?= $e($c['signer'] !== '' ? $c['signer'] : $opts['org']) ?></span>
          <span class="cert-rule"></span><span class="cert-sign-role"><?= $e($c['signer_role']) ?></span></div>
        <div class="cert-seal"><?= $seal ?></div>
        <div class="cert-sign"><span class="cert-sign-name"><?= $e(cert_date_text($c['issued_on'])) ?></span>
          <span class="cert-rule"></span><span class="cert-sign-role">Date</span></div>
      </div>
      <p class="cert-code">Certificate no. <strong><?= $e($c['code']) ?></strong> · Check it at <?= $e($site) ?>/certificate.php</p>
    </div>
  </div>
  <?php if ($c['revoked']): ?><div class="cert-void" aria-hidden="true">CANCELLED</div><?php endif; ?>
</div>
<?php
    return ob_get_clean();
}
