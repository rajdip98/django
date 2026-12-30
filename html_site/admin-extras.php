<?php
/*
 * Used by admin.php: Certificates (make them by hand, from a result, or for everyone who passed an exam;
 * their design; cancel or delete them) and the replies to contact messages (the AI's drafts, sending a
 * reply by email, and Settings → AI replies). Not a page of its own.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/cert-store.php';
require_once __DIR__ . '/reply-store.php';

const ADMIN_EXTRA_VIEWS = ['certificates'];
const ADMIN_AI_REPLIES_PER_CLICK = 5;      // AI replies written by one click (each takes a few seconds)

function admin_extra_titles() {
    return [
        'certificates' => ['Certificates', 'Make certificates – by hand, from a result, or for everyone who passed an exam. Each one has a number anyone can check on the website.'],
    ];
}

/* ------------------------------------------------------------------ actions ---- */

function admin_extras_post($action, $settings) {
    $opts = cert_options($settings);
    switch ($action) {
        case 'cert_create':
            list($f, $problem) = cert_clean_fields($_POST, $opts);
            if (!$f) {
                admin_flash($problem);
                $_SESSION['cert_form'] = array_intersect_key($_POST, array_flip(['name', 'email', 'title', 'line', 'course', 'score', 'issued_on', 'design',
                    'signer', 'signer_role', 'class_level', 'subject', 'chapter', 'marks', 'percent', 'message', 'use_ai']));
                admin_redirect(['view' => 'certificates', '#' => 'make']);
            }
            $aiNote = '';
            $useAi = !empty($_POST['use_ai']);
            if ($useAi) {
                // What the admin typed stays; the AI writes the rest of the wording, just after this page is sent.
                $f['keep_title'] = trim((string) ($_POST['title'] ?? '')) !== '';
                $f['keep_line'] = $f['line'] !== '';
                $f['keep_message'] = $f['message'] !== '';
            }
            if ($f['message'] === '' && ($useAi || $f['percent'] !== '' || $f['subject'] !== '' || $f['chapter'] !== '')) {
                $f['message'] = cert_plain_message($f);       // ready at once; the AI's wording replaces it in a few seconds
            }
            $f['owner'] = exam_viewer() ?? '';                // a teacher's own certificate: other teachers do not see it
            $code = cert_create($f);
            if ($useAi) {
                $aiNote = cert_word_later($settings, [$code => $f]) ? ' The AI is writing its wording now: it shows in a few seconds (open the certificate again).'
                                                                     : ' A plain wording was used (add an AI key in Settings for the AI to write it).';
            }
            $mailed = !empty($_POST['send_email']) && $f['email'] !== '' && cert_email($settings, cert_get($code), $opts);
            admin_flash('Certificate ' . $code . ' was made for ' . $f['name'] . '.' . $aiNote .
                        ($mailed ? ' Its link was emailed to ' . $f['email'] . '.' : (!empty($_POST['send_email']) && $f['email'] !== '' ? ' The email could not be sent.' : '')));
            admin_redirect(['view' => 'certificates', 'q' => $code]);
        case 'cert_from_result':
            $attempt = attempt_id_ok((string) ($_POST['attempt'] ?? '')) ? attempt_get((string) $_POST['attempt']) : null;
            if (!$attempt || ($attempt['status'] ?? '') !== 'done') {
                admin_flash('That result no longer exists.');
                admin_redirect(['view' => 'results']);
            }
            if (!cert_attempt_earns($attempt, $opts)) {
                admin_flash($attempt['name'] . ' did not pass this exam. To give a certificate anyway, make it by hand in Certificates' .
                            ' (or turn on certificates of participation in Certificates → Design).');
                admin_redirect(['view' => 'results', 'exam' => (int) ($_POST['filter_exam'] ?? 0) ?: '']);
            }
            list($code, $new) = cert_issue_for_attempt($attempt, $opts, $settings);   // at once: the AI words it after the page is sent
            $mailed = $new && !empty($_POST['send_email']) && cert_email($settings, cert_get($code), $opts);
            admin_flash(($new ? 'Certificate ' . $code . ' was made for ' : 'Certificate ' . $code . ' was already made for ') . $attempt['name'] . '.' .
                        ($mailed ? ' Its link was emailed to the student.' : ''));
            admin_redirect(['view' => 'certificates', 'q' => $code]);
        case 'cert_exam_passed':
            if (($_POST['exam'] ?? '') === 'all') {
                // Every exam at once: each student who took one gets their certificate (by their marks), emailed to them.
                list($made, $had, $mailed, $worded) = admin_certs_for_exam($settings, $opts, null, !empty($_POST['send_email']));
                admin_flash($made || $had ? "$made new certificate(s) for all exams" . ($had ? " ($had already made)" : '') . '.' .
                                            ($worded ? ' They are ready now; the AI is writing their wording and it shows over the next few minutes.' : '') .
                                            (!empty($_POST['send_email']) ? " $mailed email(s) sent to the students’ registered addresses." : '')
                                          : 'No student has a result that earns a certificate yet.');
                admin_redirect(['view' => 'certificates']);
            }
            $examId = (int) ($_POST['exam'] ?? 0);
            $exam = $examId ? exam_get_visible($examId) : null;
            if (!$exam) {
                admin_flash('Please choose an exam.');
                admin_redirect(['view' => 'certificates']);
            }
            list($made, $had, $mailed, $worded) = admin_certs_for_exam($settings, $opts, $examId, !empty($_POST['send_email']));
            admin_flash($made || $had ? "$made new certificate(s) for “" . $exam['title'] . "”" . ($had ? " ($had student(s) already had one)" : '') . '.' .
                                        ($worded ? ' They are ready now; the AI is writing their wording and it shows over the next few minutes' .
                                                   ' (any it cannot finish keep a plain wording: “✨ Reword” writes theirs).' : '') .
                                        (!empty($_POST['send_email']) ? " $mailed email(s) sent." : '')
                                      : 'Nobody has passed “' . $exam['title'] . '” yet.');
            admin_redirect(['view' => 'certificates', 'exam' => $examId]);
        case 'cert_email':
            $cert = cert_get((string) ($_POST['code'] ?? ''));
            $ok = $cert && !$cert['revoked'] && cert_email($settings, $cert, $opts);
            admin_flash(!$cert ? 'That certificate no longer exists.' : ($cert['email'] === '' ? 'This certificate has no email address.'
                       : ($ok ? 'The link was emailed to ' . $cert['email'] . '.' : 'The email could not be sent.')));
            admin_redirect(admin_extras_back());
        case 'cert_revoke':
        case 'cert_restore':
            $done = cert_set_revoked((string) ($_POST['code'] ?? ''), $action === 'cert_revoke');
            admin_flash(!$done ? 'That certificate no longer exists.' : ($action === 'cert_revoke'
                ? 'The certificate was cancelled: its page now says it is not valid.' : 'The certificate is valid again.'));
            admin_redirect(admin_extras_back());
        case 'cert_reword':
            list(, $text) = cert_reword($settings, (string) ($_POST['code'] ?? ''));
            admin_flash($text);
            admin_redirect(admin_extras_back());
        case 'cert_delete':
            $done = cert_delete((string) ($_POST['code'] ?? ''));
            admin_flash($done ? 'The certificate was deleted. Its number no longer works.' : 'That certificate was already gone.');
            admin_redirect(admin_extras_back());
        case 'cert_settings':
            $settings['cert_org'] = form_one_line($_POST['cert_org'] ?? '', 120);
            $settings['cert_title'] = form_one_line($_POST['cert_title'] ?? '', 120);
            $settings['cert_signer'] = form_one_line($_POST['cert_signer'] ?? '', 100);
            $settings['cert_signer_role'] = form_one_line($_POST['cert_signer_role'] ?? '', 100);
            $settings['cert_design'] = isset(CERT_DESIGN_CHOICES[$_POST['cert_design'] ?? '']) ? $_POST['cert_design'] : 'ai';
            $settings['cert_auto'] = !empty($_POST['cert_auto']) ? '1' : '0';
            $settings['cert_mail'] = !empty($_POST['cert_mail']) ? '1' : '0';
            $settings['cert_participation'] = !empty($_POST['cert_participation']) ? '1' : '0';
            $settings['cert_ai'] = !empty($_POST['cert_ai']) ? '1' : '0';
            admin_flash(tools_save_settings($settings) ? 'Saved. New certificates use this design (the ones made before keep theirs).'
                        : 'contact-settings.php could not be saved: check its permissions in cPanel → File Manager.');
            admin_redirect(['view' => 'certificates', '#' => 'design']);

        case 'reply_ai':
            list($what, $text) = reply_with_ai($settings, (string) ($_POST['id'] ?? ''), false);
            admin_flash($text);
            admin_redirect(admin_extras_back() + ['#' => 'm-' . (string) ($_POST['id'] ?? '')]);
        case 'reply_ai_waiting':
            admin_flash(admin_ai_reply_waiting($settings));
            admin_redirect(['view' => 'messages', 'status' => 'waiting']);
        case 'reply_send':
            $msg = reply_message((string) ($_POST['id'] ?? ''));
            if (!$msg) {
                admin_flash('That message no longer exists.');
                admin_redirect(admin_extras_back());
            }
            $draftId = (string) ($_POST['draft'] ?? '');
            list($ok, $why) = reply_send($settings, $msg, (string) ($_POST['subject'] ?? ''), (string) ($_POST['body'] ?? ''),
                                         preg_match('/^[a-f0-9]{24}$/', $draftId) ? $draftId : '', 'admin');
            admin_flash($ok ? 'Your reply was emailed to ' . $msg['name'] . ' (' . $msg['email'] . '), and the message is marked answered.' : $why);
            admin_redirect(admin_extras_back() + ['#' => 'm-' . $msg['id']]);
        case 'reply_discard':
            db_run("DELETE FROM site_replies WHERE id = ? AND status = 'draft'", [(string) ($_POST['draft'] ?? '')]);
            admin_flash('The draft was thrown away.');
            admin_redirect(admin_extras_back());
        case 'save_replies':
            $settings['reply_mode'] = isset(REPLY_MODES[$_POST['reply_mode'] ?? '']) ? $_POST['reply_mode'] : 'draft';
            $settings['reply_signature'] = form_one_line($_POST['reply_signature'] ?? '', 120);
            $notes = str_replace("\r\n", "\n", (string) ($_POST['reply_notes'] ?? ''));
            $settings['reply_notes'] = trim(text_cut($notes, REPLY_NOTES_MAX));
            $saved = tools_save_settings($settings);
            $mode = reply_mode($settings);
            admin_flash(!$saved ? 'contact-settings.php could not be saved: check its permissions in cPanel → File Manager.'
                : 'Saved. ' . ($mode === 'off' ? 'New messages get no AI reply (you can still ask for one in Messages).'
                : ($mode === 'auto' ? 'The AI answers new messages by email at once, and keeps the ones you should check as drafts.'
                : 'The AI writes a draft for each new message: check it in Messages and send it.')) .
                  (!ai_keys($settings) && $mode !== 'off' ? ' Add an AI key above first (Google Gemini is free).' : ''));
            admin_redirect(['view' => 'settings', '#' => 'replies']);
    }
    return false;
}

/* Where to go back to after an action on a list (the page, search and filter it was sent from). */
function admin_extras_back() {
    $view = in_array($_POST['view'] ?? '', ['messages', 'certificates'], true) ? $_POST['view'] : 'messages';
    return ['view' => $view, 'q' => form_one_line($_POST['q'] ?? '', 100),
            'status' => in_array($_POST['status'] ?? '', ['waiting', 'answered'], true) ? $_POST['status'] : '',
            'page' => max(1, (int) ($_POST['page'] ?? 1))];
}

/*
 * Certificates for everyone who passed an exam ($examId null: every exam), from their best result, once per
 * student and exam; with certificates of participation on, students who finished but did not pass get one
 * too. Returns [made, had one, emailed, being worded by the AI].
 */
function admin_certs_for_exam($settings, $opts, $examId, $email) {
    $best = [];
    foreach (results_visible(results_all()) as $r) {      // a teacher: only their own exams' (Exam Vault)
        $earns = $r['Result'] === 'Passed' || ($opts['participation'] && (int) $r['Correct'] + (int) $r['Wrong'] > 0);
        if (($examId !== null && (int) $r['Exam ID'] !== $examId) || !$earns) {
            continue;
        }
        $who = (int) $r['Exam ID'] . ' ' . strtolower($r['Email']);
        if (!isset($best[$who]) || (float) $r['Percent'] > (float) $best[$who]['Percent']) {
            $best[$who] = $r;
        }
    }
    $haveFor = [];
    foreach ($examId !== null ? db_all('SELECT email, exam_id FROM site_certificates WHERE exam_id = ?', [$examId])
                              : db_all('SELECT email, exam_id FROM site_certificates WHERE exam_id IS NOT NULL') as $row) {
        $haveFor[(int) $row['exam_id'] . ' ' . strtolower($row['email'])] = true;
    }
    $made = $had = $mailed = 0;
    $new = [];
    @set_time_limit(300);
    foreach ($best as $who => $r) {
        if (isset($haveFor[$who])) {
            $had++;
            continue;
        }
        $attempt = attempt_get($r['Attempt']);
        if (!$attempt) {
            continue;
        }
        list($code, $isNew) = cert_issue_for_attempt($attempt, $opts, $settings, 0);   // at once, with a plain wording
        if ($code && $isNew) {
            $made++;
            $new[$code] = null;
            if ($email && cert_email($settings, cert_get($code), $opts)) {
                $mailed++;
            }
        } elseif ($code) {
            $had++;
        }
    }
    // The AI rewords the new ones after the page is sent, so the admin does not wait.
    $worded = $opts['ai'] && cert_word_later($settings, $new, CERT_AI_BATCH_SECONDS) ? count($new) : 0;
    return [$made, $had, $mailed, $worded];
}

/* AI drafts (or, in "auto" mode, replies) for waiting messages that have none yet; a few per click. */
function admin_ai_reply_waiting($settings) {
    if (!ai_keys($settings)) {
        return 'Add an AI key in Settings first (Google Gemini is free).';
    }
    @set_time_limit(300);
    $replies = replies_by_message();
    $todo = [];
    foreach (form_rows('messages') as $m) {
        if (!$m['answered'] && empty($replies[$m['id']])) {
            $todo[] = $m['id'];
        }
    }
    if (!$todo) {
        return 'Every waiting message already has a reply or a draft.';
    }
    $counts = ['sent' => 0, 'draft' => 0, 'error' => 0];
    $lastError = '';
    foreach (array_slice($todo, 0, ADMIN_AI_REPLIES_PER_CLICK) as $id) {
        list($what, $text) = reply_with_ai($settings, $id, true);
        $counts[$what]++;
        if ($what === 'error') {
            $lastError = $text;
            break;                                       // the AI is not working now: do not try the others
        }
    }
    $left = count($todo) - $counts['sent'] - $counts['draft'];
    return trim(($counts['draft'] ? $counts['draft'] . ' draft(s) written: check and send them below. ' : '') .
                ($counts['sent'] ? $counts['sent'] . ' message(s) answered by email. ' : '') .
                ($lastError !== '' ? $lastError . ' ' : '') .
                ($left > 0 && $lastError === '' ? "$left more waiting: click again." : ''));
}

/* -------------------------------------------------------------------- pages ---- */

/* Under each message in Messages: what the person needs (the AI's view), replies sent, and the reply form. */
function admin_reply_row($m, $replies, $csrf, $back, $settings) {
    list($date, $name, $email, , $topic) = $m['c'];
    $list = $replies[$m['id']] ?? [];
    $draft = null;
    $sent = [];
    foreach ($list as $r) {
        if ($r['status'] === 'draft' && !$draft) {
            $draft = $r;
        } elseif ($r['status'] !== 'draft') {
            $sent[] = $r;
        }
    }
    $info = $draft ?: ($list[0] ?? null);
    $hasAi = (bool) ai_keys($settings);
    $first = preg_split('/\s+/', trim($name))[0] ?? '';
    echo '<tr class="admin-reply-row" id="m-', h($m['id']), '"><td colspan="6">';
    if ($info && $info['need'] !== '') {
        echo '<p class="admin-need">🤖 <strong>Needs:</strong> ', h($info['need']),
             $info['category'] !== '' ? ' <span class="tag">' . h(REPLY_CATEGORIES[$info['category']] ?? $info['category']) . '</span>' : '',
             $info['needs_human'] ? ' <span class="tag tag-orange">Check before sending</span>' : '', '</p>';
    }
    foreach (array_reverse($sent) as $r) {
        echo '<details class="admin-sent"><summary>', $r['status'] === 'sent' ? '✔ Replied ' . h(substr((string) $r['sent_at'], 0, 16)) : '✖ Not sent',
             ' – ', $r['source'] === 'ai' ? 'written by the AI' : 'by you', ': ', h($r['subject']),
             $r['error'] !== '' ? ' <span class="tag tag-red">' . h($r['error']) . '</span>' : '', '</summary>',
             '<pre class="admin-mail">', h($r['body']), '</pre></details>';
    }
    $body = $draft ? $draft['body'] : "Dear $first,\n\n\n\n" . reply_signature($settings);
    $subject = $draft ? $draft['subject'] : 'Re: ' . $topic;
    $open = $draft && !$m['answered'];
    echo '<details class="admin-reply"', $open ? ' open' : '', '><summary>',
         $draft ? ($draft['source'] === 'ai' ? '✉️ The AI’s draft reply – check it and send' : '✉️ Your draft reply') : '✉️ Reply by email',
         '</summary>',
         '<form method="post" action="admin.php">', admin_hidden($csrf, $back + ['view' => 'messages']),
         '<input type="hidden" name="id" value="', h($m['id']), '"><input type="hidden" name="draft" value="', h($draft['id'] ?? ''), '">',
         '<div class="field"><label for="rs-', h($m['id']), '">Subject</label><input type="text" id="rs-', h($m['id']), '" name="subject" maxlength="200" value="', h($subject), '"></div>',
         '<div class="field"><label for="rb-', h($m['id']), '">Reply to ', h($email), '</label>',
         '<textarea id="rb-', h($m['id']), '" name="body" rows="9" maxlength="8000" required>', h($body), '</textarea>',
         '<span class="small muted">Their message is added below your reply. Replies come back to your help email.</span></div>',
         '<p class="btn-row"><button class="btn btn-primary btn-sm" name="action" value="reply_send">Send reply</button>';
    if ($hasAi) {
        echo '<button class="btn btn-ghost btn-sm" name="action" value="reply_ai" formnovalidate>🤖 ', $draft && $draft['source'] === 'ai' ? 'Write it again with AI' : 'Write it with AI', '</button>';
    }
    if ($draft) {
        echo '<button class="btn btn-ghost btn-sm admin-danger" name="action" value="reply_discard" formnovalidate>Throw away the draft</button>';
    }
    echo '</p></form></details></td></tr>';
}

/* The bar above the messages: what the AI does with new messages. */
function admin_reply_bar($messages, $replies, $csrf, $settings) {
    $mode = reply_mode($settings);
    $hasAi = (bool) ai_keys($settings);
    $todo = count(array_filter($messages, function ($m) use ($replies) { return !$m['answered'] && empty($replies[$m['id']]); }));
    $drafts = 0;
    foreach ($replies as $list) {
        foreach ($list as $r) {
            $drafts += $r['status'] === 'draft' ? 1 : 0;
        }
    }
    echo '<div class="card admin-reply-bar"><p style="margin:0">🤖 <strong>AI replies:</strong> ';
    if (!$hasAi) {
        echo 'add a free Google Gemini key in <a href="admin.php?view=settings#ai">Settings</a>, and the AI writes a reply to each message for you.';
    } else {
        echo h(['off' => 'off for new messages.', 'draft' => 'the AI writes a draft for each new message; you check and send it.',
                'auto' => 'the AI answers new messages by email at once, and keeps the ones you should check as drafts.'][$mode]),
             ' <a href="admin.php?view=settings#replies">Change</a>';
        if ($drafts) {
            echo ' · <strong>', $drafts, ' draft(s)</strong> waiting for you';
        }
    }
    echo '</p>';
    if ($hasAi && $todo) {
        echo '<form method="post" action="admin.php"><input type="hidden" name="csrf" value="', h($csrf), '">',
             '<button class="btn btn-primary btn-sm" name="action" value="reply_ai_waiting">Write AI replies for ', $todo, ' waiting message(s)</button></form>';
    }
    echo '</div>';
}

/* Settings → AI replies to messages. */
function admin_reply_settings($csrf, $settings) {
    $mode = reply_mode($settings); ?>
            <div class="card" style="margin-top:24px" id="replies">
              <h2>AI replies to messages</h2>
              <p class="muted small">The AI reads each contact message, works out what the person needs, and writes a reply from what it
                knows: how the website works, the FAQ page, the exams that are open, your contact details and your notes below.
                Payments, refunds, complaints and anything it is unsure about are always kept as drafts for you.</p>
              <form method="post" action="admin.php">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                <div class="field"><label for="s-reply-mode">New messages</label>
                  <select id="s-reply-mode" name="reply_mode">
                    <?php foreach (REPLY_MODES as $v => $label): ?><option value="<?= $v ?>"<?= $mode === $v ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?>
                  </select></div>
                <div class="field"><label for="s-reply-sig">Signature</label>
                  <input type="text" id="s-reply-sig" name="reply_signature" maxlength="120" value="<?= h($settings['reply_signature'] ?? '') ?>" placeholder="<?= h(reply_signature([])) ?>"></div>
                <div class="field"><label for="s-reply-notes">What the AI should know (optional)</label>
                  <textarea id="s-reply-notes" name="reply_notes" rows="6" maxlength="<?= REPLY_NOTES_MAX ?>" placeholder="For example: Mock tests are free. New CBSE class 10 tests every Sunday. We answer within one working day. Office hours 10 am – 6 pm."><?= h($settings['reply_notes'] ?? '') ?></textarea>
                  <span class="small muted">Prices, timings, upcoming exams, rules… The AI uses only what it is told and never invents the rest.
                    Do not write passwords or private data here.</span></div>
                <button class="btn btn-primary" name="action" value="save_replies">Save</button>
              </form>
            </div>
<?php
}

function admin_certificates_render($csrf, $settings, $q, $page) {
    $opts = cert_options($settings);
    $all = certs_visible(certs_all());     // Exam Vault: a teacher sees the certificates of their own exams (and those made by hand)
    $examFilter = (int) ($_GET['exam'] ?? 0);
    $rows = array_values(array_filter($all, function ($c) use ($q, $examFilter) {
        return (!$examFilter || $c['exam_id'] === $examFilter)
            && ($q === '' || stripos(implode(' ', [$c['code'], $c['name'], $c['email'], $c['title'], $c['course']]), $q) !== false);
    }));
    $shown = array_slice($rows, (min($page, max(1, (int) ceil(count($rows) / ADMIN_PER_PAGE))) - 1) * ADMIN_PER_PAGE, ADMIN_PER_PAGE);
    $exams = exams_visible();
    $passedBy = [];
    $tookAny = [];
    foreach (results_visible(results_all()) as $r) {
        if ($r['Result'] === 'Passed' || ($opts['participation'] && (int) $r['Correct'] + (int) $r['Wrong'] > 0)) {
            $passedBy[(int) $r['Exam ID']][strtolower($r['Email'])] = true;
            $tookAny[(int) $r['Exam ID'] . ' ' . strtolower($r['Email'])] = true;
        }
    }
    $form = $_SESSION['cert_form'] ?? [];
    unset($_SESSION['cert_form']);
    $back = ['view' => 'certificates', 'q' => $q, 'page' => $page];
    $sample = ['code' => 'SCO-7K3M-Q9XP', 'name' => 'Rina Das', 'title' => $opts['title'], 'line' => 'for successfully passing the online exam',
               'course' => 'Class 10 Science – Mock Test 1', 'score' => '92% (46 / 50 marks)', 'issued_on' => date('Y-m-d'),
               'design' => $opts['design'], 'signer' => $opts['signer'], 'signer_role' => $opts['signer_role'], 'revoked' => false,
               'class_level' => '10', 'subject' => 'Science', 'chapter' => 'Light – Reflection and Refraction', 'marks' => '46 / 50', 'percent' => '92%',
               'message' => 'Scoring 92% in Light – Reflection and Refraction shows a clear understanding of Science. Keep shining and keep learning!'];
    $aiReady = (bool) ai_keys($settings); ?>
        <div class="grid grid-2 admin-section-first">
          <div class="card" id="make">
            <h2>Make a certificate</h2>
            <p class="muted small">For anyone: a student, a teacher, a winner of a quiz… With the student’s email address, it also appears in their “My account”.
              The logo, the student’s details and the AI’s wording are put on it for you.</p>
            <form method="post" action="admin.php">
              <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
              <div class="grid grid-2">
                <div class="field"><label for="c-name">Name on the certificate</label>
                  <input type="text" id="c-name" name="name" required maxlength="200" value="<?= h($form['name'] ?? '') ?>" placeholder="Rina Das"></div>
                <div class="field"><label for="c-email">Email (optional)</label>
                  <input id="c-email" name="email" type="email" maxlength="191" value="<?= h($form['email'] ?? '') ?>" placeholder="rina@example.com"></div>
              </div>
              <div class="grid grid-2">
                <div class="field"><label for="c-class">Class (optional)</label>
                  <input type="text" id="c-class" name="class_level" maxlength="40" value="<?= h($form['class_level'] ?? '') ?>" placeholder="10"></div>
                <div class="field"><label for="c-subject">Subject (optional)</label>
                  <input type="text" id="c-subject" name="subject" maxlength="100" value="<?= h($form['subject'] ?? '') ?>" placeholder="Science"></div>
              </div>
              <div class="field"><label for="c-chapter">Chapter (optional)</label>
                <input type="text" id="c-chapter" name="chapter" maxlength="150" value="<?= h($form['chapter'] ?? '') ?>" placeholder="Light – Reflection and Refraction"></div>
              <div class="grid grid-2">
                <div class="field"><label for="c-marks">Marks (optional)</label>
                  <input type="text" id="c-marks" name="marks" maxlength="40" value="<?= h($form['marks'] ?? '') ?>" placeholder="46 / 50"></div>
                <div class="field"><label for="c-percent">Percentage (optional)</label>
                  <input type="text" id="c-percent" name="percent" maxlength="12" inputmode="decimal" value="<?= h($form['percent'] ?? '') ?>" placeholder="92"></div>
              </div>
              <div class="field field-check"><label><input type="checkbox" name="use_ai" value="1"<?= $aiReady && (!$form || !empty($form['use_ai'])) ? ' checked' : '' ?><?= $aiReady ? '' : ' disabled' ?>>
                ✨ Let the AI (Gemini) write the wording – the title, the line and a message for the student – from these details</label>
                <?php if (!$aiReady): ?><span class="small muted">Add a free Google Gemini key in Settings first.</span><?php endif; ?></div>
              <div class="field"><label for="c-title">Certificate</label>
                <input type="text" id="c-title" name="title" maxlength="120" list="c-titles" value="<?= h($form['title'] ?? '') ?>" placeholder="<?= h($aiReady ? 'Chosen by the AI – or ' . $opts['title'] : $opts['title']) ?>">
                <datalist id="c-titles"><?php foreach (CERT_TITLES as $t): ?><option value="<?= h($t) ?>"></option><?php endforeach; ?></datalist></div>
              <div class="field"><label for="c-line">For (optional)</label>
                <input type="text" id="c-line" name="line" maxlength="400" value="<?= h($form['line'] ?? '') ?>" placeholder="for securing first place in"></div>
              <div class="field"><label for="c-message">Message (optional)</label>
                <input type="text" id="c-message" name="message" maxlength="600" value="<?= h($form['message'] ?? '') ?>" placeholder="<?= $aiReady ? 'Written by the AI when empty' : 'For an outstanding performance in Science. Keep shining!' ?>"></div>
              <div class="grid grid-2">
                <div class="field"><label for="c-course">Exam, course or event (optional)</label>
                  <input type="text" id="c-course" name="course" maxlength="200" value="<?= h($form['course'] ?? '') ?>" placeholder="Science Olympiad 2026"></div>
                <div class="field"><label for="c-score">Grade or rank (optional)</label>
                  <input type="text" id="c-score" name="score" maxlength="80" value="<?= h($form['score'] ?? '') ?>" placeholder="Grade A+ · 1st place"></div>
                <div class="field"><label for="c-date">Date</label>
                  <input id="c-date" name="issued_on" type="date" required value="<?= h($form['issued_on'] ?? date('Y-m-d')) ?>"></div>
                <div class="field"><label for="c-design">Design</label>
                  <select id="c-design" name="design"><?php foreach (CERT_DESIGN_CHOICES as $v => $label): ?><option value="<?= $v ?>"<?= ($form['design'] ?? $opts['design']) === $v ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select></div>
                <div class="field"><label for="c-signer">Signed by</label>
                  <input type="text" id="c-signer" name="signer" maxlength="100" value="<?= h($form['signer'] ?? $opts['signer']) ?>" placeholder="<?= h($opts['org']) ?>"></div>
                <div class="field"><label for="c-role">Their role</label>
                  <input type="text" id="c-role" name="signer_role" maxlength="100" value="<?= h($form['signer_role'] ?? $opts['signer_role']) ?>"></div>
              </div>
              <div class="field field-check"><label><input type="checkbox" name="send_email" value="1" checked> Email the certificate’s link to them</label></div>
              <button class="btn btn-primary" name="action" value="cert_create" data-busy="Making the certificate…">Make the certificate</button>
            </form>
          </div>
          <div>
            <div class="card">
              <h2><?= $opts['participation'] ? 'For every student who took an exam' : 'For everyone who passed an exam' ?></h2>
              <p class="muted small">One certificate per student and exam, from their best result; its title follows the marks
                (90%+ Excellence, 75%+ Merit, a pass Achievement<?= $opts['participation'] ? ', below the pass mark Participation' : '' ?>).
                Students who already have one are skipped. The email goes to the address each student registered with.
                <?= $opts['auto'] ? 'New results get theirs by themselves, the moment the exam ends.' : '' ?></p>
              <form method="post" action="admin.php">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                <div class="field"><label for="c-exam">Exam</label>
                  <select id="c-exam" name="exam" required><option value="">Choose an exam…</option>
                    <option value="all">⭐ All exams (<?= count($tookAny) ?> result<?= count($tookAny) == 1 ? '' : 's' ?>)</option>
                    <?php foreach ($exams as $e): $n = count($passedBy[(int) $e['id']] ?? []); ?>
                    <option value="<?= (int) $e['id'] ?>"<?= $examFilter === (int) $e['id'] ? ' selected' : '' ?>><?= h($e['title']) ?> (<?= $n ?> <?= $opts['participation'] ? 'student' . ($n == 1 ? '' : 's') : 'passed' ?>)</option>
                    <?php endforeach; ?></select></div>
                <div class="field field-check"><label><input type="checkbox" name="send_email" value="1" checked> Email each student their certificate</label></div>
                <button class="btn btn-primary" name="action" value="cert_exam_passed" data-busy="Making the certificates…">Make the certificates</button>
              </form>
              <p class="small muted" style="margin:12px 0 0">One student: Results → “🏅 Certificate” next to their result.</p>
            </div>
            <div class="card" style="margin-top:24px" id="design">
              <h2>Design</h2>
              <form method="post" action="admin.php">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                <div class="grid grid-2">
                  <div class="field"><label for="d-org">Name at the top</label>
                    <input type="text" id="d-org" name="cert_org" maxlength="120" value="<?= h($settings['cert_org'] ?? '') ?>" placeholder="<?= h($opts['org']) ?>"></div>
                  <div class="field"><label for="d-title">Usual certificate</label>
                    <input type="text" id="d-title" name="cert_title" maxlength="120" list="c-titles" value="<?= h($settings['cert_title'] ?? '') ?>" placeholder="<?= h(CERT_TITLES[0]) ?>"></div>
                  <div class="field"><label for="d-signer">Signed by</label>
                    <input type="text" id="d-signer" name="cert_signer" maxlength="100" value="<?= h($settings['cert_signer'] ?? '') ?>" placeholder="e.g. A. Sharma"></div>
                  <div class="field"><label for="d-role">Their role</label>
                    <input type="text" id="d-role" name="cert_signer_role" maxlength="100" value="<?= h($settings['cert_signer_role'] ?? '') ?>" placeholder="Director"></div>
                  <div class="field"><label for="d-design">Design</label>
                    <select id="d-design" name="cert_design"><?php foreach (CERT_DESIGN_CHOICES as $v => $label): ?><option value="<?= $v ?>"<?= $opts['design'] === $v ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select></div>
                </div>
                <div class="field field-check"><label><input type="checkbox" name="cert_auto" value="1"<?= $opts['auto'] ? ' checked' : '' ?>>
                  🤖 Make certificates by themselves: the moment a logged-in student’s exam ends, their certificate is made from their marks
                  (90%+ Excellence, 75%+ Merit, a pass Achievement)</label></div>
                <div class="field field-check"><label><input type="checkbox" name="cert_mail" value="1"<?= $opts['mail'] ? ' checked' : '' ?>>
                  📧 Email each one to the student, at the address they registered with</label></div>
                <div class="field field-check"><label><input type="checkbox" name="cert_participation" value="1"<?= $opts['participation'] ? ' checked' : '' ?>>
                  🎗️ Students who finish an exam but do not pass get a Certificate of Participation</label></div>
                <div class="field field-check"><label><input type="checkbox" name="cert_ai" value="1"<?= $opts['ai'] ? ' checked' : '' ?>>
                  ✨ The AI (Gemini first) writes the wording of each new certificate from the student’s name, class, subject, chapter, marks and percentage, and (with “Let the AI choose”) picks the design that suits it. The certificate is ready at once; the AI’s wording appears on it a few seconds later.</label>
                  <?php if (!$aiReady): ?><span class="small muted">Needs a free Google Gemini key in Settings; until then a plain wording is used.</span><?php endif; ?></div>
                <button class="btn btn-primary btn-sm" name="action" value="cert_settings">Save the design</button>
              </form>
              <div class="cert-preview" role="group" aria-label="Preview"><?= cert_render($sample, $opts) ?></div>
            </div>
          </div>
        </div>

        <div class="admin-section">
          <form class="admin-filter" method="get" action="admin.php" role="search">
            <input type="hidden" name="view" value="certificates">
            <label class="visually-hidden" for="q">Search</label>
            <input type="search" id="q" name="q" value="<?= h($q) ?>" placeholder="Search number, name, email, exam…">
            <button class="btn btn-primary btn-sm" type="submit">Search</button>
            <?php if ($q !== '' || $examFilter): ?><a class="btn btn-ghost btn-sm" href="admin.php?view=certificates">Clear</a><?php endif; ?>
          </form>
          <p class="muted small"><?= count($rows) ?> of <?= count($all) ?> certificate(s), newest first.</p>
          <?php if (!$rows): ?>
            <div class="card"><p class="muted" style="margin:0"><?= $all ? 'Nothing matches your search.' : 'No certificates yet.' ?></p></div>
          <?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>Number</th><th>Name</th><th>Certificate</th><th>Date</th><th>Status</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody><?php foreach ($shown as $c): ?>
              <tr><td class="nowrap"><code><?= h($c['code']) ?></code></td>
                <td><strong><?= h($c['name']) ?></strong><?= $c['email'] !== '' ? '<br><a href="mailto:' . h($c['email']) . '">' . h($c['email']) . '</a>' : '' ?></td>
                <td><?= h($c['title']) ?><?= $c['ai_name'] !== '' ? ' <span class="tag" title="Wording written by ' . h($c['ai_name']) . '">✨ ' . h($c['ai_name']) . '</span>' : '' ?>
                  <?= $c['course'] !== '' ? '<br><span class="small muted">' . h($c['course']) . '</span>' : '' ?>
                  <?php $bits = array_filter([$c['class_level'] !== '' ? 'Class ' . $c['class_level'] : '', $c['subject'], $c['chapter'], $c['marks'], $c['percent'] !== '' ? $c['percent'] : $c['score']]); ?>
                  <?= $bits ? '<br><span class="small muted">' . h(implode(' · ', $bits)) . '</span>' : '' ?></td>
                <td class="nowrap"><?= h(cert_date_text($c['issued_on'])) ?></td>
                <td><?= $c['revoked'] ? '<span class="tag tag-red">Cancelled</span>' : '<span class="tag tag-green">Valid</span>' ?></td>
                <td class="admin-actions"><a class="btn btn-primary btn-sm" href="certificate.php?code=<?= h($c['code']) ?>" target="_blank" rel="noopener">Open</a>
                  <form method="post" action="admin.php"><?= admin_hidden($csrf, $back) ?><input type="hidden" name="code" value="<?= h($c['code']) ?>">
                    <?php if (!$c['revoked'] && $c['email'] !== ''): ?><button class="btn btn-ghost btn-sm" name="action" value="cert_email">Email</button><?php endif; ?>
                    <?php if (!$c['revoked'] && $aiReady): ?><button class="btn btn-ghost btn-sm" name="action" value="cert_reword" data-busy="Writing…" title="Write the title, line and message again with the AI">✨ Reword</button><?php endif; ?>
                    <button class="btn btn-ghost btn-sm" name="action" value="<?= $c['revoked'] ? 'cert_restore' : 'cert_revoke' ?>"><?= $c['revoked'] ? 'Make valid' : 'Cancel' ?></button></form>
                  <form method="post" action="admin.php" data-confirm="Delete certificate <?= h($c['code']) ?> of <?= h($c['name']) ?>? Its number stops working. (“Cancel” keeps it, marked not valid.)">
                    <?= admin_hidden($csrf, $back) ?><input type="hidden" name="code" value="<?= h($c['code']) ?>">
                    <button class="btn btn-ghost btn-sm admin-danger" name="action" value="cert_delete">Delete</button></form></td></tr>
            <?php endforeach; ?></tbody>
          </table></div>
          <?php endif; ?>
          <?= admin_pages(count($rows), $page, ['view' => 'certificates', 'q' => $q, 'exam' => $examFilter ?: '']) ?>
        </div>
<?php
}
