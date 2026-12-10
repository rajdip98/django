<?php
/*
 * One order of the shop (shop-store.php), for the student who made it:
 *   waiting for payment   the ways to pay that are open (pay-store.php: pay_methods):
 *                           the wallet   one tap, when it holds enough
 *                           online       Razorpay's payment page (order.php?id=…&pay=online&t=…), or PhonePe's
 *                                        (…&pay=phonepe&t=…); the gateway sends the buyer back here and the
 *                                        payment is checked with its API
 *                           UPI          the QR code, UPI ID and amount; then the form for the UTR and a screenshot
 *   payment sent          "being checked" (the UTR can still be corrected until the admin decides)
 *   approved              the download (order.php?id=…&download=1), as often as needed; a video course plays
 *                         on the page instead (order.php?id=…&watch=1 streams it, only to its buyer); and “The download
 *                         does not work”: a refund request (refund-store.php: refund_request)
 *   not approved          the reason, and how to reach us
 *   refunded              how much was given back, and where to
 * order.php?qr=<order id> sends the UPI QR code picture.
 * An exam fee (exam-store.php) is an order too: once approved it unlocks one attempt of the exam. A
 * wallet top-up is one as well: once approved its money is in the wallet.
 */

require __DIR__ . '/site-layout.php';
require_once __DIR__ . '/shop-store.php';

$settings = contact_settings();
$student = student_current();
$id = (string) ($_POST['id'] ?? $_GET['id'] ?? $_GET['qr'] ?? '');

/* Asking Razorpay (or PhonePe) about an order's payment: at most every GW_CHECK_SECONDS for one visitor. */
function order_may_check($orderId) {
    $key = 'gw_checked_' . $orderId;
    if (time() - (int) ($_SESSION[$key] ?? 0) < GW_CHECK_SECONDS) {
        return false;
    }
    $_SESSION[$key] = time();
    return true;
}

/* The link of the "Pay online" button: it only works in this visitor's own session. */
function order_pay_token($orderId) {
    student_session_start();
    return substr(hash_hmac('sha256', 'pay-online|' . $orderId, (string) $_SESSION['csrf']), 0, 32);
}

// Back from Razorpay's payment page: Razorpay adds razorpay_payment_link_id, …_status, razorpay_payment_id and
// razorpay_signature. The order is unlocked only by what Razorpay's API says (gw_check_link); this address is
// only the hint, so a visitor may make the website ask at most every GW_CHECK_SECONDS (unless Razorpay signed it).
if (isset($_GET['razorpay_payment_link_id']) && preg_match('/^[a-f0-9]{24}$/', $id)) {
    try {
        $back = shop_order($id);
        $linkId = (string) $_GET['razorpay_payment_link_id'];
        $mine = $back && $student && $back['email'] === strtolower($student['email']);
        $signed = gw_callback_signature_ok($settings, $_GET) === true;
        if ($back && gw_on($settings) && gw_valid_link_id($linkId) && ($signed || order_may_check($back['id']))) {
            list($state, $message) = gw_check_link($settings, $back, $linkId);
            if ($mine) {
                site_flash(($state === 'paid' ? '✓ ' : '') . $message);
            }
        }
    } catch (DbUnavailable | PDOException $e) {
    }
    site_redirect('order.php?id=' . $id);                  // the plain address (when signed out: the log in page, then back here)
}

// Back from PhonePe's payment page: the address names the PhonePe payment (…&pp=<merchant order id>). The same as above.
if (isset($_GET['pp']) && preg_match('/^[a-f0-9]{24}$/', $id)) {
    try {
        $back = shop_order($id);
        $merchantOrderId = (string) $_GET['pp'];
        $mine = $back && $student && $back['email'] === strtolower($student['email']);
        if ($back && pp_on($settings) && pp_valid_merchant_order_id($merchantOrderId) && order_may_check($back['id'])) {
            list($state, $message) = pp_check($settings, $back, $merchantOrderId);
            if ($mine) {
                site_flash(($state === 'paid' ? '✓ ' : '') . $message);
            }
        }
    } catch (DbUnavailable | PDOException $e) {
    }
    site_redirect('order.php?id=' . $id);
}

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
    if (isset($_GET['download']) && !shop_is_exam_order($order)) {
        $product = shop_product($order['product_id']);
        if ($product && shop_is_video($product)) {
            site_redirect('order.php?id=' . $order['id'] . '#course-video');   // a video course plays on the page; it is not downloaded
        }
        $file = $product ? shop_path('files', $product['file_path']) : null;
        if ($order['status'] !== 'approved') {
            site_flash('The download opens after your payment is approved.');
            site_redirect('order.php?id=' . $order['id']);
        }
        if (!$file) {
            site_flash('Sorry, this file is not available right now. Press “The download does not work” below: we put it back, or give your money back.');
            site_redirect('order.php?id=' . $order['id'] . '#refund');
        }
        if (!isset($_SERVER['HTTP_RANGE']) || preg_match('/^bytes=0-/', (string) $_SERVER['HTTP_RANGE'])) {
            db_run('UPDATE site_orders SET downloads = downloads + 1 WHERE id = ?', [$order['id']]);
        }
        session_write_close();                             // other pages keep working during a long download
        shop_stream_file($file, shop_clean_file_name($product['file_name']));
    }

    // A video course: the video, streamed to the player on this page (only to its buyer, only once paid).
    if (isset($_GET['watch']) && !shop_is_exam_order($order)) {
        $product = shop_product($order['product_id']);
        $file = $product && shop_is_video($product) ? shop_path('files', $product['file_path']) : null;
        $type = $file ? shop_video_type($file) : '';
        if ($order['status'] !== 'approved' || $type === '') {
            http_response_code($order['status'] !== 'approved' ? 403 : 404);
            exit;
        }
        if (!isset($_SERVER['HTTP_RANGE']) || preg_match('/^bytes=0-/', (string) $_SERVER['HTTP_RANGE'])) {
            db_run('UPDATE site_orders SET downloads = downloads + 1 WHERE id = ?', [$order['id']]);
        }
        session_write_close();
        shop_stream_file($file, shop_clean_file_name($product['file_name']), true, $type);
    }

    // "Pay online": a link (not a form), so the browser may go on to Razorpay's (or PhonePe's) page.
    if (isset($_GET['pay']) && in_array($_GET['pay'], ['online', 'phonepe'], true)) {
        $way = $_GET['pay'];
        if (!hash_equals(order_pay_token($order['id']), (string) ($_GET['t'] ?? ''))) {
            site_flash('That link had expired. Please press “Pay online” again.');
        } elseif (!pay_methods($settings, $order)[$way]) {
            site_flash('Online payment is not open right now. Please choose another way to pay.');
        } else {
            list($url, $problem) = $way === 'phonepe' ? pp_link_for($settings, $order) : gw_link_for($settings, $order);
            if ($url === 'paid') {
                site_flash('✓ This order is paid already.');
            } elseif ($url !== '') {
                header('Location: ' . $url, true, 302);
                exit;
            } else {
                site_flash($problem);
            }
        }
        site_redirect('order.php?id=' . $order['id']);
    }

    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $action = (string) ($_POST['action'] ?? '');
        $methods = pay_methods($settings, $order);
        if (!student_csrf_ok()) {
            site_flash('That page had expired. Please send it again.');
        } elseif ($action === 'utr') {
            if (!$methods['upi']) {
                site_flash('Payment by UPI and UTR is not open right now. Please choose another way to pay.');
            } else {
                list($ok, $message) = shop_submit_payment($settings, $order, $_POST['utr'] ?? '', $_POST['paid_from'] ?? '', $_FILES['screenshot'] ?? null);
                site_flash(($ok ? '✓ ' : '') . $message);
                if (!$ok) {
                    $_SESSION['utr_typed'] = form_one_line($_POST['utr'] ?? '', 40);
                }
            }
        } elseif ($action === 'wallet') {
            list($ok, $message) = $methods['wallet'] ? wallet_pay_order($settings, $order) : [false, 'Paying from the wallet is not open right now.'];
            site_flash(($ok ? '✓ ' : '') . $message);
        } elseif ($action === 'check') {
            $viaOn = $order['gw_via'] === 'phonepe' ? pp_on($settings) : gw_on($settings);
            if ($order['gw_link'] === '') {
                site_flash('No online payment was started for this order.');
            } elseif (!$viaOn) {
                site_flash('Online payment is turned off just now, so it cannot be checked. Please contact us with the order number.');
            } elseif (!order_may_check($order['id'])) {
                site_flash('We asked a moment ago. Please wait ' . GW_CHECK_SECONDS . ' seconds and press it again.');
            } else {
                list($state, $message) = $order['gw_via'] === 'phonepe' ? pp_check($settings, $order) : gw_check_link($settings, $order);
                site_flash(($state === 'paid' ? '✓ ' : '') . $message);
            }
        } elseif ($action === 'refund_ask') {
            list($ok, $message) = refund_request($settings, $student, $order, (string) ($_POST['message'] ?? ''));
            site_flash(($ok ? '✓ ' : '') . $message);
        }
        site_redirect('order.php?id=' . $order['id']);
    }
    $isExam = shop_is_exam_order($order);
    $isTopup = shop_is_topup_order($order);
    $product = $isExam || $isTopup ? null : shop_product($order['product_id']);
    $methods = pay_methods($settings, $order);
    $balance = $methods['wallet'] ? wallet_balance($order['email']) : 0;
    $exam = $isExam ? exam_get(exam_fee_exam_id($order)) : null;
    $usedBy = $isExam ? db_one('SELECT id, status FROM site_attempts WHERE order_id = ?', [$order['id']]) : null;
    $refund = refund_last_for($order['id']);
    list($mayAsk) = refund_may_ask($settings, $order);
    $fileMissing = !$isExam && !$isTopup && $order['status'] === 'approved' && refund_download_broken($order);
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
$paidHow = ['wallet' => 'Paid from your wallet', 'online' => 'Paid online (' . pay_via_name($order) . ')'][$order['pay_method']] ?? '';
$wOpt = wallet_options($settings);

/*
 * The ways to pay this order, for the buyer to choose from first. The UPI ones (QR code, UPI ID, Google Pay,
 * the PhonePe app) end with the UTR form; the wallet, Razorpay and the PhonePe gateway open the order at once.
 */
$ways = [];
if ($order['status'] === 'awaiting_payment') {
    $upiOk = $methods['upi'] && shop_can_pay($settings);
    if ($methods['wallet']) {
        $ways['wallet'] = ['👛', 'Wallet', 'Your balance: ' . shop_rupees($balance) . '. Pays in one tap.'];
    }
    if ($upiOk && $upi['qr'] !== '') {
        $ways['qr'] = ['📷', 'UPI QR code', 'Scan the QR code with any UPI app, then send the UTR.'];
    }
    if ($upiOk && $upi['id'] !== '') {
        $ways['upiid'] = ['🔢', 'UPI ID / number', 'Pay to our UPI ID from any UPI app, then send the UTR.'];
        $ways['gpay'] = ['🟢', 'Google Pay', 'Opens Google Pay with the amount filled in, then send the UTR.'];
    }
    if ($methods['phonepe']) {
        $ways['phonepe'] = ['📱', 'PhonePe', 'UPI, card or net banking on PhonePe’s page. Opens at once, no UTR.'];
    } elseif ($upiOk && $upi['id'] !== '') {
        $ways['phonepe-app'] = ['📱', 'PhonePe', 'Opens the PhonePe app with the amount filled in, then send the UTR.'];
    }
    if ($methods['online']) {
        $ways['razorpay'] = ['💳', 'Razorpay', 'UPI, card, net banking or wallets on Razorpay’s secure page. Opens at once, no UTR.'];
    }
}
$chosen = (array) ($_SESSION['pay_way'] ?? []);
$asked = (string) ($_GET['way'] ?? '');
if ($asked === 'choose') {
    unset($chosen[$order['id']]);
} elseif (isset($ways[$asked])) {
    $chosen = array_slice([$order['id'] => $asked] + $chosen, 0, 20, true);   // remembered for this order (back from a payment page, a wrong UTR…)
}
$_SESSION['pay_way'] = $chosen;
$way = $chosen[$order['id']] ?? '';
if (!isset($ways[$way])) {
    $way = '';
    if (count($ways) === 1) {
        $way = (string) key($ways);
    } elseif ($order['gw_link'] !== '' && isset($ways[$order['gw_via'] === 'phonepe' ? 'phonepe' : 'razorpay'])) {
        $way = $order['gw_via'] === 'phonepe' ? 'phonepe' : 'razorpay';    // a payment page was opened already
    } elseif ($typed !== '') {
        $way = isset($ways['qr']) ? 'qr' : (isset($ways['upiid']) ? 'upiid' : '');
    }
}
$upiQuery = $upiLink !== '' ? substr($upiLink, strlen('upi://pay?')) : '';
$gpayLink = $upiQuery !== '' ? 'intent://pay?' . $upiQuery . '#Intent;scheme=upi;package=com.google.android.apps.nbu.paisa.user;end' : '';
$phonepeLink = $upiQuery !== '' ? 'phonepe://pay?' . $upiQuery : '';

function order_utr_form($order, $upi, $typed, $again) { ?>
        <form method="post" action="order.php" enctype="multipart/form-data" class="shop-utr">
          <?= site_csrf_field() ?><input type="hidden" name="action" value="utr"><input type="hidden" name="id" value="<?= h($order['id']) ?>">
          <div class="field">
            <label for="utr">UTR number (12 digits)</label>
            <input type="text" id="utr" name="utr" required inputmode="numeric" autocomplete="off" maxlength="20" pattern="[0-9 \-]{12,20}"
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
            <input type="text" id="paid_from" name="paid_from" maxlength="100" placeholder="Your UPI ID or the name on your bank account" value="<?= h($again ? $order['paid_from'] : '') ?>">
          </div>
          <button class="btn btn-primary" type="submit" data-busy="Checking your payment… (this can take a minute)"><?= $again ? 'Send the corrected details' : 'I have paid – send the UTR' ?></button>
          <p class="small muted" style="margin-top:10px">Please send only real payment details: every UTR is checked against our UPI account before <?= h(shop_unlocks($order)) ?> opens.</p>
        </form>
<?php }

/* Under the download: what happened to a refund request, or the form to say the download does not work. */
function order_refund_part($order, $refund, $mayAsk, $fileMissing, $video = false) {
    if ($refund && in_array($refund['status'], ['requested', 'waiting', 'manual'], true)) { ?>
        <p class="notice notice-info" id="refund">↩ You told us the download does not work (<?= h(substr($refund['created_at'], 0, 16)) ?>).
          <?= $refund['status'] === 'waiting' ? 'We are putting the file back; if it is not back in time, your money is given back by itself.' : 'We are looking at it and will email you.' ?></p>
<?php   return;
    }
    if ($refund && in_array($refund['status'], ['declined', 'fixed'], true)) { ?>
        <p class="small muted" id="refund"><?= $refund['status'] === 'fixed' ? 'The file is back: please download it again.' : 'Your refund request was looked at' . ($refund['note'] !== '' ? ': ' . h($refund['note']) : '.') ?></p>
<?php }
    if (!$mayAsk) {
        return;
    } ?>
        <details class="shop-again" id="refund"<?= $fileMissing ? ' open' : '' ?>>
          <summary><?= $video ? 'The video does not play?' : 'The download does not work?' ?></summary>
          <form method="post" action="order.php"><?= site_csrf_field() ?><input type="hidden" name="action" value="refund_ask"><input type="hidden" name="id" value="<?= h($order['id']) ?>">
            <div class="field"><label for="rf-msg">What goes wrong? (optional)</label>
              <input id="rf-msg" name="message" type="text" maxlength="500" placeholder="For example: the file does not open, or the download stops"></div>
            <button class="btn btn-ghost btn-sm" type="submit" data-busy="Sending…">Tell us and ask for a refund</button>
            <p class="small muted"><?= $fileMissing ? 'The file is missing on our side: your money comes back by itself (or we put the file back first and tell you).'
                                                   : 'We look at it and fix it, or give your money back. If you get your money back, the download is locked.' ?></p>
          </form>
        </details>
<?php
}

page_start('Order ' . $code, $isExam ? 'exams' : ($isTopup ? 'account' : 'shop')); ?>
    <section class="page-head"><div class="container">
      <p><?php if ($isExam): ?><a class="page-head-back" href="<?= $exam ? 'exam.php?id=' . (int) $exam['id'] : 'exams.html' ?>">← The exam</a><?php elseif ($isTopup): ?><a class="page-head-back" href="student.php#wallet">← My wallet</a><?php else: ?><a class="page-head-back" href="shop.php">← Shop</a><?php endif; ?></p>
      <h1><?= h($order['product_title']) ?></h1>
      <p>Order <?= h($code) ?> · <?= h($amount) ?> · <span class="tag <?= shop_status_class($order['status']) ?>"><?= h(shop_status_label($order)) ?></span></p>
    </div></section>
    <section class="section"><div class="container narrow">
      <?php if ($flash): ?><p class="notice <?= strpos($flash, '✓') === 0 ? 'notice-info' : 'admin-error' ?>" role="status"><?= h(preg_replace('/^✓ /u', '', $flash)) ?></p><?php endif; ?>

<?php if ($order['status'] === 'awaiting_payment'): ?>
      <?php if ($isExam): ?><p class="notice notice-info">💳 The fee of this exam is <strong><?= h($amount) ?></strong> for one attempt. The exam opens as soon as the payment is confirmed.</p><?php endif; ?>
      <?php if ($isTopup): ?><p class="notice notice-info">👛 You are adding <strong><?= h($amount) ?></strong> to your wallet. The money is in your wallet as soon as the payment is confirmed.
        <a href="student.php#wallet">Change the amount</a>.</p><?php endif; ?>
      <?php if ($product && shop_is_video($product)): ?><div class="notice notice-info course-locked"><?php if ($product['cover'] !== ''): ?><img src="shop.php?cover=<?= h($product['id']) ?>" alt="" width="160" height="90"><?php endif; ?>
        <p>🔒 <strong>Buy this video course to watch it.</strong> <?= h(shop_duration_text($product['duration_minutes'])) ?> of video for <strong><?= h($amount) ?></strong>.
          It plays on this page as soon as the payment is confirmed. Choose how to pay below: wallet, UPI QR code, UPI ID, Google Pay, PhonePe or Razorpay.</p></div><?php endif; ?>
      <?php if (!$ways): ?>
      <div class="card"><p class="notice admin-error">Payments are not open right now. Please try again later.</p></div>
      <?php endif; ?>

      <?php if ($ways && $way === ''): ?>
      <div class="card pay-choose" id="pay">
        <h2>Choose how you want to pay</h2>
        <p class="small muted">Pick one: you can change it before you pay.</p>
        <div class="pay-tiles" id="pay-ways">
          <?php foreach ($ways as $k => $w): ?>
          <a class="pay-tile" data-way="<?= h($k) ?>" href="order.php?id=<?= h($order['id']) ?>&amp;way=<?= h($k) ?>#pay"><span class="pay-tile-icon" aria-hidden="true"><?= $w[0] ?></span>
            <strong><?= h($w[1]) ?></strong><span class="small muted"><?= h($w[2]) ?></span></a>
          <?php endforeach; ?>
        </div>
      </div>
      <?php elseif ($ways): ?>
      <p class="pay-chosen" id="pay">Paying with <strong><?= $ways[$way][0] ?> <?= h($ways[$way][1]) ?></strong>
        <?php if (count($ways) > 1): ?>· <a href="order.php?id=<?= h($order['id']) ?>&amp;way=choose#pay" data-way-change>Change payment method</a><?php endif; ?></p>
      <?php endif; ?>

      <?php if ($way === 'wallet'): ?>
      <div class="card pay-way" id="pay-wallet">
        <h2>👛 Pay from your wallet</h2>
        <p>Your wallet has <strong><?= h(shop_rupees($balance)) ?></strong>.</p>
        <?php if ($balance >= $order['amount_paise']): ?>
        <form method="post" action="order.php"><?= site_csrf_field() ?><input type="hidden" name="action" value="wallet"><input type="hidden" name="id" value="<?= h($order['id']) ?>">
          <button class="btn btn-primary" type="submit" data-busy="Paying…">Pay <?= h($amount) ?> from my wallet</button></form>
        <p class="small muted">It is taken from your wallet at once and <?= h(shop_unlocks($order)) ?> opens straight away.</p>
        <?php else: ?>
        <p class="small muted">That is not enough for <?= h($amount) ?>.<?php if ($wOpt['topup'] && ($methods['online'] || $methods['upi'])): ?> <a href="student.php?add=<?= h(rtrim(rtrim(number_format(max($wOpt['min'], $order['amount_paise'] - $balance) / 100, 2, '.', ''), '0'), '.')) ?>#wallet">Add money to your wallet</a>, or <a href="order.php?id=<?= h($order['id']) ?>&amp;way=choose#pay">pay another way</a>.<?php else: ?> Please <a href="order.php?id=<?= h($order['id']) ?>&amp;way=choose#pay">pay another way</a>.<?php endif; ?></p>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <?php if ($way === 'razorpay'): ?>
      <div class="card pay-way" id="pay-online">
        <h2>💳 Pay online</h2>
        <p>Pay with <strong>UPI, a debit or credit card, net banking or a wallet app</strong> on Razorpay’s secure page. You come back here when you have paid,
          and <?= h(shop_unlocks($order)) ?> opens at once: there is no UTR to type.</p>
        <p><a class="btn btn-primary" href="order.php?id=<?= h($order['id']) ?>&amp;pay=online&amp;t=<?= h(order_pay_token($order['id'])) ?>" data-busy="Opening the payment page…">Pay <?= h($amount) ?> online</a></p>
        <?php if (gw_mode($settings) === 'test'): ?><p class="small muted">Test mode: no real money is taken.</p><?php endif; ?>
        <?php if ($order['gw_link'] !== '' && $order['gw_via'] === 'razorpay'): ?>
        <form method="post" action="order.php" class="pay-check"><?= site_csrf_field() ?><input type="hidden" name="action" value="check"><input type="hidden" name="id" value="<?= h($order['id']) ?>">
          <span class="small muted">Paid online but this page did not change?</span> <button class="btn btn-ghost btn-sm" type="submit" data-busy="Asking Razorpay…">Check my payment</button></form>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <?php if ($way === 'phonepe' && $methods['phonepe']): ?>
      <div class="card pay-way" id="pay-phonepe">
        <h2>📱 Pay with PhonePe</h2>
        <p>Pay with <strong>UPI (any UPI app), a debit or credit card, or net banking</strong> on PhonePe’s secure page. You come back here when you have paid,
          and <?= h(shop_unlocks($order)) ?> opens at once: there is no UTR to type.</p>
        <p><a class="btn btn-primary" href="order.php?id=<?= h($order['id']) ?>&amp;pay=phonepe&amp;t=<?= h(order_pay_token($order['id'])) ?>" data-busy="Opening PhonePe…">Pay <?= h($amount) ?> with PhonePe</a></p>
        <?php if (pp_mode($settings) === 'test'): ?><p class="small muted">Test mode: no real money is taken.</p><?php endif; ?>
        <?php if ($order['gw_link'] !== '' && $order['gw_via'] === 'phonepe'): ?>
        <form method="post" action="order.php" class="pay-check"><?= site_csrf_field() ?><input type="hidden" name="action" value="check"><input type="hidden" name="id" value="<?= h($order['id']) ?>">
          <span class="small muted">Paid with PhonePe but this page did not change?</span> <button class="btn btn-ghost btn-sm" type="submit" data-busy="Asking PhonePe…">Check my payment</button></form>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <?php if (in_array($way, ['qr', 'upiid', 'gpay', 'phonepe-app'], true)): ?>
      <div class="card shop-pay" id="pay-upi">
        <h2>Step 1 · Pay <?= h($amount) ?> <?= h(['qr' => 'by scanning the UPI QR code', 'upiid' => 'to our UPI ID', 'gpay' => 'with Google Pay', 'phonepe-app' => 'with the PhonePe app'][$way]) ?></h2>
        <div class="shop-pay-grid">
          <?php if ($way === 'qr' && $upi['qr'] !== ''): ?>
          <figure class="shop-qr"><img src="order.php?qr=<?= h($order['id']) ?>" alt="UPI QR code to pay Student Cart Online" width="260" height="260">
            <figcaption>Scan with Google Pay, PhonePe, Paytm, BHIM or any UPI app</figcaption></figure>
          <?php endif; ?>
          <div>
            <p class="shop-price"><?= h($amount) ?></p>
            <?php if ($way === 'gpay'): ?>
            <p><a class="btn btn-primary shop-upi-app" href="<?= h($gpayLink) ?>">Open Google Pay</a></p>
            <p class="small muted">On a phone with Google Pay this opens it with the amount filled in. On a computer or iPhone, open Google Pay and pay to the UPI ID below.</p>
            <?php elseif ($way === 'phonepe-app'): ?>
            <p><a class="btn btn-primary shop-upi-app" href="<?= h($phonepeLink) ?>">Open PhonePe</a></p>
            <p class="small muted">On a phone with PhonePe this opens it with the amount filled in. Otherwise open PhonePe and pay to the UPI ID below.</p>
            <?php endif; ?>
            <?php if ($upi['id'] !== ''): ?>
            <p>UPI ID: <strong class="shop-upi-id" id="upi-id"><?= h($upi['id']) ?></strong>
              <button class="btn btn-ghost btn-sm" type="button" data-copy="<?= h($upi['id']) ?>">Copy</button><?= $upi['name'] !== '' ? '<br>Name: <strong>' . h($upi['name']) . '</strong>' : '' ?></p>
            <?php if ($way === 'qr' || $way === 'upiid'): ?><p><a class="btn btn-ghost btn-sm shop-upi-app" href="<?= h($upiLink) ?>">Open my UPI app (on a phone)</a></p><?php endif; ?>
            <?php endif; ?>
            <ul class="small muted">
              <?php if ($way === 'upiid'): ?><li>In any UPI app choose <strong>Pay to UPI ID / number</strong> and type the UPI ID above.</li><?php endif; ?>
              <li>Pay exactly <strong><?= h($amount) ?></strong>.</li>
              <li>If your app asks for a note, write <strong><?= h($code) ?></strong>.</li>
              <li>Keep the payment screen open: you need the UTR and a screenshot.</li>
            </ul>
            <?php if (trim($upi['note']) !== ''): ?><p class="small"><?= nl2br(h($upi['note'])) ?></p><?php endif; ?>
          </div>
        </div>
      </div>
      <div class="card">
        <h2>Step 2 · Send the UTR</h2>
        <?php order_utr_form($order, $upi, $typed, false); ?>
      </div>
      <?php endif; ?>

<?php elseif ($order['status'] === 'submitted'): ?>
      <div class="card">
        <h2>⏳ We are checking your payment</h2>
        <p>Thank you! We received UTR <strong><?= h($order['utr']) ?></strong> on <?= h($order['submitted_at']) ?>.
          We check every payment in our UPI account. You get an email at <strong><?= h($order['email']) ?></strong>
          as soon as <?= h(shop_unlocks($order)) ?> is unlocked (usually within a few hours).</p>
        <p class="small muted"><?= $isExam ? 'The Start button will appear here and on the exam’s page.' : ($isTopup ? 'The money will appear in <a href="student.php#wallet">My account → Wallet</a>.' : (shop_unlocks($order) === 'the video course' ? 'The video will play here and in <a href="student.php#purchases">My account → My purchases</a>.' : 'The download will appear here and in <a href="student.php#purchases">My account → My purchases</a>.')) ?></p>
        <details class="shop-again">
          <summary>Typed a wrong UTR or sent the wrong screenshot? Correct it</summary>
          <?php order_utr_form($order, $upi, $typed, true); ?>
        </details>
      </div>

<?php elseif ($order['status'] === 'approved' && $isTopup): ?>
      <div class="card shop-ready">
        <h2>✅ <?= h($amount) ?> was added to your wallet</h2>
        <p>Thank you! Your wallet now has <strong><?= h(shop_rupees(wallet_balance($order['email']))) ?></strong>. Use it for exam fees and the shop in one tap.</p>
        <?php if ($order['admin_note'] !== ''): ?><p class="notice notice-info"><?= h($order['admin_note']) ?></p><?php endif; ?>
        <p class="btn-row"><a class="btn btn-primary" href="student.php#wallet">My wallet</a><a class="btn btn-ghost" href="exams.html">Exams</a><?php if (site_addon('shop', $settings)): ?><a class="btn btn-ghost" href="shop.php">Shop</a><?php endif; ?></p>
        <?php if ($paidHow !== ''): ?><p class="small muted"><?= h($paidHow) ?> on <?= h(substr($order['decided_at'], 0, 16)) ?>.</p><?php endif; ?>
      </div>

<?php elseif ($order['status'] === 'approved' && $isExam): ?>
      <div class="card shop-ready">
        <?php if ($usedBy): ?>
        <h2>✅ This fee was used</h2>
        <p>You used this payment for an attempt of <strong><?= h($exam ? $exam['title'] : $order['product_title']) ?></strong>.</p>
        <p class="btn-row"><a class="btn btn-primary" href="exam.php?<?= $usedBy['status'] === 'open' ? 'attempt' : 'result' ?>=<?= h($usedBy['id']) ?>"><?= $usedBy['status'] === 'open' ? 'Back to the exam' : 'See the result' ?></a>
          <?php if ($exam): ?><a class="btn btn-ghost" href="exam.php?id=<?= (int) $exam['id'] ?>">The exam’s page (retest)</a><?php endif; ?></p>
        <?php else: ?>
        <h2>✅ Your exam is unlocked</h2>
        <p><?= h($paidHow !== '' ? $paidHow . '.' : 'Your payment was approved.') ?> Thank you! You can take <strong><?= h($exam ? $exam['title'] : $order['product_title']) ?></strong> once with this fee.</p>
        <?php if ($order['admin_note'] !== ''): ?><p class="notice notice-info"><?= h($order['admin_note']) ?></p><?php endif; ?>
        <?php if ($exam && $exam['published']): ?>
        <form method="post" action="exam.php"><?= site_csrf_field() ?><input type="hidden" name="exam" value="<?= (int) $exam['id'] ?>">
          <button class="btn btn-primary btn-lg" name="action" value="start">Start the exam now</button></form>
        <p class="small muted">The timer starts when you press Start. <a href="exam.php?id=<?= (int) $exam['id'] ?>">Read the exam’s rules first</a>.</p>
        <?php else: ?>
        <p class="notice admin-error">This exam is closed just now. Please <a href="contact.html">contact us</a> with the order number <strong><?= h($code) ?></strong>.</p>
        <?php endif; ?>
        <?php endif; ?>
      </div>

<?php elseif ($order['status'] === 'approved'): ?>
      <div class="card shop-ready">
        <?php if ($product && shop_is_video($product)): ?>
        <h2>▶ Your video course is open</h2>
        <p><?= h($paidHow !== '' ? $paidHow . '.' : 'Your payment was approved.') ?> Thank you for buying <strong><?= h($order['product_title']) ?></strong>!</p>
        <?php if ($order['admin_note'] !== ''): ?><p class="notice notice-info"><?= h($order['admin_note']) ?></p><?php endif; ?>
        <?php if (shop_video_type(shop_path('files', $product['file_path']))): ?>
        <div class="course-player"><video id="course-video" controls controlsList="nodownload" disablePictureInPicture preload="metadata" playsinline
          <?= $product['cover'] !== '' ? 'poster="shop.php?cover=' . h($product['id']) . '"' : '' ?> src="order.php?id=<?= h($order['id']) ?>&amp;watch=1"></video></div>
        <p class="small muted"><?= h(shop_duration_text($product['duration_minutes'])) ?> · Watch it here as often as you like, from any device you sign in on
          (My account → My purchases). If it stops, press play again: it goes on where it was.</p>
        <?php else: ?>
        <p class="notice admin-error">This video is not available right now. Press “The video does not play?” below: we put it back, or give your money back.</p>
        <?php endif; ?>
        <?php elseif ($product && shop_path('files', $product['file_path'])): ?>
        <h2>✅ Your download is ready</h2>
        <p><?= h($paidHow !== '' ? $paidHow . '.' : 'Your payment was approved.') ?> Thank you for buying <strong><?= h($order['product_title']) ?></strong>!</p>
        <?php if ($order['admin_note'] !== ''): ?><p class="notice notice-info"><?= h($order['admin_note']) ?></p><?php endif; ?>
        <p><a class="btn btn-primary" href="order.php?id=<?= h($order['id']) ?>&amp;download=1">⬇ Download (<?= h(shop_size_text($product['file_size'])) ?>)</a></p>
        <p class="small muted">File: <?= h(shop_clean_file_name($product['file_name'])) ?>. You can download it again any time from My account → My purchases.
          A big file can take a while: if the download stops, press the button again.</p>
        <?php else: ?>
        <h2>✅ Your payment was approved</h2>
        <p class="notice admin-error">This file is not available right now. Press “The download does not work” below: we put it back, or give your money back.</p>
        <?php endif; ?>
        <?php order_refund_part($order, $refund, $mayAsk, $fileMissing, $product && shop_is_video($product)); ?>
      </div>

<?php elseif ($order['status'] === 'refunded'): ?>
      <div class="card">
        <h2>↩ This order was refunded</h2>
        <p>We gave back <strong><?= h(shop_rupees($order['refunded_paise'] ?: $order['amount_paise'])) ?></strong><?= $order['decided_at'] !== '' ? ' on ' . h(substr($order['decided_at'], 0, 10)) : '' ?>
          <?= $refund && $refund['refund_to'] === 'hand' ? 'to you directly.' : (pay_refunded_to($order) === 'bank' ? 'to the account you paid from (banks take 5–7 working days).' : 'into your <a href="student.php#wallet">wallet</a>.') ?>
          <?= $isTopup ? '' : h(ucfirst(shop_unlocks($order))) . ' is locked again.' ?></p>
        <?php if ($order['admin_note'] !== ''): ?><p class="notice notice-info"><?= h($order['admin_note']) ?></p><?php endif; ?>
        <?php if ($refund && $refund['refund_to'] === 'bank' && $refund['status'] === 'refunded'): ?><p class="small muted">Refund at the bank:
          <?= h(['pending' => 'on its way', 'done' => 'arrived', 'failed' => 'it did not go through – we are sorting it out and will email you'][$refund['gw_state']] ?? 'on its way') ?>.</p><?php endif; ?>
        <p>Questions? Please <a href="contact.html">contact us</a> with the order number <strong><?= h($code) ?></strong>.</p>
        <?php if ($isExam && $exam && $exam['published']): ?>
        <form method="post" action="exam.php"><?= site_csrf_field() ?><input type="hidden" name="exam" value="<?= (int) $exam['id'] ?>">
          <button class="btn btn-ghost btn-sm" name="action" value="start">Pay the fee again</button></form>
        <?php elseif ($product && $product['published']): ?>
        <form method="post" action="shop.php"><?= site_csrf_field() ?><input type="hidden" name="action" value="buy"><input type="hidden" name="id" value="<?= h($product['id']) ?>">
          <button class="btn btn-ghost btn-sm" type="submit">Make a new order</button></form>
        <?php endif; ?>
      </div>

<?php else: ?>
      <div class="card">
        <h2>We could not confirm this payment</h2>
        <p>We could not find your payment of <?= h($amount) ?><?= $order['utr'] !== '' ? ' with UTR <strong>' . h($order['utr']) . '</strong>' : '' ?>, so <?= $isTopup ? 'nothing was added to your wallet' : h(shop_unlocks($order)) . ' stays locked' ?>.</p>
        <?php if ($order['admin_note'] !== ''): ?><p class="notice admin-error">Reason: <?= h($order['admin_note']) ?></p><?php endif; ?>
        <p>If you did pay, please <a href="contact.html">contact us</a> with the order number <strong><?= h($code) ?></strong> and the screenshot of the payment, and we will look again.</p>
        <?php if ($isTopup && wallet_on($settings)): ?>
        <p><a class="btn btn-ghost btn-sm" href="student.php#wallet">Add money again</a></p>
        <?php elseif ($isExam && $exam && $exam['published']): ?>
        <form method="post" action="exam.php"><?= site_csrf_field() ?><input type="hidden" name="exam" value="<?= (int) $exam['id'] ?>">
          <button class="btn btn-ghost btn-sm" name="action" value="start">Pay again</button></form>
        <?php elseif ($product && $product['published']): ?>
        <form method="post" action="shop.php"><?= site_csrf_field() ?><input type="hidden" name="action" value="buy"><input type="hidden" name="id" value="<?= h($product['id']) ?>">
          <button class="btn btn-ghost btn-sm" type="submit">Make a new order</button></form>
        <?php endif; ?>
      </div>
<?php endif; ?>
    </div></section>
<?php
page_end();
