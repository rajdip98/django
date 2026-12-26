<?php
/* Admin: the split between teachers and the platform, the default exam
   price, the smallest withdrawal, and per-teacher / per-exam overrides. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/api/admin-api.php';
$user = tm_page_guard('admin');
$cur = tm_commission_settings();
$overrides = tm_all("SELECT s.*, CASE s.scope WHEN 'teacher' THEN (SELECT name FROM tm_teacher_profiles WHERE id = s.scope_id) ELSE (SELECT title FROM tm_teacher_exams WHERE id = s.scope_id) END target_name
    FROM tm_commission_settings s WHERE s.is_current = 1 AND s.scope <> 'global' ORDER BY s.scope, s.scope_id");
$history = tm_all('SELECT * FROM tm_commission_settings ORDER BY id DESC LIMIT 30');
$teachers = tm_all("SELECT id, name, email FROM tm_teacher_profiles ORDER BY name LIMIT 1000");
$exams = tm_all("SELECT e.id, e.title, t.name FROM tm_teacher_exams e JOIN tm_teacher_profiles t ON t.id = e.teacher_id WHERE e.deleted_at IS NULL ORDER BY t.name, e.title LIMIT 1000");
$split = tm_commission_split((int) $cur['default_price_paise'], (int) $cur['teacher_bp']);
tm_page_start($user, 'admin', 'Commission settings', 'commission');
?>
<div class="tm-stats">
  <?= tm_stat('Teacher share', tm_percent_text($cur['teacher_bp']), 'of each paid exam', 'ok') ?>
  <?= tm_stat('Platform share', tm_percent_text(10000 - $cur['teacher_bp'])) ?>
  <?= tm_stat('Default exam price', tm_money($cur['default_price_paise']), 'teacher ' . tm_money($split['teacher']) . ' · platform ' . tm_money($split['platform'])) ?>
  <?= tm_stat('Smallest withdrawal', tm_money($cur['min_withdrawal_paise'])) ?>
</div>
<div class="tm-grid tm-grid-2">
<section class="tm-card"><h2>Global setting</h2>
  <?= tm_form_open('admin-api.php', 'commission_save', ['class' => 'tm-form', 'data-confirm' => 'Save the new split? It applies to new payments only.']) ?>
    <input type="hidden" name="scope" value="global">
    <div class="tm-form-row">
      <label>Teacher share (%) <input name="teacher_percent" required inputmode="decimal" value="<?= tm_h(rtrim(rtrim(number_format($cur['teacher_bp'] / 100, 2, '.', ''), '0'), '.')) ?>"></label>
      <label>Default exam price (₹) <input name="default_price" required inputmode="decimal" value="<?= tm_h(number_format($cur['default_price_paise'] / 100, 2, '.', '')) ?>"></label>
      <label>Smallest withdrawal (₹) <input name="min_withdrawal" required inputmode="decimal" value="<?= tm_h(number_format($cur['min_withdrawal_paise'] / 100, 2, '.', '')) ?>"></label>
    </div>
    <label>Note (why you changed it) <input name="note" maxlength="255"></label>
    <div><button class="tm-btn" type="submit">Save</button></div>
  </form>
  <p class="tm-muted tm-small">Example: ₹10 exam with 30% → teacher ₹3, platform ₹7. Changes apply to new payments; every past payment keeps the split it was made with.</p>
</section>
<section class="tm-card"><h2>Special share for one teacher or exam</h2>
  <?= tm_form_open('admin-api.php', 'commission_save', ['class' => 'tm-form']) ?>
    <label>For <select name="scope" data-show-when><option value="teacher">A teacher (all their exams)</option><option value="exam">One exam</option></select></label>
    <div data-show-for="teacher"><label>Teacher <select name="scope_id" required><?php foreach ($teachers as $t): ?><option value="<?= (int) $t['id'] ?>"><?= tm_h($t['name'] . ' (' . $t['email'] . ')') ?></option><?php endforeach; ?></select></label></div>
    <div data-show-for="exam"><label>Exam <select name="scope_id" required><?php foreach ($exams as $e): ?><option value="<?= (int) $e['id'] ?>"><?= tm_h($e['name'] . ' — ' . $e['title']) ?></option><?php endforeach; ?></select></label></div>
    <div class="tm-form-row"><label>Teacher share (%) <input name="teacher_percent" required inputmode="decimal"></label><label>Note <input name="note" maxlength="255"></label></div>
    <div><button class="tm-btn" type="submit">Save override</button></div>
  </form>
  <p class="tm-muted tm-small">Order: an exam's own share wins, then the teacher's, then the global setting.</p>
</section>
</div>
<section class="tm-card"><h2>Overrides in force</h2>
  <div class="tm-table-wrap"><table class="tm-table"><thead><tr><th>For</th><th>Teacher share</th><th>Since</th><th>Note</th><th>Actions</th></tr></thead><tbody>
  <?php if (!$overrides): ?><tr class="tm-empty-row"><td colspan="5">None — the global setting applies to everyone.</td></tr><?php endif; ?>
  <?php foreach ($overrides as $o): ?><tr><td><?= tm_badge($o['scope'], 'muted') ?> <?= tm_h((string) $o['target_name']) ?></td><td><?= tm_h(tm_percent_text($o['teacher_bp'])) ?></td><td class="tm-small"><?= tm_h(tm_time($o['created_at'])) ?></td><td class="tm-small"><?= tm_h((string) $o['note']) ?></td>
    <td class="tm-actions"><?= tm_button_form('admin-api.php', 'commission_remove', ['scope' => $o['scope'], 'scope_id' => $o['scope_id']], 'Remove', 'tm-btn tm-btn-small tm-btn-ghost', 'Remove this override?') ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
</section>
<section class="tm-card"><h2>History</h2>
  <div class="tm-table-wrap"><table class="tm-table"><thead><tr><th>When</th><th>Scope</th><th>Teacher share</th><th>Price</th><th>Min. withdrawal</th><th>By</th><th>Note</th><th>In force</th></tr></thead><tbody>
  <?php foreach ($history as $h): ?><tr><td class="tm-small tm-nowrap"><?= tm_h(tm_time($h['created_at'])) ?></td><td><?= tm_h($h['scope'] . ($h['scope_id'] ? ' #' . $h['scope_id'] : '')) ?></td><td><?= $h['teacher_bp'] !== null ? tm_h(tm_percent_text($h['teacher_bp'])) : '—' ?></td>
    <td><?= $h['default_price_paise'] !== null ? tm_h(tm_money($h['default_price_paise'])) : '—' ?></td><td><?= $h['min_withdrawal_paise'] !== null ? tm_h(tm_money($h['min_withdrawal_paise'])) : '—' ?></td>
    <td class="tm-small"><?= tm_h((string) $h['created_by']) ?></td><td class="tm-small"><?= tm_h((string) $h['note']) ?></td><td><?= $h['is_current'] ? tm_badge('yes', 'ok') : tm_badge('no', 'muted') ?></td></tr><?php endforeach; ?>
  </tbody></table></div>
</section>
<?php tm_page_end();
