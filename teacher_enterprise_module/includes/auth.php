<?php
/*
 * Teacher Enterprise Module: who is signed in.
 *
 * tm_user() returns null or a "principal" array:
 *   ['type' => 'admin'|'teacher'|'student'|'service',
 *    'id' => teacher/student id (int) or admin email / service name,
 *    'name' => ..., 'email' => ..., 'status' => (teachers) 'pending'|'active',
 *    'registered' => (students) bool, 'actor' => 'teacher:12' (for logs and limits)]
 *
 * Three adapters (config auth.adapter), see docs/INTEGRATION.md:
 *   standalone  the module's own sign-in page
 *   session     reads the existing portal's PHP session
 *   callback    asks a PHP function of the portal
 * Bearer tokens (config api_tokens) are accepted on the API for
 * server-to-server calls.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(404);   // a library file, never a page of its own
    exit;
}

function tm_user(bool $refresh = false): ?array
{
    static $cache = false;
    if ($refresh) {
        $cache = false;
    }
    if ($cache !== false) {
        return $cache;
    }
    $token = tm_bearer_token();
    if ($token !== null) {
        return $cache = tm_auth_from_token($token);
    }
    $adapter = (string) tm_config('auth.adapter', 'standalone');
    if ($adapter === 'session') {
        $cache = tm_auth_from_portal_session();
    } elseif ($adapter === 'callback') {
        $cache = tm_auth_from_callback();
    } else {
        $cache = tm_auth_from_standalone();
    }
    return $cache;
}

/* Used by tests and by the sign-in page after a change. */
function tm_user_forget(): void
{
    tm_user(true);
}

function tm_principal(string $type, $id, string $name, string $email, array $extra = []): array
{
    $actorId = $type === 'admin' || $type === 'service' ? (string) $id : (string) (int) $id;
    return array_merge([
        'type' => $type,
        'id' => $type === 'admin' || $type === 'service' ? (string) $id : (int) $id,
        'name' => $name,
        'email' => $email,
        'actor_id' => $actorId,
        'actor' => $type . ':' . $actorId,
    ], $extra);
}

function tm_teacher_principal(array $row): array
{
    return tm_principal('teacher', (int) $row['id'], (string) $row['name'], (string) $row['email'], ['status' => (string) $row['status']]);
}

function tm_student_principal(array $row, bool $registered): array
{
    return tm_principal('student', (int) $row['id'], (string) $row['name'], (string) $row['email'],
        ['registered' => $registered && $row['status'] === 'active']);
}

/* ----------------------------------------------------------------------
 * Bearer tokens (server-to-server). Only the sha256 is kept in the config.
 * -------------------------------------------------------------------- */
function tm_bearer_token(): ?string
{
    $header = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? ''));
    if (preg_match('/^Bearer\s+([A-Za-z0-9._~\-]{24,200})$/', trim($header), $m)) {
        return $m[1];
    }
    return null;
}

function tm_auth_from_token(string $token): ?array
{
    $tokens = (array) tm_config('api_tokens', []);
    $hash = hash('sha256', $token);
    foreach ($tokens as $stored => $info) {
        if (is_string($stored) && hash_equals(strtolower($stored), $hash) && is_array($info)) {
            $role = ($info['role'] ?? '') === 'admin' ? 'admin' : 'service';
            $name = (string) ($info['name'] ?? 'token');
            return tm_principal($role, $role === 'admin' ? 'token:' . $name : $name, $name, '');
        }
    }
    tm_rate_limit('bad-token|' . tm_client_ip(), 20, 600);
    return null;
}

/* ----------------------------------------------------------------------
 * Standalone adapter
 * -------------------------------------------------------------------- */
function tm_auth_from_standalone(): ?array
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return null;
    }
    $auth = $_SESSION['tm']['auth'] ?? null;
    if (!is_array($auth) || empty($auth['type'])) {
        return null;
    }
    if (!hash_equals((string) ($auth['ua'] ?? ''), hash('sha256', tm_user_agent()))) {
        unset($_SESSION['tm']['auth']);
        return null;
    }
    if ($auth['type'] === 'admin') {
        foreach ((array) tm_config('auth.admins', []) as $admin) {
            if (strtolower((string) ($admin['email'] ?? '')) === (string) $auth['id']) {
                return tm_principal('admin', (string) $auth['id'], (string) ($admin['name'] ?? 'Admin'), (string) $auth['id']);
            }
        }
        return null;
    }
    if ($auth['type'] === 'teacher') {
        $row = tm_one('SELECT * FROM tm_teacher_profiles WHERE id = ?', [(int) $auth['id']]);
        if (!$row || $row['status'] === 'suspended') {
            unset($_SESSION['tm']['auth']);
            return null;
        }
        return tm_teacher_principal($row);
    }
    if ($auth['type'] === 'student') {
        $row = tm_one('SELECT * FROM tm_students WHERE id = ?', [(int) $auth['id']]);
        if (!$row || $row['status'] !== 'active') {
            unset($_SESSION['tm']['auth']);
            return null;
        }
        return tm_student_principal($row, true);
    }
    return null;
}

/* Signs in with email and password (standalone adapter only). Returns the
 * principal or throws. Five wrong tries per email and per address in
 * fifteen minutes lock the form for a while. */
function tm_login(string $role, string $email, string $password): array
{
    if (tm_config('auth.adapter', 'standalone') !== 'standalone') {
        throw new TmForbidden('Sign in through the portal.');
    }
    $email = strtolower(trim($email));
    $keyEmail = 'login|' . $role . '|' . $email;
    $keyIp = 'login-ip|' . tm_client_ip();
    if (tm_rate_exceeded($keyEmail, 5, 900) || tm_rate_exceeded($keyIp, 30, 900)) {
        throw new TmRateLimited('Too many wrong tries. Please wait 15 minutes.');
    }
    $fail = function () use ($keyEmail, $keyIp, $role, $email) {
        tm_rate_hit($keyEmail, 900);
        tm_rate_hit($keyIp, 900);
        tm_audit('login_failed', $role, $email, ['ip' => tm_client_ip()], null);
        throw new TmUnauthorized('The email or password is wrong.');
    };
    $principal = null;
    if ($role === 'admin') {
        foreach ((array) tm_config('auth.admins', []) as $admin) {
            $hash = (string) ($admin['password_hash'] ?? '');
            if (strtolower((string) ($admin['email'] ?? '')) === $email && $hash !== '' && password_verify($password, $hash)) {
                $principal = tm_principal('admin', $email, (string) ($admin['name'] ?? 'Admin'), $email);
            }
        }
        if (!$principal) {
            password_verify($password, password_hash('tm-timing', PASSWORD_DEFAULT)); // a wrong email takes as long as a wrong password
            $fail();
        }
    } elseif ($role === 'teacher') {
        $row = tm_one('SELECT * FROM tm_teacher_profiles WHERE email = ?', [$email]);
        if (!$row || !$row['password_hash'] || !password_verify($password, (string) $row['password_hash'])) {
            $fail();
        }
        if ($row['status'] === 'suspended') {
            throw new TmForbidden('This teacher account is suspended. Please contact the admin.');
        }
        if (password_needs_rehash((string) $row['password_hash'], PASSWORD_DEFAULT)) {
            tm_update('tm_teacher_profiles', ['password_hash' => password_hash($password, PASSWORD_DEFAULT)], ['id' => (int) $row['id']]);
        }
        tm_update('tm_teacher_profiles', ['last_login_at' => tm_now()], ['id' => (int) $row['id']]);
        $principal = tm_teacher_principal($row);
    } elseif ($role === 'student') {
        $row = tm_one('SELECT * FROM tm_students WHERE email = ?', [$email]);
        if (!$row || !$row['password_hash'] || !password_verify($password, (string) $row['password_hash']) || $row['status'] !== 'active') {
            $fail();
        }
        $principal = tm_student_principal($row, true);
    } else {
        throw new TmValidationError('Choose admin, teacher or student.');
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
    $_SESSION['tm']['auth'] = ['type' => $principal['type'], 'id' => $principal['id'], 'ua' => hash('sha256', tm_user_agent()), 'at' => time()];
    $_SESSION['tm']['csrf'] = tm_random_id(32);
    tm_user_forget();
    tm_audit('login', $principal['type'], $principal['actor_id'], [], $principal);
    return $principal;
}

function tm_logout(): void
{
    $user = tm_user();
    if ($user) {
        tm_audit('logout', $user['type'], $user['actor_id'], [], $user);
    }
    unset($_SESSION['tm']['auth']);
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
    $_SESSION['tm']['csrf'] = tm_random_id(32);
    tm_user_forget();
}

/* A teacher signs up (standalone). The account waits for the admin. */
function tm_teacher_signup(array $in): array
{
    if (tm_config('auth.adapter', 'standalone') !== 'standalone' || !tm_config('auth.allow_teacher_signup', true)) {
        throw new TmForbidden('Teacher sign-up is closed.');
    }
    tm_rate_limit('signup|' . tm_client_ip(), 5, 3600);
    $name = tm_v_text($in, 'name', 2, 120);
    $email = tm_v_email($in, 'email');
    $password = tm_v_password($in, 'password');
    $subject = tm_v_text($in, 'subject', 2, 120, false);
    return tm_tx(function () use ($name, $email, $password, $subject) {
        if (tm_val('SELECT id FROM tm_teacher_profiles WHERE email = ?', [$email])) {
            throw new TmConflict('An account with this email already exists.', 'email');
        }
        $id = tm_insert('tm_teacher_profiles', ['name' => $name, 'email' => $email, 'subject' => $subject,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'status' => 'pending']);
        tm_notify('admin', 0, 'New teacher waiting for approval', $name . ' (' . $email . ') signed up.', 'admin/teachers.php?status=pending');
        tm_audit('teacher_signup', 'teacher', $id, ['email' => $email], tm_principal('teacher', $id, $name, $email));
        return ['id' => $id];
    });
}

/* Students sign up here only in development/testing; in production the
 * portal registers students and the adapter tells the module. */
function tm_student_signup(array $in): array
{
    if (tm_is_production() || tm_config('auth.adapter', 'standalone') !== 'standalone') {
        throw new TmForbidden('Students register on the portal.');
    }
    tm_rate_limit('student-signup|' . tm_client_ip(), 20, 3600);
    $name = tm_v_text($in, 'name', 2, 120);
    $email = tm_v_email($in, 'email');
    $password = tm_v_password($in, 'password');
    if (tm_val('SELECT id FROM tm_students WHERE email = ?', [$email])) {
        throw new TmConflict('An account with this email already exists.', 'email');
    }
    $id = tm_insert('tm_students', ['name' => $name, 'email' => $email, 'password_hash' => password_hash($password, PASSWORD_DEFAULT), 'status' => 'active']);
    return ['id' => $id];
}

/* ----------------------------------------------------------------------
 * Session adapter: the portal's own session decides who is signed in.
 * -------------------------------------------------------------------- */
function tm_auth_from_portal_session(): ?array
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return null;
    }
    // The keys the portal keeps in $_SESSION; config auth.session overrides them.
    $cfg = array_merge(['admin_flag_key' => 'admin', 'admin_id_key' => 'admin_email', 'teacher_id_key' => 'teacher_id',
        'teacher_email_key' => 'teacher_email', 'teacher_name_key' => 'teacher_name', 'student_id_key' => 'student_id',
        'student_email_key' => 'student_email', 'student_name_key' => 'student_name', 'student_registered_key' => 'student_verified'],
        array_filter((array) tm_config('auth.session', []), 'is_string'));
    $get = function (string $cfgKey) use ($cfg) {
        $path = (string) ($cfg[$cfgKey] ?? '');
        return $path === '' ? null : tm_array_get($_SESSION, $path);
    };
    if ($get('admin_flag_key')) {
        $id = (string) ($get('admin_id_key') ?: 'portal-admin');
        return tm_principal('admin', strtolower($id), 'Admin', strtolower($id));
    }
    $teacherId = $get('teacher_id_key');
    if ($teacherId !== null && $teacherId !== '') {
        return tm_map_teacher((string) $teacherId, (string) $get('teacher_email_key'), (string) ($get('teacher_name_key') ?: 'Teacher'));
    }
    $studentId = $get('student_id_key');
    if ($studentId !== null && $studentId !== '') {
        return tm_map_student((string) $studentId, (string) $get('student_email_key'), (string) ($get('student_name_key') ?: 'Student'),
            (bool) $get('student_registered_key'));
    }
    return null;
}

/* ----------------------------------------------------------------------
 * Callback adapter: function returning null or
 *   ['role' => 'admin'|'teacher'|'student', 'external_id' => '..', 'email' => '..',
 *    'name' => '..', 'registered' => true]
 * -------------------------------------------------------------------- */
function tm_auth_from_callback(): ?array
{
    tm_load_auth_callback_file();
    $fn = (string) tm_config('auth.callback', '');
    if ($fn === '' || !function_exists($fn)) {
        throw new RuntimeException('The auth callback function is not defined (config auth.callback).');
    }
    $who = $fn();
    if (!is_array($who) || empty($who['role'])) {
        return null;
    }
    $ext = (string) ($who['external_id'] ?? '');
    $email = strtolower((string) ($who['email'] ?? ''));
    $name = (string) ($who['name'] ?? '');
    if ($who['role'] === 'admin') {
        $id = $email !== '' ? $email : 'portal-admin:' . $ext;
        return tm_principal('admin', $id, $name !== '' ? $name : 'Admin', $email);
    }
    if ($who['role'] === 'teacher' && $ext !== '') {
        return tm_map_teacher($ext, $email, $name !== '' ? $name : 'Teacher');
    }
    if ($who['role'] === 'student' && $ext !== '') {
        return tm_map_student($ext, $email, $name !== '' ? $name : 'Student', !empty($who['registered']));
    }
    return null;
}

/* The portal's teacher -> a tm_teacher_profiles row (made on first visit,
 * 'pending' until the admin approves). */
function tm_map_teacher(string $externalId, string $email, string $name): ?array
{
    $row = tm_one('SELECT * FROM tm_teacher_profiles WHERE external_user_id = ?', [$externalId]);
    if (!$row && $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $row = tm_one('SELECT * FROM tm_teacher_profiles WHERE email = ? AND external_user_id IS NULL', [strtolower($email)]);
        if ($row) {
            tm_update('tm_teacher_profiles', ['external_user_id' => $externalId], ['id' => (int) $row['id']]);
        }
    }
    if (!$row) {
        if (!tm_config('auth.auto_provision_teachers', true) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        try {
            $id = tm_insert('tm_teacher_profiles', ['external_user_id' => $externalId, 'name' => mb_substr($name, 0, 120),
                'email' => strtolower($email), 'status' => 'pending']);
            tm_notify('admin', 0, 'New teacher waiting for approval', $name . ' (' . $email . ') opened the teacher space.', 'admin/teachers.php?status=pending');
        } catch (PDOException $e) {
            if (!tm_is_duplicate($e)) {
                throw $e;
            }
        }
        $row = tm_one('SELECT * FROM tm_teacher_profiles WHERE external_user_id = ?', [$externalId]);
    }
    if (!$row || $row['status'] === 'suspended') {
        return null;
    }
    return tm_teacher_principal($row);
}

function tm_map_student(string $externalId, string $email, string $name, bool $registered): ?array
{
    $row = tm_one('SELECT * FROM tm_students WHERE external_user_id = ?', [$externalId]);
    if (!$row) {
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        try {
            tm_insert('tm_students', ['external_user_id' => $externalId, 'name' => mb_substr($name, 0, 120), 'email' => strtolower($email), 'status' => 'active']);
        } catch (PDOException $e) {
            if (!tm_is_duplicate($e)) {
                throw $e;
            }
        }
        $row = tm_one('SELECT * FROM tm_students WHERE external_user_id = ?', [$externalId]);
    }
    return $row ? tm_student_principal($row, $registered) : null;
}
