<?php
/* Shared by contact.php, register.php and admin.php: settings, the private folder, and (site-db.php) the database. */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

/* Fields are single values, except the few lists the forms send on purpose (name[]=… or name[key]=…). Any other field
   that arrives as a list (only a hand-made request does that) is taken as empty: no PHP warnings, no surprises further on. */
const FORM_LIST_FIELDS = ['q', 'perm', 'groups', 'pick', 'addon', 'job', 'step', 'item_classes'];
foreach ($_GET as $formKey => $formValue) {
    if (is_array($formValue)) {
        $_GET[$formKey] = '';
    }
}
foreach ($_POST as $formKey => $formValue) {
    if (is_array($formValue) && !in_array($formKey, FORM_LIST_FIELDS, true)) {
        $_POST[$formKey] = '';
    }
}
foreach ($_REQUEST as $formKey => $formValue) {
    if (is_array($formValue)) {
        $_REQUEST[$formKey] = $_POST[$formKey] ?? '';
    }
}
unset($formKey, $formValue);

const MESSAGE_HEADER = ['Date', 'Name', 'Email', 'Phone', 'Topic', 'Message'];
const REGISTRATION_HEADER = ['Date', 'First name', 'Last name', 'Email', 'Phone', 'I am a', 'Board', 'Class',
                             'School / college', 'Guardian email'];

function contact_settings() {
    $file = __DIR__ . '/contact-settings.php';
    if (is_file($file)) {
        $settings = include $file;
        if (is_array($settings)) {
            return $settings;
        }
    }
    return [];
}

/* True when $given matches the password in contact-settings.php: "password" (plain) or
   "password_sha256" + "salt" (sha256 of salt followed by the password). */
function contact_password_ok($settings, $given) {
    if ($given === '') {
        return false;
    }
    if (!empty($settings['password_sha256'])) {
        return hash_equals(strtolower($settings['password_sha256']), hash('sha256', ($settings['salt'] ?? '') . $given));
    }
    $plain = (string) ($settings['password'] ?? '');
    return $plain !== '' && hash_equals($plain, $given);
}

function contact_password_set($settings) {
    return !empty($settings['password_sha256']) || (string) ($settings['password'] ?? '') !== '';
}

/* A writable folder the web cannot reach: next to public_html when possible. */
function contact_storage_dir() {
    $candidates = [dirname(__DIR__) . '/contact-messages', __DIR__ . '/contact-messages'];
    foreach ($candidates as $dir) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        if (is_dir($dir) && is_writable($dir)) {
            // Harmless outside the web folder; inside it, the web server refuses the files.
            if (!file_exists($dir . '/.htaccess')) {
                @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
            }
            return $dir;
        }
    }
    return null;
}

/* ---- Live updates: the website's version, which changes when the admin changes something visitors see ----
 *
 * Every page carries it (<meta name="site-rev">) and version.php tells it; assets/site.js asks for it now and
 * then, and an open page or the app then shows (or quietly loads) the new version. It is made of a number kept
 * in the private folder (site-rev.txt, changed by site_rev_bump()) and the date and size of the files a new zip
 * replaces, so uploading the website again counts as a change too.
 */
const SITE_REV_FILES = ['sw.js', 'index.html', 'assets/site.js', 'assets/style.css', 'assets/chat.js'];

function site_rev() {
    static $rev = null;
    if ($rev === null) {
        $dir = contact_storage_dir();
        $parts = [$dir ? trim((string) @file_get_contents($dir . '/site-rev.txt')) : ''];
        clearstatcache();
        foreach (SITE_REV_FILES as $file) {
            $path = __DIR__ . '/' . $file;
            $parts[] = $file . ':' . (int) @filemtime($path) . ':' . (int) @filesize($path);
        }
        $rev = substr(sha1(implode('|', $parts)), 0, 12);
    }
    return $rev;
}

/* Marks the website as changed (once per request, when it ends): open pages and the app pick it up. */
function site_rev_bump() {
    static $planned = false;
    if ($planned) {
        return;
    }
    $planned = true;
    register_shutdown_function(function () {
        $dir = contact_storage_dir();
        if ($dir) {
            @file_put_contents($dir . '/site-rev.txt', bin2hex(random_bytes(8)) . ' ' . time() . "\n", LOCK_EX);
        }
    });
}

/* Tables that hold what visitors see: a change to one of them by the admin (or by the website's own jobs) is an update. */
const SITE_REV_TABLES = ['site_exams', 'site_questions', 'site_products', 'site_slides', 'site_notices', 'site_library',
                         'site_school_items', 'site_groups', 'site_group_members'];

/* Called by db_run() for each statement: the admin pages, tick.php and cron.php set $GLOBALS['SITE_REV_WATCH']. */
function site_rev_watch($sql) {
    if (!empty($GLOBALS['SITE_REV_WATCH']) &&
        preg_match('/^\s*(?:INSERT\s+INTO|UPDATE|DELETE\s+FROM|REPLACE\s+INTO)\s+[`"]?(\w+)/i', $sql, $m) &&
        in_array(strtolower($m[1]), SITE_REV_TABLES, true)) {
        site_rev_bump();
    }
}

/* ---- The website's logo (Admin → Settings → Logo): kept in the private folder, shown by logo.php ---- */

const SITE_LOGO_MAX = 2097152;                                      // 2 MB
const SITE_LOGO_TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];
const SITE_LOGO_SVG = '<svg viewBox="0 0 64 64" aria-hidden="true"><rect width="64" height="64" rx="14" fill="#fff"/><path d="M32 14 8 25l24 11 18-8.3V40h4V25L32 14Z" fill="#3b3fd8"/><path d="M18 33v8c0 4 6.3 8 14 8s14-4 14-8v-8l-14 6.4L18 33Z" fill="#8f93f0"/></svg>';

function site_logo_dir() {
    $base = contact_storage_dir();
    if (!$base) {
        return null;
    }
    $dir = "$base/logo";
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
        return null;
    }
    return $dir;
}

/* The type of a picture by its content (not its name): PNG, JPG or WebP, or ''. */
function site_picture_type($file) {
    $head = (string) @file_get_contents($file, false, null, 0, 16);
    if (strncmp($head, "\x89PNG\r\n\x1a\n", 8) === 0) {
        return 'image/png';
    }
    if (strncmp($head, "\xFF\xD8\xFF", 3) === 0) {
        return 'image/jpeg';
    }
    if (substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WEBP') {
        return 'image/webp';
    }
    return '';
}

/*
 * A small copy of an uploaded picture, for showing on the website: at most $max pixels on its longest
 * side. A phone photo or a 2 MB PNG would otherwise be sent whole to every visitor (the logo shows at
 * about 40 pixels on every page). The copy is made once, kept in the private folder (pictures/), and
 * made again when the picture changes. Pictures with see-through parts stay PNG; others become JPEG.
 * Returns the copy's path, or $path itself when it is already small or no copy can be made.
 */
function site_picture_small($path, $max) {
    $max = max(16, (int) $max);
    $info = $path && is_file($path) ? @getimagesize($path) : false;
    if (!$info || !function_exists('imagecreatetruecolor')) {
        return $path;
    }
    [$w, $h] = $info;
    $size = (int) filesize($path);
    if ($w <= 0 || $h <= 0 || ($w <= $max && $h <= $max && $size <= 300000) || $w * $h > 40000000) {
        return $path;                                     // small enough already, or too big to open safely
    }
    $base = contact_storage_dir();
    $dir = $base ? "$base/pictures" : null;
    if (!$dir || (!is_dir($dir) && !@mkdir($dir, 0700, true))) {
        return $path;
    }
    $key = substr(sha1($path . '|' . filemtime($path) . '|' . $size . '|' . $max), 0, 24);
    foreach (['png', 'jpg'] as $ext) {
        if (is_file("$dir/$key.$ext")) {
            return "$dir/$key.$ext";
        }
    }
    $type = site_picture_type($path);
    $src = null;
    if ($type === 'image/png' && function_exists('imagecreatefrompng')) {
        $src = @imagecreatefrompng($path);
    } elseif ($type === 'image/jpeg' && function_exists('imagecreatefromjpeg')) {
        $src = @imagecreatefromjpeg($path);
    } elseif ($type === 'image/webp' && function_exists('imagecreatefromwebp')) {
        $src = @imagecreatefromwebp($path);
    }
    if (!$src) {
        return $path;
    }
    $scale = min(1, $max / max($w, $h));
    $nw = max(1, (int) round($w * $scale));
    $nh = max(1, (int) round($h * $scale));
    // See-through parts: a PNG or WebP whose colour type can hold them, with at least one pixel that is.
    $alpha = false;
    if ($type !== 'image/jpeg' && !imageistruecolor($src)) {
        $alpha = imagecolortransparent($src) >= 0;
    } elseif ($type !== 'image/jpeg') {
        $step = max(1, (int) floor(min($w, $h) / 64));
        for ($y = 0; $y < $h && !$alpha; $y += $step) {
            for ($x = 0; $x < $w; $x += $step) {
                if (((imagecolorat($src, $x, $y) >> 24) & 0x7F) > 0) {
                    $alpha = true;
                    break;
                }
            }
        }
    }
    $dst = imagecreatetruecolor($nw, $nh);
    if ($alpha) {
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
    } else {
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
    }
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    $ext = $alpha ? 'png' : 'jpg';
    $tmp = "$dir/$key." . bin2hex(random_bytes(4)) . '.tmp';
    $ok = $alpha ? @imagepng($dst, $tmp, 9) : @imagejpeg($dst, $tmp, 84);
    imagedestroy($src);
    imagedestroy($dst);
    if (!$ok || !is_file($tmp) || filesize($tmp) >= $size) {
        @unlink($tmp);
        return $path;                                     // the copy would not be smaller
    }
    @chmod($tmp, 0600);
    if (!@rename($tmp, "$dir/$key.$ext")) {
        @unlink($tmp);
        return is_file("$dir/$key.$ext") ? "$dir/$key.$ext" : $path;
    }
    return "$dir/$key.$ext";
}

/*
 * Sends a picture file and stops. Browsers that already have it (the same ETag) get "304 Not Modified"
 * and nothing else, so a returning visitor does not download it again.
 */
function site_send_picture($path, $type, $cache) {
    $etag = '"' . substr(sha1($path . '|' . filemtime($path) . '|' . filesize($path)), 0, 20) . '"';
    header('Content-Type: ' . $type);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: ' . $cache);
    header('ETag: ' . $etag);
    $seen = (string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '');
    if ($seen !== '' && in_array($etag, array_map('trim', explode(',', $seen)), true)) {
        http_response_code(304);
        exit;
    }
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

/* The uploaded logo's file name ('' for none) and its full path. */
function site_logo_name($settings) {
    $name = (string) ($settings['site_logo'] ?? '');
    return preg_match('/^[a-f0-9]{16}\.(png|jpg|webp)$/', $name) ? $name : '';
}

function site_logo_path($settings) {
    $name = site_logo_name($settings);
    $dir = $name !== '' ? site_logo_dir() : null;
    return $dir && is_file("$dir/$name") ? "$dir/$name" : null;
}

/* The logo's web address (it changes with each new logo, so browsers never show an old one), or ''. */
function site_logo_url($settings) {
    return site_logo_path($settings) ? 'logo.php?v=' . substr(site_logo_name($settings), 0, 16) : '';
}

/* The logo in the header: the uploaded picture, or the drawn cap. Then the site's name, unless the admin hid it. */
function site_logo_html($settings = null) {
    $settings = $settings ?? contact_settings();
    $name = htmlspecialchars(form_one_line($settings['site_name'] ?? 'Student Cart Online', 80) ?: 'Student Cart Online', ENT_QUOTES, 'UTF-8');
    $url = site_logo_url($settings);
    if ($url === '') {
        return SITE_LOGO_SVG . '<span>' . $name . '</span>';
    }
    $showName = (string) ($settings['site_logo_name'] ?? '1') !== '0';
    return '<img class="logo-img" src="' . $url . '" decoding="async" alt="' . ($showName ? '' : $name) . '">' . ($showName ? '<span>' . $name . '</span>' : '');
}

/* Keeps an uploaded logo ($_FILES entry). Returns [file name, problem]. */
function site_logo_keep($f) {
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return ['', ''];
    }
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
        return ['', in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            ? 'The logo is too big (up to 2 MB).' : 'The logo did not arrive. Please try again.'];
    }
    if ($f['size'] > SITE_LOGO_MAX) {
        return ['', 'The logo is too big (up to 2 MB).'];
    }
    $type = site_picture_type($f['tmp_name']);
    $size = $type !== '' ? @getimagesize($f['tmp_name']) : false;
    if ($type === '' || !$size || $size[0] < 16 || $size[1] < 16) {
        return ['', 'Please choose a PNG, JPG or WebP picture for the logo (a PNG with a clear background looks best).'];
    }
    $dir = site_logo_dir();
    if (!$dir) {
        return ['', 'The private folder for the logo could not be made on the server.'];
    }
    $name = bin2hex(random_bytes(8)) . '.' . SITE_LOGO_TYPES[$type];
    if (!@move_uploaded_file($f['tmp_name'], "$dir/$name")) {
        return ['', 'The logo could not be saved on the server.'];
    }
    @chmod("$dir/$name", 0600);
    return [$name, ''];
}

function form_reply($status, $ok, $message, $extra = []) {
    http_response_code($status);
    echo json_encode(['ok' => $ok, 'message' => $message] + $extra);
    exit;
}

function form_one_line($value, $max) {
    $value = preg_replace('/[\r\n\t]+/', ' ', is_array($value) ? '' : (string) $value);
    return trim(function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max));
}

/* True when this visitor already sent $max forms of this kind in the last hour. Otherwise this
   one is counted, unless $record is false (then it only checks). */
function form_rate_limited($dir, $kind, $max, $record = true) {
    $key = hash('sha256', $kind . '|' . ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . __DIR__);
    $file = $dir . '/ratelimit.json';
    $now = time();
    $fh = fopen($file, 'c+');
    if (!$fh) {
        return false;
    }
    flock($fh, LOCK_EX);
    $data = json_decode(stream_get_contents($fh), true);
    if (!is_array($data)) {
        $data = [];
    }
    foreach ($data as $k => $times) {
        $data[$k] = array_values(array_filter((array) $times, function ($t) use ($now) { return $t > $now - 3600; }));
        if (!$data[$k]) {
            unset($data[$k]);
        }
    }
    $limited = count($data[$key] ?? []) >= $max;
    if (!$limited && $record) {
        $data[$key][] = $now;
    }
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($data));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    @chmod($file, 0600);
    return $limited;
}

/* Text that a spreadsheet would run as a formula gets a leading apostrophe (phone numbers stay as they are). */
function form_csv_safe($value) {
    return preg_match('/^[=+\-@\t\r]/', $value) && !preg_match('/^\+?[\d\s()\-]+$/', $value) ? "'" . $value : $value;
}

/* The site's own address (with port) and its domain without www. */
function form_site_host() {
    $site = strtolower(preg_replace('/[^A-Za-z0-9.:\-]/', '', $_SERVER['HTTP_HOST'] ?? 'localhost'));
    $domain = preg_replace('/^www\./', '', preg_replace('/:\d+$/', '', $site));
    return [$site, $domain];
}

function form_mail($settings, $to, $subject, $body, $replyTo = '') {
    if (trim((string) $to) === '' || !function_exists('mail')) {
        return false;
    }
    list(, $domain) = form_site_host();
    $from = trim((string) ($settings['from'] ?? '')) ?: 'noreply@' . $domain;
    $siteName = form_one_line($settings['site_name'] ?? 'Student Cart Online', 80);
    $headers = "From: $siteName <$from>\r\n" . ($replyTo !== '' ? "Reply-To: $replyTo\r\n" : '') .
        "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit";
    return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers, '-f' . $from);
}

/* The same, with an HTML version for mail apps that show it (the plain text stays for the rest). */
function form_mail_html($settings, $to, $subject, $text, $html) {
    if (trim((string) $to) === '' || !function_exists('mail')) {
        return false;
    }
    list(, $domain) = form_site_host();
    $from = trim((string) ($settings['from'] ?? '')) ?: 'noreply@' . $domain;
    $siteName = form_one_line($settings['site_name'] ?? 'Student Cart Online', 80);
    $boundary = 'b' . bin2hex(random_bytes(12));
    $headers = "From: $siteName <$from>\r\nMIME-Version: 1.0\r\nContent-Type: multipart/alternative; boundary=\"$boundary\"";
    $body = "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" .
            chunk_split(base64_encode($text)) .
            "--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n" .
            chunk_split(base64_encode($html)) . "--$boundary--\r\n";
    return @mail($to, '=?UTF-8?B?' . base64_encode($subject) . '?=', $body, $headers, '-f' . $from);
}

/*
 * Parts of the website the admin can turn on or off (Administrator → Add-ons): [name, what it does,
 * on until the admin chooses]. The wallet, online payment (Razorpay, PhonePe) and the AI automation start off.
 */
const ADDONS = [
    'shop' => ['Shop', 'E-books, notes, question banks and video courses for sale (shop.php).', true],
    'library' => ['Study library', 'Free PDFs (books, notes, question banks) the teachers upload, for signed-in students.', true],
    'notices' => ['Notice board', 'The public Notices page (notices.php) and the notices in My account.', true],
    'parents' => ['Parent portal', 'Parents sign in to see their children’s results, marksheets and certificates (parent.php).', true],
    'register' => ['Student registration', 'New students can make their own account (register.html). Off: only the admin adds students.', true],
    'regcode' => ['Email code at registration', 'New students get a 6-digit code by email and type it in before their account is made, so every account has a real email address that belongs to the student. Off: the account is made at once.', true],
    'wallet' => ['Wallet', 'Each student has a wallet: they add money once (by UPI or online) and pay exam fees and shop items from it in one tap. You can add money (cash paid at the office), take it, and refund orders into it (Shop → Wallet).', false],
    'gateway' => ['Online payment (Razorpay)', 'Buyers pay by UPI, card, net banking or wallet on Razorpay’s page, and the exam or download unlocks by itself as soon as Razorpay confirms the money. Needs your Razorpay keys (Shop → Online payment).', false],
    'phonepe' => ['Online payment (PhonePe)', 'Buyers pay by UPI, card or net banking on PhonePe’s secure page, and the exam or download unlocks by itself as soon as PhonePe confirms the money. Works beside Razorpay or on its own. Needs your PhonePe keys (Shop → PhonePe payment).', false],
    'earnings' => ['Teacher earnings', 'Each teacher gets a share (30% at first) of the fee of every exam of theirs that a student pays for, in a wallet. Teachers ask for a payout; the admin approves it and sends the money by UPI or bank transfer (Teacher earnings in the menu).', true],
    'vault' => ['Exam Vault password', 'Teachers and admins type their own vault password (a second password) before exams, results and reports open; they lock again after 30 minutes without use. Off: no vault password. Either way each teacher opens only the exams they made, and the admin opens every exam.', true],
    'automation' => ['AI automation', 'The AI does the routine work by itself: checks online payments, reminds buyers who did not pay, writes each student feedback after an exam, finishes exams left open, emails you a daily report, and does what you ask it in plain words (AI Automation).', false],
];

function site_addon($key, $settings = null) {
    $settings = $settings ?? contact_settings();
    return (string) ($settings['addon_' . $key] ?? ((ADDONS[$key][2] ?? true) ? '1' : '0')) !== '0';
}

require_once __DIR__ . '/site-db.php';
