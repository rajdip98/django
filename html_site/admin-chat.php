<?php
/*
 * Used by admin.php: AI Assistant → Website chat (chat-store.php), for the website owner.
 *   Settings       the chat on or off, its name, its greeting, how many AI answers a day
 *   Conversations  every chat, newest first: what the visitor asked, what the AI answered, the phone
 *                  number or email they left (those chats are also in Messages)
 * Not a page of its own.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/chat-store.php';

const ADMIN_CHAT_VIEWS = ['chats'];
const ADMIN_CHATS_PER_PAGE = 25;

function admin_chat_titles() {
    return ['chats' => ['Website chat', 'The “Ask us” chat at the bottom of every page: the AI answers visitors at once, and a chat where someone leaves a phone number or email also goes to Messages.']];
}

function admin_chat_post($action, $settings) {
    switch ($action) {
        case 'chat_settings':
            $settings['chat_off'] = empty($_POST['chat_on']) ? '1' : '';
            $settings['chat_name'] = form_one_line($_POST['chat_name'] ?? '', 40);
            $settings['chat_hello'] = text_cut(str_replace("\r\n", "\n", (string) ($_POST['chat_hello'] ?? '')), 400);
            $max = (int) ($_POST['chat_day_max'] ?? 0);
            $settings['chat_day_max'] = $max > 0 ? (string) min($max, 100000) : '';
            if (!tools_save_settings($settings)) {
                admin_flash('contact-settings.php could not be saved: check its permissions in cPanel → File Manager.');
            } else {
                $o = chat_options($settings);
                admin_flash(!$o['on'] ? 'Saved. The chat is off: visitors do not see it.'
                    : 'Saved. The chat is on every page of the website' . (ai_keys($settings) ? '.' : ', but it cannot answer until you add an AI key (AI Assistant → AI keys): until then it takes questions and phone numbers for you.'));
            }
            admin_redirect(['view' => 'chats', '#' => 'chat-settings']);
        case 'chat_delete':
            admin_flash(chat_delete((string) ($_POST['id'] ?? '')) ? 'The chat was deleted.' : 'That chat was already gone.');
            admin_redirect(['view' => 'chats', 'q' => form_one_line($_POST['q'] ?? '', 100), 'page' => max(1, (int) ($_POST['page'] ?? 1))]);
        case 'chat_prune':
            $days = in_array((int) ($_POST['days'] ?? 30), [7, 30, 90], true) ? (int) $_POST['days'] : 30;
            $n = chats_prune($days);
            admin_flash($n ? "$n chat(s) older than $days days were deleted (those with a phone number or email are still in Messages)." : "There were no chats older than $days days.");
            admin_redirect(['view' => 'chats']);
    }
}

function admin_chat_render($csrf, $settings) {
    $o = chat_options($settings);
    $hasAi = (bool) ai_keys($settings);
    $resting = $hasAi ? ai_resting($settings) : '';
    $used = chat_day_used();
    $find = form_one_line($_GET['q'] ?? '', 100);
    $page = max(1, (int) ($_GET['page'] ?? 1));
    try {
        list($chats, $total) = chats_list($find, ADMIN_CHATS_PER_PAGE, ($page - 1) * ADMIN_CHATS_PER_PAGE);
        $leads = (int) db_value("SELECT COUNT(*) FROM site_chats WHERE phone <> '' OR email <> ''");
    } catch (Throwable $e) {
        $chats = [];
        $total = $leads = 0;
    }
    $pages = max(1, (int) ceil($total / ADMIN_CHATS_PER_PAGE)); ?>
        <?php if (!$o['on']): ?><p class="notice notice-info admin-alert admin-section-first">The chat is <strong>off</strong>: visitors do not see it. Turn it on below.</p>
        <?php elseif (!$hasAi): ?><p class="notice notice-info admin-alert admin-section-first">The chat is on, but it has no AI key yet, so it cannot answer: it takes visitors’ questions and phone numbers for you (they come to Messages).
          Add a free Google Gemini key in <a href="admin.php?view=settings#ai">AI Assistant → AI keys</a>.</p>
        <?php elseif ($resting !== ''): ?><p class="notice notice-info admin-alert admin-section-first">The AI is not answering just now (<?= h(text_cut($resting, 160)) ?>): until it is back, the chat takes questions and phone numbers for you.</p>
        <?php elseif ($used >= $o['day_max']): ?><p class="notice notice-info admin-alert admin-section-first">Today’s <?= (int) $o['day_max'] ?> AI answers are used up: until midnight the chat takes questions and phone numbers for you. You can raise the limit below.</p>
        <?php endif; ?>
        <div class="grid grid-4 admin-stats admin-section-first">
          <a class="card stat" href="#chat-settings"><span class="admin-num"><?= $o['on'] ? '<span class="tag tag-green">On</span>' : '<span class="tag tag-orange">Off</span>' ?></span>The chat on the website</a>
          <div class="card stat"><span class="admin-num<?= $used >= $o['day_max'] ? ' admin-warn' : '' ?>"><?= (int) $used ?> / <?= (int) $o['day_max'] ?></span>AI answers today</div>
          <a class="card stat" href="#chats"><span class="admin-num"><?= (int) $total ?></span>Chats<?= $find !== '' ? ' found' : ' (last ' . CHAT_KEEP_DAYS . ' days)' ?></a>
          <a class="card stat" href="admin.php?view=messages"><span class="admin-num"><?= (int) $leads ?></span>Left a phone number or email</a>
        </div>

        <div class="card" style="margin-top:20px" id="chat-settings">
          <h2>Settings</h2>
          <p class="muted small">The AI answers only from what the website knows: how it works, the exams that are open (class, board,
            subject, chapter, fee), the shop’s items and prices, the ways to pay, the FAQ page, your contact details and
            <a href="admin.php?view=settings#replies">what you told the AI</a> (Settings → AI replies). It never sees accounts, payments or results,
            does not solve exam questions, and asks visitors for a phone number or email when the team should help.</p>
          <form method="post" action="admin.php">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <div class="field"><label class="field-check"><input type="checkbox" name="chat_on" value="1"<?= $o['on'] ? ' checked' : '' ?>> Show the chat on the website</label></div>
            <div class="field"><label for="c-name">Name on the button</label>
              <input type="text" id="c-name" name="chat_name" maxlength="40" value="<?= h($settings['chat_name'] ?? '') ?>" placeholder="Ask us"></div>
            <div class="field"><label for="c-hello">First message (greeting)</label>
              <textarea id="c-hello" name="chat_hello" rows="3" maxlength="400" placeholder="<?= h(chat_options(['site_name' => $settings['site_name'] ?? ''])['hello']) ?>"><?= h($settings['chat_hello'] ?? '') ?></textarea></div>
            <div class="field"><label for="c-max">AI answers a day, at most</label>
              <input type="number" id="c-max" name="chat_day_max" min="1" max="100000" value="<?= (int) $o['day_max'] ?>">
              <span class="small muted">Keeps the AI’s cost (or Gemini’s free limit) in check. After that, until midnight, the chat takes questions and phone numbers for you.
                One visitor can send at most <?= CHAT_PER_HOUR ?> messages an hour.</span></div>
            <button class="btn btn-primary" name="action" value="chat_settings">Save</button>
            <a class="btn btn-ghost" href="index.html" target="_blank" rel="noopener">Try the chat on the website ↗</a>
          </form>
        </div>

        <div class="card" style="margin-top:20px" id="chats">
          <div class="admin-head"><h2 style="margin:0">Conversations</h2>
            <form method="post" action="admin.php" class="btn-row" data-confirm="Delete the chats older than the days you chose?">
              <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
              <label class="visually-hidden" for="c-days">Older than</label>
              <select id="c-days" name="days"><option value="7">Older than 7 days</option><option value="30" selected>Older than 30 days</option><option value="90">Older than 90 days</option></select>
              <button class="btn btn-ghost btn-sm" name="action" value="chat_prune">Delete</button>
            </form></div>
          <form class="admin-filter" method="get" action="admin.php" role="search" style="margin-top:12px">
            <input type="hidden" name="view" value="chats">
            <label class="visually-hidden" for="c-q">Search the chats</label>
            <input type="search" id="c-q" name="q" value="<?= h($find) ?>" placeholder="Words, name, phone or email…">
            <button class="btn btn-primary btn-sm">Search</button>
            <?php if ($find !== ''): ?><a class="btn btn-ghost btn-sm" href="admin.php?view=chats">Clear</a><?php endif; ?>
          </form>
          <?php if (!$chats): ?>
            <p class="muted"><?= $find !== '' ? 'No chat matches your search.' : 'No chats yet. They appear here as soon as a visitor writes in the chat.' ?></p>
          <?php else: ?>
          <div class="chat-admin-list">
          <?php foreach ($chats as $c):
              $firstAsk = '';
              foreach ($c['turns'] as $t) {
                  if ($t['who'] === 'you') { $firstAsk = $t['text']; break; }
              }
              $who = array_filter([$c['name'], $c['phone'], $c['email']]); ?>
            <details class="chat-admin-item" id="chat-<?= h($c['id']) ?>">
              <summary><span class="nowrap small muted"><?= h(date('j M Y, g:i a', strtotime($c['updated_at']) ?: time())) ?></span>
                <span class="chat-admin-ask"><?= h(text_cut($firstAsk, 110)) ?></span>
                <span class="tag"><?= (int) $c['asked'] ?> message<?= $c['asked'] === 1 ? '' : 's' ?></span>
                <?php if ($who): ?><span class="tag tag-green">📞 <?= h(implode(' · ', $who)) ?></span><?php endif; ?></summary>
              <p class="small muted" style="margin:8px 0">Started on <?= h($c['page']) ?> · <?= h(date('j M Y, g:i a', strtotime($c['created_at']) ?: time())) ?><?= $c['ai_name'] !== '' ? ' · answered by ' . h($c['ai_name']) : '' ?></p>
              <div class="chat-admin-turns">
                <?php foreach ($c['turns'] as $t): ?>
                <div class="chat-msg chat-<?= $t['who'] === 'you' ? 'you' : 'ai' ?>"><?= h($t['text']) ?></div>
                <?php endforeach; ?>
              </div>
              <div class="btn-row" style="margin-top:10px">
                <?php if ($c['message_id'] !== ''): ?><a class="btn btn-ghost btn-sm" href="admin.php?view=messages&amp;q=<?= h(rawurlencode($c['phone'] !== '' ? $c['phone'] : $c['email'])) ?>">Open it in Messages</a><?php endif; ?>
                <?php if ($c['phone'] !== ''): ?><a class="btn btn-ghost btn-sm" href="tel:<?= h($c['phone']) ?>">Call</a>
                  <a class="btn btn-ghost btn-sm" href="https://wa.me/91<?= h($c['phone']) ?>" target="_blank" rel="noopener">WhatsApp</a><?php endif; ?>
                <?php if ($c['email'] !== ''): ?><a class="btn btn-ghost btn-sm" href="mailto:<?= h($c['email']) ?>">Email</a><?php endif; ?>
                <form method="post" action="admin.php" data-confirm="Delete this chat?">
                  <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="id" value="<?= h($c['id']) ?>">
                  <input type="hidden" name="q" value="<?= h($find) ?>"><input type="hidden" name="page" value="<?= (int) $page ?>">
                  <button class="btn btn-ghost btn-sm" name="action" value="chat_delete">Delete</button>
                </form>
              </div>
            </details>
          <?php endforeach; ?>
          </div>
          <?php if ($pages > 1): ?>
          <nav class="admin-pages" aria-label="Pages">
            <?php if ($page > 1): ?><a class="btn btn-ghost btn-sm" href="<?= h(admin_url(['view' => 'chats', 'q' => $find, 'page' => $page - 1])) ?>">← Newer</a><?php endif; ?>
            <span class="muted small">Page <?= min($page, $pages) ?> of <?= $pages ?></span>
            <?php if ($page < $pages): ?><a class="btn btn-ghost btn-sm" href="<?= h(admin_url(['view' => 'chats', 'q' => $find, 'page' => $page + 1])) ?>">Older →</a><?php endif; ?>
          </nav>
          <?php endif; ?>
          <?php endif; ?>
        </div>
<?php
}
