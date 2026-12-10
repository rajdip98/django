<?php
/*
 * Refunds and returns, and the automatic transaction check (Admin → Shop → Refunds & returns, and
 * Auto transaction check).
 *
 * Refunds and returns. An order's money goes back (and what it unlocked is locked again: the "return")
 *   - when the admin cancels an exam: every fee paid for it and not used yet (and, when the admin
 *     chooses, the fees already used) is given back by itself; a fee paid after the exam was cancelled
 *     too. Deleting an exam with fees paid and not used cancels it the same way.
 *   - when a bought note, PDF, e-book or question bank cannot be downloaded: the student presses
 *     “The download does not work” on the order. When the file really is missing on the website the
 *     money goes back by itself (at once, or after the hours the admin gives to put the file back; when
 *     the file is back by then, the student is told it works); otherwise the admin decides.
 *   - when a buyer paid the same order twice online: the second payment goes back to their bank.
 *   Where the money goes: back the way it came (online → the bank, through the same gateway; the wallet
 *   → the wallet; UPI with a UTR → the wallet when the wallet add-on is on), or always into the wallet
 *   when the admin chooses so. When it cannot go back by itself (a UPI payment without the wallet), the
 *   refund waits for the admin to pay it back by hand. Every refund is a row of site_refunds.
 *
 * The automatic transaction check runs every few minutes (when someone opens a page, and from cron.php),
 * whether or not the AI automation is on: it asks Razorpay and PhonePe about every online payment that
 * was started but not unlocked, asks how the refunds sent to banks are going, gives back the fees of
 * cancelled exams, and does the refunds that were waiting for a file to come back. What it did is in
 * its log (site_auto_log, job "paycheck" and "refunds").
 *
 * Loaded by pay-store.php. Not a page of its own.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

const REFUND_REASONS = ['exam_cancelled' => 'Exam cancelled', 'download' => 'The download does not work', 'duplicate' => 'Paid twice',
                        'admin' => 'Refunded by the admin', 'other' => 'Other'];
const REFUND_STATUSES = ['requested' => 'Waiting for you', 'waiting' => 'Waiting for the file to come back', 'refunded' => 'Refunded',
                         'declined' => 'Declined', 'fixed' => 'Fixed: the download works', 'manual' => 'To pay back by hand'];
const REFUND_WAIT_HOURS = [0, 2, 6, 12, 24, 48];   // the admin's choices: how long a missing file may take to come back
const AC_EVERY_MINUTES = [2, 5, 10, 15, 30];       // the admin's choices: how often the transaction check runs
const AC_RUN_SECONDS = 50;                         // one check stops starting new work after this long

/* ------------------------------------------------------------------ options ---- */

/* The admin's refund choices (Shop → Refunds & returns → Settings). */
function refund_options($settings) {
    $wait = (int) ($settings['rf_wait'] ?? 0);
    $days = $settings['rf_days'] ?? '7';
    return [
        'exam_cancel' => ($settings['rf_exam_cancel'] ?? '1') !== '0',     // deleting an exam with fees paid gives them back by itself
        'download' => ($settings['rf_download'] ?? '1') !== '0',           // a missing file is refunded by itself
        'wait' => in_array($wait, REFUND_WAIT_HOURS, true) ? $wait : 0,     // hours to put the file back first
        'to' => ($settings['rf_to'] ?? 'source') === 'wallet' ? 'wallet' : 'source',
        'days' => is_numeric($days) ? max(0, min(365, (int) $days)) : 7,    // days after buying a student may say it does not work (0: never)
        'trust' => ($settings['rf_trust'] ?? '0') === '1',                 // refund a request by itself when the file was never downloaded
    ];
}

/* The admin's transaction-check choices (Shop → Auto transaction check). */
function ac_options($settings) {
    $every = (int) ($settings['ac_every'] ?? 5);
    return [
        'on' => ($settings['ac_on'] ?? '1') !== '0',
        'every' => in_array($every, AC_EVERY_MINUTES, true) ? $every : 5,
        'mail' => ($settings['ac_mail'] ?? '1') !== '0',                   // email the admins about problems
        'dupe' => ($settings['ac_dupe'] ?? '1') !== '0',                   // give back a second payment of the same order by itself
    ];
}

/* ------------------------------------------------------------------ records ---- */

function refund_from_row($r) {
    return [
        'id' => (string) $r['id'], 'order_id' => (string) $r['order_id'], 'email' => (string) $r['email'], 'amount_paise' => (int) $r['amount_paise'],
        'reason' => isset(REFUND_REASONS[$r['reason']]) ? (string) $r['reason'] : 'other', 'message' => (string) $r['message'],
        'status' => isset(REFUND_STATUSES[$r['status']]) ? (string) $r['status'] : 'requested', 'refund_to' => (string) $r['refund_to'],
        'gw_via' => (string) $r['gw_via'], 'gw_refund' => (string) $r['gw_refund'], 'gw_state' => (string) $r['gw_state'],
        'note' => (string) $r['note'], 'auto' => (int) $r['auto'], 'created_at' => (string) $r['created_at'],
        'decided_at' => (string) ($r['decided_at'] ?? ''), 'decided_by' => (string) $r['decided_by'], 'checked_at' => (string) ($r['checked_at'] ?? ''),
    ];
}

function refund_get($id) {
    $r = db_one('SELECT * FROM site_refunds WHERE id = ?', [(string) $id]);
    return $r ? refund_from_row($r) : null;
}

/* Refunds, newest first: all, or those with one status (several, with commas), or one student's. */
function refund_list($status = '', $limit = 200, $email = '') {
    $where = [];
    $args = [];
    if ($status !== '') {
        $list = array_values(array_intersect(explode(',', $status), array_keys(REFUND_STATUSES)));
        $where[] = 'status IN (' . implode(', ', array_fill(0, max(1, count($list)), '?')) . ')';
        $args = array_merge($args, $list ?: ['-']);
    }
    if ($email !== '') {
        $where[] = 'email = ?';
        $args[] = strtolower($email);
    }
    $rows = db_all('SELECT * FROM site_refunds' . ($where ? ' WHERE ' . implode(' AND ', $where) : '') .
                   ' ORDER BY created_at DESC, id DESC LIMIT ' . max(1, (int) $limit), $args);
    return array_map('refund_from_row', $rows);
}

/* The request still open (waiting for the admin or for the file) for this order, if any. */
function refund_open_for($orderId) {
    $r = db_one("SELECT * FROM site_refunds WHERE order_id = ? AND status IN ('requested', 'waiting', 'manual') AND reason <> 'duplicate' ORDER BY created_at DESC",
                [(string) $orderId]);
    return $r ? refund_from_row($r) : null;
}

/* The latest refund row of an order (for the order page), if any. */
function refund_last_for($orderId) {
    $r = db_one("SELECT * FROM site_refunds WHERE order_id = ? AND reason <> 'duplicate' ORDER BY created_at DESC, id DESC", [(string) $orderId]);
    return $r ? refund_from_row($r) : null;
}

/*
 * Writes down a refund that was made: the open request of the order becomes "refunded", or a new row is
 * added. Called by pay-store.php: pay_refund (every refund of an order goes through it).
 */
function refund_record($order, $reason, $message, $to, $gwRefund, $by, $auto, $via = '', $paise = null) {
    try {
        $row = [
            'status' => 'refunded', 'refund_to' => $to, 'gw_via' => $to === 'bank' ? ($via !== '' ? $via : $order['gw_via']) : '',
            'gw_refund' => text_cut((string) $gwRefund, 64), 'gw_state' => $to === 'bank' ? 'pending' : '',
            'auto' => $auto ? 1 : 0, 'decided_at' => db_now(), 'decided_by' => text_cut(form_one_line($by, 191), 191),
        ];
        $open = $reason !== 'duplicate' ? refund_open_for($order['id']) : null;
        if ($open) {
            db_update('site_refunds', $row, ['id' => $open['id']]);
            return $open['id'];
        }
        $id = store_seq_id();
        db_insert('site_refunds', $row + [
            'id' => $id, 'order_id' => $order['id'], 'email' => strtolower($order['email']), 'amount_paise' => (int) ($paise ?? $order['amount_paise']),
            'reason' => isset(REFUND_REASONS[$reason]) ? $reason : 'other', 'message' => text_cut(form_one_line($message, 1000), 1000),
            'note' => '', 'created_at' => db_now(),
        ]);
        return $id;
    } catch (Throwable $e) {
        error_log('Student Cart Online: refund record: ' . $e->getMessage());
        return '';
    }
}

/* A refund that is not done yet: a request for the admin ('requested'), one waiting for a file ('waiting'), or one to pay back by hand ('manual'). */
function refund_open($order, $status, $reason, $message, $by, $note = '', $paise = null) {
    $id = store_seq_id();
    db_insert('site_refunds', [
        'id' => $id, 'order_id' => $order['id'], 'email' => strtolower($order['email']), 'amount_paise' => (int) ($paise ?? $order['amount_paise']),
        'reason' => isset(REFUND_REASONS[$reason]) ? $reason : 'other', 'message' => text_cut(form_one_line($message, 1000), 1000),
        'status' => $status, 'refund_to' => '', 'gw_via' => $reason === 'duplicate' ? $order['gw_via'] : '', 'gw_refund' => '', 'gw_state' => '',
        'note' => text_cut(form_one_line($note, 500), 500), 'auto' => 0, 'created_at' => db_now(), 'decided_by' => text_cut(form_one_line($by, 191), 191),
    ]);
    return $id;
}

/* -------------------------------------------------------------- doing refunds ---- */

/*
 * Where an order's money would go back by itself: 'wallet', 'bank', or '' (only by hand: a UPI payment
 * while the wallet is off, or the gateway that took it is off).
 */
function refund_where($settings, $order) {
    $walletOk = wallet_on($settings) && !shop_is_topup_order($order);
    $bankOk = $order['pay_method'] === 'online' && $order['gw_payment'] !== ''
              && ($order['gw_via'] === 'phonepe' ? pp_on($settings) : gw_on($settings));
    if ($walletOk && (refund_options($settings)['to'] === 'wallet' || $order['pay_method'] !== 'online')) {
        return 'wallet';
    }
    if ($bankOk) {
        return 'bank';
    }
    return $walletOk ? 'wallet' : '';
}

/*
 * Gives an approved order's money back by itself (no admin): where refund_where says; when it can only be
 * paid back by hand, the refund waits for the admin (status 'manual') and they are emailed.
 * Returns [ok, message].
 */
function refund_auto($settings, $order, $reason, $message, $note = '', $by = 'The website (automatic)') {
    if (!$order || $order['status'] !== 'approved') {
        return [false, 'Only an approved order can be refunded.'];
    }
    $to = refund_where($settings, $order);
    if ($to === '') {
        if (!refund_open_for($order['id'])) {
            refund_open($order, 'manual', $reason, $message, $by, $note);
            refund_mail_admins($settings, 'Refund to pay back by hand: ' . shop_rupees($order['amount_paise']) . ' – ' . shop_order_code($order['id']),
                "The website should give back " . shop_rupees($order['amount_paise']) . " to {$order['name']} <{$order['email']}> for “{$order['product_title']}”" .
                " (order " . shop_order_code($order['id']) . ").\nWhy: " . (REFUND_REASONS[$reason] ?? $reason) . ($message !== '' ? ' – ' . $message : '') . "\n\n" .
                "It was paid by UPI and the wallet is off, so it cannot go back by itself. Please pay it back (for example by UPI to the buyer)\n" .
                "and then press “Paid back by hand” on it: " . shop_site_url('admin.php?view=refunds#open') . "\n");
        }
        refund_log('info', 'Refund waits for the admin (pay back by hand): ' . shop_rupees($order['amount_paise']) . ' – ' . $order['product_title'],
                   $order['name'] . ' <' . $order['email'] . '>, ' . shop_order_code($order['id']) . ', ' . (REFUND_REASONS[$reason] ?? $reason));
        return [false, 'This payment can only be given back by hand: it is listed in Refunds & returns for the admin.'];
    }
    list($ok, $text) = pay_refund($settings, $order, $to, $note, $by, $reason, true, $message);
    refund_log($ok ? 'ok' : 'error', ($ok ? 'Refunded ' : 'Refund failed: ') . shop_rupees($order['amount_paise']) . ' – ' . $order['product_title'] .
               ' (' . (REFUND_REASONS[$reason] ?? $reason) . ')', $order['name'] . ' <' . $order['email'] . '>, ' . shop_order_code($order['id']) . "\n" . $text);
    if (!$ok && !refund_open_for($order['id'])) {
        refund_open($order, 'requested', $reason, $message, $by, 'The automatic refund did not go through: ' . $text);
        refund_mail_admins($settings, 'Refund could not be made: ' . shop_order_code($order['id']),
            "The website tried to give back " . shop_rupees($order['amount_paise']) . " to {$order['name']} <{$order['email']}> (" . (REFUND_REASONS[$reason] ?? $reason) . "),\n" .
            "but it did not go through: $text\n\nPlease look at it: " . shop_site_url('admin.php?view=refunds#open') . "\n");
    }
    return [$ok, $text];
}

/* The admin paid a refund back by hand (status 'manual' or 'requested'): the order is refunded and locked, and the buyer told. */
function refund_manual_done($settings, $refund, $note, $by) {
    $order = shop_order($refund['order_id']);
    if (!$refund || !in_array($refund['status'], ['manual', 'requested', 'waiting'], true)) {
        return [false, 'That refund is not waiting any more.'];
    }
    if ($refund['reason'] !== 'duplicate') {
        if (!$order || $order['status'] !== 'approved') {
            return [false, 'Only an approved order can be refunded.'];
        }
        $after = pay_set_status($order, ['status' => 'refunded', 'refunded_paise' => $order['amount_paise'], 'decided_at' => db_now(), 'decided_by' => 'admin',
                                         'admin_note' => text_cut($note !== '' ? $note : 'We paid it back to you.', 500)], $by);
        if (!$after) {
            return [false, 'That order changed a moment ago. Please look at it again.'];
        }
        pay_mail_refund($settings, $after, 'hand');
    }
    db_update('site_refunds', ['status' => 'refunded', 'refund_to' => 'hand', 'note' => text_cut(form_one_line($note, 500), 500),
                               'decided_at' => db_now(), 'decided_by' => text_cut(form_one_line($by, 191), 191)], ['id' => $refund['id']]);
    return [true, 'Marked as paid back by hand' . ($refund['reason'] !== 'duplicate' ? ': ' . ($order ? shop_unlocks($order) : 'the order') . ' is locked and the buyer was emailed.' : '.')];
}

/*
 * The admin decides a refund request: $approve gives the money back ($to: 'auto' as refund_where says,
 * 'wallet' or 'bank'); otherwise it is declined with $note and the student is told.
 */
function refund_decide($settings, $refund, $approve, $to, $note, $by) {
    if (!$refund || !in_array($refund['status'], ['requested', 'waiting'], true)) {
        return [false, 'That request is not waiting any more.'];
    }
    $order = shop_order($refund['order_id']);
    if (!$approve) {
        db_update('site_refunds', ['status' => 'declined', 'note' => text_cut(form_one_line($note, 500), 500), 'decided_at' => db_now(),
                                   'decided_by' => text_cut(form_one_line($by, 191), 191)], ['id' => $refund['id']]);
        if ($order) {
            refund_mail_student($settings, $order, 'About your refund request – order ' . shop_order_code($order['id']),
                "We looked at your request to get back " . shop_rupees($refund['amount_paise']) . " for “{$order['product_title']}”, and we could not refund it." .
                ($note !== '' ? "\n\nWhy: " . form_one_line($note, 500) : '') . "\n\nIf the download still does not work, please reply to this email and we will help.");
        }
        return [true, 'Declined. The student was emailed.'];
    }
    if (!$order || $order['status'] !== 'approved') {
        return [false, 'Only an approved order can be refunded.'];
    }
    $to = in_array($to, ['wallet', 'bank'], true) ? $to : refund_where($settings, $order);
    if ($to === '') {
        db_update('site_refunds', ['status' => 'manual', 'note' => text_cut(form_one_line($note, 500), 500)], ['id' => $refund['id']]);
        return [false, 'This one can only be paid back by hand (UPI payment, wallet off). Pay it back, then press “Paid back by hand”.'];
    }
    return pay_refund($settings, $order, $to, $note, $by, $refund['reason'], false, $refund['message']);
}

/*
 * A second payment of an order that was paid already (pay-store.php: pay_online_paid). The payment is
 * tied to the order (so it is handled once) and, when the admin allows it, given back to the bank
 * through its gateway; otherwise it waits for the admin. Returns ['paid', message for the buyer].
 */
function refund_duplicate($settings, $order, $via, $link, $paymentId, $paid) {
    $claim = ($via === 'phonepe' ? 'pp:' : 'gw:') . $paymentId;
    if (!shop_claim($claim, $order['id'])) {
        return ['error', 'This payment was already used for another order. Please contact us.'];
    }
    $name = $via === 'phonepe' ? 'PhonePe' : 'Razorpay';
    $paid = max(0, (int) $paid);
    $copy = ['gw_via' => $via] + $order;
    $what = "{$order['name']} <{$order['email']}> paid " . shop_rupees($paid) . " a second time for “{$order['product_title']}” (order " .
            shop_order_code($order['id']) . ", which was " . ($order['status'] === 'refunded' ? 'refunded' : 'already paid') . ").\n$name payment: $paymentId\n";
    if (ac_options($settings)['dupe']) {
        list($ok, $refundId) = pay_gateway_refund($settings, $copy, $paymentId, $link, $paid, 'Paid twice');
        if ($ok) {
            refund_record($copy, 'duplicate', $name . ' payment ' . $paymentId . ' (paid twice)', 'bank', $refundId, 'The website (automatic)', true, $via, $paid);
            refund_log('ok', 'Paid twice: ' . shop_rupees($paid) . ' given back – ' . $order['product_title'], $what . "Refund: $refundId");
            refund_mail_student($settings, $order, 'Your second payment is being given back – order ' . shop_order_code($order['id']),
                "Order " . shop_order_code($order['id']) . " (“{$order['product_title']}”) was already paid, and we received a second payment of " . shop_rupees($paid) . ".\n" .
                "$name is sending these " . shop_rupees($paid) . " back to the account you paid from; banks take 5–7 working days.");
            refund_mail_admins($settings, 'Paid twice: ' . shop_rupees($paid) . ' given back (' . shop_order_code($order['id']) . ')',
                $what . "\nThe website gave the second payment back by itself ($name refund $refundId).\n");
            return ['paid', 'This order was already paid. Your second payment of ' . shop_rupees($paid) . ' is being given back to your account.'];
        }
        $problem = $refundId;
    } else {
        $problem = 'Giving back second payments by itself is off (Shop → Auto transaction check).';
    }
    refund_open($copy, 'manual', 'duplicate', $name . ' payment ' . $paymentId . ' (paid twice)', 'The website (automatic)', $problem, $paid);
    refund_log('error', 'Paid twice: ' . shop_rupees($paid) . ' – please give it back', $what . $problem);
    refund_mail_admins($settings, 'Paid twice: please give back ' . shop_rupees($paid) . ' (' . shop_order_code($order['id']) . ')',
        $what . "\nIt could not be given back by itself: $problem\nRefund it in your $name dashboard, then press “Paid back by hand”: " .
        shop_site_url('admin.php?view=refunds#open') . "\n");
    return ['paid', 'This order was already paid. We received your second payment too and will give it back to you.'];
}

/*
 * Asks the gateway how a refund sent to a bank is going, and keeps the answer. A refund that failed is
 * told to the admins. Returns 'pending', 'done', 'failed' or '' (the gateway could not say).
 */
function refund_poll($settings, $refund) {
    if ($refund['refund_to'] !== 'bank' || $refund['gw_refund'] === '') {
        return '';
    }
    $state = $refund['gw_via'] === 'phonepe' ? pp_refund_state($settings, $refund['gw_refund']) : gw_refund_state($settings, $refund['gw_refund']);
    db_update('site_refunds', ['checked_at' => db_now()] + ($state !== '' ? ['gw_state' => $state] : []), ['id' => $refund['id']]);
    if ($state !== '' && $state !== $refund['gw_state'] && $state !== 'pending') {
        $order = shop_order($refund['order_id']);
        $who = $order ? $order['name'] . ' <' . $order['email'] . '>, ' . shop_order_code($order['id']) : $refund['email'];
        refund_log($state === 'done' ? 'ok' : 'error', ($state === 'done' ? 'Refund reached the bank: ' : 'Refund FAILED at the bank: ') . shop_rupees($refund['amount_paise']),
                   $who . ', ' . ($refund['gw_via'] === 'phonepe' ? 'PhonePe' : ($refund['gw_via'] === 'instamojo' ? 'Instamojo' : 'Razorpay')) . ' refund ' . $refund['gw_refund']);
        if ($state === 'failed') {
            refund_mail_admins($settings, 'A refund to the bank failed: ' . shop_rupees($refund['amount_paise']) . ' (' . ($order ? shop_order_code($order['id']) : $refund['email']) . ')',
                "The " . ($refund['gw_via'] === 'phonepe' ? 'PhonePe' : ($refund['gw_via'] === 'instamojo' ? 'Instamojo' : 'Razorpay')) . " refund {$refund['gw_refund']} of " . shop_rupees($refund['amount_paise']) . " to $who failed.\n\n" .
                "Open Refunds & returns to give it to the wallet instead, or pay it back by hand: " . shop_site_url('admin.php?view=refunds#all') . "\n");
        }
    }
    return $state;
}

/* A bank refund that failed: the money goes into the buyer's wallet instead. */
function refund_to_wallet_instead($settings, $refund, $by) {
    if (!$refund || $refund['refund_to'] !== 'bank' || $refund['gw_state'] !== 'failed') {
        return [false, 'Only a refund to the bank that failed can go to the wallet instead.'];
    }
    if (!wallet_on($settings)) {
        return [false, 'Turn the wallet on first (Administrator → Add-ons).'];
    }
    $order = shop_order($refund['order_id']);
    if ($order && shop_is_topup_order($order)) {
        return [false, 'This was a wallet top-up: its money cannot go back into the wallet. Pay it back by hand.'];
    }
    list($ok, $problem) = wallet_move($refund['email'], $refund['amount_paise'], 'refund', $refund['order_id'],
                                      'Refund of ' . ($order ? $order['product_title'] : 'an order') . ' (the bank refund failed)', $by);
    if (!$ok) {
        return [false, $problem];
    }
    db_update('site_refunds', ['refund_to' => 'wallet', 'gw_state' => '', 'note' => 'The bank refund failed; put into the wallet instead.',
                               'decided_at' => db_now(), 'decided_by' => text_cut(form_one_line($by, 191), 191)], ['id' => $refund['id']]);
    if ($order) {
        refund_mail_student($settings, $order, 'Your refund is in your wallet – order ' . shop_order_code($order['id']),
            "The refund of " . shop_rupees($refund['amount_paise']) . " for “{$order['product_title']}” could not reach your bank, so we put it into your wallet instead.\n" .
            "Use it for exam fees and the shop: " . shop_site_url('student.php#wallet'));
    }
    return [true, shop_rupees($refund['amount_paise']) . ' was put into the wallet of ' . $refund['email'] . '.'];
}

/* ------------------------------------------------------ downloads that fail ---- */

/* Whether the file of a shop order is missing on the website (the item is gone, has no file, or its file is not there). */
function refund_download_broken($order) {
    if (shop_is_exam_order($order) || shop_is_topup_order($order)) {
        return false;
    }
    $product = shop_product($order['product_id']);
    return !$product || $product['file_path'] === '' || !shop_path('files', $product['file_path']);
}

/* Whether the student may still say this order's download does not work: [may, why not]. */
function refund_may_ask($settings, $order) {
    if ($order['status'] !== 'approved' || shop_is_exam_order($order) || shop_is_topup_order($order)) {
        return [false, 'Only a paid note, PDF, e-book or question bank can be returned here.'];
    }
    if (refund_open_for($order['id'])) {
        return [false, 'You already asked: we are looking at it.'];
    }
    $days = refund_options($settings)['days'];
    $since = strtotime($order['decided_at'] !== '' ? $order['decided_at'] : $order['created_at']);
    if ($days === 0 || ($since && time() - $since > $days * 86400)) {
        if (refund_download_broken($order)) {
            return [true, ''];                             // a file that is not there may always be reported
        }
        return [false, $days === 0 ? 'Please contact us if the download does not work.' : 'You can ask for a refund up to ' . $days . ' days after buying. Please contact us.'];
    }
    return [true, ''];
}

/*
 * The student says the download does not work. A missing file is refunded by itself (now, or after the
 * hours the admin gives to put it back); a file that is there goes to the admin (or, when the admin
 * chose so, is refunded by itself when it was never downloaded). Returns [ok, message].
 */
function refund_request($settings, $student, $order, $message) {
    if (!$order || $order['email'] !== strtolower($student['email'])) {
        return [false, 'That order is not yours.'];
    }
    list($may, $why) = refund_may_ask($settings, $order);
    if (!$may) {
        return [false, $why];
    }
    $message = form_one_line($message, 1000);
    $opt = refund_options($settings);
    $broken = refund_download_broken($order);
    $who = $student['first_name'] !== '' ? trim($student['first_name'] . ' ' . $student['last_name']) : $order['email'];
    if ($broken && $opt['download']) {
        if ($opt['wait'] === 0) {
            list($ok, $text) = refund_auto($settings, $order, 'download', $message !== '' ? $message : 'The file was not on the website.',
                                           'The file could not be downloaded, so we gave your money back.');
            return [true, $ok ? 'Sorry! The file is not available, so your money was given back: ' . refund_where_text($settings, $order) . '.'
                              : 'Sorry! The file is not available. We will give your money back soon.'];
        }
        refund_open($order, 'waiting', 'download', $message !== '' ? $message : 'The file was not on the website.', $who);
        refund_mail_admins($settings, 'Download missing: ' . $order['product_title'] . ' (' . shop_order_code($order['id']) . ')',
            "$who <{$order['email']}> cannot download “{$order['product_title']}”: its file is not on the website.\n\n" .
            "Upload it again within {$opt['wait']} hour(s) in Shop → Items, or the website gives back " . shop_rupees($order['amount_paise']) . " by itself.\n" .
            shop_site_url('admin.php?view=shop#products') . "\n");
        return [true, 'Sorry! The file is not available just now. We are putting it back: if it is not back within ' . $opt['wait'] .
                      ' hour(s), your money is given back by itself. We will email you either way.'];
    }
    if (!$broken && $opt['trust'] && $order['downloads'] === 0) {
        list($ok, $text) = refund_auto($settings, $order, 'download', $message !== '' ? $message : 'The student could not download it.', '', $who . ' (asked; never downloaded)');
        if ($ok) {
            return [true, 'Your money was given back: ' . refund_where_text($settings, $order) . '. ' . ucfirst(shop_unlocks($order)) . ' is locked now.'];
        }
    }
    refund_open($order, 'requested', 'download', $message !== '' ? $message : 'The download does not work.', $who);
    refund_mail_admins($settings, 'Refund asked: ' . shop_rupees($order['amount_paise']) . ' – ' . $order['product_title'] . ' (' . shop_order_code($order['id']) . ')',
        "$who <{$order['email']}> says the download of “{$order['product_title']}” does not work and asks for the money back.\n" .
        ($message !== '' ? "They wrote: $message\n" : '') . "Downloads started so far: {$order['downloads']}. " .
        ($broken ? "The file is NOT on the website.\n" : "The file is on the website.\n") .
        "\nRefund or decline: " . shop_site_url('admin.php?view=refunds#open') . "\n");
    refund_mail_student($settings, $order, 'We got your refund request – order ' . shop_order_code($order['id']),
        "We received your message that the download of “{$order['product_title']}” does not work. We will look at it and email you soon" .
        " (usually within a day).\n\nYour order: " . shop_site_url('order.php?id=' . $order['id']));
    return [true, 'Thank you. We will look at it and email you soon.'];
}

/* Where an order's money goes back, in words for the student. */
function refund_where_text($settings, $order) {
    return refund_where($settings, $order) === 'wallet' ? 'into your wallet' : 'to the account you paid from (banks take 5–7 working days)';
}

/* Requests waiting for a missing file: the file is back (the student is told), or the hours are up (the money goes back). */
function refund_process_waiting($settings) {
    $wait = refund_options($settings)['wait'];
    $done = [];
    foreach (refund_list('waiting', 30) as $r) {
        $order = shop_order($r['order_id']);
        if (!$order || $order['status'] !== 'approved') {
            db_update('site_refunds', ['status' => 'declined', 'note' => 'The order is no longer paid.', 'decided_at' => db_now(), 'decided_by' => 'The website (automatic)'], ['id' => $r['id']]);
            continue;
        }
        if (!refund_download_broken($order)) {
            db_update('site_refunds', ['status' => 'fixed', 'note' => 'The file is back on the website.', 'decided_at' => db_now(), 'decided_by' => 'The website (automatic)'], ['id' => $r['id']]);
            refund_mail_student($settings, $order, 'Your download works now – ' . $order['product_title'],
                "Good news: the file of “{$order['product_title']}” is back. Download it here: " . shop_site_url('order.php?id=' . $order['id']) .
                "\n\nIf it still does not work, press “The download does not work” on that page again.");
            refund_log('ok', 'Download works again: ' . $order['product_title'], $order['name'] . ' <' . $order['email'] . '> was told');
            $done[] = 'fixed';
            continue;
        }
        if (strtotime($r['created_at']) > time() - $wait * 3600) {
            continue;
        }
        list($ok) = refund_auto($settings, $order, 'download', $r['message'], 'The file could not be downloaded, so we gave your money back.');
        $done[] = $ok ? 'refunded' : 'manual';
    }
    return $done;
}

/* ------------------------------------------------------------- cancelled exams ---- */

/* When and why an exam was cancelled: ['at' => …, 'reason' => …, 'taken' => bool], or null. */
function refund_exam_cancelled($examId) {
    $v = db_meta('exam_cancelled_' . (int) $examId);
    $d = is_string($v) && $v !== '' ? json_decode($v, true) : null;
    return is_array($d) ? $d : null;
}

/* The exams cancelled now, [id => the note]. */
function refund_cancelled_exams() {
    $out = [];
    foreach (db_all("SELECT name, value FROM site_meta WHERE name LIKE 'exam_cancelled_%'") as $r) {
        $d = json_decode((string) $r['value'], true);
        if (is_array($d) && preg_match('/^exam_cancelled_(\d+)$/', $r['name'], $m)) {
            $out[(int) $m[1]] = $d;
        }
    }
    return $out;
}

/* The exam is open again (the admin opened it): fees paid from now on are kept. */
function refund_exam_uncancel($examId) {
    db_run('DELETE FROM site_meta WHERE name = ?', ['exam_cancelled_' . (int) $examId]);
}

/* The approved fee orders of an exam to give back: those no attempt used (and, with $taken, those used too). */
function refund_exam_orders($examId, $taken) {
    $rows = db_all("SELECT o.* FROM site_orders o WHERE o.product_id = ? AND o.status = 'approved'" .
                   ($taken ? '' : ' AND NOT EXISTS (SELECT 1 FROM site_attempts a WHERE a.order_id = o.id)') . ' ORDER BY o.created_at',
                   [exam_fee_item($examId)]);
    return array_map('shop_order_from_row', $rows);
}

/* A fee of a cancelled exam goes back by itself. */
function refund_cancelled_order($settings, $order) {
    $c = refund_exam_cancelled(exam_fee_exam_id($order));
    $reason = $c && ($c['reason'] ?? '') !== '' ? form_one_line($c['reason'], 300) : 'The exam was cancelled.';
    return refund_auto($settings, $order, 'exam_cancelled', $reason, 'The exam was cancelled: ' . $reason);
}

/*
 * The admin cancels an exam: it is closed, every fee paid for it and not used is given back (with
 * $taken, the fees already used too), and fees not paid yet can no longer be paid. Fees paid later
 * (an online payment that was on its way) are given back by the transaction check. Returns a message.
 */
function refund_cancel_exam($settings, $examId, $reason, $taken, $by) {
    $exam = exam_get((int) $examId);
    $reason = form_one_line($reason, 300);
    db_meta_set('exam_cancelled_' . (int) $examId, json_encode(['at' => db_now(), 'reason' => $reason, 'taken' => (bool) $taken,
                                                                'title' => $exam ? $exam['title'] : 'Exam ' . (int) $examId, 'by' => form_one_line($by, 191)]));
    if ($exam && $exam['published']) {
        exam_change($exam['id'], function ($e) { $e['published'] = false; return $e; });
    }
    $done = 0;
    $money = 0;
    $byHand = 0;
    foreach (refund_exam_orders((int) $examId, $taken) as $order) {
        list($ok) = refund_cancelled_order($settings, $order);
        if ($ok) {
            $done++;
            $money += $order['amount_paise'];
        } else {
            $byHand++;
        }
    }
    $unpaid = db_run("UPDATE site_orders SET status = 'rejected', admin_note = ?, decided_at = ?, decided_by = 'admin' WHERE product_id = ? AND status = 'awaiting_payment'",
                     [text_cut('The exam was cancelled' . ($reason !== '' ? ': ' . $reason : '.'), 500), db_now(), exam_fee_item((int) $examId)])->rowCount();
    $checking = (int) db_value("SELECT COUNT(*) FROM site_orders WHERE product_id = ? AND status = 'submitted'", [exam_fee_item((int) $examId)]);
    refund_log('ok', 'Exam cancelled: ' . ($exam ? $exam['title'] : 'exam ' . (int) $examId) . ' – ' . $done . ' fee(s) given back (' . shop_rupees($money) . ')',
               ($reason !== '' ? 'Why: ' . $reason . "\n" : '') . ($byHand ? $byHand . " to pay back by hand.\n" : '') . 'By ' . $by);
    return 'The exam is cancelled and closed. ' . ($done ? $done . ' fee(s) were given back (' . shop_rupees($money) . ').' : 'No paid fee needed giving back.') .
           ($byHand ? ' ' . $byHand . ' must be paid back by hand: see Refunds & returns.' : '') .
           ($unpaid ? ' ' . $unpaid . ' unpaid fee(s) can no longer be paid.' : '') .
           ($checking ? ' ' . $checking . ' UTR payment(s) are still being checked: when you approve one, it is given back by itself.' : '');
}

/* Fees of cancelled exams that are approved now (paid or approved after the exam was cancelled) go back. */
function refund_cancelled_sweep($settings) {
    $n = 0;
    foreach (refund_cancelled_exams() as $examId => $c) {
        foreach (refund_exam_orders($examId, !empty($c['taken'])) as $order) {
            if (refund_open_for($order['id'])) {
                continue;                                  // waiting for the admin already
            }
            list($ok) = refund_cancelled_order($settings, $order);
            $n += $ok ? 1 : 0;
        }
    }
    return $n;
}

/* ------------------------------------------------------------------ emails ---- */

function refund_mail_admins($settings, $subject, $body) {
    $to = shop_admin_emails($settings);
    if ($to === '' || !ac_options($settings)['mail']) {
        return false;
    }
    return form_mail($settings, $to, '[Student Cart Online] ' . $subject, $body);
}

function refund_mail_student($settings, $order, $subject, $text) {
    $body = 'Dear ' . ($order['name'] !== '' ? $order['name'] : 'student') . ",\n\n" . $text . "\n\nStudent Cart Online\n";
    $replyTo = filter_var(trim(explode(',', (string) ($settings['to'] ?? ''))[0]), FILTER_VALIDATE_EMAIL) ?: '';
    return form_mail($settings, $order['email'], $subject, $body, $replyTo);
}

function refund_log($status, $title, $detail = '') {
    if (function_exists('auto_log')) {
        auto_log('refunds', $status, $title, $detail);
    }
}

/* -------------------------------------------------- the automatic transaction check ---- */

function ac_state_file() {
    $dir = contact_storage_dir();
    return $dir ? $dir . '/paycheck-state.json' : null;
}

function ac_state() {
    $file = ac_state_file();
    $data = $file && is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
    return is_array($data) ? $data : [];
}

/*
 * Called at the end of every page (with auto_maybe_tick): when the check is on and its last run was
 * longer ago than the admin's minutes, a new one runs after the page is sent.
 */
function ac_maybe_tick() {
    try {
        $settings = contact_settings();
        $opt = ac_options($settings);
        if (!$opt['on'] || PHP_SAPI === 'cli' || !empty($GLOBALS['ac_running'])) {
            return;
        }
        $dir = contact_storage_dir();
        if (!$dir) {
            return;
        }
        $mark = $dir . '/paycheck-tick';
        if (time() - (is_file($mark) ? (int) @filemtime($mark) : 0) < $opt['every'] * 60) {
            return;
        }
        @touch($mark);
        site_after_response(function () use ($settings) {
            ac_run($settings);
        });
    } catch (Throwable $e) {
        error_log('Student Cart Online: transaction check: ' . $e->getMessage());
    }
}

/*
 * One run of the check. Returns [what it did, in lines]. Only one runs at a time.
 * ($manual: the admin pressed "Check everything now": open payments of the last 3 days are asked about.)
 */
function ac_run($settings, $manual = false) {
    $dir = contact_storage_dir();
    $lock = $dir ? @fopen($dir . '/paycheck.lock', 'c') : false;
    if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) {
        fclose($lock);
        return ['Another check is running just now. Please try again in a minute.'];
    }
    $GLOBALS['ac_running'] = true;
    @ignore_user_abort(true);
    @set_time_limit(180);
    $server = function_exists('auto_use_site') ? auto_use_site() : $_SERVER;
    $start = time();
    $lines = [];
    $counts = ['asked' => 0, 'paid' => 0, 'refunds_asked' => 0, 'refunds_done' => 0, 'refunds_failed' => 0, 'exam_refunds' => 0, 'downloads' => 0];
    try {
        // 1. Online payments started but not unlocked: ask Razorpay and PhonePe.
        $counts['asked'] = (int) db_value("SELECT COUNT(*) FROM site_orders WHERE status IN ('awaiting_payment', 'submitted') AND gw_link <> '' AND gw_until > ?",
                                          [time() - ($manual ? 3 : 1) * 86400]);
        if (pay_online_on($settings)) {
            $counts['paid'] = pay_online_sync_open($settings, $manual ? 40 : 15);
            if ($counts['paid']) {
                $lines[] = $counts['paid'] . ' online payment(s) found paid and unlocked.';
            }
        }
        // 2. Refunds sent to banks: how are they going?
        if (time() - $start < AC_RUN_SECONDS) {
            $rows = db_all("SELECT * FROM site_refunds WHERE status = 'refunded' AND refund_to = 'bank' AND gw_state = 'pending' AND gw_refund <> '' " .
                           'AND (checked_at IS NULL OR checked_at < ?) ORDER BY created_at LIMIT 20', [db_now(time() - ($manual ? 0 : 1800))]);
            foreach ($rows as $r) {
                if (time() - $start > AC_RUN_SECONDS) {
                    break;
                }
                $state = refund_poll($settings, refund_from_row($r));
                $counts['refunds_asked']++;
                $counts['refunds_done'] += $state === 'done' ? 1 : 0;
                $counts['refunds_failed'] += $state === 'failed' ? 1 : 0;
            }
            if ($counts['refunds_done'] || $counts['refunds_failed']) {
                $lines[] = $counts['refunds_done'] . ' bank refund(s) arrived' . ($counts['refunds_failed'] ? ', ' . $counts['refunds_failed'] . ' FAILED' : '') . '.';
            }
        }
        // 3. Fees of cancelled exams, and downloads whose file had to come back.
        if (time() - $start < AC_RUN_SECONDS) {
            $counts['exam_refunds'] = refund_cancelled_sweep($settings);
            if ($counts['exam_refunds']) {
                $lines[] = $counts['exam_refunds'] . ' fee(s) of cancelled exams given back.';
            }
            $w = refund_process_waiting($settings);
            $counts['downloads'] = count($w);
            if ($w) {
                $lines[] = count(array_filter($w, function ($x) { return $x === 'fixed'; })) . ' download(s) work again, ' .
                           count(array_filter($w, function ($x) { return $x !== 'fixed'; })) . ' refunded because the file did not come back.';
            }
        }
    } catch (Throwable $e) {
        $lines[] = 'Stopped by a problem: ' . $e->getMessage();
        if (function_exists('auto_log')) {
            auto_log('paycheck', 'error', 'The transaction check stopped by a problem', $e->getMessage());
        }
    }
    $file = ac_state_file();
    if ($file) {
        @file_put_contents($file, json_encode(['last' => time(), 'seconds' => time() - $start, 'lines' => $lines, 'counts' => $counts, 'manual' => $manual]), LOCK_EX);
        @chmod($file, 0600);
    }
    if ($dir) {
        @touch($dir . '/paycheck-tick');
    }
    $_SERVER = $server;
    $GLOBALS['ac_running'] = false;
    if ($lock) {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    return $lines;
}

/* What waits for the admin (for the menu's badge and the pages): [refund requests, to pay back by hand, failed bank refunds]. */
function refund_waiting_counts() {
    return [
        (int) db_value("SELECT COUNT(*) FROM site_refunds WHERE status = 'requested'"),
        (int) db_value("SELECT COUNT(*) FROM site_refunds WHERE status = 'manual'"),
        (int) db_value("SELECT COUNT(*) FROM site_refunds WHERE status = 'refunded' AND refund_to = 'bank' AND gw_state = 'failed'"),
    ];
}
