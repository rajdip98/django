<?php
/*
 * Registration on the website (register.html): creates the student's account and logs them in,
 * so they can take exams straight away (exam.php).
 *
 * First the email address is checked (add-on "Email code at registration", on until the admin turns it
 * off): the form is sent once without a code, a 6-digit code goes to the address, and the form is sent
 * again with the code. Only the code's fingerprint is kept, in the visitor's session, for 10 minutes and
 * at most 5 tries; a new code can be asked for once a minute.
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
$type = is_string($_POST['learner_type'] ?? null) && isset(LEARNER_TYPES[$_POST['learner_type']]) ? $_POST['learner_type'] : 'other';   // exam-store.php
$board = form_one_line($_POST['board'] ?? '', 40);
$class = (string) ($_POST['class_level'] ?? '');
$class = ctype_digit($class) && (int) $class >= 1 && (int) $class <= 12 ? $class : '';
$subject = form_one_line($_POST['subject'] ?? '', 100);
$chapter = $subject === '' ? '' : form_one_line($_POST['chapter'] ?? '', 150);   // all subjects: all chapters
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
if ($type === 'school' && ($board === '' || $class === '')) {
    form_reply(400, false, 'Please choose your board and class: your exams are made for them.');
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
if (form_rate_limited($dir, 'register', 5, false)) {
    form_reply(429, false, 'Several registrations were sent from here in the last hour. Please try again later.');
}

if (site_addon('regcode', $settings)) {
    register_email_check($settings, $dir, $email, $first);      // replies (and stops) until the right code is typed
}
form_rate_limited($dir, 'register', 5);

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

/*
 * The email code. Without the right code it replies (and stops): it sends a code (the first time, after
 * "send a new code", or when the email address was changed), or says why the typed code is not right.
 * With the right code it returns, and the account is made.
 */
function register_email_check($settings, $dir, $email, $first) {
    $max = 5;                                            // wrong codes before a new one is needed
    student_session_start();
    $pending = $_SESSION['reg_code'] ?? null;
    if (!is_array($pending) || ($pending['email'] ?? '') !== $email) {
        $pending = null;                                 // none yet, or for another address: a new code
    }
    $typed = preg_replace('/\D/', '', is_string($_POST['email_code'] ?? null) ? $_POST['email_code'] : '');
    $resend = !empty($_POST['resend']);
    if ($pending && !$resend && $typed !== '') {
        if (time() > (int) $pending['until']) {
            unset($_SESSION['reg_code']);
            form_reply(400, false, 'This code is more than 10 minutes old. Press “send a new code” and use the new one.', ['need_code' => true]);
        }
        if (strlen($typed) === 6 && hash_equals((string) $pending['hash'], register_code_hash($typed, $email, (string) $pending['salt']))) {
            unset($_SESSION['reg_code']);
            return;
        }
        $_SESSION['reg_code']['tries'] = $tries = (int) $pending['tries'] + 1;
        if ($tries >= $max) {
            unset($_SESSION['reg_code']);
            form_reply(400, false, 'That code was not right too many times. Press “send a new code” and use the new one.', ['need_code' => true]);
        }
        $left = $max - $tries;
        form_reply(400, false, 'That code is not right. Check the newest email from us and type its 6 digits (' . $left .
                               ($left === 1 ? ' try' : ' tries') . ' left).', ['need_code' => true]);
    }
    if ($pending && !$resend) {
        form_reply(400, false, "Please type the 6-digit code we emailed to $email.", ['need_code' => true]);
    }
    if ($pending && time() - (int) $pending['sent'] < 60) {
        $wait = 60 - (time() - (int) $pending['sent']);
        form_reply(429, false, "A code was sent to $email a moment ago. Please wait $wait seconds before asking for a new one " .
                               '(and look in the Spam folder too).', ['need_code' => true]);
    }
    if (form_rate_limited($dir, 'register_code', 8)) {
        form_reply(429, false, 'Several codes were sent from here in the last hour. Please try again later.');
    }
    $code = (string) random_int(100000, 999999);
    list($site) = form_site_host();
    $siteName = form_one_line($settings['site_name'] ?? 'Student Cart Online', 80);
    $sent = form_mail($settings, $email, "$code is your $siteName code",
        "Hello $first,\n\nYour code to finish registering on $siteName is:\n\n    $code\n\n" .
        "Type it on the register page. It works for 10 minutes.\n\n" .
        "Did not ask for it? Then someone typed your email address by mistake: you can ignore this email.\n\n$siteName\nhttps://$site/\n");
    if (!$sent) {
        form_reply(500, false, 'The code could not be emailed just now. Please try again in a few minutes, or contact us.');
    }
    $salt = bin2hex(random_bytes(16));
    $_SESSION['reg_code'] = ['email' => $email, 'hash' => register_code_hash($code, $email, $salt), 'salt' => $salt,
                             'until' => time() + 600, 'sent' => time(), 'tries' => 0];
    form_reply(200, true, "We emailed a 6-digit code to $email. Type it below and press “Check code and register”. " .
                          'Not there in a minute? Look in the Spam folder.', ['need_code' => true]);
}

function register_code_hash($code, $email, $salt) {
    return hash_hmac('sha256', $code . '|' . $email, $salt);
}
