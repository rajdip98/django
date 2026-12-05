<?php
/*
 * The shop: e-books, notes and question banks, paid for with UPI.
 *
 *   1. The admin adds an item (title, price, the file: any type, up to 3 GB, uploaded in parts) and the
 *      UPI QR code (Admin → Shop). Files are kept in the private folder, never in public_html.
 *   2. A signed-in student presses Buy (shop.php): an order is made, "waiting for payment".
 *   3. The order page (order.php) shows the QR code, the UPI ID and the amount. After paying, the student
 *      types the UTR (the 12-digit UPI reference number) and adds a screenshot of the payment.
 *   4. The UTR is checked: the rules here (12 digits, not used before, not a made-up number), and the AI
 *      (Google Gemini, else Claude) reads the screenshot: amount, payee, UTR, date, "successful".
 *      The AI cannot see the bank account, so it only says "looks fine", "suspicious" or "looks fake".
 *   5. The admin gets an email for every payment, with the AI's verdict (a fake-looking one says so in
 *      the subject). The admin checks the UPI app, then approves or rejects the order (Admin → Shop).
 *   6. Only an approved order unlocks the file (download.php): nobody can download without paying.
 *
 * Used by shop.php, order.php, download.php and admin.php. Not a page of its own.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/exam-store.php';

const SHOP_KINDS = ['ebook' => 'E-book', 'notes' => 'Notes', 'questionbank' => 'Question bank'];
const SHOP_MAX_BYTES = 3 * 1024 * 1024 * 1024;   // 3 GB
const SHOP_SHOT_MAX = 5 * 1024 * 1024;           // a payment screenshot: up to 5 MB
const SHOP_QR_MAX = 3 * 1024 * 1024;
const SHOP_IMAGE_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
const SHOP_STATUSES = ['awaiting_payment' => 'Waiting for payment', 'submitted' => 'Payment sent – being checked',
                       'approved' => 'Approved – ready to download', 'rejected' => 'Not approved'];
const SHOP_VERDICTS = ['ok' => 'Looks fine', 'suspicious' => 'Suspicious', 'fake' => 'Looks fake', 'unchecked' => 'Not checked by the AI'];
const SHOP_AI_SECONDS = 40;
const SHOP_MAX_UTR_TRIES = 8;                    // UTRs one buyer may send in an hour

/* ------------------------------------------------------------------ folders ---- */

/* A private folder for the shop: files/ (the items), shots/ (payment screenshots), qr/ (the UPI QR code). */
function shop_dir($sub) {
    $base = contact_storage_dir();
    if (!$base || !in_array($sub, ['files', 'shots', 'qr', 'parts'], true)) {
        return null;
    }
    $dir = "$base/shop/$sub";
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) {
        return null;
    }
    return $dir;
}

/* The full path of a file kept in a shop folder, or null (only plain names are accepted). */
function shop_path($sub, $name) {
    $name = (string) $name;
    if (!preg_match('/^[a-f0-9]{16,40}(\.[a-z0-9]{1,8})?$/', $name)) {
        return null;
    }
    $dir = shop_dir($sub);
    return $dir && is_file("$dir/$name") ? "$dir/$name" : null;
}

/* The type of an uploaded picture (by its content, not its name), or ''. */
function shop_image_type($file) {
    $head = (string) @file_get_contents($file, false, null, 0, 16);
    if (strncmp($head, "\xFF\xD8\xFF", 3) === 0) {
        return 'image/jpeg';
    }
    if (strncmp($head, "\x89PNG\r\n\x1a\n", 8) === 0) {
        return 'image/png';
    }
    if (substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WEBP') {
        return 'image/webp';
    }
    return '';
}

/* Keeps an uploaded picture ($_FILES entry) in a shop folder. Returns [file name, problem]. */
function shop_keep_image($f, $sub, $max) {
    if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return ['', ''];
    }
    if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
        return ['', in_array($f['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
            ? 'The picture is too big (up to ' . round($max / 1048576) . ' MB).' : 'The picture did not arrive. Please try again.'];
    }
    if ($f['size'] > $max) {
        return ['', 'The picture is too big (up to ' . round($max / 1048576) . ' MB).'];
    }
    $type = shop_image_type($f['tmp_name']);
    if ($type === '') {
        return ['', 'Please choose a JPG, PNG or WebP picture.'];
    }
    $dir = shop_dir($sub);
    if (!$dir) {
        return ['', 'The private folder for the shop could not be made on the server.'];
    }
    $name = store_id(12) . '.' . SHOP_IMAGE_TYPES[$type];
    if (!@move_uploaded_file($f['tmp_name'], "$dir/$name")) {
        return ['', 'The picture could not be saved on the server.'];
    }
    @chmod("$dir/$name", 0600);
    return [$name, ''];
}

/* Sends a kept picture to the browser (the QR code to buyers, a screenshot to the admin). */
function shop_send_image($path) {
    $type = $path ? shop_image_type($path) : '';
    if ($type === '') {
        http_response_code(404);
        exit;
    }
    header('Content-Type: ' . $type);
    header('Content-Length: ' . filesize($path));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=300');
    readfile($path);
    exit;
}

/* ------------------------------------------------------------------ money ---- */

/* 4950 → "₹49.50", 4900 → "₹49". */
function shop_rupees($paise) {
    $paise = (int) $paise;
    return '₹' . number_format(intdiv($paise, 100)) . ($paise % 100 ? sprintf('.%02d', $paise % 100) : '');
}

/* "49.5" or "₹ 49" → paise, or null. */
function shop_paise_from($text) {
    $text = str_replace([',', '₹', 'Rs', 'rs', ' '], '', trim((string) $text));
    if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/', $text)) {
        return null;
    }
    return (int) round((float) $text * 100);
}

/* "1.2 GB", "340 KB" … */
function shop_size_text($bytes) {
    $bytes = (float) $bytes;
    foreach (['GB' => 1073741824, 'MB' => 1048576, 'KB' => 1024] as $unit => $n) {
        if ($bytes >= $n) {
            return rtrim(rtrim(number_format($bytes / $n, 1, '.', ''), '0'), '.') . ' ' . $unit;
        }
    }
    return (int) $bytes . ' bytes';
}

/* ------------------------------------------------------------------ settings ---- */

function shop_upi($settings) {
    $qr = shop_path('qr', $settings['upi_qr'] ?? '');
    return [
        'id' => trim((string) ($settings['upi_id'] ?? '')),
        'name' => trim((string) ($settings['upi_name'] ?? '')),
        'qr' => $qr ? basename($qr) : '',
        'note' => (string) ($settings['shop_note'] ?? ''),
        'need_shot' => ($settings['shop_need_shot'] ?? '1') !== '0',
        'notify' => trim((string) ($settings['shop_notify'] ?? '')),
        'notify_new' => ($settings['shop_notify_new'] ?? '0') === '1',
    ];
}

/* Who is asked to check the UTRs: the shop's own admin emails, else the address for form emails. */
function shop_admin_emails($settings) {
    $list = trim((string) ($settings['shop_notify'] ?? ''));
    return $list !== '' ? $list : trim((string) ($settings['to'] ?? ''));
}

/* True when buyers can pay: a QR code or a UPI ID is set. */
function shop_can_pay($settings) {
    $upi = shop_upi($settings);
    return $upi['qr'] !== '' || $upi['id'] !== '';
}

function shop_valid_upi_id($id) {
    return (bool) preg_match('/^[A-Za-z0-9.\-_]{2,256}@[A-Za-z][A-Za-z0-9.\-]{1,63}$/', $id);
}

/* The upi://pay link that opens a UPI app on a phone, with the amount filled in. */
function shop_upi_link($settings, $order) {
    $upi = shop_upi($settings);
    if ($upi['id'] === '') {
        return '';
    }
    return 'upi://pay?' . http_build_query([
        'pa' => $upi['id'], 'pn' => $upi['name'] !== '' ? $upi['name'] : 'Student Cart Online',
        'am' => number_format($order['amount_paise'] / 100, 2, '.', ''), 'cu' => 'INR',
        'tn' => 'Order ' . shop_order_code($order['id']),
    ], '', '&', PHP_QUERY_RFC3986);
}

/* ------------------------------------------------------------------ products ---- */

function shop_product_from_row($r) {
    return [
        'id' => $r['id'], 'kind' => isset(SHOP_KINDS[$r['kind']]) ? $r['kind'] : 'ebook', 'title' => $r['title'],
        'description' => (string) $r['description'], 'class_level' => (string) ($r['class_level'] ?? ''),
        'subject' => (string) ($r['subject'] ?? ''), 'price_paise' => (int) $r['price_paise'],
        'file_name' => (string) $r['file_name'], 'file_path' => (string) $r['file_path'], 'file_size' => (int) $r['file_size'],
        'pages' => (string) ($r['pages'] ?? ''), 'published' => (bool) $r['published'], 'sort_order' => (int) $r['sort_order'],
        'created_at' => (string) $r['created_at'], 'updated_at' => (string) $r['updated_at'],
    ];
}

/* All items (or only those on sale), in the admin's order. */
function shop_products($onSaleOnly = false) {
    $rows = db_all('SELECT * FROM site_products' . ($onSaleOnly ? ' WHERE published = 1' : '') . ' ORDER BY sort_order, created_at DESC');
    $list = array_map('shop_product_from_row', $rows);
    if ($onSaleOnly) {
        $list = array_values(array_filter($list, function ($p) { return $p['file_path'] !== '' && shop_path('files', $p['file_path']); }));
    }
    return $list;
}

function shop_product($id) {
    $r = db_one('SELECT * FROM site_products WHERE id = ?', [(string) $id]);
    return $r ? shop_product_from_row($r) : null;
}

/* Saves an item: $p as from the admin's form. Returns [id, problem]. */
function shop_product_save($p) {
    $p['title'] = form_one_line($p['title'] ?? '', 200);
    $p['kind'] = isset(SHOP_KINDS[$p['kind'] ?? '']) ? $p['kind'] : 'ebook';
    if ($p['title'] === '') {
        return ['', 'Please give the item a title.'];
    }
    if (!isset($p['price_paise']) || $p['price_paise'] === null || $p['price_paise'] < 100) {
        return ['', 'Please give a price of at least ₹1 (for example 49 or 49.50).'];
    }
    if (!empty($p['published']) && (string) ($p['file_path'] ?? '') === '') {
        return ['', 'Upload the file before putting the item on sale.'];
    }
    $row = [
        'kind' => $p['kind'], 'title' => $p['title'], 'description' => text_cut(str_replace("\r", '', (string) ($p['description'] ?? '')), 3000),
        'class_level' => form_one_line($p['class_level'] ?? '', 40), 'subject' => form_one_line($p['subject'] ?? '', 100),
        'price_paise' => (int) $p['price_paise'], 'pages' => form_one_line($p['pages'] ?? '', 20),
        'published' => empty($p['published']) ? 0 : 1, 'sort_order' => (int) ($p['sort_order'] ?? 0), 'updated_at' => db_now(),
    ];
    foreach (['file_name', 'file_path', 'file_size'] as $k) {
        if (array_key_exists($k, $p)) {
            $row[$k] = $p[$k];
        }
    }
    $id = (string) ($p['id'] ?? '');
    if ($id !== '' && shop_product($id)) {
        db_update('site_products', $row, ['id' => $id]);
        return [$id, ''];
    }
    $id = store_id(8);
    db_insert('site_products', $row + ['id' => $id, 'created_at' => db_now(), 'file_name' => $row['file_name'] ?? '',
                                       'file_path' => $row['file_path'] ?? '', 'file_size' => (int) ($row['file_size'] ?? 0)]);
    return [$id, ''];
}

/*
 * Removes an item. An item someone has paid for is only taken off sale (its buyers keep their download).
 * Returns a message.
 */
function shop_product_remove($id) {
    $p = shop_product($id);
    if (!$p) {
        return 'That item was already gone.';
    }
    $sold = (int) db_value("SELECT COUNT(*) FROM site_orders WHERE product_id = ? AND status IN ('approved', 'submitted')", [$id]);
    if ($sold) {
        db_update('site_products', ['published' => 0, 'updated_at' => db_now()], ['id' => $id]);
        return "“{$p['title']}” has $sold paid order(s), so it was taken off sale instead (its buyers can still download it).";
    }
    db_run('DELETE FROM site_products WHERE id = ?', [$id]);
    db_run("DELETE FROM site_orders WHERE product_id = ? AND status = 'awaiting_payment'", [$id]);
    $file = shop_path('files', $p['file_path']);
    if ($file) {
        @unlink($file);
    }
    return "“{$p['title']}” was removed.";
}

/* A file name a browser can save: letters, digits, spaces, . - _ ( ) only. */
function shop_clean_file_name($name) {
    $name = basename(str_replace('\\', '/', (string) $name));
    $name = preg_replace('/[^\w .()\-]+/u', '_', $name);
    $name = trim(preg_replace('/_+/', '_', $name), ' ._');
    return text_cut($name !== '' ? $name : 'download', 180);
}

/* ------------------------------------------------------------------ orders ---- */

function shop_order_from_row($r) {
    return [
        'id' => $r['id'], 'product_id' => $r['product_id'], 'product_title' => $r['product_title'], 'email' => $r['email'],
        'name' => $r['name'], 'amount_paise' => (int) $r['amount_paise'], 'status' => isset(SHOP_STATUSES[$r['status']]) ? $r['status'] : 'awaiting_payment',
        'utr' => (string) $r['utr'], 'paid_from' => (string) ($r['paid_from'] ?? ''), 'screenshot' => (string) $r['screenshot'],
        'submitted_at' => (string) ($r['submitted_at'] ?? ''), 'ai_verdict' => (string) $r['ai_verdict'], 'ai_notes' => (string) $r['ai_notes'],
        'ai_name' => (string) $r['ai_name'], 'admin_note' => (string) $r['admin_note'], 'decided_at' => (string) ($r['decided_at'] ?? ''),
        'downloads' => (int) $r['downloads'], 'created_at' => (string) $r['created_at'], 'admin_mail' => (string) ($r['admin_mail'] ?? ''),
    ];
}

/* The short code buyers and the admin see: "SC-7F3A9B21". */
function shop_order_code($id) {
    return 'SC-' . strtoupper(substr((string) $id, 0, 8));
}

function shop_order($id) {
    if (!preg_match('/^[a-f0-9]{24}$/', (string) $id)) {
        return null;
    }
    $r = db_one('SELECT * FROM site_orders WHERE id = ?', [(string) $id]);
    return $r ? shop_order_from_row($r) : null;
}

function shop_orders_of($email) {
    return array_map('shop_order_from_row', db_all('SELECT * FROM site_orders WHERE email = ? ORDER BY created_at DESC', [strtolower($email)]));
}

/* All orders, or those with one status; payments to check first. */
function shop_orders_all($status = '') {
    $rows = $status !== '' ? db_all('SELECT * FROM site_orders WHERE status = ? ORDER BY created_at DESC', [$status])
                           : db_all('SELECT * FROM site_orders ORDER BY created_at DESC');
    return array_map('shop_order_from_row', $rows);
}

function shop_count_to_check() {
    return (int) db_value("SELECT COUNT(*) FROM site_orders WHERE status = 'submitted'");
}

/*
 * The order of this student for this item: one already paid or waiting is used again,
 * otherwise a new one is made. Returns [order, problem].
 */
function shop_order_start($product, $student, $settings = null) {
    if (!$product || !$product['published']) {
        return [null, 'This item is not on sale.'];
    }
    $email = strtolower($student['email']);
    $open = db_one("SELECT * FROM site_orders WHERE product_id = ? AND email = ? AND status IN ('approved', 'submitted', 'awaiting_payment') " .
                   'ORDER BY created_at DESC', [$product['id'], $email]);
    if ($open) {
        $order = shop_order_from_row($open);
        if ($order['status'] === 'awaiting_payment' && $order['amount_paise'] !== $product['price_paise']) {
            db_update('site_orders', ['amount_paise' => $product['price_paise'], 'product_title' => $product['title']], ['id' => $order['id']]);
            $order['amount_paise'] = $product['price_paise'];
        }
        return [$order, ''];
    }
    $id = store_id(12);
    db_insert('site_orders', [
        'id' => $id, 'product_id' => $product['id'], 'product_title' => $product['title'], 'email' => $email,
        'name' => trim($student['first_name'] . ' ' . $student['last_name']), 'amount_paise' => $product['price_paise'],
        'status' => 'awaiting_payment', 'utr' => '', 'screenshot' => '', 'ai_verdict' => '', 'ai_notes' => '', 'ai_name' => '',
        'admin_note' => '', 'downloads' => 0, 'created_at' => db_now(),
    ]);
    $order = shop_order($id);
    if ($settings && shop_upi($settings)['notify_new']) {
        shop_mail_admin_new($settings, $order);
    }
    return [$order, ''];
}

/* The UTR as typed, without spaces: "4123 5678 9012" → "412356789012". */
function shop_utr_clean($utr) {
    return preg_replace('/[\s\-]+/', '', trim((string) $utr));
}

/*
 * The checks that need no AI. Returns [problem that stops the form (or ''), concerns for the admin].
 */
function shop_utr_rules($order, $utr) {
    if (!preg_match('/^\d{12}$/', $utr)) {
        return ['The UTR is the 12-digit number in your UPI app’s payment details (also called “UPI Ref. No.” or “UPI transaction ID”). Please type all 12 digits.', []];
    }
    $concerns = [];
    if (preg_match('/^(\d)\1{11}$/', $utr) || strpos('012345678901234567890', $utr) !== false || strpos('98765432109876543210', $utr) !== false) {
        $concerns[] = 'The UTR looks made up (repeated or counting digits).';
    }
    $other = db_one("SELECT id, email, status FROM site_orders WHERE utr = ? AND id <> ? AND status <> 'rejected'", [$utr, $order['id']]);
    if ($other) {
        $concerns[] = 'The same UTR was already sent for order ' . shop_order_code($other['id']) .
                      ($other['email'] === $order['email'] ? ' by the same buyer' : ' by another buyer (' . $other['email'] . ')') .
                      ' – one payment cannot pay for two orders.';
    }
    $created = strtotime($order['created_at']);
    if ($created && time() - $created < 20) {
        $concerns[] = 'The UTR was sent only ' . (time() - $created) . ' seconds after the order was made: too fast for a real payment.';
    }
    return ['', $concerns];
}

const SHOP_AI_SYSTEM = <<<'TXT'
You check payment screenshots for a small Indian education website that sells e-books, notes and question banks.
A buyer paid by UPI and sent the UTR (the 12-digit UPI reference number) and a screenshot of the payment.
You cannot see the bank account: you only judge whether the screenshot and the UTR look like a real, successful
payment of the right amount to the right payee. Look for:
- the amount paid (must be the order's amount), the status ("Success", "Paid", "Completed"; not "Pending" or "Failed"),
- the payee (UPI ID or name must match the website's),
- the UTR / UPI Ref. No. / transaction ID in the screenshot (must be the same 12 digits the buyer typed),
- the date and time (should be on or after the time the order was made, give or take a few minutes),
- signs of editing: fonts or spacing that do not match, numbers pasted over, a screenshot of a different app or of a
  receipt for something else, a "request" or "QR" screen instead of a payment-done screen.
Answer "ok" only if everything you can see matches; "suspicious" if something is missing, unclear or does not match;
"fake" if the screenshot is clearly not a successful payment to this payee, or has clearly been edited.
Write each reason as one short, plain sentence for the website's owner. Answer only with the JSON asked for.
TXT;

function shop_ai_schema() {
    return [
        'type' => 'object',
        'properties' => [
            'verdict' => ['type' => 'string', 'enum' => ['ok', 'suspicious', 'fake']],
            'reasons' => ['type' => 'array', 'items' => ['type' => 'string']],
            'amount_seen' => ['type' => 'string'],
            'utr_seen' => ['type' => 'string'],
            'payee_seen' => ['type' => 'string'],
            'date_seen' => ['type' => 'string'],
            'status_seen' => ['type' => 'string'],
        ],
        'required' => ['verdict', 'reasons', 'amount_seen', 'utr_seen', 'payee_seen', 'date_seen', 'status_seen'],
        'additionalProperties' => false,
    ];
}

/* The AI's look at the screenshot. Returns [verdict, reasons, AI's name, error]. */
function shop_ai_check($settings, $order, $utr, $shotPath) {
    $keys = ai_keys($settings);
    if (!$keys) {
        return ['', [], '', 'No AI key is set (Settings → AI).'];
    }
    $upi = shop_upi($settings);
    $type = shop_image_type($shotPath);
    $job = [
        'system' => SHOP_AI_SYSTEM, 'schema' => shop_ai_schema(), 'file' => null, 'image' => ['path' => $shotPath, 'mime' => $type],
        'temperature' => 0, 'max_tokens' => 1500, 'timeout' => SHOP_AI_SECONDS,
        'prompt' => "THE ORDER\nAmount to pay: " . shop_rupees($order['amount_paise']) . ' (' . number_format($order['amount_paise'] / 100, 2, '.', '') . " INR)\n" .
                    'Pay to UPI ID: ' . ($upi['id'] !== '' ? $upi['id'] : '(not given; QR code only)') . "\n" .
                    'Payee name: ' . ($upi['name'] !== '' ? $upi['name'] : '(not given)') . "\n" .
                    'Order made at: ' . $order['created_at'] . " (server time, UTC" . date('P') . ")\n" .
                    'Now: ' . db_now() . " (server time, UTC" . date('P') . ")\n" .
                    'UTR typed by the buyer: ' . $utr . "\n\nThe buyer's screenshot is attached. Check it.",
        'example' => ['verdict' => 'ok', 'reasons' => ['…'], 'amount_seen' => '₹49', 'utr_seen' => '…', 'payee_seen' => '…', 'date_seen' => '…', 'status_seen' => 'Success'],
        'check' => function ($text) {
            $d = ai_json($text);
            if (!$d || !in_array($d['verdict'] ?? '', ['ok', 'suspicious', 'fake'], true)) {
                return [null, 'The AI’s answer could not be read.'];
            }
            return [$d, ''];
        },
    ];
    $first = ($settings['ai_first'] ?? '') === 'claude' ? $settings : array_merge($settings, ['ai_first' => 'gemini']);
    list($d, $error, , $ai) = ai_run($first, $job);
    if (!$d) {
        return ['', [], '', $error];
    }
    $reasons = [];
    foreach ((array) ($d['reasons'] ?? []) as $r) {
        if (is_string($r) && trim($r) !== '') {
            $reasons[] = form_one_line($r, 200);
        }
    }
    $seen = [];
    foreach (['amount_seen' => 'amount', 'status_seen' => 'status', 'payee_seen' => 'paid to', 'utr_seen' => 'UTR', 'date_seen' => 'date'] as $k => $label) {
        $v = form_one_line($d[$k] ?? '', 80);
        if ($v !== '') {
            $seen[] = "$label: $v";
        }
    }
    if ($seen) {
        $reasons[] = 'The screenshot shows ' . implode('; ', $seen) . '.';
    }
    $utrSeen = preg_replace('/\D/', '', (string) ($d['utr_seen'] ?? ''));
    $verdict = $d['verdict'];
    if ($utrSeen !== '' && strlen($utrSeen) >= 10 && strpos($utrSeen, $utr) === false && strpos($utr, $utrSeen) === false) {
        $reasons[] = 'The UTR in the screenshot is not the one the buyer typed.';
        $verdict = $verdict === 'ok' ? 'suspicious' : $verdict;
    }
    return [$verdict, array_slice($reasons, 0, 8), $ai, ''];
}

/*
 * The buyer sends the UTR (and a screenshot) for an order. Checks it, saves it, emails the admin
 * and the buyer. Returns [ok, message for the buyer].
 */
function shop_submit_payment($settings, $order, $utrText, $paidFrom, $shotFile) {
    if (!in_array($order['status'], ['awaiting_payment', 'submitted'], true)) {
        return [false, 'This order is already ' . strtolower(SHOP_STATUSES[$order['status']]) . '.'];
    }
    $dir = contact_storage_dir();
    if ($dir && form_rate_limited($dir, 'utr-' . md5($order['email']), SHOP_MAX_UTR_TRIES, false)) {
        return [false, 'Too many UTRs were sent from your account. Please wait an hour, or write to us from the Contact page.'];
    }
    $utr = shop_utr_clean($utrText);
    list($problem, $concerns) = shop_utr_rules($order, $utr);
    if ($problem !== '') {
        return [false, $problem];
    }
    $upi = shop_upi($settings);
    list($shot, $problem) = shop_keep_image($shotFile, 'shots', SHOP_SHOT_MAX);
    if ($problem !== '') {
        return [false, $problem];
    }
    if ($shot === '' && $order['screenshot'] !== '' && shop_path('shots', $order['screenshot'])) {
        $shot = $order['screenshot'];                     // sent before: kept
    }
    if ($shot === '' && $upi['need_shot']) {
        return [false, 'Please add a screenshot of the payment (the “Payment successful” screen of your UPI app).'];
    }
    if ($dir) {
        form_rate_limited($dir, 'utr-' . md5($order['email']), SHOP_MAX_UTR_TRIES);
    }

    // The AI reads the screenshot; the rules above always count.
    $verdict = 'unchecked';
    $reasons = [];
    $aiName = '';
    if ($shot !== '') {
        list($v, $r, $aiName, $error) = shop_ai_check($settings, $order, $utr, shop_path('shots', $shot));
        if ($v !== '') {
            $verdict = $v;
            $reasons = $r;
        } else {
            $reasons[] = 'The AI could not check the screenshot: ' . form_one_line($error, 200);
        }
    } else {
        $reasons[] = 'No screenshot was sent, so only the UTR could be checked.';
    }
    if ($concerns) {
        $reasons = array_merge($concerns, $reasons);
        if ($verdict === 'ok' || $verdict === 'unchecked') {
            $verdict = 'suspicious';
        }
        foreach ($concerns as $c) {
            if (strpos($c, 'already sent') !== false || strpos($c, 'made up') !== false) {
                $verdict = 'fake';
            }
        }
    }
    $old = $order['screenshot'];
    $row = [
        'status' => 'submitted', 'utr' => $utr, 'paid_from' => form_one_line($paidFrom, 100), 'screenshot' => $shot,
        'submitted_at' => db_now(), 'ai_verdict' => $verdict, 'ai_notes' => implode("\n", $reasons), 'ai_name' => $aiName,
    ];
    db_update('site_orders', $row, ['id' => $order['id']]);
    if ($old !== '' && $old !== $shot && ($oldPath = shop_path('shots', $old))) {
        @unlink($oldPath);
    }
    $order = array_merge($order, $row);
    shop_mail_admin($settings, $order);                  // asks the admins to check the UTR
    shop_mail_buyer($settings, $order, 'submitted');
    return [true, 'Thank you! Your payment details were sent. We check every payment in our UPI app; you get an email ' .
                  'as soon as the download is unlocked (usually within a few hours).'];
}

/* The admin approves or rejects a payment. Returns a message. */
function shop_decide($settings, $id, $approve, $note) {
    $order = shop_order($id);
    if (!$order) {
        return 'That order was not found.';
    }
    $row = ['status' => $approve ? 'approved' : 'rejected', 'admin_note' => form_one_line($note, 500), 'decided_at' => db_now()];
    db_update('site_orders', $row, ['id' => $id]);
    $order = array_merge($order, $row);
    $sent = shop_mail_buyer($settings, $order, $approve ? 'approved' : 'rejected');
    return ($approve ? 'Approved: ' . $order['name'] . ' can now download “' . $order['product_title'] . '”.'
                     : 'Rejected: the order of ' . $order['name'] . ' stays locked.') .
           ($sent ? ' An email was sent to ' . $order['email'] . '.' : ' (The email to the buyer could not be sent.)');
}

/* ------------------------------------------------------------------ emails ---- */

function shop_site_url($path) {
    list($site) = form_site_host();
    $dir = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/');
    return (function_exists('site_https') && !site_https() ? 'http' : 'https') . '://' . $site . $dir . '/' . $path;
}

/*
 * Asks the admins (shop_admin_emails) to check the UTR of a payment, with what the AI found.
 * The result ("sent" / "failed" / "no address") is kept with the order and shown in Admin → Shop.
 */
function shop_mail_admin($settings, $order) {
    $to = shop_admin_emails($settings);
    if ($to === '') {
        db_update('site_orders', ['admin_mail' => 'none'], ['id' => $order['id']]);
        return false;
    }
    $code = shop_order_code($order['id']);
    $amount = shop_rupees($order['amount_paise']);
    $flag = ['fake' => '⚠ LOOKS FAKE – ', 'suspicious' => '⚠ Suspicious – ', 'ok' => '', 'unchecked' => ''][$order['ai_verdict']] ?? '';
    $subject = "[Student Cart Online] {$flag}Check UTR {$order['utr']}: $amount for {$order['product_title']} ($code)";
    $ask = [
        'fake' => "The AI thinks this payment is FAKE. Do not approve it unless you find $amount with this UTR in your UPI app.",
        'suspicious' => "The AI found something wrong with this payment. Please check it carefully in your UPI app.",
        'ok' => "The AI found nothing wrong with the screenshot. Please still confirm the money arrived.",
        'unchecked' => "The AI could not look at a screenshot, so only the UTR rules were checked.",
    ][$order['ai_verdict']] ?? '';
    $body = "PLEASE CHECK THIS UTR\n" .
            "{$order['name']} says they paid $amount for “{$order['product_title']}”.\n" .
            "Open your UPI app or bank statement and look for UTR {$order['utr']}: did $amount arrive?\n" .
            ($ask !== '' ? "$ask\n" : '') .
            "The file stays locked until you approve the order.\n\n" .
            "Order:      $code\n" .
            "Item:       {$order['product_title']}\n" .
            "Amount:     " . shop_rupees($order['amount_paise']) . "\n" .
            "Buyer:      {$order['name']} <{$order['email']}>\n" .
            "UTR:        {$order['utr']}\n" .
            ($order['paid_from'] !== '' ? "Paid from:  {$order['paid_from']}\n" : '') .
            "Sent at:    {$order['submitted_at']}\n" .
            "Screenshot: " . ($order['screenshot'] !== '' ? 'yes (see the order in Admin → Shop)' : 'no') . "\n\n" .
            'AI CHECK' . ($order['ai_name'] !== '' ? ' (' . $order['ai_name'] . ')' : '') . ': ' . strtoupper(SHOP_VERDICTS[$order['ai_verdict']] ?? $order['ai_verdict']) . "\n" .
            ($order['ai_notes'] !== '' ? '- ' . str_replace("\n", "\n- ", $order['ai_notes']) . "\n" : '') .
            "\nThe AI cannot see your bank account. Before you approve, open your UPI app or bank statement and check that " .
            shop_rupees($order['amount_paise']) . " with UTR {$order['utr']} really arrived.\n\n" .
            "Approve or reject: " . shop_site_url('admin.php?view=shop&order=' . $order['id']) . "\n";
    $sent = form_mail($settings, $to, $subject, $body);
    db_update('site_orders', ['admin_mail' => $sent ? 'sent' : 'failed'], ['id' => $order['id']]);
    return $sent;
}

/* When the admin asked for it: an email as soon as someone presses Buy (before paying). */
function shop_mail_admin_new($settings, $order) {
    $to = shop_admin_emails($settings);
    if ($to === '') {
        return false;
    }
    $code = shop_order_code($order['id']);
    $subject = "[Student Cart Online] New order: {$order['name']} is buying {$order['product_title']} (" . shop_rupees($order['amount_paise']) . ", $code)";
    $body = "{$order['name']} <{$order['email']}> pressed Buy for “{$order['product_title']}” (" . shop_rupees($order['amount_paise']) . ").\n\n" .
            "They have not sent a UTR yet. When they do, you get another email asking you to check it.\n\n" .
            "Orders: " . shop_site_url('admin.php?view=shop#orders') . "\n";
    return form_mail($settings, $to, $subject, $body);
}

function shop_mail_buyer($settings, $order, $what) {
    $code = shop_order_code($order['id']);
    $link = shop_site_url('order.php?id=' . $order['id']);
    $hello = 'Dear ' . ($order['name'] !== '' ? $order['name'] : 'student') . ",\n\n";
    if ($what === 'submitted') {
        $subject = "We got your payment details – order $code";
        $body = $hello . "Thank you for buying “{$order['product_title']}” (" . shop_rupees($order['amount_paise']) . ").\n\n" .
                "We received your UTR {$order['utr']}. We check every payment in our UPI app before unlocking the download; " .
                "you will get another email when it is ready (usually within a few hours).\n\nYour order: $link\n";
    } elseif ($what === 'approved') {
        $subject = "Your download is ready – {$order['product_title']}";
        $body = $hello . "Your payment for “{$order['product_title']}” was checked and approved. Thank you!\n\n" .
                "Download it here (log in with your Student Cart Online account): $link\n" .
                "You can download it again any time from My account → My purchases.\n" .
                ($order['admin_note'] !== '' ? "\nNote from us: {$order['admin_note']}\n" : '');
    } else {
        $subject = "We could not confirm your payment – order $code";
        $body = $hello . "We could not find your payment of " . shop_rupees($order['amount_paise']) . " with UTR {$order['utr']} " .
                "for “{$order['product_title']}”, so the download stays locked.\n" .
                ($order['admin_note'] !== '' ? "\nReason: {$order['admin_note']}\n" : '') .
                "\nIf you did pay, please reply to this email or write to us from the Contact page with the screenshot " .
                "of the payment, and we will look again.\n\nYour order: $link\n";
    }
    $body .= "\nStudent Cart Online\n";
    $replyTo = filter_var(trim(explode(',', (string) ($settings['to'] ?? ''))[0]), FILTER_VALIDATE_EMAIL) ?: '';
    return form_mail($settings, $order['email'], $subject, $body, $replyTo);
}

/* ------------------------------------------------------------------ download ---- */

/*
 * Sends the file of an approved order, in parts when the browser asks for a range (a download that
 * stopped goes on where it was). Works for files of any size.
 */
function shop_stream_file($path, $downloadName) {
    @set_time_limit(0);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $size = filesize($path);
    $start = 0;
    $end = $size - 1;
    header('Accept-Ranges: bytes');
    if (isset($_SERVER['HTTP_RANGE']) && preg_match('/^bytes=(\d*)-(\d*)$/', trim($_SERVER['HTTP_RANGE']), $m) && ($m[1] !== '' || $m[2] !== '')) {
        if ($m[1] === '') {
            $start = max(0, $size - (int) $m[2]);
        } else {
            $start = (int) $m[1];
            $end = $m[2] !== '' ? min((int) $m[2], $size - 1) : $size - 1;
        }
        if ($start > $end || $start >= $size) {
            http_response_code(416);
            header("Content-Range: bytes */$size");
            exit;
        }
        http_response_code(206);
        header("Content-Range: bytes $start-$end/$size");
    }
    $ascii = preg_replace('/[^\x20-\x7e]|["\\\\]/', '_', $downloadName);
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($downloadName));
    header('Content-Length: ' . ($end - $start + 1));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    $fp = fopen($path, 'rb');
    fseek($fp, $start);
    $left = $end - $start + 1;
    while ($left > 0 && !feof($fp) && !connection_aborted()) {
        $buf = fread($fp, (int) min(1048576, $left));
        if ($buf === false || $buf === '') {
            break;
        }
        echo $buf;
        flush();
        $left -= strlen($buf);
    }
    fclose($fp);
    exit;
}
