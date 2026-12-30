<?php
/*
 * Teacher API: a teacher's own profile, dashboard numbers and
 * notifications; the admin's teacher list, approval and suspension.
 * A teacher only ever gets their own data here.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';

function tm_teacher_dashboard(int $teacherId): array
{
    $t = $teacherId;
    return [
        'banks' => (int) tm_val('SELECT COUNT(*) FROM tm_question_banks WHERE teacher_id = ?', [$t]),
        'questions' => (int) tm_val('SELECT COUNT(*) FROM tm_questions WHERE teacher_id = ? AND deleted_at IS NULL', [$t]),
        'questions_pending' => (int) tm_val('SELECT COUNT(*) FROM tm_questions WHERE teacher_id = ? AND deleted_at IS NULL AND status = ?', [$t, 'pending']),
        'questions_approved' => (int) tm_val('SELECT COUNT(*) FROM tm_questions WHERE teacher_id = ? AND deleted_at IS NULL AND status = ?', [$t, 'approved']),
        'exams' => (int) tm_val('SELECT COUNT(*) FROM tm_teacher_exams WHERE teacher_id = ? AND deleted_at IS NULL', [$t]),
        'exams_live' => (int) tm_val("SELECT COUNT(*) FROM tm_teacher_exams WHERE teacher_id = ? AND deleted_at IS NULL AND status = 'approved' AND visibility = 'published'", [$t]),
        'paid_students' => (int) tm_val("SELECT COUNT(DISTINCT student_id) FROM tm_exam_payments WHERE teacher_id = ? AND status = 'success'", [$t]),
        'requests_waiting' => (int) tm_val("SELECT COUNT(*) FROM tm_access_requests WHERE owner_teacher_id = ? AND status = 'pending'", [$t]),
        'withdrawals_open' => (int) tm_val("SELECT COUNT(*) FROM tm_withdrawal_requests WHERE teacher_id = ? AND status IN ('pending', 'approved', 'processing')", [$t]),
        'locked' => tm_lock_active('teacher', $t) !== null,
    ];
}

function tm_list_teachers(array $admin, array $filters = []): array
{
    if (!tm_is_admin($admin)) {
        throw new TmForbidden('Only the admin sees all teachers.');
    }
    $list = tm_list_params(['created' => 't.id', 'name' => 't.name', 'status' => 't.status', 'earned' => 'earned', 'questions' => 'qcount'], 'created');
    $where = ['1 = 1'];
    $params = [];
    if (!empty($filters['status']) && in_array($filters['status'], ['pending', 'active', 'suspended'], true)) {
        $where[] = 't.status = ?';
        $params[] = $filters['status'];
    }
    if ($list['q'] !== '') {
        $where[] = '(t.name LIKE ? OR t.email LIKE ? OR t.subject LIKE ?)';
        array_push($params, tm_like($list['q']), tm_like($list['q']), tm_like($list['q']));
    }
    $result = tm_paged('SELECT t.id, t.name, t.email, t.phone, t.subject, t.status, t.created_at, t.last_login_at, t.approved_at,
        (SELECT COUNT(*) FROM tm_questions q WHERE q.teacher_id = t.id AND q.deleted_at IS NULL) qcount,
        (SELECT COUNT(*) FROM tm_teacher_exams e WHERE e.teacher_id = t.id AND e.deleted_at IS NULL) ecount,
        COALESCE((SELECT w.total_earned_paise FROM tm_wallets w WHERE w.teacher_id = t.id), 0) earned,
        COALESCE((SELECT w.balance_paise FROM tm_wallets w WHERE w.teacher_id = t.id), 0) balance',
        'FROM tm_teacher_profiles t WHERE ' . implode(' AND ', $where), $params, $list);
    foreach ($result['rows'] as &$r) {
        $r['locked'] = tm_lock_active('teacher', (int) $r['id']) !== null;
    }
    unset($r);
    $result['list'] = $list;
    return $result;
}

function tm_teacher_set_status(array $admin, int $teacherId, string $status, string $note): void
{
    tm_tx(function () use ($admin, $teacherId, $status, $note) {
        $t = tm_one('SELECT * FROM tm_teacher_profiles WHERE id = ? FOR UPDATE', [$teacherId]);
        if (!$t) {
            throw new TmNotFound('Teacher not found.');
        }
        if ($t['status'] === $status) {
            throw new TmConflict('The teacher is already ' . $status . '.');
        }
        $row = ['status' => $status];
        if ($status === 'active' && !$t['approved_at']) {
            $row += ['approved_by' => $admin['actor'], 'approved_at' => tm_now()];
        }
        tm_update('tm_teacher_profiles', $row, ['id' => $teacherId]);
        tm_wallet_get($teacherId);
        tm_audit('teacher_' . $status, 'teacher', $teacherId, ['from' => $t['status'], 'note' => $note], $admin);
        tm_notify('teacher', $teacherId, $status === 'active' ? 'Your teacher account is active' : 'Your teacher account was suspended', $note, 'teacher/index.php');
    });
}

function tm_teacher_routes(): array
{
    return [
        'me' => ['roles' => ['teacher'], 'method' => 'GET', 'pending' => true, 'handler' => function ($in, $user) {
            $t = tm_one('SELECT id, name, email, phone, subject, status, created_at, approved_at FROM tm_teacher_profiles WHERE id = ?', [tm_teacher_id($user)]);
            return $t;
        }],
        'dashboard' => ['roles' => ['teacher'], 'method' => 'GET', 'handler' => function ($in, $user) {
            return tm_teacher_dashboard(tm_teacher_id($user)) + ['earnings' => tm_earnings_summary(tm_teacher_id($user))];
        }],
        'update_profile' => ['roles' => ['teacher'], 'pending' => true, 'rate' => [30, 3600], 'handler' => function ($in, $user) {
            $phone = trim((string) ($in['phone'] ?? ''));
            if ($phone !== '' && !preg_match('/^\+?[0-9 \-]{7,20}$/', $phone)) {
                throw new TmValidationError('The phone number does not look right.', 'phone');
            }
            $row = ['name' => tm_v_text($in, 'name', 2, 120), 'subject' => tm_v_text($in, 'subject', 1, 120, false), 'phone' => $phone !== '' ? $phone : null];
            tm_tx(function () use ($row, $user) {
                tm_update('tm_teacher_profiles', $row, ['id' => tm_teacher_id($user)]);
                tm_audit('profile_updated', 'teacher', tm_teacher_id($user), [], $user);
            });
            return ['message' => 'Profile saved.'];
        }],
        'change_password' => ['roles' => ['teacher'], 'pending' => true, 'rate' => [10, 3600], 'handler' => function ($in, $user) {
            if (tm_config('auth.adapter', 'standalone') !== 'standalone') {
                throw new TmForbidden('Change your password on the portal.');
            }
            $row = tm_one('SELECT password_hash FROM tm_teacher_profiles WHERE id = ?', [tm_teacher_id($user)]);
            if (!$row['password_hash'] || !password_verify((string) ($in['current_password'] ?? ''), (string) $row['password_hash'])) {
                throw new TmValidationError('The current password is wrong.', 'current_password');
            }
            $new = tm_v_password($in, 'new_password');
            tm_tx(function () use ($new, $user) {
                tm_update('tm_teacher_profiles', ['password_hash' => password_hash($new, PASSWORD_DEFAULT)], ['id' => tm_teacher_id($user)]);
                tm_audit('password_changed', 'teacher', tm_teacher_id($user), [], $user);
            });
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }
            return ['message' => 'Password changed.'];
        }],
        'notifications' => ['roles' => ['teacher', 'admin'], 'method' => 'GET', 'pending' => true, 'handler' => function ($in, $user) {
            return tm_notifications_for($user, 30);
        }],
        'notifications_read' => ['roles' => ['teacher', 'admin'], 'pending' => true, 'handler' => function ($in, $user) {
            if (tm_is_admin($user)) {
                tm_exec('UPDATE tm_notifications SET read_at = ? WHERE recipient_type = ? AND read_at IS NULL', [tm_now(), 'admin']);
            } else {
                tm_exec('UPDATE tm_notifications SET read_at = ? WHERE recipient_type = ? AND recipient_id = ? AND read_at IS NULL', [tm_now(), 'teacher', tm_teacher_id($user)]);
            }
            return ['message' => 'Notifications marked as read.'];
        }],
        /* ---- admin ---- */
        'list' => ['roles' => ['admin'], 'method' => 'GET', 'handler' => function ($in, $user) {
            return tm_list_teachers($user, $in);
        }],
        'get' => ['roles' => ['admin'], 'method' => 'GET', 'handler' => function ($in, $user) {
            $id = tm_v_id($in, 'id', 'Teacher');
            $t = tm_one('SELECT id, external_user_id, name, email, phone, subject, status, approved_by, approved_at, last_login_at, created_at FROM tm_teacher_profiles WHERE id = ?', [$id]);
            if (!$t) {
                throw new TmNotFound('Teacher not found.');
            }
            return $t + ['dashboard' => tm_teacher_dashboard($id), 'earnings' => tm_earnings_summary($id)];
        }],
        'set_status' => ['roles' => ['admin'], 'handler' => function ($in, $user) {
            $status = tm_v_enum($in, 'status', ['active', 'suspended'], null, 'Status');
            tm_teacher_set_status($user, tm_v_id($in, 'id', 'Teacher'), $status, (string) tm_v_text($in, 'note', 1, 300, false));
            return ['message' => $status === 'active' ? 'Teacher approved / active.' : 'Teacher suspended. They cannot sign in or use anything now.'];
        }],
        'create' => ['roles' => ['admin'], 'rate' => [60, 3600], 'handler' => function ($in, $user) {
            $name = tm_v_text($in, 'name', 2, 120);
            $email = tm_v_email($in, 'email');
            $password = isset($in['password']) && $in['password'] !== '' ? tm_v_password($in, 'password') : null;
            $id = tm_tx(function () use ($name, $email, $password, $in, $user) {
                if (tm_val('SELECT id FROM tm_teacher_profiles WHERE email = ?', [$email])) {
                    throw new TmConflict('A teacher with this email already exists.', 'email');
                }
                $id = tm_insert('tm_teacher_profiles', ['name' => $name, 'email' => $email, 'subject' => tm_v_text($in, 'subject', 1, 120, false),
                    'password_hash' => $password ? password_hash($password, PASSWORD_DEFAULT) : null, 'status' => 'active', 'approved_by' => $user['actor'], 'approved_at' => tm_now()]);
                tm_wallet_get($id);
                tm_audit('teacher_created', 'teacher', $id, ['email' => $email], $user);
                return $id;
            });
            return ['id' => $id, 'message' => 'Teacher added.'];
        }],
    ];
}

tm_api_main(__FILE__, 'tm_teacher_routes');
