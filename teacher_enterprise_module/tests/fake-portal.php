<?php
/*
 * Test stand-in for the existing portal's sign-in (PHP's built-in server
 * only; answers 404 anywhere else). It writes who is signed in into the
 * portal's PHP session, in two shapes:
 *   - plain keys, read by the 'session' adapter (teacher_id, admin, ...)
 *   - $_SESSION['portal_user'], read by tests/fake-portal-auth.php for the
 *     'callback' adapter.
 *   ?as=teacher&id=T-1&email=..&name=..   ?as=student&...&verified=1
 *   ?as=admin&email=..                    ?as=role&role=..&id=..   ?as=logout
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}
session_name('PHPSESSID');
session_start();
$get = function (string $k): string {
    return (string) ($_GET[$k] ?? '');
};
$as = $get('as');
session_regenerate_id(true);   // a real portal changes the session id at sign-in
$_SESSION = [];
if ($as === 'teacher') {
    $_SESSION = ['teacher_id' => $get('id'), 'teacher_email' => $get('email'), 'teacher_name' => $get('name')];
} elseif ($as === 'student') {
    $_SESSION = ['student_id' => $get('id'), 'student_email' => $get('email'), 'student_name' => $get('name'), 'student_verified' => $get('verified') === '1'];
} elseif ($as === 'admin') {
    $_SESSION = ['admin' => true, 'admin_email' => $get('email')];
}
if (in_array($as, ['teacher', 'student', 'admin', 'role'], true)) {
    $_SESSION['portal_user'] = ['role' => $as === 'role' ? $get('role') : $as, 'external_id' => $get('id'), 'email' => $get('email'),
                                'name' => $get('name'), 'registered' => $get('verified') === '1'];
}
header('Content-Type: text/plain; charset=utf-8');
echo 'portal: ' . ($as === '' ? 'nobody' : $as);
