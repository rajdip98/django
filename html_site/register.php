<?php
/*
 * Registration on the website (register.html): creates the student's account and logs them in,
 * so they can take exams straight away (exam.php).
 *
 * The account is kept in the website's database (site-db.php, table site_students; the password
 * only as a password_hash() fingerprint). Each registration is also added to site_registrations
 * (the admin's Students page and its download), you get an email, and the student gets a
 * welcome email.
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

require __DIR__ . '/site-layout.php';

const LEARNER_TYPES = ['school', 'college', 'aspirant', 'professional', 'other'];

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    form_reply(405, false, 'Please use the form on the register page.');
}
if (!site_same_origin()) {
    form_reply(403, false, 'Please register on this website’s own register page.');
}

$settings = contact_settings();
if (!site_addon('register', $settings)) {
    form_reply(403, false, 'New accounts are made by the school just now. Please ask your teacher for your sign-in.');
}
$first = form_one_line($_POST['first_name'] ?? '', 150);
$last = form_one_line($_POST['last_name'] ?? '', 150);
$email = strtolower(form_one_line($_POST['email'] ?? '', 254));
$phone = form_one_line($_POST['phone'] ?? '', 30);
$type = in_array($_POST['learner_type'] ?? '', LEARNER_TYPES, true) ? $_POST['learner_type'] : 'other';
$board = form_one_line($_POST['board'] ?? '', 40);
$class = (string) ($_POST['class_level'] ?? '');
$class = ctype_digit($class) && (int) $class >= 1 && (int) $class <= 12 ? $class : '';
$subject = form_one_line($_POST['subject'] ?? '', 100);
$chapter = form_one_line($_POST['chapter'] ?? '', 150);
$school = form_one_line($_POST['institution'] ?? '', 200);
$guardian = strtolower(form_one_line($_POST['guardian_email'] ?? '', 254));
$password = (string) ($_POST['password'] ?? '');

if (trim((string) ($_POST['website'] ?? '')) !== '') {
    form_reply(200, true, 'Thank you for registering.');
}
if ($first === '' || $last === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 191) {
    form_reply(400, false, 'Please fill in your first name, last name and a valid email address.');
}
if (strlen($password) < 8) {
    form_reply(400, false, 'Please choose a password of at least 8 characters.');
}
if ($password !== (string) ($_POST['password2'] ?? '')) {
    form_reply(400, false, 'The two passwords are not the same.');
}
if ($type === 'school' && ($board === '' || $class === '' || $subject === '' || $chapter === '')) {
    form_reply(400, false, 'Please choose your board, class, subject and chapter: your exams are made for them.');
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
if (student_get($email)) {
    form_reply(400, false, 'There is already an account with this email address. Please log in ' .
                           '(or use “Forgot your password?” on the log in page).', ['redirect' => 'login.html']);
}
if (form_rate_limited($dir, 'register', 5)) {
    form_reply(429, false, 'Several registrations were sent from here in the last hour. Please try again later.');
}

$why = student_create([
    'email' => $email, 'first_name' => $first, 'last_name' => $last, 'phone' => $phone, 'learner_type' => $type,
    'board' => $board, 'class_level' => $class, 'institution' => $school, 'guardian_email' => $guardian,
    'subject' => $subject, 'chapter' => $chapter,
], $password);
if ($why === 'exists') {
    form_reply(400, false, 'There is already an account with this email address. Please log in.', ['redirect' => 'login.html']);
}
if ($why !== '') {
    form_reply(500, false, $why);
}

// The admin's list of registrations (people who registered before accounts existed are in it already).
if (!form_registration_listed($email)) {
    form_save('registrations', [date('Y-m-d H:i:s'), $first, $last, $email, $phone, $type, $board, $class, $school, $guardian]);
}

student_sign_in($email);

list($site) = form_site_host();
$siteName = form_one_line($settings['site_name'] ?? 'Student Cart Online', 80);
form_mail($settings, $settings['to'] ?? '', "[$siteName] New registration – $first $last",
    "A student registered on the website.\n\nName: $first $last\nEmail: $email\n" .
    ($phone !== '' ? "Phone: $phone\n" : '') . "I am a: $type\n" . ($board !== '' ? "Board: $board\n" : '') .
    ($class !== '' ? "Class: $class\n" : '') . ($subject !== '' ? "Subject: $subject\n" : '') . ($chapter !== '' ? "Chapter: $chapter\n" : '') .
    ($school !== '' ? "School / college: $school\n" : '') .
    "\nAll registrations: https://$site/admin.php?view=registrations\n",
    $email);
form_mail($settings, $email, "Welcome to $siteName",
    "Hello $first,\n\nThank you for registering with $siteName. Your account is ready.\n\n" .
    "Take an exam: https://$site/exams.html\nYour results: https://$site/student.php\n\n" .
    "Log in with this email address and the password you chose. Forgot it? Use “Forgot your password?” " .
    "on the log in page.\n\nQuestions? Reply to this email or visit https://$site/contact.html\n\n$siteName\n",
    trim(explode(',', (string) ($settings['to'] ?? ''))[0]));

form_reply(200, true, "Welcome, $first! Your account is ready and you are logged in. Opening the exams…",
           ['redirect' => 'exams.html']);
