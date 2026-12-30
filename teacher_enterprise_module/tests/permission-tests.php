<?php
/*
 * Permission tests — privacy between teachers, admin access, locks and
 * access requests (required tests 1–6), over real HTTP and the engines.
 * Run: php tests/permission-tests.php   (see tests/test-helpers.php)
 */
declare(strict_types=1);
require __DIR__ . '/test-helpers.php';
t_setup('permission-tests');
t_load_apis();

$admin = t_admin();
$A = t_teacher('Teacher A', 'a@example.test');
$B = t_teacher('Teacher B', 'b@example.test');
$C = t_teacher('Teacher C', 'c@example.test');
$bankA = t_bank($A, 'Algebra (A)', 3);
$bankApending = t_bank($A, 'Draft bank (A)', 2, false);
$bankB = t_bank($B, 'Biology (B)', 3);
$examA = t_exam($A, 'Algebra test (A)', $bankA['question_ids']);
$examB = t_exam($B, 'Biology test (B)', $bankB['question_ids']);

$ca = new TmClient('teacher A');
$cb = new TmClient('teacher B');
$cc = new TmClient('teacher C');
$cadm = new TmClient('admin');
t_ok($ca->login('teacher', 'a@example.test', TM_TEST_PASSWORD), 'teacher A signs in');
t_ok($cb->login('teacher', 'b@example.test', TM_TEST_PASSWORD), 'teacher B signs in');
t_ok($cc->login('teacher', 'c@example.test', TM_TEST_PASSWORD), 'teacher C signs in');
t_ok($cadm->login('admin', TM_TEST_ADMIN_EMAIL, TM_TEST_ADMIN_PASSWORD), 'admin signs in');

/* ---------------------------------------------------------------- 1 */
t_section('Test 1 — Teacher A cannot see Teacher B\'s questions');
$r = $ca->api('question-api.php', 'questions', ['bank_id' => $bankB['id']], 'GET');
t_eq(404, $r['status'], 'A listing B\'s bank questions → 404 (not even told it exists)');
t_ok(strpos($r['body'], 'Biology') === false, 'the answer carries none of B\'s content');
$r = $ca->api('question-api.php', 'question_get', ['id' => $bankB['question_ids'][0]], 'GET');
t_eq(404, $r['status'], 'A reading one of B\'s questions by id → 404');
$r = $ca->api('question-api.php', 'banks', [], 'GET');
$ids = array_column($r['json']['data']['rows'] ?? [], 'id');
t_ok(in_array($bankA['id'], $ids) && !in_array($bankB['id'], $ids), 'A\'s bank list holds A\'s banks only');
$r = $ca->request('GET', 'api/question-api.php', ['query' => ['action' => 'download', 'bank_id' => $bankB['id']]]);
t_ok(in_array($r['status'], [403, 404], true) && strpos($r['body'], 'Biology') === false, 'A downloading B\'s bank is refused');
$r = $ca->api('question-api.php', 'question_update', ['id' => $bankB['question_ids'][0], 'qtype' => 'mcq', 'question_text' => 'Hacked question?', 'options' => ['1', '2'], 'correct_answer' => 'A']);
t_eq(404, $r['status'], 'A editing B\'s question → 404');
t_eq('approved', tm_val('SELECT status FROM tm_questions WHERE id = ?', [$bankB['question_ids'][0]]), 'B\'s question is unchanged');
$r = $ca->api('question-api.php', 'question_delete', ['id' => $bankB['question_ids'][0]]);
t_eq(404, $r['status'], 'A deleting B\'s question → 404');
$r = $ca->api('question-api.php', 'question_create', ['bank_id' => $bankB['id'], 'qtype' => 'true_false', 'question_text' => 'Sneaky question?', 'correct_answer' => 'True']);
t_eq(404, $r['status'], 'A adding a question to B\'s bank → 404');
$r = $ca->api('exam-api.php', 'add_questions', ['exam_id' => $examA, 'question_ids' => [$bankB['question_ids'][0]]]);
t_eq(404, $r['status'], 'A putting B\'s question into A\'s exam → 404');
$r = $ca->api('question-api.php', 'catalogue', [], 'GET');
$row = array_values(array_filter($r['json']['data']['rows'] ?? [], function ($x) use ($bankB) { return (int) $x['id'] === $bankB['id']; }));
t_ok($row && !isset($row[0]['question_text']) && !array_key_exists('questions', $row[0]), 'the catalogue shows only the title of B\'s bank, never questions');
$page = $ca->get('teacher/question-vault.php', ['bank' => $bankB['id']]);
t_eq(404, $page['status'], 'the vault page for B\'s bank → 404 for A');

/* ---------------------------------------------------------------- 2 */
t_section('Test 2 — Teacher B cannot see Teacher A\'s exams');
$r = $cb->api('exam-api.php', 'exam_get', ['id' => $examA], 'GET');
t_eq(404, $r['status'], 'B reading A\'s exam → 404');
$r = $cb->api('exam-api.php', 'exams', [], 'GET');
$ids = array_column($r['json']['data']['rows'] ?? [], 'id');
t_ok(in_array($examB, $ids) && !in_array($examA, $ids), 'B\'s exam list holds B\'s exams only');
$r = $cb->api('exam-api.php', 'attempts', ['exam_id' => $examA], 'GET');
t_eq(404, $r['status'], 'B reading attempts of A\'s exam → 404');
$r = $cb->api('exam-api.php', 'exam_update', ['id' => $examA, 'title' => 'Taken over', 'duration_minutes' => 10]);
t_eq(404, $r['status'], 'B changing A\'s exam → 404');
$r = $cb->api('exam-api.php', 'exam_delete', ['id' => $examA]);
t_eq(404, $r['status'], 'B deleting A\'s exam → 404');
$r = $cb->api('exam-api.php', 'publish', ['id' => $examA, 'visibility' => 'private']);
t_eq(404, $r['status'], 'B unpublishing A\'s exam → 404');
t_eq('Algebra test (A)', tm_val('SELECT title FROM tm_teacher_exams WHERE id = ?', [$examA]), 'A\'s exam is unchanged');
t_eq(404, $cb->get('teacher/my-exams.php', ['exam' => $examA])['status'], 'the exam page for A\'s exam → 404 for B');
$r = $cb->api('payment-api.php', 'my_payments', ['exam_id' => $examA], 'GET');
t_ok(($r['json']['data']['total'] ?? -1) === 0, 'B cannot see payments of A\'s exam');
$r = $cb->api('wallet-api.php', 'earnings_by_exam', [], 'GET');
t_ok(!in_array($examA, array_map('intval', array_column($r['json']['data'] ?? [], 'id'))), 'B\'s earnings never list A\'s exam');

/* ---------------------------------------------------------------- 3 */
t_section('Test 3 — The admin sees everything');
$r = $cadm->api('question-api.php', 'banks', [], 'GET');
$ids = array_column($r['json']['data']['rows'] ?? [], 'id');
t_ok(in_array($bankA['id'], $ids) && in_array($bankB['id'], $ids) && in_array($bankApending['id'], $ids), 'admin lists every teacher\'s banks');
$r = $cadm->api('question-api.php', 'questions', ['bank_id' => $bankApending['id']], 'GET');
t_eq(2, (int) ($r['json']['data']['total'] ?? 0), 'admin sees questions still waiting for approval');
t_ok(isset($r['json']['data']['rows'][0]['correct_answer']), 'admin sees answers');
$r = $cadm->api('exam-api.php', 'exams', [], 'GET');
$ids = array_column($r['json']['data']['rows'] ?? [], 'id');
t_ok(in_array($examA, $ids) && in_array($examB, $ids), 'admin lists every teacher\'s exams');
t_eq(200, $cadm->api('exam-api.php', 'exam_get', ['id' => $examA], 'GET')['status'], 'admin opens A\'s exam');
t_eq(200, $cadm->get('admin/exam-management.php', ['exam' => $examB])['status'], 'admin exam page for B\'s exam opens');
t_eq(200, $cadm->get('admin/question-vault.php', ['bank' => $bankA['id']])['status'], 'admin vault page for A\'s bank opens');
$r = $ca->api('question-api.php', 'questions', ['bank_id' => $bankApending['id']], 'GET');
t_eq(2, (int) ($r['json']['data']['total'] ?? 0), 'the owner sees their own pending questions');
$r = $cadm->api('question-api.php', 'review', ['ids' => [$bankApending['question_ids'][0]], 'decision' => 'approved']);
t_eq(200, $r['status'], 'admin approves a pending question');
$r = $cadm->api('question-api.php', 'review', ['ids' => [$bankApending['question_ids'][1]], 'decision' => 'rejected']);
t_eq(422, $r['status'], 'rejecting without a note is refused');
$r = $cadm->api('question-api.php', 'review', ['ids' => [$bankApending['question_ids'][1]], 'decision' => 'rejected', 'note' => 'Please fix the options']);
t_eq(200, $r['status'], 'admin rejects with a note');
$r = $ca->api('question-api.php', 'review', ['ids' => [$bankApending['question_ids'][1]], 'decision' => 'approved']);
t_eq(403, $r['status'], 'a teacher cannot approve questions');

/* ---------------------------------------------------------------- 4 */
t_section('Test 4 — The admin can lock and unlock');
$r = $cadm->api('permission-api.php', 'lock', ['target_type' => 'bank', 'target_id' => $bankA['id'], 'reason' => 'Under review']);
t_eq(200, $r['status'], 'admin locks A\'s bank');
t_ok(tm_bank_lock(tm_bank_get($bankA['id'])) !== null, 'the lock is active');
$r = $cadm->api('permission-api.php', 'lock', ['target_type' => 'bank', 'target_id' => $bankA['id'], 'reason' => 'twice']);
t_eq(409, $r['status'], 'a second lock on the same bank is refused (one active lock)');
$r = $ca->api('permission-api.php', 'unlock', ['target_type' => 'bank', 'target_id' => $bankA['id']]);
t_eq(403, $r['status'], 'the owner cannot unlock');
$r = $ca->api('permission-api.php', 'lock', ['target_type' => 'bank', 'target_id' => $bankB['id']]);
t_eq(403, $r['status'], 'a teacher cannot lock anything');
$r = $cadm->api('permission-api.php', 'unlock', ['target_type' => 'bank', 'target_id' => $bankA['id']]);
t_eq(200, $r['status'], 'admin unlocks the bank');
tm_lock_cache_clear();
t_ok(tm_bank_lock(tm_bank_get($bankA['id'])) === null, 'the lock is gone');
$r = $cadm->api('permission-api.php', 'lock', ['target_type' => 'exam', 'target_id' => $examA, 'reason' => 'Exam check']);
t_eq(200, $r['status'], 'admin locks an exam');
$r = $cadm->api('permission-api.php', 'unlock', ['target_type' => 'exam', 'target_id' => $examA]);
t_eq(200, $r['status'], 'admin unlocks the exam');
t_ok((int) tm_val("SELECT COUNT(*) FROM tm_question_locks WHERE target_type = 'bank' AND target_id = ? AND unlocked_at IS NOT NULL", [$bankA['id']]) === 1, 'lock history is kept');

/* ---------------------------------------------------------------- 5 */
t_section('Test 5 — Locks cannot be bypassed');
// C gets full access to A's bank first, then the admin locks it.
tm_permission_save($bankA['id'], (int) $C['id'], ['view' => true, 'use' => true, 'edit' => true, 'download' => true], null, 'owner', $A, null);
$r = $cc->api('question-api.php', 'questions', ['bank_id' => $bankA['id']], 'GET');
t_eq(200, $r['status'], 'before the lock, C (with permission) can read A\'s bank');
$cadm->api('permission-api.php', 'lock', ['target_type' => 'bank', 'target_id' => $bankA['id'], 'reason' => 'Leak investigation']);
$r = $cc->api('question-api.php', 'questions', ['bank_id' => $bankA['id']], 'GET');
t_eq(404, $r['status'], 'after the lock, C\'s permission no longer opens the bank');
$r = $cc->request('GET', 'api/question-api.php', ['query' => ['action' => 'download', 'bank_id' => $bankA['id']]]);
t_ok(in_array($r['status'], [403, 404], true), 'C cannot download the locked bank');
$r = $cc->api('question-api.php', 'question_update', ['id' => $bankA['question_ids'][0], 'qtype' => 'mcq', 'question_text' => 'Edited while locked?', 'options' => ['1', '2'], 'correct_answer' => 'A']);
t_ok(in_array($r['status'], [403, 404], true), 'C cannot edit questions of the locked bank');
$examC = t_exam($C, 'C exam', [], 1000, false);
$r = $cc->api('exam-api.php', 'add_questions', ['exam_id' => $examC, 'question_ids' => [$bankA['question_ids'][1]]]);
t_ok(in_array($r['status'], [403, 404], true), 'C cannot put locked questions into an exam');
$r = $ca->api('question-api.php', 'questions', ['bank_id' => $bankA['id']], 'GET');
t_eq(200, $r['status'], 'the owner can still look at the locked bank');
$r = $ca->api('question-api.php', 'question_update', ['id' => $bankA['question_ids'][0], 'qtype' => 'mcq', 'question_text' => 'Owner edit while locked?', 'options' => ['1', '2'], 'correct_answer' => 'A']);
t_eq(403, $r['status'], 'the owner cannot edit while locked');
$r = $ca->api('question-api.php', 'question_create', ['bank_id' => $bankA['id'], 'qtype' => 'true_false', 'question_text' => 'New while locked?', 'correct_answer' => 'True']);
t_eq(403, $r['status'], 'the owner cannot add questions while locked');
$r = $ca->api('permission-api.php', 'grant', ['bank_id' => $bankA['id'], 'email' => 'b@example.test', 'can_view' => 1]);
t_eq(403, $r['status'], 'the owner cannot share a locked bank');
$r = $ca->request('GET', 'api/question-api.php', ['query' => ['action' => 'download', 'bank_id' => $bankA['id']]]);
t_eq(403, $r['status'], 'the owner cannot download a locked bank');
$r = $ca->api('question-api.php', 'bank_archive', ['bank_id' => $bankA['id'], 'state' => 'archived']);
t_eq(403, $r['status'], 'the owner cannot archive a locked bank (no way around the lock)');
tm_lock_cache_clear();   // the lock was set by another request; forget this process's lookups
t_ok(count(tm_exam_usable_question_ids(tm_exam_get($examA))) === 0, 'exam questions from a locked bank are not given to students');
$exA = tm_exam_get($examA);
t_ok(tm_exam_open_for_students($exA) === true, '(the exam itself is not locked)');
$cadm->api('permission-api.php', 'lock', ['target_type' => 'exam', 'target_id' => $examA, 'reason' => 'Hold']);
tm_lock_cache_clear();
t_ok(tm_exam_open_for_students(tm_exam_get($examA)) === false, 'a locked exam is closed to students');
$r = $ca->api('exam-api.php', 'exam_update', ['id' => $examA, 'title' => 'Edited while locked', 'duration_minutes' => 10]);
t_eq(403, $r['status'], 'the owner cannot edit a locked exam');
$r = $ca->api('exam-api.php', 'publish', ['id' => $examA, 'visibility' => 'private']);
t_eq(403, $r['status'], 'the owner cannot unpublish a locked exam');
$r = $ca->api('exam-api.php', 'exam_get', ['id' => $examA], 'GET');
t_eq(200, $r['status'], 'the owner can still look at the locked exam');
// Teacher-wide lock covers every bank and exam of that teacher.
$cadm->api('permission-api.php', 'lock', ['target_type' => 'teacher', 'target_id' => $B['id'], 'reason' => 'Account review']);
tm_lock_cache_clear();
$r = $cb->api('question-api.php', 'question_create', ['bank_id' => $bankB['id'], 'qtype' => 'true_false', 'question_text' => 'Locked teacher adds?', 'correct_answer' => 'True']);
t_eq(403, $r['status'], 'a teacher-wide lock stops B adding questions');
t_ok(tm_exam_open_for_students(tm_exam_get($examB)) === false, 'a teacher-wide lock closes B\'s exams to students');
$r = $cadm->api('question-api.php', 'question_update', ['id' => $bankB['question_ids'][0], 'qtype' => 'mcq', 'question_text' => 'Admin fixes a locked question', 'options' => ['1', '2'], 'correct_answer' => 'A']);
t_eq(200, $r['status'], 'the admin can still change locked content');
// Direct database tricks: only one active lock per target, enforced by a unique key.
$dup = false;
try {
    tm_insert('tm_question_locks', ['target_type' => 'teacher', 'target_id' => (int) $B['id'], 'reason' => 'dup', 'locked_by' => 'test', 'active_guard' => 1]);
} catch (PDOException $e) {
    $dup = tm_is_duplicate($e);
}
t_ok($dup, 'the database refuses a second active lock for the same target');
$cadm->api('permission-api.php', 'unlock', ['target_type' => 'teacher', 'target_id' => $B['id']]);
$cadm->api('permission-api.php', 'unlock', ['target_type' => 'exam', 'target_id' => $examA]);
$cadm->api('permission-api.php', 'unlock', ['target_type' => 'bank', 'target_id' => $bankA['id']]);
tm_lock_cache_clear();
$r = $cc->api('question-api.php', 'questions', ['bank_id' => $bankA['id']], 'GET');
t_eq(200, $r['status'], 'after unlocking, C\'s earlier permission works again');

/* ---------------------------------------------------------------- 6 */
t_section('Test 6 — Access requests work');
// B asks for A's bank: view + use, 7 days.
$r = $cb->api('permission-api.php', 'request_create', ['bank_id' => $bankA['id'], 'want_view' => 1, 'want_use' => 1, 'duration_days' => 7, 'message' => 'For my class']);
t_eq(200, $r['status'], 'B sends an access request');
$reqId = (int) ($r['json']['data']['id'] ?? 0);
$r = $cb->api('permission-api.php', 'request_create', ['bank_id' => $bankA['id'], 'want_view' => 1]);
t_eq(409, $r['status'], 'a second open request for the same bank is refused');
$r = $cb->api('permission-api.php', 'request_create', ['bank_id' => $bankB['id'], 'want_view' => 1]);
t_eq(404, $r['status'], 'asking for your own bank is refused');
t_ok((int) tm_val("SELECT COUNT(*) FROM tm_notifications WHERE recipient_type = 'teacher' AND recipient_id = ? AND title LIKE '%request%'", [$A['id']]) >= 1, 'the owner (A) is notified');
t_ok((int) tm_val("SELECT COUNT(*) FROM tm_notifications WHERE recipient_type = 'admin' AND title LIKE '%request%'") >= 1, 'the admin is notified');
$r = $cb->api('question-api.php', 'questions', ['bank_id' => $bankA['id']], 'GET');
t_eq(404, $r['status'], 'while waiting, B still cannot read the bank');
$r = $cc->api('permission-api.php', 'request_decide', ['id' => $reqId, 'decision' => 'approved']);
t_eq(404, $r['status'], 'another teacher (C) cannot answer the request');
$r = $cb->api('permission-api.php', 'request_decide', ['id' => $reqId, 'decision' => 'approved']);
t_eq(404, $r['status'], 'the requester cannot approve their own request');
// The owner approves but gives only "view" (less than asked).
$r = $ca->api('permission-api.php', 'request_decide', ['id' => $reqId, 'decision' => 'approved', 'limit' => 1, 'give_use' => 0]);
t_eq(200, $r['status'], 'the owner approves (giving view only)');
$perm = tm_permission_active($bankA['id'], (int) $B['id']);
t_ok($perm && (int) $perm['can_view'] === 1 && (int) $perm['can_use_in_exam'] === 0, 'B got view, not exam use');
t_ok($perm && $perm['expires_at'] !== null, 'the access is temporary (7 days)');
$r = $cb->api('question-api.php', 'questions', ['bank_id' => $bankA['id']], 'GET');
t_eq(200, $r['status'], 'B can now read A\'s bank');
t_ok(!isset($r['json']['data']['rows'][0]['correct_answer']), 'view-only access hides the answers');
$statuses = array_unique(array_column($r['json']['data']['rows'] ?? [], 'status'));
t_ok($statuses === ['approved'], 'B sees only approved questions');
$r = $cb->api('exam-api.php', 'add_questions', ['exam_id' => $examB, 'question_ids' => [$bankA['question_ids'][1]]]);
t_ok(in_array($r['status'], [403, 404], true), 'view-only access cannot put questions into an exam');
$r = $ca->api('permission-api.php', 'request_decide', ['id' => $reqId, 'decision' => 'rejected']);
t_eq(409, $r['status'], 'an answered request cannot be answered again');
// Expiry: move the end date into the past.
tm_exec('UPDATE tm_question_permissions SET expires_at = ? WHERE id = ?', [tm_now(-60), (int) $perm['id']]);
$r = $cb->api('question-api.php', 'questions', ['bank_id' => $bankA['id']], 'GET');
t_eq(404, $r['status'], 'expired access no longer works');
// C asks; the admin decides instead of the owner.
$r = $cc->api('permission-api.php', 'request_create', ['bank_id' => $bankB['id'], 'want_view' => 1, 'want_download' => 1, 'duration_days' => 0]);
$req2 = (int) ($r['json']['data']['id'] ?? 0);
$r = $cadm->api('permission-api.php', 'request_decide', ['id' => $req2, 'decision' => 'approved']);
t_eq(200, $r['status'], 'the admin approves a request');
t_eq('admin', tm_val('SELECT decided_by_type FROM tm_access_requests WHERE id = ?', [$req2]), 'the request records that the admin decided');
$perm2 = tm_permission_active($bankB['id'], (int) $C['id']);
t_ok($perm2 && $perm2['expires_at'] === null && (int) $perm2['can_download'] === 1, 'permanent access with download');
// Revoke by the owner.
$r = $cb->api('permission-api.php', 'revoke', ['id' => (int) $perm2['id'], 'reason' => 'No longer needed']);
t_eq(200, $r['status'], 'the owner revokes the access');
$r = $cc->api('question-api.php', 'questions', ['bank_id' => $bankB['id']], 'GET');
t_eq(404, $r['status'], 'revoked access no longer works');
// Reject path and the admin lock priority.
$r = $cb->api('permission-api.php', 'request_create', ['bank_id' => $bankA['id'], 'want_view' => 1, 'want_edit' => 1]);
$req3 = (int) ($r['json']['data']['id'] ?? 0);
$r = $ca->api('permission-api.php', 'request_decide', ['id' => $req3, 'decision' => 'rejected', 'note' => 'Not now']);
t_eq(200, $r['status'], 'the owner refuses a request');
t_ok(tm_permission_active($bankA['id'], (int) $B['id']) === null, 'a refused request gives no access');
$r = $cb->api('permission-api.php', 'request_create', ['bank_id' => $bankA['id'], 'want_view' => 1]);
$req4 = (int) ($r['json']['data']['id'] ?? 0);
$cadm->api('permission-api.php', 'lock', ['target_type' => 'bank', 'target_id' => $bankA['id'], 'reason' => 'Lock wins']);
tm_lock_cache_clear();
$r = $ca->api('permission-api.php', 'request_decide', ['id' => $req4, 'decision' => 'approved']);
t_eq(403, $r['status'], 'the owner cannot approve while the admin lock is on (the lock wins)');
$r = $cb->api('permission-api.php', 'request_create', ['bank_id' => $bankA['id'], 'want_view' => 1]);
t_ok(in_array($r['status'], [404, 409], true), 'nobody can ask for a locked bank');
$r = $cb->api('permission-api.php', 'request_cancel', ['id' => $req4]);
t_eq(200, $r['status'], 'the requester can cancel a waiting request');
$cadm->api('permission-api.php', 'unlock', ['target_type' => 'bank', 'target_id' => $bankA['id']]);
// Pending teachers can do nothing.
$P = t_teacher('Teacher P', 'p@example.test', 'pending');
$cp = new TmClient('teacher P');
$cp->login('teacher', 'p@example.test', TM_TEST_PASSWORD);
$r = $cp->api('question-api.php', 'bank_create', ['title' => 'Pending teacher bank']);
t_eq(403, $r['status'], 'a teacher waiting for approval cannot create anything');

t_finish();
