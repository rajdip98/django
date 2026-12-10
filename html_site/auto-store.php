<?php
/*
 * The AI automation, an add-on (Administrator → Add-ons → AI automation). With it on, the website
 * does its routine work by itself, a few minutes apart; each job can be switched off on its own
 * (Admin → AI Automation):
 *   payments      asks Razorpay and PhonePe about online payments whose buyer did not come back (pay-store.php)
 *   close_exams   finishes exams whose time ran out while the student was away, so results are ready
 *   feedback      the AI writes each student a short note after an exam: what went well, what to revise
 *   reminders     one friendly email to a buyer whose order has waited a day for payment
 *   replies       the AI answers contact messages that have no reply yet (as Messages → AI replies says)
 *   digest        a morning email to the admins: the last day in numbers, what is waiting, the AI's advice
 *   cleanup       removes orders never paid for 30 days, and old lines of the automation's log
 * The assistant (Admin → AI Automation): the admin writes what they want in plain words ("make a
 * 10-question Class 9 science test on atoms", "tell class 10 that Friday's exam starts at 10"). The AI
 * answers with a plan made of steps the website knows how to do; the admin ticks the steps and
 * presses Run. Nothing changes before that, and only those steps can be done.
 *
 * The jobs start when someone opens a page (at most every 5 minutes, after the page was sent), and
 * from cron.php when the hosting's cron calls it. Everything they do is written to site_auto_log.
 *
 * Loaded by site-layout.php, admin.php and cron.php. Not a page of its own.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/site-layout.php';   // exams, certificates, the shop (wallet, online payment), notices and messages, fmt_num
require_once __DIR__ . '/reply-store.php';   // the AI's replies to contact messages

const AUTO_TICK_SECONDS = 300;            // pages start the jobs at most this often
const AUTO_RUN_SECONDS = 60;              // one round stops starting new jobs after this long
const AUTO_JOBS = [
    // job => [title, what it does, how often it looks (seconds)]
    'payments' => ['Check online payments', 'Asks Razorpay and PhonePe about orders whose buyer went to pay online but did not come back to the website, and unlocks the ones that were paid (the automatic transaction check in Shop does this too, even with the AI automation off).', 300],
    'close_exams' => ['Finish exams left open', 'An exam whose time ran out while the student was away (phone off, tab closed) is marked and saved, so the result, certificate and feedback are ready.', 600],
    'feedback' => ['Feedback after each exam', 'The AI writes each student a short, kind note on their exam: what went well, which topics to revise and one tip for each. It shows with the result.', 600],
    'reminders' => ['Remind unpaid orders', 'One friendly email to a student whose exam fee or shop order has waited a day for payment, with the link to pay.', 3600],
    'replies' => ['Answer contact messages', 'The AI writes a reply to each contact message that has none yet (for example when the AI was busy when it came). It is sent or kept as a draft, as Messages → AI replies says.', 900],
    'digest' => ['Daily report by email', 'Every morning the admins get an email: new students, exams taken, payments, what is waiting for them, what the automation did, and the AI’s advice for the day.', 3600],
    'cleanup' => ['Tidy up', 'Removes orders that were never paid in ' . 30 . ' days (nobody can pay them any more), and log lines older than 90 days.', 86400],
];
const AUTO_DIGEST_HOUR = 7;               // the daily report goes after 7 in the morning (India time)
const AUTO_TZ = 'Asia/Kolkata';
const AUTO_FEEDBACK_SECONDS = 60;         // the AI's time for one note
const AUTO_FEEDBACK_PER_RUN = 3;
const AUTO_FEEDBACK_TRIES = 3;           // a note the AI could not write is tried at most this often
const AUTO_FEEDBACK_RETRY_SECONDS = 3600; // and at most once an hour
const AUTO_LOG_KEEP_DAYS = 90;
const AUTO_UNPAID_DAYS = 30;
const AUTO_PLAN_STEPS = 8;                // the most steps in one plan of the assistant
const AUTO_PLAN_QUESTIONS = 40;           // the most questions the assistant writes for one exam

/* ------------------------------------------------------------------ switches ---- */

function auto_on($settings = null) {
    return site_addon('automation', $settings);
}

/* The jobs the admin switched off (setting auto_off: a list with commas). */
function auto_off_jobs($settings) {
    return array_values(array_filter(array_map('trim', explode(',', (string) ($settings['auto_off'] ?? ''))), 'strlen'));
}

function auto_job_on($settings, $job) {
    return auto_on($settings) && isset(AUTO_JOBS[$job]) && !in_array($job, auto_off_jobs($settings), true);
}

/* ------------------------------------------------------------------ state ---- */

/* When each job last ran, and where the website was last opened (for cron.php): a small file in the private folder. */
function auto_state_file() {
    $dir = contact_storage_dir();
    return $dir ? $dir . '/auto-state.json' : null;
}

function auto_state() {
    $file = auto_state_file();
    $data = $file && is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
    return is_array($data) ? $data : [];
}

/* Changes the state with $change (it gets the state and returns it changed), under a lock. */
function auto_state_change($change) {
    $file = auto_state_file();
    if (!$file || !($fh = @fopen($file, 'c+'))) {
        return false;
    }
    flock($fh, LOCK_EX);
    $data = json_decode((string) stream_get_contents($fh), true);
    $data = $change(is_array($data) ? $data : []);
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($data));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
    @chmod($file, 0600);
    return true;
}

/* ------------------------------------------------------------------ the log ---- */

/* One line of the automation's log (Admin → AI Automation → What the AI did). Never stops the work. */
function auto_log($job, $status, $title, $detail = '', $ai = '') {
    try {
        if ($status === 'error' && db_one('SELECT id FROM site_auto_log WHERE job = ? AND status = ? AND title = ? AND created_at > ? LIMIT 1',
                                          [text_cut((string) $job, 20), 'error', text_cut(form_one_line($title, 255), 255), date('Y-m-d H:i:s', time() - 3600)])) {
            return;                                        // the same error was logged within the hour
        }
        db_insert('site_auto_log', [
            'id' => store_seq_id(), 'created_at' => db_now(), 'job' => text_cut((string) $job, 20),
            'status' => in_array($status, ['ok', 'error', 'info'], true) ? $status : 'info',
            'title' => text_cut(form_one_line($title, 255), 255), 'detail' => text_cut((string) $detail, 8000), 'ai_name' => text_cut((string) $ai, 20),
        ]);
    } catch (Throwable $e) {
        error_log('Student Cart Online: automation log: ' . $e->getMessage());
    }
}

/*
 * One clear line when every AI is resting (no credit, a wrong key, too busy), instead of an error for
 * each message or exam: says why and what to do. Written at most once an hour.
 */
function auto_log_ai_resting($job, $settings) {
    $why = ai_resting($settings);
    if ($why === '') {
        return;
    }
    $fix = preg_match('/credit/i', $why) ? ' Add credit at console.anthropic.com → Plans & Billing, or add a free Google Gemini key in Settings.'
         : (preg_match('/key/i', $why) ? ' Check the AI key in Settings.' : ' The jobs go on by themselves once it is back.');
    auto_log($job, 'error', 'The AI is not available, so this job waits' . '. ' . trim($fix), $why);
}

function auto_log_list($limit = 100, $job = '') {
    return $job !== '' ? db_all('SELECT * FROM site_auto_log WHERE job = ? ORDER BY created_at DESC, id DESC LIMIT ' . max(1, (int) $limit), [$job])
                       : db_all('SELECT * FROM site_auto_log ORDER BY created_at DESC, id DESC LIMIT ' . max(1, (int) $limit));
}

/* ------------------------------------------------------------------ running ---- */

/*
 * Called at the end of every page (site-layout.php: page_end, and admin.php): when the automation is
 * on and its last round was more than AUTO_TICK_SECONDS ago, a new round runs after the page is sent.
 */
function auto_maybe_tick() {
    try {
        $settings = contact_settings();
        if (!auto_on($settings) || !empty($GLOBALS['auto_ticking']) || PHP_SAPI === 'cli') {
            return;
        }
        $dir = contact_storage_dir();
        if (!$dir) {
            return;
        }
        $mark = $dir . '/auto-tick';
        $last = is_file($mark) ? (int) @filemtime($mark) : 0;
        if (time() - $last < AUTO_TICK_SECONDS) {
            return;
        }
        @touch($mark);
        site_after_response(function () use ($settings) {
            auto_tick($settings);
        });
    } catch (Throwable $e) {
        error_log('Student Cart Online: automation: ' . $e->getMessage());
    }
}

/*
 * The website's address, for the links in the automation's emails. It is kept when someone signed in to
 * the admin opens a page there (admin.php), so a visitor's request (which may name any host) never sets
 * it, and cron.php, which has no web address of its own, knows it too.
 */
function auto_remember_site() {
    if (PHP_SAPI === 'cli') {
        return;
    }
    $where = ['host' => strtolower(preg_replace('/[^A-Za-z0-9.:\-]/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''))),
              'https' => site_https(), 'dir' => rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/')];
    if ($where['host'] !== '' && (auto_state()['site'] ?? null) !== $where) {
        auto_state_change(function ($s) use ($where) { $s['site'] = $where; return $s; });
    }
}

/* Makes the links in this round's emails use the kept address. Returns $_SERVER as it was, to put back. */
function auto_use_site() {
    $before = $_SERVER;
    $site = auto_state()['site'] ?? null;
    if (is_array($site) && (string) ($site['host'] ?? '') !== '') {
        $_SERVER['HTTP_HOST'] = (string) $site['host'];
        $_SERVER['HTTPS'] = !empty($site['https']) ? 'on' : 'off';
        $_SERVER['SERVER_PORT'] = !empty($site['https']) ? '443' : '80';
        unset($_SERVER['HTTP_X_FORWARDED_PROTO']);
        $_SERVER['SCRIPT_NAME'] = (string) ($site['dir'] ?? '') . '/cron.php';
    }
    return $before;
}

/*
 * One round: every job that is on and due runs (in AUTO_JOBS's order), until AUTO_RUN_SECONDS have
 * passed. Only one round runs at a time. $only: run just this job, now, even when it is not due or is
 * switched off (the admin's "Run now", the assistant). Returns [job => what it did].
 */
function auto_tick($settings, $only = '') {
    $dir = contact_storage_dir();
    $lock = $dir ? @fopen($dir . '/auto.lock', 'c') : false;
    if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) {
        fclose($lock);
        return ['' => 'Another round of the automation is running just now. Please try again in a minute.'];
    }
    $GLOBALS['auto_ticking'] = true;
    @ignore_user_abort(true);
    @set_time_limit(300);
    $server = auto_use_site();
    $start = time();
    $state = auto_state();
    $done = [];
    foreach (array_keys(AUTO_JOBS) as $job) {
        if ($only !== '' ? $job !== $only : (!auto_job_on($settings, $job) || $start - (int) ($state['last'][$job] ?? 0) < AUTO_JOBS[$job][2])) {
            continue;
        }
        if ($only === '' && time() - $start > AUTO_RUN_SECONDS) {
            break;                                         // the rest wait for the next round
        }
        try {
            $done[$job] = auto_run_job($settings, $job, $only !== '');
        } catch (Throwable $e) {
            $done[$job] = 'Stopped by a problem: ' . $e->getMessage();
            auto_log($job, 'error', AUTO_JOBS[$job][0] . ': stopped by a problem', $e->getMessage());
        }
        auto_state_change(function ($s) use ($job) { $s['last'][$job] = time(); return $s; });
    }
    auto_state_change(function ($s) { $s['tick'] = time(); return $s; });
    $_SERVER = $server;
    $GLOBALS['auto_ticking'] = false;
    if ($lock) {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    return $done;
}

/* Runs one job ($now: the admin asked for it now). Returns what it did, in words ('' when there was nothing to do). */
function auto_run_job($settings, $job, $now = false) {
    switch ($job) {
        case 'payments':
            return auto_job_payments($settings);
        case 'close_exams':
            return auto_job_close_exams();
        case 'feedback':
            return auto_job_feedback($settings);
        case 'reminders':
            return auto_job_reminders($settings);
        case 'replies':
            return auto_job_replies($settings);
        case 'digest':
            return auto_job_digest($settings, $now);
        case 'cleanup':
            return auto_job_cleanup($settings);
    }
    return '';
}

/* ------------------------------------------------------------------ the jobs ---- */

function auto_job_payments($settings) {
    if (!pay_online_on($settings)) {
        return '';
    }
    $paid = pay_online_sync_open($settings, 10);          // each one unlocked is logged by pay_online_paid
    return $paid ? $paid . ' online payment(s) unlocked.' : '';
}

function auto_job_close_exams() {
    $rows = db_all("SELECT id FROM site_attempts WHERE status = 'open' AND deadline < ? ORDER BY deadline LIMIT 25", [time() - EXAM_GRACE_SECONDS]);
    $closed = [];
    foreach ($rows as $r) {
        $a = attempt_get($r['id']);
        if ($a && $a['status'] === 'open') {
            $a = attempt_finish_if_expired($a);
            if ($a['status'] === 'done') {
                $closed[] = $a['name'] . ' – ' . $a['exam_title'] . ' (' . fmt_num($a['percent']) . '%)';
            }
        }
    }
    if ($closed) {
        auto_log('close_exams', 'ok', count($closed) . ' exam(s) finished after their time ran out', implode("\n", $closed));
    }
    return $closed ? count($closed) . ' exam(s) finished.' : '';
}

function auto_job_feedback($settings) {
    if (!ai_keys($settings) || !function_exists('curl_init') || ai_resting($settings) !== '') {
        return '';                                         // no AI, or every AI is resting (e.g. no credit): try later
    }
    $rows = db_all("SELECT a.id FROM site_attempts a LEFT JOIN site_feedback f ON f.attempt_id = a.id " .
                   "WHERE a.status = 'done' AND a.submitted > ? AND (f.attempt_id IS NULL OR " .
                   "(f.body = '' AND f.ai_name IN ('fail:1', 'fail:2') AND f.created_at < ?)) ORDER BY a.submitted DESC LIMIT " . AUTO_FEEDBACK_PER_RUN,
                   [time() - 2 * 86400, date('Y-m-d H:i:s', time() - AUTO_FEEDBACK_RETRY_SECONDS)]);
    $n = 0;
    foreach ($rows as $r) {
        $n += auto_feedback_write($settings, $r['id']) ? 1 : 0;
    }
    return $n ? $n . ' feedback note(s) written.' : '';
}

function auto_job_reminders($settings) {
    $rows = db_all("SELECT * FROM site_orders WHERE status = 'awaiting_payment' AND reminded = 0 AND product_id <> ? AND created_at < ? AND created_at > ? " .
                   'ORDER BY created_at LIMIT 20', [WALLET_ITEM, date('Y-m-d H:i:s', time() - 86400), date('Y-m-d H:i:s', time() - 7 * 86400)]);
    $sent = [];
    foreach ($rows as $r) {
        $order = shop_order_from_row($r);
        if (db_run('UPDATE site_orders SET reminded = 1 WHERE id = ? AND reminded = 0', [$order['id']])->rowCount() !== 1) {
            continue;                                      // another round sent it a moment ago
        }
        if (auto_mail_reminder($settings, $order)) {
            $sent[] = $order['name'] . ' <' . $order['email'] . '> – ' . $order['product_title'] . ' (' . shop_rupees($order['amount_paise']) . ')';
        }
    }
    if ($sent) {
        auto_log('reminders', 'ok', count($sent) . ' payment reminder(s) emailed', implode("\n", $sent));
    }
    return $sent ? count($sent) . ' reminder(s) emailed.' : '';
}

function auto_mail_reminder($settings, $order) {
    $ways = pay_ways_text($settings);
    $body = 'Dear ' . ($order['name'] !== '' ? $order['name'] : 'student') . ",\n\n" .
            'On ' . date('j M', strtotime($order['created_at'])) . ' you started an order for “' . $order['product_title'] . '” (' . shop_rupees($order['amount_paise']) .
            "), but it is not paid yet.\n\nTo finish it, open: " . shop_site_url('order.php?id=' . $order['id']) . "\n" .
            ($ways !== '' ? $ways . ".\n" : '') .
            "\nIf you already paid by UPI, please send the UTR on that page so we can find your payment.\n" .
            "Changed your mind? Then just ignore this email.\n\nStudent Cart Online\n";
    return form_mail($settings, $order['email'], 'Your order is waiting: ' . $order['product_title'], $body);
}

function auto_job_replies($settings) {
    if (reply_mode($settings) === 'off' || !ai_keys($settings) || !function_exists('curl_init') || ai_resting($settings) !== '') {
        return '';                                         // no AI, or every AI is resting (e.g. no credit): try later
    }
    $rows = db_all("SELECT m.id FROM site_messages m LEFT JOIN site_replies r ON r.message_id = m.id " .
                   "WHERE m.answered_at IS NULL AND m.created_at > ? AND r.id IS NULL ORDER BY m.seq DESC LIMIT 3",
                   [date('Y-m-d H:i:s', time() - 3 * 86400)]);
    $did = ['sent' => 0, 'draft' => 0];
    foreach ($rows as $r) {
        list($what, $text) = reply_with_ai($settings, $r['id'], true);
        if ($what === 'error') {
            if (ai_resting($settings) !== '') {
                auto_log_ai_resting('replies', $settings);
            } else {
                auto_log('replies', 'error', 'The AI could not answer a message', $text);
            }
            break;
        }
        $did[$what]++;
        $msg = reply_message($r['id']);
        auto_log('replies', 'ok', ($what === 'sent' ? 'Answered ' : 'Drafted a reply to ') . ($msg ? $msg['name'] . ' (' . $msg['topic'] . ')' : 'a message'), $text);
    }
    return $did['sent'] + $did['draft'] ? trim(($did['sent'] ? $did['sent'] . ' message(s) answered. ' : '') . ($did['draft'] ? $did['draft'] . ' draft(s) written.' : '')) : '';
}

/* The day in India: [date Y-m-d, hour]. */
function auto_local_now() {
    $d = new DateTime('now', new DateTimeZone(AUTO_TZ));
    return [$d->format('Y-m-d'), (int) $d->format('G')];
}

/* The last day in numbers, for the daily report and the assistant. */
function auto_day_numbers($since) {
    $sinceText = date('Y-m-d H:i:s', $since);
    $paid = db_all("SELECT pay_method, COUNT(*) AS n, COALESCE(SUM(amount_paise), 0) AS paise FROM site_orders WHERE status = 'approved' AND decided_at >= ? GROUP BY pay_method", [$sinceText]);
    $money = ['' => [0, 0], 'wallet' => [0, 0], 'online' => [0, 0]];
    foreach ($paid as $p) {
        $money[(string) $p['pay_method']] = [(int) $p['n'], (int) $p['paise']];
    }
    $exams = db_one("SELECT COUNT(*) AS n, COALESCE(AVG(percentage), 0) AS avg_pct, COALESCE(SUM(CASE WHEN passed = 1 THEN 1 ELSE 0 END), 0) AS passed " .
                    "FROM site_attempts WHERE status = 'done' AND submitted >= ?", [$since]);
    $waiting = 0;
    foreach (form_rows('messages') as $m) {
        $waiting += $m['answered'] ? 0 : 1;
    }
    return [
        'new_students' => (int) db_value('SELECT COUNT(*) FROM site_students WHERE created_at >= ?', [$sinceText]),
        'exams_taken' => (int) ($exams['n'] ?? 0), 'average_percent' => round((float) ($exams['avg_pct'] ?? 0), 1), 'passed' => (int) ($exams['passed'] ?? 0),
        'paid_upi' => $money[''], 'paid_online' => $money['online'], 'paid_wallet' => $money['wallet'],
        'payments_to_check' => shop_count_to_check(),
        'unpaid_orders' => (int) db_value("SELECT COUNT(*) FROM site_orders WHERE status = 'awaiting_payment' AND created_at >= ?", [$sinceText]),
        'messages_waiting' => $waiting,
        'open_exams' => (int) db_value('SELECT COUNT(*) FROM site_exams WHERE published = 1'),
        'automation_errors' => (int) db_value("SELECT COUNT(*) FROM site_auto_log WHERE status = 'error' AND created_at >= ?", [$sinceText]),
        'automation_done' => array_map(function ($r) { return $r['title']; },
                                       db_all("SELECT title FROM site_auto_log WHERE status = 'ok' AND created_at >= ? ORDER BY created_at DESC LIMIT 15", [$sinceText])),
    ];
}

function auto_numbers_text($n) {
    $lines = [
        'New students: ' . $n['new_students'],
        'Exams taken: ' . $n['exams_taken'] . ($n['exams_taken'] ? ' (average ' . $n['average_percent'] . '%, ' . $n['passed'] . ' passed)' : ''),
        'Payments approved – UPI: ' . $n['paid_upi'][0] . ' (' . shop_rupees($n['paid_upi'][1]) . '), online: ' . $n['paid_online'][0] .
            ' (' . shop_rupees($n['paid_online'][1]) . '), from wallets: ' . $n['paid_wallet'][0] . ' (' . shop_rupees($n['paid_wallet'][1]) . ')',
        'UPI payments waiting for you to check: ' . $n['payments_to_check'],
        'Orders started but not paid: ' . $n['unpaid_orders'],
        'Contact messages not answered: ' . $n['messages_waiting'],
        'Exams open: ' . $n['open_exams'],
        'Automation problems: ' . $n['automation_errors'],
    ];
    if ($n['automation_done']) {
        $lines[] = "What the automation did:\n  - " . implode("\n  - ", $n['automation_done']);
    }
    return implode("\n", $lines);
}

const AUTO_DIGEST_SYSTEM = <<<'TXT'
You write the morning report of an online exam and study-material website for school students in India, for its owner.
You get the numbers of the last 24 hours. Write:
- "summary": 2 to 4 plain sentences on how the day went, using only the numbers given (never invent any).
- "advice": 1 to 4 short, practical things the owner could do today, each based on a number given (for example: payments waiting to be checked, messages not answered, a low average score). An empty list when nothing needs doing.
Simple English, no markdown.
TXT;

/* The morning report. $now: send it now even if it went today (the admin's "Run now"). */
function auto_job_digest($settings, $now = false) {
    list($today, $hour) = auto_local_now();
    $state = auto_state();
    if (!$now && (($state['digest'] ?? '') === $today || $hour < AUTO_DIGEST_HOUR)) {
        return '';
    }
    $to = trim((string) ($settings['auto_digest_to'] ?? '')) ?: shop_admin_emails($settings);
    if ($to === '') {
        return '';
    }
    auto_state_change(function ($s) use ($today) { $s['digest'] = $today; return $s; });
    $n = auto_day_numbers(time() - 86400);
    $numbers = auto_numbers_text($n);
    $summary = '';
    $ai = '';
    if (ai_keys($settings) && function_exists('curl_init')) {
        list($d, , , $ai) = ai_run($settings, [
            'system' => AUTO_DIGEST_SYSTEM, 'file' => null, 'temperature' => 0.3, 'max_tokens' => 1500, 'timeout' => 60,
            'schema' => ['type' => 'object', 'properties' => ['summary' => ['type' => 'string'], 'advice' => ['type' => 'array', 'items' => ['type' => 'string']]],
                         'required' => ['summary', 'advice'], 'additionalProperties' => false],
            'example' => ['summary' => '…', 'advice' => ['…']],
            'prompt' => "THE LAST 24 HOURS\n" . $numbers . "\n\nWrite the report.",
            'check' => function ($text) {
                $d = ai_json($text);
                return $d && trim((string) ($d['summary'] ?? '')) !== '' ? [$d, ''] : [null, 'The answer could not be read.'];
            },
        ]);
        if ($d) {
            $summary = text_cut(trim((string) $d['summary']), 1500);
            $advice = array_slice(array_filter(array_map(function ($a) { return form_one_line($a, 300); }, (array) ($d['advice'] ?? [])), 'strlen'), 0, 4);
            if ($advice) {
                $summary .= "\n\nToday you could:\n- " . implode("\n- ", $advice);
            }
        }
    }
    $body = "Good morning!\n\n" . ($summary !== '' ? $summary . "\n\n" : '') . "THE LAST 24 HOURS\n" . $numbers . "\n\n" .
            'Open the admin: ' . shop_site_url('admin.php') . "\n\n" .
            "(This is the AI automation's daily report. Switch it off in Admin → AI Automation.)\n";
    $sent = form_mail($settings, $to, 'Daily report – ' . date('j M Y', strtotime($today)) . ' – Student Cart Online', $body);
    auto_log('digest', $sent ? 'ok' : 'error', $sent ? 'Daily report emailed to ' . $to : 'The daily report could not be emailed (PHP mail)', $body, $ai);
    return $sent ? 'Daily report emailed.' : 'The daily report could not be emailed.';
}

function auto_job_cleanup($settings) {
    $old = date('Y-m-d H:i:s', time() - AUTO_UNPAID_DAYS * 86400);
    $rows = db_all("SELECT * FROM site_orders WHERE status = 'awaiting_payment' AND created_at < ? AND utr = '' LIMIT 200", [$old]);
    $removed = 0;
    foreach ($rows as $r) {
        $order = shop_order_from_row($r);
        if ($order['gw_link'] !== '') {
            if (!($order['gw_via'] === 'phonepe' ? pp_on($settings) : gw_on($settings))) {
                continue;                                  // cannot ask the gateway: kept
            }
            list($state) = $order['gw_via'] === 'phonepe' ? pp_check($settings, $order) : gw_check_link($settings, $order);
            $state = $state === 'failed' ? 'open' : $state;
            if ($state !== 'open') {
                continue;                                  // paid after all, or the gateway could not say
            }
        }
        $removed += db_run("DELETE FROM site_orders WHERE id = ? AND status = 'awaiting_payment'", [$order['id']])->rowCount();
    }
    $logs = db_run('DELETE FROM site_auto_log WHERE created_at < ?', [date('Y-m-d H:i:s', time() - AUTO_LOG_KEEP_DAYS * 86400)])->rowCount();
    if ($removed) {
        auto_log('cleanup', 'ok', $removed . ' order(s) never paid in ' . AUTO_UNPAID_DAYS . ' days were removed');
    }
    return $removed || $logs ? trim(($removed ? $removed . ' unpaid order(s) removed. ' : '') . ($logs ? $logs . ' old log line(s) removed.' : '')) : '';
}

/* ------------------------------------------------------------------ feedback ---- */

const AUTO_FEEDBACK_SYSTEM = <<<'TXT'
You are a kind, encouraging teacher on an online exam website for school students in India. A student has just finished a practice exam. Write them a short personal note about it.

Rules:
- Start with "Dear" and the student's first name. Plain text, no markdown, no headings, no lists with symbols.
- 60 to 140 words, in simple English a school student understands.
- Say honestly how it went (use the score given), name one or two things they did well, and name the topics or questions to revise, with one concrete tip for each.
- Use only the facts given. Never invent marks, ranks, topics or questions.
- When the exam hides the correct answers, do not tell them the correct answers: point to the topic to revise instead.
- End with one sentence of encouragement for the next attempt.
TXT;

/* After an exam ends (exam-store.php: attempt_after_finish): the note is written after the page is sent. */
function auto_after_exam($attempt) {
    $settings = contact_settings();
    if (!empty($GLOBALS['auto_ticking']) || !auto_job_on($settings, 'feedback') || !ai_keys($settings) || !function_exists('curl_init')) {
        return;                                            // (inside a round, the feedback job of that round writes it)
    }
    $id = $attempt['id'];
    site_after_response(function () use ($settings, $id) {
        auto_feedback_write($settings, $id);
    });
}

/* The note of a finished attempt: ['body', 'ai_name', …]; false while it is being written; null when there is none. */
function auto_feedback_for($attempt) {
    $row = db_one('SELECT * FROM site_feedback WHERE attempt_id = ?', [$attempt['id']]);
    if ($row && trim((string) $row['body']) !== '') {
        return $row;
    }
    $settings = contact_settings();
    $recent = time() - (int) $attempt['submitted'] < 180;
    return $recent && auto_job_on($settings, 'feedback') && ai_keys($settings) ? false : null;
}

/* What the AI is told about the attempt. */
function auto_feedback_prompt($attempt, $firstName) {
    $answers = (array) $attempt['answers'];
    $show = !empty($attempt['show_answers']);
    $right = [];
    $revise = [];
    foreach ($attempt['questions'] as $n => $q) {
        $given = array_key_exists($q['id'], $answers) ? $answers[$q['id']] : null;
        $ok = $given !== null && ($q['type'] === 'fill_blank' ? exam_text_answer_ok($given, $q['answer']) : (int) $given === (int) $q['answer']);
        $label = 'Q' . ($n + 1) . (($q['topic'] ?? '') !== '' ? ' [' . $q['topic'] . ']' : '') . (($q['level'] ?? '') !== '' ? ' (' . $q['level'] . ')' : '');
        if ($ok) {
            $right[] = $label;
            continue;
        }
        $theirs = $given === null ? 'not answered' : ($q['type'] === 'fill_blank' ? (string) $given : (string) ($q['options'][(int) $given] ?? ''));
        $correct = $q['type'] === 'fill_blank' ? str_replace('|', ' / ', (string) $q['answer']) : (string) ($q['options'][(int) $q['answer']] ?? '');
        $revise[] = $label . ': ' . text_cut($q['text'], 300) . "\n   Their answer: " . text_cut($theirs, 150) .
                    ($show ? "\n   Correct answer: " . text_cut($correct, 150) . ($q['explanation'] !== '' ? "\n   Explanation: " . text_cut($q['explanation'], 300) : '') : '');
    }
    $taken = max(0, (int) $attempt['submitted'] - (int) $attempt['started']);
    return "Student's first name: $firstName\n" .
           'Exam: ' . $attempt['exam_title'] . "\n" .
           'Score: ' . fmt_num($attempt['score']) . ' of ' . (int) $attempt['total'] . ' marks (' . fmt_num($attempt['percent']) . '%); pass mark ' .
           (int) $attempt['pass_percent'] . '%: ' . ($attempt['passed'] ? 'passed' : 'not passed') . "\n" .
           'Correct: ' . (int) $attempt['correct'] . ', wrong: ' . (int) $attempt['wrong'] . ', not answered: ' . (int) $attempt['unanswered'] .
           '; time taken: ' . intdiv($taken, 60) . " min\n" .
           'The exam shows the correct answers to the student: ' . ($show ? 'yes' : 'NO – do not reveal them') . "\n\n" .
           'Answered correctly: ' . ($right ? implode(', ', array_slice($right, 0, 40)) : 'none') . "\n\n" .
           "To revise:\n" . ($revise ? implode("\n", array_slice($revise, 0, 25)) : 'nothing – every question was right') . "\n\nWrite the note.";
}

/*
 * Writes the AI's note on a finished attempt (once: the row is claimed first, so two rounds do not
 * both write it). Emails it to the student when the admin wants that. Returns true when written.
 */
function auto_feedback_write($settings, $attemptId) {
    $a = attempt_get($attemptId);
    if (!$a || $a['status'] !== 'done') {
        return false;
    }
    $tries = 0;                                            // failed tries before this one (ai_name 'fail:N')
    try {
        db_insert('site_feedback', ['attempt_id' => $a['id'], 'email' => strtolower($a['email']), 'body' => '', 'ai_name' => '', 'emailed' => 0, 'created_at' => db_now()]);
    } catch (PDOException $e) {
        if (!db_is_duplicate($e)) {
            throw $e;
        }
        $row = db_one('SELECT body, ai_name, created_at FROM site_feedback WHERE attempt_id = ?', [$a['id']]);
        $tries = $row && preg_match('/^fail:(\d+)$/', (string) $row['ai_name'], $m) ? (int) $m[1] : 0;
        if (!$row || trim((string) $row['body']) !== '' || $tries >= AUTO_FEEDBACK_TRIES
            || strtotime((string) $row['created_at']) > time() - ($tries ? AUTO_FEEDBACK_RETRY_SECONDS : 600)
            || db_run("UPDATE site_feedback SET created_at = ? WHERE attempt_id = ? AND body = '' AND created_at = ?",
                      [db_now(), $a['id'], $row['created_at']])->rowCount() !== 1) {
            return false;                                  // written, given up, or being written by another round
        }
    }
    $student = student_get($a['email']);
    $first = $student && $student['first_name'] !== '' ? $student['first_name'] : (explode(' ', trim($a['name']))[0] ?: 'student');
    list($d, $error, , $ai) = ai_run($settings, [
        'system' => AUTO_FEEDBACK_SYSTEM, 'file' => null, 'temperature' => 0.5, 'max_tokens' => 1200, 'timeout' => AUTO_FEEDBACK_SECONDS,
        'schema' => ['type' => 'object', 'properties' => ['feedback' => ['type' => 'string']], 'required' => ['feedback'], 'additionalProperties' => false],
        'example' => ['feedback' => 'Dear …, …'],
        'prompt' => auto_feedback_prompt($a, $first),
        'check' => function ($text) {
            $d = ai_json($text);
            $f = trim((string) ($d['feedback'] ?? ''));
            return $f !== '' && strlen($f) <= 4000 ? [$f, ''] : [null, 'The note could not be read.'];
        },
    ]);
    if (!$d) {
        $tries++;                                          // kept as 'fail:N': tried again later, at most AUTO_FEEDBACK_TRIES times
        db_run("UPDATE site_feedback SET ai_name = ?, created_at = ? WHERE attempt_id = ? AND body = ''", ['fail:' . $tries, db_now(), $a['id']]);
        if ($tries >= AUTO_FEEDBACK_TRIES || ai_resting($settings) === '') {
            auto_log('feedback', 'error', 'Feedback for ' . $a['name'] . ' (' . $a['exam_title'] . ') could not be written' .
                     ($tries >= AUTO_FEEDBACK_TRIES ? ' (gave up after ' . $tries . ' tries)' : ' (will try again later)'), $error);
        } else {
            auto_log_ai_resting('feedback', $settings);
        }
        return false;
    }
    $body = text_cut(str_replace("\r", '', $d), 3000);
    db_update('site_feedback', ['body' => $body, 'ai_name' => form_one_line($ai, 20)], ['attempt_id' => $a['id']]);
    $mailed = false;
    if (($settings['auto_feedback_mail'] ?? '0') === '1') {
        $mailed = form_mail($settings, $a['email'], 'Feedback on your exam: ' . $a['exam_title'],
                            $body . "\n\nSee your answers: " . shop_site_url('exam.php?result=' . $a['id']) . "\n\nStudent Cart Online\n");
        if ($mailed) {
            db_update('site_feedback', ['emailed' => 1], ['attempt_id' => $a['id']]);
        }
    }
    auto_log('feedback', 'ok', 'Feedback written for ' . $a['name'] . ' – ' . $a['exam_title'] . ' (' . fmt_num($a['percent']) . '%)' . ($mailed ? ', emailed' : ''), $body, $ai);
    return true;
}

/* ------------------------------------------------------------------ the assistant ---- */

const AUTO_ACTIONS = [
    'answer' => 'Answer (nothing changes)',
    'post_notice' => 'Post a notice',
    'send_message' => 'Message students',
    'create_exam' => 'Make an exam',
    'publish_exam' => 'Open or close an exam',
    'wallet_credit' => 'Add or take wallet money',
    'run_job' => 'Run an automation job now',
];

const AUTO_PLAN_SYSTEM = <<<'TXT'
You are the assistant of the owner of an online exam website for school students in India (exams, results, certificates, a shop for study material, a student wallet). The owner tells you in plain words what they want done. You answer with a plan: a short reply to the owner, and the steps the website should take. The owner reads the plan and chooses which steps to run; nothing happens before that.

The only steps you can use:
- answer: just tell the owner something (put it in "text"). Use it for questions about the website's numbers, using only the FACTS given.
- post_notice: a notice on the website's notice board. "title", "text" (the notice), "kind" (notice, event, holiday or exam), "date" (YYYY-MM-DD of the event, or "").
- send_message: a message to students, shown in their account and emailed. "audience" is one of: "all", "class:9" (a class), "class:9|A" (a class and section), "group:<group id>", "student:<email>". "title" is the subject, "text" the message.
- create_exam: a new multiple-choice exam, saved CLOSED unless "publish" is true and the owner asked to open it. "title", "class_level", "subject", "chapter", "board" (or ""), "duration" (minutes), "pass_percent", and "questions": each with "question", four "options", "answer" (the letter A–D of the right option), "explanation" (one sentence), "level" (easy, medium or hard) and "topic". Write correct, clear, school-level questions; at most 40.
- publish_exam: open ("publish": true) or close ("publish": false) the exam with id "exam_id" (from the FACTS).
- wallet_credit: add ("amount" > 0) or take ("amount" < 0) rupees in the wallet of the student with "email", with a note in "text".
- run_job: run an automation job now ("job": payments, close_exams, feedback, reminders, replies, digest or cleanup).

Rules:
- Use only these steps, at most 8. Fill every field; use "" , 0, false or [] for fields a step does not use.
- Use only ids, classes, groups and emails that appear in the FACTS. Never make up a student, an email or an exam id.
- If something cannot be done with these steps, say so in "reply" and suggest where in the admin the owner can do it.
- Each step's "summary" says in one plain line what it will do.
- Messages and notices: friendly, clear, short, correct English (or the language the owner writes in).
TXT;

function auto_plan_schema() {
    $str = ['type' => 'string'];
    $question = ['type' => 'object', 'properties' => [
        'question' => $str, 'options' => ['type' => 'array', 'items' => $str], 'answer' => $str, 'explanation' => $str, 'level' => $str, 'topic' => $str,
    ], 'required' => ['question', 'options', 'answer', 'explanation', 'level', 'topic'], 'additionalProperties' => false];
    $step = ['type' => 'object', 'properties' => [
        'action' => ['type' => 'string', 'enum' => array_keys(AUTO_ACTIONS)], 'summary' => $str, 'title' => $str, 'text' => $str,
        'kind' => $str, 'date' => $str, 'audience' => $str, 'exam_id' => ['type' => 'integer'], 'publish' => ['type' => 'boolean'],
        'class_level' => $str, 'subject' => $str, 'chapter' => $str, 'board' => $str, 'duration' => ['type' => 'integer'],
        'pass_percent' => ['type' => 'integer'], 'questions' => ['type' => 'array', 'items' => $question], 'email' => $str,
        'amount' => ['type' => 'number'], 'job' => $str,
    ], 'required' => ['action', 'summary', 'title', 'text', 'kind', 'date', 'audience', 'exam_id', 'publish', 'class_level', 'subject',
                      'chapter', 'board', 'duration', 'pass_percent', 'questions', 'email', 'amount', 'job'], 'additionalProperties' => false];
    return ['type' => 'object', 'properties' => ['reply' => $str, 'steps' => ['type' => 'array', 'items' => $step]],
            'required' => ['reply', 'steps'], 'additionalProperties' => false];
}

/* What the assistant knows about the website. */
function auto_facts($settings) {
    list($today) = auto_local_now();
    $lines = ['Today: ' . $today . ' (' . date('l', strtotime($today)) . ')', 'Website: ' . form_one_line($settings['site_name'] ?? 'Student Cart Online', 80)];
    try {
        $items = function_exists('school_items') ? school_items() : [];
        foreach (['class' => 'Classes', 'section' => 'Sections', 'subject' => 'Subjects'] as $k => $label) {
            if (!empty($items[$k])) {
                $lines[] = $label . ': ' . implode(', ', array_slice($items[$k], 0, 40));
            }
        }
        $byClass = [];
        foreach (db_all("SELECT class_level, COUNT(*) AS n FROM site_students GROUP BY class_level ORDER BY class_level") as $r) {
            $byClass[] = ($r['class_level'] !== '' ? 'class ' . $r['class_level'] : 'no class') . ': ' . (int) $r['n'];
        }
        $lines[] = 'Students: ' . ($byClass ? implode(', ', $byClass) : 'none yet');
        if (function_exists('groups_all')) {
            $groups = array_map(function ($g) { return 'id ' . $g['id'] . ' “' . $g['name'] . '” (' . count($g['members']) . ' students)'; }, groups_all());
            $lines[] = 'Groups: ' . ($groups ? implode('; ', array_slice($groups, 0, 30)) : 'none');
        }
        $exams = [];
        foreach (db_all('SELECT id, title, class_level, subject, chapter, published FROM site_exams ORDER BY id DESC LIMIT 60') as $e) {
            $n = (int) db_value('SELECT COUNT(*) FROM site_questions WHERE exam_id = ?', [(int) $e['id']]);
            $exams[] = 'id ' . (int) $e['id'] . ': “' . $e['title'] . '”' . ($e['class_level'] !== '' ? ', class ' . $e['class_level'] : '') .
                       ($e['subject'] !== '' ? ', ' . $e['subject'] : '') . ($e['chapter'] !== '' ? ', ' . $e['chapter'] : '') . ", $n questions, " .
                       ($e['published'] ? 'open' : 'closed');
        }
        $lines[] = "Exams (newest first):\n  " . ($exams ? implode("\n  ", $exams) : 'none yet');
        $lines[] = 'Wallet add-on: ' . (wallet_on($settings) ? 'on' : 'off') . '; online payment: ' . (gw_on($settings) ? 'Razorpay on' : 'Razorpay off') . ', ' . (pp_on($settings) ? 'PhonePe on' : 'PhonePe off');
        $lines[] = "Last 7 days:\n" . auto_numbers_text(auto_day_numbers(time() - 7 * 86400));
    } catch (Throwable $e) {
        $lines[] = '(Some facts could not be read: ' . $e->getMessage() . ')';
    }
    return implode("\n", $lines);
}

/* Asks the AI for a plan. Returns [plan (reply, steps), problem, AI's name]. */
function auto_plan($settings, $instruction) {
    $instruction = trim(text_cut(str_replace("\r", '', (string) $instruction), 3000));
    if ($instruction === '') {
        return [null, 'Please write what you want done.', ''];
    }
    if (!ai_keys($settings)) {
        return [null, 'Add an AI key in Settings first (Google Gemini is free).', ''];
    }
    list($d, $error, , $ai) = ai_run($settings, [
        'system' => AUTO_PLAN_SYSTEM, 'file' => null, 'temperature' => 0.3, 'max_tokens' => 16000, 'timeout' => 150,
        'schema' => auto_plan_schema(),
        'example' => ['reply' => '…', 'steps' => [['action' => 'post_notice', 'summary' => '…', 'title' => '…', 'text' => '…', 'kind' => 'notice', 'date' => '',
                      'audience' => '', 'exam_id' => 0, 'publish' => false, 'class_level' => '', 'subject' => '', 'chapter' => '', 'board' => '',
                      'duration' => 0, 'pass_percent' => 0, 'questions' => [], 'email' => '', 'amount' => 0, 'job' => '']]],
        'prompt' => "FACTS\n" . auto_facts($settings) . "\n\nWHAT THE OWNER WANTS\n<request>\n" . $instruction . "\n</request>\n\nMake the plan.",
        'check' => function ($text) {
            $d = ai_json($text);
            return $d && isset($d['reply']) && is_array($d['steps'] ?? null) ? [$d, ''] : [null, 'The AI’s plan could not be read. Please try again.'];
        },
    ]);
    if (!$d) {
        return [null, 'The AI could not make a plan: ' . $error, ''];
    }
    $steps = [];
    foreach (array_slice((array) $d['steps'], 0, AUTO_PLAN_STEPS) as $s) {
        if (is_array($s) && isset(AUTO_ACTIONS[$s['action'] ?? ''])) {
            $steps[] = $s;
        }
    }
    return [['reply' => text_cut(trim((string) $d['reply']), 3000), 'steps' => $steps, 'request' => $instruction], '', $ai];
}

/* Where a message goes: "class:9|A" → ['class', '9|A']. */
function auto_audience($text) {
    $text = trim((string) $text);
    if ($text === '' || strtolower($text) === 'all') {
        return ['all', ''];
    }
    list($kind, $value) = array_pad(explode(':', $text, 2), 2, '');
    $kind = strtolower(trim($kind));
    return in_array($kind, ['class', 'group', 'student'], true) && trim($value) !== '' ? [$kind, trim($value)] : [null, ''];
}

/* The questions of a create_exam step, as the exam keeps them. [questions, how many were left out]. */
function auto_exam_questions($items) {
    $out = [];
    $skipped = 0;
    foreach (array_slice((array) $items, 0, AUTO_PLAN_QUESTIONS) as $it) {
        if (!is_array($it)) {
            $skipped++;
            continue;
        }
        list($q) = exam_question_from_item(['type' => 'mcq', 'question' => $it['question'] ?? '', 'options' => (array) ($it['options'] ?? []),
                                            'answer' => strtoupper(trim((string) ($it['answer'] ?? ''))), 'explanation' => $it['explanation'] ?? '',
                                            'level' => $it['level'] ?? '', 'topic' => $it['topic'] ?? '']);
        if ($q && $q['answer'] !== null) {
            $out[] = $q;
        } else {
            $skipped++;
        }
    }
    return [$out, $skipped];
}

/* Does one step of a plan the admin ticked. Returns [ok, what happened]. */
function auto_do_step($settings, $s, $by) {
    $action = (string) ($s['action'] ?? '');
    switch ($action) {
        case 'answer':
            return [true, 'Nothing to do (an answer).'];

        case 'post_notice':
            list($id, $problem) = notice_save(['kind' => $s['kind'] ?? 'notice', 'title' => $s['title'] ?? '', 'body' => $s['text'] ?? '',
                                               'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($s['date'] ?? '')) ? $s['date'] : '', 'audience' => 'all'], $by);
            return $id ? [true, 'Posted the notice “' . form_one_line($s['title'] ?? '', 120) . '”.'] : [false, $problem];

        case 'send_message':
            list($kind, $value) = auto_audience($s['audience'] ?? '');
            if ($kind === null) {
                return [false, 'The message has no clear audience (“' . form_one_line($s['audience'] ?? '', 80) . '”).'];
            }
            list($id, $n) = inbox_send($settings, $by, $kind, $value, $s['title'] ?? '', $s['text'] ?? '', true);
            return $id ? [true, 'Sent “' . form_one_line($s['title'] ?? '', 120) . '” to ' . $n . ' student(s) (' . inbox_to_text($kind, $value) . ').'] : [false, $n];

        case 'create_exam':
            list($questions, $skipped) = auto_exam_questions($s['questions'] ?? []);
            $title = form_one_line($s['title'] ?? '', 200);
            if ($title === '' || !$questions) {
                return [false, 'The exam needs a title and at least one usable question.'];
            }
            $exam = array_merge(exam_defaults(), [
                'title' => $title, 'class_level' => form_one_line($s['class_level'] ?? '', 20), 'subject' => form_one_line($s['subject'] ?? '', 100),
                'chapter' => form_one_line($s['chapter'] ?? '', 150), 'board' => form_one_line($s['board'] ?? '', 40),
                'duration' => max(1, min(300, (int) ($s['duration'] ?? 0) ?: 20)), 'pass_percent' => max(1, min(100, (int) ($s['pass_percent'] ?? 0) ?: 33)),
                'questions' => $questions, 'published' => !empty($s['publish']),
                'description' => 'Made with the AI assistant on ' . date('j M Y') . '.',
            ]);
            $saved = exam_save($exam);
            if (!$saved) {
                return [false, 'The exam could not be saved.'];
            }
            return [true, 'Made the exam “' . $title . '” (id ' . (int) $saved['id'] . ', ' . count($questions) . ' questions' .
                          ($skipped ? ', ' . $skipped . ' left out' : '') . '), ' . ($saved['published'] ? 'open to students.' : 'closed: check it, then open it in Online Exam.')];

        case 'publish_exam':
            $want = !empty($s['publish']);
            $exam = exam_get((int) ($s['exam_id'] ?? 0));
            if (!$exam) {
                return [false, 'There is no exam with id ' . (int) ($s['exam_id'] ?? 0) . '.'];
            }
            if ($want && !exam_ready_questions($exam)) {
                return [false, '“' . $exam['title'] . '” has no questions with answers yet, so it cannot be opened.'];
            }
            exam_change($exam['id'], function ($e) use ($want) { $e['published'] = $want; return $e; });
            return [true, ($want ? 'Opened ' : 'Closed ') . '“' . $exam['title'] . '”.'];

        case 'wallet_credit':
            if (!wallet_on($settings)) {
                return [false, 'The wallet is off (Administrator → Add-ons).'];
            }
            $paise = (int) round((float) ($s['amount'] ?? 0) * 100);
            if ($paise === 0 || abs($paise) > 1000000) {
                return [false, 'The amount must be between ₹1 and ₹10,000 (or the same, taken).'];
            }
            return wallet_adjust($settings, (string) ($s['email'] ?? ''), $paise, (string) ($s['text'] ?? '') ?: 'Changed by the school', $by);

        case 'run_job':
            $job = (string) ($s['job'] ?? '');
            if (!isset(AUTO_JOBS[$job])) {
                return [false, 'There is no automation job “' . form_one_line($job, 40) . '”.'];
            }
            $ran = auto_tick($settings, $job);
            $done = $ran[$job] ?? ($ran[''] ?? '');
            return [true, AUTO_JOBS[$job][0] . ': ' . ($done !== '' ? $done : 'nothing to do just now.')];
    }
    return [false, 'The website cannot do that step.'];
}
