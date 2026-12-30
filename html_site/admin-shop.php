<?php
/*
 * Used by admin.php: Shop (shop-store.php).
 *   Payments to check   each payment a buyer sent: the UTR, the screenshot, the AI's verdict; Approve / Reject
 *   Orders              every order and what it is at, how it was paid (UPI, the wallet, online); Refund
 *                       (to the wallet, or to the bank for an online payment: pay-store.php)
 *   Items               e-books, notes, question banks and video courses: title, price, the file (any type, 0 bytes to 3 GB,
 *                       uploaded in parts by assets/admin-shop.js, so the hosting's upload limit does not matter)
 *   Payment             the UPI ID, the name, the QR code picture buyers scan, a note for buyers
 * Not a page of its own.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/shop-store.php';

const ADMIN_SHOP_VIEWS = ['shop'];

function admin_shop_titles() {
    return [
        'courses' => ['Video courses', 'Sell long video courses (30 minutes to 3 hours): upload the video, its cover photo and its price. Students must buy a course before it plays; they pay from the wallet, by UPI QR code, or online with Razorpay or PhonePe.'],
        'shop' => ['Shop', 'Sell e-books, notes, question banks and video courses. Buyers pay by UPI and send the UTR (the AI checks it and emails you), or online or from their wallet when those add-ons are on.'],
    ];
}

/* ------------------------------------------------------------------ uploads ---- */

/* Old unfinished uploads (more than a day old) are cleared away. */
function admin_shop_parts_dir() {
    $dir = shop_dir('parts');
    if ($dir) {
        foreach (array_merge(glob("$dir/*.part") ?: [], glob("$dir/*.got") ?: [], glob("$dir/*.done") ?: []) as $old) {
            if (@filemtime($old) < time() - 86400) {
                @unlink($old);
            }
        }
    }
    return $dir;
}

/*
 * One part of an item's file (sent by assets/admin-shop.js). The page sends a few parts at the same time,
 * so they may come in any order: each is written at its own place in parts/<id>.part, and parts/<id>.got
 * lists the parts that are in ("offset length" lines). When every byte is in, the file becomes <id>.done,
 * which "Save item" then moves into files/. A part sent again (after a lost connection) is skipped.
 * Answers {ok, upload, have (bytes in), done}.
 */
function admin_shop_chunk() {
    session_write_close();                                   // parts sent together must not wait for each other's session
    $dir = admin_shop_parts_dir();
    if (!$dir) {
        admin_json(500, ['ok' => false, 'message' => 'The private folder for the shop could not be made on the server.']);
    }
    $total = (int) ($_POST['total'] ?? -1);
    $offset = (int) ($_POST['offset'] ?? -1);
    $upload = (string) ($_POST['upload'] ?? '');
    if ($total < 0 || $total > SHOP_VIDEO_MAX_BYTES) {
        admin_json(400, ['ok' => false, 'message' => 'Files up to 10 GB (a video course) can be uploaded.']);
    }
    if (!empty($_POST['ask'])) {
        admin_shop_chunk_status($dir, $upload, $total);
    }
    if ($upload === '') {
        if ($offset !== 0) {
            admin_json(400, ['ok' => false, 'message' => 'Please choose the file again.']);
        }
        $free = @disk_free_space($dir);
        if ($free !== false && $free < $total + 50 * 1024 * 1024) {
            admin_json(507, ['ok' => false, 'message' => 'There is not enough free space on the hosting for this file (' .
                                                        shop_size_text($total) . '). Free some space in cPanel, or split the file.']);
        }
        $upload = store_id(10);
        touch("$dir/$upload.part");
        @chmod("$dir/$upload.part", 0600);
    } elseif (!preg_match('/^[a-f0-9]{20}$/', $upload)) {
        admin_json(400, ['ok' => false, 'restart' => true, 'message' => 'The upload was interrupted. Please choose the file again.']);
    } elseif (is_file("$dir/$upload.done") && (int) filesize("$dir/$upload.done") === $total) {
        admin_json(200, ['ok' => true, 'upload' => $upload, 'have' => $total, 'done' => true]);   // a part sent again after the end
    } elseif (!is_file("$dir/$upload.part")) {
        admin_json(400, ['ok' => false, 'restart' => true, 'message' => 'The upload was interrupted. Please choose the file again.']);
    }
    $part = "$dir/$upload.part";
    if ($total === 0) {
        if (!@rename($part, "$dir/$upload.done")) {
            admin_json(500, ['ok' => false, 'message' => 'The file could not be saved on the server.']);
        }
        admin_json(200, ['ok' => true, 'upload' => $upload, 'have' => 0, 'done' => true]);
    }
    $f = $_FILES['chunk'] ?? null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
        // Most often the connection broke while the part was on its way: the page sends it again.
        admin_json(400, ['ok' => false, 'retry' => true, 'message' => 'A part of the file did not arrive. Please try again.']);
    }
    $len = (int) filesize($f['tmp_name']);
    if ($offset < 0 || $len < 1 || $offset + $len > $total) {
        admin_json(400, ['ok' => false, 'restart' => true, 'message' => 'A part of the file did not fit. Please choose the file again.']);
    }
    $lock = @fopen("$dir/$upload.got", 'c+');
    if (!$lock || !flock($lock, LOCK_EX)) {
        admin_json(503, ['ok' => false, 'retry' => true, 'message' => 'The server was busy. The part is sent again.']);
    }
    @chmod("$dir/$upload.got", 0600);
    $finish = function ($status, $answer) use ($lock) {
        flock($lock, LOCK_UN);
        fclose($lock);
        admin_json($status, $answer);
    };
    clearstatcache();
    if (!is_file($part)) {                                   // another copy of this part finished the file meanwhile
        $finish(is_file("$dir/$upload.done") ? 200 : 400, is_file("$dir/$upload.done") ? ['ok' => true, 'upload' => $upload, 'have' => $total, 'done' => true]
                                                                : ['ok' => false, 'restart' => true, 'message' => 'The upload was interrupted. Please choose the file again.']);
    }
    $got = [];
    foreach (preg_split('/\n/', (string) stream_get_contents($lock), -1, PREG_SPLIT_NO_EMPTY) as $line) {
        list($o, $l) = array_map('intval', explode(' ', $line . ' 0'));
        $got[$o] = $l;
    }
    if (!isset($got[$offset])) {
        foreach ($got as $o => $l) {
            if ($offset < $o + $l && $o < $offset + $len) {
                $finish(400, ['ok' => false, 'restart' => true, 'message' => 'A part of the file did not fit. Please choose the file again.']);
            }
        }
        $in = fopen($f['tmp_name'], 'rb');
        $out = fopen($part, 'c+b');
        $copied = $in && $out && fseek($out, $offset) === 0 ? stream_copy_to_stream($in, $out) : false;
        $in && fclose($in);
        $out && fclose($out);
        if ($copied !== $len) {
            $finish(507, ['ok' => false, 'message' => 'The file could not be saved on the server (is the hosting full?).']);
        }
        fseek($lock, 0, SEEK_END);
        fwrite($lock, "$offset $len\n");
        fflush($lock);
        $got[$offset] = $len;
    } elseif ($got[$offset] !== $len) {
        $finish(400, ['ok' => false, 'restart' => true, 'message' => 'A part of the file did not fit. Please choose the file again.']);
    }
    $have = array_sum($got);
    $done = $have >= $total;
    if ($done) {
        clearstatcache();
        if ((int) filesize($part) !== $total || !@rename($part, "$dir/$upload.done")) {
            $finish(500, ['ok' => false, 'message' => 'The file could not be saved on the server.']);
        }
        @unlink("$dir/$upload.got");
    }
    $finish(200, ['ok' => true, 'upload' => $upload, 'have' => $have, 'done' => $done]);
}

/*
 * "Which parts are in?" – asked by the page before it carries on with an upload that broke off (the connection
 * was lost, the laptop slept, the page was reloaded). Answers {ok, upload, have, parts: [[offset, length]…], done},
 * or {ok: false, gone: true} when the upload is no longer on the server (then the page starts again).
 */
function admin_shop_chunk_status($dir, $upload, $total) {
    $gone = ['ok' => false, 'gone' => true, 'message' => 'The earlier upload is no longer on the server.'];
    if (!preg_match('/^[a-f0-9]{20}$/', $upload)) {
        admin_json(200, $gone);
    }
    clearstatcache();
    if (is_file("$dir/$upload.done")) {
        admin_json(200, (int) filesize("$dir/$upload.done") === $total ? ['ok' => true, 'upload' => $upload, 'have' => $total, 'parts' => [[0, $total]], 'done' => true] : $gone);
    }
    if (!is_file("$dir/$upload.part")) {
        admin_json(200, $gone);
    }
    $parts = [];
    $lock = @fopen("$dir/$upload.got", 'c+');
    if ($lock && flock($lock, LOCK_SH)) {
        foreach (preg_split('/\n/', (string) stream_get_contents($lock), -1, PREG_SPLIT_NO_EMPTY) as $line) {
            list($o, $l) = array_map('intval', explode(' ', $line . ' 0'));
            if ($o >= 0 && $l > 0 && $o + $l <= $total) {
                $parts[] = [$o, $l];
            }
        }
        flock($lock, LOCK_UN);
    }
    $lock && fclose($lock);
    @touch("$dir/$upload.part");                             // still in use: not cleared away as an old upload
    admin_json(200, ['ok' => true, 'upload' => $upload, 'have' => array_sum(array_column($parts, 1)), 'parts' => $parts, 'done' => false]);
}

/* Moves a finished upload into files/. Returns [stored name, size, problem]. */
function admin_shop_take_upload($upload, $originalName) {
    $parts = admin_shop_parts_dir();
    $files = shop_dir('files');
    if (!preg_match('/^[a-f0-9]{20}$/', $upload) || !$parts || !is_file("$parts/$upload.done")) {
        return ['', 0, 'The uploaded file was not found (an upload is kept for one day). Please upload it again.'];
    }
    if (!$files) {
        return ['', 0, 'The private folder for the shop could not be made on the server.'];
    }
    $ext = strtolower(pathinfo((string) $originalName, PATHINFO_EXTENSION));
    $name = store_id(12) . (preg_match('/^[a-z0-9]{1,8}$/', $ext) ? ".$ext" : '');
    if (!@rename("$parts/$upload.done", "$files/$name")) {
        return ['', 0, 'The file could not be moved into the shop folder.'];
    }
    @chmod("$files/$name", 0600);
    return [$name, (int) filesize("$files/$name"), ''];
}

/* ------------------------------------------------------------------ actions ---- */

function admin_shop_post($action, $settings) {
    switch ($action) {
        case 'shop_chunk':
            admin_shop_chunk();
            return;

        case 'shop_product_save':
            $id = (string) ($_POST['id'] ?? '');
            $old = $id !== '' ? shop_product($id) : null;
            $back = ($_POST['back'] ?? '') === 'courses' ? 'courses' : 'shop';
            $anchor = $back === 'courses' ? 'course' : 'item';
            $p = [
                'id' => $old ? $old['id'] : '', 'kind' => $_POST['kind'] ?? '', 'title' => $_POST['title'] ?? '',
                'description' => $_POST['description'] ?? '', 'class_level' => shop_classes_text($_POST['item_classes'] ?? ''), 'subject' => $_POST['subject'] ?? '',
                'price_paise' => shop_paise_from($_POST['price'] ?? ''), 'pages' => $_POST['pages'] ?? '',
                'published' => !empty($_POST['published']), 'sort_order' => (int) ($_POST['sort_order'] ?? 0),
                'file_path' => $old ? $old['file_path'] : '', 'duration_minutes' => (int) ($_POST['duration_minutes'] ?? 0),
                'cover' => $old && empty($_POST['cover_remove']) ? $old['cover'] : '',
            ];
            list($newCover, $problem) = shop_keep_image($_FILES['cover'] ?? null, 'covers', SHOP_COVER_MAX);
            if ($problem !== '') {
                admin_flash('The cover photo was not saved: ' . $problem . ' Nothing was saved.');
                $_SESSION['shop_form'] = $_POST;
                unset($_SESSION['shop_form']['upload']);
                admin_redirect(['view' => $back, 'edit' => $id, '#' => $anchor]);
            }
            if ($newCover !== '') {
                $p['cover'] = $newCover;
            }
            $upload = (string) ($_POST['upload'] ?? '');
            $newFile = '';
            if ($upload !== '') {
                list($newFile, $size, $problem) = admin_shop_take_upload($upload, $_POST['upload_name'] ?? '');
                if ($problem !== '') {
                    admin_flash($problem);
                    $_SESSION['shop_form'] = $_POST;
                    admin_redirect(['view' => $back, 'edit' => $id, '#' => $anchor]);
                }
                $p['file_name'] = shop_clean_file_name($_POST['upload_name'] ?? 'download');
                $p['file_path'] = $newFile;
                $p['file_size'] = $size;
            }
            list($savedId, $problem) = shop_product_save($p);
            if ($problem !== '') {
                foreach ([$newFile !== '' ? shop_path('files', $newFile) : null, $newCover !== '' ? shop_path('covers', $newCover) : null] as $path) {
                    if ($path) {
                        @unlink($path);                  // not kept: the admin uploads it again with the fixed form
                    }
                }
                admin_flash($problem);
                $_SESSION['shop_form'] = $_POST;
                unset($_SESSION['shop_form']['upload']);
                admin_redirect(['view' => $back, 'edit' => $id, '#' => $anchor]);
            }
            if ($newFile !== '' && $old && $old['file_path'] !== '' && ($path = shop_path('files', $old['file_path']))) {
                @unlink($path);                          // the file it replaced (buyers now get the new one)
            }
            if ($old && $old['cover'] !== '' && $old['cover'] !== $p['cover'] && ($path = shop_path('covers', $old['cover']))) {
                @unlink($path);                          // the cover photo it replaced
            }
            $what = $p['kind'] === 'video' ? 'video course' : 'item';
            admin_flash(($old ? 'Saved.' : 'The ' . $what . ' was added.') . (!empty($_POST['published']) ? ' It is on sale in the shop.' : ' It is not on sale yet (tick “On sale” to show it in the shop).'));
            admin_redirect(['view' => $back, '#' => $back === 'courses' ? 'courses' : 'items']);
            return;

        case 'shop_product_remove':
            admin_flash(shop_product_remove((string) ($_POST['id'] ?? '')));
            admin_redirect(($_POST['back'] ?? '') === 'courses' ? ['view' => 'courses', '#' => 'courses'] : ['view' => 'shop', '#' => 'items']);
            return;

        case 'shop_product_sale':
            $p = shop_product((string) ($_POST['id'] ?? ''));
            if ($p) {
                $on = !empty($_POST['on']);
                if ($on && !shop_path('files', $p['file_path'])) {
                    admin_flash('Upload the file of “' . $p['title'] . '” first (Edit).');
                } else {
                    db_update('site_products', ['published' => $on ? 1 : 0, 'updated_at' => db_now()], ['id' => $p['id']]);
                    admin_flash('“' . $p['title'] . '” is ' . ($on ? 'on sale.' : 'no longer on sale.'));
                }
            }
            admin_redirect(($_POST['back'] ?? '') === 'courses' ? ['view' => 'courses', '#' => 'courses'] : ['view' => 'shop', '#' => 'items']);
            return;

        case 'shop_test_mail':
            $to = shop_admin_emails($settings);
            $sent = $to !== '' && form_mail($settings, $to, '[Student Cart Online] Test: payment check emails',
                "This is a test from Admin → Shop.\n\nWhen a buyer sends a UTR, an email like this asks you to check it in your UPI app,\n" .
                "with what the AI saw on the payment screenshot. Nothing is unlocked until you approve the order.\n");
            admin_flash($to === '' ? 'Type the admin email address first (Payment → “Email these admins”).'
                : ($sent ? "A test email was sent to $to. It should arrive within a few minutes (look in the spam folder too)."
                         : 'The server refused to send the email. Ask your hosting company to enable PHP mail; payments still appear here.'));
            admin_redirect(['view' => 'shop', '#' => 'payment']);
            return;

        case 'shop_resend':
            $o = shop_order((string) ($_POST['id'] ?? ''));
            if ($o && $o['status'] === 'submitted') {
                admin_flash(shop_mail_admin($settings, $o) ? 'The email asking to check UTR ' . $o['utr'] . ' was sent to ' . shop_admin_emails($settings) . '.'
                                                           : 'The email could not be sent (check Settings → form emails, or ask your hosting company to enable PHP mail).');
            }
            admin_redirect(['view' => 'shop', 'order' => (string) ($_POST['id'] ?? ''), '#' => 'check']);
            return;

        case 'shop_approve':
        case 'shop_reject':
            $note = (string) ($_POST['note'] ?? '');
            if ($action === 'shop_reject' && trim($note) === '') {
                $note = 'We could not find this payment in our UPI account.';
            }
            admin_flash(shop_decide($settings, (string) ($_POST['id'] ?? ''), $action === 'shop_approve', $note));
            admin_redirect(['view' => 'shop', 'show' => (string) ($_POST['show'] ?? '')]);
            return;

        case 'shop_refund':
            $to = ($_POST['to'] ?? '') === 'bank' ? 'bank' : 'wallet';
            list(, $message) = pay_refund($settings, shop_order((string) ($_POST['id'] ?? '')), $to, (string) ($_POST['note'] ?? ''), admin_sender_name($settings));
            admin_flash($message);
            admin_redirect(['view' => 'shop', 'show' => (string) ($_POST['show'] ?? ''), 'q' => form_one_line($_POST['q'] ?? '', 200), '#' => 'orders']);
            return;

        case 'shop_payment':
            $new = $settings;
            $upiId = form_one_line($_POST['upi_id'] ?? '', 100);
            if ($upiId !== '' && !shop_valid_upi_id($upiId)) {
                admin_flash('The UPI ID does not look right: it is written like yourname@okaxis or 9876543210@ybl.');
                admin_redirect(['view' => 'shop', '#' => 'payment']);
            }
            $notify = tools_valid_emails((string) ($_POST['shop_notify'] ?? ''));
            if ($notify === null) {
                admin_flash('Please check the admin email addresses (several: separate them with commas). Nothing was saved.');
                admin_redirect(['view' => 'shop', '#' => 'payment']);
            }
            list($qr, $problem) = shop_keep_image($_FILES['qr'] ?? null, 'qr', SHOP_QR_MAX);
            if ($problem !== '') {
                admin_flash($problem);
                admin_redirect(['view' => 'shop', '#' => 'payment']);
            }
            if ($qr !== '' || !empty($_POST['qr_remove'])) {
                if (($oldQr = shop_path('qr', $settings['upi_qr'] ?? ''))) {
                    @unlink($oldQr);
                }
                $new['upi_qr'] = $qr;
            }
            $new['upi_id'] = $upiId;
            $examFee = (string) ($_POST['exam_fee'] ?? '');
            if (is_numeric($examFee)) {
                $new['exam_fee'] = fmt_num(max(0, min(100000, round((float) $examFee, 2))));
            }
            $new['upi_name'] = form_one_line($_POST['upi_name'] ?? '', 100);
            $new['shop_note'] = text_cut(str_replace("\r", '', (string) ($_POST['shop_note'] ?? '')), 500);
            $new['shop_need_shot'] = empty($_POST['shop_need_shot']) ? '0' : '1';
            $new['shop_notify'] = $notify;
            $new['shop_notify_new'] = empty($_POST['shop_notify_new']) ? '0' : '1';
            $new['shop_auto'] = empty($_POST['shop_auto']) ? '0' : '1';
            $new['shop_auto_max'] = (string) min(100000, max(1, (int) ($_POST['shop_auto_max'] ?? SHOP_AUTO_MAX_RUPEES)));
            $new['shop_auto_day'] = (string) min(500, max(1, (int) ($_POST['shop_auto_day'] ?? SHOP_AUTO_PER_DAY)));
            $new['shop_auto_utrdate'] = empty($_POST['shop_auto_utrdate']) ? '0' : '1';
            if (!tools_save_settings($new)) {
                admin_flash('contact-settings.php could not be saved: check its permissions in cPanel → File Manager.');
            } else {
                list($ready, $why) = shop_auto_ready($new);
                admin_flash('Saved.' . (shop_can_pay($new) ? ' Buyers now see this on the payment page.' : ' Add the QR code or the UPI ID so buyers can pay.') .
                            ($new['shop_auto'] === '1' ? ($ready ? ' The AI now approves payments by itself when every check passes.'
                                                                 : ' Approval by the AI cannot work yet: ' . $why) : ''));
            }
            admin_redirect(['view' => 'shop', '#' => 'payment']);
            return;
    }
}

/* Pictures and files the admin opens: ?view=shop&shot=<order>, &qr=1, &file=<item>. */
function admin_shop_get($settings) {
    if (isset($_GET['shot'])) {
        $o = shop_order((string) $_GET['shot']);
        shop_send_image($o ? shop_path('shots', $o['screenshot']) : null);
    }
    if (isset($_GET['qr'])) {
        shop_send_image(shop_path('qr', $settings['upi_qr'] ?? ''));
    }
    if (isset($_GET['cover'])) {
        $p = shop_product((string) $_GET['cover']);
        shop_send_image($p ? shop_path('covers', $p['cover']) : null, 1600);
    }
    if (isset($_GET['file'])) {
        $p = shop_product((string) $_GET['file']);
        $path = $p ? shop_path('files', $p['file_path']) : null;
        if (!$path) {
            http_response_code(404);
            exit;
        }
        session_write_close();
        shop_stream_file($path, shop_clean_file_name($p['file_name']));
    }
}

/* ------------------------------------------------------------------ page ---- */

function admin_shop_verdict_tag($v) {
    $class = ['ok' => 'tag-green', 'suspicious' => 'tag-orange', 'fake' => 'tag-red', 'unchecked' => ''][$v] ?? '';
    return '<span class="tag ' . $class . '">' . ($v === 'ok' ? '✓ ' : ($v === 'fake' || $v === 'suspicious' ? '⚠ ' : '')) .
           'AI: ' . h(SHOP_VERDICTS[$v] ?? 'not checked') . '</span>';
}

/* The checks for approval by the AI, as a list (✓ passed, ✗ failed). */
function admin_shop_checks($o, $open = false) {
    $lines = array_values(array_filter(explode("\n", $o['ai_checks']), 'strlen'));
    if (!$lines) {
        return '';
    }
    $failed = count(array_filter($lines, function ($l) { return strpos($l, '✗') === 0; }));
    $out = '<details class="shop-checks"' . ($open ? ' open' : '') . '><summary>' .
           ($o['decided_by'] === 'ai' ? '✓ All checks passed (approved by the AI)' : ($failed ? "$failed check(s) failed: not approved by the AI" : 'Approval by the AI')) .
           '</summary><ul class="small">';
    foreach ($lines as $l) {
        $class = strpos($l, '✓') === 0 ? 'ok' : (strpos($l, '✗') === 0 ? 'bad' : 'info');
        $out .= '<li class="shop-check-' . $class . '">' . h($l) . '</li>';
    }
    return $out . '</ul></details>';
}

function admin_shop_status_tag($s, $by = '', $method = '') {
    $how = $s === 'approved' ? ($method === 'wallet' ? ' · wallet' : ($method === 'online' ? ' · paid online' : ($by === 'ai' ? ' · by the AI' : ''))) : '';
    return '<span class="tag ' . shop_status_class($s) . '">' . h(SHOP_STATUSES[$s] ?? $s) . $how . '</span>';
}

/* How an order was paid, for the orders table. */
function admin_shop_paid_by($o) {
    if ($o['pay_method'] === 'wallet') {
        return '👛 Wallet';
    }
    if ($o['pay_method'] === 'online' || $o['gw_link'] !== '') {
        return '💳 Online' . ($o['gw_payment'] !== '' ? '<br><span class="small muted">' . h($o['gw_payment']) . '</span>'
                                                      : ($o['pay_method'] === '' ? '<br><span class="small muted">started, not paid</span>' : ''));
    }
    return '';
}

/* The Refund buttons of an approved order: to the wallet (store credit), and to the bank (paid online). */
function admin_shop_refund_forms($o, $csrf, $show, $q, $settings) {
    if ($o['status'] !== 'approved') {
        return;
    }
    $code = h(shop_order_code($o['id']));
    $amount = h(shop_rupees($o['amount_paise']));
    $hidden = '<input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="id" value="' . h($o['id']) . '">' .
              '<input type="hidden" name="show" value="' . h($show) . '"><input type="hidden" name="q" value="' . h($q) . '">';
    if (wallet_on($settings) && !shop_is_topup_order($o) && admin_can('shop')) { ?>
                  <form method="post" action="admin.php" data-confirm="Put <?= $amount ?> back into <?= h($o['email']) ?>’s wallet and lock <?= h(shop_unlocks($o)) ?> of order <?= $code ?>?"><?= $hidden ?><input type="hidden" name="to" value="wallet"><button class="btn btn-ghost btn-sm" name="action" value="shop_refund">↩ Refund to wallet</button></form>
<?php }
    if ($o['pay_method'] === 'online' && $o['gw_payment'] !== '' && admin_can('owner')) { ?>
                  <form method="post" action="admin.php" data-confirm="Refund <?= $amount ?> to <?= h($o['email']) ?>’s bank through <?= h(pay_via_name($o)) ?> and lock order <?= $code ?>? This cannot be undone."><?= $hidden ?><input type="hidden" name="to" value="bank"><button class="btn btn-ghost btn-sm" name="action" value="shop_refund">↩ Refund to bank</button></form>
<?php }
}

function admin_shop_decide_forms($o, $csrf, $show) {
    $id = h($o['id']); ?>
              <div class="shop-decide">
                <form method="post" action="admin.php" data-confirm="Approve this order? Only approve when you have seen <?= h(shop_rupees($o['amount_paise'])) ?> with UTR <?= h($o['utr'] !== '' ? $o['utr'] : '(none)') ?> arrive in your UPI app.">
                  <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="show" value="<?= h($show) ?>">
                  <input type="text" name="note" maxlength="300" placeholder="Note for the buyer (optional)" aria-label="Note for the buyer">
                  <button class="btn btn-primary btn-sm" name="action" value="shop_approve">✓ Approve – <?= shop_is_topup_order($o) ? 'add it to the wallet' : 'unlock ' . h(shop_unlocks($o)) ?></button>
                </form>
                <form method="post" action="admin.php">
                  <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="show" value="<?= h($show) ?>">
                  <input type="text" name="note" maxlength="300" placeholder="Reason (sent to the buyer)" aria-label="Reason for rejecting">
                  <button class="btn btn-ghost btn-sm" name="action" value="shop_reject">✗ Reject</button>
                </form>
              </div>
<?php }

/* The cover photo field of an item's form (with the photo it has now). */
function admin_shop_cover_field($edit, $prefix) {
    ob_start(); ?>
              <div class="field"><label for="<?= $prefix ?>-cover">Cover photo (optional)</label>
                <?php if ($edit && $edit['cover'] !== '' && shop_path('covers', $edit['cover'])): ?>
                <p><img class="admin-thumb" src="admin.php?view=shop&amp;cover=<?= h($edit['id']) ?>" alt="The cover photo now"> <label class="field-check small"><input type="checkbox" name="cover_remove" value="1"> Remove it</label></p>
                <?php endif; ?>
                <input id="<?= $prefix ?>-cover" name="cover" type="file" accept="image/jpeg,image/png,image/webp" data-shrink="1600">
                <span class="small muted">JPG, PNG or WebP up to 5 MB, best 1280 × 720 (16:9). Shown in the shop<?= $prefix === 'c' ? ' and before the video plays' : '' ?>.</span></div>
<?php
    return ob_get_clean();
}

/* Admin → Shop → Video courses: the courses, and the form to add one (video, cover photo, price, running time). */
function admin_courses_render($csrf, $settings) {
    $courses = array_values(array_filter(shop_products(), 'shop_is_video'));
    $orders = shop_orders_all();
    $edit = isset($_GET['edit']) ? shop_product((string) $_GET['edit']) : null;
    $edit = $edit && shop_is_video($edit) ? $edit : null;
    $form = $_SESSION['shop_form'] ?? [];
    unset($_SESSION['shop_form']);
    $f = function ($k, $default = '') use ($form, $edit) {
        if (array_key_exists($k, $form)) {
            return is_array($form[$k]) ? '' : (string) $form[$k];
        }
        if ($edit) {
            return $k === 'price' ? number_format($edit['price_paise'] / 100, $edit['price_paise'] % 100 ? 2 : 0, '.', '') : (string) ($edit[$k] ?? $default);
        }
        return $default;
    };
    $ids = array_column($courses, 'id');
    $sold = 0;
    $earned = 0;
    foreach ($orders as $o) {
        if (in_array($o['product_id'], $ids, true) && $o['status'] === 'approved') {
            $sold++;
            $earned += $o['amount_paise'];
        }
    }
    $hidden = '<input type="hidden" name="csrf" value="' . h($csrf) . '"><input type="hidden" name="back" value="courses">';
    $ways = array_keys(array_filter(['Wallet' => wallet_on($settings), 'UPI QR code' => shop_can_pay($settings), 'Razorpay' => gw_on($settings), 'PhonePe' => pp_on($settings)])); ?>
        <?php if (!site_addon('shop', $settings)): ?>
        <p class="notice admin-error admin-alert"><strong>The shop is turned off</strong> (Administrator → Addons), so students cannot see or buy the courses.</p>
        <?php endif; ?>
        <?php if (!shop_pay_open($settings)): ?>
        <p class="notice admin-error admin-alert"><strong>Students cannot pay yet.</strong> Set up a way to pay: <a href="admin.php?view=shop#payment">UPI QR code</a>, <a href="admin.php?view=wallet">wallet</a>, <a href="admin.php?view=gateway">Razorpay</a> or <a href="admin.php?view=phonepe">PhonePe</a>.</p>
        <?php endif; ?>
        <div class="grid grid-4 admin-stats">
          <div class="card stat"><span class="admin-num"><?= count($courses) ?></span>Video courses</div>
          <div class="card stat"><span class="admin-num"><?= count(array_filter($courses, function ($c) { return $c['published']; })) ?></span>On sale</div>
          <a class="card stat" href="admin.php?view=shop&amp;show=approved#orders"><span class="admin-num"><?= $sold ?></span>Sold</a>
          <div class="card stat"><span class="admin-num"><?= h(shop_rupees($earned)) ?></span>Earned</div>
        </div>
        <p class="small muted">Students pay with: <?= $ways ? h(implode(', ', $ways)) : '<strong>nothing is set up yet</strong>' ?>.
          <a href="admin.php?view=shop#payment">UPI QR code</a> · <a href="admin.php?view=wallet">Wallet</a> · <a href="admin.php?view=gateway">Razorpay</a> · <a href="admin.php?view=phonepe">PhonePe</a> · Orders and refunds: <a href="admin.php?view=shop#orders">Shop</a>.</p>

        <div class="admin-section" id="courses">
          <div class="admin-head"><h2>Video courses</h2><a class="btn btn-primary btn-sm" href="admin.php?view=courses#course">+ Add a video course</a></div>
          <?php if (!$courses): ?><p class="muted">No video courses yet. Add the first one below: its video, a cover photo and the price.</p><?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>Cover</th><th>Course</th><th>Length</th><th>Price</th><th>Video</th><th>Sold</th><th>Shop</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody>
            <?php foreach ($courses as $c):
                $n = count(array_filter($orders, function ($o) use ($c) { return $o['product_id'] === $c['id'] && $o['status'] === 'approved'; }));
                $path = shop_path('files', $c['file_path']); ?>
              <tr><td><?= $c['cover'] !== '' && shop_path('covers', $c['cover']) ? '<img class="admin-thumb" src="admin.php?view=shop&amp;cover=' . h($c['id']) . '" alt="">' : '<span class="tag">No photo</span>' ?></td>
                <td><strong><?= h($c['title']) ?></strong><?= $c['subject'] !== '' || $c['class_level'] !== '' ? '<br><span class="small muted">' . h(trim($c['subject'] . ($c['class_level'] !== '' ? ' · ' . shop_classes_label($c['class_level']) : ''), ' ·')) . '</span>' : '' ?></td>
                <td class="nowrap"><?= h(shop_duration_text($c['duration_minutes'])) ?></td>
                <td class="nowrap"><?= h(shop_rupees($c['price_paise'])) ?></td>
                <td><?= $path ? '<a href="admin.php?view=shop&amp;file=' . h($c['id']) . '">' . h($c['file_name']) . '</a><br><span class="small muted">' . h(shop_size_text($c['file_size'])) . (shop_video_type($path) ? '' : ' · ⚠ not MP4/WebM') . '</span>' : '<span class="tag tag-red">No video</span>' ?></td>
                <td><?= $n ?></td>
                <td><?= $c['published'] ? '<span class="tag tag-green">On sale</span>' : '<span class="tag">Hidden</span>' ?></td>
                <td class="admin-actions">
                  <a class="btn btn-ghost btn-sm" href="admin.php?view=courses&amp;edit=<?= h($c['id']) ?>#course">Edit</a>
                  <?php if ($c['published']): ?><a class="btn btn-ghost btn-sm" href="shop.php?id=<?= h($c['id']) ?>" target="_blank" rel="noopener">View</a><?php endif; ?>
                  <form method="post" action="admin.php"><?= $hidden ?><input type="hidden" name="id" value="<?= h($c['id']) ?>"><input type="hidden" name="on" value="<?= $c['published'] ? '' : '1' ?>"><button class="btn btn-ghost btn-sm" name="action" value="shop_product_sale"><?= $c['published'] ? 'Hide' : 'Put on sale' ?></button></form>
                  <form method="post" action="admin.php" data-confirm="Remove “<?= h($c['title']) ?>”? (A course someone paid for is only hidden; its buyers can still watch it.)"><?= $hidden ?><input type="hidden" name="id" value="<?= h($c['id']) ?>"><button class="btn btn-ghost btn-sm" name="action" value="shop_product_remove">Remove</button></form>
                </td></tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
          <?php endif; ?>
        </div>

        <div class="grid grid-2 admin-section">
          <div class="card" id="course" data-shop-upload data-max-bytes="<?= SHOP_VIDEO_MAX_BYTES ?>" data-chunk-bytes="<?= admin_chunk_bytes(ADMIN_BIG_CHUNK_MAX) ?>">
            <h2><?= $edit ? 'Edit “' . h($edit['title']) . '”' : 'Add a video course' ?></h2>
            <form method="post" action="admin.php" enctype="multipart/form-data">
              <?= $hidden ?><input type="hidden" name="action" value="shop_product_save"><input type="hidden" name="kind" value="video">
              <input type="hidden" name="id" value="<?= h($edit['id'] ?? '') ?>">
              <input type="hidden" name="upload" value="" data-upload-id><input type="hidden" name="upload_name" value="" data-upload-name>
              <div class="field"><label for="c-title">Course title</label>
                <input type="text" id="c-title" name="title" required maxlength="200" value="<?= h($f('title')) ?>" placeholder="Class 10 Maths – Real Numbers, full chapter"></div>
              <div class="grid grid-2">
                <div class="field"><label for="c-price">Price (₹)</label>
                  <input type="text" id="c-price" name="price" required inputmode="decimal" maxlength="10" value="<?= h($f('price')) ?>" placeholder="199"></div>
                <div class="field"><label for="c-minutes">Running time (minutes)</label>
                  <input type="number" id="c-minutes" name="duration_minutes" required min="<?= SHOP_VIDEO_MINUTES[0] ?>" max="<?= SHOP_VIDEO_MINUTES[1] ?>" value="<?= h($f('duration_minutes', '')) ?>" placeholder="90">
                  <span class="small muted">30 minutes to 3 hours (180).</span></div>
              </div>
              <div class="field"><label for="c-desc">What the course teaches (optional)</label>
                <textarea id="c-desc" name="description" rows="4" maxlength="3000" placeholder="Topics, who it is for, what to keep ready…"><?= h($f('description')) ?></textarea></div>
              <?= admin_shop_class_field($form ? ($form['item_classes'] ?? '') : $f('class_level'), 'c') ?>
              <div class="grid grid-2">
                <div class="field"><label for="c-subject">Subject (optional)</label><input type="text" id="c-subject" name="subject" maxlength="100" value="<?= h($f('subject')) ?>" placeholder="Mathematics"></div>
                <div class="field"><label for="c-order">Order in the shop</label><input id="c-order" name="sort_order" type="number" min="-999" max="999" value="<?= h($f('sort_order', '0')) ?>"><span class="small muted">Smaller numbers come first.</span></div>
              </div>
              <?= admin_shop_cover_field($edit, 'c') ?>
              <div class="field">
                <label for="c-file"><?= $edit && shop_path('files', $edit['file_path']) ? 'Replace the video (optional)' : 'The video' ?></label>
                <input id="c-file" type="file" accept="video/mp4,video/webm,.mp4,.m4v,.webm" data-upload-file>
                <span class="small muted">MP4 (H.264 and AAC, which every phone and browser plays) or WebM, up to 10 GB. It is sent in parts:
                  keep this page open until it says “Uploaded”. The video is kept outside the website and plays only for students who bought the course.
                  <?php if ($edit && shop_path('files', $edit['file_path'])): ?><br>Now: <?= h($edit['file_name']) ?> (<?= h(shop_size_text($edit['file_size'])) ?>)<?php endif; ?></span>
                <div class="shop-progress" hidden data-upload-bar><div></div></div>
                <p class="small" role="status" aria-live="polite" data-upload-status></p>
              </div>
              <div class="field field-check"><label><input type="checkbox" name="published" value="1"<?= ($form ? !empty($form['published']) : ($edit ? $edit['published'] : true)) ? ' checked' : '' ?>> On sale (shown in the shop)</label></div>
              <button class="btn btn-primary" type="submit" data-upload-submit><?= $edit ? 'Save' : 'Add the video course' ?></button>
              <?php if ($edit): ?><a class="btn btn-ghost" href="admin.php?view=courses#courses">Cancel</a><?php endif; ?>
            </form>
          </div>
          <div class="card">
            <h2>How selling a course works</h2>
            <ol class="small admin-steps">
              <li>Add the course: title, price, running time, a cover photo and the video. Big videos are sent in parts, so the hosting’s upload limit does not matter.</li>
              <li>Students see it in the <a href="shop.php?kind=video" target="_blank" rel="noopener">shop</a> with its photo, length and price. The video stays locked.</li>
              <li>They press <strong>Buy</strong> and pay from their wallet, by UPI QR code (with the UTR), or online with Razorpay or PhonePe – whichever you turned on.</li>
              <li>As soon as the payment is confirmed the course plays on their order page and in My account → My purchases, as often as they like.</li>
              <li>If a video does not play, they can ask for a refund (Shop → Refunds &amp; returns).</li>
            </ol>
            <p class="small muted">Tip: export the video as MP4 with “fast start” (web optimised), so it starts playing at once. A 3-hour lesson at 720p is about 1.5–3 GB.</p>
          </div>
        </div>
<?php
}

function admin_shop_render($csrf, $settings, $q, $page) {
    $upi = shop_upi($settings);
    $products = shop_products();
    $orders = shop_orders_all();
    $toCheck = array_values(array_filter($orders, function ($o) { return $o['status'] === 'submitted'; }));
    $show = isset(SHOP_STATUSES[$_GET['show'] ?? '']) ? $_GET['show'] : '';
    $focus = (string) ($_GET['order'] ?? '');
    $listed = array_values(array_filter($orders, function ($o) use ($show, $q) {
        return ($show === '' || $o['status'] === $show)
            && ($q === '' || stripos(implode(' ', [shop_order_code($o['id']), $o['name'], $o['email'], $o['utr'], $o['product_title']]), $q) !== false);
    }));
    $pages = max(1, (int) ceil(count($listed) / ADMIN_PER_PAGE));
    $shown = array_slice($listed, (min($page, $pages) - 1) * ADMIN_PER_PAGE, ADMIN_PER_PAGE);
    $edit = isset($_GET['edit']) ? shop_product((string) $_GET['edit']) : null;
    $form = $_SESSION['shop_form'] ?? [];
    unset($_SESSION['shop_form']);
    $f = function ($k, $default = '') use ($form, $edit) {
        if (array_key_exists($k, $form)) {
            return is_array($form[$k]) ? '' : (string) $form[$k];
        }
        if ($edit) {
            return $k === 'price' ? number_format($edit['price_paise'] / 100, $edit['price_paise'] % 100 ? 2 : 0, '.', '') : (string) ($edit[$k] ?? $default);
        }
        return $default;
    };
    $earned = 0;                                          // money that came in: paying from the wallet is not new money (its top-up was)
    foreach ($orders as $o) {
        if ($o['status'] === 'approved' && $o['pay_method'] !== 'wallet') {
            $earned += $o['amount_paise'];
        }
    }
    $mailTo = shop_admin_emails($settings);
    $aiReady = (bool) ai_keys($settings); ?>
        <?php if (!shop_pay_open($settings)): ?>
        <p class="notice admin-error admin-alert"><strong>Buyers cannot pay yet.</strong> Add your UPI QR code and UPI ID below (Payment), or set up online payment. <a class="btn btn-primary btn-sm" href="#payment">Set up payment</a></p>
        <?php endif; ?>
        <?php if ($mailTo === ''): ?>
        <p class="notice admin-error admin-alert"><strong>No admin email is set,</strong> so nobody is asked to check the UTRs by email. Add one under <a href="#payment">Payment → “Email these admins”</a>.</p>
        <?php endif; ?>
        <?php if (!$aiReady): ?>
        <p class="notice notice-info admin-alert">Add a free Google Gemini key in <a href="admin.php?view=settings">Settings</a> so the AI can read the payment screenshots. Until then only the UTR rules are checked.</p>
        <?php endif; ?>

        <div class="grid grid-4 admin-stats">
          <a class="card stat" href="#check"><span class="admin-num<?= $toCheck ? ' admin-warn' : '' ?>"><?= count($toCheck) ?></span>Payments to check</a>
          <a class="card stat" href="admin.php?view=shop&amp;show=approved#orders"><span class="admin-num"><?= count(array_filter($orders, function ($o) { return $o['status'] === 'approved' && !shop_is_topup_order($o); })) ?></span>Sold</a>
          <div class="card stat"><span class="admin-num"><?= h(shop_rupees($earned)) ?></span>Payments received</div>
          <a class="card stat" href="#items"><span class="admin-num"><?= count(array_filter($products, function ($p) { return $p['published']; })) ?></span>Items on sale (of <?= count($products) ?>)</a>
        </div>

        <div class="admin-section" id="check">
          <div class="admin-head"><h2>Payments to check</h2></div>
          <?php if (!$toCheck): ?><p class="muted">No payments are waiting. When a buyer sends a UTR, it appears here and you get an email.</p><?php endif; ?>
          <?php foreach ($toCheck as $o): $fake = in_array($o['ai_verdict'], ['fake', 'suspicious'], true); ?>
          <div class="card shop-order<?= $fake ? ' shop-order-warn' : '' ?><?= $focus === $o['id'] ? ' shop-order-focus' : '' ?>" id="o-<?= h($o['id']) ?>">
            <div class="shop-order-head">
              <strong><?= h(shop_rupees($o['amount_paise'])) ?> · <?= h($o['product_title']) ?></strong>
              <?= admin_shop_verdict_tag($o['ai_verdict']) ?>
            </div>
            <div class="shop-order-body">
              <dl class="shop-dl">
                <dt>Order</dt><dd><?= h(shop_order_code($o['id'])) ?></dd>
                <dt>Buyer</dt><dd><?= h($o['name']) ?> · <a href="mailto:<?= h($o['email']) ?>"><?= h($o['email']) ?></a></dd>
                <dt>UTR</dt><dd><strong class="shop-utr-no"><?= h($o['utr']) ?></strong></dd>
                <?php if ($o['paid_from'] !== ''): ?><dt>Paid from</dt><dd><?= h($o['paid_from']) ?></dd><?php endif; ?>
                <dt>Sent</dt><dd><?= h($o['submitted_at']) ?> (order made <?= h($o['created_at']) ?>)</dd>
              </dl>
              <?php if ($o['screenshot'] !== ''): ?>
              <a class="shop-shot" href="admin.php?view=shop&amp;shot=<?= h($o['id']) ?>" target="_blank" rel="noopener"><img src="admin.php?view=shop&amp;shot=<?= h($o['id']) ?>" alt="Payment screenshot sent by <?= h($o['name']) ?>" loading="lazy"></a>
              <?php else: ?><p class="muted small">No screenshot.</p><?php endif; ?>
            </div>
            <?php if ($o['ai_notes'] !== ''): ?>
            <ul class="shop-ai-notes small"><?php foreach (explode("\n", $o['ai_notes']) as $line): ?><li><?= h($line) ?></li><?php endforeach; ?></ul>
            <?php endif; ?>
            <?= admin_shop_checks($o) ?>
            <div class="small shop-mailed">
              <?php if ($o['admin_mail'] === 'sent'): ?>📧 The admins were emailed to check this UTR (<?= h($mailTo) ?>).
              <?php elseif ($o['admin_mail'] === 'failed'): ?><span class="shop-bad">⚠ The email to the admins could not be sent.</span>
              <?php elseif ($o['admin_mail'] === 'none'): ?><span class="shop-bad">⚠ No admin email was set when it arrived.</span><?php endif; ?>
              <form method="post" action="admin.php" class="inline-form"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="id" value="<?= h($o['id']) ?>"><button class="btn btn-ghost btn-sm" name="action" value="shop_resend">Email the admins again</button></form>
            </div>
            <p class="small muted">The AI<?= $o['ai_name'] !== '' ? ' (' . h($o['ai_name']) . ')' : '' ?> cannot see your bank account: open your UPI app and check that <?= h(shop_rupees($o['amount_paise'])) ?> with UTR <?= h($o['utr']) ?> arrived before you approve.</p>
            <?php admin_shop_decide_forms($o, $csrf, $show); ?>
          </div>
          <?php endforeach; ?>
        </div>

        <?php $byAi = array_slice(array_values(array_filter($orders, function ($o) { return $o['decided_by'] === 'ai'; })), 0, 10); ?>
        <div class="admin-section" id="ai-approved">
          <div class="admin-head"><h2>Approved by the AI</h2></div>
          <?php if (!$upi['auto']): ?><p class="muted">Off. Turn it on under <a href="#payment">Payment → Approval by the AI</a>: then a payment whose every check passes unlocks the download by itself.</p><?php endif; ?>
          <?php if ($upi['auto'] && !$byAi): ?><p class="muted">None yet. Payments the AI approves by itself appear here (the last 10), and you get an email for each.</p><?php endif; ?>
          <?php foreach ($byAi as $o): ?>
          <div class="card shop-order<?= $focus === $o['id'] ? ' shop-order-focus' : '' ?>" id="a-<?= h($o['id']) ?>">
            <div class="shop-order-head">
              <strong><?= h(shop_rupees($o['amount_paise'])) ?> · <?= h($o['product_title']) ?></strong>
              <?= admin_shop_status_tag($o['status'], $o['decided_by'], $o['pay_method']) ?>
            </div>
            <dl class="shop-dl">
              <dt>Order</dt><dd><?= h(shop_order_code($o['id'])) ?> · approved <?= h($o['decided_at']) ?></dd>
              <dt>Buyer</dt><dd><?= h($o['name']) ?> · <a href="mailto:<?= h($o['email']) ?>"><?= h($o['email']) ?></a></dd>
              <dt>UTR</dt><dd><strong class="shop-utr-no"><?= h($o['utr']) ?></strong></dd>
            </dl>
            <?= admin_shop_checks($o) ?>
            <p class="small muted">Look for UTR <?= h($o['utr']) ?> (<?= h(shop_rupees($o['amount_paise'])) ?>) in your UPI app. If it is not there, lock the download again.</p>
            <div class="admin-actions">
              <?php if ($o['screenshot'] !== ''): ?><a class="btn btn-ghost btn-sm" href="admin.php?view=shop&amp;shot=<?= h($o['id']) ?>" target="_blank" rel="noopener">Screenshot</a><?php endif; ?>
              <?php if ($o['status'] === 'approved'): ?>
              <form method="post" action="admin.php" class="inline-form" data-confirm="Lock the download again for <?= h($o['email']) ?>? They get an email saying the payment was not found.">
                <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="id" value="<?= h($o['id']) ?>">
                <input type="hidden" name="note" value="We could not find this payment in our UPI account.">
                <button class="btn btn-ghost btn-sm" name="action" value="shop_reject">Lock again – payment not found</button></form>
              <?php endif; ?>
            </div>
          </div>
          <?php endforeach; ?>
        </div>

        <div class="admin-section" id="orders">
          <div class="admin-head"><h2>All orders</h2>
            <form class="admin-search" method="get" action="admin.php"><input type="hidden" name="view" value="shop"><?php if ($show !== ''): ?><input type="hidden" name="show" value="<?= h($show) ?>"><?php endif; ?>
              <input type="search" name="q" value="<?= h($q) ?>" placeholder="Order, name, email, UTR" aria-label="Search orders"><button class="btn btn-ghost btn-sm">Search</button></form></div>
          <p class="small"><a href="admin.php?view=shop#orders"<?= $show === '' ? ' aria-current="page"' : '' ?>>All</a>
            <?php foreach (SHOP_STATUSES as $s => $label): ?> · <a href="admin.php?view=shop&amp;show=<?= $s ?>#orders"<?= $show === $s ? ' aria-current="page"' : '' ?>><?= h($label) ?></a><?php endforeach; ?></p>
          <?php if (!$shown): ?><p class="muted"><?= $orders ? 'No orders match.' : 'No orders yet.' ?></p><?php else: ?>
          <div class="admin-table shop-orders"><table>
            <thead><tr><th>Date</th><th>Order</th><th>Buyer</th><th>Item</th><th>Amount</th><th>Paid by / UTR</th><th>Status</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody>
            <?php foreach ($shown as $o): ?>
              <tr><td class="nowrap"><?= h(substr($o['created_at'], 0, 16)) ?></td><td class="nowrap"><?= h(shop_order_code($o['id'])) ?></td>
                <td><?= h($o['name']) ?><br><span class="small muted"><?= h($o['email']) ?></span></td><td><?= h($o['product_title']) ?></td>
                <td class="nowrap"><?= h(shop_rupees($o['amount_paise'])) ?></td>
                <td class="nowrap"><?= ($paidBy = admin_shop_paid_by($o)) !== '' ? $paidBy . ($o['utr'] !== '' ? '<br>' : '') : '' ?><?= $o['utr'] !== '' ? h($o['utr']) : ($paidBy === '' ? '–' : '') ?><?= $o['ai_verdict'] !== '' ? '<br>' . admin_shop_verdict_tag($o['ai_verdict']) : '' ?></td>
                <td><?= admin_shop_status_tag($o['status'], $o['decided_by'], $o['pay_method']) ?><?= $o['status'] === 'approved' && !shop_is_exam_order($o) && !shop_is_topup_order($o) ? '<br><span class="small muted">' . (int) $o['downloads'] . ' download(s)</span>' : '' ?>
                  <?= $o['status'] === 'refunded' ? '<br><span class="small muted">' . h(shop_rupees($o['refunded_paise'] ?: $o['amount_paise'])) . ' to the ' . (pay_refunded_to($o) === 'wallet' ? 'wallet' : 'bank') . '</span>' : '' ?>
                  <?= $o['admin_note'] !== '' ? '<br><span class="small muted">' . h($o['admin_note']) . '</span>' : '' ?></td>
                <td class="admin-actions">
                  <?php if ($o['screenshot'] !== ''): ?><a class="btn btn-ghost btn-sm" href="admin.php?view=shop&amp;shot=<?= h($o['id']) ?>" target="_blank" rel="noopener">Screenshot</a><?php endif; ?>
                  <?php if (!in_array($o['status'], ['approved', 'refunded'], true)): ?>
                  <form method="post" action="admin.php" data-confirm="Approve order <?= h(shop_order_code($o['id'])) ?> and <?= shop_is_topup_order($o) ? 'add ' . h(shop_rupees($o['amount_paise'])) . ' to the wallet of' : 'unlock ' . h(shop_unlocks($o)) . ' for' ?> <?= h($o['email']) ?>?"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="id" value="<?= h($o['id']) ?>"><input type="hidden" name="show" value="<?= h($show) ?>"><button class="btn btn-ghost btn-sm" name="action" value="shop_approve">Approve</button></form>
                  <?php endif; ?>
                  <?php if (in_array($o['status'], ['awaiting_payment', 'submitted'], true) || ($o['status'] === 'approved' && !in_array($o['pay_method'], ['wallet', 'online'], true))): ?>
                  <form method="post" action="admin.php" data-confirm="<?= $o['status'] === 'approved' ? 'Lock ' . h(shop_unlocks($o)) . ' again for ' . h($o['email']) . '?' . (shop_is_topup_order($o) ? ' The money is taken out of their wallet again.' : '') : 'Reject order ' . h(shop_order_code($o['id'])) . '?' ?>"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="id" value="<?= h($o['id']) ?>"><input type="hidden" name="show" value="<?= h($show) ?>"><button class="btn btn-ghost btn-sm" name="action" value="shop_reject"><?= $o['status'] === 'approved' ? 'Lock again' : 'Reject' ?></button></form>
                  <?php endif; ?>
                  <?php admin_shop_refund_forms($o, $csrf, $show, $q, $settings); ?>
                </td></tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
          <?= admin_pages(count($listed), $page, ['view' => 'shop', 'show' => $show, 'q' => $q, '#' => 'orders']) ?>
          <?php endif; ?>
        </div>

        <div class="admin-section" id="items">
          <div class="admin-head"><h2>Items</h2><a class="btn btn-primary btn-sm" href="admin.php?view=shop#item">+ Add an item</a></div>
          <?php if (!$products): ?><p class="muted">No items yet. Add your first e-book, notes or question bank below.</p><?php else: ?>
          <div class="admin-table" tabindex="0"><table>
            <thead><tr><th>Item</th><th>Type</th><th>Price</th><th>File</th><th>Sold</th><th>Shop</th><th><span class="visually-hidden">Actions</span></th></tr></thead>
            <tbody>
            <?php foreach ($products as $p):
                $sold = count(array_filter($orders, function ($o) use ($p) { return $o['product_id'] === $p['id'] && $o['status'] === 'approved'; }));
                $hasFile = (bool) shop_path('files', $p['file_path']); ?>
              <tr><td><strong><?= h($p['title']) ?></strong><?= $p['subject'] !== '' || $p['class_level'] !== '' ? '<br><span class="small muted">' . h(trim($p['subject'] . ($p['class_level'] !== '' ? ' · ' . shop_classes_label($p['class_level']) : ''), ' ·')) . '</span>' : '' ?></td>
                <td><?= h(SHOP_KINDS[$p['kind']]) ?></td><td class="nowrap"><?= h(shop_rupees($p['price_paise'])) ?></td>
                <td><?= $hasFile ? '<a href="admin.php?view=shop&amp;file=' . h($p['id']) . '">' . h($p['file_name']) . '</a><br><span class="small muted">' . h(shop_size_text($p['file_size'])) . '</span>' : '<span class="tag tag-red">No file</span>' ?></td>
                <td><?= $sold ?></td>
                <td><?= $p['published'] ? '<span class="tag tag-green">On sale</span>' : '<span class="tag">Hidden</span>' ?></td>
                <td class="admin-actions">
                  <a class="btn btn-ghost btn-sm" href="admin.php?view=shop&amp;edit=<?= h($p['id']) ?>#item">Edit</a>
                  <?php if ($p['published']): ?><a class="btn btn-ghost btn-sm" href="shop.php?id=<?= h($p['id']) ?>" target="_blank" rel="noopener">View</a><?php endif; ?>
                  <form method="post" action="admin.php"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="id" value="<?= h($p['id']) ?>"><input type="hidden" name="on" value="<?= $p['published'] ? '' : '1' ?>"><button class="btn btn-ghost btn-sm" name="action" value="shop_product_sale"><?= $p['published'] ? 'Hide' : 'Put on sale' ?></button></form>
                  <form method="post" action="admin.php" data-confirm="Remove “<?= h($p['title']) ?>”? (An item someone paid for is only hidden; its buyers keep their download.)"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="id" value="<?= h($p['id']) ?>"><button class="btn btn-ghost btn-sm" name="action" value="shop_product_remove">Remove</button></form>
                </td></tr>
            <?php endforeach; ?>
            </tbody>
          </table></div>
          <?php endif; ?>
        </div>

        <div class="grid grid-2 admin-section">
          <div class="card" id="item" data-shop-upload data-max-bytes="<?= SHOP_VIDEO_MAX_BYTES ?>" data-chunk-bytes="<?= admin_chunk_bytes(ADMIN_BIG_CHUNK_MAX) ?>">
            <h2><?= $edit ? 'Edit “' . h($edit['title']) . '”' : 'Add an item' ?></h2>
            <p class="small muted">A video course is easier to add in <a href="admin.php?view=courses">Shop → Video courses</a>.</p>
            <form method="post" action="admin.php" enctype="multipart/form-data">
              <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="shop_product_save">
              <input type="hidden" name="id" value="<?= h($edit['id'] ?? '') ?>">
              <input type="hidden" name="upload" value="" data-upload-id><input type="hidden" name="upload_name" value="" data-upload-name>
              <div class="grid grid-2">
                <div class="field"><label for="p-kind">Type</label>
                  <select id="p-kind" name="kind"><?php foreach (SHOP_KINDS as $k => $label): ?><option value="<?= $k ?>"<?= $f('kind', 'ebook') === $k ? ' selected' : '' ?>><?= h($label) ?></option><?php endforeach; ?></select></div>
                <div class="field"><label for="p-price">Price (₹)</label>
                  <input type="text" id="p-price" name="price" required inputmode="decimal" maxlength="10" value="<?= h($f('price')) ?>" placeholder="49"></div>
              </div>
              <div class="field"><label for="p-title">Title</label>
                <input type="text" id="p-title" name="title" required maxlength="200" value="<?= h($f('title')) ?>" placeholder="Class 10 Science – Complete Notes"></div>
              <div class="field"><label for="p-desc">Description (optional)</label>
                <textarea id="p-desc" name="description" rows="4" maxlength="3000" placeholder="What is inside: chapters, number of questions, solutions…"><?= h($f('description')) ?></textarea></div>
              <?= admin_shop_class_field($form ? ($form['item_classes'] ?? '') : $f('class_level'), 'p') ?>
              <div class="grid grid-2">
                <div class="field"><label for="p-subject">Subject (optional)</label><input type="text" id="p-subject" name="subject" maxlength="100" value="<?= h($f('subject')) ?>" placeholder="Science"></div>
                <div class="field"><label for="p-pages">Pages (optional)</label><input type="text" id="p-pages" name="pages" maxlength="20" value="<?= h($f('pages')) ?>" placeholder="120"></div>
                <div class="field"><label for="p-minutes">Running time, minutes (video course only)</label><input type="number" id="p-minutes" name="duration_minutes" min="0" max="<?= SHOP_VIDEO_MINUTES[1] ?>" value="<?= h($f('duration_minutes', '')) ?>" placeholder="90"></div>
                <div class="field"><label for="p-order">Order in the shop</label><input id="p-order" name="sort_order" type="number" min="-999" max="999" value="<?= h($f('sort_order', '0')) ?>"><span class="small muted">Smaller numbers come first.</span></div>
              </div>
              <div class="field">
                <label for="p-file"><?= $edit && shop_path('files', $edit['file_path']) ? 'Replace the file (optional)' : 'The file' ?></label>
                <input id="p-file" type="file" data-upload-file>
                <span class="small muted">Any file: PDF, ZIP, EPUB, DOCX… from 0 KB up to 3 GB (a video course: MP4 or WebM up to 10 GB). A big file is sent in parts; keep this page open until it says “Uploaded”.
                  <?php if ($edit && shop_path('files', $edit['file_path'])): ?><br>Now: <?= h($edit['file_name']) ?> (<?= h(shop_size_text($edit['file_size'])) ?>)<?php endif; ?></span>
                <div class="shop-progress" hidden data-upload-bar><div></div></div>
                <p class="small" role="status" aria-live="polite" data-upload-status></p>
              </div>
              <?= admin_shop_cover_field($edit, 'p') ?>
              <div class="field field-check"><label><input type="checkbox" name="published" value="1"<?= ($form ? !empty($form['published']) : ($edit ? $edit['published'] : true)) ? ' checked' : '' ?>> On sale (shown in the shop)</label></div>
              <button class="btn btn-primary" type="submit" data-upload-submit><?= $edit ? 'Save' : 'Add the item' ?></button>
              <?php if ($edit): ?><a class="btn btn-ghost" href="admin.php?view=shop#items">Cancel</a><?php endif; ?>
            </form>
          </div>

          <div class="card" id="payment">
            <h2>Payment (UPI)</h2>
            <p class="small"><a href="admin.php?view=gateway">Razorpay</a> <?= gw_on($settings) ? '<span class="tag tag-green">on</span>' : '<span class="tag">off</span>' ?> ·
              <a href="admin.php?view=phonepe">PhonePe</a> <?= pp_on($settings) ? '<span class="tag tag-green">on</span>' : '<span class="tag">off</span>' ?> ·
              <a href="admin.php?view=wallet">Wallet</a> <?= wallet_on($settings) ? '<span class="tag tag-green">on</span>' : '<span class="tag">off</span>' ?></p>
            <p class="muted small">Buyers scan this QR code with any UPI app, pay, then send the UTR. Use the QR code of your own UPI account
              (Google Pay, PhonePe, Paytm, BHIM or your bank’s app: “My QR code” → save or screenshot it).
              Students pay their exam fees with the same QR code.</p>
            <?php if ($upi['qr'] !== ''): ?>
            <figure class="shop-qr shop-qr-admin"><img src="admin.php?view=shop&amp;qr=1" alt="Your UPI QR code" width="200" height="200"><figcaption>Your QR code now</figcaption></figure>
            <?php endif; ?>
            <form method="post" action="admin.php" enctype="multipart/form-data">
              <input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="action" value="shop_payment">
              <div class="field"><label for="u-examfee">Exam fee – for each attempt of an exam (₹)</label>
                <input id="u-examfee" name="exam_fee" type="number" min="0" max="100000" step="0.01" required value="<?= h(fmt_num(exam_site_fee_paise($settings) / 100)) ?>" style="max-width:10em">
                <span class="small muted">Every test and every retest is paid once by UPI before it starts. 0 = exams are free. An exam can have its own fee (Online Exam → the exam → Settings).</span></div>
              <div class="field"><label for="u-qr"><?= $upi['qr'] !== '' ? 'Change the QR code' : 'UPI QR code (picture)' ?></label>
                <input id="u-qr" name="qr" type="file" accept="image/jpeg,image/png,image/webp">
                <span class="small muted">JPG, PNG or WebP, up to 3 MB. Crop it so the QR code fills most of the picture.</span></div>
              <?php if ($upi['qr'] !== ''): ?><div class="field field-check"><label><input type="checkbox" name="qr_remove" value="1"> Remove the QR code</label></div><?php endif; ?>
              <div class="grid grid-2">
                <div class="field"><label for="u-id">UPI ID</label><input type="text" id="u-id" name="upi_id" maxlength="100" value="<?= h($upi['id']) ?>" placeholder="yourname@okaxis" autocomplete="off"></div>
                <div class="field"><label for="u-name">Name on the account</label><input type="text" id="u-name" name="upi_name" maxlength="100" value="<?= h($upi['name']) ?>" placeholder="Student Cart Online"></div>
              </div>
              <div class="field"><label for="u-note">Note for buyers (optional)</label>
                <textarea id="u-note" name="shop_note" rows="2" maxlength="500" placeholder="e.g. Payments are checked between 9 am and 9 pm."><?= h($upi['note']) ?></textarea></div>
              <div class="field field-check"><label><input type="checkbox" name="shop_need_shot" value="1"<?= $upi['need_shot'] ? ' checked' : '' ?>> Buyers must add a screenshot of the payment (the AI reads it to spot fake payments)</label></div>
              <h3 class="shop-sub">Emails to the admins</h3>
              <div class="field"><label for="u-notify">Email these admins to check each UTR</label>
                <input type="text" id="u-notify" name="shop_notify" maxlength="500" value="<?= h($upi['notify']) ?>" placeholder="<?= h(trim((string) ($settings['to'] ?? '')) ?: 'admin@example.com, partner@example.com') ?>" autocomplete="off">
                <span class="small muted">Several: separate them with commas. Empty: the address for form emails (Settings)<?= trim((string) ($settings['to'] ?? '')) !== '' ? ', ' . h($settings['to']) : '' ?>.
                  Each email says what the AI saw on the screenshot and asks you to find the UTR in your UPI app.</span></div>
              <div class="field field-check"><label><input type="checkbox" name="shop_notify_new" value="1"<?= $upi['notify_new'] ? ' checked' : '' ?>> Also email when someone presses Buy (before they pay)</label></div>
              <h3 class="shop-sub" id="auto">Approval by the AI</h3>
              <?php list($autoReady, $autoWhy) = shop_auto_ready($settings); ?>
              <?php if ($upi['auto'] && !$autoReady): ?><p class="notice admin-error small"><?= h($autoWhy) ?></p><?php endif; ?>
              <div class="field field-check"><label><input type="checkbox" name="shop_auto" value="1"<?= $upi['auto'] ? ' checked' : '' ?>> Let the AI approve a payment by itself when every check passes</label></div>
              <div class="grid grid-2">
                <div class="field"><label for="u-amax">Highest price the AI may approve (₹)</label>
                  <input id="u-amax" name="shop_auto_max" type="number" min="1" max="100000" value="<?= (int) ($upi['auto_max'] / 100) ?>"></div>
                <div class="field"><label for="u-aday">Approvals by the AI in one day, at most</label>
                  <input id="u-aday" name="shop_auto_day" type="number" min="1" max="500" value="<?= (int) $upi['auto_day'] ?>"></div>
              </div>
              <div class="field field-check"><label><input type="checkbox" name="shop_auto_utrdate" value="1"<?= $upi['utr_date'] ? ' checked' : '' ?>> The UTR must fit the payment’s date (UPI reference numbers start with the year’s last digit and the day of the year; untick if your bank’s UTRs do not)</label></div>
              <p class="small muted">The AI approves only when <strong>all</strong> of these pass; otherwise the payment waits for you as before:
                the UTR is 12 digits, not made up and never sent for another order (rejected ones count); the very same screenshot was never sent
                before; the price is within your limit; at most <?= SHOP_AUTO_PER_BUYER ?> approvals for one buyer a day and none for a buyer with a
                rejected order in the last 30 days; the screenshot came at least <?= SHOP_AUTO_MIN_SECONDS ?> seconds after Buy and is a whole screen.
                Then two AI checks: the first compares the screenshot with the order, the second (Claude when you have both keys) is not told what to
                expect and copies what it reads. The website itself compares both with the order: exact amount, the same UTR, “successful”, paid to your
                UPI ID or name, a date after the order, no signs of editing, both at least <?= SHOP_AUTO_CONFIDENCE ?>% sure, and the same date in both.
                Each UTR and screenshot can unlock one order only.</p>
              <p class="small muted"><strong>Good to know:</strong> a screenshot is not proof that money arrived – a very good fake can pass every check.
                You get an email for every payment the AI approves: look for its UTR in your UPI app, and press “Lock again” if it is not there.
                Keep the price limit low.</p>
              <button class="btn btn-primary" type="submit">Save payment settings</button>
            </form>
            <form method="post" action="admin.php" style="margin-top:10px"><input type="hidden" name="csrf" value="<?= h($csrf) ?>">
              <button class="btn btn-ghost btn-sm" name="action" value="shop_test_mail">Send a test email to the admins</button></form>
            <p class="small muted" style="margin-top:14px">How payments are checked: the UTR must be 12 digits and not used before; the AI (Gemini, else Claude)
              reads the screenshot – amount, payee, UTR, date, “successful” – and you get an email for every payment, marked
              “⚠ LOOKS FAKE” or “Suspicious” when something is wrong. The AI cannot see your bank account, so always check your UPI app before approving
              (or let the AI approve payments that pass every check: see Approval by the AI above).</p>
          </div>
        </div>
<?php
}

/* The classes an item is for: a box for each class (none ticked: every class). $value: the saved text or the ticked boxes.
   (The boxes are item_classes[], a list field: contact-storage.php FORM_LIST_FIELDS.) */
function admin_shop_class_field($value, $prefix) {
    $on = shop_item_classes($value);
    $out = '<fieldset class="field class-ticks"><legend>For which classes? <span class="small muted">(tick none: for every class)</span></legend><div>';
    for ($c = 1; $c <= 12; $c++) {
        $out .= '<label><input type="checkbox" name="item_classes[]" value="' . $c . '"' . (in_array($c, $on, true) ? ' checked' : '') . '> ' . $c . '</label>';
    }
    return $out . '</div><span class="small muted">Signed-in students see the items of their own class (and those for every class) first; ' .
           'visitors who have not registered see everything.</span></fieldset>';
}
