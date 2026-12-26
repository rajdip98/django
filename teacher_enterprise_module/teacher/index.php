<?php
/* Teacher dashboard: only this teacher's own data. */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/api/teacher-api.php';
require_once dirname(__DIR__) . '/api/wallet-api.php';
$user = tm_page_guard('teacher');
$t = tm_teacher_id($user);
$d = tm_teacher_dashboard($t);
$w = tm_wallet_summary($t);
$e = $w['earnings'];
$notes = tm_notifications_for($user, 8);
$profile = tm_one('SELECT name, subject, phone FROM tm_teacher_profiles WHERE id = ?', [$t]);
tm_page_start($user, 'teacher', 'Hello, ' . $user['name'], 'dashboard');
?>
<?php if ($d['locked']): ?><div class="tm-warning">The admin has locked your account's content. You can look at your questions and exams but not change, share or sell them until it is unlocked.</div><?php endif; ?>
<div class="tm-wallet-cards">
  <div class="tm-wallet-card"><span>Available to withdraw</span><strong><?= tm_h(tm_money($w['available_paise'])) ?></strong><small>Wallet balance <?= tm_h(tm_money($w['balance_paise'])) ?></small></div>
  <div class="tm-wallet-card tm-wc-earned"><span>Earned today</span><strong><?= tm_h(tm_money($e['today']['teacher'])) ?></strong><small><?= (int) $e['today']['payments'] ?> paid exams today</small></div>
  <div class="tm-wallet-card tm-wc-held"><span>Held for withdrawals</span><strong><?= tm_h(tm_money($w['reserved_paise'])) ?></strong><small><?= (int) $d['withdrawals_open'] ?> open request(s)</small></div>
  <div class="tm-wallet-card tm-wc-out"><span>Earned all time</span><strong><?= tm_h(tm_money($w['total_earned_paise'])) ?></strong><small>Paid out <?= tm_h(tm_money($w['total_withdrawn_paise'])) ?></small></div>
</div>
<div class="tm-stats">
  <?= tm_stat('This week', tm_money($e['week']['teacher']), $e['week']['payments'] . ' paid exams') ?>
  <?= tm_stat('This month', tm_money($e['month']['teacher']), $e['month']['payments'] . ' paid exams') ?>
  <?= tm_stat('Your share', tm_percent_text($w['settings']['teacher_bp']), 'of every paid exam') ?>
  <?= tm_stat('Students who paid', (string) $d['paid_students']) ?>
  <?= tm_stat('Questions', (string) $d['questions'], $d['questions_pending'] . ' waiting for the admin', $d['questions_pending'] ? 'warn' : '') ?>
  <?= tm_stat('Exams', (string) $d['exams'], $d['exams_live'] . ' live for students') ?>
  <?= tm_stat('Access requests', (string) $d['requests_waiting'], 'teachers asking for your banks', $d['requests_waiting'] ? 'warn' : '') ?>
</div>
<div class="tm-grid tm-grid-2">
  <section class="tm-card"><?= tm_chart_bars(array_map(function ($p) { return [$p[0], $p[1]]; }, tm_earnings_daily($t, 14, 'teacher_paise')), 'Your earnings, last 14 days') ?></section>
  <section class="tm-card" id="notifications">
    <div class="tm-card-head"><h2>Notifications</h2><?= tm_button_form('teacher-api.php', 'notifications_read', [], 'Mark all read', 'tm-btn tm-btn-small tm-btn-ghost') ?></div>
    <?php if (!$notes): ?><p class="tm-muted">Nothing new.</p><?php endif; ?>
    <ul class="tm-list">
    <?php foreach ($notes as $n): ?>
      <li><strong><?= tm_h($n['title']) ?></strong> <?= $n['read_at'] ? '' : tm_badge('new', 'warn') ?><br><span class="tm-small"><?= tm_h($n['body']) ?></span><br>
        <span class="tm-muted tm-small"><?= tm_h(tm_time($n['created_at'])) ?></span>
        <?php if ($n['link'] && preg_match('#^[a-z\-]+/[a-z\-]+\.php(\?[a-z_=&0-9]*)?$#', (string) $n['link'])): ?> · <a class="tm-small" href="<?= tm_h(tm_url($n['link'])) ?>">Open</a><?php endif; ?></li>
    <?php endforeach; ?>
    </ul>
  </section>
</div>
<section class="tm-card"><h2>Your profile</h2>
  <div class="tm-grid tm-grid-2">
    <?= tm_form_open('teacher-api.php', 'update_profile', ['class' => 'tm-form']) ?>
      <label>Name <input name="name" required maxlength="120" value="<?= tm_h((string) $profile['name']) ?>"></label>
      <label>Subject <input name="subject" maxlength="120" value="<?= tm_h((string) $profile['subject']) ?>"></label>
      <label>Phone <input name="phone" maxlength="20" inputmode="tel" value="<?= tm_h((string) $profile['phone']) ?>"></label>
      <div><button class="tm-btn" type="submit">Save profile</button></div>
    </form>
    <?php if (tm_config('auth.adapter', 'standalone') === 'standalone'): ?>
    <?= tm_form_open('teacher-api.php', 'change_password', ['class' => 'tm-form']) ?>
      <label>Current password <input type="password" name="current_password" required autocomplete="current-password"></label>
      <label>New password (10+ letters and numbers) <input type="password" name="new_password" required minlength="10" maxlength="200" autocomplete="new-password"></label>
      <div><button class="tm-btn tm-btn-ghost" type="submit">Change password</button></div>
    </form>
    <?php endif; ?>
  </div>
</section>
<?php tm_page_end(['teacher.js']);
