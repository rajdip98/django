<?php
/*
 * Teacher Enterprise Module: student exam payments and payout providers.
 *
 * Providers for student payments:
 *   razorpay  Razorpay Orders + Checkout; success only from a valid checkout
 *             signature or a signed webhook (needs your Razorpay keys)
 *   phonepe   PhonePe PG (v1 "pay page"); success only from a signed
 *             callback or the status API (needs your PhonePe merchant keys)
 *   upi       UPI QR / UPI ID: the student pays and types the UTR; the
 *             admin checks the bank statement and approves it
 *   mock      test payments; refused when env = production
 *
 * Payout provider: manual (operator confirms with the bank reference),
 * razorpayx (needs RazorpayX keys) or mock (tests only).
 *
 * The amount always comes from the exam on the server, never from the
 * browser. Every gateway notification is stored once in tm_webhook_events,
 * so a repeated notification is ignored.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(404);   // a library file, never a page of its own
    exit;
}

function tm_payment_providers(): array
{
    $list = ['upi' => 'UPI (QR code / UPI ID, checked by the admin)'];
    if (tm_config('payments.razorpay.key_id') && tm_config('payments.razorpay.key_secret')) {
        $list['razorpay'] = 'Razorpay (cards, UPI, net banking)';
    }
    if (tm_config('payments.phonepe.merchant_id') && tm_config('payments.phonepe.salt_key')) {
        $list['phonepe'] = 'PhonePe';
    }
    if (!tm_is_production() && tm_config('payments.mock.secret')) {
        $list['mock'] = 'Test payment (development only)';
    }
    return $list;
}

/* ----------------------------------------------------------------------
 * HTTP client for the gateways
 * -------------------------------------------------------------------- */
function tm_http(string $method, string $url, ?array $json, array $headers = [], ?string $basicAuth = null, ?string $rawBody = null): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('The PHP curl extension is needed for payment gateways.');
    }
    $ch = curl_init($url);
    $h = array_merge(['Accept: application/json'], $headers);
    $body = $rawBody;
    if ($json !== null) {
        $body = tm_json_encode($json);
        $h[] = 'Content-Type: application/json';
    }
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 25,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER => $h,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | (tm_is_production() ? 0 : CURLPROTO_HTTP),
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    if ($basicAuth !== null) {
        curl_setopt($ch, CURLOPT_USERPWD, $basicAuth);
    }
    $resp = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($resp === false) {
        throw new RuntimeException('Could not reach the gateway: ' . $err);
    }
    $data = json_decode((string) $resp, true);
    return ['status' => $status, 'data' => is_array($data) ? $data : [], 'raw' => mb_substr((string) $resp, 0, 1000)];
}

/* ----------------------------------------------------------------------
 * Student side
 * -------------------------------------------------------------------- */

/* A student may open a paid exam only after registration AND a verified
 * successful payment for that exam (not refunded). */
/* One successful payment opens one attempt: a payment whose attempt was
 * not submitted yet can still be used. */
function tm_student_paid_payment(int $studentId, int $examId): ?array
{
    return tm_one('SELECT p.* FROM tm_exam_payments p WHERE p.exam_id = ? AND p.student_id = ? AND p.status = ?
                   AND NOT EXISTS (SELECT 1 FROM tm_exam_attempts a WHERE a.payment_id = p.id AND a.submitted_at IS NOT NULL)
                   ORDER BY p.id LIMIT 1', [$examId, $studentId, 'success']);
}

function tm_student_can_take(array $student, array $exam): bool
{
    if ($student['type'] !== 'student' || empty($student['registered']) || !tm_exam_open_for_students($exam)) {
        return false;
    }
    return (int) $exam['price_paise'] === 0 || tm_student_paid_payment((int) $student['id'], (int) $exam['id']) !== null;
}

function tm_student_exam(array $student, int $examId): array
{
    $exam = tm_exam_get($examId);
    if (!$exam || !tm_exam_open_for_students($exam)) {
        throw new TmNotFound('Exam not found.');
    }
    return $exam;
}

/* Creates (or reuses) a payment order. Returns what the page needs to pay. */
function tm_payment_create(array $student, int $examId, string $provider): array
{
    if ($student['type'] !== 'student' || empty($student['registered'])) {
        throw new TmForbidden('Please complete your registration before paying for an exam.');
    }
    $providers = tm_payment_providers();
    if (!isset($providers[$provider])) {
        throw new TmValidationError('This payment method is not available.', 'provider');
    }
    $exam = tm_student_exam($student, $examId);
    $amount = (int) $exam['price_paise'];
    if ($amount <= 0) {
        throw new TmConflict('This exam is free; no payment is needed.');
    }
    $sid = (int) $student['id'];
    if (tm_student_paid_payment($sid, $examId)) {
        throw new TmConflict('You have already paid for this exam.');
    }
    // Reuse an unfinished order of the same kind (stops duplicate orders on double clicks).
    $open = tm_one('SELECT * FROM tm_exam_payments WHERE exam_id = ? AND student_id = ? AND provider = ? AND status IN (?, ?) AND amount_paise = ? AND created_at > ? ORDER BY id DESC LIMIT 1',
        [$examId, $sid, $provider, 'created', 'pending_verification', $amount, tm_now(-1800)]);
    if ($open) {
        return tm_payment_checkout_data($open, $exam, $student);
    }
    $orderId = $provider . '_' . tm_random_id(10);
    $paymentId = tm_insert('tm_exam_payments', [
        'exam_id' => $examId, 'student_id' => $sid, 'teacher_id' => (int) $exam['teacher_id'], 'amount_paise' => $amount,
        'provider' => $provider, 'provider_order_id' => $orderId, 'status' => 'created',
    ]);
    if ($provider === 'razorpay') {
        $r = tm_http('POST', rtrim((string) tm_config('payments.razorpay.api_base', 'https://api.razorpay.com'), '/') . '/v1/orders',
            ['amount' => $amount, 'currency' => 'INR', 'receipt' => 'tm_' . $paymentId, 'notes' => ['tm_payment_id' => (string) $paymentId, 'exam_id' => (string) $examId]],
            [], tm_config('payments.razorpay.key_id') . ':' . tm_config('payments.razorpay.key_secret'));
        if ($r['status'] !== 200 || empty($r['data']['id']) || (int) ($r['data']['amount'] ?? 0) !== $amount) {
            tm_payment_mark_failed($paymentId, 'Razorpay order not created', null);
            throw new TmConflict('Razorpay could not start the payment. Please try again later.');
        }
        tm_update('tm_exam_payments', ['provider_order_id' => (string) $r['data']['id']], ['id' => $paymentId]);
    } elseif ($provider === 'phonepe') {
        $orderId = 'TM' . $paymentId . 'X' . strtoupper(tm_random_id(6));
        tm_update('tm_exam_payments', ['provider_order_id' => $orderId], ['id' => $paymentId]);
    }
    tm_audit('payment_created', 'payment', $paymentId, ['provider' => $provider, 'amount' => $amount, 'exam' => $examId], $student);
    return tm_payment_checkout_data(tm_one('SELECT * FROM tm_exam_payments WHERE id = ?', [$paymentId]), $exam, $student);
}

function tm_payment_checkout_data(array $p, array $exam, array $student): array
{
    $out = ['payment_id' => (int) $p['id'], 'provider' => $p['provider'], 'order_id' => $p['provider_order_id'],
            'amount_paise' => (int) $p['amount_paise'], 'amount_text' => tm_money((int) $p['amount_paise']), 'status' => $p['status']];
    if ($p['provider'] === 'razorpay') {
        $out['razorpay'] = ['key' => (string) tm_config('payments.razorpay.key_id'), 'order_id' => $p['provider_order_id'],
            'amount' => (int) $p['amount_paise'], 'currency' => 'INR', 'name' => 'Exam fee', 'description' => mb_substr((string) $exam['title'], 0, 100),
            'prefill' => ['name' => $student['name'], 'email' => $student['email']]];
    } elseif ($p['provider'] === 'upi') {
        $vpa = (string) tm_config('payments.upi.vpa', '');
        if ($vpa === '') {
            throw new TmConflict('UPI payments are not set up yet (payments.upi.vpa).');
        }
        $out['upi'] = ['vpa' => $vpa, 'payee' => (string) tm_config('payments.upi.payee_name', 'Exam portal'),
            'link' => 'upi://pay?' . http_build_query(['pa' => $vpa, 'pn' => (string) tm_config('payments.upi.payee_name', 'Exam portal'),
                'am' => number_format((int) $p['amount_paise'] / 100, 2, '.', ''), 'cu' => 'INR', 'tn' => 'Exam ' . (int) $exam['id'] . ' order ' . $p['provider_order_id'], 'tr' => $p['provider_order_id']], '', '&', PHP_QUERY_RFC3986),
            'next' => 'After paying, type the 12-digit UPI transaction ID (UTR). The admin checks it and opens the exam for you.'];
    } elseif ($p['provider'] === 'phonepe') {
        $out['phonepe'] = ['redirect_url' => tm_phonepe_start($p, $student)];
    }
    return $out;
}

/* Razorpay Checkout returns order id, payment id and signature to the page. */
function tm_razorpay_verify_checkout(array $student, string $orderId, string $paymentId, string $signature): array
{
    $secret = (string) tm_config('payments.razorpay.key_secret', '');
    $p = tm_one('SELECT * FROM tm_exam_payments WHERE provider = ? AND provider_order_id = ? AND student_id = ?', ['razorpay', $orderId, (int) $student['id']]);
    if (!$p || $secret === '') {
        throw new TmNotFound('Payment not found.');
    }
    $expected = hash_hmac('sha256', $orderId . '|' . $paymentId, $secret);
    if (!preg_match('/^pay_[A-Za-z0-9]{6,40}$/', $paymentId) || !hash_equals($expected, strtolower($signature))) {
        tm_audit('payment_bad_signature', 'payment', (int) $p['id'], ['provider' => 'razorpay'], $student);
        throw new TmForbidden('The payment could not be verified.');
    }
    return tm_payment_mark_success((int) $p['id'], ['provider_payment_id' => $paymentId], tm_principal('system', 'razorpay-checkout', 'Razorpay', ''));
}

/* UPI: the student types the UTR; the payment waits for the admin. */
function tm_upi_submit_utr(array $student, int $paymentId, string $utr): array
{
    return tm_tx(function () use ($student, $paymentId, $utr) {
        $p = tm_one('SELECT * FROM tm_exam_payments WHERE id = ? AND student_id = ? FOR UPDATE', [$paymentId, (int) $student['id']]);
        if (!$p || $p['provider'] !== 'upi') {
            throw new TmNotFound('Payment not found.');
        }
        if (!in_array($p['status'], ['created', 'pending_verification', 'failed'], true)) {
            throw new TmConflict('This payment is already ' . $p['status'] . '.');
        }
        $used = tm_val('SELECT id FROM tm_exam_payments WHERE utr = ? AND id <> ?', [$utr, $paymentId]);
        if ($used) {
            tm_audit('payment_utr_reused', 'payment', $paymentId, ['utr' => $utr, 'other' => (int) $used], $student);
            throw new TmConflict('This UPI transaction ID was already used for another payment.');
        }
        tm_update('tm_exam_payments', ['utr' => $utr, 'status' => 'pending_verification', 'failure_reason' => null], ['id' => $paymentId]);
        tm_audit('payment_utr_submitted', 'payment', $paymentId, ['utr' => $utr], $student);
        tm_notify('admin', 0, 'UPI payment to check', 'Payment #' . $paymentId . ' (' . tm_money((int) $p['amount_paise']) . '), UTR ' . $utr, 'admin/payment-management.php?status=pending_verification');
        return ['status' => 'pending_verification'];
    });
}

/* ----------------------------------------------------------------------
 * Gateway notifications (webhooks)
 * -------------------------------------------------------------------- */

/* Runs $handler once per (provider, event id) inside one transaction. If
 * the handler fails, nothing is kept, so the gateway's retry can try again. */
function tm_webhook_once(string $provider, string $eventId, string $eventType, string $rawBody, callable $handler): string
{
    try {
        return tm_tx(function () use ($provider, $eventId, $eventType, $rawBody, $handler) {
            try {
                $rowId = tm_insert('tm_webhook_events', ['provider' => $provider, 'event_id' => mb_substr($eventId, 0, 191),
                    'event_type' => mb_substr($eventType, 0, 60), 'payload_sha256' => hash('sha256', $rawBody)]);
            } catch (PDOException $e) {
                if (tm_is_duplicate($e)) {
                    return 'duplicate';
                }
                throw $e;
            }
            $result = (string) $handler();
            if ($result === 'ignored') {
                tm_update('tm_webhook_events', ['status' => 'ignored'], ['id' => $rowId]);
            }
            return $result;
        });
    } catch (TmError $e) {
        error_log('[teacher_enterprise_module] webhook ' . $provider . ' ' . $eventType . ': ' . $e->getMessage());
        throw $e;
    }
}

function tm_webhook_system(string $provider): array
{
    return tm_principal('system', $provider . '-webhook', $provider, '');
}

function tm_payment_by_order(string $provider, string $orderId): ?array
{
    return tm_one('SELECT * FROM tm_exam_payments WHERE provider = ? AND provider_order_id = ?', [$provider, $orderId]);
}

/* Razorpay: X-Razorpay-Signature = HMAC-SHA256(body, webhook secret). */
function tm_razorpay_webhook(string $raw, string $signature, string $eventIdHeader): string
{
    $secret = (string) tm_config('payments.razorpay.webhook_secret', '');
    if ($secret === '' || $signature === '' || !hash_equals(hash_hmac('sha256', $raw, $secret), strtolower($signature))) {
        throw new TmForbidden('Bad signature.');
    }
    $event = json_decode($raw, true);
    if (!is_array($event) || empty($event['event'])) {
        throw new TmValidationError('Bad payload.');
    }
    $type = (string) $event['event'];
    $eventId = $eventIdHeader !== '' ? $eventIdHeader : hash('sha256', $raw);
    return tm_webhook_once('razorpay', $eventId, $type, $raw, function () use ($event, $type) {
        $actor = tm_webhook_system('razorpay');
        $pay = $event['payload']['payment']['entity'] ?? null;
        if (in_array($type, ['payment.captured', 'order.paid'], true) && is_array($pay)) {
            $p = tm_payment_by_order('razorpay', (string) ($pay['order_id'] ?? ''));
            if (!$p) {
                return 'ignored';
            }
            if (($pay['currency'] ?? 'INR') !== 'INR') {
                tm_payment_mark_failed((int) $p['id'], 'Wrong currency', $actor);
                return 'processed';
            }
            tm_payment_mark_success((int) $p['id'], ['provider_payment_id' => (string) ($pay['id'] ?? ''), 'amount_paise' => (int) ($pay['amount'] ?? -1)], $actor);
            return 'processed';
        }
        if ($type === 'payment.failed' && is_array($pay)) {
            $p = tm_payment_by_order('razorpay', (string) ($pay['order_id'] ?? ''));
            if ($p) {
                tm_payment_mark_failed((int) $p['id'], mb_substr((string) ($pay['error_description'] ?? 'Payment failed'), 0, 200), $actor);
                return 'processed';
            }
            return 'ignored';
        }
        $refund = $event['payload']['refund']['entity'] ?? null;
        if ($type === 'refund.processed' && is_array($refund)) {
            $p = tm_one('SELECT * FROM tm_exam_payments WHERE provider = ? AND provider_payment_id = ?', ['razorpay', (string) ($refund['payment_id'] ?? '')]);
            if ($p && $p['status'] === 'success') {
                tm_payment_refund((int) $p['id'], min((int) $p['amount_paise'], (int) ($refund['amount'] ?? 0)), 'Razorpay refund ' . ($refund['id'] ?? ''), $actor);
                return 'processed';
            }
            return 'ignored';
        }
        return 'ignored';
    });
}

/* RazorpayX payouts: payout.processed / payout.failed / payout.reversed. */
function tm_razorpayx_webhook(string $raw, string $signature, string $eventIdHeader): string
{
    $secret = (string) tm_config('payouts.razorpayx.webhook_secret', '');
    if ($secret === '' || $signature === '' || !hash_equals(hash_hmac('sha256', $raw, $secret), strtolower($signature))) {
        throw new TmForbidden('Bad signature.');
    }
    $event = json_decode($raw, true);
    $type = is_array($event) ? (string) ($event['event'] ?? '') : '';
    $payout = is_array($event) ? ($event['payload']['payout']['entity'] ?? null) : null;
    if (!is_array($payout)) {
        throw new TmValidationError('Bad payload.');
    }
    $eventId = $eventIdHeader !== '' ? $eventIdHeader : hash('sha256', $raw);
    return tm_webhook_once('razorpayx', $eventId, $type, $raw, function () use ($type, $payout, $raw) {
        return tm_payout_event('razorpayx', (string) ($payout['id'] ?? ''), $type === 'payout.processed' ? 'success' : ($type === 'payout.reversed' ? 'reversed' : ($type === 'payout.failed' || $type === 'payout.rejected' ? 'failed' : '')),
            (string) ($payout['utr'] ?? ''), (int) ($payout['amount'] ?? -1), (string) ($payout['failure_reason'] ?? ($payout['status_details']['description'] ?? '')), $raw);
    });
}

/* Applies a payout provider's result to the payout and the wallet. */
function tm_payout_event(string $provider, string $providerPayoutId, string $outcome, string $reference, int $amount, string $reason, string $raw): string
{
    if ($outcome === '' || $providerPayoutId === '') {
        return 'ignored';
    }
    $pt = tm_one('SELECT * FROM tm_payout_transactions WHERE provider = ? AND provider_payout_id = ?', [$provider, $providerPayoutId]);
    if (!$pt) {
        return 'ignored';
    }
    $actor = tm_webhook_system($provider);
    if ($amount !== (int) $pt['amount_paise']) {
        tm_audit('payout_amount_mismatch', 'payout', (int) $pt['id'], ['expected' => (int) $pt['amount_paise'], 'got' => $amount], $actor);
        tm_notify('admin', 0, 'Payout amount did not match', 'Payout #' . (int) $pt['id'] . ' reported ' . tm_money($amount) . '. Nothing was changed; please check it.', 'admin/withdrawal-requests.php');
        return 'ignored';
    }
    if ($outcome === 'success') {
        if ($reference === '' || !preg_match('/^[A-Za-z0-9\-_\/]{4,60}$/', $reference)) {
            $reference = $providerPayoutId;
        }
        tm_withdraw_payout_success((int) $pt['id'], $reference, $actor, mb_substr($raw, 0, 1000));
        return 'processed';
    }
    if ($outcome === 'failed') {
        tm_withdraw_payout_failed((int) $pt['id'], $reason !== '' ? mb_substr($reason, 0, 200) : 'Transfer failed', $actor);
        return 'processed';
    }
    if ($outcome === 'reversed') {
        tm_payout_reversed((int) $pt['id'], $reason !== '' ? $reason : 'Returned by the bank', $actor);
        return 'processed';
    }
    return 'ignored';
}

/* A paid-out transfer came back from the bank: the money returns to the
 * teacher's wallet (once). */
function tm_payout_reversed(int $payoutId, string $reason, array $actor): void
{
    tm_tx(function () use ($payoutId, $reason, $actor) {
        $pt = tm_one('SELECT * FROM tm_payout_transactions WHERE id = ? FOR UPDATE', [$payoutId]);
        $w = tm_withdrawal_get((int) $pt['withdrawal_id'], true);
        if ($pt['status'] !== 'success') {
            tm_withdraw_payout_failed($payoutId, $reason, $actor);
            return;
        }
        $t = (int) $w['teacher_id'];
        $amount = (int) $w['amount_paise'];
        tm_wallet_post($t, 'withdrawal_release', $amount, 0, [['platform:payouts', 'debit', $amount], ['teacher:' . $t . ':available', 'credit', $amount]],
            'withdrawal', (int) $w['id'], 'withdrawal-reversed:' . (int) $w['id'], 'Withdrawal #' . (int) $w['id'] . ' returned by the bank: amount back', $actor['actor']);
        tm_update('tm_payout_transactions', ['status' => 'failed', 'failure_reason' => mb_substr('Reversed: ' . $reason, 0, 255)], ['id' => $payoutId]);
        tm_update('tm_withdrawal_requests', ['status' => 'failed', 'admin_note' => mb_substr('Returned by the bank: ' . $reason, 0, 500)], ['id' => (int) $w['id']]);
        tm_audit('payout_reversed', 'withdrawal', (int) $w['id'], ['payout' => $payoutId, 'amount' => $amount, 'reason' => $reason], $actor);
        tm_notify('teacher', $t, 'Transfer returned', tm_money($amount) . ' came back from the bank and is in your wallet again.', 'teacher/withdraw.php');
    });
}

/* PhonePe (v1): X-VERIFY = sha256(base64 response + salt key) + "###" + salt index. */
function tm_phonepe_start(array $p, array $student): string
{
    $mid = (string) tm_config('payments.phonepe.merchant_id', '');
    $salt = (string) tm_config('payments.phonepe.salt_key', '');
    $idx = (string) tm_config('payments.phonepe.salt_index', '1');
    if ($mid === '' || $salt === '') {
        throw new TmConflict('PhonePe is not set up.');
    }
    $host = (tm_is_https() ? 'https://' : 'http://') . (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    $payload = base64_encode(tm_json_encode([
        'merchantId' => $mid, 'merchantTransactionId' => $p['provider_order_id'], 'merchantUserId' => 'S' . (int) $p['student_id'],
        'amount' => (int) $p['amount_paise'], 'redirectUrl' => $host . tm_url('api/payment-api.php', ['action' => 'phonepe_return', 'order' => $p['provider_order_id']]),
        'redirectMode' => 'REDIRECT', 'callbackUrl' => $host . tm_url('api/payment-api.php', ['action' => 'webhook_phonepe']),
        'paymentInstrument' => ['type' => 'PAY_PAGE'],
    ]));
    $r = tm_http('POST', rtrim((string) tm_config('payments.phonepe.api_base', 'https://api.phonepe.com/apis/hermes'), '/') . '/pg/v1/pay',
        ['request' => $payload], ['X-VERIFY: ' . hash('sha256', $payload . '/pg/v1/pay' . $salt) . '###' . $idx]);
    $url = (string) ($r['data']['data']['instrumentResponse']['redirectInfo']['url'] ?? '');
    if ($r['status'] !== 200 || !preg_match('#^https://#', $url)) {
        throw new TmConflict('PhonePe could not start the payment. Please try again later.');
    }
    return $url;
}

function tm_phonepe_apply(array $resp, array $actor): string
{
    $data = $resp['data'] ?? [];
    $p = tm_payment_by_order('phonepe', (string) ($data['merchantTransactionId'] ?? ''));
    if (!$p) {
        return 'ignored';
    }
    $code = (string) ($resp['code'] ?? '');
    if ($code === 'PAYMENT_SUCCESS' && ($data['state'] ?? '') === 'COMPLETED') {
        tm_payment_mark_success((int) $p['id'], ['provider_payment_id' => (string) ($data['transactionId'] ?? ''), 'amount_paise' => (int) ($data['amount'] ?? -1)], $actor);
        return 'processed';
    }
    if (in_array($code, ['PAYMENT_ERROR', 'PAYMENT_DECLINED', 'TIMED_OUT', 'PAYMENT_CANCELLED'], true)) {
        tm_payment_mark_failed((int) $p['id'], 'PhonePe: ' . $code, $actor);
        return 'processed';
    }
    return 'ignored';   // PAYMENT_PENDING and others: wait
}

function tm_phonepe_webhook(string $raw, string $xVerify): string
{
    $salt = (string) tm_config('payments.phonepe.salt_key', '');
    $idx = (string) tm_config('payments.phonepe.salt_index', '1');
    $body = json_decode($raw, true);
    $b64 = is_array($body) ? (string) ($body['response'] ?? '') : '';
    if ($salt === '' || $b64 === '' || !hash_equals(hash('sha256', $b64 . $salt) . '###' . $idx, $xVerify)) {
        throw new TmForbidden('Bad signature.');
    }
    $resp = json_decode((string) base64_decode($b64, true), true);
    if (!is_array($resp)) {
        throw new TmValidationError('Bad payload.');
    }
    $eventId = (string) (($resp['data']['transactionId'] ?? '') . ':' . ($resp['code'] ?? '') . ':' . ($resp['data']['merchantTransactionId'] ?? ''));
    return tm_webhook_once('phonepe', $eventId, (string) ($resp['code'] ?? 'unknown'), $raw, function () use ($resp) {
        return tm_phonepe_apply($resp, tm_webhook_system('phonepe'));
    });
}

/* Asks PhonePe for the result (used after the student comes back). */
function tm_phonepe_check(array $payment): string
{
    $mid = (string) tm_config('payments.phonepe.merchant_id', '');
    $salt = (string) tm_config('payments.phonepe.salt_key', '');
    $idx = (string) tm_config('payments.phonepe.salt_index', '1');
    $path = '/pg/v1/status/' . rawurlencode($mid) . '/' . rawurlencode((string) $payment['provider_order_id']);
    $r = tm_http('GET', rtrim((string) tm_config('payments.phonepe.api_base', 'https://api.phonepe.com/apis/hermes'), '/') . $path, null,
        ['X-VERIFY: ' . hash('sha256', $path . $salt) . '###' . $idx, 'X-MERCHANT-ID: ' . $mid]);
    if ($r['status'] !== 200 || !$r['data']) {
        return 'unknown';
    }
    return tm_tx(function () use ($r) {
        return tm_phonepe_apply($r['data'], tm_principal('system', 'phonepe-status', 'PhonePe', ''));
    });
}

/* Test gateway (development/testing only): X-Mock-Signature = HMAC-SHA256(body, mock secret).
 * Body: {"id": "evt_1", "type": "payment.success" | "payment.failed" | "refund" | "payout.success" | "payout.failed" | "payout.reversed",
 *        "order_id": "...", "payment_id": "...", "amount": 1000, "payout_id": "...", "utr": "..."} */
function tm_mock_webhook(string $raw, string $signature): string
{
    $secret = (string) tm_config('payments.mock.secret', '');
    if (tm_is_production() || $secret === '') {
        throw new TmNotFound('Unknown action.');
    }
    if ($signature === '' || !hash_equals(hash_hmac('sha256', $raw, $secret), strtolower($signature))) {
        throw new TmForbidden('Bad signature.');
    }
    $e = json_decode($raw, true);
    if (!is_array($e) || empty($e['id']) || empty($e['type'])) {
        throw new TmValidationError('Bad payload.');
    }
    return tm_webhook_once('mock', (string) $e['id'], (string) $e['type'], $raw, function () use ($e, $raw) {
        $actor = tm_webhook_system('mock');
        $type = (string) $e['type'];
        if (strpos($type, 'payout.') === 0) {
            return tm_payout_event('mock', (string) ($e['payout_id'] ?? ''), substr($type, 7), (string) ($e['utr'] ?? ''), (int) ($e['amount'] ?? -1), (string) ($e['reason'] ?? ''), $raw);
        }
        $p = tm_payment_by_order('mock', (string) ($e['order_id'] ?? ''));
        if (!$p) {
            return 'ignored';
        }
        if ($type === 'payment.success') {
            tm_payment_mark_success((int) $p['id'], ['provider_payment_id' => (string) ($e['payment_id'] ?? ''), 'amount_paise' => (int) ($e['amount'] ?? -1)], $actor);
            return 'processed';
        }
        if ($type === 'payment.failed') {
            tm_payment_mark_failed((int) $p['id'], (string) ($e['reason'] ?? 'Payment failed'), $actor);
            return 'processed';
        }
        if ($type === 'refund' && $p['status'] === 'success') {
            tm_payment_refund((int) $p['id'], (int) ($e['amount'] ?? $p['amount_paise']), 'Mock refund', $actor);
            return 'processed';
        }
        return 'ignored';
    });
}

/* ----------------------------------------------------------------------
 * Admin: UPI checks and refunds
 * -------------------------------------------------------------------- */
function tm_admin_verify_upi(array $admin, int $paymentId, bool $approve, string $note): array
{
    $p = tm_one('SELECT * FROM tm_exam_payments WHERE id = ?', [$paymentId]);
    if (!$p) {
        throw new TmNotFound('Payment not found.');
    }
    if ($p['provider'] !== 'upi') {
        throw new TmConflict('Only UPI payments are checked by hand. Gateway payments are confirmed by the gateway.');
    }
    if ($p['status'] !== 'pending_verification') {
        throw new TmConflict('This payment is not waiting for a check.');
    }
    if ($approve) {
        return tm_payment_mark_success($paymentId, [], $admin);
    }
    tm_payment_mark_failed($paymentId, $note !== '' ? 'Not found in the bank statement: ' . $note : 'Not found in the bank statement', $admin);
    return ['payment' => tm_one('SELECT * FROM tm_exam_payments WHERE id = ?', [$paymentId]), 'credited' => false];
}

/* Refund: through Razorpay's API for Razorpay payments; for UPI / test
 * payments the admin returns the money and records it here. */
function tm_admin_refund(array $admin, int $paymentId, int $amountPaise, string $reason): array
{
    if (!tm_is_payout_operator($admin)) {
        throw new TmForbidden('Only a payout operator can refund.');
    }
    if (mb_strlen(trim($reason)) < 3) {
        throw new TmValidationError('Write the reason for the refund.', 'reason');
    }
    $p = tm_one('SELECT * FROM tm_exam_payments WHERE id = ?', [$paymentId]);
    if (!$p) {
        throw new TmNotFound('Payment not found.');
    }
    if ($p['status'] !== 'success') {
        throw new TmConflict('Only a successful payment can be refunded.');
    }
    if ($p['provider'] === 'razorpay') {
        $r = tm_http('POST', rtrim((string) tm_config('payments.razorpay.api_base', 'https://api.razorpay.com'), '/') . '/v1/payments/' . rawurlencode((string) $p['provider_payment_id']) . '/refund',
            ['amount' => $amountPaise, 'notes' => ['reason' => mb_substr($reason, 0, 200)]], [], tm_config('payments.razorpay.key_id') . ':' . tm_config('payments.razorpay.key_secret'));
        if ($r['status'] !== 200 || empty($r['data']['id'])) {
            throw new TmConflict('Razorpay refused the refund: ' . mb_substr((string) ($r['data']['error']['description'] ?? 'unknown error'), 0, 200));
        }
        $reason .= ' (Razorpay ' . $r['data']['id'] . ')';
    } elseif ($p['provider'] === 'phonepe') {
        $reason .= ' (refund made in the PhonePe business dashboard)';
    }
    return tm_payment_refund($paymentId, $amountPaise, $reason, $admin);
}

/* ----------------------------------------------------------------------
 * RazorpayX payouts (needs RazorpayX keys and an account number)
 * -------------------------------------------------------------------- */
function tm_razorpayx_create_payout(array $withdrawal, int $payoutId): string
{
    $key = (string) tm_config('payouts.razorpayx.key_id', '');
    $secret = (string) tm_config('payouts.razorpayx.key_secret', '');
    $accountNumber = (string) tm_config('payouts.razorpayx.account_number', '');
    if ($key === '' || $secret === '' || $accountNumber === '') {
        throw new RuntimeException('RazorpayX is not set up (payouts.razorpayx.*).');
    }
    $base = rtrim((string) tm_config('payouts.razorpayx.api_base', 'https://api.razorpay.com'), '/');
    $auth = $key . ':' . $secret;
    $acc = tm_one('SELECT * FROM tm_payout_accounts WHERE id = ?', [(int) $withdrawal['payout_account_id']]);
    $teacher = tm_one('SELECT * FROM tm_teacher_profiles WHERE id = ?', [(int) $withdrawal['teacher_id']]);
    $fundId = (string) ($acc['provider_fund_account_id'] ?? '');
    if ($fundId === '') {
        $c = tm_http('POST', $base . '/v1/contacts', ['name' => mb_substr((string) $teacher['name'], 0, 50), 'email' => (string) $teacher['email'],
            'type' => 'vendor', 'reference_id' => 'tm_teacher_' . (int) $teacher['id']], [], $auth);
        if (!in_array($c['status'], [200, 201], true) || empty($c['data']['id'])) {
            throw new RuntimeException('Contact not created');
        }
        $fund = $acc['method'] === 'upi'
            ? ['contact_id' => $c['data']['id'], 'account_type' => 'vpa', 'vpa' => ['address' => (string) $acc['upi_id']]]
            : ['contact_id' => $c['data']['id'], 'account_type' => 'bank_account', 'bank_account' => ['name' => (string) $acc['account_holder'],
               'ifsc' => (string) $acc['ifsc'], 'account_number' => (string) tm_decrypt($acc['account_number_enc'])]];
        $f = tm_http('POST', $base . '/v1/fund_accounts', $fund, [], $auth);
        if (!in_array($f['status'], [200, 201], true) || empty($f['data']['id'])) {
            throw new RuntimeException('Fund account not created');
        }
        $fundId = (string) $f['data']['id'];
        tm_update('tm_payout_accounts', ['provider_fund_account_id' => $fundId], ['id' => (int) $acc['id']]);
    }
    $r = tm_http('POST', $base . '/v1/payouts', [
        'account_number' => $accountNumber, 'fund_account_id' => $fundId, 'amount' => (int) $withdrawal['amount_paise'], 'currency' => 'INR',
        'mode' => $acc['method'] === 'upi' ? 'UPI' : 'IMPS', 'purpose' => 'payout', 'queue_if_low_balance' => true,
        'reference_id' => 'tm_wd_' . (int) $withdrawal['id'], 'narration' => 'Teacher earnings',
    ], ['X-Payout-Idempotency: tm-payout-' . $payoutId], $auth);
    if (!in_array($r['status'], [200, 201], true) || empty($r['data']['id'])) {
        throw new RuntimeException((string) ($r['data']['error']['description'] ?? 'Payout not created'));
    }
    return (string) $r['data']['id'];
}
