<?php
/*
 * The notice board: notices, events, holidays and exam dates the teachers put up in the admin
 * (Admin → Notices). Everyone sees the public ones; signed-in students also see those for students only.
 */

require __DIR__ . '/site-layout.php';

$student = student_current();
if (!site_addon('notices')) {
    page_start('Notices & events', 'notices'); ?>
    <section class="page-head"><div class="container"><h1>Notices &amp; events</h1><p>The notice board is closed just now.</p></div></section>
    <section class="section"><div class="container narrow"><p><a class="btn btn-primary" href="index.html">Home</a></p></div></section>
<?php
    page_end();
    exit;
}
$notices = $upcoming = [];
$broken = false;
try {
    $notices = notices_all((bool) $student);
    $upcoming = notices_upcoming((bool) $student, 6);
} catch (DbUnavailable | PDOException $e) {
    $broken = true;
}
$kind = (string) ($_GET['kind'] ?? '');
if (isset(NOTICE_KINDS[$kind])) {
    $notices = array_values(array_filter($notices, function ($n) use ($kind) { return $n['kind'] === $kind; }));
} else {
    $kind = '';
}
$kindWords = ['notice' => 'Notices', 'event' => 'Events', 'holiday' => 'Holidays', 'exam' => 'Exam dates'];
page_start('Notices & events', 'notices', '', $kind !== '' && isset($kindWords[$kind])
    ? $kindWords[$kind] . ' from the teachers of Student Cart Online: what is coming up and what changed.' : ''); ?>
    <section class="page-head"><div class="container">
      <h1>Notices &amp; events</h1>
      <p>News from our teachers: notices, events, holidays and exam dates.</p>
    </div></section>
    <section class="section"><div class="container">
      <?php if ($broken): ?><p class="notice admin-error">The notice board cannot be shown right now. Please try again later.</p><?php endif; ?>
      <?php if (!$student): ?><p class="notice notice-info"><a href="login.html">Log in</a> to also see the notices for students.</p><?php endif; ?>
      <div class="grid grid-2" style="align-items:start">
        <div>
          <nav class="admin-tabs" aria-label="Show">
            <a href="notices.php"<?= $kind === '' ? ' aria-current="page"' : '' ?>>All</a>
            <?php foreach (NOTICE_KINDS as $k => $label): ?>
            <a href="notices.php?kind=<?= $k ?>"<?= $kind === $k ? ' aria-current="page"' : '' ?>><?= h($label) ?></a>
            <?php endforeach; ?>
          </nav>
          <?php if (!$notices): ?><div class="card"><p class="muted" style="margin:0">No notices right now. Please check again soon.</p></div><?php endif; ?>
          <div class="notice-list">
            <?php foreach ($notices as $n): ?>
            <article class="notice-card is-<?= h($n['kind']) ?>" id="n-<?= h($n['id']) ?>">
              <span class="tag"><?= h(NOTICE_KINDS[$n['kind']]) ?></span><?= $n['pinned'] ? '<span class="tag tag-orange">📌 Pinned</span>' : '' ?><?= $n['audience'] === 'students' ? '<span class="tag tag-green">Students</span>' : '' ?>
              <h3><?= h($n['title']) ?></h3>
              <?php if ($n['date'] !== ''): ?><p class="notice-when">📅 <?= h(notice_when($n)) ?><?= $n['place'] !== '' ? ' · 📍 ' . h($n['place']) : '' ?></p><?php endif; ?>
              <?php if ($n['body'] !== ''): ?><p class="notice-body"><?= h($n['body']) ?></p><?php endif; ?>
              <p class="small muted" style="margin:8px 0 0">Posted <?= h(substr($n['created'], 0, 10)) ?><?= $n['author'] !== '' ? ' by ' . h($n['author']) : '' ?></p>
            </article>
            <?php endforeach; ?>
          </div>
        </div>
        <aside class="card">
          <h2>Coming up</h2>
          <?php if (!$upcoming): ?><p class="muted">Nothing on the calendar yet.</p><?php else: ?>
          <ul class="admin-list">
            <?php foreach ($upcoming as $n): ?>
            <li><span class="notice-when"><?= h(notice_when($n)) ?></span><br><a href="#n-<?= h($n['id']) ?>"><?= h($n['title']) ?></a>
              <?= $n['place'] !== '' ? '<br><span class="small muted">📍 ' . h($n['place']) . '</span>' : '' ?></li>
            <?php endforeach; ?>
          </ul>
          <?php endif; ?>
          <p class="btn-row" style="margin-top:16px"><a class="btn btn-primary btn-sm" href="exams.html">Take an exam</a>
            <a class="btn btn-ghost btn-sm" href="<?= $student ? 'student.php#inbox' : 'register.html' ?>"><?= $student ? 'My messages' : 'Register free' ?></a></p>
        </aside>
      </div>
    </div></section>
<?php
page_end();
