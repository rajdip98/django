<?php
/*
 * Teacher earnings and their wallet (an add-on, on by itself).
 *   - When a student pays the fee for an exam a teacher made, the teacher's share (30% by default,
 *     Admin → Teacher earnings) goes into the teacher's wallet by itself (site_earnings, kind 'earn').
 *     A fee given back later (refunded, or not approved after all) takes the share back (kind 'back').
 *     Exams of the main admin earn nothing for anyone. Fees paid before the add-on started do not count.
 *   - The teacher sees what they earned today, this month and in all, day by day and exam by exam.
 *   - Payouts: the teacher saves where to send the money (a UPI ID or a bank account) and asks for it.
 *     The amount is held at once. The admin approves it (it leaves the wallet) and sends the money by UPI
 *     or bank transfer, then marks it paid with the UTR; or refuses it (the money goes back to the wallet).
 * Used by admin.php (admin-earn.php), tick.php and cron.php. Not a page of its own.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/school-store.php';     // exam-store.php, staff_get(), staff_all(), contact-storage.php
require_once __DIR__ . '/shop-store.php';       // shop_rupees(), shop_valid_upi_id(), the orders
require_once __DIR__ . '/security-store.php';   // sec_limited(), sec_log(), sec_who()

const EARN_PERCENT_DEFAULT = 30;
const EARN_MIN_RUPEES_DEFAULT = 100;
const PAYOUT_STATUSES = ['requested' => 'Waiting for the admin', 'approved' => 'Approved – money being sent', 'paid' => 'Paid',
                         'rejected' => 'Not approved', 'cancelled' => 'Cancelled'];
const PAYOUT_STATUS_CLASSES = ['requested' => 'tag-orange', 'approved' => '', 'paid' => 'tag-green', 'rejected' => 'tag-red', 'cancelled' => ''];
const PAYOUT_HOLDS = ['requested', 'approved', 'paid'];    // payouts that take money out of the wallet

function earn_on($settings) {
    return site_addon('earnings', $settings);
}

/* The teacher's share of each exam fee, in percent (0–100). */
function earn_percent($settings) {
    $v = $settings['teacher_share'] ?? '';
    return is_numeric($v) ? max(0, min(100, (int) $v)) : EARN_PERCENT_DEFAULT;
}

/* The smallest payout a teacher may ask for, in paise. */
function earn_min_paise($settings) {
    $v = $settings['payout_min'] ?? '';
    return (is_numeric($v) ? max(1, (int) $v) : EARN_MIN_RUPEES_DEFAULT) * 100;
}

/* "₹49.50", "−₹12" */
function earn_money($paise) {
    $paise = (int) $paise;
    return ($paise < 0 ? '−' : '') . shop_rupees(abs($paise));
}

/* When the earnings started: fees paid from then on count (kept in site_meta the first time it is asked). */
function earn_since() {
    $since = db_meta('earn_since');
    if ($since === null || !preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $since)) {
        $since = db_now();
        db_meta_set('earn_since', $since);
    }
    return $since;
}

/*
 * Brings every teacher's wallet up to date with the exam fees: a share for each fee approved since the earnings
 * started, and the share taken back for a fee given back since. Each order counts once (site_earnings' key),
 * so it is safe to run from several places at once. Returns how many rows were added.
 */
function earn_sync($settings) {
    if (!earn_on($settings)) {
        return 0;
    }
    $since = earn_since();
    $percent = earn_percent($settings);
    $added = 0;
    $owners = [];
    foreach (db_all('SELECT id, owner FROM site_exams') as $e) {
        $owners[(int) $e['id']] = strtolower((string) $e['owner']);
    }
    $orders = db_all("SELECT o.id, o.product_id, o.email, o.name, o.amount_paise, o.decided_at, o.created_at FROM site_orders o " .
                     "WHERE o.status = 'approved' AND o.product_id LIKE 'exam:%' AND COALESCE(o.decided_at, o.created_at) >= ? " .
                     "AND NOT EXISTS (SELECT 1 FROM site_earnings e WHERE e.order_id = o.id AND e.kind = 'earn')", [$since]);
    foreach ($orders as $o) {
        $examId = exam_fee_exam_id($o);
        if ($examId <= 0) {
            continue;
        }
        $owner = $owners[$examId] ?? '';
        $pct = $owner === '' ? 0 : $percent;          // the main admin's exams: kept, so the order is not looked at again
        $added += earn_insert(['order_id' => $o['id'], 'kind' => 'earn', 'email' => $owner, 'exam_id' => $examId,
                               'student' => strtolower((string) $o['email']), 'student_name' => text_cut((string) $o['name'], 200),
                               'paid_paise' => (int) $o['amount_paise'], 'percent' => $pct,
                               'share_paise' => (int) floor((int) $o['amount_paise'] * $pct / 100),
                               'earned_at' => (string) ($o['decided_at'] ?: $o['created_at']), 'created_at' => db_now()]);
    }
    // Fees given back (or not approved after all) since the share was counted: the share goes back.
    $back = db_all("SELECT e.*, o.status AS order_status, o.decided_at AS order_decided FROM site_earnings e JOIN site_orders o ON o.id = e.order_id " .
                   "WHERE e.kind = 'earn' AND e.share_paise > 0 AND o.status IN ('refunded', 'rejected') " .
                   "AND NOT EXISTS (SELECT 1 FROM site_earnings b WHERE b.order_id = e.order_id AND b.kind = 'back')");
    foreach ($back as $e) {
        $added += earn_insert(['order_id' => $e['order_id'], 'kind' => 'back', 'email' => $e['email'], 'exam_id' => (int) $e['exam_id'],
                               'student' => $e['student'], 'student_name' => (string) $e['student_name'], 'paid_paise' => -(int) $e['paid_paise'],
                               'percent' => (int) $e['percent'], 'share_paise' => -(int) $e['share_paise'],
                               'earned_at' => (string) ($e['order_decided'] ?: db_now()), 'created_at' => db_now()]);
    }
    return $added;
}

function earn_insert($row) {
    try {
        db_insert('site_earnings', $row);
        return 1;
    } catch (PDOException $e) {
        if (db_is_duplicate($e)) {
            return 0;                                 // counted by another request at the same moment
        }
        throw $e;
    }
}

/* earn_sync() that never stops the page it runs in. */
function earn_sync_quietly($settings) {
    try {
        return earn_sync($settings);
    } catch (DbUnavailable | PDOException $e) {
        return 0;
    }
}

/* A teacher's money: earned (in all, today, this month), held by payouts, paid, and what is in the wallet now. */
function earn_totals($email) {
    $email = strtolower((string) $email);
    $today = date('Y-m-d');
    $month = date('Y-m');
    $t = ['earned' => 0, 'today' => 0, 'month' => 0, 'students_today' => 0, 'requested' => 0, 'approved' => 0, 'paid' => 0, 'balance' => 0];
    foreach (db_all('SELECT kind, share_paise, earned_at FROM site_earnings WHERE email = ?', [$email]) as $r) {
        $share = (int) $r['share_paise'];
        $t['earned'] += $share;
        if (substr((string) $r['earned_at'], 0, 10) === $today) {
            $t['today'] += $share;
            $t['students_today'] += $r['kind'] === 'earn' ? 1 : -1;
        }
        if (substr((string) $r['earned_at'], 0, 7) === $month) {
            $t['month'] += $share;
        }
    }
    foreach (db_all('SELECT status, SUM(amount_paise) AS n FROM site_payouts WHERE email = ? GROUP BY status', [$email]) as $r) {
        if (isset($t[$r['status']])) {
            $t[$r['status']] = (int) $r['n'];
        }
    }
    $t['students_today'] = max(0, $t['students_today']);
    $t['balance'] = $t['earned'] - $t['requested'] - $t['approved'] - $t['paid'];
    return $t;
}

/* What a teacher earned each day of the last $days days, oldest first: [['2026-12-01', paise, fees], …]. */
function earn_daily($email, $days = 30) {
    $from = date('Y-m-d', strtotime('-' . ($days - 1) . ' days'));
    $out = [];
    for ($i = $days - 1; $i >= 0; $i--) {
        $out[date('Y-m-d', strtotime("-$i days"))] = [0, 0];
    }
    foreach (db_all('SELECT kind, share_paise, earned_at FROM site_earnings WHERE email = ? AND earned_at >= ?',
                    [strtolower((string) $email), $from . ' 00:00:00']) as $r) {
        $d = substr((string) $r['earned_at'], 0, 10);
        if (isset($out[$d])) {
            $out[$d][0] += (int) $r['share_paise'];
            $out[$d][1] += $r['kind'] === 'earn' ? 1 : -1;
        }
    }
    $list = [];
    foreach ($out as $d => $v) {
        $list[] = [$d, $v[0], max(0, $v[1])];
    }
    return $list;
}

/* A teacher's earnings exam by exam: [['exam_id', 'title', 'fees' (paid attempts), 'paid' (paise), 'share' (paise)], …]. */
function earn_by_exam($email) {
    $rows = [];
    foreach (db_all('SELECT exam_id, kind, paid_paise, share_paise FROM site_earnings WHERE email = ?', [strtolower((string) $email)]) as $r) {
        $id = (int) $r['exam_id'];
        $rows[$id] = $rows[$id] ?? ['exam_id' => $id, 'title' => '', 'fees' => 0, 'paid' => 0, 'share' => 0];
        $rows[$id]['fees'] += $r['kind'] === 'earn' ? 1 : -1;
        $rows[$id]['paid'] += (int) $r['paid_paise'];
        $rows[$id]['share'] += (int) $r['share_paise'];
    }
    foreach ($rows as $id => $r) {
        $e = db_one('SELECT title FROM site_exams WHERE id = ?', [$id]);
        $rows[$id]['title'] = $e ? $e['title'] : 'Exam #' . $id . ' (deleted)';
    }
    usort($rows, function ($a, $b) { return $b['share'] <=> $a['share']; });
    return $rows;
}

/* A teacher's latest earnings (newest first), with the exam's title. */
function earn_recent($email, $limit = 50) {
    $titles = [];
    $out = [];
    foreach (db_all('SELECT * FROM site_earnings WHERE email = ? ORDER BY earned_at DESC, created_at DESC LIMIT ' . (int) $limit,
                    [strtolower((string) $email)]) as $r) {
        $id = (int) $r['exam_id'];
        if (!isset($titles[$id])) {
            $e = db_one('SELECT title FROM site_exams WHERE id = ?', [$id]);
            $titles[$id] = $e ? $e['title'] : 'Exam #' . $id;
        }
        $out[] = $r + ['title' => $titles[$id]];
    }
    return $out;
}

/* For the admin: every teacher with earnings or payouts, with their totals. */
function earn_teachers() {
    $emails = [];
    foreach (db_all("SELECT DISTINCT email FROM site_earnings WHERE email <> ''") as $r) {
        $emails[strtolower($r['email'])] = true;
    }
    foreach (db_all('SELECT DISTINCT email FROM site_payouts') as $r) {
        $emails[strtolower($r['email'])] = true;
    }
    foreach (staff_all() as $s) {
        if ($s['role'] !== 'admin') {
            $emails[strtolower($s['email'])] = true;
        }
    }
    $out = [];
    foreach (array_keys($emails) as $email) {
        $s = staff_get($email);
        $out[] = ['email' => $email, 'name' => $s ? $s['name'] : $email . ' (no longer a teacher)'] + earn_totals($email);
    }
    usort($out, function ($a, $b) { return [$b['balance'], $b['earned']] <=> [$a['balance'], $a['earned']]; });
    return $out;
}

/* For the admin: the exam fees of the last $days days and the teachers' part of them (paise), and the fees counted in all. */
function earn_site_summary($days = 30) {
    $from = db_now(strtotime('-' . $days . ' days'));
    $r = db_one('SELECT COALESCE(SUM(paid_paise), 0) AS paid, COALESCE(SUM(share_paise), 0) AS share FROM site_earnings WHERE earned_at >= ?', [$from]);
    return ['paid' => (int) $r['paid'], 'share' => (int) $r['share']];
}

/* ------------------------------------------------------------------ where the money goes ---- */

/* A teacher's payout details from their staff row. */
function payout_details($staff) {
    return ['upi' => (string) ($staff['payout_upi'] ?? ''), 'name' => (string) ($staff['payout_name'] ?? ''),
            'account' => (string) ($staff['payout_account'] ?? ''), 'ifsc' => (string) ($staff['payout_ifsc'] ?? ''),
            'bank' => (string) ($staff['payout_bank'] ?? '')];
}

/* The staff row read straight from the database (with the payout columns). */
function payout_staff_row($email) {
    return db_one('SELECT * FROM site_staff WHERE email = ?', [strtolower((string) $email)]);
}

/* Saves where a teacher's payouts go. Returns '' or what is wrong. */
function payout_details_save($email, $f) {
    $upi = trim((string) ($f['upi'] ?? ''));
    $name = form_one_line($f['name'] ?? '', 150);
    $account = preg_replace('/\s+/', '', (string) ($f['account'] ?? ''));
    $ifsc = strtoupper(preg_replace('/\s+/', '', (string) ($f['ifsc'] ?? '')));
    $bank = form_one_line($f['bank'] ?? '', 100);
    if ($upi !== '' && !shop_valid_upi_id($upi)) {
        return 'That UPI ID does not look right. It looks like name@okaxis or 98xxxxxx@ybl.';
    }
    $anyBank = $account !== '' || $ifsc !== '' || $bank !== '';
    if ($anyBank) {
        if (!preg_match('/^\d{6,20}$/', $account)) {
            return 'The bank account number should be 6 to 20 digits.';
        }
        if (!preg_match('/^[A-Z]{4}0[A-Z0-9]{6}$/', $ifsc)) {
            return 'The IFSC code should be 11 letters and numbers, like SBIN0001234.';
        }
        if ($name === '') {
            return 'Please type the name on the bank account.';
        }
    }
    if ($upi === '' && !$anyBank) {
        return 'Please type a UPI ID, or a bank account, for your payouts.';
    }
    db_update('site_staff', ['payout_upi' => $upi, 'payout_name' => $name, 'payout_account' => $account, 'payout_ifsc' => $ifsc,
                             'payout_bank' => $bank], ['email' => strtolower((string) $email)]);
    return '';
}

/* "1234" from "0000123456781234" */
function payout_mask_account($number) {
    $number = (string) $number;
    return $number === '' ? '' : str_repeat('•', max(0, min(8, strlen($number) - 4))) . substr($number, -4);
}

/* Where a payout goes, in words (the whole account number only when $full). */
function payout_to_text($p, $full = false) {
    if ($p['method'] === 'upi') {
        return 'UPI: ' . $p['upi'];
    }
    return 'Bank: ' . $p['account_name'] . ', account ' . ($full ? $p['account_number'] : payout_mask_account($p['account_number'])) .
           ', IFSC ' . $p['ifsc'] . ($p['bank'] !== '' ? ' (' . $p['bank'] . ')' : '');
}

/* The upi://pay link that opens a UPI app on the admin's phone with the teacher's UPI ID and the amount filled in. */
function payout_upi_link($p, $name) {
    if ($p['method'] !== 'upi' || $p['upi'] === '') {
        return '';
    }
    return 'upi://pay?' . http_build_query(['pa' => $p['upi'], 'pn' => form_one_line($name, 60) ?: 'Teacher',
        'am' => number_format($p['amount_paise'] / 100, 2, '.', ''), 'cu' => 'INR', 'tn' => 'Payout ' . strtoupper(substr($p['id'], 0, 8))],
        '', '&', PHP_QUERY_RFC3986);
}

/* ------------------------------------------------------------------ payouts ---- */

function payout_get($id) {
    return is_scalar($id) && preg_match('/^[a-f0-9]{24}$/', (string) $id) ? db_one('SELECT * FROM site_payouts WHERE id = ?', [(string) $id]) : null;
}

function payouts_for($email, $limit = 50) {
    return db_all('SELECT * FROM site_payouts WHERE email = ? ORDER BY requested_at DESC LIMIT ' . (int) $limit, [strtolower((string) $email)]);
}

/* For the admin: payouts waiting for them (asked for, or approved and not paid yet), oldest first, then the others. */
function payouts_all($limit = 200) {
    return db_all("SELECT * FROM site_payouts ORDER BY CASE status WHEN 'requested' THEN 0 WHEN 'approved' THEN 1 ELSE 2 END, requested_at DESC LIMIT " . (int) $limit);
}

function payouts_waiting_count() {
    try {
        return (int) db_value("SELECT COUNT(*) FROM site_payouts WHERE status IN ('requested', 'approved')");
    } catch (DbUnavailable | PDOException $e) {
        return 0;
    }
}

/* The admin's address for payout requests: the website's form address. */
function payout_admin_email($settings) {
    $to = trim((string) ($settings['to'] ?? ''));
    return filter_var($to, FILTER_VALIDATE_EMAIL) ? $to : '';
}

/* A teacher asks for a payout of $amountText rupees, by 'upi' or 'bank'. Returns [payout id, ''] or [null, what is wrong]. */
function payout_ask($settings, $staff, $amountText, $method, $note) {
    $email = strtolower((string) ($staff['email'] ?? ''));
    if ($email === '' || !earn_on($settings)) {
        return [null, 'Teacher earnings are turned off.'];
    }
    $amount = shop_paise_from($amountText);
    if ($amount === null || $amount <= 0) {
        return [null, 'Please type the amount in rupees, like 500.'];
    }
    $min = earn_min_paise($settings);
    if ($amount < $min) {
        return [null, 'The smallest payout is ' . shop_rupees($min) . '.'];
    }
    $row = payout_staff_row($email);
    $d = payout_details($row ?: []);
    if (!in_array($method, ['upi', 'bank'], true)) {
        return [null, 'Please choose UPI or bank transfer.'];
    }
    if ($method === 'upi' && $d['upi'] === '') {
        return [null, 'Please save your UPI ID first (Where to send your money).'];
    }
    if ($method === 'bank' && $d['account'] === '') {
        return [null, 'Please save your bank account first (Where to send your money).'];
    }
    if (sec_limited('payout_ask|' . $email, 10)) {
        return [null, 'Too many payout requests in the last hour. Please wait a while.'];
    }
    $id = store_id(12);
    $problem = db_tx(function ($pdo) use ($email, $amount, $method, $d, $note, $id) {
        db_one('SELECT email FROM site_staff WHERE email = ?' . db_for_update($pdo), [$email], $pdo);   // one request at a time per teacher
        if ((int) db_value("SELECT COUNT(*) FROM site_payouts WHERE email = ? AND status = 'requested'", [$email], $pdo) > 0) {
            return 'You have a payout waiting for the admin already. Please wait for it, or cancel it first.';
        }
        $t = earn_totals($email);
        if ($amount > $t['balance']) {
            return 'Your wallet has ' . earn_money($t['balance']) . '. You cannot ask for more than that.';
        }
        db_insert('site_payouts', ['id' => $id, 'email' => $email, 'amount_paise' => $amount, 'method' => $method,
            'upi' => $method === 'upi' ? $d['upi'] : '', 'account_name' => $method === 'bank' ? $d['name'] : '',
            'account_number' => $method === 'bank' ? $d['account'] : '', 'ifsc' => $method === 'bank' ? $d['ifsc'] : '',
            'bank' => $method === 'bank' ? $d['bank'] : '', 'status' => 'requested', 'note' => text_cut(form_one_line($note, 300), 300),
            'admin_note' => '', 'reference' => '', 'requested_at' => db_now(), 'decided_at' => null, 'decided_by' => '', 'paid_at' => null], $pdo);
        return '';
    });
    if ($problem !== '') {
        return [null, $problem];
    }
    sec_log(sec_who($staff), 'payout_ask', true, 'Asked for ' . shop_rupees($amount) . ' by ' . $method);
    $to = payout_admin_email($settings);
    if ($to !== '') {
        list($site) = form_site_host();
        $p = payout_get($id);
        form_mail($settings, $to, 'Payout request: ' . shop_rupees($amount) . ' for ' . form_one_line($staff['name'], 80),
            $staff['name'] . ' (' . $email . ') asks for a payout of ' . shop_rupees($amount) . " from their wallet on $site.\n\n" .
            'Send it to: ' . payout_to_text($p) . "\n" . ($p['note'] !== '' ? 'They wrote: ' . $p['note'] . "\n" : '') .
            "\nApprove or refuse it in the admin: Teacher earnings → Payouts.\n");
    }
    return [$id, ''];
}

/* A teacher cancels their own payout while it waits for the admin: the money goes back to the wallet. */
function payout_cancel($staff, $id) {
    $p = payout_get($id);
    if (!$p || $p['email'] !== strtolower((string) ($staff['email'] ?? '')) || $p['status'] !== 'requested') {
        return 'That payout can no longer be cancelled.';
    }
    db_run("UPDATE site_payouts SET status = 'cancelled', decided_at = ?, decided_by = ? WHERE id = ? AND status = 'requested'",
           [db_now(), sec_who($staff), $p['id']]);
    sec_log(sec_who($staff), 'payout_no', true, 'Cancelled their payout of ' . shop_rupees($p['amount_paise']));
    return '';
}

/*
 * The admin decides a payout: 'approve' (it leaves the wallet; with a UTR it is paid at once), 'paid' (the money was sent:
 * the UTR or reference), or 'reject' (the money goes back to the teacher's wallet). Returns '' or what is wrong.
 */
function payout_decide($settings, $id, $decision, $reference, $note) {
    $p = payout_get($id);
    if (!$p) {
        return 'That payout is no longer there.';
    }
    $reference = form_one_line($reference, 60);
    $note = text_cut(form_one_line($note, 300), 300);
    $by = sec_who($GLOBALS['admin_staff'] ?? null);
    $now = db_now();
    if ($decision === 'approve' || $decision === 'paid') {
        if ($decision === 'paid' && $reference === '') {
            return 'Please type the UTR or reference number of the money you sent.';
        }
        $from = $decision === 'approve' ? ['requested'] : ['requested', 'approved'];
        if (!in_array($p['status'], $from, true)) {
            return 'That payout is already ' . strtolower(PAYOUT_STATUSES[$p['status']] ?? $p['status']) . '.';
        }
        $paid = $reference !== '';
        $row = ['status' => $paid ? 'paid' : 'approved', 'admin_note' => $note !== '' ? $note : $p['admin_note'], 'reference' => $reference];
        if ($p['status'] === 'requested') {
            $row += ['decided_at' => $now, 'decided_by' => $by];
        }
        if ($paid) {
            $row['paid_at'] = $now;
        }
        $changed = db_update('site_payouts', $row, ['id' => $p['id'], 'status' => $p['status']]);
        if (!$changed) {
            return 'Someone else changed that payout just now. Please look again.';
        }
        sec_log($by, $paid ? 'payout_paid' : 'payout_ok', true, ($paid ? 'Paid ' : 'Approved ') . shop_rupees($p['amount_paise']) . ' to ' . $p['email'] . ($paid ? ' (ref ' . $reference . ')' : ''));
        form_mail($settings, $p['email'], $paid ? 'Your payout of ' . shop_rupees($p['amount_paise']) . ' was sent' : 'Your payout of ' . shop_rupees($p['amount_paise']) . ' was approved',
            $paid ? 'The admin sent your payout of ' . shop_rupees($p['amount_paise']) . ' to ' . payout_to_text($p) . ".\nUTR / reference: $reference\n" .
                    ($note !== '' ? "Note: $note\n" : '') . "\nIt can take a little while to show in your account.\n"
                  : 'The admin approved your payout of ' . shop_rupees($p['amount_paise']) . '. It has left your wallet, and the money is being sent to ' .
                    payout_to_text($p) . ".\n" . ($note !== '' ? "Note: $note\n" : '') . "You get another email when it is sent.\n");
        return '';
    }
    if ($decision === 'reject') {
        if (!in_array($p['status'], ['requested', 'approved'], true)) {
            return 'That payout is already ' . strtolower(PAYOUT_STATUSES[$p['status']] ?? $p['status']) . '.';
        }
        $changed = db_update('site_payouts', ['status' => 'rejected', 'admin_note' => $note, 'decided_at' => $now, 'decided_by' => $by],
                             ['id' => $p['id'], 'status' => $p['status']]);
        if (!$changed) {
            return 'Someone else changed that payout just now. Please look again.';
        }
        sec_log($by, 'payout_no', true, 'Refused ' . shop_rupees($p['amount_paise']) . ' to ' . $p['email']);
        form_mail($settings, $p['email'], 'Your payout of ' . shop_rupees($p['amount_paise']) . ' was not approved',
            'The admin did not approve your payout of ' . shop_rupees($p['amount_paise']) . ". The money is back in your wallet.\n" .
            ($note !== '' ? "The admin wrote: $note\n" : ''));
        return '';
    }
    return 'Please choose what to do with the payout.';
}
