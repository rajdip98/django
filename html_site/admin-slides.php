<?php
/*
 * Used by admin.php: Settings → Home page sliders (slides-store.php), for the website owner.
 *   Hero slides     the big slides at the top of the home page: picture, category, title, words, button
 *   By itself       a slide for the newest exam, notice, notes, PDF, e-book and video course
 *   Feature cards   the cards of the features slider
 * Not a page of its own.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/slides-store.php';

const ADMIN_SLIDES_VIEWS = ['sliders'];

function admin_slides_titles() {
    return ['sliders' => ['Home page sliders', 'The big slides at the top of the home page (exams, notices, notes, PDFs, e-books, video courses) and the features slider.']];
}

/* A slide's picture for the admin (published or not). */
function admin_slides_get($view) {
    if ($view === 'sliders' && isset($_GET['img'])) {
        $s = is_string($_GET['img']) ? slide_get($_GET['img']) : null;
        shop_send_image($s && $s['image'] !== '' ? shop_path('slides', $s['image']) : null, isset($_GET['t']) ? 320 : 1600);   // t: the small copy for the list
    }
}

function admin_slides_post($action, $settings) {
    if (!in_array($action, ['slide_save', 'slide_delete', 'slide_publish', 'slide_image_remove', 'slide_move', 'slides_std_restore',
                            'slide_auto_off', 'slides_auto', 'slides_fit'], true)) {
        return;
    }
    $back = ['view' => 'sliders'];
    $id = (string) ($_POST['id'] ?? '');
    $where = function ($s) { return $s && $s['kind'] === 'feature' ? 'features' : 'hero'; };
    try {
        switch ($action) {
            case 'slide_save':
                list($image, $problem) = shop_keep_image($_FILES['image'] ?? null, 'slides', SLIDE_IMAGE_MAX);
                if ($problem !== '') {
                    $_SESSION['slide_form'] = $_POST;
                    admin_flash($problem);
                    admin_redirect(['view' => 'sliders', 'edit' => $id, 'kind' => (string) ($_POST['kind'] ?? ''), '#' => 'slide-form']);
                }
                list($saved, $problem) = slide_save($_POST, $image);
                if (!$saved) {
                    if ($image !== '' && ($path = shop_path('slides', $image))) {
                        @unlink($path);
                    }
                    $_SESSION['slide_form'] = $_POST;
                    admin_flash($problem);
                    admin_redirect(['view' => 'sliders', 'edit' => $id, 'kind' => (string) ($_POST['kind'] ?? ''), '#' => 'slide-form']);
                }
                $s = slide_get($saved);
                $off = (string) ($_POST['auto_off'] ?? '');
                if ($id === '' && isset(SLIDE_AUTO[$off])) {          // "Make it my own slide": the automatic one is not shown twice
                    $settings['slides_auto'] = implode(',', array_diff(slides_auto_on($settings), [$off])) ?: ',';
                    tools_save_settings($settings);
                }
                admin_flash(($s['kind'] === 'feature' ? 'The feature card' : 'The slide') . ' “' . $s['title'] . '” was saved.' .
                            ($s['published'] ? ' It is on the home page now.' : ' It is hidden until you show it.'));
                admin_redirect($back + ['#' => 'slide-' . $s['id']]);
            case 'slide_delete':
                $s = slide_get($id);
                admin_flash(slide_delete($id) ? '“' . $s['title'] . '” was deleted.' . (slide_std_name($id) !== '' ? ' “Put back the standard slides and cards” brings it back.' : '')
                                              : 'That was already gone.');
                admin_redirect($back + ['#' => $where($s)]);
            case 'slide_publish':
                $s = slide_get($id);
                if ($s) {
                    db_update('site_slides', ['published' => empty($_POST['on']) ? 0 : 1], ['id' => $s['id']]);
                    admin_flash(empty($_POST['on']) ? '“' . $s['title'] . '” is hidden from the home page.' : '“' . $s['title'] . '” is on the home page.');
                    admin_redirect($back + ['#' => 'slide-' . $s['id']]);
                }
                break;
            case 'slide_move':
                $s = slide_get($id);
                slide_move($id, (int) ($_POST['dir'] ?? 1));
                admin_redirect($back + ['#' => $s ? 'slide-' . $s['id'] : 'hero']);
            case 'slide_image_remove':
                admin_flash(slide_drop_image($id) ? 'The picture was taken away.' : 'It had no picture.');
                admin_redirect(['view' => 'sliders', 'edit' => $id, '#' => 'slide-form']);
            case 'slides_std_restore':
                $n = slides_std_seed(true);
                admin_flash($n ? $n . ' standard slide(s) and card(s) were put back.' : 'All the standard slides and cards are already there.');
                break;
            case 'slide_auto_off':
                $off = (string) ($_POST['category'] ?? '');
                if (isset(SLIDE_AUTO[$off])) {
                    $settings['slides_auto'] = implode(',', array_diff(slides_auto_on($settings), [$off])) ?: ',';
                    admin_flash(tools_save_settings($settings) ? '“' . SLIDE_AUTO[$off] . '” is no longer added to the home page. Tick it under “Slides the website adds by itself” to bring it back.'
                                : 'contact-settings.php could not be saved: check its permissions in cPanel → File Manager.');
                }
                admin_redirect($back + ['#' => 'hero']);
            case 'slides_auto':
                $on = array_values(array_intersect(array_keys(SLIDE_AUTO), (array) ($_POST['auto'] ?? [])));
                $settings['slides_auto'] = implode(',', $on);
                if ($on === []) {
                    $settings['slides_auto'] = ',';         // "none", so it is kept (an empty value is not saved)
                }
                admin_flash(tools_save_settings($settings) ? 'Saved. The home page shows ' . ($on ? count($on) . ' automatic slide(s) when there is something new.' : 'no automatic slides.')
                            : 'contact-settings.php could not be saved: check its permissions in cPanel → File Manager.');
                admin_redirect($back + ['#' => 'auto']);
            case 'slides_fit':
                $fit = (string) ($_POST['fit'] ?? '');
                $settings['slides_fit'] = isset(SLIDE_FITS[$fit]) ? $fit : 'fit';
                admin_flash(tools_save_settings($settings) ? 'Saved. Pictures in the hero slides now ' . ($settings['slides_fit'] === 'fill' ? 'fill the whole hero.' : 'show whole, as big as they go.')
                            : 'contact-settings.php could not be saved: check its permissions in cPanel → File Manager.');
                admin_redirect($back + ['#' => 'fit']);
        }
    } catch (DbUnavailable | PDOException $e) {
        admin_flash('The database could not be used: ' . $e->getMessage());
    }
    admin_redirect($back);
}

/* The slides or cards of one kind, in the order of the home page, each with its buttons. */
function admin_slides_list($list, $kind, $hidden, $autos = []) {
    if (!$list && !$autos) {
        echo '<p class="muted">', $kind === 'feature' ? 'No feature cards: the features part of the home page is not shown. Add a card, or put back the standard ones.'
                                                       : 'No hero slides: the home page shows its standard welcome slide, so its top is never empty. Add a slide, or put back the standard one.', '</p>';
        return;
    }
    $count = count($list);
    echo '<ol class="slide-list">';
    foreach ($list as $i => $s) {
        $id = h($s['id']);
        $std = slide_std_name($s['id']);
        $pic = $s['image'] !== '' && shop_path('slides', $s['image'])
            ? '<img class="admin-thumb" src="admin.php?view=sliders&amp;t=1&amp;img=' . $id . '&amp;v=' . h(shop_pic_v($s['image'])) . '" alt="" loading="lazy">'
            : ($s['icon'] !== '' ? '<span class="slide-admin-icon" aria-hidden="true">' . h($s['icon']) . '</span>'
                                 : '<span class="slide-admin-icon" aria-hidden="true">' . ($std === 'welcome' ? '🏠' : '✨') . '</span>');
        $tags = ($s['published'] ? '<span class="tag tag-green">Shown</span>' : '<span class="tag">Hidden</span>') .
                ($std === 'welcome' ? ' <span class="tag">Welcome slide</span>' : ($std !== '' ? ' <span class="tag">Standard</span>' : '')) .
                ($kind !== 'feature' && $std === '' ? ' <span class="tag">' . h(SLIDE_CATEGORIES[$s['category']]) . '</span>' : '');
        $more = $s['link'] !== '' ? '<span class="small muted">' . ($kind !== 'feature' ? h($s['button'] !== '' ? $s['button'] : 'Open') . ' → ' : 'Link: ') . h(text_cut($s['link'], 50)) . '</span>' : '';
        $form = function ($action, $label, $extra = '', $cls = 'btn-ghost', $confirm = '') use ($hidden, $id) {
            return '<form method="post" action="admin.php"' . ($confirm !== '' ? ' data-confirm="' . h($confirm) . '"' : '') . '>' . $hidden .
                   '<input type="hidden" name="id" value="' . $id . '">' . $extra . '<button class="btn ' . $cls . ' btn-sm" name="action" value="' . $action . '">' . $label . '</button></form>';
        };
        echo '<li class="slide-item', $s['published'] ? '' : ' is-off', '" id="slide-', $id, '">',
             '<div class="slide-pic"><span class="slide-num">', $i + 1, '</span>', $pic, '</div>',
             '<div class="slide-text"><strong>', h($s['title']), '</strong> ', $tags,
             $s['body'] !== '' ? '<br><span class="small muted">' . h(text_cut($s['body'], 110)) . '</span>' : '', $more !== '' ? '<br>' . $more : '', '</div>',
             '<div class="slide-acts">',
             '<a class="btn btn-primary btn-sm" href="admin.php?view=sliders&amp;edit=', $id, '#slide-form">Edit</a>',
             $i > 0 ? $form('slide_move', '↑<span class="visually-hidden"> Move up</span>', '<input type="hidden" name="dir" value="-1">') : '',
             $i < $count - 1 ? $form('slide_move', '↓<span class="visually-hidden"> Move down</span>', '<input type="hidden" name="dir" value="1">') : '',
             $form('slide_publish', $s['published'] ? 'Hide' : 'Show', '<input type="hidden" name="on" value="' . ($s['published'] ? '' : '1') . '">'),
             $form('slide_delete', 'Delete', '', 'btn-ghost admin-danger', 'Delete “' . $s['title'] . '”? ' . ($std !== '' ? '(“Put back the standard slides and cards” can bring it back.)' : 'This cannot be undone.')),
             '</div></li>';
    }
    foreach ($autos as $category => $a) {
        echo '<li class="slide-item slide-auto"><div class="slide-pic"><span class="slide-admin-icon" aria-hidden="true">⚙️</span></div>',
             '<div class="slide-text"><strong>', h($a['title']), '</strong> <span class="tag tag-green">Shown</span> <span class="tag">Added by itself: ', h(mb_strtolower(SLIDE_AUTO[$category])), '</span>',
             $a['body'] !== '' ? '<br><span class="small muted">' . h(text_cut($a['body'], 110)) . '</span>' : '', '</div>',
             '<div class="slide-acts"><a class="btn btn-primary btn-sm" href="admin.php?view=sliders&amp;from_auto=', h($category), '#slide-form">Edit as my own slide</a>',
             '<form method="post" action="admin.php">', $hidden, '<input type="hidden" name="category" value="', h($category), '">',
             '<button class="btn btn-ghost btn-sm admin-danger" name="action" value="slide_auto_off">Turn off</button></form></div></li>';
    }
    echo '</ol>';
}

function admin_slides_render($view, $csrf, $settings) {
    $hidden = '<input type="hidden" name="csrf" value="' . h($csrf) . '">';
    try {
        slides_std_seed();                            // the first time: the page's own welcome slide and cards become rows here
        $hero = slides_all('hero');
        $features = slides_all('feature');
        $edit = isset($_GET['edit']) && is_string($_GET['edit']) && $_GET['edit'] !== '' ? slide_get($_GET['edit']) : null;
        $autos = [];
        foreach (slides_auto_on($settings) as $category) {
            if ($a = slide_auto($category, $settings)) {
                $autos[$category] = $a;
            }
        }
    } catch (DbUnavailable | PDOException $e) {
        echo '<p class="notice admin-error">The database could not be read: ', h($e->getMessage()), '</p>';
        return;
    }
    $have = array_flip(array_column(array_merge($hero, $features), 'id'));
    $missing = count(array_diff_key(SLIDES_STD, $have));
    $form = $_SESSION['slide_form'] ?? [];
    unset($_SESSION['slide_form']);
    $fromAuto = !$edit && !$form && isset($_GET['from_auto']) && is_string($_GET['from_auto']) && isset($autos[$_GET['from_auto']]) ? $_GET['from_auto'] : '';
    if ($fromAuto !== '') {
        $a = $autos[$fromAuto];
        $form = ['kind' => 'hero', 'category' => $fromAuto, 'title' => $a['title'], 'body' => $a['body'], 'link' => $a['link'], 'button' => $a['button'],
                 'published' => '1', 'auto_off' => $fromAuto];
    }
    $kind = $edit ? $edit['kind'] : (($form['kind'] ?? ($_GET['kind'] ?? '')) === 'feature' ? 'feature' : 'hero');
    $f = function ($k, $default = '') use ($form, $edit) {
        if (array_key_exists($k, $form)) {
            return (string) $form[$k];
        }
        return $edit ? (string) ($edit[$k] ?? $default) : $default;
    };
    $auto = slides_auto_on($settings);
    $isFeature = $kind === 'feature';
    $isWelcome = $edit && $edit['id'] === SLIDE_WELCOME;
    ?>
        <p class="small muted admin-section-first">Everything on the two sliders of the home page is listed here: press <b>Edit</b> to change a slide or card
          (its words, button, link or picture), <b>↑ ↓</b> to move it, <b>Hide</b> to take it off the home page for a while, or <b>Delete</b>.
          A change shows on the home page at once. <a href="index.html" target="_blank" rel="noopener">Open the home page ↗</a></p>

        <div class="admin-section" id="hero">
          <div class="admin-head"><h2>Hero slides (top of the home page)</h2><a class="btn btn-primary btn-sm" href="admin.php?view=sliders&amp;kind=hero#slide-form">+ Add a slide</a></div>
          <p class="small muted">In this order on the home page; it slides by itself every few seconds. The slides the website adds by itself come last.</p>
          <?php admin_slides_list($hero, 'hero', $hidden, $autos); ?>
        </div>

        <div class="admin-section" id="features">
          <div class="admin-head"><h2>Features slider (cards)</h2><a class="btn btn-primary btn-sm" href="admin.php?view=sliders&amp;kind=feature#slide-form">+ Add a feature card</a></div>
          <?php admin_slides_list($features, 'feature', $hidden); ?>
        </div>

        <?php if ($missing): ?>
        <div class="admin-section">
          <form method="post" action="admin.php" class="admin-inline"><?= $hidden ?>
            <button class="btn btn-ghost btn-sm" name="action" value="slides_std_restore">Put back the standard slides and cards (<?= (int) $missing ?>)</button>
            <span class="small muted">The welcome slide and the 8 feature cards the website came with, for the ones you deleted.</span></form>
        </div>
        <?php endif; ?>

        <div class="card admin-section" id="slide-form">
          <h2><?= $edit ? 'Edit “' . h($edit['title']) . '”' : ($isFeature ? 'Add a feature card' : ($fromAuto !== '' ? 'Make it my own slide' : 'Add a hero slide')) ?></h2>
          <?php if (!$edit && $fromAuto === ''): ?>
          <p class="small"><a href="admin.php?view=sliders&amp;kind=<?= $isFeature ? 'hero' : 'feature' ?>#slide-form"><?= $isFeature ? 'Add a hero slide instead' : 'Add a feature card instead' ?></a></p>
          <?php elseif ($fromAuto !== ''): ?>
          <p class="small muted">A copy of the automatic slide for <?= h(mb_strtolower(SLIDE_AUTO[$fromAuto])) ?>. Once you save it, that automatic slide is turned off, so it does not show twice.</p>
          <?php endif; ?>
          <?php if ($isWelcome): ?>
          <p class="small muted">This is the home page's welcome slide. Without a picture it keeps its exam preview, the “Create free account” button and the three ticks;
            with a picture it becomes a picture slide like the others.</p>
          <?php endif; ?>
          <form method="post" action="admin.php" enctype="multipart/form-data" data-slide-form>
            <?= $hidden ?><input type="hidden" name="action" value="slide_save"><input type="hidden" name="kind" value="<?= $kind ?>">
            <input type="hidden" name="id" value="<?= h($edit['id'] ?? '') ?>">
            <?php if ($fromAuto !== '' || isset(SLIDE_AUTO[$form['auto_off'] ?? ''])): ?><input type="hidden" name="auto_off" value="<?= h($form['auto_off']) ?>"><?php endif; ?>
            <div class="grid grid-2">
              <div class="field"><label for="sl-title">Title</label>
                <input type="text" id="sl-title" name="title" required maxlength="200" value="<?= h($f('title')) ?>" placeholder="<?= $isFeature ? 'Instant results' : 'Class 10 Maths mock test is open' ?>"></div>
              <?php if ($isFeature): ?>
              <div class="field"><label for="sl-icon">Icon (an emoji, optional)</label>
                <input type="text" id="sl-icon" name="icon" maxlength="8" value="<?= h($f('icon')) ?>" placeholder="⚡"></div>
              <?php elseif (!$isWelcome): ?>
              <div class="field"><label for="sl-cat">Category</label>
                <select id="sl-cat" name="category">
                <?php foreach (SLIDE_CATEGORIES as $k => $label): ?>
                  <option value="<?= h($k) ?>"<?= $f('category', 'exam') === $k ? ' selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
                </select></div>
              <?php endif; ?>
            </div>
            <div class="field"><label for="sl-body"><?= $isFeature ? 'Text' : 'A few words (optional)' ?></label>
              <textarea id="sl-body" name="body" rows="3" maxlength="1000" placeholder="<?= $isFeature ? 'Your marks and answers the moment you submit.' : '50 questions, 60 minutes. Free for registered students.' ?>"><?= h($f('body')) ?></textarea></div>
            <div class="grid grid-2">
              <div class="field"><label for="sl-link">Link (optional)</label>
                <input type="text" id="sl-link" name="link" maxlength="300" value="<?= h($f('link')) ?>" placeholder="exams.html  or  shop.php?kind=notes  or  https://…">
                <span class="small muted">Pages: exams.html, notices.php, shop.php?kind=notes, shop.php?kind=ebook, shop.php?kind=questionbank, shop.php?kind=video, library.php.</span></div>
              <?php if (!$isFeature): ?>
              <div class="field"><label for="sl-button">Button text (optional)</label>
                <input type="text" id="sl-button" name="button" maxlength="60" value="<?= h($f('button')) ?>" placeholder="Start the test"></div>
              <?php endif; ?>
            </div>
            <div class="field"><label for="sl-image">Picture (optional)</label>
              <?php if ($edit && $edit['image'] !== '' && shop_path('slides', $edit['image'])): ?>
              <p><img class="admin-thumb" src="admin.php?view=sliders&amp;t=1&amp;img=<?= h($edit['id']) ?>&amp;v=<?= h(shop_pic_v($edit['image'])) ?>" alt="The picture now"></p>
              <?php endif; ?>
              <input id="sl-image" name="image" type="file" accept="image/jpeg,image/png,image/webp" data-shrink="<?= $isFeature ? 400 : 1600 ?>">
              <span class="small muted" data-shrink-note>JPG, PNG or WebP. A big photo from a phone or camera is made smaller on your device before it is sent, so it
                uploads in a few seconds. <?= $isFeature ? 'A small square picture (it replaces the emoji).' : 'Best wide (16:9, like 1600 × 900): keep the important part in the middle.' ?></span></div>
            <div class="field field-check"><label><input type="checkbox" name="published" value="1"<?= ($form ? !empty($form['published']) : ($edit ? $edit['published'] : true)) ? ' checked' : '' ?>> Show it on the home page</label></div>
            <button class="btn btn-primary" type="submit" data-busy="Saving… please wait"><?= $edit ? 'Save' : ($isFeature ? 'Add the card' : 'Add the slide') ?></button>
            <?php if ($edit || $fromAuto !== ''): ?><a class="btn btn-ghost" href="admin.php?view=sliders">Cancel</a><?php endif; ?>
          </form>
          <?php if ($edit && $edit['image'] !== ''): ?>
          <form method="post" action="admin.php" class="admin-inline"><?= $hidden ?><input type="hidden" name="id" value="<?= h($edit['id']) ?>">
            <button class="btn btn-ghost btn-sm" name="action" value="slide_image_remove">Remove the picture</button></form>
          <?php endif; ?>
        </div>

        <div class="card admin-section" id="fit">
          <h2>Pictures in the hero slides</h2>
          <p class="small muted">A slide with a picture fills the whole hero, on phones (portrait) and on computers. Best picture size: 1600 × 900 (wide) — keep the
            important part (text, faces) in the middle.</p>
          <form method="post" action="admin.php"><?= $hidden ?><input type="hidden" name="action" value="slides_fit">
            <?php $fitNow = slides_fit($settings); foreach (SLIDE_FITS as $k => $label): ?>
              <label class="field-check"><input type="radio" name="fit" value="<?= h($k) ?>"<?= $fitNow === $k ? ' checked' : '' ?>> <?= h($label) ?></label>
            <?php endforeach; ?>
            <button class="btn btn-primary btn-sm" type="submit">Save</button>
          </form>
        </div>

        <div class="card admin-section" id="auto">
          <h2>Slides the website adds by itself</h2>
          <p class="small muted">For each one you tick, the home page shows a slide for the newest item, with its own button. It changes by itself when you add something new.</p>
          <form method="post" action="admin.php"><?= $hidden ?><input type="hidden" name="action" value="slides_auto">
            <div class="grid grid-2">
            <?php foreach (SLIDE_AUTO as $k => $label): ?>
              <label class="field-check"><input type="checkbox" name="auto[]" value="<?= h($k) ?>"<?= in_array($k, $auto, true) ? ' checked' : '' ?>> <?= h($label) ?></label>
            <?php endforeach; ?>
            </div>
            <button class="btn btn-primary btn-sm" type="submit">Save</button>
          </form>
        </div>
<?php
}
