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
        $s = slide_get((string) $_GET['img']);
        shop_send_image($s && $s['image'] !== '' ? shop_path('slides', $s['image']) : null, 1600);
    }
}

function admin_slides_post($action, $settings) {
    if (!in_array($action, ['slide_save', 'slide_delete', 'slide_publish', 'slide_image_remove', 'slides_auto', 'slides_fit'], true)) {
        return;
    }
    $back = ['view' => 'sliders'];
    try {
        switch ($action) {
            case 'slide_save':
                list($image, $problem) = shop_keep_image($_FILES['image'] ?? null, 'slides', SLIDE_IMAGE_MAX);
                if ($problem !== '') {
                    $_SESSION['slide_form'] = $_POST;
                    admin_flash($problem);
                    admin_redirect($back + ['#' => 'slide-form']);
                }
                list($id, $problem) = slide_save($_POST, $image);
                if (!$id) {
                    if ($image !== '' && ($path = shop_path('slides', $image))) {
                        @unlink($path);
                    }
                    $_SESSION['slide_form'] = $_POST;
                    admin_flash($problem);
                    admin_redirect(['view' => 'sliders', 'edit' => (string) ($_POST['id'] ?? ''), '#' => 'slide-form']);
                }
                $s = slide_get($id);
                admin_flash(($s['kind'] === 'feature' ? 'The feature card' : 'The slide') . ' “' . $s['title'] . '” was saved.' .
                            ($s['published'] ? ' It is on the home page now.' : ' It is hidden until you show it.'));
                admin_redirect($back + ['#' => $s['kind'] === 'feature' ? 'features' : 'hero']);
            case 'slide_delete':
                admin_flash(slide_delete((string) ($_POST['id'] ?? '')) ? 'It was deleted.' : 'That was already gone.');
                break;
            case 'slide_publish':
                $s = slide_get((string) ($_POST['id'] ?? ''));
                if ($s) {
                    db_update('site_slides', ['published' => empty($_POST['on']) ? 0 : 1], ['id' => $s['id']]);
                    admin_flash(empty($_POST['on']) ? '“' . $s['title'] . '” is hidden from the home page.' : '“' . $s['title'] . '” is on the home page.');
                }
                break;
            case 'slide_image_remove':
                admin_flash(slide_drop_image((string) ($_POST['id'] ?? '')) ? 'The picture was taken away.' : 'It had no picture.');
                admin_redirect(['view' => 'sliders', 'edit' => (string) ($_POST['id'] ?? ''), '#' => 'slide-form']);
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

/* One table of slides or cards. */
function admin_slides_table($list, $kind, $hidden) {
    if (!$list) {
        echo '<p class="muted">', $kind === 'feature' ? 'No feature cards yet: the home page slides its 8 standard cards. Add your own below.'
                                                       : 'No hero slides yet: the home page shows its standard welcome slide (and the automatic slides you tick).', '</p>';
        return;
    }
    echo '<div class="admin-table" tabindex="0"><table><thead><tr><th>', $kind === 'feature' ? 'Icon / picture' : 'Picture',
         '</th><th>Title</th>', $kind === 'feature' ? '' : '<th>Category</th><th>Button</th>', '<th>Order</th><th>Home page</th><th><span class="visually-hidden">Actions</span></th></tr></thead><tbody>';
    foreach ($list as $s) {
        $id = h($s['id']);
        $pic = $s['image'] !== '' && shop_path('slides', $s['image'])
            ? '<img class="admin-thumb" src="admin.php?view=sliders&amp;img=' . $id . '" alt="">'
            : ($s['icon'] !== '' ? '<span class="slide-admin-icon">' . h($s['icon']) . '</span>' : '<span class="tag">None</span>');
        echo '<tr><td>', $pic, '</td><td><strong>', h($s['title']), '</strong>', $s['body'] !== '' ? '<br><span class="small muted">' . h(text_cut($s['body'], 90)) . '</span>' : '', '</td>';
        if ($kind !== 'feature') {
            echo '<td>', h(SLIDE_CATEGORIES[$s['category']]), '</td><td>', $s['link'] !== '' ? h($s['button'] !== '' ? $s['button'] : 'Open') . '<br><span class="small muted">' . h(text_cut($s['link'], 40)) . '</span>' : '<span class="muted">–</span>', '</td>';
        }
        echo '<td>', (int) $s['sort_order'], '</td><td>', $s['published'] ? '<span class="tag tag-green">Shown</span>' : '<span class="tag">Hidden</span>', '</td>',
             '<td class="admin-actions"><a class="btn btn-ghost btn-sm" href="admin.php?view=sliders&amp;edit=', $id, '#slide-form">Edit</a>',
             '<form method="post" action="admin.php">', $hidden, '<input type="hidden" name="id" value="', $id, '"><input type="hidden" name="on" value="', $s['published'] ? '' : '1',
             '"><button class="btn btn-ghost btn-sm" name="action" value="slide_publish">', $s['published'] ? 'Hide' : 'Show', '</button></form>',
             '<form method="post" action="admin.php" data-confirm="Delete “', h($s['title']), '”? This cannot be undone.">', $hidden,
             '<input type="hidden" name="id" value="', $id, '"><button class="btn btn-ghost btn-sm admin-danger" name="action" value="slide_delete">Delete</button></form></td></tr>';
    }
    echo '</tbody></table></div>';
}

function admin_slides_render($view, $csrf, $settings) {
    $hidden = '<input type="hidden" name="csrf" value="' . h($csrf) . '">';
    try {
        $hero = slides_all('hero');
        $features = slides_all('feature');
        $edit = isset($_GET['edit']) && $_GET['edit'] !== '' ? slide_get((string) $_GET['edit']) : null;
    } catch (DbUnavailable | PDOException $e) {
        echo '<p class="notice admin-error">The database could not be read: ', h($e->getMessage()), '</p>';
        return;
    }
    $form = $_SESSION['slide_form'] ?? [];
    unset($_SESSION['slide_form']);
    $kind = $edit ? $edit['kind'] : (($form['kind'] ?? ($_GET['kind'] ?? '')) === 'feature' ? 'feature' : 'hero');
    $f = function ($k, $default = '') use ($form, $edit) {
        if (array_key_exists($k, $form)) {
            return (string) $form[$k];
        }
        return $edit ? (string) ($edit[$k] ?? $default) : $default;
    };
    $auto = slides_auto_on($settings);
    $isFeature = $kind === 'feature';
    ?>
        <p class="small muted admin-section-first">The home page slides by itself every few seconds (it stops while a visitor points at it or uses the arrows).
          <a href="index.html" target="_blank" rel="noopener">Open the home page ↗</a></p>

        <div class="admin-section" id="hero">
          <div class="admin-head"><h2>Hero slides (top of the home page)</h2><a class="btn btn-primary btn-sm" href="admin.php?view=sliders&amp;kind=hero#slide-form">+ Add a slide</a></div>
          <p class="small muted">The welcome slide with “Explore exams” always comes first; your slides follow it.</p>
          <?php admin_slides_table($hero, 'hero', $hidden); ?>
        </div>

        <div class="card admin-section" id="fit">
          <h2>Pictures in the hero slides</h2>
          <p class="small muted">A slide with a picture fills the whole hero, on phones (portrait) and on computers. Best picture size: 1920 × 1080 (wide) — keep the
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

        <div class="admin-section" id="features">
          <div class="admin-head"><h2>Features slider (cards)</h2><a class="btn btn-primary btn-sm" href="admin.php?view=sliders&amp;kind=feature#slide-form">+ Add a feature card</a></div>
          <?php admin_slides_table($features, 'feature', $hidden); ?>
        </div>

        <div class="card admin-section" id="slide-form">
          <h2><?= $edit ? 'Edit “' . h($edit['title']) . '”' : ($isFeature ? 'Add a feature card' : 'Add a hero slide') ?></h2>
          <?php if (!$edit): ?>
          <p class="small"><a href="admin.php?view=sliders&amp;kind=<?= $isFeature ? 'hero' : 'feature' ?>#slide-form"><?= $isFeature ? 'Add a hero slide instead' : 'Add a feature card instead' ?></a></p>
          <?php endif; ?>
          <form method="post" action="admin.php" enctype="multipart/form-data">
            <?= $hidden ?><input type="hidden" name="action" value="slide_save"><input type="hidden" name="kind" value="<?= $kind ?>">
            <input type="hidden" name="id" value="<?= h($edit['id'] ?? '') ?>">
            <div class="grid grid-2">
              <div class="field"><label for="sl-title">Title</label>
                <input type="text" id="sl-title" name="title" required maxlength="200" value="<?= h($f('title')) ?>" placeholder="<?= $isFeature ? 'Instant results' : 'Class 10 Maths mock test is open' ?>"></div>
              <?php if ($isFeature): ?>
              <div class="field"><label for="sl-icon">Icon (an emoji, optional)</label>
                <input type="text" id="sl-icon" name="icon" maxlength="8" value="<?= h($f('icon')) ?>" placeholder="⚡"></div>
              <?php else: ?>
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
              <p><img class="admin-thumb" src="admin.php?view=sliders&amp;img=<?= h($edit['id']) ?>" alt="The picture now"></p>
              <?php endif; ?>
              <input id="sl-image" name="image" type="file" accept="image/jpeg,image/png,image/webp">
              <span class="small muted">JPG, PNG or WebP up to 5 MB. <?= $isFeature ? 'A small square picture (it replaces the emoji).' : 'Best 1600 × 900 (16:9): it fills the right side of the slide.' ?></span></div>
            <div class="grid grid-2">
              <div class="field"><label for="sl-order">Order</label><input id="sl-order" name="sort_order" type="number" min="-999" max="999" value="<?= h($f('sort_order', '0')) ?>"><span class="small muted">Smaller numbers come first.</span></div>
              <div class="field field-check"><label><input type="checkbox" name="published" value="1"<?= ($form ? !empty($form['published']) : ($edit ? $edit['published'] : true)) ? ' checked' : '' ?>> Show it on the home page</label></div>
            </div>
            <button class="btn btn-primary" type="submit"><?= $edit ? 'Save' : ($isFeature ? 'Add the card' : 'Add the slide') ?></button>
            <?php if ($edit): ?><a class="btn btn-ghost" href="admin.php?view=sliders">Cancel</a><?php endif; ?>
          </form>
          <?php if ($edit && $edit['image'] !== ''): ?>
          <form method="post" action="admin.php" class="admin-inline"><?= $hidden ?><input type="hidden" name="id" value="<?= h($edit['id']) ?>">
            <button class="btn btn-ghost btn-sm" name="action" value="slide_image_remove">Remove the picture</button></form>
          <?php endif; ?>
        </div>
<?php
}
