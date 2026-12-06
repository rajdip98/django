<?php
/*
 * One order of the shop (shop-store.php), for the student who made it:
 *   waiting for payment   the UPI QR code, UPI ID and amount; then the form for the UTR and a screenshot
 *   payment sent          "being checked" (the UTR can still be corrected until the admin decides)
 *   approved              the download (order.php?id=…&download=1), as often as needed
 *   not approved          the reason, and how to reach us
 * order.php?qr=<order id> sends the UPI QR code picture.
 */

require __DIR__ . '/site-layout.php';
require_once __DIR__ . '/shop-store.php';

$settings = contact_settings();
$student = student_current();
$id = (string) ($_POST['id'] ?? $_GET['id'] ?? $_GET['qr'] ?? '');

if (!$student) {
    if (isset($_GET['qr'])) {
        http_response_code(404);
        exit;
    }
    site_redirect(preg_match('/^[a-f0-9]{24}$/', $id) ? 'student.php?action=login&next=' . rawurlencode('order.php?id=' . $id) : 'login.html');
}

try {
    $order = shop_order($id);
    if ($order && $order['email'] !== strtolower($student['email'])) {
        $order = null;                                     // someone else's order: as if it did not exist
    }
    if (!$order) {
        http_response_code(404);
        if (isset($_GET['qr'])) {
            exit;
        }
        page_start('Order not found', 'shop'); ?>
    <section class="section"><div class="container narrow"><div class="card">
      <h1>Order not found</h1><p>This order is not in your account. See <a href="student.php#purchases">My purchases</a> or the <a href="shop.php">shop</a>.</p>
    </div></div></section>
<?php
        page_end();
        exit;
    }

    // The QR code picture (only for the buyer of an order that is not paid yet).
    if (isset($_GET['qr'])) {
        $upi = shop_upi($settings);
        shop_send_image($upi['qr'] !== '' && in_array($order['status'], ['awaiting_payment', 'submitted'], true) ? shop_path('qr', $upi['qr']) : null);
    }

    // The file of an approved order.
    if (isset($_GET['download'])) {
        $product = shop_product($order['product_id']);
        $file = $product ? shop_path('files', $product['file_path']) : null;
        if ($order['status'] !== 'approved') {
            site_flash('The download opens after your payment is approved.');
            site_redirect('order.php?id=' . $order['id']);
        }
        if (!$file) {
            site_flash('Sorry, this file is not available right now. Please write to us from the Contact page and we will send it to you.');
            site_redirect('order.php?id=' . $order['id']);
        }
        if (!isset($_SERVER['HTTP_RANGE']) || preg_match('/^bytes=0-/', (string) $_SERVER['HTTP_RANGE'])) {
            db_run('UPDATE site_orders SET downloads = downloads + 1 WHERE id = ?', [$order['id']]);
        }
        session_write_close();                             // other pages keep working during a long download
        shop_stream_file($file, shop_clean_file_name($product['file_name']));
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        if (!student_csrf_ok()) {
            site_flash('That page had expired. Please send it again.');
        } elseif (($_POST['action'] ?? '') === 'utr') {
            if (!shop_can_pay($settings)) {
                site_flash('Payments are not open right now. Please try again later.');
            } else {
                list($ok, $message) = shop_submit_payment($settings, $order, $_POST['utr'] ?? '', $_POST['paid_from'] ?? '', $_FILES['screenshot'] ?? null);
                site_flash(($ok ? '✓ ' : '') . $message);
                if (!$ok) {
                    $_SESSION['utr_typed'] = form_one_line($_POST['utr'] ?? '', 40);
                }
            }
        }
        site_redirect('order.php?id=' . $order['id']);
    }
    $product = shop_product($order['product_id']);
} catch (DbUnavailable | PDOException $e) {
    page_start('Order', 'shop'); ?>
    <section class="section"><div class="container narrow"><div class="card">
      <h1>Order</h1><p>Your order cannot be shown right now. Please try again in a few minutes.</p>
    </div></div></section>
<?php
    page_end();
    exit;
}

$flash = site_flash();
$typed = (string) ($_SESSION['utr_typed'] ?? '');
unset($_SESSION['utr_typed']);
$upi = shop_upi($settings);
$code = shop_order_code($order['id']);
$amount = shop_rupees($order['amount_paise']);
$upiLink = shop_upi_link($settings, $order);
$statusTag = ['awaiting_payment' => 'tag-orange', 'submitted' => '', 'approved' => 'tag-green', 'rejected' => 'tag-red'][$order['status']];

function order_utr_form($order, $upi, $typed, $again) { ?>
        <form method="post" action="order.php" enctype="multipart/form-data" class="shop-utr">
          <?= site_csrf_field() ?><input type="hidden" name="action" value="utr"><input type="hidden" name="id" value="<?= h($order['id']) ?>">
          <div class="field">
            <label for="utr">UTR number (12 digits)</label>
            <input id="utr" name="utr" required inputmode="numeric" autocomplete="off" maxlength="20" pattern="[0-9 \-]{12,20}"
                   placeholder="e.g. 412345678901" value="<?= h($typed !== '' ? $typed : ($again ? $order['utr'] : '')) ?>">
            <span class="small muted">In your UPI app open the payment: it is called “UTR”, “UPI Ref. No.” or “UPI transaction ID”.</span>
          </div>
          <div class="field">
            <label for="screenshot">Screenshot of the payment<?= $upi['need_shot'] && !($again && $order['screenshot'] !== '') ? '' : ' (optional)' ?></label>
            <input id="screenshot" name="screenshot" type="file" accept="image/jpeg,image/png,image/webp"<?= $upi['need_shot'] && !($again && $order['screenshot'] !== '') ? ' required' : '' ?>>
            <span class="small muted">The “Payment successful” screen (JPG or PNG, up to 5 MB).<?= $again && $order['screenshot'] !== '' ? ' Leave empty to keep the one you sent.' : '' ?></span>
          </div>
          <div class="field">
            <label for="paid_from">Paid from (optional)</label>
            <input id="paid_from" name="paid_from" maxlength="100" placeholder="Your UPI ID or the name on your bank account" value="<?= h($again ? $order['paid_from'] : '') ?>">
          </div>
          <button class="btn btn-primary" type="submit" data-busy="Checking your payment… (this can take a minute)"><?= $again ? 'Send the corrected details' : 'I have paid – send the UTR' ?></button>
          <p class="small muted" style="margin-top:10px">Please send only real payment details: every UTR is checked against our UPI account before the download opens.</p>
        </form>
<?php }

page_start('Order ' . $code, 'shop'); ?>
    <section class="page-head"><div class="container">
      <p><a class="page-head-back" href="shop.php">← Shop</a></p>
      <h1><?= h($order['product_title']) ?></h1>
      <p>Order <?= h($code) ?> · <?= h($amount) ?> · <span class="tag <?= $statusTag ?>"><?= h(SHOP_STATUSES[$order['status']]) ?></span></p>
    </div></section>
    <section class="section"><div class="container narrow">
      <?php if ($flash): ?><p class="notice <?= strpos($flash, '✓') === 0 ? 'notice-info' : 'admin-error' ?>" role="status"><?= h(preg_replace('/^✓ /u', '', $flash)) ?></p><?php endif; ?>

<?php if ($order['status'] === 'awaiting_payment'): ?>
      <div class="card shop-pay">
        <h2>Step 1 · Pay <?= h($amount) ?> by UPI</h2>
        <?php if (!shop_can_pay($settings)): ?>
          <p class="notice admin-error">Payments are not open right now. Please try again later.</p>
        <?php else: ?>
        <div class="shop-pay-grid">
          <?php if ($upi['qr'] !== ''): ?>
          <figure class="shop-qr"><img src="order.php?qr=<?= h($order['id']) ?>" alt="UPI QR code to pay Student Cart Online" width="260" height="260">
            <figcaption>Scan with Google Pay, PhonePe, Paytm, BHIM or any UPI app</figcaption></figure>
          <?php endif; ?>
          <div>
            <p class="shop-price"><?= h($amount) ?></p>
            <?php if ($upi['id'] !== ''): ?>
            <p>UPI ID: <strong class="shop-upi-id"><?= h($upi['id']) ?></strong><?= $upi['name'] !== '' ? '<br>Name: <strong>' . h($upi['name']) . '</strong>' : '' ?></p>
            <p><a class="btn btn-ghost btn-sm shop-upi-app" href="<?= h($upiLink) ?>">Open my UPI app (on a phone)</a></p>
            <?php endif; ?>
            <ul class="small muted">
              <li>Pay exactly <strong><?= h($amount) ?></strong>.</li>
              <li>If your app asks for a note, write <strong><?= h($code) ?></strong>.</li>
              <li>Keep the payment screen open: you need the UTR and a screenshot.</li>
            </ul>
            <?php if (trim($upi['note']) !== ''): ?><p class="small"><?= nl2br(h($upi['note'])) ?></p><?php endif; ?>
          </div>
        </div>
        <?php endif; ?>
      </div>
      <div class="card">
        <h2>Step 2 · Send the UTR</h2>
        <?php order_utr_form($order, $upi, $typed, false); ?>
      </div>

<?php elseif ($order['status'] === 'submitted'): ?>
      <div class="card">
        <h2>⏳ We are checking your payment</h2>
        <p>Thank you! We received UTR <strong><?= h($order['utr']) ?></strong> on <?= h($order['submitted_at']) ?>.
          We check every payment in our UPI account. You get an email at <strong><?= h($order['email']) ?></strong>
          as soon as the download is unlocked (usually within a few hours).</p>
        <p class="small muted">The download will appear here and in <a href="student.php#purchases">My account → My purchases</a>.</p>
        <details class="shop-again">
          <summary>Typed a wrong UTR or sent the wrong screenshot? Correct it</summary>
          <?php order_utr_form($order, $upi, $typed, true); ?>
        </details>
      </div>

<?php elseif ($order['status'] === 'approved'): ?>
      <div class="card shop-ready">
        <h2>✅ Your download is ready</h2>
        <p>Your payment was approved. Thank you for buying <strong><?= h($order['product_title']) ?></strong>!</p>
        <?php if ($order['admin_note'] !== ''): ?><p class="notice notice-info"><?= h($order['admin_note']) ?></p><?php endif; ?>
        <?php if ($product && shop_path('files', $product['file_path'])): ?>
        <p><a class="btn btn-primary" href="order.php?id=<?= h($order['id']) ?>&amp;download=1">⬇ Download (<?= h(shop_size_text($product['file_size'])) ?>)</a></p>
        <p class="small muted">File: <?= h(shop_clean_file_name($product['file_name'])) ?>. You can download it again any time from My account → My purchases.
          A big file can take a while: if the download stops, press the button again.</p>
        <?php else: ?>
        <p class="notice admin-error">This file is not available right now. Please write to us from the <a href="contact.html">Contact page</a> and we will send it to you.</p>
        <?php endif; ?>
      </div>

<?php else: ?>
      <div class="card">
        <h2>We could not confirm this payment</h2>
        <p>We could not find your payment of <?= h($amount) ?><?= $order['utr'] !== '' ? ' with UTR <strong>' . h($order['utr']) . '</strong>' : '' ?>, so the download stays locked.</p>
        <?php if ($order['admin_note'] !== ''): ?><p class="notice admin-error">Reason: <?= h($order['admin_note']) ?></p><?php endif; ?>
        <p>If you did pay, please <a href="contact.html">contact us</a> with the order number <strong><?= h($code) ?></strong> and the screenshot of the payment, and we will look again.</p>
        <?php if ($product && $product['published']): ?>
        <form method="post" action="shop.php"><?= site_csrf_field() ?><input type="hidden" name="action" value="buy"><input type="hidden" name="id" value="<?= h($product['id']) ?>">
          <button class="btn btn-ghost btn-sm" type="submit">Make a new order</button></form>
        <?php endif; ?>
      </div>
<?php endif; ?>
    </div></section>
<?php
page_end();
