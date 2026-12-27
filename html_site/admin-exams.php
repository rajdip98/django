<?php
/*
 * Used by admin.php: Exams (write an exam, add questions by hand, from a pasted question paper,
 * from a PDF, or with AI from a PDF; open it for students), Results (every student's score and
 * marked answers; download), and the student accounts (set a new password). Not a page of its own.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/site-layout.php';

const ADMIN_EXAM_VIEWS = ['exams', 'exam', 'results', 'result'];
const ADMIN_PDF_MAX_BYTES = 2 * 1024 * 1024 * 1024;   // 2 GB: the biggest file Gemini takes (Claude: up to 20 MB)
if (!defined('ADMIN_CHUNK_MAX')) {
    define('ADMIN_CHUNK_MAX', 8 * 1024 * 1024);           // a big PDF is uploaded in parts of up to 8 MB
}
if (!defined('ADMIN_BIG_CHUNK_MAX')) {
    define('ADMIN_BIG_CHUNK_MAX', 32 * 1024 * 1024);      // videos and shop files: parts grow up to 32 MB on a fast connection
}

/* ------------------------------------------------------------------ actions ---- */

function admin_json($status, $data) {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function admin_int($name, $min, $max, $default) {
    $v = $_POST[$name] ?? '';
    return is_numeric($v) ? max($min, min($max, (int) $v)) : $default;
}

/* The exam's settings from the form. Returns [exam, problem]. */
function admin_exam_fields($exam) {
    $exam['title'] = form_one_line($_POST['title'] ?? '', 150);
    $exam['subject'] = form_one_line($_POST['subject'] ?? '', 80);
    $exam['class_level'] = form_one_line($_POST['class_level'] ?? '', 20);
    $exam['chapter'] = form_one_line($_POST['chapter'] ?? '', 150);
    $exam['description'] = text_cut(str_replace("\r", '', (string) ($_POST['description'] ?? '')), 1500);
    $exam['duration'] = admin_int('duration', 1, 600, 10);
    $exam['pass_percent'] = admin_int('pass_percent', 0, 100, 33);
    $exam['attempts'] = admin_int('attempts', 0, 100, 0);
    $exam['board'] = form_one_line($_POST['board'] ?? '', 60);
    $fee = trim((string) ($_POST['fee'] ?? ''));
    $exam['fee_paise'] = $fee === '' || !is_numeric($fee) ? -1 : max(0, min(10000000, (int) round((float) $fee * 100)));   // empty: the site's exam fee
    $exam['per_attempt'] = admin_int('per_attempt', 0, EXAM_MAX_QUESTIONS, 0);
    $negative = $_POST['negative'] ?? '0';
    $exam['negative'] = is_numeric($negative) ? max(0, min(10, round((float) $negative, 2))) : 0;
    foreach (['shuffle', 'shuffle_options', 'show_answers', 'one_by_one'] as $key) {
        $exam[$key] = !empty($_POST[$key]);
    }
    $exam['lock'] = true;   // every exam runs in full screen, with the Back button turned off
    $exam['lock_limit'] = admin_int('lock_limit', 0, 20, EXAM_LOCK_LIMIT);
    $known = array_column(groups_all(), 'id');
    $exam['groups'] = array_values(array_intersect(array_map('intval', (array) ($_POST['groups'] ?? [])), $known));   // empty: every student
    return [$exam, $exam['title'] === '' ? 'Please give the exam a title.' : ''];
}

/* A question from the "Add a question" / "Edit" form. */
function admin_question_item() {
    $options = preg_split('/\r?\n/', (string) ($_POST['options'] ?? ''));
    $options = array_values(array_filter(array_map(function ($o) {
        return trim(preg_replace('/^\s*\(?[A-Fa-f][\).:]\s+/', '', $o));   // "A) Paris" → "Paris"
    }, $options), 'strlen'));
    return ['type' => (string) ($_POST['type'] ?? 'mcq'), 'question' => str_replace("\r", '', (string) ($_POST['question'] ?? '')),
            'options' => $options, 'answer' => (string) ($_POST['answer'] ?? ''),
            'explanation' => (string) ($_POST['explanation'] ?? ''), 'marks' => (int) ($_POST['marks'] ?? 1),
            'level' => (string) ($_POST['level'] ?? ''), 'topic' => (string) ($_POST['topic'] ?? '')];
}

function admin_problem_text($problems, $max = 12) {
    $parts = [];
    foreach (array_slice($problems, 0, $max) as $p) {
        $parts[] = ($p[0] ? 'question ' . $p[0] . ': ' : '') . $p[1];
    }
    return $parts ? 'Not added – ' . implode('; ', $parts) . (count($problems) > $max ? '; and ' . (count($problems) - $max) . ' more' : '') . '.' : '';
}

function admin_upload_dir() {
    $dir = contact_storage_dir();
    if (!$dir) {
        return null;
    }
    $dir .= '/uploads';
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
        return null;
    }
    foreach (array_merge(glob($dir . '/*.pdf') ?: [], glob($dir . '/*.part') ?: []) as $old) {   // left behind by an import that was stopped
        if (filemtime($old) < time() - 86400) {
            admin_upload_forget($old);
        }
    }
    return $dir;
}

function admin_upload_forget($file) {
    @unlink($file);
    @unlink($file . '.gemini.json');
    @unlink(preg_replace('/\.pdf$/', '.part', $file));
}

/* "8M", "1G" … (php.ini sizes) in bytes. */
function admin_ini_bytes($value) {
    $value = trim((string) $value);
    $n = (float) $value;
    switch (strtolower(substr($value, -1))) {
        case 'g': $n *= 1024;
        // no break
        case 'm': $n *= 1024;
        // no break
        case 'k': $n *= 1024;
    }
    return (int) $n;
}

/* The biggest size of one upload part: up to $cap (8 MB unless asked), and below this server's upload limits. */
function admin_chunk_bytes($cap = ADMIN_CHUNK_MAX) {
    $limits = array_filter([admin_ini_bytes(ini_get('upload_max_filesize')), admin_ini_bytes(ini_get('post_max_size'))]);
    $max = $limits ? min($limits) - 64 * 1024 : $cap;
    return max(256 * 1024, min($cap, $max));
}

/*
 * One part of a big PDF (the page sends it in parts, so any size up to 2 GB gets through this server's
 * upload limit). Parts are added to uploads/<id>.part in order; the last one turns it into <id>.pdf.
 * A part sent again (after a lost connection) is skipped. Answers {upload, have (bytes), done}.
 */
function admin_upload_chunk() {
    $dir = admin_upload_dir();
    if (!$dir) {
        admin_json(500, ['ok' => false, 'message' => 'The private folder for uploads could not be created.']);
    }
    $total = (int) ($_POST['total'] ?? 0);
    $offset = (int) ($_POST['offset'] ?? -1);
    $upload = (string) ($_POST['upload'] ?? '');
    if ($total < 5 || $total > ADMIN_PDF_MAX_BYTES) {
        admin_json(400, ['ok' => false, 'message' => 'PDFs up to 2 GB can be uploaded. Split this one into smaller PDFs.']);
    }
    $f = $_FILES['chunk'] ?? null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
        admin_json(400, ['ok' => false, 'message' => 'A part of the PDF did not arrive. Please try again.']);
    }
    if ($upload === '') {
        if ($offset !== 0) {
            admin_json(400, ['ok' => false, 'message' => 'Please choose the PDF again.']);
        }
        $free = @disk_free_space($dir);
        if ($free !== false && $free < $total + 50 * 1024 * 1024) {
            admin_json(507, ['ok' => false, 'message' => 'There is not enough free space on the hosting for this PDF (' .
                                                        round($total / 1048576) . ' MB). Free some space in cPanel, or split the PDF.']);
        }
        if (file_get_contents($f['tmp_name'], false, null, 0, 5) !== '%PDF-') {
            admin_json(400, ['ok' => false, 'message' => 'This file is not a PDF.']);
        }
        $upload = store_id(10);
        touch("$dir/$upload.part");
        @chmod("$dir/$upload.part", 0600);
    } elseif (!preg_match('/^[a-f0-9]{20}$/', $upload) || !is_file("$dir/$upload.part")) {
        admin_json(400, ['ok' => false, 'message' => 'The upload was interrupted. Please choose the PDF again.']);
    }
    $part = "$dir/$upload.part";
    clearstatcache();
    $have = (int) filesize($part);
    $len = (int) filesize($f['tmp_name']);
    if ($offset < 0 || $offset + $len > $total) {
        admin_json(400, ['ok' => false, 'message' => 'A part of the PDF did not fit. Please choose the PDF again.']);
    }
    if ($offset === $have) {
        $in = fopen($f['tmp_name'], 'rb');
        $out = fopen($part, 'ab');
        $copied = $in && $out ? stream_copy_to_stream($in, $out) : false;
        $in && fclose($in);
        $out && fclose($out);
        if ($copied !== $len) {
            admin_upload_forget("$dir/$upload.pdf");
            admin_json(507, ['ok' => false, 'message' => 'The PDF could not be saved on the server (is the hosting full?).']);
        }
        $have += $len;
    } elseif ($offset + $len > $have) {
        // A part is missing: the page sends again from where the server is.
        admin_json(409, ['ok' => false, 'upload' => $upload, 'have' => $have, 'message' => 'A part of the PDF was lost; sending it again.']);
    }
    $done = $have >= $total;
    if ($done && !@rename($part, "$dir/$upload.pdf")) {
        admin_json(500, ['ok' => false, 'message' => 'The PDF could not be saved on the server.']);
    }
    admin_json(200, ['ok' => true, 'upload' => $upload, 'have' => $have, 'done' => $done]);
}

/* One AI step: the first sends the PDF (kept privately until the last step), each returns up to AI_BATCH questions. */
/*
 * The PDF of an AI request: uploaded now (it is kept in the private uploads folder for the next
 * batches and removed when the import ends), or the one uploaded before ("upload" id). Ends the
 * request with an error when there is none. Returns [path, upload id].
 */
function admin_pdf_upload() {
    $dir = admin_upload_dir();
    if (!$dir) {
        admin_json(500, ['ok' => false, 'message' => 'The private folder for uploads could not be created.']);
    }
    $upload = (string) ($_POST['upload'] ?? '');
    if (isset($_FILES['pdf'])) {
        $f = $_FILES['pdf'];
        if (in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $f['size'] > ADMIN_PDF_MAX_BYTES) {
            admin_json(400, ['ok' => false, 'message' => 'This PDF is too big to send in one piece (this server accepts ' .
                                                        ini_get('upload_max_filesize') . '). Reload the page and try again.']);
        }
        if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
            admin_json(400, ['ok' => false, 'message' => 'The PDF did not arrive. Please try again.']);
        }
        if (file_get_contents($f['tmp_name'], false, null, 0, 5) !== '%PDF-') {
            admin_json(400, ['ok' => false, 'message' => 'This file is not a PDF.']);
        }
        $upload = store_id(10);
        if (!move_uploaded_file($f['tmp_name'], "$dir/$upload.pdf")) {
            admin_json(500, ['ok' => false, 'message' => 'The PDF could not be saved on the server.']);
        }
    }
    $file = preg_match('/^[a-f0-9]{20}$/', $upload) ? "$dir/$upload.pdf" : '';
    if ($file === '' || !is_file($file)) {
        admin_json(400, ['ok' => false, 'message' => 'Please choose the PDF again.']);
    }
    session_write_close();      // the admin can keep using other pages while the AI reads
    return [$file, $upload];
}

/* Box 1, "Read with AI": copies the next batch of questions of the question paper PDF. */
function admin_ai_import($settings) {
    $exam = exam_get_visible($_POST['exam'] ?? 0);
    if (!$exam) {
        admin_json(404, ['ok' => false, 'message' => 'This exam no longer exists.']);
    }
    if (!ai_pdf_ready($settings)) {
        admin_json(400, ['ok' => false, 'message' => 'Reading a PDF needs a Google Gemini key (free), a Claude key or an OpenRouter key: add one in Settings → AI, or use “Read the questions (no AI)”.']);
    }
    list($file, $upload) = admin_pdf_upload();
    $later = !empty($_POST['answers_later']);
    $after = text_cut($_POST['after'] ?? '', 2000);
    list($items, $finished, $error, $wait, $ai, $uploading) = ai_extract_questions($settings, $file, $after, !$later);
    if ($error !== '' && $wait > 0) {
        // A free plan's per-minute limit (and the other AI could not help), or a big PDF still on its way
        // to Gemini: the page waits, then sends the same step again.
        admin_json(200, ['ok' => false, 'retry_after' => $wait, 'uploading' => $uploading, 'message' => $error, 'upload' => $upload]);
    }
    if ($error !== '') {
        admin_upload_forget($file);
        admin_json(502, ['ok' => false, 'message' => $error]);
    }
    $start = max(1, (int) ($_POST['start'] ?? 1));
    list($added, $problems) = exam_add_items($exam['id'], $items, $start, $later);
    $last = $items ? (string) end($items)['question'] : '';
    $finished = $finished || !$items;
    if ($finished) {
        admin_upload_forget($file);
    }
    admin_json(200, ['ok' => true, 'read' => count($items), 'added' => $added, 'problems' => $problems, 'ai' => $ai,
                     'finished' => $finished, 'upload' => $finished ? '' : $upload, 'after' => $last]);
}

const ADMIN_ANSWER_BATCH = 100;      // questions matched to the answer key per AI request

/* Box 2, "Add answers with AI": matches the answer key PDF to the next batch of the exam's questions. */
function admin_ai_answers($settings) {
    $exam = exam_get_visible($_POST['exam'] ?? 0);
    if (!$exam) {
        admin_json(404, ['ok' => false, 'message' => 'This exam no longer exists.']);
    }
    if (!$exam['questions']) {
        admin_json(400, ['ok' => false, 'message' => 'Add the questions first (box 1), then their answers.']);
    }
    if (!ai_pdf_ready($settings)) {
        admin_json(400, ['ok' => false, 'message' => 'Reading a PDF needs a Google Gemini key (free), a Claude key or an OpenRouter key: add one in Settings → AI, or use “Read the answers (no AI)”.']);
    }
    list($file, $upload) = admin_pdf_upload();
    $from = max(0, (int) ($_POST['from'] ?? 0));
    if (!empty($_POST['missing_only'])) {
        // Only the questions still waiting for an answer: skip ahead to the first of them.
        while ($from < count($exam['questions']) && $exam['questions'][$from]['answer'] !== null) {
            $from++;
        }
    }
    if ($from >= count($exam['questions'])) {
        admin_upload_forget($file);
        admin_json(200, ['ok' => true, 'changed' => 0, 'problems' => [], 'finished' => true, 'upload' => '', 'from' => $from, 'ai' => '']);
    }
    list($answers, $error, $wait, $ai, $uploading) = ai_extract_answers($settings, $file, $exam, $from, ADMIN_ANSWER_BATCH);
    if ($error !== '' && $wait > 0) {
        admin_json(200, ['ok' => false, 'retry_after' => $wait, 'uploading' => $uploading, 'message' => $error, 'upload' => $upload]);
    }
    if ($error !== '') {
        admin_upload_forget($file);
        admin_json(502, ['ok' => false, 'message' => $error]);
    }
    if (!empty($_POST['missing_only'])) {
        $answers = array_values(array_filter($answers, function ($a) use ($exam) { return $exam['questions'][$a[0] - 1]['answer'] === null; }));
    }
    list($changed, $problems) = $answers ? exam_set_answers($exam['id'], $answers) : [0, []];
    $next = $from + ADMIN_ANSWER_BATCH;
    $finished = $next >= count($exam['questions']);
    if ($finished) {
        admin_upload_forget($file);
    }
    admin_json(200, ['ok' => true, 'changed' => $changed, 'problems' => $problems, 'ai' => $ai, 'checked' => min($next, count($exam['questions'])),
                     'total' => count($exam['questions']), 'finished' => $finished, 'upload' => $finished ? '' : $upload, 'from' => $next]);
}

/* Box 2, "Read the answers (no AI)": the text of a typed answer key (read in the browser). */
function admin_text_answers() {
    $exam = exam_get_visible($_POST['exam'] ?? 0);
    if (!$exam) {
        admin_json(404, ['ok' => false, 'message' => 'This exam no longer exists.']);
    }
    $text = str_replace("\r", '', (string) ($_POST['text'] ?? ''));
    if (!$exam['questions'] || trim($text) === '' || strlen($text) > 3000000) {
        admin_json(400, ['ok' => false, 'message' => !$exam['questions'] ? 'Add the questions first (box 1), then their answers.'
                                                     : (trim($text) === '' ? 'There is no text to read.' : 'This answer key is too long.')]);
    }
    $key = exam_parse_answer_key($text);
    $places = exam_answer_places($exam, array_column($key, 0));
    $answers = [];
    $problems = [];
    foreach ($key as $k) {
        if (isset($places[$k[0]])) {
            $answers[] = [$places[$k[0]], $k[1], $k[2]];
        } else {
            $problems[] = [$k[0], 'no question with this number in the exam'];
        }
    }
    list($changed, $notSet) = $answers ? exam_set_answers($exam['id'], $answers) : [0, []];
    admin_json(200, ['ok' => $changed > 0, 'changed' => $changed, 'found' => count($key), 'problems' => array_merge($problems, $notSet),
                     'message' => $key ? '' : 'No answers were found. The answer key needs numbered answers, like “1. b  2. c  3. True” or “4) photosynthesis”.']);
}

/* Questions from the text of a question paper (pasted, or read from a PDF in the browser). */
function admin_text_import($ajax) {
    $exam = exam_get_visible($_POST['exam'] ?? 0);
    $text = str_replace("\r", '', (string) ($_POST['text'] ?? ''));
    if (!$exam) {
        $ajax ? admin_json(404, ['ok' => false, 'message' => 'This exam no longer exists.']) : admin_redirect(['view' => 'exams']);
    }
    if (trim($text) === '' || strlen($text) > 3000000) {
        $message = trim($text) === '' ? 'There is no text to read.' : 'This text is too long. Add the paper in parts.';
        $ajax ? admin_json(400, ['ok' => false, 'message' => $message]) : admin_flash($message);
        admin_redirect(['view' => 'exam', 'id' => $exam['id']]);
    }
    $later = !empty($_POST['answers_later']);
    list($items, $problems) = exam_parse_text($text, $later);
    list($added, $notAdded) = exam_add_items($exam['id'], $items, 1, $later);
    $problems = array_merge($problems, $notAdded);
    usort($problems, function ($a, $b) { return (int) $a[0] - (int) $b[0]; });
    $message = $added ? "$added question(s) added." : 'No questions were found. Each question needs a number (1. or Q1), ' .
               'its options (a) … (b) …, and its answer (“Answer: b”, or an answer key at the end).';
    if ($ajax) {
        admin_json(200, ['ok' => $added > 0, 'added' => $added, 'problems' => $problems, 'message' => $message]);
    }
    admin_flash(trim($message . ' ' . admin_problem_text($problems)));
    admin_redirect(['view' => 'exam', 'id' => $exam['id'], '#' => 'questions']);
}

/* A readable new password for a student who forgot theirs. */
function admin_new_student_password() {
    $chars = 'abcdefghjkmnpqrstuvwxyz23456789';
    $out = '';
    for ($i = 0; $i < 10; $i++) {
        $out .= $chars[random_int(0, strlen($chars) - 1)] . ($i === 4 ? '-' : '');
    }
    return $out;
}

/* Handles the exam actions of admin.php (signed in, form token checked). False when $action is not one of them. */
function admin_exams_post($action, $settings) {
    $id = (int) ($_POST['exam'] ?? 0);
    $toExam = ['view' => 'exam', 'id' => $id];
    switch ($action) {
        case 'exam_save':
            $exam = $id ? exam_get_visible($id) : exam_defaults();
            if (!$exam) {
                admin_redirect(['view' => 'exams']);
            }
            if (!$id) {       // Exam Vault: a new exam belongs to the person who makes it ('' = the main admin)
                $staff = $GLOBALS['admin_staff'] ?? null;
                $exam['owner'] = $staff ? strtolower((string) $staff['email']) : '';
            }
            list($exam, $problem) = admin_exam_fields($exam);
            if ($problem) {
                admin_flash($problem);
                admin_redirect($id ? $toExam : ['view' => 'exam']);
            }
            $saved = $id ? exam_change($id, function ($old) use ($exam) {
                return array_merge($old, array_diff_key($exam, ['questions' => 1, 'published' => 1, 'id' => 1, 'created' => 1, 'owner' => 1]));
            }) : exam_save($exam);
            admin_flash($saved ? ($id ? 'The exam was saved.' : 'The exam was created. Now add its questions below.')
                               : 'The exam could not be saved on the server.');
            admin_redirect($saved ? ['view' => 'exam', 'id' => $saved['id'], '#' => $id ? '' : 'add-questions'] : ['view' => 'exams']);
        case 'exam_publish':
            $open = !empty($_POST['open']);
            $why = '';
            exam_change($id, function ($exam) use ($open, &$why) {
                if ($open && !$exam['questions']) {
                    $why = 'Add questions before opening the exam.';
                    return null;
                }
                if ($open && ($missing = exam_missing_answers($exam))) {
                    $why = $missing . ' question(s) have no answer yet. Add the answer key PDF (box 2 under “Add questions”), ' .
                           'or edit or delete those questions, then open the exam.';
                    return null;
                }
                $exam['published'] = $open;
                return $exam;
            });
            if ($open && !$why && refund_exam_cancelled($id)) {
                refund_exam_uncancel($id);                 // open again: fees paid from now on are kept
                $why = 'The exam is open again (it is no longer cancelled): students see it on the Exams page.';
            }
            admin_flash($why ?: ($open ? 'The exam is open: students see it on the Exams page.' : 'The exam is closed: students no longer see it.'));
            admin_redirect($toExam);
        case 'exam_delete':
            $paidFees = count(refund_exam_orders($id, false));
            $refunded = '';
            if ($paidFees && refund_options($settings)['exam_cancel']) {
                $refunded = ' ' . refund_cancel_exam($settings, $id, 'The exam was removed.', false, admin_sender_name($settings));
            } elseif ($paidFees) {
                $refunded = ' ' . $paidFees . ' fee(s) were paid for it and not used: give them back in Shop → All orders (automatic refunds for deleted exams are off in Refunds & returns).';
            }
            exam_delete($id);
            admin_flash('The exam was deleted. Its results stay in Results.' . $refunded);
            admin_redirect(['view' => 'exams']);
        case 'exam_cancel':
            if (!exam_get_visible($id)) {
                admin_redirect(['view' => 'exams']);
            }
            admin_flash(refund_cancel_exam($settings, $id, (string) ($_POST['reason'] ?? ''), !empty($_POST['taken']), admin_sender_name($settings)));
            admin_redirect($toExam);
        case 'q_add':
        case 'q_save':
            $qid = (string) ($_POST['qid'] ?? '');
            list($q, $why) = exam_question_from_item(admin_question_item());
            if (!$q) {
                admin_flash('The question was not saved: ' . $why . '.');
                admin_redirect($toExam + ['#' => $action === 'q_add' ? 'add-questions' : 'questions']);
            }
            $ok = exam_change($id, function ($exam) use ($q, $qid, $action) {
                if ($action === 'q_add') {
                    if (count($exam['questions']) >= EXAM_MAX_QUESTIONS) {
                        return null;
                    }
                    $exam['questions'][] = $q;
                    return $exam;
                }
                foreach ($exam['questions'] as $i => $old) {
                    if ($old['id'] === $qid) {
                        $q['id'] = $qid;
                        $q['page'] = $old['page'] ?? '';
                        $exam['questions'][$i] = $q;
                        return $exam;
                    }
                }
                return null;
            });
            admin_flash($ok ? ($action === 'q_add' ? 'The question was added.' : 'The question was saved.') : 'The question could not be saved.');
            admin_redirect($toExam + ['#' => $action === 'q_add' ? 'add-questions' : 'questions']);
        case 'q_delete':
        case 'q_delete_all':
            $qid = (string) ($_POST['qid'] ?? '');
            exam_change($id, function ($exam) use ($qid, $action) {
                $exam['questions'] = $action === 'q_delete_all' ? [] : array_values(array_filter($exam['questions'],
                    function ($q) use ($qid) { return $q['id'] !== $qid; }));
                if (!$exam['questions']) {
                    $exam['published'] = false;
                }
                return $exam;
            });
            admin_flash($action === 'q_delete_all' ? 'All questions were deleted (the exam is closed until it has questions).' : 'The question was deleted.');
            admin_redirect($toExam + ['#' => 'questions']);
        case 'import_text':
            admin_text_import(!empty($_POST['ajax']));
            return true;
        case 'upload_chunk':
            admin_upload_chunk();
        case 'import_ai':
            admin_ai_import($settings);
        case 'answers_ai':
            admin_ai_answers($settings);
        case 'answers_text':
            admin_text_answers();
            return true;
        case 'result_delete':
            $done = result_delete((string) ($_POST['attempt'] ?? ''));
            admin_flash($done ? 'The result was deleted (the student may take the exam again).' : 'That result was already gone.');
            admin_redirect(['view' => 'results', 'exam' => (int) ($_POST['filter_exam'] ?? 0) ?: '']);
        case 'student_password':
            $email = strtolower(form_one_line($_POST['email'] ?? '', 254));
            if (!student_get($email)) {
                admin_flash('There is no account for ' . $email . '. The student can register on the website.');
            } else {
                $new = admin_new_student_password();
                student_set_password($email, $new);
                admin_flash("New password for $email: $new  – give it to the student; they can change it in “My account”.");
            }
            admin_redirect(['view' => 'registrations', 'q' => $email]);
        case 'save_ai':
            $provider = (string) ($_POST['provider'] ?? 'gemini');
            if ($provider === 'prefs') {
                $first = (string) ($_POST['ai_first'] ?? '');
                $settings['ai_first'] = isset(AI_NAMES[$first]) ? $first : 'gemini';
                $settings['ai_speed'] = in_array($_POST['ai_speed'] ?? '', ['fastest', 'careful'], true) ? $_POST['ai_speed'] : 'fast';
                $order = array_map(function ($p) use ($settings) { return ai_name($p, $settings); }, ai_preference($settings));
                admin_flash(tools_save_settings($settings) ? 'Saved. ' . (count($order) >= 2
                    ? $order[0] . ' is asked first; if it does not work, ' . implode(', then ', array_slice($order, 1)) . ' takes over.'
                    : 'Add two or more keys to have another AI take over when one does not work.')
                    : 'contact-settings.php could not be saved: check its permissions in cPanel → File Manager.');
                admin_redirect(['view' => 'settings', '#' => 'ai']);
            }
            if (in_array($provider, ['openrouter', 'free', 'custom'], true)) {
                admin_ai_save_oai($settings, $provider);
            }
            $field = $provider === 'claude' ? 'anthropic_key' : 'gemini_key';
            $key = trim((string) ($_POST[$field] ?? ''));
            if (!empty($_POST['remove'])) {
                unset($settings[$field]);
                if ($field === 'gemini_key') {
                    unset($settings['gemini_model']);
                }
            } elseif ($key === '' && isset($settings[$field])) {
                // only the model changed
            } elseif ($key === '' || !preg_match('/^[A-Za-z0-9_\-.]{20,300}$/', $key) || ($field === 'anthropic_key' && strpos($key, 'sk-ant-') !== 0)) {
                admin_flash($field === 'gemini_key' ? 'That does not look like a Gemini AI key (copy it from aistudio.google.com/apikey; it often starts with AIza).'
                                                    : 'That does not look like a Claude AI key (it starts with sk-ant-).');
                admin_redirect(['view' => 'settings', '#' => 'ai']);
            } else {
                $settings[$field] = $key;
                ai_health_set($provider === 'claude' ? 'claude' : 'gemini', 0);     // a new key: try it again at once
            }
            if ($field === 'gemini_key' && empty($_POST['remove'])) {
                $model = trim((string) ($_POST['gemini_model'] ?? ''));
                $model = preg_replace('#^models/#', '', $model);
                if ($model !== '' && !preg_match('/^[a-z0-9][a-z0-9.\-]{2,80}$/', $model)) {
                    admin_flash('The model name may only contain small letters, digits, dots and dashes, e.g. gemini-2.5-flash.');
                    admin_redirect(['view' => 'settings', '#' => 'ai']);
                }
                $settings['gemini_model'] = $model;
            }
            $order = array_map(function ($p) use ($settings) { return ai_name($p, $settings); }, ai_preference($settings));
            admin_flash(tools_save_settings($settings) ? (!empty($_POST['remove']) ? 'The ' . ($field === 'gemini_key' ? 'Gemini' : 'Claude') . ' key was removed.' : 'Saved.') .
                        ($order ? ' The AI works with ' . implode(', and if that does not work with ', $order) . '.' : '')
                        : 'contact-settings.php could not be saved: check its permissions in cPanel → File Manager.');
            admin_redirect(['view' => 'settings', '#' => 'ai']);
        case 'ai_models':                                // "Read the list of models again"
            $p = (string) ($_POST['provider'] ?? '');
            if (in_array($p, ['openrouter', 'free', 'custom'], true)) {
                list($models, $why) = oai_models($p, $settings, true);
                admin_flash($why !== '' ? 'The list of models could not be read: ' . $why
                    : count($models) . ' ' . ai_name($p, $settings) . ' models' . admin_ai_free_count($p, $models) . ' are in the list.');
            }
            admin_redirect(['view' => 'settings', '#' => 'ai-' . $p]);
    }
    return false;
}

/* Download all results (or one exam's) as a spreadsheet. */
function admin_results_download() {
    $exam = (int) ($_GET['exam'] ?? 0);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="results-' . ($exam ? "exam-$exam-" : '') . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, RESULT_HEADER, ',', '"', '\\');
    foreach (array_reverse(results_visible(results_all())) as $r) {   // a teacher: only their own exams' (Exam Vault)
        if (!$exam || (int) $r['Exam ID'] === $exam) {
            fputcsv($out, array_map('form_csv_safe', array_values($r)), ',', '"', '\\');
        }
    }
    exit;
}

/* ------------------------------------------- questions and answers: CSV and PDF ---- */

const QUESTIONS_CSV_HEADER = ['exam id', 'exam', 'number', 'type', 'question', 'a', 'b', 'c', 'd', 'e', 'f', 'answer', 'answer text',
                              'marks', 'level', 'topic', 'explanation', 'page'];

/* The exams to download: one ($id), or all of them (0). */
function admin_questions_exams($id) {
    return (int) $id > 0 ? array_filter([exam_get_visible((int) $id)]) : array_reverse(exams_visible(), true);   // Exam Vault: only theirs
}

/* The answer as words: "B) New Delhi", "True", "photosynthesis" ('' while it waits for its answer key). */
function admin_exam_answer_words($q) {
    if ($q['answer'] === null) {
        return '';
    }
    if ($q['type'] === 'mcq') {
        return chr(65 + (int) $q['answer']) . ') ' . exam_shown_text($q['options'][(int) $q['answer']] ?? '', true);
    }
    return $q['type'] === 'fill_blank' ? str_replace('|', ' / ', (string) $q['answer']) : admin_exam_answer_text($q);
}

/*
 * The questions and answers of one exam, or of all exams, as a spreadsheet (CSV in UTF-8, which Excel and Google
 * Sheets open with Bengali and Hindi letters right). Its columns are those the import page reads (question, a … f,
 * answer, type, marks, level, topic, explanation), so the sheet can be changed and imported again.
 */
function admin_questions_download($id) {
    $exams = admin_questions_exams($id);
    if (!$exams) {
        admin_flash('That exam is not there any more.');
        admin_redirect(['view' => 'exams']);
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="questions-' . ((int) $id > 0 ? 'exam-' . (int) $id : 'all-exams') . '-' . date('Y-m-d') . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, QUESTIONS_CSV_HEADER, ',', '"', '\\');
    foreach ($exams as $exam) {
        foreach ($exam['questions'] as $n => $q) {
            $options = $q['type'] === 'mcq' ? array_map(function ($o) { return exam_shown_text($o, true); }, $q['options']) : [];
            $row = [$exam['id'], $exam['title'], $n + 1, $q['type'], exam_shown_text($q['text'])];
            for ($i = 0; $i < 6; $i++) {
                $row[] = $options[$i] ?? '';
            }
            array_push($row, admin_exam_answer_text($q), admin_exam_answer_words($q), (int) $q['marks'], $q['level'] ?? '', $q['topic'] ?? '',
                       exam_question_explanation($q), $q['page'] ?? '');
            fputcsv($out, array_map(function ($v) { return form_csv_safe((string) $v); }, $row), ',', '"', '\\');
        }
    }
    exit;
}

/*
 * The questions and answers as a page to print or save as a PDF (the browser's "Save as PDF" keeps Bengali and
 * Hindi letters right): the answers after each question, or as an answer key at the end, or not at all.
 */
function admin_questions_print($id, $settings) {
    $exams = admin_questions_exams($id);
    if (!$exams) {
        admin_flash('That exam is not there any more.');
        admin_redirect(['view' => 'exams']);
    }
    $mode = in_array($_GET['answers'] ?? '', ['inline', 'key', 'none'], true) ? $_GET['answers'] : 'inline';
    $one = count($exams) === 1 ? reset($exams) : null;
    $title = ($one ? $one['title'] : 'All exams') . ' – questions' . ($mode === 'none' ? '' : ' and answers');
    $link = function ($m) use ($id) { return 'admin.php?print=questions&amp;exam=' . (int) $id . '&amp;answers=' . $m; };
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    ?><!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title><?= h($title) ?></title>
  <style>
    @page { size: A4; margin: 14mm 14mm 16mm; }
    body { font-family: "Noto Sans", "Noto Sans Bengali", "Nirmala UI", Vrinda, "Segoe UI", Arial, sans-serif; color: #111; margin: 0; background: #f3f4f8; line-height: 1.45; }
    .qp-bar { position: sticky; top: 0; background: #1d1f4f; color: #fff; padding: 10px 16px; display: flex; flex-wrap: wrap; gap: 8px 14px; align-items: center; font-size: 14px; z-index: 2; }
    .qp-bar a { color: #fff; }
    .qp-bar .on { font-weight: 700; text-decoration: none; border-bottom: 2px solid #ffb84d; }
    .qp-bar button { font: inherit; font-weight: 700; background: #ffb84d; color: #1d1f4f; border: 0; border-radius: 8px; padding: 8px 14px; cursor: pointer; }
    .qp-page { max-width: 190mm; margin: 18px auto; background: #fff; padding: 14mm; box-shadow: 0 4px 24px rgba(0, 0, 0, .12); }
    .qp-exam + .qp-exam { margin-top: 12mm; padding-top: 8mm; border-top: 2px solid #222; }
    h1 { font-size: 20px; margin: 0 0 4px; }
    .qp-meta { margin: 0 0 12px; color: #444; font-size: 13px; }
    ol.qp-list { padding-left: 26px; margin: 0; }
    ol.qp-list > li { margin: 0 0 12px; break-inside: avoid; page-break-inside: avoid; }
    .qp-q { white-space: pre-line; font-weight: 600; }
    .qp-marks { float: right; font-weight: 400; color: #555; font-size: 12px; margin-left: 8px; }
    ol.qp-opts { margin: 4px 0 0; padding-left: 26px; }
    .qp-ans { margin: 4px 0 0; color: #0b6b43; font-weight: 700; }
    .qp-ans.missing { color: #a33; }
    .qp-why { margin: 2px 0 0; color: #333; font-size: 13px; }
    .qp-blank { color: #666; }
    .qp-key { margin-top: 10mm; break-before: page; page-break-before: always; }
    .qp-key h2 { font-size: 17px; margin: 0 0 8px; }
    .qp-key ol { columns: 2; column-gap: 10mm; padding-left: 26px; font-size: 13px; }
    .qp-key li { break-inside: avoid; margin: 0 0 4px; }
    @media print { body { background: #fff; } .qp-bar { display: none; } .qp-page { box-shadow: none; margin: 0; padding: 0; max-width: none; } }
  </style>
</head>
<body class="qp"<?= !empty($_GET['auto']) ? ' data-print-auto' : '' ?>>
  <div class="qp-bar">
    <a href="<?= $one ? 'admin.php?view=exam&amp;id=' . (int) $one['id'] . '#questions' : 'admin.php?view=import_q' ?>">← Back</a>
    <button type="button" data-print>⬇ Save as PDF / Print</button>
    <span>In the print window choose <strong>Save as PDF</strong> as the printer.</span>
    <span>Answers: <a class="<?= $mode === 'inline' ? 'on' : '' ?>" href="<?= $link('inline') ?>">after each question</a> ·
      <a class="<?= $mode === 'key' ? 'on' : '' ?>" href="<?= $link('key') ?>">answer key at the end</a> ·
      <a class="<?= $mode === 'none' ? 'on' : '' ?>" href="<?= $link('none') ?>">questions only</a></span>
  </div>
  <main class="qp-page">
  <?php foreach ($exams as $exam): $marks = exam_total_marks($exam); ?>
    <section class="qp-exam">
      <h1><?= h($exam['title']) ?></h1>
      <p class="qp-meta"><?= h(implode(' · ', array_filter([exam_for_text($exam), count($exam['questions']) . ' questions',
          $marks ? $marks . ' marks' : '', (int) $exam['duration'] . ' minutes']))) ?></p>
      <?php if (!$exam['questions']): ?><p>No questions yet.</p><?php endif; ?>
      <ol class="qp-list">
      <?php foreach ($exam['questions'] as $q): $why = exam_question_explanation($q); ?>
        <li><div class="qp-q"><span class="qp-marks">[<?= (int) $q['marks'] ?> mark<?= $q['marks'] > 1 ? 's' : '' ?>]</span><?= h(exam_shown_text($q['text'])) ?></div>
          <?php if ($q['type'] === 'mcq'): ?><ol class="qp-opts" type="A"><?php foreach ($q['options'] as $o): ?><li><?= h(exam_shown_text($o, true)) ?></li><?php endforeach; ?></ol>
          <?php elseif ($q['type'] === 'true_false'): ?><p class="qp-blank">True / False</p>
          <?php else: ?><p class="qp-blank">Answer: ______________________</p><?php endif; ?>
          <?php if ($mode === 'inline'): ?>
          <p class="qp-ans<?= $q['answer'] === null ? ' missing' : '' ?>"><?= $q['answer'] === null ? 'Answer: waiting for the answer key' : '✅ Answer: ' . h(admin_exam_answer_words($q)) ?></p>
          <?php if ($why !== ''): ?><p class="qp-why">Explanation: <?= h($why) ?></p><?php endif; ?>
          <?php endif; ?></li>
      <?php endforeach; ?>
      </ol>
      <?php if ($mode === 'key' && $exam['questions']): ?>
      <section class="qp-key"><h2>Answer key – <?= h($exam['title']) ?></h2>
        <ol><?php foreach ($exam['questions'] as $q): ?><li><?= $q['answer'] === null ? '–' : h(admin_exam_answer_words($q)) ?></li><?php endforeach; ?></ol></section>
      <?php endif; ?>
    </section>
  <?php endforeach; ?>
  </main>
  <script src="assets/site.js?v=20271227"></script>
</body>
</html>
<?php
    exit;
}

/* -------------------------------------------------------------------- pages ---- */

function admin_exam_titles() {
    return [
        'exams' => ['Exams', 'Write exams, add their questions (by hand, from a question paper, or with AI from a PDF) and open them for students.'],
        'exam' => ['Exam', 'Its settings, its questions, and whether students can take it.'],
        'results' => ['Results', 'Every finished exam: score, marked answers and time taken. Newest first.'],
        'result' => ['Result', 'The student’s answers, marked.'],
    ];
}

function admin_exam_answer_text($q) {
    if ($q['answer'] === null) {
        return '';
    }
    if ($q['type'] === 'fill_blank') {
        return (string) $q['answer'];
    }
    if ($q['type'] === 'true_false') {
        return (int) $q['answer'] === 0 ? 'True' : 'False';
    }
    return chr(65 + (int) $q['answer']);
}

function admin_question_form($csrf, $examId, $q = null) {
    $qid = $q['id'] ?? '';
    $f = $qid ? 'e' . $qid : 'new';
    $type = $q['type'] ?? 'mcq';
    $options = $q && $q['type'] === 'mcq' ? implode("\n", $q['options']) : '';
    ?>
          <form method="post" action="admin.php" class="admin-question-form">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="exam" value="<?= (int) $examId ?>">
            <?php if ($qid): ?><input type="hidden" name="qid" value="<?= h($qid) ?>"><?php endif; ?>
            <div class="admin-form-row">
              <div class="field"><label for="<?= $f ?>-type">Type</label>
                <select id="<?= $f ?>-type" name="type"><?php foreach (EXAM_TYPES as $k => $label): ?>
                  <option value="<?= $k ?>"<?= $type === $k ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select></div>
              <div class="field"><label for="<?= $f ?>-marks">Marks</label>
                <input id="<?= $f ?>-marks" name="marks" type="number" min="1" max="10" value="<?= (int) ($q['marks'] ?? 1) ?>"></div>
              <div class="field"><label for="<?= $f ?>-level">Level</label>
                <select id="<?= $f ?>-level" name="level"><option value="">–</option><?php foreach (QUESTION_LEVELS as $k => $label): ?>
                  <option value="<?= $k ?>"<?= ($q['level'] ?? '') === $k ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select></div>
              <div class="field"><label for="<?= $f ?>-topic">Topic / question group</label>
                <input type="text" id="<?= $f ?>-topic" name="topic" maxlength="100" value="<?= h($q['topic'] ?? '') ?>" placeholder="Atoms" list="q-groups"></div>
            </div>
            <div class="field"><label for="<?= $f ?>-q">Question</label>
              <textarea id="<?= $f ?>-q" name="question" rows="2" required maxlength="2000"><?= h($q['text'] ?? '') ?></textarea></div>
            <div class="field"><label for="<?= $f ?>-o">Options (multiple choice: one per line, 2 to 6)</label>
              <textarea id="<?= $f ?>-o" name="options" rows="4" placeholder="Paris&#10;London&#10;Delhi&#10;Tokyo"><?= h($options) ?></textarea></div>
            <div class="field"><label for="<?= $f ?>-a">Correct answer</label>
              <input type="text" id="<?= $f ?>-a" name="answer" required maxlength="300" value="<?= h($q ? admin_exam_answer_text($q) : '') ?>"
                     placeholder="A, B, C… (or the option’s text) · True / False · the missing word">
              <span class="small muted">Fill in the blank: several accepted answers separated by | (for example: colour | color).</span></div>
            <div class="field"><label for="<?= $f ?>-x">Explanation shown with the result (optional)</label>
              <input type="text" id="<?= $f ?>-x" name="explanation" maxlength="1000" value="<?= h($q['explanation'] ?? '') ?>"></div>
            <button class="btn btn-primary btn-sm" name="action" value="<?= $qid ? 'q_save' : 'q_add' ?>"><?= $qid ? 'Save question' : 'Add question' ?></button>
          </form>
          <?php static $groupsShown = false; if (!$groupsShown): $groupsShown = true; ?>
          <datalist id="q-groups"><?php foreach (array_keys(question_groups()) as $g): ?><option value="<?= h($g) ?>"></option><?php endforeach; ?></datalist>
          <?php endif; ?>
<?php
}

function admin_exam_settings_form($csrf, $exam) {
    $id = (int) $exam['id'];
    $check = function ($key, $label) use ($exam) {
        echo '<div class="field field-check"><label><input type="checkbox" name="', $key, '" value="1"',
             $exam[$key] ? ' checked' : '', '> ', h($label), '</label></div>';
    };
    ?>
          <?php $lists = school_items(); ?>
          <datalist id="x-subjects"><?php foreach ($lists['subject'] as $v): ?><option value="<?= h($v) ?>"></option><?php endforeach; ?></datalist>
          <datalist id="x-classes"><?php foreach ($lists['class'] as $v): ?><option value="<?= h($v) ?>"></option><?php endforeach; ?></datalist>
          <form method="post" action="admin.php">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="exam" value="<?= $id ?>">
            <div class="field"><label for="x-title">Title</label>
              <input type="text" id="x-title" name="title" required maxlength="150" value="<?= h($exam['title']) ?>" placeholder="Class 9 Science – Unit Test 1"></div>
            <div class="admin-form-row">
              <div class="field"><label for="x-subject">Subject</label><input type="text" id="x-subject" name="subject" maxlength="80" value="<?= h($exam['subject']) ?>" placeholder="Science" list="x-subjects"></div>
              <div class="field"><label for="x-class">Class (optional)</label><input type="text" id="x-class" name="class_level" maxlength="20" value="<?= h($exam['class_level']) ?>" placeholder="9" list="x-classes"></div>
              <div class="field"><label for="x-board">Board (optional)</label><select id="x-board" name="board">
                <option value="">Every board</option><?php foreach (array_unique(array_merge(EXAM_BOARDS, $exam['board'] !== '' ? [$exam['board']] : [])) as $b): ?>
                <option<?= exam_same($b, $exam['board']) ? ' selected' : '' ?>><?= h($b) ?></option><?php endforeach; ?></select></div>
              <div class="field"><label for="x-duration">Time (minutes)</label><input id="x-duration" name="duration" type="number" min="1" max="600" required value="<?= (int) $exam['duration'] ?>"></div>
            </div>
            <div class="field"><label for="x-chapter">Chapter or topic (optional, shown on certificates)</label>
              <input type="text" id="x-chapter" name="chapter" maxlength="150" value="<?= h($exam['chapter']) ?>" placeholder="Chapter 3 – Atoms and Molecules"></div>
            <p class="small muted" style="margin-top:-6px">Students see the exams of their own board, class, subject and chapter (chosen when they register,
              and on the Exams page). Leave the board, class or chapter empty for an exam that is for all of them.</p>
            <div class="field"><label for="x-desc">Instructions for students (optional)</label>
              <?php $saved = instructions_all(); if ($saved): ?>
              <select class="admin-instruction-pick" data-fill="x-desc" aria-label="Use saved instructions">
                <option value="">Use saved instructions…</option><?php foreach ($saved as $ins): ?><option value="<?= h($ins['text']) ?>"><?= h($ins['title']) ?></option><?php endforeach; ?></select>
              <?php endif; ?>
              <textarea id="x-desc" name="description" rows="3" maxlength="1500"><?= h($exam['description']) ?></textarea>
              <span class="small muted">Write instructions once in <a href="admin.php?view=instructions">Online Exam → Instruction</a>.</span></div>
            <div class="admin-form-row">
              <div class="field"><label for="x-pass">Pass mark (%)</label><input id="x-pass" name="pass_percent" type="number" min="0" max="100" value="<?= (int) $exam['pass_percent'] ?>"></div>
              <div class="field"><label for="x-att">Attempts per student</label><input id="x-att" name="attempts" type="number" min="0" max="100" value="<?= (int) $exam['attempts'] ?>">
                <span class="small muted">0 = no limit</span></div>
              <div class="field"><label for="x-per">Questions per student</label><input id="x-per" name="per_attempt" type="number" min="0" max="<?= EXAM_MAX_QUESTIONS ?>" value="<?= (int) $exam['per_attempt'] ?>">
                <span class="small muted">0 = all; fewer = a random set each time</span></div>
              <div class="field"><label for="x-neg">Marks off per wrong answer</label><input id="x-neg" name="negative" type="number" min="0" max="10" step="0.25" value="<?= h(fmt_num($exam['negative'])) ?>"></div>
              <div class="field"><label for="x-fee">Fee for each attempt (₹)</label><input id="x-fee" name="fee" type="number" min="0" max="100000" step="0.01" value="<?= (int) ($exam['fee_paise'] ?? -1) >= 0 ? h(fmt_num($exam['fee_paise'] / 100)) : '' ?>" placeholder="<?= h(fmt_num(exam_site_fee_paise() / 100)) ?>">
                <span class="small muted">Empty = the site’s exam fee (<?= h(shop_rupees(exam_site_fee_paise())) ?>, <a href="admin.php?view=shop#payment">Payment Settings</a>); 0 = free</span></div>
            </div>
            <?php $check('shuffle', 'Shuffle the questions for each student'); $check('shuffle_options', 'Shuffle the options of each question');
                  $check('show_answers', 'Show the correct answers and explanations with the result');
                  $check('one_by_one', 'One question at a time: the student answers it and presses “Save & next”, or “Skip” (no going back)'); ?>
            <p class="small muted">A retest has the same questions as the student’s last attempt, in a new order: the first question goes to the end and every other one moves up one place.</p>
            <?php $groups = groups_all(); ?>
            <fieldset class="admin-fieldset" id="exam-groups">
              <legend>Who can take it</legend>
              <?php if (!$groups): ?>
                <p class="small muted" style="margin:0">Every signed-in student. To give an exam to some students only, make a
                  <a href="admin.php?view=school#groups">student group</a> first.</p>
              <?php else: ?>
                <p class="small muted" style="margin:0 0 8px">No tick: every signed-in student. With ticks: only the students in those groups.</p>
                <?php foreach ($groups as $g): ?>
                <div class="field field-check"><label><input type="checkbox" name="groups[]" value="<?= (int) $g['id'] ?>"<?= in_array((int) $g['id'], $exam['groups'] ?? [], true) ? ' checked' : '' ?>>
                  <?= h($g['name']) ?> <span class="small muted">(<?= count($g['members']) ?>)</span></label></div>
                <?php endforeach; ?>
              <?php endif; ?>
            </fieldset>
            <fieldset class="admin-fieldset" id="lock">
              <legend>Full-screen exam</legend>
              <p class="notice notice-info small">Every exam runs in full screen: the questions only show in full screen, the Back button
                is turned off until the student presses <strong>Finish exam</strong> (or the time is up), and leaving the exam
                (Esc, another tab, window or app) is counted.</p>
              <div class="field"><label for="x-lock">Send the exam by itself when the student has left it this many times</label>
                <input id="x-lock" name="lock_limit" type="number" min="0" max="20" value="<?= (int) $exam['lock_limit'] ?>" style="max-width:8em">
                <span class="small muted">0 = never send it, only count. With 3, the student is warned the 1st and 2nd time.</span></div>
              <p class="small muted">The page also blocks copying, right-click and printing. On a computer with Chrome or Edge, keys like Esc
                and Alt+Tab are held back too (holding Esc leaves). No website can stop a second phone or computer:
                every time out is listed with the result.</p>
            </fieldset>
            <button class="btn btn-primary" name="action" value="exam_save"><?= $id ? 'Save settings' : 'Create exam' ?></button>
          </form>
<?php
}

/* Draws the Exams / Exam / Results / Result pages. */
function admin_exams_render($view, $csrf, $settings, $q, $page) {
    if ($view === 'exams') {
        $exams = exams_visible();          // Exam Vault: a teacher sees only the exams they made
        $seesAll = exam_viewer() === null;
        $owners = $seesAll ? admin_vault_owner_choices() : [];
        $ownerFilter = $seesAll && isset($_GET['owner']) && is_string($_GET['owner']) ? strtolower(trim($_GET['owner'])) : null;
        if ($ownerFilter !== null) {
            $exams = array_filter($exams, function ($e) use ($ownerFilter) { return $e['owner'] === $ownerFilter; });
        }
        $shareLocks = function_exists('share_settings_all') ? share_settings_all() : [];   // exams the admin locked
        $counts = [];
        foreach (results_visible(results_all()) as $r) {
            $counts[(int) $r['Exam ID']] = ($counts[(int) $r['Exam ID']] ?? 0) + 1;
        }
        ?>
        <div class="admin-quick admin-section-first" style="margin-top:0"><a class="btn btn-primary" href="admin.php?view=exam">+ New exam</a>
          <a class="btn btn-ghost" href="admin.php?view=results">See results</a>
          <a class="btn btn-ghost" href="exams.html" target="_blank" rel="noopener">The Exams page students see</a>
          <a class="btn btn-ghost" href="admin.php?view=vault">🔐 Exam Vault</a>
          <?php $shareWaiting = function_exists('share_waiting_count') ? share_waiting_count() : 0; ?>
          <a class="btn btn-ghost" href="admin.php?view=shared">🤝 Shared exams<?= $shareWaiting ? ' <span class="tag tag-orange">' . (int) $shareWaiting . ' waiting</span>' : '' ?></a></div>
        <p class="small muted vault-note">🔐 <?= $seesAll ? 'Exam Vault: you see every exam. Each teacher sees only the exams they made.' : 'Exam Vault: these are your exams. Only you and the admin can open them.' ?>
          <?php if ($ownerFilter !== null): ?> Showing the exams of <strong><?= h($owners[$ownerFilter] ?? $ownerFilter) ?></strong> · <a href="admin.php?view=exams">all exams</a><?php endif; ?></p>
        <?php if (!$exams): ?>
          <div class="card"><h2>No exams yet</h2><p class="muted">Click <strong>New exam</strong>: give it a title and a time, then add
            its questions – type them, paste a question paper, or upload a PDF and let the AI copy the questions.
            When it is ready, click <strong>Open for students</strong>.</p></div>
        <?php else: ?>
        <div class="admin-table" tabindex="0"><table>
          <thead><tr><th>Exam</th><th>Questions</th><th>Time</th><th>Status</th><th>Results</th><th><span class="visually-hidden">Open</span></th></tr></thead>
          <tbody><?php foreach ($exams as $e): ?>
            <tr><td><strong><?= h($e['title']) ?></strong><br><span class="small muted"><?= h(exam_for_text($e)) ?> · <?= ($fee = exam_fee_paise($e, $settings)) > 0 ? h(shop_rupees($fee)) . ' each attempt' : 'free' ?></span>
              <?php if ($seesAll): ?><br><span class="tag vault-tag">👤 <?= h($e['owner'] === '' ? 'Main admin' : (isset($owners[$e['owner']]) ? preg_replace('/ \(.*$/', '', $owners[$e['owner']]) : $e['owner'])) ?></span><?php endif; ?>
              <?php if (!empty($shareLocks[$e['id']]['locked'])): ?><span class="tag tag-red">🔒 Locked</span><?php endif; ?></td>
              <td><?= count($e['questions']) ?><?= $e['per_attempt'] > 0 ? ' <span class="small muted">(' . (int) $e['per_attempt'] . ' each)</span>' : '' ?></td>
              <td class="nowrap"><?= (int) $e['duration'] ?> min</td>
              <td><?= $e['published'] ? '<span class="tag tag-green">Open</span>' : '<span class="tag tag-orange">Draft</span>' ?></td>
              <td><?php if (!empty($counts[$e['id']])): ?><a href="admin.php?view=results&amp;exam=<?= (int) $e['id'] ?>"><?= $counts[$e['id']] ?></a><?php else: ?>0<?php endif; ?></td>
              <td class="admin-actions"><a class="btn btn-primary btn-sm" href="admin.php?view=exam&amp;id=<?= (int) $e['id'] ?>">Open</a></td></tr>
          <?php endforeach; ?></tbody>
        </table></div>
        <?php endif; ?>
        <div class="card admin-section" id="grades">
          <h2>Marking: grades and levels</h2>
          <p class="muted small">Every result gets a grade from its percentage, shown to the student and in Results and Reports.
            Each question has its own marks (1 to 10), a level (Easy, Medium, Hard) and a topic; <strong>Marks by level</strong> in an
            exam gives each level its marks (set them in <a href="admin.php?view=qlevels">Question Level</a>). Wrong answers can take marks off (exam settings).</p>
          <form method="post" action="admin.php" class="admin-add-row">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <div class="field" style="flex:1"><label for="grade-scale">Grades (grade and the lowest percentage, highest first)</label>
              <input type="text" id="grade-scale" name="grade_scale" maxlength="300" value="<?= h($settings['grade_scale'] ?? '' ?: GRADE_DEFAULT) ?>" placeholder="<?= h(GRADE_DEFAULT) ?>"></div>
            <button class="btn btn-primary btn-sm" name="action" value="save_grades">Save grades</button>
          </form>
          <p class="small muted" style="margin:8px 0 0">Now: <?= h(implode(' · ', array_map(function ($g) { return $g[0] . ' ≥ ' . fmt_num($g[1]) . '%'; }, grade_scale($settings)))) ?></p>
        </div>
        <?php
        return;
    }

    if ($view === 'exam') {
        $exam = isset($_GET['id']) ? exam_get_visible($_GET['id']) : exam_defaults();   // Exam Vault: only theirs
        if (!$exam) {
            echo '<div class="card"><p>This exam no longer exists. <a href="admin.php?view=exams">All exams</a></p></div>';
            return;
        }
        $id = (int) $exam['id'];
        if (!$id): ?>
        <p><a href="admin.php?view=exams">← All exams</a></p>
        <div class="card"><h2>New exam</h2><?php admin_exam_settings_form($csrf, $exam); ?></div>
        <?php return; endif;
        $hasKey = (bool) ai_pdf_ready($settings);
        $missing = exam_missing_answers($exam);
        $results = count(array_filter(results_all(), function ($r) use ($id) { return (int) $r['Exam ID'] === $id; }));
        ?>
        <p><a href="admin.php?view=exams">← All exams</a></p>
        <h2 style="font-size:1.6rem"><?= h($exam['title']) ?></h2>
        <?php admin_vault_owner_box($exam, $csrf); ?>
        <?php if (function_exists('admin_share_box')) { admin_share_box($exam, $csrf); } ?>
        <div class="grid grid-2">
          <div class="card"><h2>Settings</h2><?php admin_exam_settings_form($csrf, $exam); ?></div>
          <div>
            <div class="card">
              <h2>Students</h2>
              <p><?= $exam['published'] ? '<span class="tag tag-green">Open</span> Students see this exam on the Exams page.'
                                        : '<span class="tag tag-orange">Draft</span> Students cannot see this exam yet.' ?></p>
              <p class="muted small"><?= count($exam['questions']) ?> question(s)<?= ($m = exam_total_marks($exam)) ? ', ' . $m . ' marks' : '' ?><?= $missing ? ' (' . $missing . ' still need an answer)' : '' ?> ·
                <?= (int) $exam['duration'] ?> minutes · <a href="admin.php?view=results&amp;exam=<?= $id ?>"><?= $results ?> result(s)</a></p>
              <form method="post" action="admin.php" class="btn-row">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="exam" value="<?= $id ?>">
                <input type="hidden" name="open" value="<?= $exam['published'] ? '' : '1' ?>">
                <button class="btn <?= $exam['published'] ? 'btn-ghost' : 'btn-primary' ?>" name="action" value="exam_publish"><?= $exam['published'] ? 'Close the exam' : 'Open for students' ?></button>
                <?php if ($exam['published']): ?><a class="btn btn-ghost" href="exam.php?id=<?= $id ?>" target="_blank" rel="noopener">See it as a student</a><?php endif; ?>
              </form>
              <?php if ($exam['published']): ?><p class="small muted" style="margin:12px 0 0">Link for students: <code><?= h('https://' . form_site_host()[0] . '/exam.php?id=' . $id) ?></code></p><?php endif; ?>
            </div>
            <?php $cancelled = refund_exam_cancelled($id); $feesPaid = count(refund_exam_orders($id, false)); ?>
            <div class="card" style="margin-top:24px" id="cancel">
              <h2>Cancel the exam</h2>
              <?php if ($cancelled): ?>
              <p class="notice admin-error small">Cancelled on <?= h(substr((string) ($cancelled['at'] ?? ''), 0, 16)) ?><?= ($cancelled['reason'] ?? '') !== '' ? ': ' . h($cancelled['reason']) : '' ?>.
                Every fee paid for it is given back by itself. Opening the exam again ends the cancellation.</p>
              <?php elseif (admin_can('owner')): ?>
              <p class="small muted">Closes the exam and gives back every fee paid for it and not used yet (<?= (int) $feesPaid ?> now), by itself: online payments to the bank,
                others to the wallet (Shop → Refunds & returns says where). Fees paid later are given back too. Students are emailed.</p>
              <form method="post" action="admin.php" data-confirm="Cancel “<?= h($exam['title']) ?>” and give back the fees paid for it? This cannot be undone.">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="exam" value="<?= $id ?>">
                <div class="field"><label for="ex-cancel-why">Why (the students read it)</label>
                  <input id="ex-cancel-why" name="reason" type="text" maxlength="300" placeholder="For example: the exam is moved to next month"></div>
                <div class="field field-check"><label><input type="checkbox" name="taken" value="1"> Also give back the fees of students who already took it</label></div>
                <button class="btn btn-ghost admin-danger" name="action" value="exam_cancel">Cancel the exam and refund the fees</button>
              </form>
              <?php else: ?><p class="small muted">Only the website owner can cancel an exam with its fees.</p><?php endif; ?>
            </div>
            <div class="card" style="margin-top:24px">
              <h2>Delete</h2>
              <form method="post" action="admin.php" data-confirm="Delete the exam “<?= h($exam['title']) ?>” and its questions? Results stay. This cannot be undone.">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="exam" value="<?= $id ?>">
                <button class="btn btn-ghost admin-danger" name="action" value="exam_delete">Delete this exam</button>
              </form>
            </div>
          </div>
        </div>

        <div class="admin-section" id="add-questions">
          <h2>Add questions</h2>
          <div class="grid grid-2">
            <div class="card" data-pdf-import="questions" data-max-bytes="<?= ADMIN_PDF_MAX_BYTES ?>" data-chunk-bytes="<?= admin_chunk_bytes() ?>">
              <h3>1️⃣ Question paper PDF</h3>
              <p class="muted small">A question paper, worksheet or question bank. <strong>Read with AI</strong> copies every
                question with its options (also from scanned papers). <strong>Read the questions</strong> works without AI for typed PDFs.</p>
              <form>
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="exam" value="<?= $id ?>">
                <div class="field"><label for="pdf-file">Question paper (PDF, up to 2 GB)</label><input id="pdf-file" type="file" name="pdf" accept="application/pdf,.pdf" required></div>
                <div class="field field-check"><label><input type="checkbox" name="answers_later" value="1">
                  The answers are in a separate answer key PDF (box 2): copy only the questions – faster</label></div>
                <p class="btn-row">
                  <?php if ($hasKey): ?><button class="btn btn-primary" type="submit" data-mode="ai">✨ Read with AI</button><?php endif; ?>
                  <button class="btn <?= $hasKey ? 'btn-ghost' : 'btn-primary' ?>" type="<?= $hasKey ? 'button' : 'submit' ?>" data-mode="text">Read the questions (no AI)</button>
                </p>
                <?php if (!$hasKey): ?><p class="small muted">To read with AI, add a free Google Gemini AI key (or a Claude or OpenRouter key) in <a href="admin.php?view=settings#ai">Settings → AI</a>.</p><?php endif; ?>
              </form>
              <p class="notice notice-info admin-progress" data-import-status role="status" hidden style="margin:12px 0 0"></p>
              <p class="small muted" style="margin:12px 0 0">Without the tick, the AI takes the answers from the paper, or works
                them out when it has none. New questions are added to the end of the list below. A big PDF is uploaded in
                parts (keep the page open); Claude reads PDFs up to 20 MB, Gemini up to 2 GB, and a PDF split by chapter is read faster.</p>
            </div>
            <div class="card" data-pdf-import="answers" data-max-bytes="<?= ADMIN_PDF_MAX_BYTES ?>" data-chunk-bytes="<?= admin_chunk_bytes() ?>">
              <h3>2️⃣ Answer key PDF</h3>
              <p class="muted small">The answers to the questions already in this exam (<?= count($exam['questions']) ?>), from an answer key
                or a solved paper. They are matched by the question numbers of the paper<?= $hasKey ? ' (the AI also checks the wording)' : '' ?>,
                and replace the answers the questions have.</p>
              <form>
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="exam" value="<?= $id ?>">
                <div class="field"><label for="answer-file">Answer key (PDF, up to 2 GB)</label><input id="answer-file" type="file" name="pdf" accept="application/pdf,.pdf" required></div>
                <div class="field field-check"><label><input type="checkbox" name="missing_only" value="1"<?= $missing ? ' checked' : '' ?>>
                  Only questions still waiting for an answer<?= $missing ? ' (' . $missing . ')' : '' ?></label></div>
                <p class="btn-row">
                  <?php if ($hasKey): ?><button class="btn btn-primary" type="submit" data-mode="ai"<?= $exam['questions'] ? '' : ' disabled' ?>>✨ Add answers with AI</button><?php endif; ?>
                  <button class="btn <?= $hasKey ? 'btn-ghost' : 'btn-primary' ?>" type="<?= $hasKey ? 'button' : 'submit' ?>" data-mode="text"<?= $exam['questions'] ? '' : ' disabled' ?>>Read the answers (no AI)</button>
                </p>
                <?php if (!$exam['questions']): ?><p class="small muted">Add the questions first (box 1).</p><?php endif; ?>
              </form>
              <p class="notice notice-info admin-progress" data-import-status role="status" hidden style="margin:12px 0 0"></p>
              <p class="small muted" style="margin:12px 0 0">“Read the answers” (no AI) reads typed keys such as “1. b  2. c  3. True” or
                “4) photosynthesis”, one per line or several on a line.</p>
            </div>
          </div>
          <div class="grid grid-2" style="margin-top:24px">
            <div class="card">
              <h3>📋 Paste a question paper</h3>
              <form method="post" action="admin.php">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="exam" value="<?= $id ?>">
                <div class="field"><label for="paste" class="visually-hidden">Questions</label>
                  <textarea id="paste" name="text" class="admin-paste" required placeholder="1. What is the capital of India?
(a) Mumbai (b) New Delhi (c) Kolkata (d) Chennai
Answer: b

2. The Sun is a star. (True/False)
Ans: True

3. Water boils at ____ degrees Celsius.
Answer: 100"></textarea></div>
                <button class="btn btn-primary btn-sm" name="action" value="import_text">Add these questions</button>
                <p class="small muted" style="margin:10px 0 0">Number each question. Answers can follow each question
                  (“Answer: b”) or be in an answer key at the end (“Answers: 1. b 2. True 3. 100”).</p>
              </form>
            </div>
            <details class="card">
              <summary><strong>✏️ Type one question</strong></summary>
              <div style="margin-top:14px"><?php admin_question_form($csrf, $id); ?></div>
            </details>
          </div>
        </div>

        <div class="admin-section" id="questions">
          <div class="admin-head"><h2>Questions (<?= count($exam['questions']) ?>)</h2>
            <?php if ($exam['questions']): ?>
            <?php $levels = array_count_values(array_filter(array_map(function ($x) { return $x['level'] ?? ''; }, $exam['questions']), 'strlen')); ?>
            <?php if ($levels): ?>
            <?php $lm = level_marks($settings); ?>
            <form method="post" action="admin.php" data-confirm="Give each question with a level its marks by level: Easy <?= (int) $lm['easy'] ?>, Medium <?= (int) $lm['medium'] ?>, Hard <?= (int) $lm['hard'] ?>?">
              <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="exam" value="<?= $id ?>">
              <button class="btn btn-ghost btn-sm" name="action" value="q_marks_by_level" title="<?= h(implode(', ', array_map(function ($k, $n) { return QUESTION_LEVELS[$k] . ': ' . $n; }, array_keys($levels), $levels))) ?>">⚖️ Marks by level</button></form>
            <?php endif; ?>
            <a class="btn btn-ghost btn-sm" href="admin.php?download=questions&amp;exam=<?= $id ?>" title="The questions and answers as a spreadsheet: open it in Excel or Google Sheets, or import it again">⬇ CSV</a>
            <a class="btn btn-ghost btn-sm" href="admin.php?print=questions&amp;exam=<?= $id ?>&amp;auto=1" target="_blank" rel="noopener" title="The questions and answers as a PDF (in the print window choose Save as PDF)">⬇ PDF</a>
            <form method="post" action="admin.php" data-confirm="Delete all <?= count($exam['questions']) ?> questions of this exam? This cannot be undone.">
              <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="exam" value="<?= $id ?>">
              <button class="btn btn-ghost btn-sm admin-danger" name="action" value="q_delete_all">Delete all</button></form>
            <?php endif; ?></div>
          <?php if (!$exam['questions']): ?><p class="muted">No questions yet. Add them above.</p><?php endif; ?>
          <?php if ($missing): ?><p class="notice admin-error"><?= $missing ?> question(s) still need an answer (marked below):
            add the answer key PDF in box 2 above, or edit them. Students do not get these questions until then.</p><?php endif; ?>
          <?php foreach ($exam['questions'] as $n => $qq): ?>
          <div class="admin-q<?= $qq['answer'] === null ? ' admin-q-missing' : '' ?>">
            <div class="q-head"><span class="q-num"><?= $n + 1 ?>.</span>
              <span><span class="tag"><?= h(EXAM_TYPES[$qq['type']] ?? $qq['type']) ?></span>
                <span class="tag"><?= (int) $qq['marks'] ?> mark<?= $qq['marks'] > 1 ? 's' : '' ?></span>
                <?php if (($qq['level'] ?? '') !== ''): ?><span class="tag tag-level-<?= h($qq['level']) ?>"><?= h(QUESTION_LEVELS[$qq['level']] ?? $qq['level']) ?></span><?php endif; ?>
                <?php if (($qq['topic'] ?? '') !== ''): ?><span class="tag tag-topic"><?= h($qq['topic']) ?></span><?php endif; ?>
                <?php if (($qq['page'] ?? '') !== ''): ?><span class="small muted"><?= h($qq['page']) ?></span><?php endif; ?>
                <?php if ($qq['answer'] === null): ?><span class="tag tag-red">Answer missing</span><?php endif; ?></span></div>
            <p class="q-text" style="margin-bottom:4px"><?= nl2br(h(exam_shown_text($qq['text']))) ?></p>
            <?php if ($qq['type'] === 'fill_blank'): ?>
              <p class="<?= $qq['answer'] === null ? 'muted' : 'is-answer' ?>" style="margin:0">Answer: <?= $qq['answer'] === null ? '–' : h(str_replace('|', ' / ', $qq['answer'])) ?></p>
            <?php else: ?>
              <ol type="<?= $qq['type'] === 'mcq' ? 'A' : '1' ?>"><?php foreach ($qq['options'] as $i => $o): ?>
                <?php $right = $qq['answer'] !== null && (int) $i === (int) $qq['answer']; ?>
                <li<?= $right ? ' class="is-answer"' : '' ?>><?= h(exam_shown_text($o, true)) ?><?= $right ? ' <span aria-label="the right answer">✓</span>' : '' ?></li>
              <?php endforeach; ?></ol>
            <?php endif; ?>
            <?php if (($why = exam_question_explanation($qq)) !== ''): ?><p class="small muted" style="margin:0"><?= h($why) ?></p><?php endif; ?>
            <details><summary class="small">Edit or delete</summary>
              <?php admin_question_form($csrf, $id, $qq); ?>
              <form method="post" action="admin.php" style="margin-top:10px" data-confirm="Delete question <?= $n + 1 ?>?">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="exam" value="<?= $id ?>">
                <input type="hidden" name="qid" value="<?= h($qq['id']) ?>">
                <button class="btn btn-ghost btn-sm admin-danger" name="action" value="q_delete">Delete question</button></form>
            </details>
          </div>
          <?php endforeach; ?>
        </div>
        <?php
        return;
    }

    if ($view === 'result') {
        $attempt = attempt_get($_GET['id'] ?? '');
        if ($attempt && !exam_visible((int) $attempt['exam_id'])) {
            $attempt = null;               // Exam Vault: a result of someone else's exam
        }
        if (!$attempt || $attempt['status'] === 'open') {
            echo '<div class="card"><p>This result is not available. <a href="admin.php?view=results">All results</a></p></div>';
            return;
        }
        $taken = max(0, $attempt['submitted'] - $attempt['started']);
        ?>
        <p><a href="admin.php?view=results&amp;exam=<?= (int) $attempt['exam_id'] ?>">← Results of this exam</a></p>
        <div class="card">
          <h2><?= h($attempt['name']) ?> – <?= h($attempt['exam_title']) ?></h2>
          <p><a href="mailto:<?= h($attempt['email']) ?>"><?= h($attempt['email']) ?></a> · submitted <?= h(date('d M Y, H:i', $attempt['submitted'])) ?>
            · time taken <?= intdiv($taken, 60) ?> min <?= $taken % 60 ?> s<?= $attempt['note'] !== '' ? ' · ' . h($attempt['note']) : '' ?>
            · <a href="admin.php?view=timing_one&amp;id=<?= h($attempt['id']) ?>">⏱️ Time per question</a></p>
          <p><strong><?= fmt_num($attempt['score']) ?> / <?= (int) $attempt['total'] ?></strong> (<?= fmt_num($attempt['percent']) ?>%)
            <span class="tag <?= $attempt['passed'] ? 'tag-green' : 'tag-red' ?>"><?= $attempt['passed'] ? 'Passed' : 'Not passed' ?></span>
            · <?= (int) $attempt['correct'] ?> correct, <?= (int) $attempt['wrong'] ?> wrong, <?= (int) $attempt['unanswered'] ?> not answered</p>
        </div>
        <?php if (!empty($attempt['lock'])): $times = attempt_lock_log($attempt); ?>
        <div class="card admin-section">
          <h3 style="margin-top:0">Full screen</h3>
          <p><?= $attempt['leaves'] ? 'Left the exam <strong>' . (int) $attempt['leaves'] . ' time' . ($attempt['leaves'] == 1 ? '' : 's') . '</strong>'
                                       . ($attempt['lock_limit'] ? ' (sent by itself at ' . (int) $attempt['lock_limit'] . ')' : '') . '.'
                                    : 'Stayed in full screen for the whole exam.' ?></p>
          <?php if ($times): ?><ul class="small muted"><?php foreach ($times as list($t, $what)): ?>
            <li><?= h(date('H:i:s', $t)) ?> – <?= h($what) ?></li><?php endforeach; ?></ul><?php endif; ?>
        </div>
        <?php endif; ?>
        <div class="admin-section"><?php render_review($attempt, true); ?></div>
        <?php
        return;
    }

    // Results
    $examId = (int) ($_GET['exam'] ?? 0);
    $exams = exams_visible();             // Exam Vault: a teacher sees only their own exams' results
    $all = results_visible(results_all());
    $rows = array_values(array_filter($all, function ($r) use ($examId, $q) {
        return (!$examId || (int) $r['Exam ID'] === $examId)
            && ($q === '' || stripos($r['Name'] . ' ' . $r['Email'] . ' ' . $r['Exam'], $q) !== false);
    }));
    $passed = count(array_filter($rows, function ($r) { return $r['Result'] === 'Passed'; }));
    $average = $rows ? array_sum(array_map(function ($r) { return (float) $r['Percent']; }, $rows)) / count($rows) : 0;
    $shown = array_slice($rows, (min($page, max(1, (int) ceil(count($rows) / ADMIN_PER_PAGE))) - 1) * ADMIN_PER_PAGE, ADMIN_PER_PAGE);
    $certs = cert_codes_by_attempt();
    ?>
        <form class="admin-filter" method="get" action="admin.php" role="search">
          <input type="hidden" name="view" value="results">
          <label class="visually-hidden" for="r-exam">Exam</label>
          <select id="r-exam" name="exam"><option value="">All exams</option>
            <?php foreach ($exams as $e): ?><option value="<?= (int) $e['id'] ?>"<?= $examId === (int) $e['id'] ? ' selected' : '' ?>><?= h($e['title']) ?></option><?php endforeach; ?></select>
          <label class="visually-hidden" for="q">Search</label>
          <input type="search" id="q" name="q" value="<?= h($q) ?>" placeholder="Search student name or email…">
          <button class="btn btn-primary btn-sm" type="submit">Show</button>
          <a class="btn btn-ghost btn-sm admin-download" href="admin.php?download=results<?= $examId ? '&amp;exam=' . $examId : '' ?>">Download (CSV)</a>
          <a class="btn btn-ghost btn-sm" href="admin.php?view=timing<?= $examId ? '&amp;exam=' . $examId : '' ?>">⏱️ Exam timing</a>
        </form>
        <div class="grid grid-3 admin-stats" style="margin-bottom:20px">
          <div class="card stat"><span class="admin-num"><?= count($rows) ?></span>Results</div>
          <div class="card stat"><span class="admin-num"><?= $passed ?></span>Passed</div>
          <div class="card stat"><span class="admin-num"><?= $rows ? fmt_num(round($average, 1)) . '%' : '–' ?></span>Average score</div>
        </div>
        <?php if (!$rows): ?>
          <div class="card"><p class="muted" style="margin:0"><?= $all ? 'Nothing matches.' : 'No results yet. They appear here the moment a student submits an exam.' ?></p></div>
        <?php else: ?>
        <div class="admin-table" tabindex="0"><table>
          <thead><tr><th>Date</th><th>Student</th><th>Exam</th><th>Score</th><th>Grade</th><th>Result</th><th>Time</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
          <tbody><?php foreach ($shown as $r): ?>
            <tr><td class="nowrap"><?= h($r['Date']) ?></td>
              <td><strong><?= h($r['Name']) ?></strong><br><a href="mailto:<?= h($r['Email']) ?>"><?= h($r['Email']) ?></a></td>
              <td><?= h($r['Exam']) ?></td>
              <td class="nowrap"><?= h($r['Score']) ?> / <?= h($r['Out of']) ?><br><span class="small muted"><?= h($r['Percent']) ?>%</span></td>
              <td><strong class="admin-grade"><?= h(grade_for((float) $r['Percent'], $settings)) ?></strong></td>
              <td><span class="tag <?= $r['Result'] === 'Passed' ? 'tag-green' : 'tag-red' ?>"><?= h($r['Result']) ?></span>
                <?php if ($r['Note'] !== ''): ?><br><span class="small muted"><?= h($r['Note']) ?></span><?php endif; ?></td>
              <td class="nowrap small"><?= h($r['Time taken']) ?></td>
              <td class="admin-actions"><a class="btn btn-primary btn-sm" href="admin.php?view=result&amp;id=<?= h($r['Attempt']) ?>">Answers</a>
                <?php if (isset($certs[$r['Attempt']])): ?><a class="btn btn-ghost btn-sm" href="certificate.php?code=<?= h($certs[$r['Attempt']]) ?>" target="_blank" rel="noopener">🏅 Certificate</a>
                <?php elseif ($r['Result'] === 'Passed'): ?><form method="post" action="admin.php">
                  <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="attempt" value="<?= h($r['Attempt']) ?>">
                  <input type="hidden" name="send_email" value="1">
                  <button class="btn btn-ghost btn-sm" name="action" value="cert_from_result" data-busy="Making…" title="Make a certificate and email its link to the student">🏅 Certificate</button></form><?php endif; ?>
                <form method="post" action="admin.php" data-confirm="Delete this result of <?= h($r['Name']) ?>? They can then take the exam again.">
                  <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="attempt" value="<?= h($r['Attempt']) ?>">
                  <input type="hidden" name="filter_exam" value="<?= $examId ?: '' ?>">
                  <button class="btn btn-ghost btn-sm admin-danger" name="action" value="result_delete">Delete</button></form></td></tr>
          <?php endforeach; ?></tbody>
        </table></div>
        <?php endif; ?>
        <?= admin_pages(count($rows), $page, ['view' => 'results', 'exam' => $examId ?: '', 'q' => $q]) ?>
<?php
}

/* " (12 free)" for OpenRouter's model list, else ''. */
function admin_ai_free_count($p, $models) {
    if ($p !== 'openrouter') {
        return '';
    }
    return ' (' . count(array_filter($models, function ($m) { return $m['free']; })) . ' free)';
}

/* Saves (or removes) the OpenRouter, free AI or other AI key, service, address and model. Redirects. */
function admin_ai_save_oai($settings, $p) {
    $back = ['view' => 'settings', '#' => 'ai-' . $p];
    $fields = ['openrouter' => ['openrouter_key', 'openrouter_model'], 'free' => ['free_key', 'free_model', 'free_service'],
               'custom' => ['custom_key', 'custom_model', 'custom_service', 'custom_url', 'custom_name']][$p];
    if (!empty($_POST['remove'])) {
        $name = ai_name($p, $settings);
        foreach ($fields as $f) {
            unset($settings[$f]);
        }
        $file = oai_models_file($p);
        if ($file && is_file($file)) {
            @unlink($file);
        }
        ai_health_set($p, 0);
        admin_flash(tools_save_settings($settings) ? "The $name key was removed." : 'contact-settings.php could not be saved: check its permissions in cPanel → File Manager.');
        admin_redirect($back);
    }
    $before = ai_keys($settings)[$p] ?? '';
    $beforeBase = oai_base($p, $settings);
    if ($p === 'free') {
        $service = (string) ($_POST['free_service'] ?? '');
        if (!isset(AI_FREE_SERVICES[$service])) {
            admin_flash('Choose the free AI service the key is from.');
            admin_redirect($back);
        }
        $settings['free_service'] = $service;
    } elseif ($p === 'custom') {
        $service = (string) ($_POST['custom_service'] ?? '');
        if (!isset(AI_OTHER_SERVICES[$service])) {
            admin_flash('Choose the AI service the key is from.');
            admin_redirect($back);
        }
        $settings['custom_service'] = $service;
        $url = trim((string) ($_POST['custom_url'] ?? ''));
        if ($service === 'url') {
            if (!oai_url_ok($url)) {
                admin_flash('Type the service’s API address, starting with https:// (for example https://api.example.com/v1).');
                admin_redirect($back);
            }
            $settings['custom_url'] = rtrim($url, '/');
            $settings['custom_name'] = form_one_line($_POST['custom_name'] ?? '', 40);
        } else {
            unset($settings['custom_url'], $settings['custom_name']);
        }
    }
    $key = trim((string) ($_POST[$p . '_key'] ?? ''));
    if ($key !== '') {
        if (!preg_match('/^[A-Za-z0-9_\-.:]{16,400}$/', $key)) {
            admin_flash('That does not look like an AI key: copy the whole key (letters, digits and - _ . only).');
            admin_redirect($back);
        }
        $settings[$p . '_key'] = $key;
    } elseif (trim((string) ($settings[$p . '_key'] ?? '')) === '' && !($p === 'openrouter' && getenv('OPENROUTER_API_KEY'))) {
        admin_flash('Paste the API key first.');
        admin_redirect($back);
    }
    $model = trim((string) ($_POST[$p . '_model'] ?? ''));
    if ($model !== '' && !preg_match('#^[\w.:/@+\-]{1,150}$#', $model)) {
        admin_flash('That model name has letters a model name cannot have.');
        admin_redirect($back);
    }
    if (($settings[$p . '_key'] ?? '') !== $before || oai_base($p, $settings) !== $beforeBase) {
        $model = $model !== '' && oai_base($p, $settings) === $beforeBase ? $model : '';   // another service: its own models
    }
    $settings[$p . '_model'] = $model;
    if (!tools_save_settings($settings)) {
        admin_flash('contact-settings.php could not be saved: check its permissions in cPanel → File Manager.');
        admin_redirect($back);
    }
    ai_health_set($p, 0);                                // a new key or model: try it again at once
    $name = ai_name($p, $settings);
    $why = oai_key_check($p, $settings);
    if ($why !== '') {
        admin_flash("Saved, but: $why. Check that you copied the whole key" . ($p !== 'openrouter' ? ' and chose the right service' : '') . '.');
        admin_redirect($back);
    }
    list($models, $listWhy) = oai_models($p, $settings, true);
    $order = array_map(function ($q) use ($settings) { return ai_name($q, $settings); }, ai_preference($settings));
    admin_flash("Saved. $name: " . ($models ? count($models) . ' models' . admin_ai_free_count($p, $models) . ' found' . ($model !== '' ? ", $model is used" : ', the best one is chosen by itself') . '.'
                                             : 'its list of models could not be read' . ($listWhy !== '' ? " ($listWhy)" : '') . '; type a model name if it needs one.') .
                ' The AIs are asked in this order: ' . implode(', ', $order) . '.' .
                ($p !== 'openrouter' ? " $name reads text and (with a model that reads pictures) payment screenshots; PDFs are read by Gemini, Claude or OpenRouter." : ''));
    admin_redirect($back);
}

/* One box of Settings → AI for OpenRouter, a free AI service or another AI service: key, service, model (all its models). */
function admin_ai_oai_box($csrf, $settings, $p) {
    $saved = trim((string) ($settings[$p . '_key'] ?? ''));
    $has = isset(ai_keys($settings)[$p]);
    list($models) = $has ? oai_models($p, $settings) : [[], ''];
    $chosen = trim((string) ($settings[$p . '_model'] ?? ''));
    $titles = ['openrouter' => 'OpenRouter (many models, free ones too)', 'free' => 'Free AI services', 'custom' => 'Other AI service'];
    ?>
                <form method="post" action="admin.php" class="ai-key-box" id="ai-<?= h($p) ?>">
                  <h3><?= h($titles[$p]) ?></h3>
                  <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="provider" value="<?= h($p) ?>">
                  <input type="hidden" name="action" value="save_ai"><?php /* first: the button pressed (sent after it) wins */ ?>
                  <?php if ($p === 'openrouter'): ?>
                  <p class="small muted">One key for hundreds of AI models (GPT, Llama, DeepSeek, Qwen, Mistral, Gemini, Claude, …). Free key:
                    sign in at <a href="https://openrouter.ai/keys" rel="noopener" target="_blank">openrouter.ai/keys</a> → “Create key”. Models
                    marked “free” cost nothing (a daily limit applies); others use the credit you add there. Reads PDFs with text (scanned
                    papers: use Gemini or Claude).</p>
                  <?php elseif ($p === 'free'): $service = (string) ($settings['free_service'] ?? ''); ?>
                  <p class="small muted">Fast AI services with a free plan. Get a free key from the one you choose:
                    <?php $links = []; foreach (AI_FREE_SERVICES as $k => $sv) { $links[] = '<a href="' . h($sv[2]) . '" rel="noopener" target="_blank">' . h($sv[0]) . '</a>'; } echo implode(', ', $links); ?>.
                    They read text and (some models) payment screenshots, not PDFs.</p>
                  <div class="field"><label for="s-<?= h($p) ?>-service">Service</label>
                    <select id="s-<?= h($p) ?>-service" name="free_service" required>
                      <option value="">— choose —</option>
                      <?php foreach (AI_FREE_SERVICES as $k => $sv): ?><option value="<?= h($k) ?>"<?= $service === $k ? ' selected' : '' ?>><?= h($sv[0]) ?></option><?php endforeach; ?>
                    </select></div>
                  <?php else: $service = (string) ($settings['custom_service'] ?? ''); ?>
                  <p class="small muted">Any other AI service with an OpenAI-style API: OpenAI, DeepSeek, xAI (Grok), Together AI, or another
                    one by its API address (it must work like OpenAI’s, with <code>/chat/completions</code> and <code>/models</code>).</p>
                  <div class="field"><label for="s-<?= h($p) ?>-service">Service</label>
                    <select id="s-<?= h($p) ?>-service" name="custom_service" required data-ai-url-toggle>
                      <option value="">— choose —</option>
                      <?php foreach (AI_OTHER_SERVICES as $k => $sv): ?><option value="<?= h($k) ?>"<?= $service === $k ? ' selected' : '' ?>><?= h($sv[0]) ?></option><?php endforeach; ?>
                    </select></div>
                  <div class="grid grid-2" style="gap:0 12px" data-ai-url<?= $service === 'url' ? '' : ' hidden' ?>>
                    <div class="field"><label for="s-custom-url">API address</label>
                      <input type="url" id="s-custom-url" name="custom_url" maxlength="200" value="<?= h($settings['custom_url'] ?? '') ?>" placeholder="https://api.example.com/v1"></div>
                    <div class="field"><label for="s-custom-name">Its name (optional)</label>
                      <input type="text" id="s-custom-name" name="custom_name" maxlength="40" value="<?= h($settings['custom_name'] ?? '') ?>" placeholder="My AI"></div>
                  </div>
                  <?php endif; ?>
                  <div class="field"><label for="s-<?= h($p) ?>-key"><?= $saved !== '' ? 'New API key (leave empty to keep it)' : 'API key' ?></label>
                    <input type="password" id="s-<?= h($p) ?>-key" name="<?= h($p) ?>_key" autocomplete="new-password" placeholder="<?= $p === 'openrouter' ? 'sk-or-…' : 'paste the key' ?>"></div>
                  <div class="field"><label for="s-<?= h($p) ?>-model">Model</label>
                    <?php if ($models): $free = array_filter($models, function ($m) { return $m['free']; }); $paid = array_filter($models, function ($m) { return !$m['free']; }); ?>
                    <select id="s-<?= h($p) ?>-model" name="<?= h($p) ?>_model">
                      <option value="">Chosen by itself (recommended<?= $p === 'openrouter' ? ': the best free models' : '' ?>)</option>
                      <?php if ($chosen !== '' && !in_array($chosen, array_column($models, 'id'), true)): ?><option value="<?= h($chosen) ?>" selected><?= h($chosen) ?> (not in the list now)</option><?php endif; ?>
                      <?php foreach ($p === 'openrouter' ? ['Free models' => $free, 'Paid models (use your OpenRouter credit)' => $paid] : ['All models' => $models] as $label => $group): if (!$group) continue; ?>
                      <optgroup label="<?= h($label) ?> (<?= count($group) ?>)">
                        <?php foreach ($group as $m): ?><option value="<?= h($m['id']) ?>"<?= $chosen === $m['id'] ? ' selected' : '' ?>><?= h($m['name'] !== $m['id'] ? $m['name'] . ' – ' . $m['id'] : $m['id']) ?><?= $m['vision'] ? ' 🖼' : '' ?></option><?php endforeach; ?>
                      </optgroup>
                      <?php endforeach; ?>
                    </select>
                    <span class="small muted"><?= count($models) ?> models<?= admin_ai_free_count($p, $models) ?>. 🖼 reads pictures (payment screenshots).
                      Chosen by itself: the best <?= $p === 'openrouter' ? 'free ' : '' ?>models in turn, so when one is busy the next one answers.</span>
                    <?php else: ?>
                    <input type="text" id="s-<?= h($p) ?>-model" name="<?= h($p) ?>_model" maxlength="150" value="<?= h($chosen) ?>" placeholder="empty: chosen by itself">
                    <span class="small muted"><?= $has ? 'The list of models could not be read just now: press “Read the list of models again”, or type a model’s name.'
                                                       : 'Save the key: then every model of the service is listed here to choose from.' ?></span>
                    <?php endif; ?>
                  </div>
                  <p class="btn-row"><button class="btn btn-primary" name="action" value="save_ai">Save</button>
                    <?php if ($has): ?><button class="btn btn-ghost btn-sm" name="action" value="ai_models" formnovalidate>Read the list of models again</button><?php endif; ?>
                    <?php if ($saved !== ''): ?><button class="btn btn-ghost admin-danger" name="remove" value="1" formnovalidate>Remove key</button><?php endif; ?></p>
                </form>
<?php
}
