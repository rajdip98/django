<?php
/*
 * Used by admin.php: AI Automation (auto-store.php), for the website owner.
 *   Jobs          each job on or off, when it last ran, "Run now"
 *   Other work    the AI's other automatic work in one place: replies to messages, approving UPI
 *                 payments, certificates, feedback by email, who gets the daily report
 *   Assistant     what the owner wants, in plain words → the AI's plan → the ticked steps are done
 *   Cron          how to run the jobs when nobody opens the website
 *   Log           everything the automation did
 * Not a page of its own.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/auto-store.php';

const ADMIN_AUTO_VIEWS = ['automation'];

function admin_auto_titles() {
    return [
        'automation' => ['AI Automation', 'The AI does the website’s routine work by itself, and does what you ask it in plain words after you check its plan.'],
    ];
}

/* ------------------------------------------------------------------ actions ---- */

function admin_auto_post($action, $settings) {
    switch ($action) {
        case 'auto_jobs':
            $do = (string) ($_POST['do'] ?? 'save');
            if (strpos($do, 'run:') === 0) {
                $job = substr($do, 4);
                if (isset(AUTO_JOBS[$job])) {
                    @set_time_limit(300);
                    $ran = auto_tick($settings, $job);
                    $done = $ran[$job] ?? ($ran[''] ?? '');
                    auto_log($job, 'info', AUTO_JOBS[$job][0] . ': run by hand' . ($done !== '' ? ' – ' . $done : ' – nothing to do'));
                    admin_flash(AUTO_JOBS[$job][0] . ': ' . ($done !== '' ? $done : 'nothing to do just now.'));
                }
                admin_redirect(['view' => 'automation', '#' => 'jobs']);
            }
            $off = [];
            foreach (array_keys(AUTO_JOBS) as $job) {
                if (empty($_POST['job'][$job])) {
                    $off[] = $job;
                }
            }
            $settings['auto_off'] = implode(',', $off);
            admin_flash(tools_save_settings($settings) ? 'Saved: ' . (count(AUTO_JOBS) - count($off)) . ' of ' . count(AUTO_JOBS) . ' jobs are on.'
                                                       : 'contact-settings.php could not be saved: check its permissions in cPanel → File Manager.');
            admin_redirect(['view' => 'automation', '#' => 'jobs']);
            return;

        case 'auto_tick_now':
            @set_time_limit(300);
            $ran = auto_tick($settings);
            $said = array_filter($ran, 'strlen');
            admin_flash($said ? implode(' ', array_map(function ($job, $text) { return ($job !== '' ? AUTO_JOBS[$job][0] . ': ' : '') . $text; }, array_keys($said), $said))
                              : ($ran ? 'Every job that was due ran: there was nothing to do.' : 'No job is due just now (each runs at its own pace). Use “Run now” on a job to run it at once.'));
            admin_redirect(['view' => 'automation', '#' => 'jobs']);
            return;

        case 'auto_settings':
            $digestTo = tools_valid_emails((string) ($_POST['auto_digest_to'] ?? ''));
            if ($digestTo === null) {
                admin_flash('Please check the email addresses for the daily report (several: separate them with commas). Nothing was saved.');
                admin_redirect(['view' => 'automation', '#' => 'other']);
            }
            $settings['auto_digest_to'] = $digestTo;
            $settings['auto_feedback_mail'] = empty($_POST['auto_feedback_mail']) ? '0' : '1';
            $settings['reply_mode'] = isset(REPLY_MODES[$_POST['reply_mode'] ?? '']) ? $_POST['reply_mode'] : reply_mode($settings);
            $settings['shop_auto'] = empty($_POST['shop_auto']) ? '0' : '1';
            $settings['cert_auto'] = empty($_POST['cert_auto']) ? '0' : '1';
            if (!tools_save_settings($settings)) {
                admin_flash('contact-settings.php could not be saved: check its permissions in cPanel → File Manager.');
            } else {
                list($ready, $why) = shop_auto_ready($settings);
                admin_flash('Saved.' . ($settings['shop_auto'] === '1' && !$ready ? ' Approval of UPI payments by the AI cannot work yet: ' . $why : ''));
            }
            admin_redirect(['view' => 'automation', '#' => 'other']);
            return;

        case 'auto_key_new':
            $settings['auto_key'] = store_id(16);
            admin_flash(tools_save_settings($settings) ? 'A new key was made. Change it in your cron job too.' : 'contact-settings.php could not be saved.');
            admin_redirect(['view' => 'automation', '#' => 'cron']);
            return;

        case 'auto_ask':
            $text = (string) ($_POST['instruction'] ?? '');
            $_SESSION['auto_typed'] = text_cut($text, 3000);
            @set_time_limit(300);
            list($plan, $problem, $ai) = auto_plan($settings, $text);
            if (!$plan) {
                admin_flash($problem);
            } else {
                $_SESSION['auto_plan'] = ['id' => store_id(8), 'plan' => $plan, 'ai' => $ai, 'at' => time()];
                unset($_SESSION['auto_typed']);
                auto_log('assistant', 'info', 'Plan for: ' . form_one_line($plan['request'], 200), $plan['reply'] . "\n\n" .
                         implode("\n", array_map(function ($s) { return '- ' . form_one_line($s['summary'] ?? '', 300); }, $plan['steps'])), $ai);
            }
            admin_redirect(['view' => 'automation', '#' => 'assistant']);
            return;

        case 'auto_execute':
            $saved = $_SESSION['auto_plan'] ?? null;
            if (!$saved || !hash_equals($saved['id'], (string) ($_POST['plan'] ?? ''))) {
                admin_flash('That plan is no longer here. Please ask again.');
                admin_redirect(['view' => 'automation', '#' => 'assistant']);
            }
            unset($_SESSION['auto_plan']);                  // a plan runs once
            @set_time_limit(300);
            $by = admin_sender_name($settings);
            $said = [];
            foreach ($saved['plan']['steps'] as $i => $step) {
                if (empty($_POST['step'][$i]) || ($step['action'] ?? '') === 'answer') {
                    continue;
                }
                try {
                    list($ok, $message) = auto_do_step($settings, $step, $by);
                } catch (Throwable $e) {
                    list($ok, $message) = [false, 'Stopped by a problem: ' . $e->getMessage()];
                }
                $said[] = ($ok ? '✓ ' : '✗ ') . $message;
                auto_log('assistant', $ok ? 'ok' : 'error', $message, form_one_line($step['summary'] ?? '', 300), $saved['ai']);
            }
            admin_flash($said ? implode(' ', $said) : 'No step was ticked, so nothing was done.');
            admin_redirect(['view' => 'automation', '#' => 'assistant']);
            return;

        case 'auto_discard':
            unset($_SESSION['auto_plan']);
            admin_flash('The plan was thrown away. Nothing was done.');
            admin_redirect(['view' => 'automation', '#' => 'assistant']);
            return;
    }
}

/* ------------------------------------------------------------------ page ---- */

function admin_auto_ago($ts) {
    if (!$ts) {
        return 'never';
    }
    $s = max(0, time() - (int) $ts);
    return $s < 90 ? 'just now' : ($s < 5400 ? round($s / 60) . ' min ago' : ($s < 172800 ? round($s / 3600) . ' hours ago' : date('j M, H:i', (int) $ts)));
}

/* One step of the assistant's plan, for the owner to read before it runs. */
function admin_auto_step_details($s) {
    $out = [];
    switch ($s['action']) {
        case 'answer':
            return '<p class="feedback-body">' . h($s['text'] ?? '') . '</p>';
        case 'post_notice':
            $out = ['Kind' => NOTICE_KINDS[$s['kind'] ?? ''] ?? 'Notice', 'Title' => $s['title'] ?? '', 'Date' => ($s['date'] ?? '') ?: '–', 'Text' => $s['text'] ?? ''];
            break;
        case 'send_message':
            list($kind, $value) = auto_audience($s['audience'] ?? '');
            $out = ['To' => $kind === null ? '(unclear: ' . ($s['audience'] ?? '') . ')' : inbox_to_text($kind, $value), 'Subject' => $s['title'] ?? '', 'Message' => $s['text'] ?? ''];
            break;
        case 'create_exam':
            list($qs, $skipped) = auto_exam_questions($s['questions'] ?? []);
            $lines = [];
            foreach ($qs as $n => $q) {
                $lines[] = ($n + 1) . '. ' . $q['text'] . "\n" . implode("\n", array_map(function ($i, $o) use ($q) {
                    return '   ' . chr(65 + $i) . ') ' . $o . ((int) $q['answer'] === $i ? '   ✓' : '');
                }, array_keys($q['options']), $q['options']));
            }
            $out = ['Title' => $s['title'] ?? '', 'For' => trim(implode(' · ', array_filter([($s['class_level'] ?? '') !== '' ? 'Class ' . $s['class_level'] : '', $s['subject'] ?? '', $s['chapter'] ?? '', $s['board'] ?? '']))) ?: '–',
                    'Time' => max(1, (int) ($s['duration'] ?? 0) ?: 20) . ' min, pass mark ' . max(1, (int) ($s['pass_percent'] ?? 0) ?: 33) . '%',
                    'Opens' => !empty($s['publish']) ? 'at once' : 'no – saved closed for you to check',
                    'Questions' => count($qs) . ($skipped ? ' (' . $skipped . ' could not be used)' : '') . "\n" . implode("\n", $lines)];
            break;
        case 'publish_exam':
            $exam = exam_get((int) ($s['exam_id'] ?? 0));
            $out = ['Exam' => $exam ? $exam['title'] . ' (id ' . $exam['id'] . ')' : 'id ' . (int) ($s['exam_id'] ?? 0) . ' – not found', 'Do' => !empty($s['publish']) ? 'Open it' : 'Close it'];
            break;
        case 'wallet_credit':
            $out = ['Student' => $s['email'] ?? '', 'Amount' => ((float) ($s['amount'] ?? 0) < 0 ? 'take ' : 'add ') . shop_rupees((int) round(abs((float) ($s['amount'] ?? 0)) * 100)), 'Note' => $s['text'] ?? ''];
            break;
        case 'run_job':
            $out = ['Job' => AUTO_JOBS[$s['job'] ?? ''][0] ?? ($s['job'] ?? '')];
            break;
    }
    $html = '<dl class="shop-dl small">';
    foreach ($out as $k => $v) {
        $html .= '<dt>' . h($k) . '</dt><dd>' . (strpos((string) $v, "\n") !== false ? '<pre>' . h($v) . '</pre>' : h($v)) . '</dd>';
    }
    return $html . '</dl>';
}

function admin_auto_render($view, $csrf, $settings) {
    $on = auto_on($settings);
    $state = auto_state();
    $off = auto_off_jobs($settings);
    $jobFilter = isset(AUTO_JOBS[$_GET['job'] ?? '']) || ($_GET['job'] ?? '') === 'assistant' ? (string) $_GET['job'] : '';
    $log = auto_log_list(100, $jobFilter);
    $problems = (int) db_value("SELECT COUNT(*) FROM site_auto_log WHERE status = 'error' AND created_at >= ?", [date('Y-m-d H:i:s', time() - 86400)]);
    $plan = $_SESSION['auto_plan'] ?? null;
    $typed = (string) ($_SESSION['auto_typed'] ?? '');
    unset($_SESSION['auto_typed']);
    $aiReady = (bool) ai_keys($settings);
    $key = (string) ($settings['auto_key'] ?? '');
    $hidden = '<input type="hidden" name="csrf" value="' . h($csrf) . '">'; ?>
        <?php if (!$on): ?>
        <div class="notice admin-error admin-alert admin-section-first">
          <strong>The AI automation is off.</strong> Nothing below runs by itself until you turn it on. (The assistant works either way.)
          <form method="post" action="admin.php" class="inline-form"><?= $hidden ?><input type="hidden" name="addon" value="automation"><input type="hidden" name="on" value="1">
            <button class="btn btn-primary btn-sm" name="action" value="addon_switch">Turn it on</button></form>
        </div>
        <?php endif; ?>
        <?php if (!$aiReady): ?><p class="notice notice-info admin-alert">Add a free Google Gemini key (or a Claude key) in <a href="admin.php?view=settings#ai">AI Assistant → AI keys</a>: the feedback, replies, daily advice and the assistant need it. The other jobs work without one.</p>
        <?php elseif (($resting = ai_resting($settings)) !== ''): ?><p class="notice notice-info admin-alert">The AI is not answering just now (<?= h(text_cut($resting, 160)) ?>). Add credit, or add a free Google Gemini key in <a href="admin.php?view=settings#ai">AI Assistant → AI keys</a>: the jobs go on by themselves.</p><?php endif; ?>

        <div class="grid grid-4 admin-stats">
          <div class="card stat"><span class="admin-num"><?= $on ? '<span class="tag tag-green">On</span>' : '<span class="tag tag-orange">Off</span>' ?></span>AI automation</div>
          <div class="card stat"><span class="admin-num"><?= h(admin_auto_ago($state['tick'] ?? 0)) ?></span>Last round of jobs</div>
          <a class="card stat" href="#jobs"><span class="admin-num"><?= count(AUTO_JOBS) - count(array_intersect($off, array_keys(AUTO_JOBS))) ?> / <?= count(AUTO_JOBS) ?></span>Jobs on</a>
          <a class="card stat" href="admin.php?view=automation#log"><span class="admin-num<?= $problems ? ' admin-warn' : '' ?>"><?= $problems ?></span>Problems in the last day</a>
        </div>

        <div class="admin-section" id="assistant">
          <div class="card">
            <h2>🤖 Ask the AI to do something</h2>
            <p class="small muted">Write what you want in your own words. The AI makes a plan from the steps the website knows how to do (post a notice, message
              students, make an exam with its questions, open or close an exam, add wallet money, run a job). You read the plan and tick what to run: nothing changes before that.</p>
            <form method="post" action="admin.php">
              <?= $hidden ?>
              <div class="field"><label for="a-ask">What should the AI do?</label>
                <textarea id="a-ask" name="instruction" rows="3" maxlength="3000" required placeholder="e.g. Make a 10-question Class 9 Science test on the chapter Atoms and Molecules, 15 minutes, and tell class 9 about it."><?= h($typed) ?></textarea></div>
              <button class="btn btn-primary" name="action" value="auto_ask" data-busy="The AI is making a plan… (up to a minute)"<?= $aiReady ? '' : ' disabled' ?>>Make a plan</button>
              <span class="small muted">Examples: “Post a holiday notice for Diwali on 1 November” · “How many students took exams this week?” · “Remind class 10 section A that the Maths test is on Friday” · “Open exam 12”.</span>
            </form>
            <?php if ($plan): ?>
            <div class="admin-section">
              <h3>The plan<?= $plan['ai'] !== '' ? ' <span class="tag">' . h($plan['ai']) . '</span>' : '' ?></h3>
              <p class="small muted">You asked: “<?= h(text_cut($plan['plan']['request'], 300)) ?>”</p>
              <?php if ($plan['plan']['reply'] !== ''): ?><p class="notice notice-info"><?= nl2br(h($plan['plan']['reply'])) ?></p><?php endif; ?>
              <?php if ($plan['plan']['steps']): ?>
              <form method="post" action="admin.php">
                <?= $hidden ?><input type="hidden" name="plan" value="<?= h($plan['id']) ?>">
                <ol class="auto-plan">
                  <?php foreach ($plan['plan']['steps'] as $i => $s): $isAnswer = $s['action'] === 'answer'; ?>
                  <li>
                    <?php if ($isAnswer): ?><strong><?= h(AUTO_ACTIONS['answer']) ?></strong>
                    <?php else: ?><label class="field-check"><input type="checkbox" name="step[<?= (int) $i ?>]" value="1" checked> <strong><?= h(AUTO_ACTIONS[$s['action']]) ?>:</strong> <?= h(form_one_line($s['summary'] ?? '', 300)) ?></label><?php endif; ?>
                    <?= admin_auto_step_details($s) ?>
                  </li>
                  <?php endforeach; ?>
                </ol>
                <p class="btn-row" style="margin-top:14px">
                  <?php if (array_filter($plan['plan']['steps'], function ($s) { return $s['action'] !== 'answer'; })): ?>
                  <button class="btn btn-primary" name="action" value="auto_execute" data-busy="Doing it…">Run the ticked steps</button><?php endif; ?>
                  <button class="btn btn-ghost" name="action" value="auto_discard" formnovalidate>Throw the plan away</button></p>
              </form>
              <?php else: ?>
              <form method="post" action="admin.php"><?= $hidden ?><button class="btn btn-ghost btn-sm" name="action" value="auto_discard">Clear</button></form>
              <?php endif; ?>
            </div>
            <?php endif; ?>
          </div>
        </div>

        <div class="grid grid-2 admin-section">
          <div class="card" id="jobs">
            <h2>Jobs</h2>
            <form method="post" action="admin.php">
              <?= $hidden ?><input type="hidden" name="action" value="auto_jobs">
              <div class="auto-jobs">
                <?php foreach (AUTO_JOBS as $job => $j): $jobOn = !in_array($job, $off, true); ?>
                <div class="auto-job">
                  <div class="field field-check"><label><input type="checkbox" name="job[<?= h($job) ?>]" value="1"<?= $jobOn ? ' checked' : '' ?> aria-label="<?= h($j[0]) ?> on"></label></div>
                  <div><strong><?= h($j[0]) ?></strong>
                    <p class="small muted"><?= h($j[1]) ?></p>
                    <p class="small muted">Last ran: <?= h(admin_auto_ago($state['last'][$job] ?? 0)) ?><?= $job === 'digest' && !empty($state['digest']) ? ' · last report: ' . h($state['digest']) : '' ?></p></div>
                  <button class="btn btn-ghost btn-sm" name="do" value="run:<?= h($job) ?>" data-busy="Running…" formnovalidate>Run now</button>
                </div>
                <?php endforeach; ?>
              </div>
              <p class="btn-row" style="margin-top:14px"><button class="btn btn-primary" name="do" value="save">Save which jobs are on</button></p>
            </form>
            <form method="post" action="admin.php"><?= $hidden ?><button class="btn btn-ghost btn-sm" name="action" value="auto_tick_now" data-busy="Running the jobs that are due…">Run every job that is due now</button></form>
          </div>

          <div>
            <div class="card" id="other">
              <h2>The AI’s other automatic work</h2>
              <form method="post" action="admin.php">
                <?= $hidden ?>
                <div class="field"><label for="a-reply">Replies to contact messages</label>
                  <select id="a-reply" name="reply_mode"><?php foreach (REPLY_MODES as $k => $label): ?><option value="<?= h($k) ?>"<?= reply_mode($settings) === $k ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select>
                  <span class="small muted">Signature and notes for the AI: <a href="admin.php?view=settings#replies">Settings → AI replies</a>.</span></div>
                <div class="field field-check"><label><input type="checkbox" name="shop_auto" value="1"<?= shop_upi($settings)['auto'] ? ' checked' : '' ?>> The AI approves a UPI payment by itself when every check passes</label>
                  <span class="small muted">Its limits: <a href="admin.php?view=shop#auto">Shop → Payment → Approval by the AI</a>.</span></div>
                <div class="field field-check"><label><input type="checkbox" name="cert_auto" value="1"<?= cert_options($settings)['auto'] ? ' checked' : '' ?>> Certificates are made by themselves after each exam (the AI picks the design and wording)</label></div>
                <div class="field field-check"><label><input type="checkbox" name="auto_feedback_mail" value="1"<?= ($settings['auto_feedback_mail'] ?? '0') === '1' ? ' checked' : '' ?>> Email each student the AI’s feedback on their exam too (it always shows with the result)</label></div>
                <div class="field"><label for="a-digest">Daily report goes to</label>
                  <input id="a-digest" name="auto_digest_to" type="text" maxlength="500" value="<?= h($settings['auto_digest_to'] ?? '') ?>" placeholder="<?= h(shop_admin_emails($settings) ?: 'admin@example.com') ?>">
                  <span class="small muted">Empty: the shop’s admin emails (or the address for form emails). Several: separate them with commas.</span></div>
                <button class="btn btn-primary" name="action" value="auto_settings">Save</button>
              </form>
            </div>

            <div class="card" id="cron" style="margin-top:24px">
              <h2>Run it even when nobody visits</h2>
              <p class="small muted">The jobs start when someone opens a page of the website (at most every <?= AUTO_TICK_SECONDS / 60 ?> minutes). To be sure they also run at night, add a cron job in
                <strong>cPanel → Cron Jobs</strong>, every 5 minutes (“*/5 * * * *”), with one of these commands:</p>
              <?php if ($key !== ''): ?>
              <p class="small"><code class="admin-copy">php -q <?= h(__DIR__ . '/cron.php') ?></code></p>
              <p class="small">or <code class="admin-copy">wget -q -O /dev/null "<?= h(shop_site_url('cron.php?key=' . $key)) ?>"</code></p>
              <p class="small muted">Keep the key secret: with it, anyone could start the jobs (they still only do their usual work).</p>
              <?php else: ?>
              <p class="small"><code class="admin-copy">php -q <?= h(__DIR__ . '/cron.php') ?></code></p>
              <p class="small muted">To call it by its web address instead, make a key first.</p>
              <?php endif; ?>
              <form method="post" action="admin.php"<?= $key !== '' ? ' data-confirm="Make a new key? The old cron web address stops working."' : '' ?>><?= $hidden ?>
                <button class="btn btn-ghost btn-sm" name="action" value="auto_key_new"><?= $key !== '' ? 'Make a new key' : 'Make a key' ?></button></form>
            </div>
          </div>
        </div>

        <div class="admin-section" id="log">
          <div class="admin-head"><h2>What the AI did</h2>
            <p class="small"><a href="admin.php?view=automation#log"<?= $jobFilter === '' ? ' aria-current="page"' : '' ?>>All</a>
              <?php foreach (AUTO_JOBS + ['assistant' => ['Assistant']] as $job => $j): ?> · <a href="admin.php?view=automation&amp;job=<?= h($job) ?>#log"<?= $jobFilter === $job ? ' aria-current="page"' : '' ?>><?= h($j[0]) ?></a><?php endforeach; ?></p></div>
          <?php if (!$log): ?><p class="muted">Nothing yet. Each thing the automation or the assistant does is written here.</p><?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>When</th><th>Job</th><th>What happened</th><th>AI</th></tr></thead>
            <tbody>
            <?php foreach ($log as $r): ?>
              <tr><td class="nowrap"><?= h(substr((string) $r['created_at'], 0, 16)) ?></td>
                <td class="nowrap"><?= h(AUTO_JOBS[$r['job']][0] ?? ($r['job'] === 'assistant' ? 'Assistant' : $r['job'])) ?></td>
                <td><span class="auto-log-<?= h($r['status']) ?>"><?= $r['status'] === 'error' ? '⚠ ' : ($r['status'] === 'ok' ? '✓ ' : '') ?><?= h($r['title']) ?></span>
                  <?php if (trim((string) $r['detail']) !== ''): ?><details class="small"><summary>Details</summary><pre class="feedback-body"><?= h($r['detail']) ?></pre></details><?php endif; ?></td>
                <td class="small"><?= h($r['ai_name']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
          <?php endif; ?>
        </div>
<?php
}
