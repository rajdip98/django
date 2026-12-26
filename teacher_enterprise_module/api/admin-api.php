<?php
/*
 * Admin API: dashboard numbers, revenue reports, commission settings,
 * audit logs (with the hash-chain check) and CSV exports.
 */
declare(strict_types=1);
require_once dirname(__DIR__) . '/includes/helpers.php';

function tm_admin_stats(): array
{
    $c = function (string $sql, array $p = []) {
        return (int) tm_val($sql, $p);
    };
    $revenue = tm_one("SELECT COALESCE(SUM(platform_paise),0) platform, COALESCE(SUM(teacher_paise),0) teacher, COALESCE(SUM(gross_paise),0) gross FROM tm_teacher_commissions");
    $wallets = tm_one('SELECT COALESCE(SUM(balance_paise),0) balance, COALESCE(SUM(reserved_paise),0) reserved FROM tm_wallets');
    return [
        'teachers' => $c('SELECT COUNT(*) FROM tm_teacher_profiles'),
        'teachers_active' => $c("SELECT COUNT(*) FROM tm_teacher_profiles WHERE status = 'active'"),
        'teachers_pending' => $c("SELECT COUNT(*) FROM tm_teacher_profiles WHERE status = 'pending'"),
        'banks' => $c('SELECT COUNT(*) FROM tm_question_banks'),
        'questions' => $c('SELECT COUNT(*) FROM tm_questions WHERE deleted_at IS NULL'),
        'questions_pending' => $c("SELECT COUNT(*) FROM tm_questions WHERE deleted_at IS NULL AND status = 'pending'"),
        'banks_locked' => $c("SELECT COUNT(*) FROM tm_question_banks b WHERE EXISTS (SELECT 1 FROM tm_question_locks l WHERE l.active_guard = 1 AND ((l.target_type = 'bank' AND l.target_id = b.id) OR (l.target_type = 'teacher' AND l.target_id = b.teacher_id)))"),
        'exams' => $c('SELECT COUNT(*) FROM tm_teacher_exams WHERE deleted_at IS NULL'),
        'exams_pending' => $c("SELECT COUNT(*) FROM tm_teacher_exams WHERE deleted_at IS NULL AND status = 'pending'"),
        'payments_success' => $c("SELECT COUNT(*) FROM tm_exam_payments WHERE status IN ('success', 'refunded')"),
        'payments_to_check' => $c("SELECT COUNT(*) FROM tm_exam_payments WHERE status = 'pending_verification'"),
        'gross_paise' => (int) $revenue['gross'],
        'platform_revenue_paise' => (int) $revenue['platform'],
        'teacher_commission_paise' => (int) $revenue['teacher'],
        'wallet_balance_paise' => (int) $wallets['balance'],
        'wallet_reserved_paise' => (int) $wallets['reserved'],
        'withdrawals_pending' => $c("SELECT COUNT(*) FROM tm_withdrawal_requests WHERE status IN ('pending', 'approved', 'processing')"),
        'withdrawals_pending_paise' => (int) tm_val("SELECT COALESCE(SUM(amount_paise),0) FROM tm_withdrawal_requests WHERE status IN ('pending', 'approved', 'processing')"),
        'payouts_completed' => $c("SELECT COUNT(*) FROM tm_withdrawal_requests WHERE status = 'paid'"),
        'payouts_completed_paise' => (int) tm_val("SELECT COALESCE(SUM(amount_paise),0) FROM tm_withdrawal_requests WHERE status = 'paid'"),
        'access_requests_pending' => $c("SELECT COUNT(*) FROM tm_access_requests WHERE status = 'pending'"),
    ];
}

/* Revenue per teacher for a date range. */
/* $fromUtc / $toEndUtc: UTC bounds (from tm_v_date and tm_day_end). */
function tm_revenue_by_teacher(?string $fromUtc, ?string $toEndUtc): array
{
    $params = [$fromUtc ?: '1970-01-01 00:00:00', $toEndUtc ?: '2999-01-01 00:00:00'];
    return tm_all("SELECT t.id, t.name, COUNT(DISTINCT CASE WHEN c.kind = 'credit' THEN c.payment_id END) payments, COALESCE(SUM(c.gross_paise),0) gross,
        COALESCE(SUM(c.teacher_paise),0) teacher, COALESCE(SUM(c.platform_paise),0) platform
        FROM tm_teacher_commissions c JOIN tm_teacher_profiles t ON t.id = c.teacher_id WHERE c.created_at >= ? AND c.created_at < ?
        GROUP BY t.id, t.name ORDER BY gross DESC LIMIT 500", $params);
}

function tm_list_audit(array $filters = []): array
{
    $list = tm_list_params(['time' => 'a.id', 'action' => 'a.action'], 'time', 'desc', 50);
    $where = ['1 = 1'];
    $params = [];
    foreach (['actor_type' => ['admin', 'teacher', 'student', 'system', 'service']] as $key => $allowed) {
        if (!empty($filters[$key]) && in_array($filters[$key], $allowed, true)) {
            $where[] = 'a.' . $key . ' = ?';
            $params[] = $filters[$key];
        }
    }
    // "event" = the logged action (the word "action" is the API's own command name)
    if (!empty($filters['event']) && is_string($filters['event']) && preg_match('/^[a-z_]{2,60}$/', $filters['event'])) {
        $where[] = 'a.action = ?';
        $params[] = $filters['event'];
    }
    if (!empty($filters['target_type']) && preg_match('/^[a-z_]{2,40}$/', (string) $filters['target_type'])) {
        $where[] = 'a.target_type = ?';
        $params[] = $filters['target_type'];
        if (isset($filters['target_id']) && $filters['target_id'] !== '') {
            $where[] = 'a.target_id = ?';
            $params[] = mb_substr((string) $filters['target_id'], 0, 64);
        }
    }
    $from = tm_v_date($filters, 'from');
    $to = tm_v_date($filters, 'to');
    if ($from) {
        $where[] = 'a.created_at >= ?';
        $params[] = $from;
    }
    if ($to) {
        $where[] = 'a.created_at < ?';
        $params[] = gmdate('Y-m-d H:i:s', strtotime($to . ' UTC') + 86400);
    }
    if ($list['q'] !== '') {
        $where[] = '(a.actor_id LIKE ? OR a.details LIKE ? OR a.target_id LIKE ?)';
        array_push($params, tm_like($list['q']), tm_like($list['q']), tm_like($list['q']));
    }
    $result = tm_paged('SELECT a.id, a.actor_type, a.actor_id, a.action, a.target_type, a.target_id, a.details, a.ip, a.created_at',
        'FROM tm_admin_audit_logs a WHERE ' . implode(' AND ', $where), $params, $list);
    $result['list'] = $list;
    return $result;
}

function tm_csv_download(string $name, array $header, array $rows): void
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^a-z0-9\-]/', '', $name) . '.csv"');
    $out = fopen('php://output', 'wb');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $header, ',', '"', '');
    foreach ($rows as $r) {
        fputcsv($out, array_map('tm_csv_cell', $r), ',', '"', '');
    }
    fclose($out);
}

function tm_admin_routes(): array
{
    return [
        'stats' => ['roles' => ['admin', 'service'], 'method' => 'GET', 'handler' => function ($in, $user) {
            return tm_admin_stats() + ['earnings' => tm_earnings_summary(null)];
        }],
        'revenue_daily' => ['roles' => ['admin'], 'method' => 'GET', 'handler' => function ($in, $user) {
            $days = tm_v_int($in, 'days', 7, 366, 30, 'Days');
            return ['platform' => tm_earnings_daily(null, $days, 'platform_paise'), 'teacher' => tm_earnings_daily(null, $days, 'teacher_paise'), 'gross' => tm_earnings_daily(null, $days, 'gross_paise')];
        }],
        'revenue_by_teacher' => ['roles' => ['admin'], 'method' => 'GET', 'handler' => function ($in, $user) {
            return tm_revenue_by_teacher(tm_v_date($in, 'from'), tm_day_end(tm_v_date($in, 'to')));
        }],
        'revenue_by_exam' => ['roles' => ['admin'], 'method' => 'GET', 'handler' => function ($in, $user) {
            return tm_earnings_by_exam(!empty($in['teacher_id']) ? (int) $in['teacher_id'] : null, 200);
        }],
        'commission_settings' => ['roles' => ['admin'], 'method' => 'GET', 'handler' => function ($in, $user) {
            return ['current' => tm_commission_settings(),
                    'overrides' => tm_all("SELECT s.*, CASE s.scope WHEN 'teacher' THEN (SELECT name FROM tm_teacher_profiles WHERE id = s.scope_id) ELSE (SELECT title FROM tm_teacher_exams WHERE id = s.scope_id) END target_name FROM tm_commission_settings s WHERE s.is_current = 1 AND s.scope <> 'global' ORDER BY s.scope, s.scope_id"),
                    'history' => tm_all('SELECT * FROM tm_commission_settings ORDER BY id DESC LIMIT 50')];
        }],
        'commission_save' => ['roles' => ['admin'], 'rate' => [60, 3600], 'handler' => function ($in, $user) {
            $scope = tm_v_enum($in, 'scope', ['global', 'teacher', 'exam'], 'global', 'Scope');
            $bp = tm_v_percent($in, 'teacher_percent', 'Teacher share');
            $price = $scope === 'global' ? tm_v_rupees($in, 'default_price', 0, 10000000, 'Default exam price') : null;
            $min = $scope === 'global' ? tm_v_rupees($in, 'min_withdrawal', 100, 10000000, 'Smallest withdrawal') : null;
            $note = (string) tm_v_text($in, 'note', 1, 255, false);
            $scopeId = $scope === 'global' ? 0 : tm_v_id($in, 'scope_id', ucfirst($scope));
            tm_commission_settings_save($user, $scope, $scopeId, $bp, $price, $min, $note);
            return ['message' => 'Saved. New payments use: teacher ' . tm_percent_text($bp) . ', platform ' . tm_percent_text(10000 - $bp) . '. Earlier payments keep their split.'];
        }],
        'commission_remove' => ['roles' => ['admin'], 'handler' => function ($in, $user) {
            tm_commission_override_remove($user, tm_v_enum($in, 'scope', ['teacher', 'exam'], null, 'Scope'), tm_v_id($in, 'scope_id'));
            return ['message' => 'Override removed. The global setting applies again.'];
        }],
        'audit_logs' => ['roles' => ['admin'], 'method' => 'GET', 'handler' => function ($in, $user) {
            return tm_list_audit($in);
        }],
        'audit_verify' => ['roles' => ['admin'], 'rate' => [20, 3600], 'handler' => function ($in, $user) {
            $r = tm_audit_verify();
            tm_audit('audit_chain_checked', 'audit', 'all', $r, $user);
            return $r + ['message' => $r['ok'] ? 'The audit chain is complete: ' . $r['checked'] . ' entries checked, none changed or removed.' : 'The audit chain is BROKEN at entry #' . $r['broken_at'] . '. Someone changed or removed log rows.'];
        }],
        'export' => ['roles' => ['admin'], 'method' => 'GET', 'raw' => true, 'rate' => [30, 3600], 'handler' => function ($in, $user) {
            $kind = tm_v_enum($in, 'kind', ['payments', 'commissions', 'withdrawals', 'revenue_by_teacher', 'audit'], null, 'Report');
            $from = tm_v_date($in, 'from') ?: '1970-01-01 00:00:00';
            $to = tm_v_date($in, 'to');
            $toEnd = $to ? gmdate('Y-m-d H:i:s', strtotime($to . ' UTC') + 86400) : '2999-01-01 00:00:00';
            tm_audit('report_exported', 'report', $kind, ['from' => $from, 'to' => $toEnd], $user);
            $m = function ($p) { return number_format((int) $p / 100, 2, '.', ''); };
            if ($kind === 'payments') {
                $rows = tm_all('SELECT p.*, e.title, s.name sname, t.name tname FROM tm_exam_payments p JOIN tm_teacher_exams e ON e.id = p.exam_id JOIN tm_students s ON s.id = p.student_id JOIN tm_teacher_profiles t ON t.id = p.teacher_id WHERE p.created_at >= ? AND p.created_at < ? ORDER BY p.id LIMIT 50000', [$from, $toEnd]);
                tm_csv_download('payments', ['ID', 'Date (IST)', 'Exam', 'Teacher', 'Student', 'Provider', 'Order', 'Gateway payment', 'UTR', 'Amount INR', 'Status', 'Refunded INR'],
                    array_map(function ($r) use ($m) { return [$r['id'], tm_time($r['created_at'], 'Y-m-d H:i'), $r['title'], $r['tname'], $r['sname'], $r['provider'], $r['provider_order_id'], $r['provider_payment_id'], $r['utr'], $m($r['amount_paise']), $r['status'], $m($r['refunded_paise'])]; }, $rows));
            } elseif ($kind === 'commissions') {
                $rows = tm_all('SELECT c.*, t.name tname, e.title FROM tm_teacher_commissions c JOIN tm_teacher_profiles t ON t.id = c.teacher_id JOIN tm_teacher_exams e ON e.id = c.exam_id WHERE c.created_at >= ? AND c.created_at < ? ORDER BY c.id LIMIT 50000', [$from, $toEnd]);
                tm_csv_download('commissions', ['ID', 'Date (IST)', 'Payment', 'Kind', 'Teacher', 'Exam', 'Gross INR', 'Teacher %', 'Teacher INR', 'Platform INR'],
                    array_map(function ($r) use ($m) { return [$r['id'], tm_time($r['created_at'], 'Y-m-d H:i'), $r['payment_id'], $r['kind'], $r['tname'], $r['title'], $m($r['gross_paise']), tm_percent_text((int) $r['teacher_bp']), $m($r['teacher_paise']), $m($r['platform_paise'])]; }, $rows));
            } elseif ($kind === 'withdrawals') {
                $rows = tm_all('SELECT w.*, t.name tname FROM tm_withdrawal_requests w JOIN tm_teacher_profiles t ON t.id = w.teacher_id WHERE w.created_at >= ? AND w.created_at < ? ORDER BY w.id LIMIT 50000', [$from, $toEnd]);
                tm_csv_download('withdrawals', ['ID', 'Requested (IST)', 'Teacher', 'Amount INR', 'Method', 'Account', 'Status', 'Reference', 'Paid (IST)'],
                    array_map(function ($r) use ($m) { return [$r['id'], tm_time($r['created_at'], 'Y-m-d H:i'), $r['tname'], $m($r['amount_paise']), $r['method'], $r['account_snapshot'], $r['status'], $r['reference_id'], tm_time($r['paid_at'], 'Y-m-d H:i')]; }, $rows));
            } elseif ($kind === 'revenue_by_teacher') {
                tm_csv_download('revenue-by-teacher', ['Teacher ID', 'Teacher', 'Paid exams', 'Gross INR', 'Teacher INR', 'Platform INR'],
                    array_map(function ($r) use ($m) { return [$r['id'], $r['name'], $r['payments'], $m($r['gross']), $m($r['teacher']), $m($r['platform'])]; }, tm_revenue_by_teacher($from, $toEnd)));
            } else {
                $rows = tm_all('SELECT * FROM tm_admin_audit_logs WHERE created_at >= ? AND created_at < ? ORDER BY id LIMIT 100000', [$from, $toEnd]);
                tm_csv_download('audit-log', ['ID', 'Time (IST)', 'Actor type', 'Actor', 'Action', 'Target type', 'Target', 'Details', 'IP', 'Entry hash'],
                    array_map(function ($r) { return [$r['id'], tm_time($r['created_at'], 'Y-m-d H:i:s'), $r['actor_type'], $r['actor_id'], $r['action'], $r['target_type'], $r['target_id'], $r['details'], $r['ip'], $r['entry_hash']]; }, $rows));
            }
        }],
    ];
}

tm_api_main(__FILE__, 'tm_admin_routes');
