<?php
/*
 * Payment API: students pay for exams; gateways send signed notifications
 * (webhooks); the admin checks UPI payments and refunds. A commission is
 * created only when a payment is verified as successful, and only once.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';

function tm_list_payments(array $user, array $filters = []): array
{
    $list = tm_list_params(['created' => 'p.id', 'amount' => 'p.amount_paise', 'status' => 'p.status', 'exam' => 'e.title'], 'created');
    $where = ['1 = 1'];
    $params = [];
    if (!tm_is_admin($user)) {
        $where[] = 'p.teacher_id = ?';
        $params[] = tm_teacher_id($user);
        $where[] = "p.status IN ('success', 'refunded')";
    } elseif (!empty($filters['teacher_id'])) {
        $where[] = 'p.teacher_id = ?';
        $params[] = (int) $filters['teacher_id'];
    }
    foreach (['status' => ['created', 'pending_verification', 'success', 'failed', 'refunded'], 'provider' => ['upi', 'razorpay', 'phonepe', 'mock']] as $key => $allowed) {
        if (!empty($filters[$key]) && in_array($filters[$key], $allowed, true)) {
            $where[] = 'p.' . $key . ' = ?';
            $params[] = $filters[$key];
        }
    }
    if (!empty($filters['exam_id'])) {
        $where[] = 'p.exam_id = ?';
        $params[] = (int) $filters['exam_id'];
    }
    $from = tm_v_date($filters, 'from');
    $to = tm_v_date($filters, 'to');
    if ($from) {
        $where[] = 'p.created_at >= ?';
        $params[] = $from;
    }
    if ($to) {
        $where[] = 'p.created_at < ?';
        $params[] = gmdate('Y-m-d H:i:s', strtotime($to . ' UTC') + 86400);
    }
    if ($list['q'] !== '') {
        $where[] = '(p.provider_order_id LIKE ? OR p.provider_payment_id LIKE ? OR p.utr LIKE ? OR s.name LIKE ? OR e.title LIKE ?)';
        array_push($params, tm_like($list['q']), tm_like($list['q']), tm_like($list['q']), tm_like($list['q']), tm_like($list['q']));
    }
    $result = tm_paged('SELECT p.*, e.title exam_title, s.name student_name, t.name teacher_name,
        (SELECT c.teacher_paise FROM tm_teacher_commissions c WHERE c.payment_id = p.id AND c.kind = \'credit\') teacher_share',
        'FROM tm_exam_payments p JOIN tm_teacher_exams e ON e.id = p.exam_id JOIN tm_students s ON s.id = p.student_id
         JOIN tm_teacher_profiles t ON t.id = p.teacher_id WHERE ' . implode(' AND ', $where), $params, $list);
    if (!tm_is_admin($user)) {
        foreach ($result['rows'] as &$r) {
            unset($r['utr'], $r['provider_payment_id'], $r['verified_by']);
            $r['student_name'] = mb_substr((string) $r['student_name'], 0, 1) . '•••';
        }
        unset($r);
    }
    $result['list'] = $list;
    return $result;
}

function tm_raw_body(): string
{
    $raw = (string) file_get_contents('php://input');
    if (strlen($raw) > 262144) {
        throw new TmValidationError('Payload too large.');
    }
    return $raw;
}

function tm_payment_routes(): array
{
    $webhookRate = [600, 60];
    return [
        'providers' => ['roles' => ['student'], 'method' => 'GET', 'handler' => function ($in, $user) {
            return tm_payment_providers();
        }],
        'create' => ['roles' => ['student'], 'rate' => [30, 600], 'handler' => function ($in, $user) {
            $data = tm_payment_create($user, tm_v_id($in, 'exam_id', 'Exam'), tm_v_enum($in, 'provider', ['upi', 'razorpay', 'phonepe', 'mock'], null, 'Payment method'));
            if (isset($in['_redirect']) && !empty($data['phonepe']['redirect_url'])) {
                $data['external_redirect'] = $data['phonepe']['redirect_url'];   // a page form goes straight to PhonePe
            }
            return $data + ['message' => 'Payment started: ' . $data['amount_text'] . '.'];
        }],
        'status' => ['roles' => ['student'], 'method' => 'GET', 'handler' => function ($in, $user) {
            $p = tm_one('SELECT id, exam_id, status, amount_paise, provider, failure_reason FROM tm_exam_payments WHERE id = ? AND student_id = ?', [tm_v_id($in, 'payment_id'), (int) $user['id']]);
            if (!$p) {
                throw new TmNotFound('Payment not found.');
            }
            return $p;
        }],
        'razorpay_verify' => ['roles' => ['student'], 'rate' => [30, 600], 'handler' => function ($in, $user) {
            $r = tm_razorpay_verify_checkout($user, (string) ($in['razorpay_order_id'] ?? ''), (string) ($in['razorpay_payment_id'] ?? ''), (string) ($in['razorpay_signature'] ?? ''));
            return ['status' => $r['payment']['status'], 'message' => $r['payment']['status'] === 'success' ? 'Payment confirmed. The exam is open for you.' : 'The payment could not be confirmed.'];
        }],
        'upi_utr' => ['roles' => ['student'], 'rate' => [10, 600], 'handler' => function ($in, $user) {
            $r = tm_upi_submit_utr($user, tm_v_id($in, 'payment_id'), tm_v_utr($in, 'utr'));
            return $r + ['message' => 'Thank you. The admin will check the payment and open the exam.'];
        }],
        'mock_pay' => ['roles' => ['student'], 'handler' => function ($in, $user) {
            if (tm_is_production() || !tm_config('payments.mock.secret')) {
                throw new TmNotFound('Unknown action.');
            }
            $p = tm_one('SELECT * FROM tm_exam_payments WHERE id = ? AND student_id = ? AND provider = ?', [tm_v_id($in, 'payment_id'), (int) $user['id'], 'mock']);
            if (!$p) {
                throw new TmNotFound('Payment not found.');
            }
            $actor = tm_principal('system', 'mock-checkout', 'Test gateway', '');
            if (tm_v_enum($in, 'outcome', ['success', 'failed'], 'success') === 'failed') {
                tm_payment_mark_failed((int) $p['id'], 'Test payment failed', $actor);
                return ['status' => 'failed', 'message' => 'Test payment failed. Nothing was charged.'];
            }
            $r = tm_payment_mark_success((int) $p['id'], ['provider_payment_id' => 'mockpay_' . tm_random_id(6), 'amount_paise' => (int) $p['amount_paise']], $actor);
            return ['status' => $r['payment']['status'], 'message' => 'Test payment successful. The exam is open for you.'];
        }],
        'phonepe_return' => ['roles' => ['student'], 'method' => 'GET', 'raw' => true, 'handler' => function ($in, $user) {
            $p = tm_one('SELECT * FROM tm_exam_payments WHERE provider = ? AND provider_order_id = ? AND student_id = ?', ['phonepe', (string) ($in['order'] ?? ''), (int) $user['id']]);
            if ($p && $p['status'] === 'created') {
                try {
                    tm_phonepe_check($p);
                } catch (Throwable $e) {
                    error_log('[teacher_enterprise_module] PhonePe status: ' . $e->getMessage());
                }
            }
            tm_redirect(tm_url('student/index.php', $p ? ['exam' => (int) $p['exam_id']] : []));
        }],
        /* ---- gateway notifications (no sign-in; the signature decides) ---- */
        'webhook_razorpay' => ['public' => true, 'rate' => $webhookRate, 'handler' => function ($in, $user) {
            return ['result' => tm_razorpay_webhook(tm_raw_body(), (string) ($_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? ''), (string) ($_SERVER['HTTP_X_RAZORPAY_EVENT_ID'] ?? ''))];
        }],
        'webhook_razorpayx' => ['public' => true, 'rate' => $webhookRate, 'handler' => function ($in, $user) {
            return ['result' => tm_razorpayx_webhook(tm_raw_body(), (string) ($_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? ''), (string) ($_SERVER['HTTP_X_RAZORPAY_EVENT_ID'] ?? ''))];
        }],
        'webhook_phonepe' => ['public' => true, 'rate' => $webhookRate, 'handler' => function ($in, $user) {
            return ['result' => tm_phonepe_webhook(tm_raw_body(), (string) ($_SERVER['HTTP_X_VERIFY'] ?? ''))];
        }],
        'webhook_mock' => ['public' => true, 'rate' => $webhookRate, 'handler' => function ($in, $user) {
            return ['result' => tm_mock_webhook(tm_raw_body(), (string) ($_SERVER['HTTP_X_MOCK_SIGNATURE'] ?? ''))];
        }],
        /* ---- teacher: payments for their own exams ---- */
        'my_payments' => ['roles' => ['teacher'], 'method' => 'GET', 'handler' => function ($in, $user) {
            return tm_list_payments($user, $in);
        }],
        /* ---- admin ---- */
        'list' => ['roles' => ['admin'], 'method' => 'GET', 'handler' => function ($in, $user) {
            return tm_list_payments($user, $in);
        }],
        'verify_upi' => ['roles' => ['admin'], 'handler' => function ($in, $user) {
            $approve = tm_v_enum($in, 'decision', ['approve', 'reject'], null, 'Decision') === 'approve';
            $r = tm_admin_verify_upi($user, tm_v_id($in, 'id'), $approve, (string) tm_v_text($in, 'note', 1, 200, false));
            return ['status' => $r['payment']['status'], 'message' => $approve ? 'Payment confirmed. The teacher\'s share was added to their wallet.' : 'Payment refused.'];
        }],
        'refund' => ['roles' => ['admin'], 'handler' => function ($in, $user) {
            $p = tm_one('SELECT amount_paise FROM tm_exam_payments WHERE id = ?', [tm_v_id($in, 'id')]);
            if (!$p) {
                throw new TmNotFound('Payment not found.');
            }
            $amount = isset($in['amount']) && $in['amount'] !== '' ? tm_v_rupees($in, 'amount', 1, (int) $p['amount_paise']) : (int) $p['amount_paise'];
            $r = tm_admin_refund($user, tm_v_id($in, 'id'), $amount, (string) tm_v_text($in, 'reason', 3, 200, true, false, 'Reason'));
            return ['teacher_back' => $r['teacher_back'] ?? 0, 'message' => $r['duplicate'] ?? false ? 'Already refunded.' : 'Refund recorded. ' . tm_money((int) ($r['teacher_back'] ?? 0)) . ' was taken back from the teacher\'s wallet.'];
        }],
    ];
}

tm_api_main(__FILE__, 'tm_payment_routes');
