<?php
/*
 * Teacher Enterprise Module: commissions.
 *
 * A student's exam payment earns the exam's teacher a share (30 % by
 * default: ₹3 of ₹10) only when the payment is verified as successful.
 * The commission row is unique per payment, so a repeated or duplicated
 * gateway notification can never pay twice. A refund takes the teacher's
 * share of the refunded part back (once).
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(404);   // a library file, never a page of its own
    exit;
}

/* The setting in force: exam override > teacher override > global. */
function tm_commission_settings(?int $examId = null, ?int $teacherId = null): array
{
    $global = tm_one('SELECT * FROM tm_commission_settings WHERE scope = ? AND scope_id = 0 AND is_current = 1', ['global']);
    $result = [
        'teacher_bp' => $global && $global['teacher_bp'] !== null ? (int) $global['teacher_bp'] : 3000,
        'default_price_paise' => $global && $global['default_price_paise'] !== null ? (int) $global['default_price_paise'] : 1000,
        'min_withdrawal_paise' => $global && $global['min_withdrawal_paise'] !== null ? (int) $global['min_withdrawal_paise'] : 10000,
        'source' => 'global',
    ];
    if ($teacherId) {
        $t = tm_one('SELECT teacher_bp FROM tm_commission_settings WHERE scope = ? AND scope_id = ? AND is_current = 1', ['teacher', $teacherId]);
        if ($t && $t['teacher_bp'] !== null) {
            $result['teacher_bp'] = (int) $t['teacher_bp'];
            $result['source'] = 'teacher';
        }
    }
    if ($examId) {
        $e = tm_one('SELECT teacher_bp FROM tm_commission_settings WHERE scope = ? AND scope_id = ? AND is_current = 1', ['exam', $examId]);
        if ($e && $e['teacher_bp'] !== null) {
            $result['teacher_bp'] = (int) $e['teacher_bp'];
            $result['source'] = 'exam';
        }
    }
    return $result;
}

/* Admin changes a setting: a new row, the old one is kept as history. */
function tm_commission_settings_save(array $user, string $scope, int $scopeId, ?int $teacherBp, ?int $pricePaise, ?int $minWithdrawalPaise, string $note): int
{
    if (!tm_is_admin($user)) {
        throw new TmForbidden('Only the admin changes commission settings.');
    }
    if ($scope === 'global') {
        $scopeId = 0;
    } elseif ($scope === 'teacher' && !tm_val('SELECT id FROM tm_teacher_profiles WHERE id = ?', [$scopeId])) {
        throw new TmNotFound('Teacher not found.');
    } elseif ($scope === 'exam' && !tm_exam_get($scopeId)) {
        throw new TmNotFound('Exam not found.');
    }
    return tm_tx(function () use ($user, $scope, $scopeId, $teacherBp, $pricePaise, $minWithdrawalPaise, $note) {
        $old = tm_one('SELECT * FROM tm_commission_settings WHERE scope = ? AND scope_id = ? AND is_current = 1 FOR UPDATE', [$scope, $scopeId]);
        if ($old) {
            tm_exec('UPDATE tm_commission_settings SET is_current = NULL WHERE id = ?', [(int) $old['id']]);
        }
        $id = tm_insert('tm_commission_settings', [
            'scope' => $scope,
            'scope_id' => $scopeId,
            'teacher_bp' => $teacherBp,
            'default_price_paise' => $scope === 'global' ? $pricePaise : null,
            'min_withdrawal_paise' => $scope === 'global' ? $minWithdrawalPaise : null,
            'is_current' => 1,
            'note' => mb_substr($note, 0, 255),
            'created_by' => $user['actor'],
        ]);
        tm_audit('commission_settings', $scope, $scopeId, [
            'old' => $old ? ['teacher_bp' => $old['teacher_bp'], 'price' => $old['default_price_paise'], 'min_withdrawal' => $old['min_withdrawal_paise']] : null,
            'new' => ['teacher_bp' => $teacherBp, 'price' => $pricePaise, 'min_withdrawal' => $minWithdrawalPaise], 'note' => $note], $user);
        return $id;
    });
}

/* Removes a teacher/exam override (back to the global setting). */
function tm_commission_override_remove(array $user, string $scope, int $scopeId): void
{
    if (!tm_is_admin($user) || !in_array($scope, ['teacher', 'exam'], true)) {
        throw new TmForbidden('Only the admin changes commission settings.');
    }
    tm_tx(function () use ($user, $scope, $scopeId) {
        $n = tm_exec('UPDATE tm_commission_settings SET is_current = NULL WHERE scope = ? AND scope_id = ? AND is_current = 1', [$scope, $scopeId]);
        if (!$n) {
            throw new TmNotFound('There is no override to remove.');
        }
        tm_audit('commission_override_removed', $scope, $scopeId, [], $user);
    });
}

/* Teacher share rounded down to the paisa; the platform gets the rest. */
function tm_commission_split(int $grossPaise, int $teacherBp): array
{
    $teacher = intdiv($grossPaise * $teacherBp, 10000);
    return ['teacher' => $teacher, 'platform' => $grossPaise - $teacher];
}

/* ----------------------------------------------------------------------
 * Payment status changes. These are the ONLY ways a payment becomes
 * successful, and the only place commissions are created.
 * -------------------------------------------------------------------- */

/* Marks a payment successful (after the gateway signature or the admin's
 * check) and credits the teacher. Calling it again does nothing more. */
function tm_payment_mark_success(int $paymentId, array $verify, ?array $actor): array
{
    return tm_tx(function () use ($paymentId, $verify, $actor) {
        $p = tm_one('SELECT * FROM tm_exam_payments WHERE id = ? FOR UPDATE', [$paymentId]);
        if (!$p) {
            throw new TmNotFound('Payment not found.');
        }
        if ($p['status'] === 'success' || $p['status'] === 'refunded') {
            return ['payment' => $p, 'credited' => false, 'duplicate' => true];
        }
        if (!in_array($p['status'], ['created', 'pending_verification', 'failed'], true)) {
            throw new TmConflict('This payment cannot be marked as paid.');
        }
        if (isset($verify['amount_paise']) && (int) $verify['amount_paise'] !== (int) $p['amount_paise']) {
            tm_update('tm_exam_payments', ['status' => 'failed', 'failure_reason' => 'Amount did not match the order'], ['id' => $paymentId]);
            tm_audit('payment_amount_mismatch', 'payment', $paymentId, ['expected' => (int) $p['amount_paise'], 'got' => (int) $verify['amount_paise']], $actor);
            return ['payment' => tm_one('SELECT * FROM tm_exam_payments WHERE id = ?', [$paymentId]), 'credited' => false, 'duplicate' => false];
        }
        $row = ['status' => 'success', 'verified_at' => tm_now(), 'verified_by' => $actor ? $actor['actor'] : 'system', 'failure_reason' => null];
        if (!empty($verify['provider_payment_id'])) {
            $row['provider_payment_id'] = mb_substr((string) $verify['provider_payment_id'], 0, 191);
        }
        try {
            tm_update('tm_exam_payments', $row, ['id' => $paymentId]);
        } catch (PDOException $e) {
            if (tm_is_duplicate($e)) {
                throw new TmConflict('This gateway payment is already recorded for another order.');
            }
            throw $e;
        }
        $p = tm_one('SELECT * FROM tm_exam_payments WHERE id = ?', [$paymentId]);
        $commission = tm_commission_credit($p, $actor);
        tm_audit('payment_success', 'payment', $paymentId, ['provider' => $p['provider'], 'amount' => (int) $p['amount_paise'],
            'teacher_share' => $commission['teacher_paise']], $actor);
        return ['payment' => $p, 'credited' => true, 'duplicate' => false, 'commission' => $commission];
    });
}

function tm_payment_mark_failed(int $paymentId, string $reason, ?array $actor): bool
{
    return tm_tx(function () use ($paymentId, $reason, $actor) {
        $p = tm_one('SELECT * FROM tm_exam_payments WHERE id = ? FOR UPDATE', [$paymentId]);
        if (!$p) {
            throw new TmNotFound('Payment not found.');
        }
        if (!in_array($p['status'], ['created', 'pending_verification'], true)) {
            return false;   // a successful payment is never turned into a failed one here
        }
        tm_update('tm_exam_payments', ['status' => 'failed', 'failure_reason' => mb_substr($reason, 0, 255)], ['id' => $paymentId]);
        tm_audit('payment_failed', 'payment', $paymentId, ['reason' => $reason], $actor);
        return true;
    });
}

/* Inside the payment's transaction: the commission row and its ledger entry. */
function tm_commission_credit(array $payment, ?array $actor): array
{
    $settings = tm_commission_settings((int) $payment['exam_id'], (int) $payment['teacher_id']);
    $gross = (int) $payment['amount_paise'];
    $split = tm_commission_split($gross, $settings['teacher_bp']);
    try {
        $commissionId = tm_insert('tm_teacher_commissions', [
            'payment_id' => (int) $payment['id'],
            'teacher_id' => (int) $payment['teacher_id'],
            'exam_id' => (int) $payment['exam_id'],
            'kind' => 'credit',
            'gross_paise' => $gross,
            'teacher_bp' => $settings['teacher_bp'],
            'teacher_paise' => $split['teacher'],
            'platform_paise' => $split['platform'],
        ]);
    } catch (PDOException $e) {
        if (tm_is_duplicate($e)) {
            return tm_one('SELECT * FROM tm_teacher_commissions WHERE payment_id = ? AND kind = ?', [(int) $payment['id'], 'credit']);
        }
        throw $e;
    }
    $t = (int) $payment['teacher_id'];
    $lines = [['platform:gateway', 'debit', $gross]];
    if ($split['platform'] > 0) {
        $lines[] = ['platform:revenue', 'credit', $split['platform']];
    }
    if ($split['teacher'] > 0) {
        $lines[] = ['teacher:' . $t . ':available', 'credit', $split['teacher']];
    }
    $txnId = tm_wallet_post($t, 'commission', $split['teacher'], 0, $lines, 'payment', (int) $payment['id'],
        'commission:' . (int) $payment['id'], 'Exam fee ' . tm_money($gross) . ' (payment #' . (int) $payment['id'] . '), your share ' . tm_percent_text($settings['teacher_bp']),
        $actor ? $actor['actor'] : 'system');
    tm_update('tm_teacher_commissions', ['wallet_txn_id' => $txnId], ['id' => $commissionId]);
    return tm_one('SELECT * FROM tm_teacher_commissions WHERE id = ?', [$commissionId]);
}

/* Refund (full or part of a payment, once). Takes back the same share of
 * the teacher's commission. The money itself is returned to the student
 * through the gateway or by the admin; this records it. */
function tm_payment_refund(int $paymentId, int $amountPaise, string $reason, ?array $actor): array
{
    return tm_tx(function () use ($paymentId, $amountPaise, $reason, $actor) {
        $p = tm_one('SELECT * FROM tm_exam_payments WHERE id = ? FOR UPDATE', [$paymentId]);
        if (!$p) {
            throw new TmNotFound('Payment not found.');
        }
        if ($p['status'] === 'refunded') {
            return ['payment' => $p, 'reversed' => false, 'duplicate' => true];
        }
        if ($p['status'] !== 'success') {
            throw new TmConflict('Only a successful payment can be refunded.');
        }
        $gross = (int) $p['amount_paise'];
        if ($amountPaise < 1 || $amountPaise > $gross) {
            throw new TmValidationError('The refund must be between ₹0.01 and ' . tm_money($gross) . '.', 'amount');
        }
        $credit = tm_one('SELECT * FROM tm_teacher_commissions WHERE payment_id = ? AND kind = ?', [$paymentId, 'credit']);
        $teacherBack = $credit ? intdiv((int) $credit['teacher_paise'] * $amountPaise, $gross) : 0;
        $platformBack = $amountPaise - $teacherBack;
        tm_update('tm_exam_payments', ['status' => 'refunded', 'refunded_paise' => $amountPaise, 'refunded_at' => tm_now()], ['id' => $paymentId]);
        $t = (int) $p['teacher_id'];
        $reversalId = tm_insert('tm_teacher_commissions', [
            'payment_id' => $paymentId, 'teacher_id' => $t, 'exam_id' => (int) $p['exam_id'], 'kind' => 'reversal',
            'gross_paise' => -$amountPaise, 'teacher_bp' => $credit ? (int) $credit['teacher_bp'] : 0,
            'teacher_paise' => -$teacherBack, 'platform_paise' => -$platformBack,
        ]);
        $lines = [['platform:gateway', 'credit', $amountPaise]];
        if ($platformBack > 0) {
            $lines[] = ['platform:revenue', 'debit', $platformBack];
        }
        if ($teacherBack > 0) {
            $lines[] = ['teacher:' . $t . ':available', 'debit', $teacherBack];
        }
        $txnId = tm_wallet_post($t, 'commission_reversal', -$teacherBack, 0, $lines, 'payment', $paymentId, 'refund:' . $paymentId,
            'Refund of ' . tm_money($amountPaise) . ' for payment #' . $paymentId . ': share taken back', $actor ? $actor['actor'] : 'system');
        tm_update('tm_teacher_commissions', ['wallet_txn_id' => $txnId], ['id' => $reversalId]);
        tm_audit('payment_refund', 'payment', $paymentId, ['amount' => $amountPaise, 'teacher_back' => $teacherBack, 'reason' => $reason], $actor);
        if ($teacherBack > 0) {
            tm_notify('teacher', $t, 'A payment was refunded', tm_money($teacherBack) . ' was taken back from your wallet (payment #' . $paymentId . ').', 'teacher/transactions.php');
        }
        return ['payment' => tm_one('SELECT * FROM tm_exam_payments WHERE id = ?', [$paymentId]), 'reversed' => true, 'teacher_back' => $teacherBack];
    });
}

/* ----------------------------------------------------------------------
 * Reports (net of refunds)
 * -------------------------------------------------------------------- */
function tm_earnings_summary(?int $teacherId = null): array
{
    $where = $teacherId ? ' AND teacher_id = ' . (int) $teacherId : '';
    $sum = function (string $since) use ($where) {
        return tm_one('SELECT COALESCE(SUM(teacher_paise),0) teacher, COALESCE(SUM(platform_paise),0) platform, COALESCE(SUM(gross_paise),0) gross,
                       COALESCE(SUM(CASE WHEN kind = ? THEN 1 ELSE 0 END),0) payments
                       FROM tm_teacher_commissions WHERE created_at >= ?' . $where, ['credit', $since]);
    };
    $out = [];
    foreach (['today' => tm_period_start('day'), 'week' => tm_period_start('week'), 'month' => tm_period_start('month'), 'lifetime' => '1970-01-01 00:00:00'] as $k => $since) {
        $row = $sum($since);
        $out[$k] = ['teacher' => (int) $row['teacher'], 'platform' => (int) $row['platform'], 'gross' => (int) $row['gross'], 'payments' => (int) $row['payments']];
    }
    return $out;
}

/* Day-by-day totals for the last $days days (Indian dates). */
function tm_earnings_daily(?int $teacherId, int $days = 30, string $field = 'teacher_paise'): array
{
    $field = in_array($field, ['teacher_paise', 'platform_paise', 'gross_paise'], true) ? $field : 'teacher_paise';
    $since = gmdate('Y-m-d H:i:s', strtotime(tm_period_start('day') . ' UTC') - ($days - 1) * 86400);
    $params = [$since];
    $sql = 'SELECT ' . tm_local_date_sql('created_at') . ' d, SUM(' . $field . ') v FROM tm_teacher_commissions WHERE created_at >= ?';
    if ($teacherId) {
        $sql .= ' AND teacher_id = ?';
        $params[] = $teacherId;
    }
    $rows = tm_all($sql . ' GROUP BY d', $params);
    $byDay = [];
    foreach ($rows as $r) {
        $byDay[(string) $r['d']] = (int) $r['v'];
    }
    $out = [];
    $start = strtotime($since . ' UTC') + tm_offset_minutes() * 60;
    for ($i = 0; $i < $days; $i++) {
        $d = gmdate('Y-m-d', $start + $i * 86400);
        $out[] = [gmdate('d M', $start + $i * 86400), $byDay[$d] ?? 0, $d];
    }
    return $out;
}

function tm_earnings_by_exam(?int $teacherId, int $limit = 50): array
{
    $params = ['credit'];
    $sql = 'SELECT e.id, e.title, e.teacher_id, t.name teacher_name, COUNT(DISTINCT CASE WHEN c.kind = ? THEN c.payment_id END) payments,
                   SUM(c.gross_paise) gross, SUM(c.teacher_paise) teacher, SUM(c.platform_paise) platform
            FROM tm_teacher_commissions c JOIN tm_teacher_exams e ON e.id = c.exam_id JOIN tm_teacher_profiles t ON t.id = e.teacher_id';
    if ($teacherId) {
        $sql .= ' WHERE c.teacher_id = ?';
        $params[] = $teacherId;
    }
    return tm_all($sql . ' GROUP BY e.id, e.title, e.teacher_id, t.name ORDER BY teacher DESC LIMIT ' . (int) $limit, $params);
}
