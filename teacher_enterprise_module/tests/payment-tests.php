<?php
/*
 * Payment tests — commission split, failed payments, duplicate and forged
 * gateway notifications, refunds, all four payment methods
 * (required tests 8, 9 and 10). Razorpay and PhonePe are answered by
 * tests/fake-gateway.php, so no real account is needed.
 * Run: php tests/payment-tests.php   (see tests/test-helpers.php)
 */
declare(strict_types=1);
require __DIR__ . '/test-helpers.php';
$gw = t_start_fake_gateway();
const RZP_SECRET = 'test-razorpay-key-secret';
const RZP_WEBHOOK = 'test-razorpay-webhook-secret';
const PP_SALT = 'test-phonepe-salt-key';
t_setup('payment-tests', ['payments' => [
    'razorpay' => ['key_id' => 'rzp_test_dummy', 'key_secret' => RZP_SECRET, 'webhook_secret' => RZP_WEBHOOK, 'api_base' => $gw],
    'phonepe' => ['merchant_id' => 'TESTMERCHANT', 'salt_key' => PP_SALT, 'salt_index' => '1', 'api_base' => $gw],
]]);
t_load_apis();

$admin = t_admin();
$A = t_teacher('Teacher A', 'a@example.test');
$B = t_teacher('Teacher B', 'b@example.test');
$bankA = t_bank($A, 'A bank', 2);
$bankB = t_bank($B, 'B bank', 2);
$exam10 = t_exam($A, 'Ten rupee exam (A)', $bankA['question_ids'], 1000);
$examB = t_exam($B, 'B exam', $bankB['question_ids'], 1000);
$students = [];
for ($i = 1; $i <= 17; $i++) {
    $students[$i] = t_student("Student $i", "s$i@example.test");
}
$cs = new TmClient('student 1');
t_ok($cs->login('student', 's1@example.test', TM_TEST_PASSWORD), 'student 1 signs in');
$cadm = new TmClient('admin');
t_ok($cadm->login('admin', TM_TEST_ADMIN_EMAIL, TM_TEST_ADMIN_PASSWORD), 'admin signs in');
$ca = new TmClient('teacher A');
t_ok($ca->login('teacher', 'a@example.test', TM_TEST_PASSWORD), 'teacher A signs in');

function bal(int $teacherId): int
{
    return (int) t_wallet($teacherId)['balance_paise'];
}
function commissions(int $paymentId): int
{
    return (int) tm_val('SELECT COUNT(*) FROM tm_teacher_commissions WHERE payment_id = ?', [$paymentId]);
}
function new_mock_payment(array $student, int $examId): array
{
    return tm_payment_create($student, $examId, 'mock');
}

/* ---------------------------------------------------------------- 8 */
t_section('Test 8 — ₹10 paid → ₹3 to the right teacher, ₹7 to the platform');
t_eq(['teacher' => 300, 'platform' => 700], tm_commission_split(1000, 3000), 'the split of ₹10 at 30% is ₹3 / ₹7');
t_eq(['teacher' => 299, 'platform' => 700], tm_commission_split(999, 3000), '₹9.99 at 30%: teacher ₹2.99 (rounded down), platform ₹7.00');
t_eq(['teacher' => 0, 'platform' => 1000], tm_commission_split(1000, 0), '0% gives the teacher nothing');
$r = $cs->api('payment-api.php', 'create', ['exam_id' => $exam10, 'provider' => 'mock']);
t_eq(200, $r['status'], 'student 1 starts a ₹10 payment');
$pid = (int) $r['json']['data']['payment_id'];
$order = (string) $r['json']['data']['order_id'];
$r = $cs->api('exam-api.php', 'student_start', ['exam_id' => $exam10]);
t_ok($r['status'] !== 200 && ($r['json']['ok'] ?? true) === false, 'before paying, the exam does not start (' . $r['status'] . ')');
$before = ['A' => bal((int) $A['id']), 'B' => bal((int) $B['id'])];
$platformBefore = tm_ledger_account_balance('platform:revenue');
$w = t_mock_webhook(['id' => 'evt_ok_1', 'type' => 'payment.success', 'order_id' => $order, 'payment_id' => 'mp_ok_1', 'amount' => 1000]);
t_eq('processed', $w['json']['data']['result'] ?? null, 'the signed success notification is processed');
t_eq($before['A'] + 300, bal((int) $A['id']), 'teacher A (owner of the exam) got ₹3.00');
t_eq($before['B'], bal((int) $B['id']), 'teacher B got nothing');
t_eq($platformBefore + 700, tm_ledger_account_balance('platform:revenue'), 'the platform kept ₹7.00');
$c = tm_one('SELECT * FROM tm_teacher_commissions WHERE payment_id = ?', [$pid]);
t_ok($c && (int) $c['teacher_id'] === (int) $A['id'] && (int) $c['teacher_paise'] === 300 && (int) $c['platform_paise'] === 700 && (int) $c['teacher_bp'] === 3000, 'the commission row records ₹10 → ₹3 / ₹7 at 30%');
$lines = tm_all('SELECT account, direction, amount_paise FROM tm_wallet_ledger WHERE txn_id = ? ORDER BY id', [(int) $c['wallet_txn_id']]);
t_eq([['account' => 'platform:gateway', 'direction' => 'debit', 'amount_paise' => 1000], ['account' => 'platform:revenue', 'direction' => 'credit', 'amount_paise' => 700],
      ['account' => 'teacher:' . $A['id'] . ':available', 'direction' => 'credit', 'amount_paise' => 300]], $lines, 'the double-entry lines balance (1000 = 700 + 300)');
$r = $cs->api('exam-api.php', 'student_start', ['exam_id' => $exam10]);
t_eq(200, $r['status'], 'after the verified payment the exam starts');
// Ten more students: ₹30 in all for A.
$start = bal((int) $A['id']);
for ($i = 2; $i <= 11; $i++) {
    $p = new_mock_payment($students[$i], $exam10);
    t_mock_webhook(['id' => 'evt_many_' . $i, 'type' => 'payment.success', 'order_id' => $p['order_id'], 'payment_id' => 'mp_many_' . $i, 'amount' => 1000]);
}
t_eq($start + 3000, bal((int) $A['id']), '10 more paid students → ₹30.00 more for teacher A');
// Per-exam and per-teacher settings.
tm_commission_settings_save($admin, 'exam', $examB, 5000, null, null, 'Promotion');
$p = new_mock_payment($students[1], $examB);
$bBefore = bal((int) $B['id']);
t_mock_webhook(['id' => 'evt_b50', 'type' => 'payment.success', 'order_id' => $p['order_id'], 'payment_id' => 'mp_b50', 'amount' => 1000]);
t_eq($bBefore + 500, bal((int) $B['id']), 'an exam set to 50% gives the teacher ₹5.00');
tm_commission_override_remove($admin, 'exam', $examB);
tm_commission_settings_save($admin, 'teacher', (int) $B['id'], 4000, null, null, 'Senior teacher');
$p = new_mock_payment($students[2], $examB);
$bBefore = bal((int) $B['id']);
t_mock_webhook(['id' => 'evt_b40', 'type' => 'payment.success', 'order_id' => $p['order_id'], 'payment_id' => 'mp_b40', 'amount' => 1000]);
t_eq($bBefore + 400, bal((int) $B['id']), 'a teacher set to 40% gets ₹4.00');
t_eq(3000, (int) tm_val('SELECT teacher_bp FROM tm_teacher_commissions WHERE payment_id = ?', [$pid]), 'the earlier payment keeps the rate of its own time (30%)');
$r = $ca->api('admin-api.php', 'commission_save', ['scope' => 'global', 'teacher_percent' => '90']);
t_eq(403, $r['status'], 'a teacher cannot change the commission');

/* ---------------------------------------------------------------- 9 */
t_section('Test 9 — A failed payment gives nothing');
$s12 = $students[12];
$c12 = new TmClient('student 12');
$c12->login('student', 's12@example.test', TM_TEST_PASSWORD);
$aBefore = bal((int) $A['id']);
$r = $c12->api('payment-api.php', 'create', ['exam_id' => $exam10, 'provider' => 'mock']);
$p12 = (int) $r['json']['data']['payment_id'];
$r = $c12->api('payment-api.php', 'mock_pay', ['payment_id' => $p12, 'outcome' => 'failed']);
t_eq('failed', $r['json']['data']['status'] ?? null, 'the test checkout reports a failure');
t_eq($aBefore, bal((int) $A['id']), 'the teacher got ₹0');
t_eq(0, commissions($p12), 'no commission row');
t_ok($c12->api('exam-api.php', 'student_start', ['exam_id' => $exam10])['status'] !== 200, 'the exam does not open');
$o = tm_payment_create($s12, $exam10, 'mock');
$w = t_mock_webhook(['id' => 'evt_fail_1', 'type' => 'payment.failed', 'order_id' => $o['order_id'], 'reason' => 'Card declined']);
t_eq('processed', $w['json']['data']['result'] ?? null, 'a failure notification is processed');
t_eq('failed', tm_val('SELECT status FROM tm_exam_payments WHERE id = ?', [(int) $o['payment_id']]), 'the payment is failed');
t_eq($aBefore, bal((int) $A['id']), 'still ₹0 for the teacher');
// Wrong amount: the gateway says ₹1 for a ₹10 order.
$o = tm_payment_create($s12, $exam10, 'mock');
t_mock_webhook(['id' => 'evt_cheat_amount', 'type' => 'payment.success', 'order_id' => $o['order_id'], 'payment_id' => 'mp_cheat', 'amount' => 100]);
t_eq('failed', tm_val('SELECT status FROM tm_exam_payments WHERE id = ?', [(int) $o['payment_id']]), 'a success for the wrong amount is turned into a failure');
t_eq($aBefore, bal((int) $A['id']), 'no commission for the wrong amount');
t_ok((int) tm_val("SELECT COUNT(*) FROM tm_admin_audit_logs WHERE action = 'payment_amount_mismatch'") >= 1, 'the mismatch is in the audit log');
// A success cannot be turned into a failure afterwards.
t_mock_webhook(['id' => 'evt_late_fail', 'type' => 'payment.failed', 'order_id' => $order, 'reason' => 'late']);
t_eq('success', tm_val('SELECT status FROM tm_exam_payments WHERE id = ?', [$pid]), 'a late failure notice does not undo a verified payment');
// UPI: nothing counts until the admin checks the UTR.
$cu = new TmClient('student 12 upi');
$cu->login('student', 's12@example.test', TM_TEST_PASSWORD);
$r = $cu->api('payment-api.php', 'create', ['exam_id' => $exam10, 'provider' => 'upi']);
$pu = (int) $r['json']['data']['payment_id'];
t_ok(strpos((string) ($r['json']['data']['upi']['link'] ?? ''), 'upi://pay?pa=exam-fees%40upi') === 0, 'UPI gives a payment link for the configured UPI ID');
$r = $cu->api('payment-api.php', 'upi_utr', ['payment_id' => $pu, 'utr' => '123']);
t_eq(422, $r['status'], 'a malformed UTR is refused');
$r = $cu->api('payment-api.php', 'upi_utr', ['payment_id' => $pu, 'utr' => '412345678901']);
t_eq('pending_verification', $r['json']['data']['status'] ?? null, 'a UTR puts the payment in the admin\'s check list');
t_eq($aBefore, bal((int) $A['id']), 'a typed UTR alone gives the teacher nothing');
$r = $cu->api('exam-api.php', 'student_start', ['exam_id' => $exam10]);
t_ok($r['status'] !== 200, 'the exam stays closed while the UTR waits');
$r = $ca->api('payment-api.php', 'verify_upi', ['id' => $pu, 'decision' => 'approve']);
t_eq(403, $r['status'], 'a teacher cannot approve a UPI payment');
$r = $cadm->api('payment-api.php', 'verify_upi', ['id' => $pu, 'decision' => 'reject', 'note' => 'Not received']);
t_eq('failed', $r['json']['data']['status'] ?? null, 'the admin refuses the UTR');
t_eq($aBefore, bal((int) $A['id']), 'a refused UTR gives nothing');
$r = $cu->api('payment-api.php', 'upi_utr', ['payment_id' => $pu, 'utr' => '412345678902']);
$r = $cadm->api('payment-api.php', 'verify_upi', ['id' => $pu, 'decision' => 'approve']);
t_eq('success', $r['json']['data']['status'] ?? null, 'the admin approves the second UTR');
t_eq($aBefore + 300, bal((int) $A['id']), 'only a verified UPI payment gives the teacher ₹3.00');
$r = $cadm->api('payment-api.php', 'verify_upi', ['id' => $pu, 'decision' => 'approve']);
t_eq($aBefore + 300, bal((int) $A['id']), 'approving twice does not pay twice');
$o = tm_payment_create($students[3], $examB, 'upi');
$cs3 = new TmClient('student 3');
$cs3->login('student', 's3@example.test', TM_TEST_PASSWORD);
$r = $cs3->api('payment-api.php', 'upi_utr', ['payment_id' => (int) $o['payment_id'], 'utr' => '412345678902']);
t_eq(409, $r['status'], 'a UTR already used for another payment is refused');
$r = $cs3->api('payment-api.php', 'status', ['payment_id' => $pu], 'GET');
t_eq(404, $r['status'], 'a student cannot look at another student\'s payment');
$aBefore = bal((int) $A['id']);

/* ---------------------------------------------------------------- 10 */
t_section('Test 10 — Duplicate notifications never pay twice');
$o = new_mock_payment($students[13], $exam10);
$event = ['id' => 'evt_dup_1', 'type' => 'payment.success', 'order_id' => $o['order_id'], 'payment_id' => 'mp_dup_1', 'amount' => 1000];
$w1 = t_mock_webhook($event);
$w2 = t_mock_webhook($event);
t_eq('processed', $w1['json']['data']['result'] ?? null, 'first delivery: processed');
t_eq('duplicate', $w2['json']['data']['result'] ?? null, 'second delivery of the same event: duplicate');
$w3 = t_mock_webhook(['id' => 'evt_dup_2'] + $event);
t_eq('processed', $w3['json']['data']['result'] ?? null, 'a new event id for the same payment is accepted…');
t_eq(1, commissions((int) $o['payment_id']), '…but there is still one commission');
t_eq($aBefore + 300, bal((int) $A['id']), 'the teacher got ₹3.00 once');
// Twenty deliveries at the same moment: ten copies of one event + ten different event ids.
$o = new_mock_payment($students[14], $exam10);
$aBefore = bal((int) $A['id']);
$items = [];
for ($i = 0; $i < 20; $i++) {
    $raw = json_encode(['id' => $i < 10 ? 'evt_race_same' : 'evt_race_' . $i, 'type' => 'payment.success', 'order_id' => $o['order_id'], 'payment_id' => 'mp_race', 'amount' => 1000]);
    $items[] = ['url' => 'api/payment-api.php?action=webhook_mock', 'body' => $raw,
                'headers' => ['Content-Type: application/json', 'X-Mock-Signature: ' . hash_hmac('sha256', $raw, TmTest::$mockSecret)]];
}
$res = t_parallel($items);
$codes = array_count_values(array_map(function ($x) { return (string) $x['status']; }, $res));
t_ok(!isset($codes['500']), '20 parallel notifications: no server errors (' . json_encode($codes) . ')');
t_eq(1, commissions((int) $o['payment_id']), '20 parallel notifications → exactly one commission');
t_eq($aBefore + 300, bal((int) $A['id']), '20 parallel notifications → ₹3.00 once');
t_eq(1, (int) tm_val("SELECT COUNT(*) FROM tm_webhook_events WHERE provider = 'mock' AND event_id = 'evt_race_same'"), 'the repeated event is stored once');
// Forged or broken notifications.
$raw = json_encode(['id' => 'evt_forged', 'type' => 'payment.success', 'order_id' => $o['order_id'], 'payment_id' => 'x', 'amount' => 1000]);
$c = new TmClient('attacker');
$r = $c->request('POST', 'api/payment-api.php?action=webhook_mock', ['raw' => $raw, 'headers' => ['Content-Type: application/json', 'X-Mock-Signature: ' . hash_hmac('sha256', $raw, 'guess')]]);
t_eq(403, $r['status'], 'a notification with a wrong signature is refused');
$r = $c->request('POST', 'api/payment-api.php?action=webhook_mock', ['raw' => $raw, 'headers' => ['Content-Type: application/json']]);
t_eq(403, $r['status'], 'a notification without a signature is refused');
$r = $c->request('POST', 'api/payment-api.php?action=webhook_mock', ['raw' => 'not json', 'headers' => ['X-Mock-Signature: ' . hash_hmac('sha256', 'not json', TmTest::$mockSecret)]]);
t_eq(422, $r['status'], 'a signed but broken body is refused');

/* -------------------------------------------------------- Razorpay */
t_section('Razorpay (order, checkout signature, webhook)');
$c5 = new TmClient('student 15');
$c5->login('student', 's15@example.test', TM_TEST_PASSWORD);
$r = $c5->api('payment-api.php', 'create', ['exam_id' => $exam10, 'provider' => 'razorpay']);
t_eq(200, $r['status'], 'a Razorpay order is created through the gateway');
$rzOrder = (string) ($r['json']['data']['razorpay']['order_id'] ?? '');
$rzPid = (int) ($r['json']['data']['payment_id'] ?? 0);
t_ok(strpos($rzOrder, 'order_') === 0 && ($r['json']['data']['razorpay']['amount'] ?? 0) === 1000, 'checkout data has the order id and ₹10.00 in paise');
t_ok(!isset($r['json']['data']['razorpay']['key_secret']) && strpos($r['body'], RZP_SECRET) === false, 'the secret key never reaches the browser');
$aBefore = bal((int) $A['id']);
$r = $c5->api('payment-api.php', 'razorpay_verify', ['razorpay_order_id' => $rzOrder, 'razorpay_payment_id' => 'pay_ABCDEF123456', 'razorpay_signature' => str_repeat('0', 64)]);
t_eq(403, $r['status'], 'a forged checkout signature is refused');
t_eq($aBefore, bal((int) $A['id']), 'nothing credited for a forged signature');
$sig = hash_hmac('sha256', $rzOrder . '|pay_ABCDEF123456', RZP_SECRET);
$r = $c5->api('payment-api.php', 'razorpay_verify', ['razorpay_order_id' => $rzOrder, 'razorpay_payment_id' => 'pay_ABCDEF123456', 'razorpay_signature' => $sig]);
t_eq('success', $r['json']['data']['status'] ?? null, 'the real checkout signature confirms the payment');
t_eq($aBefore + 300, bal((int) $A['id']), 'teacher A got ₹3.00');
$hook = json_encode(['event' => 'payment.captured', 'payload' => ['payment' => ['entity' => ['id' => 'pay_ABCDEF123456', 'order_id' => $rzOrder, 'amount' => 1000, 'currency' => 'INR']]]]);
$r = $c->request('POST', 'api/payment-api.php?action=webhook_razorpay', ['raw' => $hook, 'headers' => ['Content-Type: application/json', 'X-Razorpay-Event-Id: evt_rzp_1', 'X-Razorpay-Signature: ' . hash_hmac('sha256', $hook, RZP_WEBHOOK)]]);
t_eq(200, $r['status'], 'the later Razorpay webhook is accepted');
t_eq($aBefore + 300, bal((int) $A['id']), 'checkout + webhook for one payment still pay ₹3.00 once');
$r = $c->request('POST', 'api/payment-api.php?action=webhook_razorpay', ['raw' => $hook, 'headers' => ['Content-Type: application/json', 'X-Razorpay-Signature: ' . hash_hmac('sha256', $hook, 'wrong')]]);
t_eq(403, $r['status'], 'a Razorpay webhook with a bad signature is refused');
$r = $c5->api('payment-api.php', 'razorpay_verify', ['razorpay_order_id' => $rzOrder, 'razorpay_payment_id' => 'pay_ABCDEF123456', 'razorpay_signature' => $sig]);
t_eq($aBefore + 300, bal((int) $A['id']), 'replaying the checkout answer does not pay again');
// Refund notified by Razorpay.
$hook = json_encode(['event' => 'refund.processed', 'payload' => ['refund' => ['entity' => ['id' => 'rfnd_1', 'payment_id' => 'pay_ABCDEF123456', 'amount' => 1000]]]]);
$r = $c->request('POST', 'api/payment-api.php?action=webhook_razorpay', ['raw' => $hook, 'headers' => ['Content-Type: application/json', 'X-Razorpay-Event-Id: evt_rzp_refund', 'X-Razorpay-Signature: ' . hash_hmac('sha256', $hook, RZP_WEBHOOK)]]);
t_eq('processed', $r['json']['data']['result'] ?? null, 'a Razorpay refund notification is processed');
t_eq($aBefore, bal((int) $A['id']), 'the refund took the ₹3.00 back');
t_eq('refunded', tm_val('SELECT status FROM tm_exam_payments WHERE id = ?', [$rzPid]), 'the payment shows as refunded');

/* --------------------------------------------------------- PhonePe */
t_section('PhonePe (redirect and signed callback)');
$c6 = new TmClient('student 16');
$c6->login('student', 's16@example.test', TM_TEST_PASSWORD);
$r = $c6->api('payment-api.php', 'create', ['exam_id' => $exam10, 'provider' => 'phonepe']);
t_eq(200, $r['status'], 'a PhonePe payment starts');
t_ok(strpos((string) ($r['json']['data']['phonepe']['redirect_url'] ?? ''), 'https://') === 0, 'the student is sent to the PhonePe page');
$ppOrder = (string) $r['json']['data']['order_id'];
$aBefore = bal((int) $A['id']);
$resp = base64_encode(json_encode(['success' => true, 'code' => 'PAYMENT_SUCCESS', 'data' => ['merchantTransactionId' => $ppOrder, 'transactionId' => 'T2612', 'amount' => 1000, 'state' => 'COMPLETED']]));
$body = json_encode(['response' => $resp]);
$r = $c->request('POST', 'api/payment-api.php?action=webhook_phonepe', ['raw' => $body, 'headers' => ['Content-Type: application/json', 'X-VERIFY: ' . hash('sha256', $resp . 'wrong-salt') . '###1']]);
t_eq(403, $r['status'], 'a PhonePe callback with a bad X-VERIFY is refused');
$xv = hash('sha256', $resp . PP_SALT) . '###1';
$r = $c->request('POST', 'api/payment-api.php?action=webhook_phonepe', ['raw' => $body, 'headers' => ['Content-Type: application/json', 'X-VERIFY: ' . $xv]]);
t_eq('processed', $r['json']['data']['result'] ?? null, 'the signed PhonePe callback is processed');
t_eq($aBefore + 300, bal((int) $A['id']), 'teacher A got ₹3.00');
$r = $c->request('POST', 'api/payment-api.php?action=webhook_phonepe', ['raw' => $body, 'headers' => ['Content-Type: application/json', 'X-VERIFY: ' . $xv]]);
t_eq('duplicate', $r['json']['data']['result'] ?? null, 'the same callback again is a duplicate');
t_eq($aBefore + 300, bal((int) $A['id']), 'still ₹3.00 once');

/* --------------------------------------------------------- refunds */
t_section('Refunds take the teacher\'s share back');
$o = new_mock_payment($students[17], $exam10);
t_mock_webhook(['id' => 'evt_refund_me', 'type' => 'payment.success', 'order_id' => $o['order_id'], 'payment_id' => 'mp_r1', 'amount' => 1000]);
$aBefore = bal((int) $A['id']);
$r = $ca->api('payment-api.php', 'refund', ['id' => (int) $o['payment_id'], 'reason' => 'Teacher tries']);
t_eq(403, $r['status'], 'a teacher cannot refund');
$r = $cadm->api('payment-api.php', 'refund', ['id' => (int) $o['payment_id'], 'amount' => '5', 'reason' => 'Half refund for a broken question']);
t_eq(200, $r['status'], 'the admin refunds ₹5 of ₹10');
t_eq($aBefore - 150, bal((int) $A['id']), 'half the payment back → half the teacher\'s share (₹1.50) back');
$r = $cadm->api('payment-api.php', 'refund', ['id' => (int) $o['payment_id'], 'reason' => 'Again']);
t_eq($aBefore - 150, bal((int) $A['id']), 'a payment is refunded once only');
$c7 = new TmClient('student 17');
$c7->login('student', 's17@example.test', TM_TEST_PASSWORD);
t_ok($c7->api('exam-api.php', 'student_start', ['exam_id' => $exam10])['status'] !== 200, 'a refunded payment no longer opens the exam');
$r = $cadm->api('payment-api.php', 'refund', ['id' => $p12, 'reason' => 'Failed one']);
t_eq(409, $r['status'], 'a failed payment cannot be refunded');

/* ------------------------------------------------------ the books */
t_section('The books still balance');
t_eq([], tm_wallet_reconcile(), 'every wallet matches its ledger, and debits equal credits');
$gross = (int) tm_val("SELECT COALESCE(SUM(amount_paise - refunded_paise), 0) FROM tm_exam_payments WHERE status IN ('success','refunded')");
t_eq($gross, tm_ledger_account_balance('platform:gateway', 'debit'), 'money received from students (net of refunds) = gateway account');
$teacherSum = (int) tm_val('SELECT COALESCE(SUM(teacher_paise), 0) FROM tm_teacher_commissions');
$platformSum = (int) tm_val('SELECT COALESCE(SUM(platform_paise), 0) FROM tm_teacher_commissions');
t_eq($gross, $teacherSum + $platformSum, 'teacher shares + platform shares = money received');
t_eq(true, tm_audit_verify()['ok'] ?? false, 'the audit chain is unbroken');

t_finish();
