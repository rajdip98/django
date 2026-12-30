<?php
/*
 * The study library: books, notes and question banks (PDF) the teachers upload in the admin
 * (Study Library). Signed-in students read them in the browser or download them, free.
 * library.php?read=ID opens one PDF.
 */

require __DIR__ . '/site-layout.php';

$settings = contact_settings();
$student = student_current();

if (!site_addon('library', $settings)) {
    page_start('Study library', 'account');
    ?>
    <section class="page-head"><div class="container"><h1>Study library</h1><p>The study library is closed just now.</p></div></section>
    <section class="section"><div class="container narrow"><p><a class="btn btn-primary" href="student.php">My account</a></p></div></section>
<?php
    page_end();
    exit;
}

if (!$student) {
    site_redirect('login.html?next=library.php');
}

if (isset($_GET['read'])) {
    $item = null;
    try {
        $item = library_get((string) $_GET['read']);
    } catch (DbUnavailable | PDOException $e) {
    }
    $path = $item && $item['published'] ? shop_path('files', $item['file_path']) : null;
    if (!$path) {
        http_response_code(404);
        page_start('Not found', 'account');
        echo '<section class="section"><div class="container narrow"><p class="notice admin-error">This PDF is no longer in the library.</p>',
             '<p><a class="btn btn-primary" href="library.php">Back to the library</a></p></div></section>';
        page_end();
        exit;
    }
    if (empty($_SERVER['HTTP_RANGE'])) {
        db_run('UPDATE site_library SET downloads = downloads + 1 WHERE id = ?', [$item['id']]);
    }
    session_write_close();
    shop_stream_file($path, shop_clean_file_name($item['file_name']), empty($_GET['download']));
}

$kind = isset(LIBRARY_KINDS[$_GET['kind'] ?? '']) ? $_GET['kind'] : '';
$subject = form_one_line($_GET['subject'] ?? '', 100);
$find = form_one_line($_GET['q'] ?? '', 100);
$mine = !isset($_GET['all']) && $student['class_level'] !== '';
$all = [];
try {
    $all = library_all(true);
} catch (DbUnavailable | PDOException $e) {
}
$items = array_values(array_filter($all, function ($it) use ($kind, $subject, $find, $mine, $student) {
    return ($kind === '' || $it['kind'] === $kind) && ($subject === '' || strcasecmp($it['subject'], $subject) === 0) &&
           (!$mine || $it['class_level'] === '' || $it['class_level'] === $student['class_level']) &&
           ($find === '' || stripos($it['title'] . ' ' . $it['subject'] . ' ' . $it['description'], $find) !== false);
}));
$subjects = array_values(array_unique(array_filter(array_column($all, 'subject'), 'strlen')));
natcasesort($subjects);
$icons = ['book' => '📘', 'notes' => '📝', 'qbank' => '❓'];

page_start('Study library', 'account'); ?>
    <section class="page-head page-head-library"><div class="container">
      <h1>Study library</h1>
      <p>Books, notes and question banks from your teachers. Read them here or download them – free for students.</p>
    </div></section>
    <section class="section"><div class="container">
      <nav class="admin-tabs" aria-label="Kinds">
        <a href="library.php<?= $mine ? '' : '?all=1' ?>"<?= $kind === '' ? ' aria-current="page"' : '' ?>>All (<?= count($all) ?>)</a>
        <?php foreach (LIBRARY_KINDS as $k => $label): $n = count(array_filter($all, function ($it) use ($k) { return $it['kind'] === $k; })); ?>
        <a href="library.php?kind=<?= $k ?><?= $mine ? '' : '&amp;all=1' ?>"<?= $kind === $k ? ' aria-current="page"' : '' ?>><?= $icons[$k] ?> <?= h($label) ?> (<?= $n ?>)</a>
        <?php endforeach; ?>
      </nav>
      <form method="get" action="library.php" class="admin-filter">
        <?php if ($kind !== ''): ?><input type="hidden" name="kind" value="<?= h($kind) ?>"><?php endif; ?>
        <div class="field"><label for="lb-sub">Subject</label><select id="lb-sub" name="subject"><option value="">All subjects</option>
          <?php foreach ($subjects as $s): ?><option value="<?= h($s) ?>"<?= strcasecmp($s, $subject) === 0 ? ' selected' : '' ?>><?= h($s) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="lb-q">Find</label><input id="lb-q" type="search" name="q" value="<?= h($find) ?>" placeholder="Chapter, topic…"></div>
        <?php if ($student['class_level'] !== ''): ?>
        <div class="field field-check" style="align-self:end"><label><input type="checkbox" name="all" value="1"<?= $mine ? '' : ' checked' ?>> Show every class (not only class <?= h($student['class_level']) ?>)</label></div>
        <?php endif; ?>
        <button class="btn btn-primary btn-sm">Show</button>
      </form>
      <?php if (!$items): ?>
        <p class="muted"><?= $all ? 'Nothing matches. Try another subject or “Show every class”.' : 'The library is empty for now. Your teachers add books, notes and question banks here.' ?></p>
      <?php else: ?>
      <h2 class="visually-hidden">Books, notes and question banks</h2>
      <div class="grid grid-3 library-grid">
        <?php foreach ($items as $it): ?>
        <article class="card library-card library-<?= h($it['kind']) ?>">
          <div class="library-cover" aria-hidden="true"><span><?= $icons[$it['kind']] ?></span><small>PDF</small></div>
          <div class="library-info">
            <div><span class="tag tag-<?= h($it['kind']) ?>"><?= h(LIBRARY_KINDS[$it['kind']]) ?></span><?php if ($it['subject'] !== ''): ?><span class="tag"><?= h($it['subject']) ?></span><?php endif; ?><?php if ($it['class_level'] !== ''): ?><span class="tag tag-orange">Class <?= h($it['class_level']) ?></span><?php endif; ?></div>
            <h3><?= h($it['title']) ?></h3>
            <?php if ($it['description'] !== ''): ?><p class="small muted"><?= h(text_cut($it['description'], 200)) ?></p><?php endif; ?>
            <p class="small muted"><?= h(shop_size_text($it['file_size'])) ?> · <?= h($it['uploaded_by']) ?> · <?= h(substr($it['created'], 0, 10)) ?></p>
            <div class="btn-row">
              <a class="btn btn-primary btn-sm" href="library.php?read=<?= h(rawurlencode($it['id'])) ?>" target="_blank" rel="noopener">📖 Read</a>
              <a class="btn btn-ghost btn-sm" href="library.php?read=<?= h(rawurlencode($it['id'])) ?>&amp;download=1">⬇ Download</a>
            </div>
          </div>
        </article>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
    </div></section>
<?php
page_end();
