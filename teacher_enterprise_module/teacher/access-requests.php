<?php
/* Teacher: requests for my banks (I decide), my requests for other banks,
   and who has access to what. The admin can also decide, and a lock wins. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/api/permission-api.php';
$user = tm_page_guard('teacher');
$t = tm_teacher_id($user);
$box = in_array($_GET['box'] ?? '', ['incoming', 'outgoing', 'given', 'received'], true) ? $_GET['box'] : 'incoming';
$askBank = null;
if (!empty($_GET['ask']) && ctype_digit((string) $_GET['ask'])) {
    $b = tm_bank_get((int) $_GET['ask']);
    if ($b && (int) $b['teacher_id'] !== $t && $b['status'] === 'active' && !tm_bank_lock($b)) {
        $askBank = $b + ['owner_name' => (string) tm_val('SELECT name FROM tm_teacher_profiles WHERE id = ? AND status = ?', [(int) $b['teacher_id'], 'active'])];
        if ($askBank['owner_name'] === '') {
            $askBank = null;
        }
    }
}
tm_page_start($user, 'teacher', 'Access requests', 'access');
$tabs = ['incoming' => 'Asked of me', 'outgoing' => 'My requests', 'given' => 'Access I gave', 'received' => 'Access I have'];
?>
<?php if ($askBank): ?>
<section class="tm-card"><h2>Ask for access to "<?= tm_h($askBank['title']) ?>"</h2>
  <p class="tm-muted">Owner: <?= tm_h($askBank['owner_name']) ?>. The owner and the admin are told; either can approve or refuse.</p>
  <?= tm_form_open('permission-api.php', 'request_create', ['class' => 'tm-form']) ?>
    <input type="hidden" name="bank_id" value="<?= (int) $askBank['id'] ?>">
    <div class="tm-form-row">
      <label class="tm-check"><input type="checkbox" name="want_view" value="1" checked> See the questions</label>
      <label class="tm-check"><input type="checkbox" name="want_use" value="1"> Use them in my exams</label>
      <label class="tm-check"><input type="checkbox" name="want_edit" value="1"> Edit them</label>
      <label class="tm-check"><input type="checkbox" name="want_download" value="1"> Download them</label>
    </div>
    <div class="tm-form-row"><label>For how many days (0 = always) <input type="number" name="duration_days" min="0" max="3650" value="30"></label></div>
    <label>Message to the owner <textarea name="message" maxlength="500"></textarea></label>
    <div><button class="tm-btn" type="submit">Send request</button></div>
  </form>
</section>
<?php endif; ?>
<nav class="tm-tabs"><?php foreach ($tabs as $k => $label): ?><a href="?box=<?= $k ?>" class="<?= $box === $k ? 'is-active' : '' ?>"><?= tm_h($label) ?></a><?php endforeach; ?></nav>
<?php if ($box === 'incoming' || $box === 'outgoing'): $data = tm_list_requests($user, $box); $list = $data['list']; ?>
<section class="tm-card">
  <?= tm_filter_bar($list, ['status' => ['' => 'Every status', 'pending' => 'Waiting', 'approved' => 'Approved', 'rejected' => 'Refused', 'cancelled' => 'Cancelled']], 'Bank or teacher') ?>
  <?php if (!$data['rows']): ?><p class="tm-muted"><?= $box === 'incoming' ? 'Nobody has asked for your banks.' : 'You have not asked for any bank. Find banks in the question vault.' ?></p><?php endif; ?>
  <ul class="tm-list">
  <?php foreach ($data['rows'] as $r): ?>
    <li>
      <div class="tm-catalogue-item"><div><strong><?= tm_h($r['bank_title']) ?></strong> <?= tm_badge($r['status']) ?><br>
        <span class="tm-small"><?= $box === 'incoming' ? tm_h($r['requester_name']) . ' asks to: ' : 'Owner ' . tm_h($r['owner_name']) . ' · you asked to: ' ?><?= tm_h(tm_perm_text($r, 'want_')) ?> · <?= $r['duration_days'] ? (int) $r['duration_days'] . ' days' : 'always' ?></span><br>
        <?php if ($r['message']): ?><span class="tm-small tm-muted">“<?= tm_h($r['message']) ?>”</span><br><?php endif; ?>
        <span class="tm-muted tm-small"><?= tm_h(tm_time($r['created_at'])) ?><?= $r['decided_by_type'] ? ' · answered by the ' . tm_h($r['decided_by_type']) . ($r['decision_note'] ? ': ' . tm_h($r['decision_note']) : '') : '' ?></span></div>
      <div class="tm-actions">
      <?php if ($r['status'] === 'pending' && $box === 'incoming'): ?>
        <?= tm_form_open('permission-api.php', 'request_decide', ['class' => 'tm-form']) ?>
          <input type="hidden" name="id" value="<?= (int) $r['id'] ?>"><input type="hidden" name="limit" value="1">
          <div class="tm-form-row">
            <?php if ($r['want_use']): ?><label class="tm-check"><input type="checkbox" name="give_use" value="1" checked> Use in exams</label><?php endif; ?>
            <?php if ($r['want_edit']): ?><label class="tm-check"><input type="checkbox" name="give_edit" value="1" checked> Edit</label><?php endif; ?>
            <?php if ($r['want_download']): ?><label class="tm-check"><input type="checkbox" name="give_download" value="1" checked> Download</label><?php endif; ?>
          </div>
          <input name="note" maxlength="500" placeholder="Note (optional)" aria-label="Note">
          <div><button class="tm-btn tm-btn-small tm-btn-ok" type="submit" name="decision" value="approved">Approve</button> <button class="tm-btn tm-btn-small tm-btn-danger" type="submit" name="decision" value="rejected">Refuse</button></div>
        </form>
      <?php elseif ($r['status'] === 'pending'): ?>
        <?= tm_button_form('permission-api.php', 'request_cancel', ['id' => $r['id']], 'Cancel request', 'tm-btn tm-btn-small tm-btn-ghost') ?>
      <?php endif; ?></div></div>
    </li>
  <?php endforeach; ?>
  </ul>
  <?= tm_pager($data['total'], $list) ?>
</section>
<?php else: $data = tm_list_permissions($user, $box); $list = $data['list'];
    $myBanks = tm_all("SELECT id, title FROM tm_question_banks WHERE teacher_id = ? AND status = 'active' ORDER BY title", [$t]); ?>
<section class="tm-card">
  <form class="tm-filters" method="get"><input type="hidden" name="box" value="<?= tm_h($box) ?>">
    <input type="search" name="q" value="<?= tm_h($list['q']) ?>" placeholder="Bank or teacher" aria-label="Search">
    <select name="state" aria-label="State"><?php foreach (['active' => 'In force', 'ended' => 'Ended', 'all' => 'All'] as $k => $v): ?><option value="<?= $k ?>"<?= ($_GET['state'] ?? 'active') === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select>
    <button class="tm-btn tm-btn-small" type="submit">Filter</button></form>
  <div class="tm-table-wrap"><table class="tm-table"><thead><tr><th>Bank</th><th><?= $box === 'given' ? 'Given to' : 'Owner' ?></th><th>May</th><th>Expires</th><th>State</th><th>Actions</th></tr></thead><tbody>
  <?php if (!$data['rows']): ?><tr class="tm-empty-row"><td colspan="6">Nothing here.</td></tr><?php endif; ?>
  <?php foreach ($data['rows'] as $p): ?><tr><td><?= $box === 'received' && $p['state'] === 'active' ? '<a href="' . tm_h(tm_url('teacher/question-vault.php', ['bank' => $p['bank_id']])) . '">' . tm_h($p['bank_title']) . '</a>' : tm_h($p['bank_title']) ?></td>
    <td><?= tm_h($box === 'given' ? $p['grantee_name'] : $p['owner_name']) ?></td><td class="tm-small"><?= tm_h(tm_perm_text($p)) ?></td>
    <td class="tm-small"><?= $p['expires_at'] ? tm_h(tm_time($p['expires_at'])) : 'never' ?></td><td><?= tm_badge($p['state']) ?> <?= $p['locked'] ? tm_badge('bank locked', 'bad') : '' ?></td>
    <td class="tm-actions"><?= $p['state'] === 'active' ? tm_button_form('permission-api.php', 'revoke', ['id' => $p['id']], $box === 'given' ? 'Take back' : 'Give up', 'tm-btn tm-btn-small tm-btn-ghost', 'End this access now?') : '' ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
  <?= tm_pager($data['total'], $list) ?>
</section>
<?php if ($box === 'given' && $myBanks): ?>
<section class="tm-card"><h2>Share a bank with a teacher</h2>
  <?= tm_form_open('permission-api.php', 'grant', ['class' => 'tm-form']) ?>
    <div class="tm-form-row"><label>My bank <select name="bank_id" required><?php foreach ($myBanks as $b): ?><option value="<?= (int) $b['id'] ?>"><?= tm_h($b['title']) ?></option><?php endforeach; ?></select></label>
      <label>Teacher's email <input type="email" name="email" required></label><label>Days (0 = always) <input type="number" name="duration_days" min="0" max="3650" value="30"></label></div>
    <div class="tm-form-row"><label class="tm-check"><input type="checkbox" name="can_view" value="1" checked> See</label><label class="tm-check"><input type="checkbox" name="can_use" value="1"> Use in exams</label><label class="tm-check"><input type="checkbox" name="can_edit" value="1"> Edit</label><label class="tm-check"><input type="checkbox" name="can_download" value="1"> Download</label></div>
    <div><button class="tm-btn" type="submit">Share</button></div>
  </form>
  <p class="tm-muted tm-small">Only approved questions are shared. You can take access back at any time; an admin lock stops all sharing.</p>
</section>
<?php endif; ?>
<?php endif;
tm_page_end(['teacher.js']);
