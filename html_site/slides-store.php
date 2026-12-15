<?php
/*
 * The home page's sliders (table site_slides), set in Admin → Settings → Home page sliders.
 *   hero      big slides at the top of the home page: a picture, a title, a few words and a button.
 *             Each has a category (an exam, a notice, notes, a PDF, an e-book, a video course or other).
 *             The admin can also let the website add a slide for the newest item of each category by itself.
 *   feature   cards in the "features" slider lower on the home page: an emoji or a picture, a title, a line of text.
 * slides.php sends them to the home page as JSON. Not a page of its own.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/exam-store.php';
require_once __DIR__ . '/shop-store.php';

const SLIDE_KINDS = ['hero' => 'Hero slide', 'feature' => 'Feature card'];
const SLIDE_CATEGORIES = ['exam' => 'Exam', 'notice' => 'Notice / notification', 'notes' => 'Notes', 'pdf' => 'PDF',
                          'ebook' => 'E-book', 'video' => 'Video course', 'other' => 'Other'];
const SLIDE_AUTO = ['exam' => 'The newest open exam', 'notice' => 'The newest notice for everyone', 'notes' => 'The newest notes',
                    'pdf' => 'The newest PDF (question bank)', 'ebook' => 'The newest e-book', 'video' => 'The newest video course'];
const SLIDE_IMAGE_MAX = 10 * 1024 * 1024;                // the admin page makes a big photo smaller before it is sent
const SLIDES_MAX = 40;                                   // of each kind

/*
 * The home page's own welcome slide and its 8 feature cards, as rows the admin can change, hide, move and delete.
 * They are put in the first time the admin opens Home page sliders (site_meta "slides_std" remembers it, so a
 * deleted one does not come back by itself); "Put back the standard slides and cards" adds the missing ones again.
 * Until then index.html shows its own copy of them, which is the same.
 */
const SLIDE_WELCOME = 'std-welcome';
const SLIDES_STD = [
    'std-welcome' => ['hero', 'Online exams that feel like the real exam hall.', 'Timed, full-screen practice exams with your score in seconds, a full answer review and a certificate you can share – on any phone or computer.', 'exams.html', 'Start a free exam', ''],
    'std-card-1' => ['feature', 'Import questions', 'Type, paste a question paper, or upload a PDF and let the AI copy every question.', '', '', '📥'],
    'std-card-2' => ['feature', 'Classes & groups', 'Students by class, section and subject; exams for one group only.', '', '', '🏫'],
    'std-card-3' => ['feature', 'Six reports', 'By exam, student, class, question, group and day – print or export to Excel.', '', '', '📈'],
    'std-card-4' => ['feature', 'Teachers & parents', 'Teacher sign-ins with set permissions, and parent accounts to follow progress.', '', '', '👩‍🏫'],
    'std-card-5' => ['feature', 'Messages', 'Write to a class, a group or one student; it arrives in their account and by email.', '', '', '✉️'],
    'std-card-6' => ['feature', 'Notices & events', 'A notice board for exam dates, holidays and news.', 'notices.php', '', '📌'],
    'std-card-7' => ['feature', 'Auto certificates', 'Made and emailed by themselves, with designs to choose from.', '', '', '🏅'],
    'std-card-8' => ['feature', 'Safe & backed up', 'Private accounts, safely stored passwords and one-click backup.', '', '', '💾'],
];

/* 'welcome', 'card-3' … for the standard rows, '' for the admin's own. */
function slide_std_name($id) {
    return strncmp((string) $id, 'std-', 4) === 0 && isset(SLIDES_STD[$id]) ? substr($id, 4) : '';
}

/* (PostgreSQL gives a CHAR(20) back padded with spaces, so a short id such as std-welcome is trimmed.) */
function slide_from_row($r) {
    return ['id' => rtrim((string) $r['id']), 'kind' => isset(SLIDE_KINDS[$r['kind']]) ? $r['kind'] : 'hero',
            'category' => isset(SLIDE_CATEGORIES[$r['category']]) ? $r['category'] : 'other',
            'title' => (string) $r['title'], 'body' => (string) $r['body'], 'link' => (string) $r['link'],
            'button' => (string) $r['button'], 'icon' => (string) $r['icon'], 'image' => (string) $r['image'],
            'sort_order' => (int) $r['sort_order'], 'published' => (bool) $r['published'], 'created' => (string) $r['created_at']];
}

/* The slides of one kind ('' = both), in the admin's order. */
function slides_all($kind = '', $publishedOnly = false) {
    $where = [];
    $args = [];
    if ($kind !== '') {
        $where[] = 'kind = ?';
        $args[] = $kind;
    }
    if ($publishedOnly) {
        $where[] = 'published = 1';
    }
    $rows = db_all('SELECT * FROM site_slides' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY sort_order, created_at, id', $args);
    return array_map('slide_from_row', $rows);
}

function slide_get($id) {
    $id = (string) $id;
    if ($id === '' || strlen($id) > 20) {
        return null;
    }
    $r = db_one('SELECT * FROM site_slides WHERE id = ?', [$id]);
    return $r ? slide_from_row($r) : null;
}

/* Has the admin's list taken over the home page's own welcome slide and cards? */
function slides_managed() {
    return db_meta('slides_std') !== null;
}

/*
 * Puts the standard welcome slide and cards in as rows. The first time ($restore false) it only runs once, and
 * keeps the home page as it was: the welcome slide first, and the standard cards shown only if the admin has no
 * cards of their own yet (their own cards used to replace them). $restore puts back the ones that were deleted,
 * shown: the welcome slide first, the cards after the others. Returns how many were added.
 */
function slides_std_seed($restore = false) {
    if (!$restore && slides_managed()) {
        return 0;
    }
    $have = [];
    foreach (slides_all() as $s) {
        $have[$s['id']] = true;
    }
    $ownCards = (int) db_value("SELECT COUNT(*) FROM site_slides WHERE kind = 'feature' AND id NOT LIKE 'std-%'") > 0;
    $first = (int) db_value("SELECT MIN(sort_order) FROM site_slides WHERE kind = 'hero'");
    $last = (int) db_value("SELECT MAX(sort_order) FROM site_slides WHERE kind = 'feature'");
    $added = 0;
    $at = 0;
    foreach (SLIDES_STD as $id => list($kind, $title, $body, $link, $button, $icon)) {
        $at++;
        if (isset($have[$id])) {
            continue;
        }
        db_insert('site_slides', ['id' => $id, 'kind' => $kind, 'category' => 'other', 'title' => $title, 'body' => $body,
                                  'link' => $link, 'button' => $button, 'icon' => $icon, 'image' => '',
                                  'sort_order' => $kind === 'hero' ? max(-9999, $first - 10) : min(9999, $last + $at * 10),
                                  'published' => $kind === 'hero' || $restore || !$ownCards ? 1 : 0, 'created_at' => db_now()]);
        $added++;
    }
    slides_renumber('hero');
    slides_renumber('feature');
    if (!slides_managed()) {
        db_meta_set('slides_std', date('Y-m-d H:i:s'));
    }
    return $added;
}

/* Numbers the slides of one kind 10, 20, 30… in their order (so "move up" and new slides have room). */
function slides_renumber($kind, $list = null) {
    $n = 0;
    foreach ($list ?? slides_all($kind) as $s) {
        $n += 10;
        if ($s['sort_order'] !== $n) {
            db_update('site_slides', ['sort_order' => $n], ['id' => $s['id']]);
        }
    }
}

/* Moves a slide one place up ($dir -1) or down (+1) among those of its kind. */
function slide_move($id, $dir) {
    $s = slide_get($id);
    if (!$s) {
        return false;
    }
    $list = slides_all($s['kind']);
    $at = array_search($s['id'], array_column($list, 'id'), true);
    $to = $at + ($dir < 0 ? -1 : 1);
    if ($at === false || $to < 0 || $to >= count($list)) {
        return false;
    }
    [$list[$at], $list[$to]] = [$list[$to], $list[$at]];
    slides_renumber($s['kind'], $list);
    return true;
}

/* A link the home page may use: a page of this website ("shop.php?kind=notes", "exams.html#x") or an https address. */
function slide_clean_link($link) {
    $link = trim(preg_replace('/[\x00-\x1F\x7F]+/', '', (string) $link));
    if ($link === '') {
        return '';
    }
    if (preg_match('~^https://[a-z0-9.-]+(?::\d+)?(?:[/?#][^\s<>"\']*)?$~i', $link)) {
        return substr($link, 0, 300);
    }
    if (preg_match('~^[a-z0-9][a-z0-9._/-]*(?:\?[^\s<>"\'#]*)?(?:#[^\s<>"\']*)?$~i', $link) && strpos($link, '//') === false
        && strpos($link, '..') === false && !preg_match('~^(?:javascript|data|vbscript)\b~i', $link)) {
        return substr($link, 0, 300);
    }
    if (preg_match('~^#[A-Za-z0-9_-]+$~', $link)) {
        return $link;
    }
    return null;
}

/* Saves a slide (new when $f['id'] is empty). $image: a new picture's name, or '' to keep the old one.
 * Returns [id, ''] or [null, what is wrong]. */
function slide_save($f, $image = '') {
    $kind = isset(SLIDE_KINDS[$f['kind'] ?? '']) ? $f['kind'] : 'hero';
    $title = form_one_line($f['title'] ?? '', 200);
    if ($title === '') {
        return [null, 'Please give it a title.'];
    }
    $link = slide_clean_link($f['link'] ?? '');
    if ($link === null) {
        return [null, 'The link should be a page of this website (like shop.php?kind=notes) or an address that starts with https://'];
    }
    $icon = trim(mb_substr(preg_replace('/[\x00-\x1F\x7F<>&"\']+/u', '', (string) ($f['icon'] ?? '')), 0, 4));
    $row = [
        'kind' => $kind,
        'category' => isset(SLIDE_CATEGORIES[$f['category'] ?? '']) ? $f['category'] : 'other',
        'title' => $title,
        'body' => mb_substr(trim(str_replace("\r", '', (string) ($f['body'] ?? ''))), 0, 1000),
        'link' => $link,
        'button' => form_one_line($f['button'] ?? '', 60),
        'icon' => $icon,
        'published' => empty($f['published']) ? 0 : 1,
    ];
    if (isset($f['sort_order']) && $f['sort_order'] !== '') {
        $row['sort_order'] = max(-9999, min(9999, (int) $f['sort_order']));
    }
    $id = (string) ($f['id'] ?? '');
    if ($id !== '') {
        $old = slide_get($id);
        if (!$old) {
            return [null, 'That slide is no longer there.'];
        }
        $row['kind'] = $old['kind'];
        if ($id === SLIDE_WELCOME) {
            $row['category'] = 'other';                 // the welcome slide has no category badge
        }
        if ($image !== '') {
            $row['image'] = $image;
        }
        db_update('site_slides', $row, ['id' => $id]);
        if ($image !== '' && $old['image'] !== '' && ($path = shop_path('slides', $old['image']))) {
            @unlink($path);
        }
        return [$id, ''];
    }
    if ((int) db_value('SELECT COUNT(*) FROM site_slides WHERE kind = ?', [$kind]) >= SLIDES_MAX) {
        return [null, 'There are already ' . SLIDES_MAX . ' of these. Please delete one first.'];
    }
    $id = store_seq_id();                               // sorts in the order they were made
    $row['id'] = $id;
    if (!isset($row['sort_order'])) {                   // a new one goes last
        $row['sort_order'] = min(9999, (int) db_value('SELECT MAX(sort_order) FROM site_slides WHERE kind = ?', [$kind]) + 10);
    }
    $row['image'] = $image;
    $row['created_at'] = db_now();
    db_insert('site_slides', $row);
    return [$id, ''];
}

function slide_delete($id) {
    $old = slide_get($id);
    if (!$old) {
        return false;
    }
    db_run('DELETE FROM site_slides WHERE id = ?', [$old['id']]);
    if ($old['image'] !== '' && ($path = shop_path('slides', $old['image']))) {
        @unlink($path);
    }
    return true;
}

/* Takes a slide's picture away (the slide stays). */
function slide_drop_image($id) {
    $old = slide_get($id);
    if (!$old || $old['image'] === '') {
        return false;
    }
    db_update('site_slides', ['image' => ''], ['id' => $old['id']]);
    if ($path = shop_path('slides', $old['image'])) {
        @unlink($path);
    }
    return true;
}

/* The categories the admin lets the website add a slide for by itself (Settings key slides_auto, "exam,notes"; all until the admin saves). */
function slides_auto_on($settings) {
    if (!isset($settings['slides_auto']) || (string) $settings['slides_auto'] === '') {
        return array_keys(SLIDE_AUTO);                   // not set yet: all of them ("," = none)
    }
    $on = array_filter(explode(',', (string) $settings['slides_auto']));
    return array_values(array_intersect(array_keys(SLIDE_AUTO), $on));
}

/* A slide for the newest item of a category, or null when there is none. */
function slide_auto($category, $settings) {
    try {
        if ($category === 'exam') {
            require_once __DIR__ . '/exam-store.php';
            $list = exams_public(null);
            if (!$list) {
                return null;
            }
            usort($list, function ($a, $b) { return $b['id'] <=> $a['id']; });
            $e = $list[0];
            $bits = array_filter([$e['board'], $e['class_level'] !== '' ? 'Class ' . $e['class_level'] : '', $e['subject'],
                                  $e['questions'] . ' questions', $e['duration'] ? $e['duration'] . ' minutes' : '', $e['fee_text']]);
            return ['category' => 'exam', 'title' => $e['title'], 'body' => $e['description'] !== '' ? text_cut($e['description'], 160) : implode(' · ', $bits),
                    'link' => $e['url'], 'button' => 'Take the test', 'image' => '', 'auto' => true];
        }
        if ($category === 'notice') {
            require_once __DIR__ . '/school-store.php';
            $list = notices_all(false);
            if (!$list) {
                return null;
            }
            $n = $list[0];
            $when = $n['date'] !== '' ? date('j M Y', strtotime($n['date'])) . ($n['time'] !== '' ? ', ' . $n['time'] : '') : '';
            return ['category' => 'notice', 'title' => $n['title'], 'body' => trim(($when !== '' ? $when . ' – ' : '') . text_cut($n['body'], 160), ' –'),
                    'link' => 'notices.php', 'button' => 'Read the notice', 'image' => '', 'auto' => true];
        }
        if (!site_addon('shop', $settings)) {
            return null;
        }
        $kind = ['notes' => 'notes', 'pdf' => 'questionbank', 'ebook' => 'ebook', 'video' => 'video'][$category] ?? '';
        if ($kind === '') {
            return null;
        }
        $newest = null;
        foreach (shop_products(true) as $p) {
            if ($p['kind'] === $kind && (!$newest || strcmp($p['created_at'], $newest['created_at']) > 0)) {
                $newest = $p;
            }
        }
        if (!$newest) {
            return null;
        }
        $price = shop_rupees($newest['price_paise'] ?? 0);
        return ['category' => $category, 'title' => $newest['title'],
                'body' => trim(text_cut((string) ($newest['description'] ?? ''), 150) . ' ' . (($newest['price_paise'] ?? 0) > 0 ? $price : 'Free')),
                'link' => 'shop.php?id=' . rawurlencode($newest['id']), 'button' => $category === 'video' ? 'Watch the course' : 'Get it now',
                'image' => $newest['cover'] !== '' ? shop_cover_url($newest) : '', 'auto' => true];
    } catch (DbUnavailable | PDOException $e) {
        return null;
    }
}

/* How a hero slide's picture fills the hero (Settings key slides_fit): 'fit' shows the whole picture, as big as it goes,
 * over a soft blurred copy of itself that fills the rest; 'fill' covers the whole hero and crops the edges. */
const SLIDE_FITS = ['fit' => 'Show the whole picture (nothing is cut off; a soft copy of it fills the sides)',
                    'fill' => 'Fill the whole hero (the edges of the picture may be cut off, most on phones)'];

function slides_fit($settings) {
    $fit = (string) ($settings['slides_fit'] ?? '');
    return isset(SLIDE_FITS[$fit]) ? $fit : 'fit';
}

/*
 * What the home page shows: ['hero' => [...], 'features' => [...], 'hero_fit' => 'fit' | 'fill', 'managed' => bool].
 * managed: the admin's list has taken over the page's own welcome slide and cards (each standard one says which it
 * is in 'std'), so one that is not in the list was hidden or deleted. Before that, the page keeps its own and adds these.
 */
function slides_public($settings) {
    $out = ['hero' => [], 'features' => [], 'hero_fit' => slides_fit($settings), 'managed' => slides_managed()];
    foreach (slides_all('', true) as $s) {
        $std = slide_std_name($s['id']);
        $item = ['category' => $s['category'], 'category_text' => $std === 'welcome' ? '' : SLIDE_CATEGORIES[$s['category']], 'title' => $s['title'], 'body' => $s['body'],
                 'link' => $s['link'], 'button' => $s['button'], 'icon' => $s['icon'], 'std' => $std,
                 'image' => $s['image'] !== '' && shop_path('slides', $s['image']) ? 'slides.php?img=' . rawurlencode($s['id']) . '&v=' . shop_pic_v($s['image']) : ''];
        $out[$s['kind'] === 'feature' ? 'features' : 'hero'][] = $item;
    }
    foreach (slides_auto_on($settings) as $category) {
        if ($auto = slide_auto($category, $settings)) {
            $auto['category_text'] = SLIDE_CATEGORIES[$category];
            $auto['icon'] = '';
            $auto['std'] = '';
            $out['hero'][] = $auto;
        }
    }
    return $out;
}
