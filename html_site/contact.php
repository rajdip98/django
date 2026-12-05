<?php
/*
 * Contact form handler for the website (contact.html). Works on any host with PHP
 * (every cPanel host), with no other setup.
 *
 * Each message is:
 *   1. saved in the website's database (site-db.php, table site_messages: MySQL / MariaDB,
 *      or a private database file next to public_html), and
 *   2. emailed to the address in contact-settings.php ("to"), when that file exists, and
 *   3. read by the AI, when there is an AI key (reply-store.php): it works out what the person needs and
 *      writes a reply – a draft for the admin, or (Settings → AI replies: "Send at once") an email.
 *      This happens after the visitor has their answer, so the form stays quick.
 *
 * Read and answer the saved messages in the website admin (/admin.html or /admin.php)
 * with the password from contact-settings.php.
 *
 * contact-settings.php (keep it private, never commit it):
 *   <?php return ["to" => "you@example.com", "from" => "noreply@your-domain", "password" => "..."];
 * ("to" may list several addresses separated by commas.)
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

require __DIR__ . '/contact-storage.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    form_reply(405, false, 'Please use the form on the contact page.');
}

$settings = contact_settings();
$name = form_one_line($_POST['name'] ?? '', 100);
$email = form_one_line($_POST['email'] ?? '', 254);
$phone = form_one_line($_POST['phone'] ?? '', 30);
$topic = form_one_line($_POST['subject'] ?? 'Message', 60);
$message = trim((string) ($_POST['message'] ?? ''));
$message = function_exists('mb_substr') ? mb_substr($message, 0, 5000) : substr($message, 0, 5000);

// Robots fill in every box, people leave the hidden "website" box empty.
if (trim((string) ($_POST['website'] ?? '')) !== '') {
    form_reply(200, true, 'Thank you. Your message has been sent.');
}
if ($name === '' || $message === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    form_reply(400, false, 'Please fill in your name, a valid email address and your message.');
}

$dir = contact_storage_dir();
if ($dir === null) {
    form_reply(500, false, 'The message could not be saved on the server. Please try again later.');
}
if (form_rate_limited($dir, 'contact', 5)) {
    form_reply(429, false, 'You have sent several messages in the last hour. Please wait a little before sending another one.');
}
$messageId = form_save('messages', [date('Y-m-d H:i:s'), $name, $email, $phone, $topic, $message]);
if (!$messageId) {
    form_reply(500, false, 'The message could not be saved on the server. Please try again later.');
}

list($site) = form_site_host();
$siteName = form_one_line($settings['site_name'] ?? 'Student Cart Online', 80);
form_mail($settings, $settings['to'] ?? '', "[$siteName] $topic – $name",
    $message . "\n\n--\nName: $name\nEmail: $email\n" . ($phone !== '' ? "Phone: $phone\n" : '') .
    "Topic: $topic\n\nReply to this email to answer the sender.\nAll messages: https://$site/admin.php\n",
    $email);

$thanks = 'Thank you. Your message has been sent. We usually reply within one working day, by email.';
require __DIR__ . '/reply-store.php';
if (reply_mode($settings) === 'off' || !ai_keys($settings)) {
    form_reply(200, true, $thanks);
}

// The visitor gets the answer now; the AI writes its reply afterwards.
ignore_user_abort(true);
$out = json_encode(['ok' => true, 'message' => $thanks]);
http_response_code(200);
header('Content-Length: ' . strlen($out));
header('Connection: close');
while (ob_get_level() > 0) {
    ob_end_flush();
}
echo $out;
flush();
if (function_exists('litespeed_finish_request')) {
    litespeed_finish_request();
} elseif (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
}
@set_time_limit(180);
reply_new_message($settings, $messageId);
