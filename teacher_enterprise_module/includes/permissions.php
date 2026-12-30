<?php
/*
 * Teacher Enterprise Module: who may see and do what (object-level checks).
 *
 * Every API action loads the object through tm_bank_require(),
 * tm_question_require() or tm_exam_require(). Something a person may not
 * see answers "not found" (so its existence is not revealed); something
 * they may see but not change answers "not allowed".
 *
 * Rules:
 *  - The admin sees and manages everything.
 *  - A question bank, its questions and an exam belong to the teacher who
 *    made them. Other teachers see nothing of them, except the titles in
 *    the request catalogue, unless a permission is active.
 *  - A permission (from an approved request or given directly) may allow:
 *    view, use in an exam, edit, download. It can expire or be revoked.
 *  - An admin lock (on the bank, the exam, or the whole teacher) always
 *    wins: other teachers lose all access, and the owner can only look.
 *  - A teacher who is not 'active' (pending, suspended) can do nothing.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(404);   // a library file, never a page of its own
    exit;
}

function tm_is_admin(?array $user): bool
{
    return $user !== null && $user['type'] === 'admin';
}

function tm_active_teacher(?array $user): bool
{
    return $user !== null && $user['type'] === 'teacher' && ($user['status'] ?? '') === 'active';
}

function tm_teacher_id(?array $user): int
{
    if (!$user || $user['type'] !== 'teacher') {
        throw new TmForbidden('This is for teachers.');
    }
    return (int) $user['id'];
}

/* ----------------------------------------------------------------------
 * Admin locks
 * -------------------------------------------------------------------- */
function tm_lock_cache(?string $key = null, $value = null, bool $clear = false)
{
    static $cache = [];
    if ($clear) {
        $cache = [];
        return null;
    }
    if ($key !== null && func_num_args() >= 2 && $value !== null) {
        $cache[$key] = $value;
    }
    return $key !== null ? ($cache[$key] ?? null) : null;
}

function tm_lock_active(string $type, int $id): ?array
{
    $key = $type . ':' . $id;
    $cached = tm_lock_cache($key);
    if ($cached !== null) {
        return $cached ?: null;
    }
    $row = tm_one('SELECT * FROM tm_question_locks WHERE target_type = ? AND target_id = ? AND active_guard = 1', [$type, $id]);
    tm_lock_cache($key, $row ?: []);
    return $row;
}

function tm_lock_cache_clear(): void
{
    tm_lock_cache(null, null, true);
}

function tm_bank_lock(array $bank): ?array
{
    return tm_lock_active('bank', (int) $bank['id']) ?: tm_lock_active('teacher', (int) $bank['teacher_id']);
}

function tm_exam_lock(array $exam): ?array
{
    return tm_lock_active('exam', (int) $exam['id']) ?: tm_lock_active('teacher', (int) $exam['teacher_id']);
}

/* ----------------------------------------------------------------------
 * Question banks and questions
 * -------------------------------------------------------------------- */
function tm_bank_get(int $id): ?array
{
    return tm_one('SELECT * FROM tm_question_banks WHERE id = ?', [$id]);
}

/* The permission row that is in force now (not revoked, started, not expired). */
function tm_permission_active(int $bankId, int $teacherId): ?array
{
    return tm_one('SELECT * FROM tm_question_permissions WHERE bank_id = ? AND grantee_teacher_id = ? AND revoked_at IS NULL
                   AND starts_at <= ? AND (expires_at IS NULL OR expires_at > ?)', [$bankId, $teacherId, tm_now(), tm_now()]);
}

/* $perm: view | use | edit | download | manage (owner things: add questions,
 * rename, delete, share, answer requests). */
function tm_bank_can(?array $user, array $bank, string $perm): bool
{
    if (tm_is_admin($user)) {
        return true;
    }
    if (!tm_active_teacher($user)) {
        return false;
    }
    $locked = tm_bank_lock($bank) !== null;
    if ((int) $bank['teacher_id'] === (int) $user['id']) {
        return $locked ? $perm === 'view' : true;
    }
    if ($locked || $bank['status'] !== 'active' || $perm === 'manage') {
        return false;
    }
    $grant = tm_permission_active((int) $bank['id'], (int) $user['id']);
    if (!$grant) {
        return false;
    }
    $map = ['view' => 'can_view', 'use' => 'can_use_in_exam', 'edit' => 'can_edit', 'download' => 'can_download'];
    if ($perm === 'view') {
        return (bool) ($grant['can_view'] || $grant['can_use_in_exam'] || $grant['can_edit'] || $grant['can_download']);
    }
    return isset($map[$perm]) && (bool) $grant[$map[$perm]];
}

function tm_bank_require(?array $user, int $bankId, string $perm): array
{
    $bank = tm_bank_get($bankId);
    if (!$bank || !tm_bank_can($user, $bank, 'view')) {
        throw new TmNotFound('Question bank not found.');
    }
    if (!tm_bank_can($user, $bank, $perm)) {
        $lock = tm_bank_lock($bank);
        throw new TmForbidden($lock ? 'The admin has locked this question bank' . ($lock['reason'] ? ': ' . $lock['reason'] : '.') : 'You do not have permission to do this with this question bank.');
    }
    return $bank;
}

function tm_question_get(int $id): ?array
{
    return tm_one('SELECT * FROM tm_questions WHERE id = ? AND deleted_at IS NULL', [$id]);
}

/* Returns [question, bank]. Other teachers only ever see approved questions. */
function tm_question_require(?array $user, int $questionId, string $perm): array
{
    $q = tm_question_get($questionId);
    if (!$q) {
        throw new TmNotFound('Question not found.');
    }
    $bank = tm_bank_get((int) $q['bank_id']);
    $owner = $user && $user['type'] === 'teacher' && (int) $q['teacher_id'] === (int) $user['id'];
    if (!$bank || !tm_bank_can($user, $bank, 'view') || (!tm_is_admin($user) && !$owner && $q['status'] !== 'approved')) {
        throw new TmNotFound('Question not found.');
    }
    tm_bank_require($user, (int) $bank['id'], $perm);
    return [$q, $bank];
}

/* Bank ids a teacher may read: their own, and shared ones that are in force. */
function tm_readable_bank_ids(int $teacherId, string $perm = 'view'): array
{
    $ids = array_map('intval', array_column(tm_all('SELECT id FROM tm_question_banks WHERE teacher_id = ?', [$teacherId]), 'id'));
    $flag = ['view' => '(p.can_view = 1 OR p.can_use_in_exam = 1 OR p.can_edit = 1 OR p.can_download = 1)',
             'use' => 'p.can_use_in_exam = 1', 'edit' => 'p.can_edit = 1', 'download' => 'p.can_download = 1'][$perm] ?? '0';
    $shared = tm_all('SELECT b.id FROM tm_question_permissions p JOIN tm_question_banks b ON b.id = p.bank_id
                      WHERE p.grantee_teacher_id = ? AND p.revoked_at IS NULL AND p.starts_at <= ? AND (p.expires_at IS NULL OR p.expires_at > ?)
                        AND b.status = ? AND ' . $flag . '
                        AND NOT EXISTS (SELECT 1 FROM tm_question_locks l WHERE l.active_guard = 1 AND ((l.target_type = ? AND l.target_id = b.id) OR (l.target_type = ? AND l.target_id = b.teacher_id)))',
        [$teacherId, tm_now(), tm_now(), 'active', 'bank', 'teacher']);
    if ($perm !== 'view') {
        // The owner's own banks count only when they are not locked.
        $ids = array_values(array_filter($ids, function ($id) {
            $bank = tm_bank_get($id);
            return $bank && tm_bank_lock($bank) === null;
        }));
    }
    return array_values(array_unique(array_merge($ids, array_map('intval', array_column($shared, 'id')))));
}

/* ----------------------------------------------------------------------
 * Exams: private to their teacher and the admin.
 * $action: view | edit | delete | submit | attempts
 * -------------------------------------------------------------------- */
function tm_exam_get(int $id): ?array
{
    return tm_one('SELECT * FROM tm_teacher_exams WHERE id = ? AND deleted_at IS NULL', [$id]);
}

function tm_exam_can(?array $user, array $exam, string $action): bool
{
    if (tm_is_admin($user)) {
        return true;
    }
    if (!tm_active_teacher($user) || (int) $exam['teacher_id'] !== (int) $user['id']) {
        return false;
    }
    if (in_array($action, ['view', 'attempts'], true)) {
        return true;
    }
    return tm_exam_lock($exam) === null;
}

function tm_exam_require(?array $user, int $examId, string $action): array
{
    $exam = tm_exam_get($examId);
    if (!$exam || !tm_exam_can($user, $exam, 'view')) {
        throw new TmNotFound('Exam not found.');
    }
    if (!tm_exam_can($user, $exam, $action)) {
        $lock = tm_exam_lock($exam);
        throw new TmForbidden($lock ? 'The admin has locked this exam' . ($lock['reason'] ? ': ' . $lock['reason'] : '.') : 'You may not do this with this exam.');
    }
    return $exam;
}

/* Students see an exam only when it is approved, published and not locked. */
function tm_exam_open_for_students(array $exam): bool
{
    if ($exam['status'] !== 'approved' || $exam['visibility'] !== 'published' || tm_exam_lock($exam) !== null) {
        return false;
    }
    return tm_val('SELECT status FROM tm_teacher_profiles WHERE id = ?', [(int) $exam['teacher_id']]) === 'active';
}

/* Admin-only actions that touch money also need to be a payout operator
 * (config payouts.operators; empty = every admin). */
function tm_is_payout_operator(?array $user): bool
{
    if (!tm_is_admin($user)) {
        return false;
    }
    $operators = array_map('strtolower', array_map('trim', (array) tm_config('payouts.operators', [])));
    return !$operators || in_array(strtolower((string) $user['id']), $operators, true);
}
