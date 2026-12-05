<?php
/* Shared by contact.php, register.php and admin.php: settings and the private folder for messages. */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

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

function form_reply($status, $ok, $message, $extra = []) {
    http_response_code($status);
    echo json_encode(['ok' => $ok, 'message' => $message] + $extra);
    exit;
}

function form_one_line($value, $max) {
    $value = preg_replace('/[\r\n\t]+/', ' ', (string) $value);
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

function form_csv_append($file, $header, $row) {
    $isNew = !file_exists($file);
    $out = fopen($file, 'a');
    if (!$out) {
        return false;
    }
    flock($out, LOCK_EX);
    if ($isNew) {
        fputcsv($out, $header);
    }
    fputcsv($out, array_map('form_csv_safe', $row));
    flock($out, LOCK_UN);
    fclose($out);
    @chmod($file, 0600);
    return true;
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
