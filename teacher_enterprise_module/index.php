<?php
/*
 * Teacher Enterprise Module: entry page.
 * Signed in -> the right dashboard. Otherwise the sign-in form (standalone
 * adapter) or a note to sign in on the portal (session / callback adapter).
 */
declare(strict_types=1);
require_once __DIR__ . '/includes/helpers.php';

tm_security_headers(false);
tm_session_start();

function tm_home_for(array $user): string
{
    if ($user['type'] === 'admin') {
        return tm_url('admin/index.php');
    }
    if ($user['type'] === 'teacher') {
        return tm_url('teacher/index.php');
    }
    return tm_url('student/index.php');
}

$error = '';
$notice = '';
$adapter = (string) tm_config('auth.adapter', 'standalone');
$tab = in_array($_GET['tab'] ?? '', ['admin', 'teacher', 'student', 'signup'], true) ? $_GET['tab'] : 'teacher';

if (tm_method() === 'POST') {
    $do = (string) ($_POST['do'] ?? '');
    try {
        tm_csrf_check($_POST);
        if ($do === 'logout') {
            tm_logout();
            tm_redirect(tm_url('index.php'));
        } elseif ($do === 'login') {
            $role = tm_v_enum($_POST, 'role', ['admin', 'teacher', 'student'], null, 'Role');
            $tab = $role;
            $user = tm_login($role, (string) ($_POST['email'] ?? ''), (string) ($_POST['password'] ?? ''));
            $next = (string) ($_POST['next'] ?? '');
            $roleDir = tm_base() . '/' . $user['type'] . '/';
            tm_redirect($next !== '' && strpos($next, $roleDir) === 0 ? tm_safe_redirect($next) : tm_home_for($user));
        } elseif ($do === 'signup') {
            $tab = 'signup';
            tm_teacher_signup($_POST);
            $notice = 'Thank you. Your teacher account was created and waits for the admin\'s approval. You can sign in now to see its status.';
            $tab = 'teacher';
        } elseif ($do === 'student_signup') {
            $tab = 'student';
            tm_student_signup($_POST);
            $notice = 'Student account created (development mode). Sign in below.';
        }
    } catch (TmError $e) {
        $error = $e->getMessage();
    } catch (Throwable $e) {
        error_log('[teacher_enterprise_module] login page: ' . $e->getMessage());
        $error = 'Something went wrong. Please try again.';
    }
}

try {
    $user = tm_user();
} catch (TmError $e) {
    $user = null;
} catch (Throwable $e) {
    if ($adapter !== 'standalone') {
        tm_setup_problem_page($e);   // signed in on the portal, but the database or tables are not ready
    }
    $user = null;
}
if ($user && tm_method() === 'GET') {
    tm_redirect(tm_home_for($user));
}

$csrf = tm_csrf_token();
$next = (string) ($_GET['next'] ?? ($_POST['next'] ?? ''));
$h = 'tm_h';
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sign in · Teacher Enterprise</title>
<link rel="stylesheet" href="<?= $h(tm_url('assets/css/dashboard.css')) ?>?v=<?= $h(TM_VERSION) ?>">
<link rel="stylesheet" href="<?= $h(tm_url('assets/css/teacher.css')) ?>?v=<?= $h(TM_VERSION) ?>">
<link rel="stylesheet" href="<?= $h(tm_url('assets/css/responsive.css')) ?>?v=<?= $h(TM_VERSION) ?>">
</head>
<body class="tm-login-page">
<main class="tm-login">
  <div class="tm-login-card">
    <div class="tm-brand tm-brand-dark"><span class="tm-logo" aria-hidden="true">TE</span><span>Teacher Enterprise</span></div>
    <h1>Sign in</h1>
    <?php if ($error !== ''): ?><div class="tm-flash tm-flash-error" role="alert"><?= $h($error) ?></div><?php endif; ?>
    <?php if ($notice !== ''): ?><div class="tm-flash tm-flash-ok" role="status"><?= $h($notice) ?></div><?php endif; ?>
    <?php if ($adapter !== 'standalone'): ?>
      <p>This module uses the portal's sign-in. Please sign in on the portal first, then open this page again.</p>
      <?php if (tm_portal_url('login') !== ''): ?><p><a class="tm-btn tm-btn-block" href="<?= $h(tm_portal_url('login')) ?>">Sign in on the portal</a></p><?php endif; ?>
    <?php else: ?>
      <nav class="tm-tabs" aria-label="Who are you?">
        <a href="?tab=teacher" class="<?= $tab === 'teacher' ? 'is-active' : '' ?>">Teacher</a>
        <a href="?tab=admin" class="<?= $tab === 'admin' ? 'is-active' : '' ?>">Admin</a>
        <?php if (!tm_is_production()): ?><a href="?tab=student" class="<?= $tab === 'student' ? 'is-active' : '' ?>">Student (test)</a><?php endif; ?>
        <?php if (tm_config('auth.allow_teacher_signup', true)): ?><a href="?tab=signup" class="<?= $tab === 'signup' ? 'is-active' : '' ?>">New teacher</a><?php endif; ?>
      </nav>
      <?php if ($tab === 'signup'): ?>
        <form method="post" class="tm-form" autocomplete="on">
          <input type="hidden" name="_csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="do" value="signup">
          <label>Full name <input name="name" required maxlength="120" autocomplete="name"></label>
          <label>Email <input type="email" name="email" required maxlength="191" autocomplete="email"></label>
          <label>Subject you teach <input name="subject" maxlength="120"></label>
          <label>Password (10+ characters, letters and numbers) <input type="password" name="password" required minlength="10" maxlength="200" autocomplete="new-password"></label>
          <button class="tm-btn tm-btn-block" type="submit">Create teacher account</button>
          <p class="tm-muted tm-small">The admin approves new teacher accounts before you can upload questions or create exams.</p>
        </form>
      <?php elseif ($tab === 'student' && !tm_is_production()): ?>
        <form method="post" class="tm-form">
          <input type="hidden" name="_csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="do" value="login"><input type="hidden" name="role" value="student">
          <label>Email <input type="email" name="email" required autocomplete="username"></label>
          <label>Password <input type="password" name="password" required autocomplete="current-password"></label>
          <button class="tm-btn tm-btn-block" type="submit">Sign in as student</button>
        </form>
        <details class="tm-details"><summary>Make a test student account</summary>
          <form method="post" class="tm-form">
            <input type="hidden" name="_csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="do" value="student_signup">
            <label>Name <input name="name" required maxlength="120"></label>
            <label>Email <input type="email" name="email" required></label>
            <label>Password <input type="password" name="password" required minlength="10"></label>
            <button class="tm-btn tm-btn-ghost tm-btn-block" type="submit">Create test student</button>
          </form>
          <p class="tm-muted tm-small">Only in development. On the live site students register on the portal.</p>
        </details>
      <?php else: ?>
        <form method="post" class="tm-form">
          <input type="hidden" name="_csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="do" value="login">
          <input type="hidden" name="role" value="<?= $tab === 'admin' ? 'admin' : 'teacher' ?>">
          <input type="hidden" name="next" value="<?= $h($next) ?>">
          <label>Email <input type="email" name="email" required autocomplete="username"></label>
          <label>Password <input type="password" name="password" required autocomplete="current-password"></label>
          <button class="tm-btn tm-btn-block" type="submit">Sign in as <?= $tab === 'admin' ? 'admin' : 'teacher' ?></button>
        </form>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</main>
</body>
</html>
