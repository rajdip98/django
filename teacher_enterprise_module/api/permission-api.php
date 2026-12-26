<?php
/*
 * Access API: requests for another teacher's question bank, permissions
 * (view / use in exam / edit / download, temporary or permanent), revoking,
 * and the admin's locks (which always win).
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';

function tm_perm_flags(array $in, string $prefix): array
{
    $flags = [
        'view' => tm_v_bool($in, $prefix . 'view'),
        'use' => tm_v_bool($in, $prefix . 'use'),
        'edit' => tm_v_bool($in, $prefix . 'edit'),
        'download' => tm_v_bool($in, $prefix . 'download'),
    ];
    if (!in_array(true, $flags, true)) {
        throw new TmValidationError('Choose at least one kind of access.', $prefix . 'view');
    }
    $flags['view'] = true;   // every kind of access includes looking at the questions
    return $flags;
}

function tm_perm_text(array $row, string $prefix = 'can_'): string
{
    $names = [];
    foreach (['view' => 'view', 'use_in_exam' => 'use in exams', 'edit' => 'edit', 'download' => 'download'] as $k => $label) {
        $key = $prefix === 'want_' ? 'want_' . ($k === 'use_in_exam' ? 'use' : $k) : $prefix . $k;
        if (!empty($row[$key])) {
            $names[] = $label;
        }
    }
    return implode(', ', $names);
}

/* Saves (or renews) the permission of one teacher on one bank. */
function tm_permission_save(int $bankId, int $granteeId, array $flags, ?int $days, string $byType, array $by, ?int $requestId): int
{
    $expires = $days ? tm_now($days * 86400) : null;
    $row = ['can_view' => 1, 'can_use_in_exam' => $flags['use'] ? 1 : 0, 'can_edit' => $flags['edit'] ? 1 : 0, 'can_download' => $flags['download'] ? 1 : 0,
            'granted_by_type' => $byType, 'granted_by' => $by['actor'], 'request_id' => $requestId, 'starts_at' => tm_now(), 'expires_at' => $expires,
            'revoked_at' => null, 'revoked_by' => null, 'revoke_reason' => null];
    $existing = tm_one('SELECT id FROM tm_question_permissions WHERE bank_id = ? AND grantee_teacher_id = ? FOR UPDATE', [$bankId, $granteeId]);
    if ($existing) {
        tm_update('tm_question_permissions', $row, ['id' => (int) $existing['id']]);
        return (int) $existing['id'];
    }
    return tm_insert('tm_question_permissions', $row + ['bank_id' => $bankId, 'grantee_teacher_id' => $granteeId]);
}

/* ----------------------------------------------------------------------
 * Lists
 * -------------------------------------------------------------------- */
function tm_list_requests(array $user, string $box = 'incoming'): array
{
    $list = tm_list_params(['created' => 'r.id', 'status' => 'r.status', 'bank' => 'b.title'], 'created');
    $where = [];
    $params = [];
    if (tm_is_admin($user)) {
        $where[] = '1 = 1';
    } elseif ($box === 'outgoing') {
        $where[] = 'r.requester_teacher_id = ?';
        $params[] = tm_teacher_id($user);
    } else {
        $where[] = 'r.owner_teacher_id = ?';
        $params[] = tm_teacher_id($user);
    }
    $status = (string) ($_GET['status'] ?? '');
    if (in_array($status, ['pending', 'approved', 'rejected', 'cancelled'], true)) {
        $where[] = 'r.status = ?';
        $params[] = $status;
    }
    if ($list['q'] !== '') {
        $where[] = '(b.title LIKE ? OR rq.name LIKE ? OR ow.name LIKE ?)';
        array_push($params, tm_like($list['q']), tm_like($list['q']), tm_like($list['q']));
    }
    $result = tm_paged('SELECT r.*, b.title bank_title, rq.name requester_name, ow.name owner_name',
        'FROM tm_access_requests r JOIN tm_question_banks b ON b.id = r.bank_id JOIN tm_teacher_profiles rq ON rq.id = r.requester_teacher_id
         JOIN tm_teacher_profiles ow ON ow.id = r.owner_teacher_id WHERE ' . implode(' AND ', $where), $params, $list);
    $result['list'] = $list;
    return $result;
}

function tm_list_permissions(array $user, string $box = 'given'): array
{
    $list = tm_list_params(['created' => 'p.id', 'expires' => 'p.expires_at', 'bank' => 'b.title'], 'created');
    $where = [];
    $params = [];
    if (tm_is_admin($user)) {
        $where[] = '1 = 1';
    } elseif ($box === 'received') {
        $where[] = 'p.grantee_teacher_id = ?';
        $params[] = tm_teacher_id($user);
    } else {
        $where[] = 'b.teacher_id = ?';
        $params[] = tm_teacher_id($user);
    }
    $state = (string) ($_GET['state'] ?? 'active');
    if ($state === 'active') {
        $where[] = 'p.revoked_at IS NULL AND (p.expires_at IS NULL OR p.expires_at > ?)';
        $params[] = tm_now();
    } elseif ($state === 'ended') {
        $where[] = '(p.revoked_at IS NOT NULL OR (p.expires_at IS NOT NULL AND p.expires_at <= ?))';
        $params[] = tm_now();
    }
    if ($list['q'] !== '') {
        $where[] = '(b.title LIKE ? OR g.name LIKE ? OR o.name LIKE ?)';
        array_push($params, tm_like($list['q']), tm_like($list['q']), tm_like($list['q']));
    }
    $result = tm_paged('SELECT p.*, b.title bank_title, b.teacher_id owner_id, o.name owner_name, g.name grantee_name',
        'FROM tm_question_permissions p JOIN tm_question_banks b ON b.id = p.bank_id JOIN tm_teacher_profiles o ON o.id = b.teacher_id
         JOIN tm_teacher_profiles g ON g.id = p.grantee_teacher_id WHERE ' . implode(' AND ', $where), $params, $list);
    foreach ($result['rows'] as &$row) {
        $row['state'] = $row['revoked_at'] ? 'revoked' : ($row['expires_at'] && $row['expires_at'] <= tm_now() ? 'expired' : 'active');
        $row['locked'] = tm_bank_lock(['id' => $row['bank_id'], 'teacher_id' => $row['owner_id']]) !== null;
    }
    unset($row);
    $result['list'] = $list;
    return $result;
}

function tm_list_locks(array $user): array
{
    if (!tm_is_admin($user)) {
        throw new TmForbidden('Only the admin manages locks.');
    }
    $list = tm_list_params(['locked' => 'l.id', 'type' => 'l.target_type'], 'locked');
    $where = ['1 = 1'];
    $params = [];
    if (($_GET['state'] ?? 'active') === 'active') {
        $where[] = 'l.active_guard = 1';
    }
    $result = tm_paged("SELECT l.*, CASE l.target_type WHEN 'bank' THEN (SELECT title FROM tm_question_banks WHERE id = l.target_id)
        WHEN 'exam' THEN (SELECT title FROM tm_teacher_exams WHERE id = l.target_id) ELSE (SELECT name FROM tm_teacher_profiles WHERE id = l.target_id) END target_name",
        'FROM tm_question_locks l WHERE ' . implode(' AND ', $where), $params, $list);
    $result['list'] = $list;
    return $result;
}

function tm_lock_set(array $admin, string $type, int $id, string $reason): int
{
    $exists = $type === 'bank' ? tm_bank_get($id) : ($type === 'exam' ? tm_exam_get($id) : tm_one('SELECT id FROM tm_teacher_profiles WHERE id = ?', [$id]));
    if (!$exists) {
        throw new TmNotFound(ucfirst($type) . ' not found.');
    }
    return tm_tx(function () use ($admin, $type, $id, $reason, $exists) {
        try {
            $lockId = tm_insert('tm_question_locks', ['target_type' => $type, 'target_id' => $id, 'reason' => $reason !== '' ? $reason : null, 'locked_by' => $admin['actor']]);
        } catch (PDOException $e) {
            if (tm_is_duplicate($e)) {
                throw new TmConflict('It is already locked.');
            }
            throw $e;
        }
        tm_lock_cache_clear();
        tm_audit('lock', $type, $id, ['reason' => $reason], $admin);
        $teacherId = $type === 'teacher' ? $id : (int) $exists['teacher_id'];
        tm_notify('teacher', $teacherId, 'The admin locked ' . ($type === 'teacher' ? 'your vault' : 'a ' . $type), $reason, 'teacher/index.php');
        return $lockId;
    });
}

function tm_lock_release(array $admin, int $lockId): void
{
    tm_tx(function () use ($admin, $lockId) {
        $lock = tm_one('SELECT * FROM tm_question_locks WHERE id = ? AND active_guard = 1 FOR UPDATE', [$lockId]);
        if (!$lock) {
            throw new TmNotFound('Active lock not found.');
        }
        tm_update('tm_question_locks', ['active_guard' => null, 'unlocked_by' => $admin['actor'], 'unlocked_at' => tm_now()], ['id' => $lockId]);
        tm_lock_cache_clear();
        tm_audit('unlock', $lock['target_type'], (int) $lock['target_id'], ['lock' => $lockId], $admin);
    });
}

/* ----------------------------------------------------------------------
 * Routes
 * -------------------------------------------------------------------- */
function tm_permission_routes(): array
{
    return [
        'requests' => ['roles' => ['teacher', 'admin'], 'method' => 'GET', 'handler' => function ($in, $user) {
            return tm_list_requests($user, (string) ($in['box'] ?? 'incoming'));
        }],
        'request_create' => ['roles' => ['teacher'], 'rate' => [30, 3600], 'handler' => function ($in, $user) {
            $t = tm_teacher_id($user);
            $bank = tm_bank_get(tm_v_id($in, 'bank_id'));
            if (!$bank || (int) $bank['teacher_id'] === $t || $bank['status'] !== 'active' || tm_bank_lock($bank)
                || tm_val('SELECT status FROM tm_teacher_profiles WHERE id = ?', [(int) $bank['teacher_id']]) !== 'active') {
                throw new TmNotFound('Question bank not found.');
            }
            $flags = tm_perm_flags($in, 'want_');
            $days = tm_v_int($in, 'duration_days', 0, 3650, 0, 'Days');
            $message = tm_v_text($in, 'message', 1, 500, false, true);
            $id = tm_tx(function () use ($user, $t, $bank, $flags, $days, $message) {
                try {
                    $id = tm_insert('tm_access_requests', ['bank_id' => (int) $bank['id'], 'requester_teacher_id' => $t, 'owner_teacher_id' => (int) $bank['teacher_id'],
                        'want_view' => 1, 'want_use' => $flags['use'] ? 1 : 0, 'want_edit' => $flags['edit'] ? 1 : 0, 'want_download' => $flags['download'] ? 1 : 0,
                        'duration_days' => $days ?: null, 'message' => $message]);
                } catch (PDOException $e) {
                    if (tm_is_duplicate($e)) {
                        throw new TmConflict('You already asked for this bank. Wait for the answer.');
                    }
                    throw $e;
                }
                tm_audit('access_requested', 'bank', (int) $bank['id'], ['request' => $id], $user);
                $what = tm_perm_text(['want_view' => 1, 'want_use' => $flags['use'], 'want_edit' => $flags['edit'], 'want_download' => $flags['download']], 'want_');
                tm_notify('teacher', (int) $bank['teacher_id'], 'Access request', $user['name'] . ' asks to ' . $what . ' your bank "' . $bank['title'] . '".', 'teacher/access-requests.php');
                tm_notify('admin', 0, 'Access request', $user['name'] . ' asks for "' . $bank['title'] . '" (' . $what . ').', 'admin/access-permissions.php');
                return $id;
            });
            return ['id' => $id, 'message' => 'Request sent. The owner or the admin will answer.'];
        }],
        'request_cancel' => ['roles' => ['teacher'], 'handler' => function ($in, $user) {
            $id = tm_v_id($in, 'id');
            tm_tx(function () use ($id, $user) {
                $r = tm_one('SELECT * FROM tm_access_requests WHERE id = ? AND requester_teacher_id = ? FOR UPDATE', [$id, tm_teacher_id($user)]);
                if (!$r) {
                    throw new TmNotFound('Request not found.');
                }
                if ($r['status'] !== 'pending') {
                    throw new TmConflict('Only a waiting request can be cancelled.');
                }
                tm_update('tm_access_requests', ['status' => 'cancelled', 'pending_guard' => null, 'decided_at' => tm_now()], ['id' => $id]);
                tm_audit('access_request_cancelled', 'request', $id, [], $user);
            });
            return ['message' => 'Request cancelled.'];
        }],
        'request_decide' => ['roles' => ['teacher', 'admin'], 'handler' => function ($in, $user) {
            $id = tm_v_id($in, 'id');
            $decision = tm_v_enum($in, 'decision', ['approved', 'rejected'], null, 'Decision');
            $note = (string) tm_v_text($in, 'note', 1, 500, false);
            $result = tm_tx(function () use ($id, $decision, $note, $user, $in) {
                $r = tm_one('SELECT * FROM tm_access_requests WHERE id = ? FOR UPDATE', [$id]);
                $isOwner = $r && $user['type'] === 'teacher' && (int) $r['owner_teacher_id'] === (int) $user['id'];
                if (!$r || (!$isOwner && !tm_is_admin($user))) {
                    throw new TmNotFound('Request not found.');
                }
                if ($r['status'] !== 'pending') {
                    throw new TmConflict('This request was already answered.');
                }
                $bank = tm_bank_get((int) $r['bank_id']);
                if ($decision === 'approved' && $isOwner) {
                    tm_bank_require($user, (int) $bank['id'], 'manage');   // a locked bank cannot be shared by its owner
                }
                tm_update('tm_access_requests', ['status' => $decision, 'pending_guard' => null, 'decided_by_type' => $isOwner ? 'owner' : 'admin',
                    'decided_by' => $user['actor'], 'decided_at' => tm_now(), 'decision_note' => $note !== '' ? $note : null], ['id' => $id]);
                $permId = null;
                if ($decision === 'approved') {
                    // The person deciding may give less than was asked for, never more.
                    $flags = ['view' => true, 'use' => (bool) $r['want_use'], 'edit' => (bool) $r['want_edit'], 'download' => (bool) $r['want_download']];
                    if (!empty($in['limit'])) {
                        foreach (['use', 'edit', 'download'] as $k) {
                            $flags[$k] = $flags[$k] && tm_v_bool($in, 'give_' . $k);
                        }
                    }
                    $days = $r['duration_days'] !== null ? (int) $r['duration_days'] : null;
                    if (isset($in['duration_days']) && $in['duration_days'] !== '') {
                        $days = tm_v_int($in, 'duration_days', 0, 3650, 0, 'Days') ?: null;
                    }
                    $permId = tm_permission_save((int) $r['bank_id'], (int) $r['requester_teacher_id'], $flags, $days, $isOwner ? 'owner' : 'admin', $user, $id);
                }
                tm_audit('access_' . $decision, 'request', $id, ['bank' => (int) $r['bank_id'], 'permission' => $permId, 'note' => $note], $user);
                tm_notify('teacher', (int) $r['requester_teacher_id'], 'Access ' . $decision, 'Your request for "' . $bank['title'] . '" was ' . $decision . ($note !== '' ? ': ' . $note : '.'), 'teacher/access-requests.php');
                if (!$isOwner) {
                    tm_notify('teacher', (int) $r['owner_teacher_id'], 'Admin answered an access request', 'The admin ' . $decision . ' a request for "' . $bank['title'] . '".', 'teacher/access-requests.php');
                }
                return $permId;
            });
            return ['permission_id' => $result, 'message' => 'Request ' . $decision . '.'];
        }],
        'permissions' => ['roles' => ['teacher', 'admin'], 'method' => 'GET', 'handler' => function ($in, $user) {
            return tm_list_permissions($user, (string) ($in['box'] ?? 'given'));
        }],
        'grant' => ['roles' => ['teacher', 'admin'], 'rate' => [60, 3600], 'handler' => function ($in, $user) {
            $bank = tm_bank_require($user, tm_v_id($in, 'bank_id'), 'manage');
            $email = tm_v_email($in, 'email', false);
            $granteeId = $email !== null ? (int) tm_val('SELECT id FROM tm_teacher_profiles WHERE email = ? AND status = ?', [$email, 'active'])
                                          : tm_v_int($in, 'teacher_id', 1, PHP_INT_MAX, null, 'Teacher');
            if (!$granteeId || !tm_val('SELECT id FROM tm_teacher_profiles WHERE id = ? AND status = ?', [$granteeId, 'active'])) {
                throw new TmNotFound('No active teacher with this email.');
            }
            if ($granteeId === (int) $bank['teacher_id']) {
                throw new TmValidationError('This teacher owns the bank already.');
            }
            $flags = tm_perm_flags($in, 'can_');
            $days = tm_v_int($in, 'duration_days', 0, 3650, 0, 'Days') ?: null;
            $id = tm_tx(function () use ($bank, $granteeId, $flags, $days, $user) {
                $id = tm_permission_save((int) $bank['id'], $granteeId, $flags, $days, tm_is_admin($user) ? 'admin' : 'owner', $user, null);
                tm_exec('UPDATE tm_access_requests SET status = \'approved\', pending_guard = NULL, decided_by_type = ?, decided_by = ?, decided_at = ? WHERE bank_id = ? AND requester_teacher_id = ? AND pending_guard = 1',
                    [tm_is_admin($user) ? 'admin' : 'owner', $user['actor'], tm_now(), (int) $bank['id'], $granteeId]);
                tm_audit('permission_granted', 'bank', (int) $bank['id'], ['grantee' => $granteeId, 'flags' => $flags, 'days' => $days], $user);
                tm_notify('teacher', $granteeId, 'You got access to a question bank', '"' . $bank['title'] . '"' . ($days ? ' for ' . $days . ' days' : '') . '.', 'teacher/question-vault.php');
                return $id;
            });
            return ['id' => $id, 'message' => 'Access given.'];
        }],
        'revoke' => ['roles' => ['teacher', 'admin'], 'handler' => function ($in, $user) {
            $id = tm_v_id($in, 'id');
            $reason = (string) tm_v_text($in, 'reason', 1, 500, false);
            tm_tx(function () use ($id, $reason, $user) {
                $p = tm_one('SELECT p.*, b.teacher_id owner_id, b.title FROM tm_question_permissions p JOIN tm_question_banks b ON b.id = p.bank_id WHERE p.id = ? FOR UPDATE', [$id]);
                $mine = $p && $user['type'] === 'teacher' && ((int) $p['owner_id'] === (int) $user['id'] || (int) $p['grantee_teacher_id'] === (int) $user['id']);
                if (!$p || (!$mine && !tm_is_admin($user))) {
                    throw new TmNotFound('Permission not found.');
                }
                if ($p['revoked_at']) {
                    throw new TmConflict('This access was already removed.');
                }
                tm_update('tm_question_permissions', ['revoked_at' => tm_now(), 'revoked_by' => $user['actor'], 'revoke_reason' => $reason !== '' ? $reason : null], ['id' => $id]);
                tm_audit('permission_revoked', 'bank', (int) $p['bank_id'], ['permission' => $id, 'grantee' => (int) $p['grantee_teacher_id'], 'reason' => $reason], $user);
                if ((int) $p['grantee_teacher_id'] !== (int) ($user['type'] === 'teacher' ? $user['id'] : 0)) {
                    tm_notify('teacher', (int) $p['grantee_teacher_id'], 'Access removed', 'Your access to "' . $p['title'] . '" was removed' . ($reason !== '' ? ': ' . $reason : '.'), 'teacher/access-requests.php');
                }
            });
            return ['message' => 'Access removed.'];
        }],
        'locks' => ['roles' => ['admin'], 'method' => 'GET', 'handler' => function ($in, $user) {
            return tm_list_locks($user);
        }],
        'lock' => ['roles' => ['admin'], 'handler' => function ($in, $user) {
            $type = tm_v_enum($in, 'target_type', ['bank', 'exam', 'teacher'], null, 'What to lock');
            $id = tm_lock_set($user, $type, tm_v_id($in, 'target_id'), (string) tm_v_text($in, 'reason', 1, 500, false));
            return ['id' => $id, 'message' => 'Locked. Other teachers lost access and the owner can only look.'];
        }],
        'unlock' => ['roles' => ['admin'], 'handler' => function ($in, $user) {
            if (!empty($in['lock_id'])) {
                tm_lock_release($user, tm_v_id($in, 'lock_id'));
            } else {
                $type = tm_v_enum($in, 'target_type', ['bank', 'exam', 'teacher'], null, 'What to unlock');
                $lock = tm_lock_active($type, tm_v_id($in, 'target_id'));
                if (!$lock) {
                    throw new TmNotFound('It is not locked.');
                }
                tm_lock_release($user, (int) $lock['id']);
            }
            return ['message' => 'Unlocked.'];
        }],
    ];
}

tm_api_main(__FILE__, 'tm_permission_routes');
