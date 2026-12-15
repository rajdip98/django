<?php
/*
 * Two more ways to pay for an order, both add-ons the admin turns on (Administrator → Add-ons). With
 * them off the website works as before: the UPI QR code and the UTR (shop-store.php).
 *
 *   The wallet       Every student has a wallet (My account → Wallet). They add money to it – a top-up,
 *                    which is an order like any other (paid by UPI or online, checked the same way) –
 *                    and pay exam fees and shop items from it in one tap. The admin can add or take
 *                    money (cash paid at the office, a prize, a correction) and give an order's money
 *                    back into the wallet (Admin → Wallet). Each change is a row of site_wallet_tx;
 *                    site_wallets keeps each balance.
 *   Online payment   Razorpay and PhonePe (phonepe-store.php), each an add-on of its own: UPI, cards, net
 *                    banking and wallets on the gateway's own payment page. Below is Razorpay's part:
 *                    The website makes a Razorpay payment link for the order and sends the buyer
 *                    to it; afterwards Razorpay sends the buyer back to order.php and also tells
 *                    payment-webhook.php. Either way the website then asks Razorpay itself, with the
 *                    API keys, whether that link was paid and how much: what a browser brings
 *                    back is never trusted on its own. The admin can refund an online payment to the
 *                    buyer's bank, or to their wallet. Refunds made by the website itself (a cancelled
 *                    exam, a download that does not work, a payment made twice) are in refund-store.php,
 *                    with the automatic transaction check.
 *
 * Every change of an order's status goes through pay_set_status(): it happens once (two requests at
 * the same moment cannot both do it) and the wallet follows in the same transaction.
 *
 * Loaded by shop-store.php. Not a page of its own.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

const WALLET_ITEM = 'wallet:topup';               // the "item" of a top-up order
const WALLET_KINDS = ['topup' => 'Money added', 'purchase' => 'Paid', 'refund' => 'Money back', 'reversal' => 'Top-up taken back',
                      'bonus' => 'Bonus', 'adjust' => 'Changed by the school'];
const WALLET_MIN_RUPEES = 10;                     // defaults: the smallest and biggest top-up, and the most a wallet may hold
const WALLET_MAX_RUPEES = 5000;
const WALLET_CAP_RUPEES = 20000;
const GW_LINK_SECONDS = 172800;                   // a payment request can be paid for 2 days
const GW_SECONDS = 30;                            // the longest a request to Razorpay may take
const GW_CHECK_SECONDS = 15;                      // the order page asks Razorpay again at most this often

/* ------------------------------------------------------------------ wallet ---- */

function wallet_on($settings = null) {
    return site_addon('wallet', $settings);
}

/* The admin's wallet choices (Admin → Wallet → Settings), in paise. */
function wallet_options($settings) {
    $rupees = function ($key, $default) use ($settings) {
        $v = $settings[$key] ?? '';
        return (is_numeric($v) && (float) $v > 0 ? (int) round((float) $v * 100) : $default * 100);
    };
    $min = $rupees('wallet_min', WALLET_MIN_RUPEES);
    $max = max($min, $rupees('wallet_max', WALLET_MAX_RUPEES));
    return [
        'min' => $min, 'max' => $max, 'cap' => max($max, $rupees('wallet_cap', WALLET_CAP_RUPEES)),
        'topup' => ($settings['wallet_topup'] ?? '1') !== '0',          // students may add money themselves
    ];
}

function wallet_balance($email, $pdo = null) {
    $v = db_value('SELECT balance_paise FROM site_wallets WHERE email = ?', [strtolower((string) $email)], $pdo);
    return $v === false ? 0 : (int) $v;
}

/* Makes the wallet row (balance 0) when there is none yet; another request making it at the same moment is fine. */
function wallet_ensure($email, $pdo = null) {
    $email = strtolower((string) $email);
    if (db_value('SELECT COUNT(*) FROM site_wallets WHERE email = ?', [$email], $pdo)) {
        return;
    }
    try {
        db_insert('site_wallets', ['email' => $email, 'balance_paise' => 0, 'updated_at' => db_now()], $pdo);
    } catch (PDOException $e) {
        if (!db_is_duplicate($e)) {
            throw $e;
        }
    }
}

/*
 * Adds (+) or takes (−) money, inside a transaction that is already open (db_tx). The row is locked
 * first, so two changes at once are done one after the other. Money is only taken when the wallet
 * has it, unless $allowNegative (a top-up taken back after it was spent). Returns [ok, problem, balance].
 */
function wallet_apply($email, $paise, $kind, $ref, $note, $by, $allowNegative, $pdo) {
    $email = strtolower((string) $email);
    $row = db_one('SELECT balance_paise FROM site_wallets WHERE email = ?' . db_for_update($pdo), [$email], $pdo);
    if (!$row) {
        db_insert('site_wallets', ['email' => $email, 'balance_paise' => 0, 'updated_at' => db_now()], $pdo);
        $row = ['balance_paise' => 0];
    }
    $balance = (int) $row['balance_paise'];
    $new = $balance + (int) $paise;
    if ($paise < 0 && $new < 0 && !$allowNegative) {
        return [false, 'There is not enough money in the wallet (' . shop_rupees(max(0, $balance)) . ').', $balance];
    }
    db_insert('site_wallet_tx', [
        'id' => store_seq_id(), 'email' => $email, 'amount_paise' => (int) $paise, 'balance_paise' => $new,
        'kind' => isset(WALLET_KINDS[$kind]) ? $kind : 'adjust', 'ref' => (string) $ref, 'note' => form_one_line($note, 300),
        'created_by' => form_one_line($by, 191), 'created_at' => db_now(),
    ], $pdo);
    db_update('site_wallets', ['balance_paise' => $new, 'updated_at' => db_now()], ['email' => $email], $pdo);
    return [true, '', $new];
}

/* The same, in a transaction of its own. */
function wallet_move($email, $paise, $kind, $ref, $note, $by, $allowNegative = false) {
    wallet_ensure($email);
    return db_tx(function ($pdo) use ($email, $paise, $kind, $ref, $note, $by, $allowNegative) {
        return wallet_apply($email, $paise, $kind, $ref, $note, $by, $allowNegative, $pdo);
    });
}

function wallet_tx_from_row($r) {
    return [
        'id' => $r['id'], 'email' => $r['email'], 'amount_paise' => (int) $r['amount_paise'], 'balance_paise' => (int) $r['balance_paise'],
        'kind' => (string) $r['kind'], 'ref' => (string) $r['ref'], 'note' => (string) $r['note'], 'created_by' => (string) $r['created_by'],
        'created_at' => (string) $r['created_at'],
    ];
}

/* A student's latest wallet changes, newest first. */
function wallet_tx_of($email, $limit = 30) {
    $rows = db_all('SELECT * FROM site_wallet_tx WHERE email = ? ORDER BY created_at DESC, id DESC LIMIT ' . max(1, (int) $limit),
                   [strtolower((string) $email)]);
    return array_map('wallet_tx_from_row', $rows);
}

/* Every wallet change (Admin → Wallet → History), newest first; $q finds an email, a note or an order. */
function wallet_tx_all($q = '', $limit = 300) {
    $rows = db_all('SELECT * FROM site_wallet_tx ORDER BY created_at DESC, id DESC LIMIT ' . max(1, (int) $limit) * ($q !== '' ? 10 : 1));
    $list = array_map('wallet_tx_from_row', $rows);
    if ($q !== '') {
        $list = array_values(array_filter($list, function ($t) use ($q) {
            return stripos(implode(' ', [$t['email'], $t['note'], $t['ref'] !== '' ? shop_order_code($t['ref']) : '', $t['created_by']]), $q) !== false;
        }));
    }
    return array_slice($list, 0, $limit);
}

/* Every wallet with its student's name, biggest balance first. */
function wallet_list() {
    return db_all('SELECT w.email, w.balance_paise, w.updated_at, s.first_name, s.last_name, s.class_level FROM site_wallets w ' .
                  'LEFT JOIN site_students s ON s.email = w.email ORDER BY w.balance_paise DESC, w.updated_at DESC');
}

/* [wallets with money, money in all wallets, money added this month (top-ups), money spent this month]. */
function wallet_totals() {
    $month = date('Y-m-01 00:00:00');
    return [
        (int) db_value('SELECT COUNT(*) FROM site_wallets WHERE balance_paise > 0'),
        (int) db_value('SELECT COALESCE(SUM(balance_paise), 0) FROM site_wallets'),
        (int) db_value("SELECT COALESCE(SUM(amount_paise), 0) FROM site_wallet_tx WHERE kind = 'topup' AND created_at >= ?", [$month]),
        -(int) db_value("SELECT COALESCE(SUM(amount_paise), 0) FROM site_wallet_tx WHERE kind = 'purchase' AND created_at >= ?", [$month]),
    ];
}

function shop_is_topup_order($order) {
    return (string) ($order['product_id'] ?? '') === WALLET_ITEM;
}

/*
 * A student adds money to the wallet: an order for the amount, paid like any other. An unpaid top-up
 * of theirs is used again (with the new amount). Returns [order, problem].
 */
function wallet_topup_start($settings, $student, $paise) {
    if (!wallet_on($settings)) {
        return [null, 'The wallet is turned off.'];
    }
    $opt = wallet_options($settings);
    if (!$opt['topup']) {
        return [null, 'Money is added to wallets at the school office. Please ask there.'];
    }
    if (!shop_can_pay($settings) && !pay_online_on($settings)) {
        return [null, 'Adding money online is not open right now. Please pay at the school office, or try again later.'];
    }
    $paise = (int) $paise;
    if ($paise < $opt['min'] || $paise > $opt['max']) {
        return [null, 'Please add between ' . shop_rupees($opt['min']) . ' and ' . shop_rupees($opt['max']) . '.'];
    }
    $email = strtolower($student['email']);
    $balance = wallet_balance($email);
    if ($balance + $paise > $opt['cap']) {
        return [null, 'A wallet can hold up to ' . shop_rupees($opt['cap']) . '. Yours has ' . shop_rupees($balance) .
                      ', so you can add up to ' . shop_rupees(max(0, $opt['cap'] - $balance)) . '.'];
    }
    $open = db_one("SELECT * FROM site_orders WHERE product_id = ? AND email = ? AND status = 'awaiting_payment' ORDER BY created_at DESC",
                   [WALLET_ITEM, $email]);
    if ($open) {
        $order = shop_order_from_row($open);
        if ($order['amount_paise'] !== $paise) {
            db_update('site_orders', ['amount_paise' => $paise, 'product_title' => 'Wallet top-up'], ['id' => $order['id']]);
            $order['amount_paise'] = $paise;
        }
        return [$order, ''];
    }
    $id = store_id(12);
    db_insert('site_orders', [
        'id' => $id, 'product_id' => WALLET_ITEM, 'product_title' => 'Wallet top-up', 'email' => $email,
        'name' => trim($student['first_name'] . ' ' . $student['last_name']), 'amount_paise' => $paise,
        'status' => 'awaiting_payment', 'utr' => '', 'screenshot' => '', 'ai_verdict' => '', 'ai_notes' => '', 'ai_name' => '',
        'admin_note' => '', 'downloads' => 0, 'created_at' => db_now(),
    ]);
    return [shop_order($id), ''];
}

/* The student pays an order from the wallet: the money is taken and the order unlocked together. Returns [ok, message]. */
function wallet_pay_order($settings, $order) {
    if (!wallet_on($settings)) {
        return [false, 'The wallet is turned off.'];
    }
    if (shop_is_topup_order($order)) {
        return [false, 'A top-up cannot be paid from the wallet itself.'];
    }
    if ($order['status'] !== 'awaiting_payment') {
        return [false, $order['status'] === 'submitted' ? 'You already sent a UTR for this order: we are checking it.'
                                                         : 'This order is ' . strtolower(SHOP_STATUSES[$order['status']]) . '.'];
    }
    wallet_ensure($order['email']);
    $result = db_tx(function ($pdo) use ($order) {
        $balance = (int) db_value('SELECT balance_paise FROM site_wallets WHERE email = ?' . db_for_update($pdo), [$order['email']], $pdo);
        if ($balance < $order['amount_paise']) {
            return [false, 'Your wallet has ' . shop_rupees(max(0, $balance)) . ': add ' . shop_rupees($order['amount_paise'] - max(0, $balance)) . ' to pay ' .
                           shop_rupees($order['amount_paise']) . ' from it.'];
        }
        $done = db_run("UPDATE site_orders SET status = 'approved', pay_method = 'wallet', decided_by = 'wallet', decided_at = ?, admin_note = '' " .
                       "WHERE id = ? AND status = 'awaiting_payment' AND amount_paise = ?", [db_now(), $order['id'], $order['amount_paise']], $pdo)->rowCount();
        if ($done !== 1) {
            return [false, 'This order changed a moment ago. Please look at it again.'];
        }
        wallet_apply($order['email'], -$order['amount_paise'], 'purchase', $order['id'], $order['product_title'], 'student', false, $pdo);
        return [true, ''];
    });
    if (!$result[0]) {
        return $result;
    }
    $order = shop_order($order['id']);
    shop_mail_buyer($settings, $order, 'approved');
    return [true, 'Paid ' . shop_rupees($order['amount_paise']) . ' from your wallet. ' .
                  (shop_is_exam_order($order) ? 'You can start the exam now!' : (shop_unlocks($order) === 'the video course' ? 'Your video course is open: press ▶ to watch it.' : 'Your download is ready!'))];
}

/*
 * The admin adds (+) or takes (−) money: cash paid at the office, a prize, a correction. The wallet may
 * not go below zero this way. Returns a message.
 */
function wallet_adjust($settings, $email, $paise, $note, $by) {
    $email = strtolower(trim((string) $email));
    $student = student_get($email);
    if (!$student) {
        return [false, 'There is no student account with the email ' . $email . '.'];
    }
    if ((int) $paise === 0) {
        return [false, 'Type an amount, for example 100 (add) or -50 (take).'];
    }
    if (abs((int) $paise) > 10000000) {
        return [false, 'That amount is too big.'];
    }
    $kind = $paise > 0 ? (stripos((string) $note, 'bonus') !== false || stripos((string) $note, 'prize') !== false ? 'bonus' : 'adjust') : 'adjust';
    list($ok, $problem, $balance) = wallet_move($email, (int) $paise, $kind, '', trim((string) $note) !== '' ? $note : ($paise > 0 ? 'Added by the school' : 'Taken by the school'), $by);
    if (!$ok) {
        return [false, $problem];
    }
    pay_mail_wallet($settings, $student, (int) $paise, $balance, $note);
    return [true, ($paise > 0 ? 'Added ' . shop_rupees($paise) . ' to ' : 'Took ' . shop_rupees(-$paise) . ' from ') .
                  trim($student['first_name'] . ' ' . $student['last_name']) . '’s wallet. It now has ' . shop_rupees($balance) . '.'];
}

/* ---------------------------------------------------------- order status ---- */

/*
 * Changes an order: only while it still has the status it had when it was read, so it happens once
 * even when two requests try at the same moment. The wallet follows in the same transaction:
 *   a top-up approved               its money is added to the wallet
 *   a top-up no longer approved     its money is taken back (even below zero: it was spent)
 *   paid from the wallet, refunded  the money goes back into the wallet (pay_refund)
 * Returns the order as it is now, or null when it had changed in the meantime.
 */
function pay_set_status($order, $row, $by = 'admin') {
    return db_tx(function ($pdo) use ($order, $row, $by) {
        $row = db_fit('site_orders', $row);
        $set = implode(', ', array_map(function ($c) { return "$c = ?"; }, array_keys($row)));
        $n = db_run("UPDATE site_orders SET $set WHERE id = ? AND status = ?", array_merge(array_values($row), [$order['id'], $order['status']]), $pdo)->rowCount();
        if ($n !== 1) {
            return null;
        }
        $after = array_merge($order, $row);
        pay_wallet_follows($order, $after, $by, $pdo);
        return $after;
    });
}

function pay_wallet_follows($before, $after, $by, $pdo) {
    if (!shop_is_topup_order($after)) {
        return;
    }
    $was = $before['status'] === 'approved';
    $is = $after['status'] === 'approved';
    if (!$was && $is) {
        wallet_apply($after['email'], $after['amount_paise'], 'topup', $after['id'], 'Top-up ' . shop_order_code($after['id']) .
                     ($after['pay_method'] === 'online' ? ' (paid online)' : ' (UPI)'), $by, false, $pdo);
    } elseif ($was && !$is) {
        wallet_apply($after['email'], -$after['amount_paise'], 'reversal', $after['id'], 'Top-up ' . shop_order_code($after['id']) .
                     ($after['status'] === 'refunded' ? ' refunded' : ' was not confirmed'), $by, true, $pdo);
    }
}

/*
 * Gives an approved order's money back: into the buyer's wallet ($to 'wallet'), or to their bank through
 * Razorpay ($to 'bank', for orders paid online). The order is then "Refunded": the download or the
 * exam it paid for is locked. A top-up can only go back to the bank (its money leaves the wallet).
 * Returns [ok, message].
 */
function pay_refund($settings, $order, $to, $note, $by, $reason = 'admin', $auto = false, $message = '') {
    if (!$order || $order['status'] !== 'approved') {
        return [false, 'Only an approved order can be refunded.'];
    }
    $note = form_one_line($note, 300);
    $byWho = $auto ? 'auto' : 'admin';
    if ($to === 'wallet') {
        if (!wallet_on($settings)) {
            return [false, 'Turn the wallet on first (Administrator → Add-ons).'];
        }
        if (shop_is_topup_order($order)) {
            return [false, 'A top-up is money for the wallet already; refund it to the bank instead.'];
        }
        wallet_ensure($order['email']);
        $done = db_tx(function ($pdo) use ($order, $note, $by, $byWho) {
            $row = ['status' => 'refunded', 'refunded_paise' => $order['amount_paise'], 'decided_at' => db_now(), 'decided_by' => $byWho,
                    'admin_note' => $note !== '' ? $note : 'Refunded to your wallet.'];
            $n = db_run("UPDATE site_orders SET status = ?, refunded_paise = ?, decided_at = ?, decided_by = ?, admin_note = ? WHERE id = ? AND status = 'approved'",
                        array_merge(array_values(db_fit('site_orders', $row)), [$order['id']]), $pdo)->rowCount();
            if ($n !== 1) {
                return false;
            }
            wallet_apply($order['email'], $order['amount_paise'], 'refund', $order['id'], 'Refund of ' . $order['product_title'], $by, false, $pdo);
            return true;
        });
        if (!$done) {
            return [false, 'That order changed a moment ago. Please look at it again.'];
        }
        $order = shop_order($order['id']);
        refund_record($order, $reason, $message !== '' ? $message : $note, 'wallet', '', $by, $auto);
        pay_mail_refund($settings, $order, 'wallet');
        return [true, 'Refunded ' . shop_rupees($order['amount_paise']) . ' to ' . $order['name'] . '’s wallet. ' . ucfirst(shop_unlocks($order)) . ' is locked.'];
    }
    if ($order['pay_method'] !== 'online' || $order['gw_payment'] === '') {
        return [false, 'Only an order paid online can be refunded to the bank from here. Pay it back yourself' .
                       (wallet_on($settings) && !shop_is_topup_order($order) ? ', or refund it to the wallet.' : '.')];
    }
    $gateway = pay_via_name($order);
    list($ok, $refundId) = pay_gateway_refund($settings, $order, $order['gw_payment'], $order['gw_link'], $order['amount_paise'], $note);
    if (!$ok) {
        return [false, $refundId];
    }
    $after = pay_set_status($order, ['status' => 'refunded', 'refunded_paise' => $order['amount_paise'], 'decided_at' => db_now(), 'decided_by' => $byWho,
                                     'admin_note' => text_cut(($note !== '' ? $note . ' ' : '') . $gateway . ' refund ' . $refundId . '.', 500)], $by);
    refund_record($after ?: $order, $reason, $message !== '' ? $message : $note, 'bank', $refundId, $by, $auto, $order['gw_via']);
    if (!$after) {
        return [false, $gateway . ' is refunding the money (' . $refundId . '), but the order changed a moment ago. Please look at it again.'];
    }
    pay_mail_refund($settings, $after, 'bank');
    return [true, $gateway . ' is refunding ' . shop_rupees($order['amount_paise']) . ' to ' . $order['name'] . '’s bank account (' . $refundId .
                  '; it takes 5–7 working days).' . (shop_is_topup_order($order) ? ' The money was taken out of their wallet.' : '')];
}

/* Where a refunded order's money went: 'wallet' or 'bank'. */
function pay_refunded_to($order) {
    return db_value("SELECT COUNT(*) FROM site_wallet_tx WHERE ref = ? AND kind = 'refund'", [$order['id']]) ? 'wallet' : 'bank';
}

/* Which ways this order can be paid now: ['wallet' => …, 'online' => … (Razorpay), 'phonepe' => …, 'upi' => …]. */
function pay_methods($settings, $order) {
    $online = gw_on($settings);
    $phonepe = pp_on($settings);
    return [
        'wallet' => wallet_on($settings) && !shop_is_topup_order($order),
        'online' => $online,
        'phonepe' => $phonepe,
        'upi' => shop_can_pay($settings) && !(($online || $phonepe) && ($settings['gw_only'] ?? '0') === '1'),
    ];
}

/* Whether buyers can pay online at all: Razorpay or PhonePe is on and ready. */
function pay_online_on($settings) {
    return gw_on($settings) || pp_on($settings);
}

/* Whether orders can be paid at all: UPI, online, or (for exam fees and items) the wallet. */
function shop_pay_open($settings) {
    return shop_can_pay($settings) || pay_online_on($settings) || wallet_on($settings);
}

/* The gateway an online order was paid (or is being paid) with, in words: "Razorpay", "PhonePe" (or "Instamojo" for an old order). */
function pay_via_name($order) {
    $via = (string) ($order['gw_via'] ?? '');
    return $via === 'phonepe' ? 'PhonePe' : ($via === 'instamojo' ? 'Instamojo' : 'Razorpay');
}

/*
 * A gateway said an order was paid ($paymentId: its payment, $paid: how much, in paise, for the
 * gateway's request $link). The same for Razorpay and PhonePe: the payment must cover the order and
 * may pay for one order only; the order is then unlocked once, and the buyer and the admins are told.
 * When the order was already paid with another payment, this one was paid twice: it is given back
 * (refund-store.php: refund_duplicate). Returns ['paid' | 'error', message].
 */
function pay_online_paid($settings, $order, $via, $link, $paymentId, $paid) {
    $name = $via === 'phonepe' ? 'PhonePe' : 'Razorpay';
    if ($paid < $order['amount_paise']) {
        return ['error', $name . ' says ' . shop_rupees(max(0, $paid)) . ' was paid, but the order is ' . shop_rupees($order['amount_paise']) . '. Please contact us.'];
    }
    $fresh = shop_order($order['id']);
    if (!$fresh) {
        return ['error', 'The order is gone.'];
    }
    $claim = ($via === 'phonepe' ? 'pp:' : 'gw:') . $paymentId;
    if ($fresh['status'] === 'approved' || $fresh['status'] === 'refunded') {
        if ($fresh['gw_payment'] === $paymentId || db_value('SELECT order_id FROM site_payment_claims WHERE claim = ?', [$claim]) === $fresh['id']) {
            return ['paid', 'This order is paid.'];
        }
        return refund_duplicate($settings, $fresh, $via, $link, $paymentId, $paid);
    }
    if (!in_array($fresh['status'], ['awaiting_payment', 'submitted', 'rejected'], true)) {
        return ['error', 'This order is ' . strtolower(SHOP_STATUSES[$fresh['status']]) . '.'];
    }
    if (!shop_claim($claim, $fresh['id'])) {
        return ['error', 'This payment was already used for another order. Please contact us.'];
    }
    $after = pay_set_status($fresh, ['status' => 'approved', 'pay_method' => 'online', 'gw_via' => $via, 'gw_link' => $link, 'gw_payment' => $paymentId,
                                     'decided_by' => 'online', 'decided_at' => db_now(), 'admin_note' => ''], 'online');
    if (!$after) {
        $again = shop_order($order['id']);
        return $again && $again['status'] === 'approved' ? ['paid', 'This order is paid.'] : ['error', 'Please try again in a moment.'];
    }
    shop_mail_buyer($settings, $after, 'approved');
    pay_mail_admin_online($settings, $after);
    if (function_exists('auto_log')) {
        auto_log('paycheck', 'ok', 'Paid online: ' . shop_rupees($after['amount_paise']) . ' for ' . $after['product_title'] . ' (' . shop_order_code($after['id']) . ')',
                 $after['name'] . ' <' . $after['email'] . '>, ' . $name . ' ' . $paymentId);
    }
    if (exam_fee_exam_id($after) && refund_exam_cancelled(exam_fee_exam_id($after))) {     // paid after the exam was cancelled: given back
        refund_cancelled_order($settings, $after);
    }
    return ['paid', shop_is_topup_order($after) ? 'Paid online: ' . shop_rupees($after['amount_paise']) . ' was added to your wallet.'
                    : (shop_is_exam_order($after) ? 'Paid online. You can start the exam now!' : (shop_unlocks($after) === 'the video course' ? 'Paid online. Your video course is open: press ▶ to watch it.' : 'Paid online. Your download is ready!'))];
}

/* Gives (part of) an online payment back to the buyer's bank, through the gateway that took it. Returns [ok, refund id or problem]. */
function pay_gateway_refund($settings, $order, $paymentId, $link, $paise, $note) {
    if (($order['gw_via'] ?? '') === 'phonepe') {
        return pp_refund($settings, $order, $link, $paise);
    }
    return gw_refund($settings, $order, $paise, $note, $paymentId);
}

/* Asks the gateways about orders whose buyer went to pay online but which are not unlocked yet. Returns the number unlocked now. */
function pay_online_sync_open($settings, $max = 10) {
    return gw_sync_open($settings, $max) + pp_sync_open($settings, $max);
}

/* ---------------------------------------------------------- online: Razorpay ---- */

if (!defined('RAZORPAY_URL')) {
    define('RAZORPAY_URL', 'https://api.razorpay.com');   // the tests set a stand-in first
}

/*
 * The Razorpay keys (Admin → Online payment): the Key ID (rzp_test_… for test mode, rzp_live_… for real
 * money) and Key Secret (Razorpay Dashboard → Account & Settings → API Keys), and the webhook secret
 * that signs Razorpay's webhook messages (Dashboard → Webhooks).
 */
function gw_keys($settings) {
    return [
        'id' => trim((string) ($settings['gw_key_id'] ?? '')),
        'secret' => trim((string) ($settings['gw_key_secret'] ?? '')),
        'webhook' => trim((string) ($settings['gw_webhook_secret'] ?? '')),
    ];
}

function gw_valid_key_id($id) {
    return (bool) preg_match('/^rzp_(test|live)_[A-Za-z0-9]{6,40}$/', (string) $id);
}

/* 'test' or 'live' (from the Key ID). */
function gw_mode($settings) {
    return strpos(gw_keys($settings)['id'], 'rzp_live_') === 0 ? 'live' : 'test';
}

/* [ready, why not]: the add-on is on, the keys are set, and the server can call Razorpay. */
function gw_ready($settings) {
    if (!site_addon('gateway', $settings)) {
        return [false, 'Online payment is turned off (Administrator → Add-ons).'];
    }
    $k = gw_keys($settings);
    if (!gw_valid_key_id($k['id']) || $k['secret'] === '') {
        return [false, 'The Razorpay Key ID and Key Secret are not set (Shop → Online payment).'];
    }
    if (!function_exists('curl_init')) {
        return [false, 'This server’s PHP has no curl, which online payment needs (cPanel → Select PHP Version → Extensions).'];
    }
    return [true, ''];
}

function gw_on($settings) {
    return gw_ready($settings)[0];
}

/* One request to Razorpay's API ($body: sent as JSON). Returns [HTTP status (0: not reached), decoded answer, problem]. */
function gw_api($settings, $method, $path, $body = null) {
    $k = gw_keys($settings);
    if ($k['id'] === '' || $k['secret'] === '') {
        return [0, null, 'The Razorpay keys are not set.'];
    }
    if (!function_exists('curl_init')) {
        return [0, null, 'This server’s PHP has no curl.'];
    }
    list($status, $data, , , $curlError) = ai_http($method, RAZORPAY_URL . $path,
        ['Content-Type: application/json', 'Accept: application/json', 'Authorization: Basic ' . base64_encode($k['id'] . ':' . $k['secret'])],
        $body === null ? null : json_encode($body), GW_SECONDS);
    if ($curlError !== '') {
        return [0, null, 'Razorpay could not be reached (' . $curlError . '). Please try again in a minute.'];
    }
    if ($status >= 200 && $status < 300 && is_array($data)) {
        return [$status, $data, ''];
    }
    $said = form_one_line((string) ($data['error']['description'] ?? ''), 300);
    if ($status === 401) {
        return [$status, $data, 'Razorpay did not accept the keys' . ($said !== '' ? ' (' . $said . ')' : '') . '. Check the Key ID and Key Secret.'];
    }
    return [$status, $data, 'Razorpay said: ' . ($said !== '' ? $said : 'error ' . $status) . '.'];
}

/* The admin's "Test the keys": lists one payment link (works in test and live mode, changes nothing). */
function gw_test($settings) {
    $k = gw_keys($settings);
    if (!gw_valid_key_id($k['id'])) {
        return [false, 'The Key ID does not look right: it starts with rzp_test_ or rzp_live_ (Razorpay Dashboard → Account & Settings → API Keys).'];
    }
    if ($k['secret'] === '') {
        return [false, 'Paste the Key Secret too (it is shown once, when the key is made).'];
    }
    list($status, , $error) = gw_api($settings, 'GET', '/v1/payment_links?count=1');
    if ($status === 200) {
        return [true, 'The keys work (' . (gw_mode($settings) === 'live' ? 'LIVE mode: buyers pay real money' : 'TEST mode: no real money moves') . ').'];
    }
    return [false, $error];
}

/* A payment link's id as Razorpay writes it (plink_…). */
function gw_valid_link_id($id) {
    return (bool) preg_match('/^plink_[A-Za-z0-9]{6,40}$/', (string) $id);
}

function gw_valid_payment_id($id) {
    return (bool) preg_match('/^pay_[A-Za-z0-9]{6,40}$/', (string) $id);
}

/* The reference Razorpay keeps with a payment link: the order's id and a few letters (each link has its own). */
function gw_reference($order) {
    return $order['id'] . '-' . store_id(3);
}

/* The order a payment link's reference belongs to (its first 24 letters), or null. */
function gw_order_of_reference($ref) {
    return preg_match('/^([a-f0-9]{24})-[a-f0-9]{1,12}$/', (string) $ref, $m) ? shop_order($m[1]) : null;
}

/*
 * The Razorpay page where the buyer pays this order. A link made before is used again while it is
 * open, for the same amount, and has some time left; otherwise it is closed and a new one is made.
 * Returns [url, problem]; url 'paid' when the old link turns out to be paid already (the order is
 * unlocked then).
 */
function gw_link_for($settings, $order) {
    list($ok, $why) = gw_ready($settings);
    if (!$ok) {
        return ['', $why];
    }
    if ($order['status'] !== 'awaiting_payment') {
        return ['', 'This order is ' . strtolower(SHOP_STATUSES[$order['status']]) . '.'];
    }
    if ($order['gw_link'] !== '' && $order['gw_via'] === 'razorpay' && gw_valid_link_id($order['gw_link'])) {
        list($status, $link) = gw_api($settings, 'GET', '/v1/payment_links/' . rawurlencode($order['gw_link']));
        if ($status === 200) {
            $state = (string) ($link['status'] ?? '');
            if ($state === 'paid' || $state === 'partially_paid') {
                list($result) = gw_check_link($settings, $order, $order['gw_link']);
                if ($result === 'paid') {
                    return ['paid', ''];
                }
            }
            $expires = (int) ($link['expire_by'] ?? 0);
            if ($state === 'created' && (int) ($link['amount'] ?? 0) === $order['amount_paise'] && ($expires === 0 || $expires > time() + 900)
                && preg_match('#^https://#', (string) ($link['short_url'] ?? ''))) {
                return [(string) $link['short_url'], ''];
            }
            if ($state === 'created') {
                gw_api($settings, 'POST', '/v1/payment_links/' . rawurlencode($order['gw_link']) . '/cancel', new stdClass());   // the old amount, or almost out of time
            }
        }
    }
    $student = student_get($order['email']);
    $phone = preg_replace('/[^\d]/', '', (string) ($student['phone'] ?? ''));
    $phone = strlen($phone) === 10 ? '+91' . $phone : (strlen($phone) >= 11 && strlen($phone) <= 15 ? '+' . $phone : '');
    $customer = ['name' => text_cut($order['name'] !== '' ? $order['name'] : 'Student', 100), 'email' => $order['email']];
    if ($phone !== '') {
        $customer['contact'] = $phone;
    }
    $expires = time() + GW_LINK_SECONDS;
    $body = [
        'amount' => $order['amount_paise'], 'currency' => 'INR', 'accept_partial' => false,
        'reference_id' => gw_reference($order),
        'description' => text_cut($order['product_title'] . ' – order ' . shop_order_code($order['id']), 2000),
        'customer' => $customer,
        'notify' => ['sms' => false, 'email' => false],
        'reminder_enable' => false,
        'notes' => ['order' => shop_order_code($order['id']), 'website' => form_site_host()[1]],
        'callback_url' => shop_site_url('order.php?id=' . $order['id']),
        'callback_method' => 'get',
        'expire_by' => $expires,
    ];
    list($status, $link, $error) = gw_api($settings, 'POST', '/v1/payment_links', $body);
    if ($status !== 200 || !gw_valid_link_id($link['id'] ?? '') || !preg_match('#^https://#', (string) ($link['short_url'] ?? ''))) {
        return ['', 'Online payment could not be started. ' . ($error !== '' ? $error : 'Razorpay gave no payment page.')];
    }
    db_update('site_orders', ['gw_via' => 'razorpay', 'gw_link' => (string) $link['id'], 'gw_url' => text_cut((string) $link['short_url'], 255), 'gw_until' => $expires],
              ['id' => $order['id']]);
    return [(string) $link['short_url'], ''];
}

/*
 * The signature Razorpay adds when it sends the buyer back (razorpay_signature): HMAC-SHA256 of
 * "link id|reference|status|payment id" with the Key Secret. True or false; null when there is none.
 * Only a hint: the order is unlocked by what Razorpay's API says (gw_check_link).
 */
function gw_callback_signature_ok($settings, $q) {
    $sig = (string) ($q['razorpay_signature'] ?? '');
    $secret = gw_keys($settings)['secret'];
    if ($sig === '' || $secret === '') {
        return null;
    }
    $text = implode('|', [(string) ($q['razorpay_payment_link_id'] ?? ''), (string) ($q['razorpay_payment_link_reference_id'] ?? ''),
                          (string) ($q['razorpay_payment_link_status'] ?? ''), (string) ($q['razorpay_payment_id'] ?? '')]);
    return hash_equals(hash_hmac('sha256', $text, $secret), $sig);
}

/* The ways to pay that are open, in words for the shop's pages. */
function pay_ways_text($settings) {
    $m = pay_methods($settings, ['product_id' => '']);
    $ways = [];
    if ($m['online'] || $m['phonepe']) {
        $ways[] = $m['phonepe'] && !$m['online'] ? 'online with PhonePe (UPI, card or net banking)' : 'online (UPI, card or net banking)';
    }
    if ($m['wallet']) {
        $ways[] = 'from your wallet';
    }
    if ($m['upi']) {
        $ways[] = $m['online'] || $m['phonepe'] ? 'by scanning our UPI QR code' : 'with any UPI app (Google Pay, PhonePe, Paytm, BHIM…) by scanning our QR code';
    }
    if (!$ways) {
        return '';
    }
    $last = array_pop($ways);
    return 'Pay ' . ($ways ? implode(', ', $ways) . ' or ' : '') . $last;
}

/*
 * Asks Razorpay whether the order's payment link ($linkId: the one the buyer came back from or the
 * webhook named; else the order's own) was paid, and unlocks the order when it was. The link must
 * belong to this order (its reference starts with the order's id) and be paid in full, in rupees.
 * Returns ['paid' | 'open' | 'error', message].
 */
function gw_check_link($settings, $order, $linkId = '') {
    $linkId = $linkId !== '' ? $linkId : ($order['gw_via'] === 'razorpay' ? $order['gw_link'] : '');
    if (!gw_valid_link_id($linkId)) {
        return ['error', 'No online payment was started for this order.'];
    }
    if (in_array($order['status'], ['approved', 'refunded'], true) && $order['pay_method'] === 'online' && $order['gw_link'] === $linkId) {
        return ['paid', 'This order is paid.'];
    }
    list($status, $link, $error) = gw_api($settings, 'GET', '/v1/payment_links/' . rawurlencode($linkId));
    if ($status !== 200) {
        return ['error', $error];
    }
    if (strpos((string) ($link['reference_id'] ?? ''), $order['id'] . '-') !== 0) {
        return ['error', 'That payment is not for this order.'];
    }
    $state = (string) ($link['status'] ?? '');
    if ($state !== 'paid') {
        if (in_array($order['status'], ['approved', 'refunded'], true)) {
            return ['paid', 'This order is paid.'];
        }
        return ['open', ['created' => 'The online payment is not finished yet.', 'partially_paid' => 'Only part of the amount was paid online. Please contact us.',
                         'expired' => 'The online payment page expired before it was paid.', 'cancelled' => 'That online payment was closed.'][$state]
                        ?? 'The online payment is not finished yet.'];
    }
    if (strtoupper((string) ($link['currency'] ?? 'INR')) !== 'INR') {
        return ['error', 'That payment was not in rupees. Please contact us.'];
    }
    $paymentId = '';
    foreach ((array) ($link['payments'] ?? []) as $p) {
        if (is_array($p) && ($p['status'] ?? '') === 'captured' && gw_valid_payment_id($p['payment_id'] ?? '')) {
            $paymentId = (string) $p['payment_id'];
        }
    }
    if ($paymentId === '') {
        return ['open', 'Razorpay has not finished the payment yet. Please check again in a minute.'];
    }
    return pay_online_paid($settings, $order, 'razorpay', $linkId, $paymentId, (int) ($link['amount_paid'] ?? 0));
}

/*
 * A message from Razorpay (payment-webhook.php). With the webhook secret set, its signature
 * (X-Razorpay-Signature: HMAC-SHA256 of the body) must match; either way the payment link it names is
 * then checked with Razorpay's API before anything is unlocked. Returns [HTTP status, text].
 */
function gw_webhook($settings, $raw, $signature) {
    if (!gw_on($settings)) {
        return [503, 'Online payment is turned off.'];
    }
    $secret = gw_keys($settings)['webhook'];
    if ($secret !== '' && !hash_equals(hash_hmac('sha256', (string) $raw, $secret), (string) $signature)) {
        return [400, 'The signature does not match the webhook secret.'];
    }
    $data = json_decode((string) $raw, true);
    if (!is_array($data)) {
        return [400, 'Not JSON.'];
    }
    $event = form_one_line($data['event'] ?? '', 60);
    $link = $data['payload']['payment_link']['entity'] ?? null;
    if (strpos($event, 'payment_link.') !== 0 || !is_array($link)) {
        return [200, 'Nothing to do for ' . ($event !== '' ? $event : 'this event') . '.'];
    }
    $order = gw_order_of_reference($link['reference_id'] ?? '');
    if (!$order) {
        return [200, 'Not an order of this website.'];
    }
    list($state, $message) = gw_check_link($settings, $order, (string) ($link['id'] ?? ''));
    return [200, $state . ': ' . $message];
}

/* Refunds (part of) an online payment to the buyer's bank. Returns [ok, refund id or problem]. */
function gw_refund($settings, $order, $paise, $note, $paymentId = null) {
    if (!gw_on($settings)) {
        return [false, gw_ready($settings)[1]];
    }
    $paymentId = (string) ($paymentId ?? $order['gw_payment']);
    if (!gw_valid_payment_id($paymentId)) {
        return [false, 'There is no Razorpay payment to refund.'];
    }
    list($status, $data, $error) = gw_api($settings, 'POST', '/v1/payments/' . rawurlencode($paymentId) . '/refund',
                                          ['amount' => (int) $paise, 'notes' => ['order' => shop_order_code($order['id']), 'reason' => text_cut((string) $note, 200)]]);
    if ($status !== 200 || empty($data['id'])) {
        return [false, 'The refund was not made. ' . $error];
    }
    return [true, form_one_line($data['id'], 40)];
}

/* How a Razorpay refund is going: 'pending', 'done' or 'failed' ('' when Razorpay could not say). */
function gw_refund_state($settings, $refundId) {
    if (!gw_on($settings) || !preg_match('/^rfnd_[A-Za-z0-9]{4,40}$/', (string) $refundId)) {
        return '';
    }
    list($status, $data) = gw_api($settings, 'GET', '/v1/refunds/' . rawurlencode($refundId));
    if ($status !== 200 || !is_array($data)) {
        return '';
    }
    $state = strtolower((string) ($data['status'] ?? ''));
    return $state === 'processed' ? 'done' : ($state === 'failed' ? 'failed' : 'pending');
}

/*
 * Orders whose buyer went to pay online in the last 3 days but which are not unlocked yet: asks
 * Razorpay about each (the AI automation does this every few minutes, in case the buyer closed the
 * page before coming back and no webhook came). Returns the number unlocked now.
 */
function gw_sync_open($settings, $max = 10) {
    if (!gw_on($settings)) {
        return 0;
    }
    $rows = db_all("SELECT * FROM site_orders WHERE status IN ('awaiting_payment', 'submitted') AND gw_link <> '' AND gw_via = 'razorpay' AND gw_until > ? " .
                   'ORDER BY created_at DESC LIMIT ' . (int) $max, [time() - 86400]);
    $paid = 0;
    foreach ($rows as $r) {
        list($state) = gw_check_link($settings, shop_order_from_row($r));
        $paid += $state === 'paid' ? 1 : 0;
    }
    return $paid;
}

/* ------------------------------------------------------------------ emails ---- */

/* The admins hear of each online payment (as for payments the AI approves), when they want to. */
function pay_mail_admin_online($settings, $order) {
    $to = shop_admin_emails($settings);
    if ($to === '' || ($settings['gw_mail'] ?? '1') === '0') {
        return false;
    }
    $amount = shop_rupees($order['amount_paise']);
    $code = shop_order_code($order['id']);
    $via = pay_via_name($order);
    $test = $order['gw_via'] === 'phonepe' ? pp_mode($settings) === 'test' : gw_mode($settings) === 'test';
    $body = "PAID ONLINE ($via" . ($test ? ', TEST mode: no real money' : '') . ")\n" .
            "{$order['name']} <{$order['email']}> paid $amount for “{$order['product_title']}”.\n" .
            (shop_is_topup_order($order) ? "The money was added to their wallet.\n\n" : ucfirst(shop_unlocks($order)) . " was unlocked.\n\n") .
            "Order:      $code\n" .
            str_pad($via . ':', 12) . ($order['gw_payment'] !== '' ? $order['gw_payment'] : $order['gw_link']) . "\n" .
            "Paid at:    {$order['decided_at']}\n\n" .
            "Open the order: " . shop_site_url('admin.php?view=shop&order=' . $order['id'] . '#orders') . "\n";
    return form_mail($settings, $to, "[Student Cart Online] 💳 Paid online: $amount for {$order['product_title']} ($code)", $body);
}

/* The buyer hears that an order's money was given back. */
function pay_mail_refund($settings, $order, $to) {
    $hello = 'Dear ' . ($order['name'] !== '' ? $order['name'] : 'student') . ",\n\n";
    $amount = shop_rupees($order['refunded_paise'] ?: $order['amount_paise']);
    $body = $hello . "We gave back $amount for “{$order['product_title']}” (order " . shop_order_code($order['id']) . ").\n" .
            ($to === 'wallet' ? "The money is in your wallet now: use it for exam fees and the shop (My account → Wallet).\n"
                              : ($to === 'hand' ? "We paid it back to you directly.\n"
                                                : pay_via_name($order) . " is sending it back to the account you paid from; banks take 5–7 working days.\n")) .
            ($order['admin_note'] !== '' ? "\nNote from us: {$order['admin_note']}\n" : '') .
            "\nYour order: " . shop_site_url('order.php?id=' . $order['id']) . "\n\nStudent Cart Online\n";
    $replyTo = filter_var(trim(explode(',', (string) ($settings['to'] ?? ''))[0]), FILTER_VALIDATE_EMAIL) ?: '';
    return form_mail($settings, $order['email'], "Refund of $amount – order " . shop_order_code($order['id']), $body, $replyTo);
}

/* The student hears that the school added or took money. */
function pay_mail_wallet($settings, $student, $paise, $balance, $note) {
    $hello = 'Dear ' . ($student['first_name'] !== '' ? $student['first_name'] : 'student') . ",\n\n";
    $body = $hello . ($paise > 0 ? 'We added ' . shop_rupees($paise) . ' to your Student Cart Online wallet.'
                                 : 'We took ' . shop_rupees(-$paise) . ' from your Student Cart Online wallet.') . "\n" .
            (trim((string) $note) !== '' ? 'Note: ' . form_one_line($note, 300) . "\n" : '') .
            "Your wallet now has " . shop_rupees($balance) . ".\n\nSee it in My account → Wallet: " . shop_site_url('student.php#wallet') . "\n\nStudent Cart Online\n";
    return form_mail($settings, $student['email'], ($paise > 0 ? shop_rupees($paise) . ' was added to your wallet' : 'Your wallet was changed'), $body);
}

require_once __DIR__ . '/phonepe-store.php';   // PhonePe, the second online payment gateway
require_once __DIR__ . '/refund-store.php';    // refunds and the automatic transaction check
