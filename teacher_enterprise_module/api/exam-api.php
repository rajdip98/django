<?php
/*
 * Exam API: teachers' private exams, admin approval, students taking a
 * paid exam (registration + verified payment first), attempt records.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';

/* ----------------------------------------------------------------------
 * Queries
 * -------------------------------------------------------------------- */
function tm_list_exams(array $user, array $filters = []): array
{
    $list = tm_list_params(['created' => 'e.id', 'title' => 'e.title', 'price' => 'e.price_paise', 'teacher' => 't.name', 'status' => 'e.status'], 'created');
    $where = ['e.deleted_at IS NULL'];
    $params = [];
    if (!tm_is_admin($user)) {
        $where[] = 'e.teacher_id = ?';
        $params[] = tm_teacher_id($user);
    } elseif (!empty($filters['teacher_id'])) {
        $where[] = 'e.teacher_id = ?';
        $params[] = (int) $filters['teacher_id'];
    }
    if (!empty($filters['status']) && in_array($filters['status'], ['draft', 'pending', 'approved', 'rejected'], true)) {
        $where[] = 'e.status = ?';
        $params[] = $filters['status'];
    }
    if ($list['q'] !== '') {
        $where[] = '(e.title LIKE ? OR e.subject LIKE ? OR t.name LIKE ?)';
        array_push($params, tm_like($list['q']), tm_like($list['q']), tm_like($list['q']));
    }
    $result = tm_paged("SELECT e.*, t.name teacher_name, (SELECT COUNT(*) FROM tm_exam_questions eq WHERE eq.exam_id = e.id) qcount,
        (SELECT COUNT(*) FROM tm_exam_payments p WHERE p.exam_id = e.id AND p.status = 'success') paid_count,
        (SELECT COUNT(*) FROM tm_exam_attempts a WHERE a.exam_id = e.id AND a.submitted_at IS NOT NULL) attempt_count",
        'FROM tm_teacher_exams e JOIN tm_teacher_profiles t ON t.id = e.teacher_id WHERE ' . implode(' AND ', $where), $params, $list);
    foreach ($result['rows'] as &$row) {
        $row['locked'] = tm_exam_lock($row) !== null;
    }
    unset($row);
    $result['list'] = $list;
    return $result;
}

/* Questions of an exam, with a note on any that can no longer be used. */
function tm_exam_questions(array $exam): array
{
    $rows = tm_all('SELECT q.*, eq.position, b.title bank_title, b.teacher_id bank_owner FROM tm_exam_questions eq JOIN tm_questions q ON q.id = eq.question_id
                    JOIN tm_question_banks b ON b.id = q.bank_id WHERE eq.exam_id = ? ORDER BY eq.position, q.id', [(int) $exam['id']]);
    $usable = array_flip(tm_exam_usable_question_ids($exam));
    foreach ($rows as &$r) {
        $r['usable'] = isset($usable[(int) $r['id']]);
        $r['options'] = tm_json_decode($r['options_json']);
    }
    unset($r);
    return $rows;
}

/* Questions students will get: approved, not deleted, and still allowed for
 * the exam's teacher (own bank or "use in exam" permission, no lock). */
function tm_exam_usable_question_ids(array $exam): array
{
    $rows = tm_all('SELECT q.id, q.bank_id, b.teacher_id, b.status bank_status FROM tm_exam_questions eq JOIN tm_questions q ON q.id = eq.question_id
                    JOIN tm_question_banks b ON b.id = q.bank_id WHERE eq.exam_id = ? AND q.deleted_at IS NULL AND q.status = ? ORDER BY eq.position, q.id',
        [(int) $exam['id'], 'approved']);
    $ids = [];
    foreach ($rows as $r) {
        $bank = ['id' => (int) $r['bank_id'], 'teacher_id' => (int) $r['teacher_id']];
        if (tm_bank_lock($bank)) {
            continue;
        }
        if ((int) $r['teacher_id'] !== (int) $exam['teacher_id']) {
            $grant = tm_permission_active((int) $r['bank_id'], (int) $exam['teacher_id']);
            if (!$grant || !$grant['can_use_in_exam'] || $r['bank_status'] !== 'active') {
                continue;
            }
        }
        $ids[] = (int) $r['id'];
    }
    return $ids;
}

function tm_list_attempts(array $user, int $examId): array
{
    $exam = tm_exam_require($user, $examId, 'attempts');
    $list = tm_list_params(['started' => 'a.id', 'score' => 'a.score'], 'started');
    $result = tm_paged('SELECT a.id, a.score, a.total, a.started_at, a.submitted_at, s.name student_name, s.email student_email, p.amount_paise, p.provider',
        'FROM tm_exam_attempts a JOIN tm_students s ON s.id = a.student_id LEFT JOIN tm_exam_payments p ON p.id = a.payment_id WHERE a.exam_id = ?', [$examId], $list);
    foreach ($result['rows'] as &$r) {
        // teachers see a masked email; the admin sees it in full
        if (!tm_is_admin($user)) {
            $at = strpos((string) $r['student_email'], '@');
            $r['student_email'] = $at > 1 ? substr($r['student_email'], 0, 1) . str_repeat('•', min(6, $at - 1)) . substr($r['student_email'], $at) : '•••';
        }
    }
    unset($r);
    $result['exam'] = $exam;
    $result['list'] = $list;
    return $result;
}

/* Exams students can see. */
function tm_student_exam_list(array $student): array
{
    $rows = tm_all("SELECT e.id, e.title, e.description, e.subject, e.class_level, e.price_paise, e.duration_minutes, e.teacher_id, t.name teacher_name
        FROM tm_teacher_exams e JOIN tm_teacher_profiles t ON t.id = e.teacher_id
        WHERE e.deleted_at IS NULL AND e.status = 'approved' AND e.visibility = 'published' AND t.status = 'active' ORDER BY e.id DESC LIMIT 200");
    $out = [];
    foreach ($rows as $e) {
        if (tm_exam_lock($e)) {
            continue;
        }
        $e['paid'] = (int) $e['price_paise'] === 0 || tm_student_paid_payment((int) $student['id'], (int) $e['id']) !== null;
        $e['waiting'] = (bool) tm_val("SELECT id FROM tm_exam_payments WHERE exam_id = ? AND student_id = ? AND status = 'pending_verification'", [(int) $e['id'], (int) $student['id']]);
        $e['last_score'] = tm_one('SELECT score, total, submitted_at FROM tm_exam_attempts WHERE exam_id = ? AND student_id = ? AND submitted_at IS NOT NULL ORDER BY id DESC LIMIT 1', [(int) $e['id'], (int) $student['id']]);
        $out[] = $e;
    }
    return $out;
}

/* ----------------------------------------------------------------------
 * Changes
 * -------------------------------------------------------------------- */
function tm_exam_fields(array $in, ?array $settings = null): array
{
    $settings = $settings ?: tm_commission_settings();
    $priceText = trim((string) ($in['price'] ?? ''));
    return [
        'title' => tm_v_text($in, 'title', 3, 160),
        'description' => tm_v_text($in, 'description', 1, 3000, false, true),
        'subject' => tm_v_text($in, 'subject', 1, 120, false),
        'class_level' => tm_v_text($in, 'class_level', 1, 40, false, false, 'Class'),
        'price_paise' => $priceText === '' ? (int) $settings['default_price_paise'] : tm_v_rupees($in, 'price', 0, 10000000, 'Price'),
        'duration_minutes' => tm_v_int($in, 'duration_minutes', 1, 600, 30, 'Duration'),
    ];
}

/* After a change to an approved exam it needs the admin's approval again. */
function tm_exam_changed(array $exam, array $user): void
{
    if (!tm_is_admin($user) && $exam['status'] === 'approved') {
        tm_update('tm_teacher_exams', ['status' => 'pending', 'review_note' => 'Changed after approval'], ['id' => (int) $exam['id']]);
        tm_notify('admin', 0, 'Changed exam waiting for approval', '"' . $exam['title'] . '" was changed by its teacher.', 'admin/exam-management.php?status=pending');
    }
}

function tm_score_answer(array $q, string $answer): bool
{
    $norm = function ($s) {
        return trim(preg_replace('/\s+/u', ' ', mb_strtolower((string) $s)));
    };
    return $answer !== '' && $norm($answer) === $norm($q['correct_answer']);
}

/* ----------------------------------------------------------------------
 * Routes
 * -------------------------------------------------------------------- */
function tm_exam_routes(): array
{
    $both = ['teacher', 'admin'];
    return [
        'exams' => ['roles' => $both, 'method' => 'GET', 'handler' => function ($in, $user) {
            return tm_list_exams($user, $in);
        }],
        'exam_get' => ['roles' => $both, 'method' => 'GET', 'handler' => function ($in, $user) {
            $exam = tm_exam_require($user, tm_v_id($in, 'id'), 'view');
            $exam['questions'] = tm_exam_questions($exam);
            $exam['locked'] = tm_exam_lock($exam) !== null;
            return $exam;
        }],
        'exam_create' => ['roles' => ['teacher'], 'rate' => [60, 3600], 'handler' => function ($in, $user) {
            $fields = tm_exam_fields($in);
            $id = tm_tx(function () use ($fields, $user) {
                $id = tm_insert('tm_teacher_exams', $fields + ['teacher_id' => tm_teacher_id($user)]);
                tm_audit('exam_created', 'exam', $id, ['title' => $fields['title'], 'price' => $fields['price_paise']], $user);
                return $id;
            });
            return ['id' => $id, 'message' => 'Exam created as a private draft. Add questions, then send it for approval.'];
        }],
        'exam_update' => ['roles' => $both, 'handler' => function ($in, $user) {
            $exam = tm_exam_require($user, tm_v_id($in, 'id'), 'edit');
            $fields = tm_exam_fields($in);
            tm_tx(function () use ($exam, $fields, $user) {
                tm_update('tm_teacher_exams', $fields, ['id' => (int) $exam['id']]);
                tm_exam_changed($exam, $user);
                tm_audit('exam_updated', 'exam', (int) $exam['id'], ['price' => $fields['price_paise']], $user);
            });
            return ['message' => 'Exam saved.' . (!tm_is_admin($user) && $exam['status'] === 'approved' ? ' It waits for the admin\'s approval again.' : '')];
        }],
        'exam_delete' => ['roles' => $both, 'handler' => function ($in, $user) {
            $exam = tm_exam_require($user, tm_v_id($in, 'id'), 'delete');
            if (tm_val("SELECT id FROM tm_exam_payments WHERE exam_id = ? AND status IN ('success', 'pending_verification') LIMIT 1", [(int) $exam['id']])) {
                throw new TmConflict('Students have paid for this exam. Unpublish it instead of deleting it.');
            }
            tm_tx(function () use ($exam, $user) {
                tm_update('tm_teacher_exams', ['deleted_at' => tm_now(), 'visibility' => 'private'], ['id' => (int) $exam['id']]);
                tm_audit('exam_deleted', 'exam', (int) $exam['id'], [], $user);
            });
            return ['message' => 'Exam deleted.'];
        }],
        'add_questions' => ['roles' => $both, 'handler' => function ($in, $user) {
            $exam = tm_exam_require($user, tm_v_id($in, 'exam_id'), 'edit');
            $ids = tm_v_ids($in, 'question_ids');
            $added = tm_tx(function () use ($exam, $ids, $user) {
                $pos = (int) tm_val('SELECT COALESCE(MAX(position), 0) FROM tm_exam_questions WHERE exam_id = ?', [(int) $exam['id']]);
                $added = 0;
                foreach ($ids as $qid) {
                    list($q) = tm_question_require($user, $qid, 'use');
                    if ($q['status'] !== 'approved') {
                        throw new TmConflict('Question #' . $qid . ' is not approved yet.');
                    }
                    $added += tm_exec('INSERT IGNORE INTO tm_exam_questions (exam_id, question_id, position) VALUES (?, ?, ?)', [(int) $exam['id'], $qid, ++$pos]);
                }
                if ($added) {
                    tm_exam_changed($exam, $user);
                    tm_audit('exam_questions_added', 'exam', (int) $exam['id'], ['questions' => $ids], $user);
                }
                return $added;
            });
            return ['added' => $added, 'message' => $added . ' question(s) added to the exam.'];
        }],
        'remove_question' => ['roles' => $both, 'handler' => function ($in, $user) {
            $exam = tm_exam_require($user, tm_v_id($in, 'exam_id'), 'edit');
            $qid = tm_v_id($in, 'question_id');
            tm_tx(function () use ($exam, $qid, $user) {
                if (!tm_exec('DELETE FROM tm_exam_questions WHERE exam_id = ? AND question_id = ?', [(int) $exam['id'], $qid])) {
                    throw new TmNotFound('This question is not in the exam.');
                }
                tm_exam_changed($exam, $user);
                tm_audit('exam_question_removed', 'exam', (int) $exam['id'], ['question' => $qid], $user);
            });
            return ['message' => 'Question removed from the exam.'];
        }],
        'submit' => ['roles' => ['teacher'], 'handler' => function ($in, $user) {
            $exam = tm_exam_require($user, tm_v_id($in, 'id'), 'submit');
            if (!in_array($exam['status'], ['draft', 'rejected'], true)) {
                throw new TmConflict('This exam is already ' . $exam['status'] . '.');
            }
            if (!tm_exam_usable_question_ids($exam)) {
                throw new TmConflict('Add at least one approved question first.');
            }
            tm_tx(function () use ($exam, $user) {
                tm_update('tm_teacher_exams', ['status' => 'pending', 'review_note' => null], ['id' => (int) $exam['id']]);
                tm_audit('exam_submitted', 'exam', (int) $exam['id'], [], $user);
                tm_notify('admin', 0, 'Exam waiting for approval', $user['name'] . ' sent "' . $exam['title'] . '".', 'admin/exam-management.php?status=pending');
            });
            return ['message' => 'Sent to the admin for approval.'];
        }],
        'review' => ['roles' => ['admin'], 'handler' => function ($in, $user) {
            $exam = tm_exam_require($user, tm_v_id($in, 'id'), 'edit');
            $decision = tm_v_enum($in, 'decision', ['approved', 'rejected'], null, 'Decision');
            $note = (string) tm_v_text($in, 'note', 1, 500, $decision === 'rejected', false, 'Note');
            if ($decision === 'approved' && !tm_exam_usable_question_ids($exam)) {
                throw new TmConflict('The exam has no usable approved questions.');
            }
            tm_tx(function () use ($exam, $decision, $note, $user) {
                tm_update('tm_teacher_exams', ['status' => $decision, 'review_note' => $note !== '' ? $note : null, 'reviewed_by' => $user['actor'], 'reviewed_at' => tm_now()], ['id' => (int) $exam['id']]);
                tm_audit('exam_' . $decision, 'exam', (int) $exam['id'], ['note' => $note], $user);
                tm_notify('teacher', (int) $exam['teacher_id'], 'Exam ' . $decision, '"' . $exam['title'] . '"' . ($note !== '' ? ': ' . $note : ''), 'teacher/my-exams.php');
            });
            return ['message' => 'Exam ' . $decision . '.'];
        }],
        'publish' => ['roles' => $both, 'handler' => function ($in, $user) {
            $exam = tm_exam_require($user, tm_v_id($in, 'id'), 'edit');
            $on = tm_v_enum($in, 'visibility', ['published', 'private'], 'published') === 'published';
            if ($on && $exam['status'] !== 'approved') {
                throw new TmConflict('Only an exam approved by the admin can be published.');
            }
            tm_tx(function () use ($exam, $on, $user) {
                tm_update('tm_teacher_exams', ['visibility' => $on ? 'published' : 'private'], ['id' => (int) $exam['id']]);
                tm_audit($on ? 'exam_published' : 'exam_unpublished', 'exam', (int) $exam['id'], [], $user);
            });
            return ['message' => $on ? 'Published: registered students can now pay and take it.' : 'Unpublished: students no longer see it.'];
        }],
        'attempts' => ['roles' => $both, 'method' => 'GET', 'handler' => function ($in, $user) {
            return tm_list_attempts($user, tm_v_id($in, 'exam_id'));
        }],
        /* ---- students ---- */
        'student_exams' => ['roles' => ['student'], 'method' => 'GET', 'handler' => function ($in, $user) {
            return tm_student_exam_list($user);
        }],
        'student_start' => ['roles' => ['student'], 'rate' => [60, 3600], 'handler' => function ($in, $user) {
            $exam = tm_student_exam($user, tm_v_id($in, 'exam_id'));
            return tm_tx(function () use ($exam, $user) {
                $sid = (int) $user['id'];
                tm_one('SELECT id FROM tm_students WHERE id = ? FOR UPDATE', [$sid]);   // one start at a time per student
                $open = tm_one('SELECT * FROM tm_exam_attempts WHERE exam_id = ? AND student_id = ? AND submitted_at IS NULL AND started_at > ? ORDER BY id DESC LIMIT 1',
                    [(int) $exam['id'], $sid, tm_now(-((int) $exam['duration_minutes'] + 5) * 60)]);
                if (!$open) {
                    $payment = null;
                    if ((int) $exam['price_paise'] > 0) {
                        $payment = tm_student_paid_payment($sid, (int) $exam['id']);
                        if (!$payment) {
                            throw new class ('Pay for this exam first. It opens after the payment is confirmed.') extends TmError { public $status = 402; };
                        }
                        if (tm_val('SELECT id FROM tm_exam_attempts WHERE payment_id = ?', [(int) $payment['id']])) {
                            throw new TmConflict('This payment was already used for an attempt.');
                        }
                    }
                    $qids = tm_exam_usable_question_ids($exam);
                    if (!$qids) {
                        throw new TmConflict('This exam has no questions right now. Please try later.');
                    }
                    $id = tm_insert('tm_exam_attempts', ['exam_id' => (int) $exam['id'], 'student_id' => $sid, 'payment_id' => $payment ? (int) $payment['id'] : null,
                        'question_ids_json' => tm_json_encode($qids), 'started_at' => tm_now()]);
                    tm_audit('attempt_started', 'exam', (int) $exam['id'], ['attempt' => $id], $user);
                    $open = tm_one('SELECT * FROM tm_exam_attempts WHERE id = ?', [$id]);
                }
                $ids = array_map('intval', tm_json_decode($open['question_ids_json']));
                $questions = [];
                foreach ($ids as $qid) {
                    $q = tm_one('SELECT id, qtype, question_text, options_json, marks FROM tm_questions WHERE id = ?', [$qid]);
                    if ($q) {
                        $questions[] = ['id' => (int) $q['id'], 'qtype' => $q['qtype'], 'question_text' => $q['question_text'],
                                        'options' => tm_json_decode($q['options_json']), 'marks' => $q['marks']];   // never the answer
                    }
                }
                return ['attempt_id' => (int) $open['id'], 'exam' => ['id' => (int) $exam['id'], 'title' => $exam['title'], 'duration_minutes' => (int) $exam['duration_minutes']],
                        'started_at' => $open['started_at'], 'questions' => $questions];
            });
        }],
        'student_submit' => ['roles' => ['student'], 'handler' => function ($in, $user) {
            $attemptId = tm_v_id($in, 'attempt_id');
            $answers = $in['answers'] ?? [];
            if (!is_array($answers)) {
                throw new TmValidationError('Answers are missing.');
            }
            return tm_tx(function () use ($attemptId, $answers, $user) {
                $a = tm_one('SELECT * FROM tm_exam_attempts WHERE id = ? AND student_id = ? FOR UPDATE', [$attemptId, (int) $user['id']]);
                if (!$a) {
                    throw new TmNotFound('Attempt not found.');
                }
                if ($a['submitted_at']) {
                    throw new TmConflict('This attempt was already submitted.');
                }
                $score = 0.0;
                $total = 0.0;
                $clean = [];
                $review = [];
                foreach (array_map('intval', tm_json_decode($a['question_ids_json'])) as $qid) {
                    $q = tm_one('SELECT * FROM tm_questions WHERE id = ?', [$qid]);
                    if (!$q) {
                        continue;
                    }
                    $given = mb_substr(trim((string) (is_scalar($answers[$qid] ?? null) ? $answers[$qid] : '')), 0, 500);
                    $ok = tm_score_answer($q, $given);
                    $total += (float) $q['marks'];
                    $score += $ok ? (float) $q['marks'] : 0;
                    $clean[$qid] = $given;
                    $review[] = ['id' => $qid, 'your_answer' => $given, 'correct_answer' => $q['correct_answer'], 'correct' => $ok, 'explanation' => $q['explanation']];
                }
                tm_update('tm_exam_attempts', ['answers_json' => tm_json_encode($clean), 'score' => $score, 'total' => $total, 'submitted_at' => tm_now()], ['id' => $attemptId]);
                tm_audit('attempt_submitted', 'exam', (int) $a['exam_id'], ['attempt' => $attemptId, 'score' => $score, 'total' => $total], $user);
                return ['score' => $score, 'total' => $total, 'review' => $review, 'message' => 'You scored ' . $score . ' of ' . $total . '.'];
            });
        }],
    ];
}

tm_api_main(__FILE__, 'tm_exam_routes');
