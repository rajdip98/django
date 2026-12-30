<?php
/*
 * Question vault API: question banks, questions, CSV upload/download,
 * admin approval, and the catalogue used for access requests.
 * Every action checks ownership / permission / admin lock on the server.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';

/* ----------------------------------------------------------------------
 * Queries (also used by the pages)
 * -------------------------------------------------------------------- */

/* Banks the user may see. Admin: all, with filters. Teacher: own + shared. */
function tm_list_banks(array $user, array $filters = []): array
{
    $list = tm_list_params(['title' => 'b.title', 'created' => 'b.id', 'teacher' => 't.name', 'questions' => 'qcount'], 'created');
    $where = ['1 = 1'];
    $params = [];
    if (tm_is_admin($user)) {
        if (!empty($filters['teacher_id'])) {
            $where[] = 'b.teacher_id = ?';
            $params[] = (int) $filters['teacher_id'];
        }
    } else {
        $ids = tm_readable_bank_ids(tm_teacher_id($user));
        if (!$ids) {
            return ['rows' => [], 'total' => 0, 'page' => 1, 'per_page' => $list['per'], 'list' => $list];
        }
        $where[] = 'b.id IN (' . implode(',', array_map('intval', $ids)) . ')';
        $scope = (string) ($filters['scope'] ?? '');
        if ($scope === 'mine' || $scope === 'shared') {
            $where[] = $scope === 'mine' ? 'b.teacher_id = ?' : 'b.teacher_id <> ?';
            $params[] = tm_teacher_id($user);
        }
    }
    if (!empty($filters['status']) && in_array($filters['status'], ['active', 'archived'], true)) {
        $where[] = 'b.status = ?';
        $params[] = $filters['status'];
    }
    if (!empty($filters['locked'])) {
        $where[] = 'EXISTS (SELECT 1 FROM tm_question_locks l WHERE l.active_guard = 1 AND ((l.target_type = \'bank\' AND l.target_id = b.id) OR (l.target_type = \'teacher\' AND l.target_id = b.teacher_id)))';
    }
    if ($list['q'] !== '') {
        $where[] = '(b.title LIKE ? OR b.subject LIKE ? OR t.name LIKE ?)';
        array_push($params, tm_like($list['q']), tm_like($list['q']), tm_like($list['q']));
    }
    $result = tm_paged('SELECT b.*, t.name teacher_name, (SELECT COUNT(*) FROM tm_questions q WHERE q.bank_id = b.id AND q.deleted_at IS NULL) qcount,
        (SELECT COUNT(*) FROM tm_questions q WHERE q.bank_id = b.id AND q.deleted_at IS NULL AND q.status = \'pending\') pending_count',
        'FROM tm_question_banks b JOIN tm_teacher_profiles t ON t.id = b.teacher_id WHERE ' . implode(' AND ', $where), $params, $list);
    foreach ($result['rows'] as &$row) {
        $row['locked'] = tm_bank_lock($row) !== null;
        $row['mine'] = $user['type'] === 'teacher' && (int) $row['teacher_id'] === (int) $user['id'];
    }
    unset($row);
    $result['list'] = $list;
    return $result;
}

/* Questions of one bank. Other teachers see only approved questions, and
 * a view-only permission hides the answers. */
function tm_list_questions(array $user, int $bankId, array $filters = []): array
{
    $bank = tm_bank_require($user, $bankId, 'view');
    $list = tm_list_params(['created' => 'q.id', 'status' => 'q.status', 'difficulty' => 'q.difficulty', 'marks' => 'q.marks'], 'created');
    $owner = $user['type'] === 'teacher' && (int) $bank['teacher_id'] === (int) $user['id'];
    $where = ['q.bank_id = ?', 'q.deleted_at IS NULL'];
    $params = [$bankId];
    if (!tm_is_admin($user) && !$owner) {
        $where[] = 'q.status = ?';
        $params[] = 'approved';
    } elseif (!empty($filters['status']) && in_array($filters['status'], ['pending', 'approved', 'rejected'], true)) {
        $where[] = 'q.status = ?';
        $params[] = $filters['status'];
    }
    if ($list['q'] !== '') {
        $where[] = 'q.question_text LIKE ?';
        $params[] = tm_like($list['q']);
    }
    $result = tm_paged('SELECT q.*', 'FROM tm_questions q WHERE ' . implode(' AND ', $where), $params, $list);
    $showAnswers = tm_is_admin($user) || $owner || tm_bank_can($user, $bank, 'use') || tm_bank_can($user, $bank, 'edit') || tm_bank_can($user, $bank, 'download');
    $result['rows'] = array_map(function ($q) use ($showAnswers) {
        return tm_question_public($q, $showAnswers);
    }, $result['rows']);
    $result['bank'] = $bank;
    $result['list'] = $list;
    $result['answers_visible'] = $showAnswers;
    return $result;
}

function tm_question_public(array $q, bool $withAnswer): array
{
    $out = ['id' => (int) $q['id'], 'bank_id' => (int) $q['bank_id'], 'teacher_id' => (int) $q['teacher_id'], 'qtype' => $q['qtype'],
            'question_text' => $q['question_text'], 'options' => tm_json_decode($q['options_json']), 'marks' => $q['marks'],
            'difficulty' => $q['difficulty'], 'status' => $q['status'], 'review_note' => $q['review_note'], 'created_at' => $q['created_at']];
    if ($withAnswer) {
        $out['correct_answer'] = $q['correct_answer'];
        $out['explanation'] = $q['explanation'];
    }
    return $out;
}

/* Other teachers' banks: titles only (to ask for access). Locked and
 * archived banks are not listed. */
function tm_catalogue(array $user): array
{
    $t = tm_teacher_id($user);
    $list = tm_list_params(['title' => 'b.title', 'teacher' => 't.name', 'created' => 'b.id'], 'created', 'desc', 30);
    $where = ['b.teacher_id <> ?', 'b.status = \'active\'', 't.status = \'active\'',
        'NOT EXISTS (SELECT 1 FROM tm_question_locks l WHERE l.active_guard = 1 AND ((l.target_type = \'bank\' AND l.target_id = b.id) OR (l.target_type = \'teacher\' AND l.target_id = b.teacher_id)))'];
    $params = [$t];
    if ($list['q'] !== '') {
        $where[] = '(b.title LIKE ? OR b.subject LIKE ? OR t.name LIKE ?)';
        array_push($params, tm_like($list['q']), tm_like($list['q']), tm_like($list['q']));
    }
    $result = tm_paged('SELECT b.id, b.title, b.subject, b.class_level, t.name teacher_name,
        (SELECT COUNT(*) FROM tm_questions q WHERE q.bank_id = b.id AND q.deleted_at IS NULL AND q.status = \'approved\') approved_count,
        (SELECT r.status FROM tm_access_requests r WHERE r.bank_id = b.id AND r.requester_teacher_id = ' . $t . ' ORDER BY r.id DESC LIMIT 1) my_request',
        'FROM tm_question_banks b JOIN tm_teacher_profiles t ON t.id = b.teacher_id WHERE ' . implode(' AND ', $where), $params, $list);
    foreach ($result['rows'] as &$row) {
        $row['has_access'] = tm_permission_active((int) $row['id'], $t) !== null;
    }
    unset($row);
    $result['list'] = $list;
    return $result;
}

/* Admin: questions waiting for approval (all teachers). */
function tm_pending_questions(array $user): array
{
    if (!tm_is_admin($user)) {
        throw new TmForbidden('Only the admin approves questions.');
    }
    $list = tm_list_params(['created' => 'q.id', 'teacher' => 't.name', 'bank' => 'b.title'], 'created', 'asc');
    $status = in_array((string) ($_GET['status'] ?? 'pending'), ['pending', 'approved', 'rejected'], true) ? (string) ($_GET['status'] ?? 'pending') : 'pending';
    $where = ['q.deleted_at IS NULL', 'q.status = ?'];
    $params = [$status];
    if ($list['q'] !== '') {
        $where[] = '(q.question_text LIKE ? OR t.name LIKE ? OR b.title LIKE ?)';
        array_push($params, tm_like($list['q']), tm_like($list['q']), tm_like($list['q']));
    }
    if (!empty($_GET['teacher_id'])) {
        $where[] = 'q.teacher_id = ?';
        $params[] = (int) $_GET['teacher_id'];
    }
    $result = tm_paged('SELECT q.*, t.name teacher_name, b.title bank_title',
        'FROM tm_questions q JOIN tm_question_banks b ON b.id = q.bank_id JOIN tm_teacher_profiles t ON t.id = q.teacher_id WHERE ' . implode(' AND ', $where), $params, $list);
    $result['list'] = $list;
    $result['status'] = $status;
    return $result;
}

/* ----------------------------------------------------------------------
 * Changes
 * -------------------------------------------------------------------- */
function tm_bank_fields(array $in): array
{
    return [
        'title' => tm_v_text($in, 'title', 2, 160),
        'subject' => tm_v_text($in, 'subject', 1, 120, false),
        'class_level' => tm_v_text($in, 'class_level', 1, 40, false, false, 'Class'),
        'description' => tm_v_text($in, 'description', 1, 2000, false, true),
    ];
}

function tm_question_insert(array $user, array $bank, array $q): int
{
    $row = [
        'bank_id' => (int) $bank['id'], 'teacher_id' => (int) $bank['teacher_id'], 'qtype' => $q['qtype'],
        'question_text' => $q['question_text'], 'options_json' => $q['options'] ? tm_json_encode($q['options']) : null,
        'correct_answer' => $q['correct_answer'], 'explanation' => $q['explanation'], 'marks' => $q['marks'], 'difficulty' => $q['difficulty'],
        'status' => tm_is_admin($user) ? 'approved' : 'pending',
        'content_hash' => tm_question_hash($q['question_text'], $q['qtype'], $q['options']),
    ];
    if (tm_is_admin($user)) {
        $row['reviewed_by'] = $user['actor'];
        $row['reviewed_at'] = tm_now();
    }
    try {
        return tm_insert('tm_questions', $row);
    } catch (PDOException $e) {
        if (tm_is_duplicate($e)) {
            throw new TmConflict('This question is already in the bank.');
        }
        throw $e;
    }
}

/* Reads a CSV upload. Columns (header row, any order):
 *   question, type (mcq / true_false / short_answer), option_a … option_f
 *   (or options with | between them), answer, marks, difficulty, explanation */
function tm_parse_question_csv(string $path): array
{
    $fh = fopen($path, 'rb');
    if (!$fh) {
        throw new TmValidationError('The file could not be read.');
    }
    $header = fgetcsv($fh, 0, ',', '"', '');
    if (!$header) {
        throw new TmValidationError('The file is empty.');
    }
    $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
    $alias = ['question' => 'question_text', 'question_text' => 'question_text', 'type' => 'qtype', 'qtype' => 'qtype',
              'answer' => 'correct_answer', 'correct_answer' => 'correct_answer', 'correct' => 'correct_answer', 'marks' => 'marks',
              'difficulty' => 'difficulty', 'explanation' => 'explanation', 'options' => 'options'];
    $map = [];
    foreach ($header as $i => $name) {
        $key = strtolower(trim(str_replace([' ', '-'], '_', (string) $name)));
        if (isset($alias[$key])) {
            $map[$i] = $alias[$key];
        } elseif (preg_match('/^(?:option_?)?([a-f])$/', $key, $m)) {
            $map[$i] = 'opt_' . $m[1];
        }
    }
    if (!in_array('question_text', $map, true) || !in_array('correct_answer', $map, true)) {
        fclose($fh);
        throw new TmValidationError('The first row must name the columns, with at least "question" and "answer".');
    }
    $max = (int) tm_config('uploads.max_csv_rows', 500);
    $rows = [];
    $errors = [];
    $line = 1;
    while (($cells = fgetcsv($fh, 0, ',', '"', '')) !== false) {
        $line++;
        if ($cells === [null] || implode('', array_map('strval', $cells)) === '') {
            continue;
        }
        if (count($rows) + count($errors) >= $max) {
            $errors[] = ['row' => $line, 'error' => 'Only ' . $max . ' rows are read from one file.'];
            break;
        }
        $q = ['options' => []];
        foreach ($map as $i => $field) {
            $value = isset($cells[$i]) ? trim((string) $cells[$i]) : '';
            if (strpos($field, 'opt_') === 0) {
                if ($value !== '') {
                    $q['options'][] = $value;
                }
            } elseif ($field === 'options') {
                if ($value !== '') {
                    $q['options'] = array_merge($q['options'], preg_split('/\s*\|\s*/', $value));
                }
            } else {
                $q[$field] = $value;
            }
        }
        $q['qtype'] = strtolower(str_replace([' ', '-', '/'], '_', (string) ($q['qtype'] ?? ''))) ?: ($q['options'] ? 'mcq' : 'short_answer');
        if (in_array($q['qtype'], ['tf', 'truefalse', 'true_or_false'], true)) {
            $q['qtype'] = 'true_false';
        }
        $q['difficulty'] = strtolower((string) ($q['difficulty'] ?? ''));
        try {
            $rows[] = ['row' => $line, 'question' => tm_validate_question($q)];
        } catch (TmValidationError $e) {
            $errors[] = ['row' => $line, 'error' => $e->getMessage()];
        }
    }
    fclose($fh);
    return ['rows' => $rows, 'errors' => $errors];
}

/* ----------------------------------------------------------------------
 * Routes
 * -------------------------------------------------------------------- */
function tm_question_routes(): array
{
    $teacherOrAdmin = ['teacher', 'admin'];
    return [
        'banks' => ['roles' => $teacherOrAdmin, 'method' => 'GET', 'handler' => function ($in, $user) {
            return tm_list_banks($user, $in);
        }],
        'catalogue' => ['roles' => ['teacher'], 'method' => 'GET', 'handler' => function ($in, $user) {
            return tm_catalogue($user);
        }],
        'bank_create' => ['roles' => ['teacher'], 'rate' => [60, 3600], 'handler' => function ($in, $user) {
            $fields = tm_bank_fields($in);
            $id = tm_tx(function () use ($user, $fields) {
                $id = tm_insert('tm_question_banks', $fields + ['teacher_id' => tm_teacher_id($user)]);
                tm_audit('bank_created', 'bank', $id, ['title' => $fields['title']], $user);
                return $id;
            });
            return ['id' => $id, 'message' => 'Question bank created.'];
        }],
        'bank_update' => ['roles' => $teacherOrAdmin, 'handler' => function ($in, $user) {
            $bank = tm_bank_require($user, tm_v_id($in, 'bank_id'), 'manage');
            $fields = tm_bank_fields($in);
            tm_tx(function () use ($bank, $fields, $user) {
                tm_update('tm_question_banks', $fields, ['id' => (int) $bank['id']]);
                tm_audit('bank_updated', 'bank', (int) $bank['id'], ['title' => $fields['title']], $user);
            });
            return ['message' => 'Question bank saved.'];
        }],
        'bank_archive' => ['roles' => $teacherOrAdmin, 'handler' => function ($in, $user) {
            $bank = tm_bank_require($user, tm_v_id($in, 'bank_id'), 'manage');
            $archive = tm_v_enum($in, 'state', ['archived', 'active'], 'archived') === 'archived';
            tm_tx(function () use ($bank, $archive, $user) {
                tm_update('tm_question_banks', ['status' => $archive ? 'archived' : 'active'], ['id' => (int) $bank['id']]);
                tm_audit($archive ? 'bank_archived' : 'bank_restored', 'bank', (int) $bank['id'], [], $user);
            });
            return ['message' => $archive ? 'Question bank archived. Other teachers lose access while it is archived.' : 'Question bank restored.'];
        }],
        'questions' => ['roles' => $teacherOrAdmin, 'method' => 'GET', 'handler' => function ($in, $user) {
            return tm_list_questions($user, tm_v_id($in, 'bank_id'), $in);
        }],
        'question_get' => ['roles' => $teacherOrAdmin, 'method' => 'GET', 'handler' => function ($in, $user) {
            list($q, $bank) = tm_question_require($user, tm_v_id($in, 'id'), 'view');
            $owner = $user['type'] === 'teacher' && (int) $q['teacher_id'] === (int) $user['id'];
            return tm_question_public($q, tm_is_admin($user) || $owner || tm_bank_can($user, $bank, 'use') || tm_bank_can($user, $bank, 'edit') || tm_bank_can($user, $bank, 'download'));
        }],
        'question_create' => ['roles' => $teacherOrAdmin, 'rate' => [300, 3600], 'handler' => function ($in, $user) {
            $bank = tm_bank_require($user, tm_v_id($in, 'bank_id'), 'manage');
            if ($bank['status'] !== 'active') {
                throw new TmConflict('Restore the bank before adding questions.');
            }
            $q = tm_validate_question($in);
            $id = tm_tx(function () use ($user, $bank, $q) {
                $id = tm_question_insert($user, $bank, $q);
                tm_audit('question_created', 'question', $id, ['bank' => (int) $bank['id']], $user);
                if (!tm_is_admin($user)) {
                    tm_notify('admin', 0, 'Question waiting for approval', $user['name'] . ' added a question to "' . $bank['title'] . '".', 'admin/question-approval.php');
                }
                return $id;
            });
            return ['id' => $id, 'message' => tm_is_admin($user) ? 'Question added.' : 'Question added. It waits for the admin\'s approval.'];
        }],
        'question_update' => ['roles' => $teacherOrAdmin, 'handler' => function ($in, $user) {
            list($old, $bank) = tm_question_require($user, tm_v_id($in, 'id'), 'edit');
            $q = tm_validate_question($in);
            tm_tx(function () use ($user, $old, $q) {
                $row = ['qtype' => $q['qtype'], 'question_text' => $q['question_text'], 'options_json' => $q['options'] ? tm_json_encode($q['options']) : null,
                        'correct_answer' => $q['correct_answer'], 'explanation' => $q['explanation'], 'marks' => $q['marks'], 'difficulty' => $q['difficulty'],
                        'content_hash' => tm_question_hash($q['question_text'], $q['qtype'], $q['options'])];
                if (!tm_is_admin($user)) {
                    $row += ['status' => 'pending', 'review_note' => null, 'reviewed_by' => null, 'reviewed_at' => null];
                }
                try {
                    tm_update('tm_questions', $row, ['id' => (int) $old['id']]);
                } catch (PDOException $e) {
                    if (tm_is_duplicate($e)) {
                        throw new TmConflict('The same question is already in this bank.');
                    }
                    throw $e;
                }
                tm_audit('question_updated', 'question', (int) $old['id'], ['by_owner' => $user['type'] === 'teacher' && (int) $old['teacher_id'] === (int) $user['id']], $user);
            });
            return ['message' => tm_is_admin($user) ? 'Question saved.' : 'Question saved. It waits for the admin\'s approval again.'];
        }],
        'question_delete' => ['roles' => $teacherOrAdmin, 'handler' => function ($in, $user) {
            list($q, $bank) = tm_question_require($user, tm_v_id($in, 'id'), 'manage');
            tm_tx(function () use ($q, $user) {
                tm_update('tm_questions', ['deleted_at' => tm_now()], ['id' => (int) $q['id']]);
                tm_exec('DELETE eq FROM tm_exam_questions eq JOIN tm_teacher_exams e ON e.id = eq.exam_id WHERE eq.question_id = ? AND e.status IN (\'draft\', \'rejected\')', [(int) $q['id']]);
                tm_audit('question_deleted', 'question', (int) $q['id'], [], $user);
            });
            return ['message' => 'Question deleted.'];
        }],
        'upload_csv' => ['roles' => $teacherOrAdmin, 'rate' => [30, 3600], 'handler' => function ($in, $user) {
            $bank = tm_bank_require($user, tm_v_id($in, 'bank_id'), 'manage');
            if ($bank['status'] !== 'active') {
                throw new TmConflict('Restore the bank before adding questions.');
            }
            $parsed = tm_parse_question_csv(tm_checked_csv_upload('file'));
            if (tm_v_bool($in, 'preview')) {
                return ['preview' => array_slice(array_map(function ($r) { return ['row' => $r['row']] + $r['question']; }, $parsed['rows']), 0, 50),
                        'valid' => count($parsed['rows']), 'errors' => $parsed['errors'], 'message' => count($parsed['rows']) . ' rows are ready, ' . count($parsed['errors']) . ' have problems.'];
            }
            $added = 0;
            $duplicates = 0;
            tm_tx(function () use ($user, $bank, $parsed, &$added, &$duplicates) {
                foreach ($parsed['rows'] as $r) {
                    try {
                        tm_question_insert($user, $bank, $r['question']);
                        $added++;
                    } catch (TmConflict $e) {
                        $duplicates++;
                    }
                }
                tm_audit('questions_uploaded', 'bank', (int) $bank['id'], ['added' => $added, 'duplicates' => $duplicates, 'errors' => count($parsed['errors'])], $user);
                if ($added && !tm_is_admin($user)) {
                    tm_notify('admin', 0, 'Questions waiting for approval', $user['name'] . ' uploaded ' . $added . ' questions to "' . $bank['title'] . '".', 'admin/question-approval.php');
                }
            });
            $msg = $added . ' questions added' . ($duplicates ? ', ' . $duplicates . ' were already there' : '') . (count($parsed['errors']) ? ', ' . count($parsed['errors']) . ' rows had problems (row ' . $parsed['errors'][0]['row'] . ': ' . $parsed['errors'][0]['error'] . ')' : '') . '.';
            return ['added' => $added, 'duplicates' => $duplicates, 'errors' => $parsed['errors'], 'message' => $msg];
        }],
        'download' => ['roles' => $teacherOrAdmin, 'method' => 'GET', 'raw' => true, 'rate' => [30, 3600], 'handler' => function ($in, $user) {
            $bank = tm_bank_require($user, tm_v_id($in, 'bank_id'), 'download');
            $owner = $user['type'] === 'teacher' && (int) $bank['teacher_id'] === (int) $user['id'];
            $rows = tm_all('SELECT * FROM tm_questions WHERE bank_id = ? AND deleted_at IS NULL' . (tm_is_admin($user) || $owner ? '' : ' AND status = \'approved\'') . ' ORDER BY id', [(int) $bank['id']]);
            tm_audit('bank_downloaded', 'bank', (int) $bank['id'], ['questions' => count($rows)], $user);
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="question-bank-' . (int) $bank['id'] . '.csv"');
            $out = fopen('php://output', 'wb');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['question', 'type', 'option_a', 'option_b', 'option_c', 'option_d', 'option_e', 'option_f', 'answer', 'marks', 'difficulty', 'explanation', 'status'], ',', '"', '');
            foreach ($rows as $q) {
                $opts = array_pad(tm_json_decode($q['options_json']), 6, '');
                fputcsv($out, array_map('tm_csv_cell', array_merge([$q['question_text'], $q['qtype']], array_slice($opts, 0, 6),
                    [$q['correct_answer'], $q['marks'], $q['difficulty'], (string) $q['explanation'], $q['status']])), ',', '"', '');
            }
            fclose($out);
        }],
        'pending' => ['roles' => ['admin'], 'method' => 'GET', 'handler' => function ($in, $user) {
            return tm_pending_questions($user);
        }],
        'review' => ['roles' => ['admin'], 'handler' => function ($in, $user) {
            $ids = tm_v_ids($in, 'ids');
            $decision = tm_v_enum($in, 'decision', ['approved', 'rejected'], null, 'Decision');
            $note = (string) tm_v_text($in, 'note', 1, 500, $decision === 'rejected', false, 'Note');
            $n = tm_tx(function () use ($ids, $decision, $note, $user) {
                $n = 0;
                $teachers = [];
                foreach ($ids as $id) {
                    $q = tm_one('SELECT * FROM tm_questions WHERE id = ? AND deleted_at IS NULL FOR UPDATE', [$id]);
                    if (!$q) {
                        continue;
                    }
                    tm_update('tm_questions', ['status' => $decision, 'review_note' => $note !== '' ? $note : null, 'reviewed_by' => $user['actor'], 'reviewed_at' => tm_now()], ['id' => $id]);
                    $teachers[(int) $q['teacher_id']] = ($teachers[(int) $q['teacher_id']] ?? 0) + 1;
                    $n++;
                }
                foreach ($teachers as $t => $count) {
                    tm_notify('teacher', $t, $count . ' question(s) ' . $decision, $note !== '' ? 'Admin note: ' . $note : '', 'teacher/question-vault.php');
                }
                tm_audit('questions_' . $decision, 'question', implode(',', array_slice($ids, 0, 20)), ['count' => $n, 'note' => $note], $user);
                return $n;
            });
            return ['count' => $n, 'message' => $n . ' question(s) ' . $decision . '.'];
        }],
    ];
}

tm_api_main(__FILE__, 'tm_question_routes');
