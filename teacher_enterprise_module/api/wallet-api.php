<?php
/*
 * Wallet API: a teacher's own wallet, transactions, statements and payout
 * accounts; the admin's wallet list, adjustments and reconciliation.
 * Nobody can set a balance: every change is a ledger transaction.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';

function tm_wallet_summary(int $teacherId): array
{
    $w = tm_wallet_get($teacherId);
    return [
        'balance_paise' => (int) $w['balance_paise'],
        'available_paise' => tm_wallet_available($w),
        'reserved_paise' => (int) $w['reserved_paise'],
        'total_earned_paise' => (int) $w['total_earned_paise'],
        'total_withdrawn_paise' => (int) $w['total_withdrawn_paise'],
        'total_adjusted_paise' => (int) $w['total_adjusted_paise'],
        'earnings' => tm_earnings_summary($teacherId),
        'settings' => tm_commission_settings(null, $teacherId),
    ];
}

function tm_list_wallet_transactions(int $teacherId, array $filters = []): array
{
    $list = tm_list_params(['created' => 't.id', 'amount' => 't.balance_change'], 'created', 'desc', 25);
    $where = ['t.teacher_id = ?'];
    $params = [$teacherId];
    $types = ['commission', 'commission_reversal', 'withdrawal_hold', 'withdrawal_release', 'withdrawal_payout', 'adjustment'];
    if (!empty($filters['type']) && in_array($filters['type'], $types, true)) {
        $where[] = 't.txn_type = ?';
        $params[] = $filters['type'];
    }
    $from = tm_v_date($filters, 'from');
    $to = tm_v_date($filters, 'to');
    if ($from) {
        $where[] = 't.created_at >= ?';
        $params[] = $from;
    }
    if ($to) {
        $where[] = 't.created_at < ?';
        $params[] = gmdate('Y-m-d H:i:s', strtotime($to . ' UTC') + 86400);
    }
    if ($list['q'] !== '') {
        $where[] = 't.description LIKE ?';
        $params[] = tm_like($list['q']);
    }
    $result = tm_paged('SELECT t.*', 'FROM tm_wallet_transactions t WHERE ' . implode(' AND ', $where), $params, $list);
    $result['list'] = $list;
    return $result;
}

function tm_txn_label(string $type): string
{
    $labels = ['commission' => 'Exam earning', 'commission_reversal' => 'Refund taken back', 'withdrawal_hold' => 'Withdrawal held',
               'withdrawal_release' => 'Withdrawal returned', 'withdrawal_payout' => 'Paid out', 'adjustment' => 'Admin adjustment'];
    return $labels[$type] ?? $type;
}

function tm_statement_csv(int $teacherId, array $in): void
{
    $from = tm_v_date($in, 'from') ?: '1970-01-01 00:00:00';
    $to = tm_v_date($in, 'to');
    $toEnd = $to ? gmdate('Y-m-d H:i:s', strtotime($to . ' UTC') + 86400) : '2999-01-01 00:00:00';
    $rows = tm_all('SELECT * FROM tm_wallet_transactions WHERE teacher_id = ? AND created_at >= ? AND created_at < ? ORDER BY id LIMIT 20000', [$teacherId, $from, $toEnd]);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="wallet-statement-' . $teacherId . '.csv"');
    $out = fopen('php://output', 'wb');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Date (IST)', 'Type', 'Description', 'Change (INR)', 'Held change (INR)', 'Balance after (INR)', 'Held after (INR)', 'Reference'], ',', '"', '');
    foreach ($rows as $r) {
        fputcsv($out, array_map('tm_csv_cell', [tm_time($r['created_at'], 'Y-m-d H:i'), tm_txn_label($r['txn_type']), $r['description'],
            number_format((int) $r['balance_change'] / 100, 2, '.', ''), number_format((int) $r['reserved_change'] / 100, 2, '.', ''),
            number_format((int) $r['balance_after'] / 100, 2, '.', ''), number_format((int) $r['reserved_after'] / 100, 2, '.', ''),
            $r['reference_type'] . ' #' . $r['reference_id']]), ',', '"', '');
    }
    fclose($out);
}

function tm_list_wallets(array $admin): array
{
    if (!tm_is_admin($admin)) {
        throw new TmForbidden('Only the admin sees all wallets.');
    }
    $list = tm_list_params(['balance' => 'balance', 'earned' => 'earned', 'teacher' => 't.name', 'reserved' => 'reserved'], 'balance');
    $where = ['1 = 1'];
    $params = [];
    if ($list['q'] !== '') {
        $where[] = '(t.name LIKE ? OR t.email LIKE ?)';
        array_push($params, tm_like($list['q']), tm_like($list['q']));
    }
    $result = tm_paged('SELECT t.id teacher_id, t.name, t.email, t.status, COALESCE(w.balance_paise, 0) balance, COALESCE(w.reserved_paise, 0) reserved,
        COALESCE(w.total_earned_paise, 0) earned, COALESCE(w.total_withdrawn_paise, 0) withdrawn, COALESCE(w.total_adjusted_paise, 0) adjusted, w.updated_at',
        'FROM tm_teacher_profiles t LEFT JOIN tm_wallets w ON w.teacher_id = t.id WHERE ' . implode(' AND ', $where), $params, $list);
    $result['list'] = $list;
    $result['totals'] = tm_one('SELECT COALESCE(SUM(balance_paise),0) balance, COALESCE(SUM(reserved_paise),0) reserved, COALESCE(SUM(total_earned_paise),0) earned, COALESCE(SUM(total_withdrawn_paise),0) withdrawn FROM tm_wallets');
    return $result;
}

function tm_wallet_routes(): array
{
    return [
        'wallet' => ['roles' => ['teacher'], 'method' => 'GET', 'handler' => function ($in, $user) {
            return tm_wallet_summary(tm_teacher_id($user));
        }],
        'transactions' => ['roles' => ['teacher', 'admin'], 'method' => 'GET', 'handler' => function ($in, $user) {
            $t = tm_is_admin($user) ? tm_v_id($in, 'teacher_id', 'Teacher') : tm_teacher_id($user);
            return tm_list_wallet_transactions($t, $in);
        }],
        'statement' => ['roles' => ['teacher', 'admin'], 'method' => 'GET', 'raw' => true, 'rate' => [30, 3600], 'handler' => function ($in, $user) {
            $t = tm_is_admin($user) ? tm_v_id($in, 'teacher_id', 'Teacher') : tm_teacher_id($user);
            tm_statement_csv($t, $in);
        }],
        'earnings_daily' => ['roles' => ['teacher'], 'method' => 'GET', 'handler' => function ($in, $user) {
            return tm_earnings_daily(tm_teacher_id($user), tm_v_int($in, 'days', 7, 366, 30, 'Days'));
        }],
        'earnings_by_exam' => ['roles' => ['teacher'], 'method' => 'GET', 'handler' => function ($in, $user) {
            return tm_earnings_by_exam(tm_teacher_id($user));
        }],
        'payout_accounts' => ['roles' => ['teacher'], 'method' => 'GET', 'handler' => function ($in, $user) {
            return array_map(function ($a) {
                return ['id' => (int) $a['id'], 'method' => $a['method'], 'label' => $a['label'], 'text' => tm_payout_account_text($a), 'is_default' => (bool) $a['is_default']];
            }, tm_all('SELECT * FROM tm_payout_accounts WHERE teacher_id = ? AND status = ? ORDER BY is_default DESC, id', [tm_teacher_id($user), 'active']));
        }],
        'payout_account_add' => ['roles' => ['teacher'], 'rate' => [20, 3600], 'handler' => function ($in, $user) {
            $id = tm_payout_account_save($user, $in);
            return ['id' => $id, 'message' => 'Payout account saved.'];
        }],
        'payout_account_remove' => ['roles' => ['teacher'], 'handler' => function ($in, $user) {
            tm_payout_account_remove($user, tm_v_id($in, 'id'));
            return ['message' => 'Payout account removed.'];
        }],
        'payout_account_default' => ['roles' => ['teacher'], 'handler' => function ($in, $user) {
            $acc = tm_payout_account_require($user, tm_v_id($in, 'id'));
            tm_tx(function () use ($acc, $user) {
                tm_exec('UPDATE tm_payout_accounts SET is_default = 0 WHERE teacher_id = ?', [(int) $acc['teacher_id']]);
                tm_update('tm_payout_accounts', ['is_default' => 1], ['id' => (int) $acc['id']]);
                tm_audit('payout_account_default', 'payout_account', (int) $acc['id'], [], $user);
            });
            return ['message' => 'Default payout account changed.'];
        }],
        /* ---- admin ---- */
        'wallets' => ['roles' => ['admin'], 'method' => 'GET', 'handler' => function ($in, $user) {
            return tm_list_wallets($user);
        }],
        'teacher_wallet' => ['roles' => ['admin'], 'method' => 'GET', 'handler' => function ($in, $user) {
            $t = tm_v_id($in, 'teacher_id', 'Teacher');
            if (!tm_val('SELECT id FROM tm_teacher_profiles WHERE id = ?', [$t])) {
                throw new TmNotFound('Teacher not found.');
            }
            return tm_wallet_summary($t);
        }],
        'adjust' => ['roles' => ['admin'], 'rate' => [60, 3600], 'handler' => function ($in, $user) {
            $sign = tm_v_enum($in, 'direction', ['credit', 'debit'], null, 'Direction') === 'debit' ? -1 : 1;
            $amount = tm_v_rupees($in, 'amount', 1, 10000000);
            $reason = (string) tm_v_text($in, 'reason', 5, 200, true, false, 'Reason');
            $txn = tm_wallet_adjust($user, tm_v_id($in, 'teacher_id', 'Teacher'), $sign * $amount, $reason);
            return ['wallet_txn_id' => $txn, 'message' => 'Wallet adjusted by ' . ($sign > 0 ? '+' : '-') . tm_money($amount) . '. The change is in the audit log.'];
        }],
        'reconcile' => ['roles' => ['admin'], 'method' => 'GET', 'handler' => function ($in, $user) {
            $problems = tm_wallet_reconcile();
            tm_audit('wallet_reconcile', 'wallets', 'all', ['problems' => count($problems)], $user);
            return ['ok' => !$problems, 'problems' => $problems, 'message' => $problems ? count($problems) . ' problem(s) found.' : 'Every wallet matches the ledger.'];
        }],
    ];
}

tm_api_main(__FILE__, 'tm_wallet_routes');
