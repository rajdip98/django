<?php
/*
 * Wallet tests — withdrawals, holds, payouts, the double-entry ledger
 * (required tests 11, 12 and 13).
 * Run: php tests/wallet-tests.php   (see tests/test-helpers.php)
 */
declare(strict_types=1);
require __DIR__ . '/test-helpers.php';
$gw = t_start_fake_gateway();
const RZPX_WEBHOOK = 'test-razorpayx-webhook-secret';
t_setup('wallet-tests', ['payouts' => ['razorpayx' => ['key_id' => 'rzp_test_x', 'key_secret' => 'test-x-secret', 'account_number' => '2323230000000000', 'webhook_secret' => RZPX_WEBHOOK, 'api_base' => $gw]]]);
t_load_apis();

$admin = t_admin();
$A = t_teacher('Teacher A', 'a@example.test');
$B = t_teacher('Teacher B', 'b@example.test');
$C = t_teacher('Teacher C', 'c@example.test');
tm_commission_settings_save($admin, 'global', 0, 3000, 10000, 2000, 'Tests: smallest withdrawal ₹20');

/* Earn money the real way: students pay ₹100 exams through the test gateway. */
function earn(array $teacher, int $students): void
{
    static $n = 0;
    $bank = t_bank($teacher, 'Bank ' . $teacher['id'] . '-' . $n, 1);
    $exam = t_exam($teacher, 'Exam ' . $teacher['id'] . '-' . $n, $bank['question_ids'], 10000);
    for ($i = 0; $i < $students; $i++) {
        $n++;
        $s = t_student("Student $n", "student$n@example.test");
        $p = tm_payment_create($s, $exam, 'mock');
        t_mock_webhook(['id' => 'evt_earn_' . $n, 'type' => 'payment.success', 'order_id' => $p['order_id'], 'payment_id' => 'mp_earn_' . $n, 'amount' => 10000]);
    }
}
function w(array $teacher): array
{
    $x = t_wallet((int) $teacher['id']);
    return ['balance' => (int) $x['balance_paise'], 'reserved' => (int) $x['reserved_paise'], 'available' => (int) $x['balance_paise'] - (int) $x['reserved_paise'],
            'withdrawn' => (int) $x['total_withdrawn_paise']];
}

earn($A, 3);   // ₹90
earn($B, 1);   // ₹30
earn($C, 1);   // ₹30
t_eq(9000, w($A)['available'], 'teacher A earned ₹90.00 from three ₹100 exams');
t_eq(3000, w($B)['available'], 'teacher B earned ₹30.00');

$ca = new TmClient('teacher A');
$cb = new TmClient('teacher B');
$cc = new TmClient('teacher C');
$cadm = new TmClient('admin');
$ca->login('teacher', 'a@example.test', TM_TEST_PASSWORD);
$cb->login('teacher', 'b@example.test', TM_TEST_PASSWORD);
$cc->login('teacher', 'c@example.test', TM_TEST_PASSWORD);
$cadm->login('admin', TM_TEST_ADMIN_EMAIL, TM_TEST_ADMIN_PASSWORD);

t_section('Payout accounts');
$r = $ca->api('wallet-api.php', 'payout_account_add', ['method' => 'upi', 'upi_id' => 'not a upi']);
t_eq(422, $r['status'], 'a wrong UPI ID is refused');
$r = $ca->api('wallet-api.php', 'payout_account_add', ['method' => 'bank', 'account_holder' => 'Teacher A', 'account_number' => '123456789012', 'account_number_confirm' => '123456789013', 'ifsc' => 'SBIN0001234']);
t_eq(422, $r['status'], 'two different account numbers are refused');
$r = $ca->api('wallet-api.php', 'payout_account_add', ['method' => 'bank', 'account_holder' => 'Teacher A', 'account_number' => '123456789012', 'account_number_confirm' => '123456789012', 'ifsc' => 'BAD']);
t_eq(422, $r['status'], 'a wrong IFSC is refused');
$r = $ca->api('wallet-api.php', 'payout_account_add', ['method' => 'bank', 'account_holder' => 'Teacher A', 'account_number' => '123456789012', 'account_number_confirm' => '123456789012', 'ifsc' => 'sbin0001234', 'bank_name' => 'SBI']);
t_eq(200, $r['status'], 'teacher A adds a bank account');
$accA = (int) $r['json']['data']['id'];
t_ok(strpos((string) tm_val('SELECT account_number_enc FROM tm_payout_accounts WHERE id = ?', [$accA]), '123456789012') === false, 'the account number is stored encrypted');
$r = $ca->api('wallet-api.php', 'payout_accounts', [], 'GET');
t_ok(strpos($r['body'], '123456789012') === false && strpos($r['body'], '9012') !== false, 'the teacher\'s list shows only the last 4 digits');
$r = $cb->api('wallet-api.php', 'payout_account_add', ['method' => 'upi', 'upi_id' => 'teacherb@okaxis']);
$accB = (int) $r['json']['data']['id'];
$r = $cc->api('wallet-api.php', 'payout_account_add', ['method' => 'upi', 'upi_id' => 'teacherc@ybl']);
$accC = (int) $r['json']['data']['id'];

/* ---------------------------------------------------------------- 11 */
t_section('Test 11 — A teacher cannot withdraw another teacher\'s money');
$r = $cb->api('withdrawal-api.php', 'request', ['amount' => '25', 'payout_account_id' => $accA, 'idempotency_key' => 'b-uses-a-account-1']);
t_eq(404, $r['status'], 'B cannot use A\'s payout account');
$r = $cb->api('withdrawal-api.php', 'request', ['amount' => '50', 'payout_account_id' => $accB, 'idempotency_key' => 'b-too-much-0001']);
t_eq(409, $r['status'], 'B cannot take more than B\'s own ₹30 (A\'s ₹90 does not count)');
$r = $cb->api('withdrawal-api.php', 'request', ['amount' => '30', 'payout_account_id' => $accB, 'idempotency_key' => 'b-ok-000001', 'teacher_id' => $A['id'], 'wallet_id' => 1]);
t_eq(200, $r['status'], 'B asks for B\'s own ₹30 (extra teacher_id / wallet_id fields are ignored)');
t_eq(9000, w($A)['available'], 'A\'s wallet is untouched');
t_eq(3000, w($B)['reserved'], 'the ₹30 is held in B\'s own wallet');
$r = $ca->api('withdrawal-api.php', 'request', ['amount' => '40', 'payout_account_id' => $accA, 'idempotency_key' => 'a-first-0001']);
$wA1 = (int) $r['json']['data']['withdrawal']['id'];
$r = $cb->api('withdrawal-api.php', 'cancel', ['id' => $wA1]);
t_eq(404, $r['status'], 'B cannot cancel A\'s request');
$r = $cb->api('withdrawal-api.php', 'mine', [], 'GET');
$ids = array_map('intval', array_column($r['json']['data']['rows'] ?? [], 'id'));
t_ok(!in_array($wA1, $ids, true), 'B\'s list never shows A\'s requests');
$r = $cb->api('wallet-api.php', 'transactions', ['teacher_id' => $A['id']], 'GET');
$tids = array_unique(array_map('intval', array_column($r['json']['data']['rows'] ?? [], 'teacher_id')));
t_ok($tids === [] || $tids === [(int) $B['id']], 'B asking for A\'s transactions gets B\'s own');
foreach ([['withdrawal-api.php', 'approve', ['id' => $wA1]], ['withdrawal-api.php', 'details', ['id' => $wA1]], ['wallet-api.php', 'teacher_wallet', ['teacher_id' => $A['id']]],
          ['wallet-api.php', 'adjust', ['teacher_id' => $B['id'], 'direction' => 'credit', 'amount' => '1000', 'reason' => 'I want money']]] as $call) {
    $r = $cb->api($call[0], $call[1], $call[2], $call[1] === 'details' || $call[1] === 'teacher_wallet' ? 'GET' : 'POST');
    t_eq(403, $r['status'], "B cannot call the admin action {$call[1]}");
}
$r = $cb->api('wallet-api.php', 'payout_account_remove', ['id' => $accA]);
t_eq(404, $r['status'], 'B cannot remove A\'s payout account');

/* ---------------------------------------------------------------- 12 */
t_section('Test 12 — No double spending of held money');
// C has ₹30. Ten requests of ₹20 at the same moment: only one fits.
$calls = [];
for ($i = 0; $i < 10; $i++) {
    $calls[] = ['request', ['amount' => '20', 'payout_account_id' => $accC, 'idempotency_key' => 'c-race-' . $i . '-' . bin2hex(random_bytes(4))]];
}
$res = $cc->apiParallel('withdrawal-api.php', $calls);
$ok = count(array_filter($res, function ($x) { return $x['status'] === 200; }));
$codes = array_count_values(array_map(function ($x) { return (string) $x['status']; }, $res));
t_eq(1, $ok, '10 parallel ₹20 requests on ₹30 → exactly one accepted (' . json_encode($codes) . ')');
t_ok(!isset($codes['500']), 'no server errors under the race');
t_eq(['balance' => 3000, 'reserved' => 2000, 'available' => 1000, 'withdrawn' => 0], w($C), 'C: balance ₹30, held ₹20, available ₹10');
t_eq(1, (int) tm_val("SELECT COUNT(*) FROM tm_withdrawal_requests WHERE teacher_id = ? AND status = 'pending'", [$C['id']]), 'one request is stored');
// The same key twice = the same request (a double click).
$r1 = $ca->api('withdrawal-api.php', 'request', ['amount' => '20', 'payout_account_id' => $accA, 'idempotency_key' => 'a-double-click-1']);
$r2 = $ca->api('withdrawal-api.php', 'request', ['amount' => '20', 'payout_account_id' => $accA, 'idempotency_key' => 'a-double-click-1']);
t_eq($r1['json']['data']['withdrawal']['id'] ?? 0, $r2['json']['data']['withdrawal']['id'] ?? -1, 'a repeated request key returns the same request');
t_eq(['balance' => 9000, 'reserved' => 6000, 'available' => 3000, 'withdrawn' => 0], w($A), 'A: ₹40 + ₹20 held once, ₹30 still available');
$r = $ca->api('withdrawal-api.php', 'request', ['amount' => '31', 'payout_account_id' => $accA, 'idempotency_key' => 'a-over-0001']);
t_eq(409, $r['status'], 'held money cannot be asked for again (₹31 > ₹30 available)');
$r = $ca->api('withdrawal-api.php', 'request', ['amount' => '10', 'payout_account_id' => $accA, 'idempotency_key' => 'a-small-0001']);
t_eq(422, $r['status'], 'less than the smallest withdrawal (₹20) is refused');
$r = $ca->api('withdrawal-api.php', 'request', ['amount' => '20', 'payout_account_id' => $accA, 'idempotency_key' => 'a-third-0001']);
t_eq(200, $r['status'], 'a third open request is allowed');
$r = $ca->api('withdrawal-api.php', 'request', ['amount' => '20', 'payout_account_id' => $accA, 'idempotency_key' => 'a-fourth-001']);
t_eq(409, $r['status'], 'a fourth open request is refused (at most 3)');
$r = $ca->api('withdrawal-api.php', 'request', ['amount' => '-5', 'payout_account_id' => $accA, 'idempotency_key' => 'a-negative-01']);
t_eq(422, $r['status'], 'a negative amount is refused');
$r = $ca->api('withdrawal-api.php', 'request', ['amount' => '20', 'payout_account_id' => $accA, 'idempotency_key' => 'x']);
t_eq(422, $r['status'], 'a missing request key is refused');
$r = $cadm->api('wallet-api.php', 'adjust', ['teacher_id' => $A['id'], 'direction' => 'debit', 'amount' => '20', 'reason' => 'Try to take held money']);
t_eq(409, $r['status'], 'an admin correction cannot take money that is held for a withdrawal');
// Cancel and refuse put the money back.
$wA2 = (int) $r1['json']['data']['withdrawal']['id'];
$r = $ca->api('withdrawal-api.php', 'cancel', ['id' => $wA2]);
t_eq(200, $r['status'], 'A cancels the ₹20 request');
t_eq(3000, w($A)['available'], 'the ₹20 is available again (₹10 → ₹30)');
$r = $ca->api('withdrawal-api.php', 'cancel', ['id' => $wA2]);
t_eq(409, $r['status'], 'a request cannot be cancelled twice');
t_eq(3000, w($A)['available'], 'a second cancel does not add money');
$wC = (int) tm_val("SELECT id FROM tm_withdrawal_requests WHERE teacher_id = ? AND status = 'pending'", [$C['id']]);
$r = $cadm->api('withdrawal-api.php', 'reject', ['id' => $wC]);
t_eq(422, $r['status'], 'refusing needs a reason');
$r = $cadm->api('withdrawal-api.php', 'reject', ['id' => $wC, 'note' => 'Bank details unclear']);
t_eq(200, $r['status'], 'the admin refuses C\'s request');
t_eq(['balance' => 3000, 'reserved' => 0, 'available' => 3000, 'withdrawn' => 0], w($C), 'the refused amount went back to available');

/* ---------------------------------------------------------------- 13 */
t_section('Test 13 — A payout updates the balances');
// Manual bank transfer: approve → send → confirm with the bank reference.
$r = $ca->api('withdrawal-api.php', 'approve', ['id' => $wA1]);
t_eq(403, $r['status'], 'a teacher cannot approve their own request');
$r = $cadm->api('withdrawal-api.php', 'confirm_paid', ['id' => $wA1, 'reference' => 'UTR123456789']);
t_eq(409, $r['status'], 'it cannot be marked paid before it is approved and sent');
$r = $cadm->api('withdrawal-api.php', 'approve', ['id' => $wA1, 'note' => 'OK']);
t_eq(200, $r['status'], 'the admin approves A\'s ₹40');
t_eq(['balance' => 9000, 'reserved' => 4000 + 2000, 'available' => 3000, 'withdrawn' => 0], w($A), 'approval alone does not take the money (still held)');
$r = $ca->api('withdrawal-api.php', 'cancel', ['id' => $wA1]);
t_eq(409, $r['status'], 'an approved request cannot be cancelled by the teacher');
$r = $cadm->api('withdrawal-api.php', 'details', ['id' => $wA1], 'GET');
t_eq('123456789012', $r['json']['data']['account_number'] ?? null, 'the operator sees the full account number to send the money');
t_ok((int) tm_val("SELECT COUNT(*) FROM tm_admin_audit_logs WHERE action = 'payout_details_viewed' AND target_id = ?", [$wA1]) === 1, 'looking at the bank details is logged');
$r = $cadm->api('withdrawal-api.php', 'start_payout', ['id' => $wA1, 'provider' => 'manual']);
t_eq(200, $r['status'], 'the admin starts a manual transfer');
t_eq(6000, w($A)['reserved'], 'while the transfer is on its way the money stays held');
$r = $cadm->api('withdrawal-api.php', 'confirm_paid', ['id' => $wA1, 'reference' => 'x']);
t_eq(422, $r['status'], 'a wrong-looking bank reference is refused');
// Five "paid" clicks at the same moment: one deduction.
$calls = array_fill(0, 5, ['confirm_paid', ['id' => $wA1, 'reference' => 'UTR123456789']]);
$res = $cadm->apiParallel('withdrawal-api.php', $calls);
t_ok(!in_array(500, array_column($res, 'status'), true), 'five parallel confirmations: no server errors');
t_eq(['balance' => 5000, 'reserved' => 2000, 'available' => 3000, 'withdrawn' => 4000], w($A), 'after payment: balance −₹40, held −₹40, withdrawn +₹40 (once)');
$wr = tm_withdrawal_get($wA1);
t_ok($wr['status'] === 'paid' && $wr['reference_id'] === 'UTR123456789' && $wr['paid_at'] !== null, 'the request is paid, with the bank reference');
t_eq(1, (int) tm_val("SELECT COUNT(*) FROM tm_wallet_transactions WHERE txn_type = 'withdrawal_payout' AND reference_id = ?", [$wA1]), 'one payout transaction in the ledger');
t_ok((int) tm_val("SELECT COUNT(*) FROM tm_notifications WHERE recipient_type = 'teacher' AND recipient_id = ? AND title = 'Money sent'", [$A['id']]) === 1, 'the teacher is told the money was sent');
// Test payout provider with its signed notifications: failed → money back; success → paid; returned by the bank → money back.
$wA3 = (int) tm_val("SELECT id FROM tm_withdrawal_requests WHERE teacher_id = ? AND status = 'pending'", [$A['id']]);
$cadm->api('withdrawal-api.php', 'approve', ['id' => $wA3]);
$r = $cadm->api('withdrawal-api.php', 'start_payout', ['id' => $wA3, 'provider' => 'mock']);
$pout = (string) ($r['json']['data']['provider_payout_id'] ?? '');
t_ok(strpos($pout, 'mockpout_') === 0, 'the test payout provider accepted the transfer');
$r = $cadm->api('withdrawal-api.php', 'confirm_paid', ['id' => $wA3, 'reference' => 'UTR999999999']);
t_eq(409, $r['status'], 'a provider transfer cannot be marked paid by hand');
$w = t_mock_webhook(['id' => 'evt_pout_bad_amount', 'type' => 'payout.success', 'payout_id' => $pout, 'utr' => 'UTR55555555', 'amount' => 1]);
t_eq('ignored', $w['json']['data']['result'] ?? null, 'a payout notice with the wrong amount changes nothing');
$w = t_mock_webhook(['id' => 'evt_pout_fail', 'type' => 'payout.failed', 'payout_id' => $pout, 'amount' => 2000, 'reason' => 'Account closed']);
t_eq('processed', $w['json']['data']['result'] ?? null, 'the provider reports the transfer failed');
t_eq(['balance' => 5000, 'reserved' => 0, 'available' => 5000, 'withdrawn' => 4000], w($A), 'a failed transfer gives the ₹20 back to available');
$r = $ca->api('withdrawal-api.php', 'request', ['amount' => '25', 'payout_account_id' => $accA, 'idempotency_key' => 'a-mock-ok-001']);
$wA4 = (int) $r['json']['data']['withdrawal']['id'];
$cadm->api('withdrawal-api.php', 'approve', ['id' => $wA4]);
$r = $cadm->api('withdrawal-api.php', 'start_payout', ['id' => $wA4, 'provider' => 'mock']);
$pout = (string) $r['json']['data']['provider_payout_id'];
$ev = ['id' => 'evt_pout_ok', 'type' => 'payout.success', 'payout_id' => $pout, 'utr' => 'UTR77777777', 'amount' => 2500];
t_mock_webhook($ev);
t_mock_webhook($ev);
t_mock_webhook(['id' => 'evt_pout_ok_again'] + $ev);
t_eq(['balance' => 2500, 'reserved' => 0, 'available' => 2500, 'withdrawn' => 6500], w($A), 'a provider success pays ₹25 once, even when the notice repeats');
t_mock_webhook(['id' => 'evt_pout_reversed', 'type' => 'payout.reversed', 'payout_id' => $pout, 'amount' => 2500, 'reason' => 'Returned by bank']);
t_eq(['balance' => 5000, 'reserved' => 0, 'available' => 5000, 'withdrawn' => 4000], w($A), 'money returned by the bank goes back into the wallet');
t_eq('failed', tm_withdrawal_get($wA4)['status'], 'the returned withdrawal shows as failed');
// Manual failure.
$r = $cc->api('withdrawal-api.php', 'request', ['amount' => '30', 'payout_account_id' => $accC, 'idempotency_key' => 'c-manual-fail1']);
$wC2 = (int) $r['json']['data']['withdrawal']['id'];
$cadm->api('withdrawal-api.php', 'approve', ['id' => $wC2]);
$cadm->api('withdrawal-api.php', 'start_payout', ['id' => $wC2, 'provider' => 'manual']);
$r = $cadm->api('withdrawal-api.php', 'mark_failed', ['id' => $wC2, 'reason' => 'UPI ID not found']);
t_eq(200, $r['status'], 'the admin marks a manual transfer as failed');
t_eq(['balance' => 3000, 'reserved' => 0, 'available' => 3000, 'withdrawn' => 0], w($C), 'C has the ₹30 back');

t_section('RazorpayX automatic payout (stand-in gateway)');
earn($B, 1);   // B: ₹30 more
$r = $cb->api('withdrawal-api.php', 'request', ['amount' => '30', 'payout_account_id' => $accB, 'idempotency_key' => 'b-rzpx-000001']);
$wB2 = (int) $r['json']['data']['withdrawal']['id'];
$cadm->api('withdrawal-api.php', 'approve', ['id' => $wB2]);
$r = $cadm->api('withdrawal-api.php', 'start_payout', ['id' => $wB2, 'provider' => 'razorpayx']);
$pout = (string) ($r['json']['data']['provider_payout_id'] ?? '');
t_ok(strpos($pout, 'pout_') === 0, 'RazorpayX accepted the transfer (contact, fund account, payout)');
t_ok(strpos((string) tm_val('SELECT provider_fund_account_id FROM tm_payout_accounts WHERE id = ?', [$accB]), 'fa_') === 0, 'the fund account is remembered for next time');
$bBefore = w($B);
$hook = json_encode(['event' => 'payout.processed', 'payload' => ['payout' => ['entity' => ['id' => $pout, 'amount' => 3000, 'utr' => 'RZPXUTR12345', 'status' => 'processed']]]]);
$anon = new TmClient('razorpayx');
$r = $anon->request('POST', 'api/payment-api.php?action=webhook_razorpayx', ['raw' => $hook, 'headers' => ['Content-Type: application/json', 'X-Razorpay-Signature: ' . hash_hmac('sha256', $hook, 'wrong')]]);
t_eq(403, $r['status'], 'a RazorpayX notice with a bad signature is refused');
t_eq($bBefore, w($B), 'nothing changed');
$r = $anon->request('POST', 'api/payment-api.php?action=webhook_razorpayx', ['raw' => $hook, 'headers' => ['Content-Type: application/json', 'X-Razorpay-Event-Id: evt_x_1', 'X-Razorpay-Signature: ' . hash_hmac('sha256', $hook, RZPX_WEBHOOK)]]);
t_eq('processed', $r['json']['data']['result'] ?? null, 'the signed "payout.processed" notice is applied');
t_eq(['balance' => $bBefore['balance'] - 3000, 'reserved' => $bBefore['reserved'] - 3000, 'available' => $bBefore['available'], 'withdrawn' => $bBefore['withdrawn'] + 3000], w($B), 'B\'s balance and held amount drop by ₹30');
t_eq('RZPXUTR12345', tm_withdrawal_get($wB2)['reference_id'], 'the bank reference (UTR) from RazorpayX is stored');

t_section('The ledger cannot be changed');
foreach (['UPDATE tm_wallet_ledger SET amount_paise = amount_paise + 100 LIMIT 1', 'DELETE FROM tm_wallet_ledger LIMIT 1',
          'UPDATE tm_wallet_transactions SET balance_change = 999999 LIMIT 1', 'DELETE FROM tm_wallet_transactions LIMIT 1',
          'UPDATE tm_admin_audit_logs SET action = \'nothing\' LIMIT 1', 'DELETE FROM tm_admin_audit_logs LIMIT 1'] as $sql) {
    t_throws(function () use ($sql) { tm_exec($sql); }, PDOException::class, 'the database refuses: ' . $sql);
}
$r = $cadm->api('wallet-api.php', 'adjust', ['teacher_id' => $B['id'], 'direction' => 'credit', 'amount' => '5', 'reason' => 'Bonus for a good bank']);
t_eq(200, $r['status'], 'an admin correction is a new, balanced ledger entry');
t_ok((int) tm_val("SELECT COUNT(*) FROM tm_admin_audit_logs WHERE action = 'wallet_adjustment'") === 1, 'the correction is logged');
t_eq([], tm_wallet_reconcile(), 'every wallet equals the sum of its ledger lines; debits equal credits');
$paid = (int) tm_val("SELECT COALESCE(SUM(amount_paise), 0) FROM tm_withdrawal_requests WHERE status = 'paid'");
t_eq($paid, tm_ledger_account_balance('platform:payouts'), 'money paid out = payouts account (₹40)');
t_eq(true, tm_audit_verify()['ok'] ?? false, 'the audit chain is unbroken');

t_finish();
