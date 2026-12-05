<?php
/*
 * Registration on the website (register.html), for while the exam portal is not running.
 *
 * Each registration is saved in contact-messages/registrations.csv (private, next to
 * public_html), you get an email, and the student gets a confirmation. When the exam
 * portal starts, it creates an account for everyone in that file and emails them a
 * link to set their password (python manage.py import_website_registrations, run by
 * the portal by itself on cPanel). No passwords are collected here.
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

require __DIR__ . '/contact-storage.php';

const REGISTRATION_HEADER = ['Date', 'First name', 'Last name', 'Email', 'Phone', 'I am a', 'Board', 'Class',
                             'School / college', 'Guardian email'];
const LEARNER_TYPES = ['school', 'college', 'aspirant', 'professional', 'other'];

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    form_reply(405, false, 'Please use the form on the register page.');
}

$settings = contact_settings();
$first = form_one_line($_POST['first_name'] ?? '', 150);
$last = form_one_line($_POST['last_name'] ?? '', 150);
$email = strtolower(form_one_line($_POST['email'] ?? '', 254));
$phone = form_one_line($_POST['phone'] ?? '', 30);
$type = in_array($_POST['learner_type'] ?? '', LEARNER_TYPES, true) ? $_POST['learner_type'] : 'other';
$board = form_one_line($_POST['board'] ?? '', 40);
$class = (string) ($_POST['class_level'] ?? '');
$class = ctype_digit($class) && (int) $class >= 1 && (int) $class <= 12 ? $class : '';
$school = form_one_line($_POST['institution'] ?? '', 200);
$guardian = strtolower(form_one_line($_POST['guardian_email'] ?? '', 254));

if (trim((string) ($_POST['website'] ?? '')) !== '') {
    form_reply(200, true, 'Thank you for registering.');
}
if ($first === '' || $last === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    form_reply(400, false, 'Please fill in your first name, last name and a valid email address.');
}
if ($guardian !== '' && !filter_var($guardian, FILTER_VALIDATE_EMAIL)) {
    form_reply(400, false, 'The parent / guardian email address is not valid.');
}
if (empty($_POST['agree'])) {
    form_reply(400, false, 'Please accept the terms and the privacy policy.');
}

$dir = contact_storage_dir();
if ($dir === null) {
    form_reply(500, false, 'The registration could not be saved on the server. Please try again later.');
}
$file = $dir . '/registrations.csv';

// One registration per email address.
if (is_file($file) && ($fh = fopen($file, 'r'))) {
    fgetcsv($fh);
    while (($row = fgetcsv($fh)) !== false) {
        if (strtolower($row[3] ?? '') === $email) {
            fclose($fh);
            form_reply(200, true, 'You are already registered with this email address. We will email you a link to ' .
                                  'set your password as soon as online exams open.');
        }
    }
    fclose($fh);
}
if (form_rate_limited($dir, 'register', 5)) {
    form_reply(429, false, 'Several registrations were sent from here in the last hour. Please try again later.');
}
if (!form_csv_append($file, REGISTRATION_HEADER,
                     [date('Y-m-d H:i:s'), $first, $last, $email, $phone, $type, $board, $class, $school, $guardian])) {
    form_reply(500, false, 'The registration could not be saved on the server. Please try again later.');
}

list($site) = form_site_host();
$siteName = form_one_line($settings['site_name'] ?? 'Student Cart Online', 80);
form_mail($settings, $settings['to'] ?? '', "[$siteName] New registration – $first $last",
    "A student registered on the website.\n\nName: $first $last\nEmail: $email\n" .
    ($phone !== '' ? "Phone: $phone\n" : '') . "I am a: $type\n" . ($board !== '' ? "Board: $board\n" : '') .
    ($class !== '' ? "Class: $class\n" : '') . ($school !== '' ? "School / college: $school\n" : '') .
    "\nAll registrations: https://$site/contact-messages.php\n" .
    "When the exam portal starts, it creates their account and emails them a link to set a password.\n",
    $email);
form_mail($settings, $email, "Welcome to $siteName",
    "Hello $first,\n\nThank you for registering with $siteName.\n\nOnline exams are opening soon. As soon as they " .
    "open, we will email you a link to set your password and log in. You do not need to register again.\n\n" .
    "Questions? Reply to this email or visit https://$site/contact.html\n\n$siteName\n",
    trim(explode(',', (string) ($settings['to'] ?? ''))[0]));

form_reply(200, true, "Thank you, $first! You are registered. We have sent you a confirmation email, and we will " .
                      'email you a link to set your password as soon as online exams open.');
