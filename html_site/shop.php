<?php
/*
 * The shop: e-books, notes, question banks and video courses (shop-store.php). shop.php?cover=<id> sends
 * an item's cover photo. A video course plays only on the order page of a paid order (order.php). Anyone can look; buying needs an
 * account. "Buy" makes an order and opens its payment page (order.php): nothing is downloaded
 * before the admin has approved the payment.
 */

require __DIR__ . '/site-layout.php';
require_once __DIR__ . '/shop-store.php';

$settings = contact_settings();
if (!site_addon('shop', $settings)) {
    page_start('Shop', 'shop'); ?>
    <section class="page-head"><div class="container"><h1>Shop</h1><p>The shop is closed just now. Bought items stay in <a href="student.php#purchases">My account → My purchases</a>.</p></div></section>
    <section class="section"><div class="container narrow"><p><a class="btn btn-primary" href="index.html">Home</a></p></div></section>
<?php
    page_end();
    exit;
}

try {
    if (isset($_GET['cover'])) {                         // an item's cover photo (items on sale, and items someone bought)
        $p = shop_product((string) $_GET['cover']);
        $shown = $p && ($p['published'] || db_value("SELECT COUNT(*) FROM site_orders WHERE product_id = ? AND status = 'approved'", [$p['id']]));
        shop_send_image($shown ? shop_path('covers', $p['cover']) : null, 1600, shop_pic_cache($shown ? $p['cover'] : ''));
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'buy') {
        $id = (string) ($_POST['id'] ?? '');
        if (!preg_match('/^[a-f0-9]{16}$/', $id)) {       // not an item of the shop: back to the list (never into an address)
            site_redirect('shop.php');
        }
        $student = student_current();
        if (!$student) {
            site_redirect('student.php?action=login&next=' . rawurlencode('shop.php?id=' . $id));
        }
        if (!student_csrf_ok()) {
            site_flash('That page had expired. Please press Buy again.');
            site_redirect('shop.php?id=' . rawurlencode($id));
        }
        if (!shop_pay_open($settings)) {
            site_flash('Payments are not open yet. Please try again later.');
            site_redirect('shop.php?id=' . rawurlencode($id));
        }
        list($order, $problem) = shop_order_start(shop_product($id), $student, $settings);
        if (!$order) {
            site_flash($problem);
            site_redirect('shop.php');
        }
        site_redirect('order.php?id=' . $order['id']);
    }

    $student = student_current();
    $id = (string) ($_GET['id'] ?? '');
    $product = $id !== '' ? shop_product($id) : null;
    if ($product && !$product['published']) {
        $product = null;
    }
    $products = $product ? [] : shop_products(true);
    $mine = [];
    if ($student) {
        foreach (shop_orders_of($student['email']) as $o) {
            if (!isset($mine[$o['product_id']]) || $o['status'] === 'approved') {
                $mine[$o['product_id']] = $o;
            }
        }
    }
} catch (DbUnavailable | PDOException $e) {
    page_start('Shop', 'shop'); ?>
    <section class="section"><div class="container narrow"><div class="card">
      <h1>Shop</h1><p>The shop is not available right now. Please try again in a few minutes.</p>
    </div></div></section>
<?php
    page_end();
    exit;
}

$kind = isset(SHOP_KINDS[$_GET['kind'] ?? '']) ? $_GET['kind'] : '';
$q = form_one_line($_GET['q'] ?? '', 80);
/* Which class to show. Visitors see everything. A signed-in student sees the
   items for their own class (and the items for every class) until they choose
   "All classes" or another class. */
$myClass = $student && ctype_digit((string) ($student['class_level'] ?? '')) ? (int) $student['class_level'] : 0;
$myClass = $myClass >= 1 && $myClass <= 12 ? $myClass : 0;
$classParam = is_string($_GET['class'] ?? null) ? $_GET['class'] : '';
$classFilter = $classParam === 'all' ? 0
    : (ctype_digit($classParam) && (int) $classParam >= 1 && (int) $classParam <= 12 ? (int) $classParam : $myClass);
$allCount = count($products);
if (!$product) {
    $products = array_values(array_filter($products, function ($p) use ($kind, $q, $classFilter) {
        if ($kind !== '' && $p['kind'] !== $kind) {
            return false;
        }
        if ($classFilter && !shop_for_class($p, $classFilter)) {
            return false;
        }
        return $q === '' || stripos($p['title'] . ' ' . $p['subject'] . ' ' . $p['class_level'] . ' ' . shop_classes_label($p['class_level']) . ' ' . $p['description'], $q) !== false;
    }));
}
/* A link to the list with these choices, changing some of them. */
function shop_list_url(array $change) {
    global $kind, $q, $classFilter, $myClass;
    $now = ['kind' => $kind, 'class' => $classFilter ? (string) $classFilter : ($myClass ? 'all' : ''), 'q' => $q];
    $now = array_merge($now, $change);
    if ($myClass && $now['class'] === (string) $myClass) {
        $now['class'] = '';   // their own class is what they see anyway
    }
    $query = http_build_query(array_filter($now, function ($v) { return $v !== ''; }));
    return 'shop.php' . ($query !== '' ? '?' . $query : '');
}
$flash = site_flash();
$payMethods = pay_methods($settings, ['product_id' => '']);
$payWays = pay_ways_text($settings);

/* The button of an item: Buy, or what the buyer's order is at. */
function shop_button($p, $mine, $big = false) {
    $o = $mine[$p['id']] ?? null;
    $size = $big ? '' : ' btn-sm';
    if ($o && $o['status'] === 'approved') {
        return '<a class="btn btn-primary' . $size . '" href="order.php?id=' . h($o['id']) . '">' . (shop_is_video($p) ? '▶ Watch' : '⬇ Download') . '</a>';
    }
    if ($o && $o['status'] === 'submitted') {
        return '<a class="btn btn-ghost' . $size . '" href="order.php?id=' . h($o['id']) . '">Payment being checked</a>';
    }
    if ($o && $o['status'] === 'awaiting_payment') {
        return '<a class="btn btn-primary' . $size . '" href="order.php?id=' . h($o['id']) . '">Pay ' . h(shop_rupees($p['price_paise'])) . '</a>';
    }
    return '<form method="post" action="shop.php" class="inline-form">' . site_csrf_field() .
           '<input type="hidden" name="action" value="buy"><input type="hidden" name="id" value="' . h($p['id']) . '">' .
           '<button class="btn btn-primary' . $size . '" type="submit">Buy for ' . h(shop_rupees($p['price_paise'])) . '</button></form>';
}

/* An item's cover photo (or, for a video course without one, a plain play sign). */
function shop_cover($p, $class = 'shop-cover') {
    if ($p['cover'] !== '') {
        return '<img class="' . $class . '" src="' . h(shop_cover_url($p)) . '" alt="" loading="lazy" width="640" height="360">';
    }
    return shop_is_video($p) ? '<div class="' . $class . ' shop-cover-none" aria-hidden="true">▶</div>' : '';
}

function shop_tags($p) {
    $out = '<span class="tag">' . h(SHOP_KINDS[$p['kind']]) . '</span>';
    $out .= '<span class="tag tag-orange">' . h($p['class_level'] !== '' ? shop_classes_label($p['class_level']) : 'Every class') . '</span>';
    if ($p['subject'] !== '') {
        $out .= '<span class="tag tag-green">' . h($p['subject']) . '</span>';
    }
    return $out;
}

if ($product) {
    page_start($product['title'], 'shop', '', ($product['description'] ?? '') !== '' ? $product['description']
        : $product['title'] . ': ' . SHOP_KINDS[$product['kind']] . ' from Student Cart Online.'); ?>
    <section class="page-head"><div class="container">
      <p><a class="page-head-back" href="shop.php">← Shop</a></p>
      <h1><?= h($product['title']) ?></h1>
      <p><?= h(SHOP_KINDS[$product['kind']]) ?><?= $product['subject'] !== '' ? ' · ' . h($product['subject']) : '' ?><?= $product['class_level'] !== '' ? ' · ' . h(shop_classes_label($product['class_level'])) : '' ?></p>
    </div></section>
    <section class="section"><div class="container narrow">
      <?php if ($flash): ?><p class="notice notice-info" role="status"><?= h($flash) ?></p><?php endif; ?>
      <div class="card shop-detail">
        <?php $isVideo = shop_is_video($product); $bought = ($mine[$product['id']]['status'] ?? '') === 'approved'; ?>
        <?php if ($isVideo): ?>
        <div class="course-locked-player"><?= shop_cover($product, 'shop-cover shop-cover-big') ?>
          <?php if ($bought): ?><a class="course-play" href="order.php?id=<?= h($mine[$product['id']]['id']) ?>" aria-label="Watch the course">▶</a>
          <?php else: ?><span class="course-lock">🔒 Buy the course to watch it</span><?php endif; ?></div>
        <?php else: ?><?= shop_cover($product, 'shop-cover shop-cover-big') ?><?php endif; ?>
        <div><?= shop_tags($product) ?></div>
        <p class="shop-price"><?= h(shop_rupees($product['price_paise'])) ?></p>
        <?php if ($product['description'] !== ''): ?><p><?= nl2br(h($product['description'])) ?></p><?php endif; ?>
        <ul class="shop-facts">
          <?php if ($isVideo): ?>
          <li>🎬 Video course: <?= h(shop_duration_text($product['duration_minutes'])) ?> of video</li>
          <li>📺 Watch on this website, on a phone or a computer, as often as you like</li>
          <?php else: ?>
          <li>📄 File: <?= h(strtoupper(pathinfo($product['file_name'], PATHINFO_EXTENSION)) ?: 'file') ?>, <?= h(shop_size_text($product['file_size'])) ?></li>
          <?php endif; ?>
          <?php if ($product['pages'] !== '' && !$isVideo): ?><li>📑 <?= h($product['pages']) ?> pages</li><?php endif; ?>
          <?php if ($payWays !== ''): ?><li>💳 <?= h($payWays) ?></li><?php endif; ?>
          <li>✅ <?= ($isVideo ? 'The course' : 'The download') . (pay_online_on($settings) || wallet_on($settings) ? ' opens as soon as your payment is confirmed' : ' opens after we check your payment') ?></li>
        </ul>
        <?= shop_button($product, $mine, true) ?>
        <?php if (!$student): ?><p class="small muted" style="margin-top:12px">You need a free account to buy: <a href="student.php?action=login&amp;next=<?= h(rawurlencode('shop.php?id=' . $product['id'])) ?>">log in</a> or <a href="register.html">register</a>.</p><?php endif; ?>
      </div>
      <div class="card shop-how">
        <h2>How buying works</h2>
        <ol>
          <li>Press <strong>Buy</strong> (log in first).</li>
          <?php $gateways = array_keys(array_filter(['Razorpay' => $payMethods['online'], 'PhonePe' => $payMethods['phonepe']])); $online = (bool) $gateways; ?>
          <?php if ($online || $payMethods['wallet']): ?>
          <li><?= $online ? 'Pay online on ' . h(implode(' or ', $gateways)) . '’s secure page (UPI, card or net banking)' : '' ?><?= $online && $payMethods['wallet'] ? ', or ' : '' ?><?= $payMethods['wallet'] ? ($online ? 'from' : 'Pay from') . ' your wallet in one tap' : '' ?>: it opens at once.</li>
          <?php endif; ?>
          <?php if ($payMethods['upi']): ?>
          <li><?= $online || $payMethods['wallet'] ? 'Or scan' : 'Scan' ?> the QR code with your UPI app, pay the exact amount, then type the 12-digit <strong>UTR</strong> (UPI reference number) and add a screenshot of the payment.</li>
          <li>We check a UPI payment. When it is approved you get an email, and it opens in <strong>My account</strong>.</li>
          <?php endif; ?>
        </ol>
        <p class="small muted">Questions about a payment? <a href="contact.html">Contact us</a>. If a download does not work, press “The download does not work” on your order and your money comes back (see our <a href="refund.html">refund policy</a>).</p>
      </div>
    </div></section>
<?php
    page_end();
    exit;
}

$kindWords = ['ebook' => 'E-books', 'notes' => 'Notes', 'questionbank' => 'Question banks', 'video' => 'Video courses'];
page_start('Shop', 'shop', '', isset($kindWords[$kind])
    ? $kindWords[$kind] . ' for your class and subject from Student Cart Online: pay securely and download at once.' : ''); ?>
    <section class="page-head"><div class="container">
      <h1><?= $kind === 'video' ? 'Video courses' : 'E-books, notes, question banks &amp; video courses' ?></h1>
      <p><?= $kind === 'video' ? 'Long video lessons, from 30 minutes to 3 hours. ' : 'Study material for your exams. ' ?>Pay securely<?= pay_online_on($settings) ? ' online' : ' with UPI' ?><?= wallet_on($settings) ? ' or from your wallet' : '' ?>; it opens as soon as the payment is confirmed.</p>
    </div></section>
    <section class="section"><div class="container">
      <?php if ($flash): ?><p class="notice notice-info" role="status"><?= h($flash) ?></p><?php endif; ?>
      <?php if ($myClass && $classFilter === $myClass): ?>
      <p class="notice notice-info shop-class-note" role="status"><span>Showing what is for <strong>Class <?= $myClass ?></strong> (your class) and for every class.</span> <a href="<?= h(shop_list_url(['class' => 'all'])) ?>">See all classes</a></p>
      <?php elseif ($myClass && $classFilter === 0): ?>
      <p class="notice notice-info shop-class-note" role="status"><span>Showing every class.</span> <a href="<?= h(shop_list_url(['class' => (string) $myClass])) ?>">Show only Class <?= $myClass ?> (your class)</a></p>
      <?php elseif (!$student && $classFilter === 0): ?>
      <p class="small muted">Everything in the shop is shown here. <a href="register.html">Register</a> or <a href="login.html">sign in</a> and the shop shows what is for your class first.</p>
      <?php endif; ?>
      <form class="shop-filter" method="get" action="shop.php">
        <a class="btn btn-sm <?= $kind === '' ? 'btn-primary' : 'btn-ghost' ?>" href="<?= h(shop_list_url(['kind' => '', 'q' => ''])) ?>">All</a>
        <?php foreach (SHOP_KINDS as $k => $label): ?>
        <a class="btn btn-sm <?= $kind === $k ? 'btn-primary' : 'btn-ghost' ?>" href="<?= h(shop_list_url(['kind' => $k, 'q' => ''])) ?>"><?= h($label) ?></a>
        <?php endforeach; ?>
        <?php if ($kind !== ''): ?><input type="hidden" name="kind" value="<?= h($kind) ?>"><?php endif; ?>
        <label class="visually-hidden" for="shop-class">Class</label>
        <select id="shop-class" name="class" data-autosubmit>
          <option value="all"<?= $classFilter === 0 ? ' selected' : '' ?>>All classes</option>
          <?php for ($c = 1; $c <= 12; $c++): ?>
          <option value="<?= $c ?>"<?= $classFilter === $c ? ' selected' : '' ?>>Class <?= $c ?><?= $c === $myClass ? ' (yours)' : '' ?></option>
          <?php endfor; ?>
        </select>
        <label class="visually-hidden" for="shop-q">Search</label>
        <input id="shop-q" type="search" name="q" value="<?= h($q) ?>" placeholder="Search by subject, class…">
        <button class="btn btn-ghost btn-sm" type="submit">Search</button>
      </form>
      <?php if (!$products): ?>
        <div class="card"><p class="muted" style="margin:0"><?php
          if ($classFilter && $allCount > 0 && $q === '') {
              echo 'Nothing ' . ($kind !== '' ? 'of this kind ' : '') . 'for Class ' . $classFilter . ' yet. <a href="' . h(shop_list_url(['class' => 'all'])) . '">See all classes</a>.';
          } else {
              echo $q !== '' || $kind !== '' ? 'Nothing matches. Try another search.' : ($kind === 'video' ? 'New video courses are coming soon. Please check again later.' : 'New e-books, notes, question banks and video courses are coming soon. Please check again later.');
          }
        ?></p></div>
      <?php else: ?>
      <div class="grid grid-3">
        <?php foreach ($products as $p): ?>
        <div class="card exam shop-item">
          <?php if ($p['cover'] !== '' || shop_is_video($p)): ?><a href="shop.php?id=<?= h($p['id']) ?>" tabindex="-1"><?= shop_cover($p) ?></a><?php endif; ?>
          <div><?= shop_tags($p) ?></div>
          <h3><a href="shop.php?id=<?= h($p['id']) ?>"><?= h($p['title']) ?></a></h3>
          <?php if ($p['description'] !== ''): ?><p class="muted small"><?= h(text_cut($p['description'], 140)) ?></p><?php endif; ?>
          <div class="meta"><span class="shop-price-sm"><?= h(shop_rupees($p['price_paise'])) ?></span><?php if (shop_is_video($p)): ?><span>🎬 <?= h(shop_duration_text($p['duration_minutes'])) ?></span><?php else: ?><span>📄 <?= h(shop_size_text($p['file_size'])) ?></span><?php endif; ?><?php if ($p['pages'] !== '' && !shop_is_video($p)): ?><span><?= h($p['pages']) ?> pages</span><?php endif; ?></div>
          <div class="shop-buttons"><a class="btn btn-ghost btn-sm" href="shop.php?id=<?= h($p['id']) ?>">Details</a><?= shop_button($p, $mine) ?></div>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>
      <p class="small muted" style="margin-top:24px"><?= $payWays !== '' ? h($payWays) . '. ' : '' ?>Every payment is checked before the download or course opens. <a href="refund.html">Refund policy</a>.</p>
    </div></section>
<?php
page_end();
