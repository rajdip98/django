<?php
/*
 * Contact form handler for the website (contact.html). Works on any host with PHP
 * (every cPanel host), with no other setup.
 *
 * Each message is:
 *   1. saved in a private file (contact-messages/messages.csv, next to public_html
 *      when possible, so that the web cannot reach it), and
 *   2. emailed to the address in contact-settings.php ("to"), when that file exists.
 *
 * Read the saved messages at /contact-messages.php with the password from
 * contact-settings.php ("password").
 *
 * contact-settings.php (keep it private, never commit it):
 *   <?php return ["to" => "you@example.com", "from" => "noreply@your-domain", "password" => "..."];
 * ("to" may list several addresses separated by commas.)
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function reply($status, $ok, $message) {
    http_response_code($status);
    echo json_encode(['ok' => $ok, 'message' => $message]);
    exit;
}

function one_line($value, $max) {
    $value = preg_replace('/[\r\n\t]+/', ' ', (string) $value);
    return trim(function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max));
}

require __DIR__ . '/contact-storage.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    reply(405, false, 'Please use the form on the contact page.');
}

$settings = contact_settings();
$name = one_line($_POST['name'] ?? '', 100);
$email = one_line($_POST['email'] ?? '', 254);
$phone = one_line($_POST['phone'] ?? '', 30);
$topic = one_line($_POST['subject'] ?? 'Message', 60);
$message = trim((string) ($_POST['message'] ?? ''));
if (function_exists('mb_substr')) {
    $message = mb_substr($message, 0, 5000);
} else {
    $message = substr($message, 0, 5000);
}

// Robots fill in every box, people leave the hidden "website" box empty.
if (trim((string) ($_POST['website'] ?? '')) !== '') {
    reply(200, true, 'Thank you. Your message has been sent.');
}
if ($name === '' || $message === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    reply(400, false, 'Please fill in your name, a valid email address and your message.');
}

$dir = contact_storage_dir();
if ($dir === null) {
    reply(500, false, 'The message could not be saved on the server. Please try again later.');
}

// At most 5 messages an hour from one address.
$ip = $_SERVER['REMOTE_ADDR'] ?? '';
$ipKey = hash('sha256', $ip . '|' . __DIR__);
$limitFile = $dir . '/ratelimit.json';
$now = time();
$fh = fopen($limitFile, 'c+');
if ($fh) {
    flock($fh, LOCK_EX);
    $data = json_decode(stream_get_contents($fh), true);
    if (!is_array($data)) {
        $data = [];
    }
    foreach ($data as $key => $times) {
        $data[$key] = array_values(array_filter((array) $times, function ($t) use ($now) { return $t > $now - 3600; }));
        if (!$data[$key]) {
            unset($data[$key]);
        }
    }
    if (count($data[$ipKey] ?? []) >= 5) {
        flock($fh, LOCK_UN);
        fclose($fh);
        reply(429, false, 'You have sent several messages in the last hour. Please wait a little before sending another one.');
    }
    $data[$ipKey][] = $now;
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($data));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    @chmod($limitFile, 0600);
}

// Save the message.
$row = [date('Y-m-d H:i:s'), $name, $email, $phone, $topic, $message];
$csv = $dir . '/messages.csv';
$isNew = !file_exists($csv);
$out = fopen($csv, 'a');
if (!$out) {
    reply(500, false, 'The message could not be saved on the server. Please try again later.');
}
flock($out, LOCK_EX);
if ($isNew) {
    fputcsv($out, ['Date', 'Name', 'Email', 'Phone', 'Topic', 'Message']);
}
// A spreadsheet must not run text from the web as a formula.
fputcsv($out, array_map(function ($v) {
    return preg_match('/^[=+\-@\t\r]/', $v) && !preg_match('/^\+?[\d\s()\-]+$/', $v) ? "'" . $v : $v;
}, $row));
flock($out, LOCK_UN);
fclose($out);
@chmod($csv, 0600);

// Email it.
$to = trim((string) ($settings['to'] ?? ''));
if ($to !== '' && function_exists('mail')) {
    $site = strtolower(preg_replace('/[^A-Za-z0-9.:\-]/', '', $_SERVER['HTTP_HOST'] ?? 'localhost'));
    $domain = preg_replace('/^www\./', '', preg_replace('/:\d+$/', '', $site));
    $from = trim((string) ($settings['from'] ?? '')) ?: 'noreply@' . $domain;
    $siteName = one_line($settings['site_name'] ?? 'Student Cart Online', 80);
    $subject = '=?UTF-8?B?' . base64_encode("[$siteName] $topic – $name") . '?=';
    $body = $message . "\n\n--\nName: $name\nEmail: $email\n" . ($phone !== '' ? "Phone: $phone\n" : '') .
        "Topic: $topic\n\nReply to this email to answer the sender.\nAll messages: https://$site/contact-messages.php\n";
    $headers = "From: $siteName <$from>\r\nReply-To: $email\r\nMIME-Version: 1.0\r\n" .
        "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit";
    @mail($to, $subject, $body, $headers, '-f' . $from);
}

reply(200, true, 'Thank you. Your message has been sent. We usually reply within one working day, by email.');
