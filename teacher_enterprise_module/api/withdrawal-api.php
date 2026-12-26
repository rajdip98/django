<?php
/*
 * Withdrawal API. Teacher: ask (the amount is held at once), cancel, list.
 * Admin: approve, refuse, send (manual / RazorpayX / mock), confirm with
 * the bank reference, mark failed. The wallet balance goes down only when
 * the transfer is confirmed.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';

function tm_list_withdrawals(array $user, array $filters = []): array
{
    $list = tm_list_params(['created' => 'w.id', 'amount' => 'w.amount_paise', 'status' => 'w.status', 'teacher' => 't.name'], 'created');
    $where = ['1 = 1'];
    $params = [];
    if (!tm_is_admin($user)) {
        $where[] = 'w.teacher_id = ?';
        $params[] = tm_teacher_id($user);
    } elseif (!empty($filters['teacher_id'])) {
        $where[] = 'w.teacher_id = ?';
        $params[] = (int) $filters['teacher_id'];
    }
    $status = (string) ($filters['status'] ?? '');
    if ($status === 'open') {
        $where[] = "w.status IN ('pending', 'approved', 'processing')";
    } elseif (in_array($status, ['pending', 'approved', 'processing', 'paid', 'rejected', 'cancelled', 'failed'], true)) {
        $where[] = 'w.status = ?';
        $params[] = $status;
    }
    if ($list['q'] !== '') {
        $where[] = '(t.name LIKE ? OR w.reference_id LIKE ? OR w.account_snapshot LIKE ?)';
        array_push($params, tm_like($list['q']), tm_like($list['q']), tm_like($list['q']));
    }
    $result = tm_paged('SELECT w.*, t.name teacher_name, (SELECT pt.provider FROM tm_payout_transactions pt WHERE pt.withdrawal_id = w.id ORDER BY pt.id DESC LIMIT 1) payout_provider,
        (SELECT pt.status FROM tm_payout_transactions pt WHERE pt.withdrawal_id = w.id ORDER BY pt.id DESC LIMIT 1) payout_status',
        'FROM tm_withdrawal_requests w JOIN tm_teacher_profiles t ON t.id = w.teacher_id WHERE ' . implode(' AND ', $where), $params, $list);
    $result['list'] = $list;
    return $result;
}

/* Full payout details for the operator (decrypted account number). */
function tm_withdrawal_payout_details(array $admin, int $id): array
{
    if (!tm_is_payout_operator($admin)) {
        throw new TmForbidden('Only a payout operator sees the full account details.');
    }
    $w = tm_withdrawal_get($id);
    $acc = tm_one('SELECT * FROM tm_payout_accounts WHERE id = ?', [(int) $w['payout_account_id']]);
    tm_audit('payout_details_viewed', 'withdrawal', $id, [], $admin);
    return ['method' => $acc['method'], 'upi_id' => $acc['upi_id'], 'account_holder' => $acc['account_holder'],
            'account_number' => $acc['method'] === 'bank' ? tm_decrypt($acc['account_number_enc']) : null, 'ifsc' => $acc['ifsc'],
            'bank_name' => $acc['bank_name'], 'amount' => tm_money((int) $w['amount_paise'])];
}

function tm_withdrawal_routes(): array
{
    return [
        'mine' => ['roles' => ['teacher'], 'method' => 'GET', 'handler' => function ($in, $user) {
            return tm_list_withdrawals($user, $in);
        }],
        'request' => ['roles' => ['teacher'], 'rate' => [20, 3600], 'handler' => function ($in, $user) {
            $amount = tm_v_rupees($in, 'amount', 1, 100000000);
            $result = tm_withdraw_request($user, $amount, tm_v_id($in, 'payout_account_id', 'Payout account'),
                (string) ($in['idempotency_key'] ?? ''), (string) tm_v_text($in, 'note', 1, 255, false));
            return ['withdrawal' => ['id' => (int) $result['withdrawal']['id'], 'status' => $result['withdrawal']['status'], 'amount_paise' => (int) $result['withdrawal']['amount_paise']],
                    'duplicate' => $result['duplicate'],
                    'message' => $result['duplicate'] ? 'This request was already sent.' : 'Request sent. ' . tm_money($amount) . ' is held until the admin pays it.'];
        }],
        'cancel' => ['roles' => ['teacher'], 'handler' => function ($in, $user) {
            tm_withdraw_cancel($user, tm_v_id($in, 'id'));
            return ['message' => 'Request cancelled. The money is available again.'];
        }],
        /* ---- admin ---- */
        'list' => ['roles' => ['admin'], 'method' => 'GET', 'handler' => function ($in, $user) {
            return tm_list_withdrawals($user, $in);
        }],
        'details' => ['roles' => ['admin'], 'method' => 'GET', 'handler' => function ($in, $user) {
            return tm_withdrawal_payout_details($user, tm_v_id($in, 'id'));
        }],
        'approve' => ['roles' => ['admin'], 'handler' => function ($in, $user) {
            tm_withdraw_approve($user, tm_v_id($in, 'id'), (string) tm_v_text($in, 'note', 1, 500, false));
            return ['message' => 'Approved. Now send the money.'];
        }],
        'reject' => ['roles' => ['admin'], 'handler' => function ($in, $user) {
            tm_withdraw_reject($user, tm_v_id($in, 'id'), (string) tm_v_text($in, 'note', 3, 500, true, false, 'Reason'));
            return ['message' => 'Refused. The money is back in the teacher\'s wallet.'];
        }],
        'start_payout' => ['roles' => ['admin'], 'rate' => [60, 3600], 'handler' => function ($in, $user) {
            $provider = isset($in['provider']) && $in['provider'] !== '' ? tm_v_enum($in, 'provider', ['manual', 'razorpayx', 'mock'], null, 'Provider') : null;
            return tm_withdraw_start_payout($user, tm_v_id($in, 'id'), $provider);
        }],
        'confirm_paid' => ['roles' => ['admin'], 'handler' => function ($in, $user) {
            tm_withdraw_confirm_manual($user, tm_v_id($in, 'id'), tm_v_reference($in, 'reference'));
            return ['message' => 'Marked as paid. The teacher\'s wallet is updated.'];
        }],
        'mark_failed' => ['roles' => ['admin'], 'handler' => function ($in, $user) {
            tm_withdraw_fail_manual($user, tm_v_id($in, 'id'), (string) tm_v_text($in, 'reason', 3, 255, true, false, 'Reason'));
            return ['message' => 'Marked as failed. The money is back in the teacher\'s wallet.'];
        }],
    ];
}

tm_api_main(__FILE__, 'tm_withdrawal_routes');
