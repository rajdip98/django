<?php
/*
 * Teacher Enterprise Module: wallets, double-entry ledger, withdrawals.
 *
 * Every change of a wallet goes through tm_wallet_post(), inside a
 * database transaction, with the wallet row locked (SELECT … FOR UPDATE):
 *   - it writes one tm_wallet_transactions row (unique idempotency key, so
 *     the same event can never be applied twice),
 *   - two or more tm_wallet_ledger lines whose debits equal their credits,
 *   - and updates the cached numbers in tm_wallets.
 * Nothing else writes these tables; teachers can never set a balance.
 *
 * Withdrawals: asking reserves the amount (it can no longer be spent or
 * asked for again); the balance only goes down when the transfer is
 * confirmed (by the payout provider's signed notice or by an authorised
 * payout operator with the bank reference). A refusal, cancellation or
 * failed transfer releases the reserve.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(404);   // a library file, never a page of its own
    exit;
}

const TM_WITHDRAWAL_OPEN = ['pending', 'approved', 'processing'];
const TM_WITHDRAWAL_MAX_OPEN = 3;   // open requests a teacher may have at once

function tm_wallet_get(int $teacherId, bool $forUpdate = false): array
{
    tm_exec('INSERT IGNORE INTO tm_wallets (teacher_id) VALUES (?)', [$teacherId]);
    $wallet = tm_one('SELECT * FROM tm_wallets WHERE teacher_id = ?' . ($forUpdate ? ' FOR UPDATE' : ''), [$teacherId]);
    if (!$wallet) {
        throw new TmNotFound('Wallet not found.');
    }
    return $wallet;
}

function tm_wallet_available(array $wallet): int
{
    return (int) $wallet['balance_paise'] - (int) $wallet['reserved_paise'];
}

/*
 * Posts one wallet transaction with its ledger lines.
 *   $balanceChange  change of balance_paise (what the teacher owns)
 *   $reservedChange change of reserved_paise (held for withdrawals)
 *   $lines          [[account, 'debit'|'credit', paise], …], debits = credits
 * The teacher's lines must match the changes:
 *   net credit of teacher:{id}:available = balanceChange - reservedChange
 *   net credit of teacher:{id}:reserved  = reservedChange
 * Returns the transaction id (the existing one if the key was used before).
 */
function tm_wallet_post(int $teacherId, string $type, int $balanceChange, int $reservedChange, array $lines,
                        string $refType, int $refId, string $idempotencyKey, string $description, string $createdBy): int
{
    if (!tm_db()->inTransaction()) {
        throw new LogicException('tm_wallet_post must run inside a transaction.');
    }
    $existing = tm_val('SELECT id FROM tm_wallet_transactions WHERE idempotency_key = ?', [$idempotencyKey]);
    if ($existing) {
        return (int) $existing;
    }
    $debits = 0;
    $credits = 0;
    $net = ['available' => 0, 'reserved' => 0];
    foreach ($lines as $line) {
        list($account, $dir, $amount) = $line;
        if (!is_int($amount) || $amount <= 0 || !in_array($dir, ['debit', 'credit'], true) || !preg_match('/^(platform:[a-z_]+|teacher:\d+:(available|reserved))$/', $account)) {
            throw new LogicException('Bad ledger line.');
        }
        if ($dir === 'debit') {
            $debits += $amount;
        } else {
            $credits += $amount;
        }
        if (preg_match('/^teacher:(\d+):(available|reserved)$/', $account, $m)) {
            if ((int) $m[1] !== $teacherId) {
                throw new LogicException('A wallet transaction may only touch its own teacher.');
            }
            $net[$m[2]] += $dir === 'credit' ? $amount : -$amount;
        }
    }
    if ($debits !== $credits || $debits === 0) {
        throw new LogicException('Ledger lines do not balance.');
    }
    if ($net['available'] !== $balanceChange - $reservedChange || $net['reserved'] !== $reservedChange) {
        throw new LogicException('Ledger lines do not match the wallet change.');
    }
    $wallet = tm_wallet_get($teacherId, true);
    $balance = (int) $wallet['balance_paise'] + $balanceChange;
    $reserved = (int) $wallet['reserved_paise'] + $reservedChange;
    if ($reserved < 0) {
        throw new LogicException('Reserved money cannot go below zero.');
    }
    $totals = [];
    if ($type === 'commission' || $type === 'commission_reversal') {
        $totals['total_earned_paise'] = (int) $wallet['total_earned_paise'] + $balanceChange;
    } elseif ($type === 'withdrawal_payout' || ($type === 'withdrawal_release' && $balanceChange !== 0)) {
        // a payout lowers the balance; a transfer returned by the bank raises it again
        $totals['total_withdrawn_paise'] = (int) $wallet['total_withdrawn_paise'] - $balanceChange;
    } elseif ($type === 'adjustment') {
        $totals['total_adjusted_paise'] = (int) $wallet['total_adjusted_paise'] + $balanceChange;
    }
    $txnId = tm_insert('tm_wallet_transactions', [
        'wallet_id' => (int) $wallet['id'],
        'teacher_id' => $teacherId,
        'txn_type' => $type,
        'balance_change' => $balanceChange,
        'reserved_change' => $reservedChange,
        'balance_after' => $balance,
        'reserved_after' => $reserved,
        'reference_type' => $refType,
        'reference_id' => $refId,
        'idempotency_key' => mb_substr($idempotencyKey, 0, 191),
        'description' => mb_substr($description, 0, 255),
        'created_by' => mb_substr($createdBy, 0, 191),
    ]);
    foreach ($lines as $line) {
        list($account, $dir, $amount) = $line;
        tm_insert('tm_wallet_ledger', [
            'txn_id' => $txnId,
            'account' => $account,
            'teacher_id' => strpos($account, 'teacher:') === 0 ? $teacherId : null,
            'direction' => $dir,
            'amount_paise' => $amount,
        ]);
    }
    $changed = tm_exec('UPDATE tm_wallets SET balance_paise = ?, reserved_paise = ?, version = version + 1'
        . ($totals ? ', ' . implode(', ', array_map(function ($k) { return tm_ident($k) . ' = ?'; }, array_keys($totals))) : '')
        . ' WHERE id = ? AND version = ?',
        array_merge([$balance, $reserved], array_values($totals), [(int) $wallet['id'], (int) $wallet['version']]));
    if ($changed !== 1) {
        throw new LogicException('The wallet changed at the same time. Please try again.');
    }
    return $txnId;
}

/* Admin correction (+ or -), with a reason; always audited. */
function tm_wallet_adjust(array $admin, int $teacherId, int $amountPaise, string $reason): int
{
    if (!tm_is_admin($admin)) {
        throw new TmForbidden('Only the admin can adjust a wallet.');
    }
    if ($amountPaise === 0 || abs($amountPaise) > 10000000) {
        throw new TmValidationError('The adjustment must be between -₹1,00,000 and ₹1,00,000 and not zero.', 'amount');
    }
    if (mb_strlen(trim($reason)) < 5) {
        throw new TmValidationError('Write the reason for the adjustment (at least 5 characters).', 'reason');
    }
    if (!tm_val('SELECT id FROM tm_teacher_profiles WHERE id = ?', [$teacherId])) {
        throw new TmNotFound('Teacher not found.');
    }
    return tm_tx(function () use ($admin, $teacherId, $amountPaise, $reason) {
        $wallet = tm_wallet_get($teacherId, true);
        if ($amountPaise < 0 && tm_wallet_available($wallet) + $amountPaise < 0) {
            throw new TmConflict('The wallet has only ' . tm_money(tm_wallet_available($wallet)) . ' available (money held for withdrawals cannot be taken).');
        }
        $abs = abs($amountPaise);
        $lines = $amountPaise > 0
            ? [['platform:adjustments', 'debit', $abs], ['teacher:' . $teacherId . ':available', 'credit', $abs]]
            : [['teacher:' . $teacherId . ':available', 'debit', $abs], ['platform:adjustments', 'credit', $abs]];
        $key = 'adjust:' . $teacherId . ':' . tm_random_id(8);
        $txnId = tm_wallet_post($teacherId, 'adjustment', $amountPaise, 0, $lines, 'adjustment', 0, $key,
            'Admin adjustment: ' . mb_substr($reason, 0, 200), $admin['actor']);
        tm_audit('wallet_adjustment', 'teacher', $teacherId, ['amount' => $amountPaise, 'reason' => $reason, 'wallet_txn' => $txnId], $admin);
        tm_notify('teacher', $teacherId, 'Your wallet was adjusted', ($amountPaise > 0 ? '+' : '') . tm_money($amountPaise) . ': ' . $reason, 'teacher/transactions.php');
        return $txnId;
    });
}

/* Compares every wallet's cached numbers with its ledger, and checks that
 * the whole ledger balances. Returns a list of problems (empty = fine). */
function tm_wallet_reconcile(?int $teacherId = null): array
{
    $problems = [];
    $wallets = $teacherId ? tm_all('SELECT * FROM tm_wallets WHERE teacher_id = ?', [$teacherId]) : tm_all('SELECT * FROM tm_wallets');
    foreach ($wallets as $w) {
        $t = (int) $w['teacher_id'];
        $sum = function (string $account) {
            return (int) tm_val("SELECT COALESCE(SUM(CASE direction WHEN 'credit' THEN amount_paise ELSE -CAST(amount_paise AS SIGNED) END), 0) FROM tm_wallet_ledger WHERE account = ?", [$account]);
        };
        $available = $sum('teacher:' . $t . ':available');
        $reserved = $sum('teacher:' . $t . ':reserved');
        if ($available + $reserved !== (int) $w['balance_paise'] || $reserved !== (int) $w['reserved_paise']) {
            $problems[] = ['teacher_id' => $t, 'wallet_balance' => (int) $w['balance_paise'], 'ledger_balance' => $available + $reserved,
                           'wallet_reserved' => (int) $w['reserved_paise'], 'ledger_reserved' => $reserved];
        }
        $last = tm_one('SELECT balance_after, reserved_after FROM tm_wallet_transactions WHERE wallet_id = ? ORDER BY id DESC LIMIT 1', [(int) $w['id']]);
        if ($last && ((int) $last['balance_after'] !== (int) $w['balance_paise'] || (int) $last['reserved_after'] !== (int) $w['reserved_paise'])) {
            $problems[] = ['teacher_id' => $t, 'problem' => 'last transaction does not match the wallet'];
        }
    }
    if (!$teacherId) {
        $totals = tm_one("SELECT COALESCE(SUM(CASE direction WHEN 'debit' THEN amount_paise ELSE 0 END),0) d, COALESCE(SUM(CASE direction WHEN 'credit' THEN amount_paise ELSE 0 END),0) c FROM tm_wallet_ledger");
        if ((int) $totals['d'] !== (int) $totals['c']) {
            $problems[] = ['problem' => 'ledger debits and credits differ', 'debits' => (int) $totals['d'], 'credits' => (int) $totals['c']];
        }
        $unbalanced = tm_all("SELECT txn_id FROM tm_wallet_ledger GROUP BY txn_id HAVING SUM(CASE direction WHEN 'debit' THEN amount_paise ELSE -CAST(amount_paise AS SIGNED) END) <> 0 LIMIT 10");
        foreach ($unbalanced as $u) {
            $problems[] = ['problem' => 'transaction does not balance', 'txn_id' => (int) $u['txn_id']];
        }
    }
    return $problems;
}

/* Balance of a platform account from the ledger (for the admin reports). */
function tm_ledger_account_balance(string $account, string $normal = 'credit'): int
{
    $v = (int) tm_val("SELECT COALESCE(SUM(CASE direction WHEN 'credit' THEN amount_paise ELSE -CAST(amount_paise AS SIGNED) END), 0) FROM tm_wallet_ledger WHERE account = ?", [$account]);
    return $normal === 'credit' ? $v : -$v;
}

/* ----------------------------------------------------------------------
 * Payout accounts (UPI ID or bank account)
 * -------------------------------------------------------------------- */
function tm_payout_account_save(array $teacher, array $in): int
{
    $t = tm_teacher_id($teacher);
    $method = tm_v_enum($in, 'method', ['upi', 'bank'], null, 'Method');
    $label = tm_v_text($in, 'label', 1, 60, false);
    $row = ['teacher_id' => $t, 'method' => $method, 'label' => $label, 'status' => 'active'];
    if ($method === 'upi') {
        $upi = trim((string) ($in['upi_id'] ?? ''));
        if (!tm_valid_upi($upi)) {
            throw new TmValidationError('The UPI ID does not look right (like name@okaxis).', 'upi_id');
        }
        $row['upi_id'] = $upi;
        $row['account_holder'] = tm_v_text($in, 'account_holder', 2, 120, false, false, 'Name on the account');
    } else {
        $holder = tm_v_text($in, 'account_holder', 2, 120, true, false, 'Name on the account');
        $number = preg_replace('/\s+/', '', (string) ($in['account_number'] ?? ''));
        $confirm = preg_replace('/\s+/', '', (string) ($in['account_number_confirm'] ?? $number));
        $ifsc = strtoupper(trim((string) ($in['ifsc'] ?? '')));
        if (!tm_valid_account_number($number)) {
            throw new TmValidationError('The account number must have 9 to 18 digits.', 'account_number');
        }
        if (!hash_equals($number, $confirm)) {
            throw new TmValidationError('The two account numbers are not the same.', 'account_number_confirm');
        }
        if (!tm_valid_ifsc($ifsc)) {
            throw new TmValidationError('The IFSC code does not look right (11 characters, like SBIN0001234).', 'ifsc');
        }
        $row += ['account_holder' => $holder, 'account_number_enc' => tm_encrypt($number), 'account_last4' => substr($number, -4),
                 'ifsc' => $ifsc, 'bank_name' => tm_v_text($in, 'bank_name', 2, 120, false)];
    }
    return tm_tx(function () use ($teacher, $t, $row) {
        if ((int) tm_val('SELECT COUNT(*) FROM tm_payout_accounts WHERE teacher_id = ? AND status = ?', [$t, 'active']) >= 5) {
            throw new TmConflict('You can keep at most 5 payout accounts. Remove one first.');
        }
        $first = !tm_val('SELECT id FROM tm_payout_accounts WHERE teacher_id = ? AND status = ? AND is_default = 1', [$t, 'active']);
        $row['is_default'] = $first ? 1 : 0;
        $id = tm_insert('tm_payout_accounts', $row);
        tm_audit('payout_account_added', 'payout_account', $id, ['method' => $row['method'], 'masked' => tm_payout_account_text($row)], $teacher);
        return $id;
    });
}

function tm_payout_account_require(array $teacher, int $id): array
{
    $acc = tm_one('SELECT * FROM tm_payout_accounts WHERE id = ? AND teacher_id = ? AND status = ?', [$id, tm_teacher_id($teacher), 'active']);
    if (!$acc) {
        throw new TmNotFound('Payout account not found.');
    }
    return $acc;
}

function tm_payout_account_remove(array $teacher, int $id): void
{
    $acc = tm_payout_account_require($teacher, $id);
    tm_tx(function () use ($teacher, $acc) {
        $open = tm_val('SELECT id FROM tm_withdrawal_requests WHERE payout_account_id = ? AND status IN (?, ?, ?)', [(int) $acc['id'], 'pending', 'approved', 'processing']);
        if ($open) {
            throw new TmConflict('A withdrawal to this account is still open.');
        }
        tm_update('tm_payout_accounts', ['status' => 'removed', 'is_default' => 0], ['id' => (int) $acc['id']]);
        tm_audit('payout_account_removed', 'payout_account', (int) $acc['id'], [], $teacher);
    });
}

function tm_payout_account_text(array $acc): string
{
    if ($acc['method'] === 'upi') {
        return 'UPI ' . $acc['upi_id'];
    }
    return 'Bank ' . ($acc['bank_name'] ? $acc['bank_name'] . ' ' : '') . 'A/c ••••' . $acc['account_last4'] . ' (' . $acc['ifsc'] . ') ' . $acc['account_holder'];
}

/* ----------------------------------------------------------------------
 * Withdrawals
 * -------------------------------------------------------------------- */
function tm_withdrawal_get(int $id, bool $forUpdate = false): array
{
    $w = tm_one('SELECT * FROM tm_withdrawal_requests WHERE id = ?' . ($forUpdate ? ' FOR UPDATE' : ''), [$id]);
    if (!$w) {
        throw new TmNotFound('Withdrawal request not found.');
    }
    return $w;
}

/* A teacher asks for money. The amount is reserved at once. */
function tm_withdraw_request(array $teacher, int $amountPaise, int $accountId, string $idempotencyKey, string $note = ''): array
{
    $t = tm_teacher_id($teacher);
    if (!tm_active_teacher($teacher)) {
        throw new TmForbidden('Your teacher account is not active.');
    }
    if (!preg_match('/^[A-Za-z0-9\-_]{8,100}$/', $idempotencyKey)) {
        throw new TmValidationError('Missing request key; reload the page.', 'idempotency_key');
    }
    $settings = tm_commission_settings(null, $t);
    if ($amountPaise < $settings['min_withdrawal_paise']) {
        throw new TmValidationError('The smallest withdrawal is ' . tm_money($settings['min_withdrawal_paise']) . '.', 'amount');
    }
    $account = tm_payout_account_require($teacher, $accountId);
    $key = 'withdraw:' . $t . ':' . $idempotencyKey;
    return tm_tx(function () use ($teacher, $t, $amountPaise, $account, $key, $note) {
        $wallet = tm_wallet_get($t, true);     // locks the wallet: requests are handled one at a time
        $again = tm_one('SELECT * FROM tm_withdrawal_requests WHERE idempotency_key = ?', [$key]);
        if ($again) {
            return ['withdrawal' => $again, 'duplicate' => true];
        }
        if ((int) tm_val('SELECT COUNT(*) FROM tm_withdrawal_requests WHERE teacher_id = ? AND status IN (?, ?, ?)', [$t, 'pending', 'approved', 'processing']) >= TM_WITHDRAWAL_MAX_OPEN) {
            throw new TmConflict('You already have ' . TM_WITHDRAWAL_MAX_OPEN . ' withdrawals waiting. Wait until one is finished.');
        }
        $available = tm_wallet_available($wallet);
        if ($amountPaise > $available) {
            throw new TmConflict('You can withdraw at most ' . tm_money(max(0, $available)) . ' now.', 'amount');
        }
        $id = tm_insert('tm_withdrawal_requests', [
            'teacher_id' => $t,
            'wallet_id' => (int) $wallet['id'],
            'payout_account_id' => (int) $account['id'],
            'amount_paise' => $amountPaise,
            'method' => $account['method'],
            'account_snapshot' => mb_substr(tm_payout_account_text($account), 0, 255),
            'status' => 'pending',
            'teacher_note' => $note !== '' ? mb_substr($note, 0, 255) : null,
            'idempotency_key' => $key,
        ]);
        tm_wallet_post($t, 'withdrawal_hold', 0, $amountPaise,
            [['teacher:' . $t . ':available', 'debit', $amountPaise], ['teacher:' . $t . ':reserved', 'credit', $amountPaise]],
            'withdrawal', $id, 'withdrawal-hold:' . $id, 'Withdrawal #' . $id . ' requested: amount held', $teacher['actor']);
        tm_audit('withdrawal_requested', 'withdrawal', $id, ['amount' => $amountPaise, 'method' => $account['method']], $teacher);
        tm_notify('admin', 0, 'Withdrawal request', $teacher['name'] . ' asked for ' . tm_money($amountPaise) . ' (' . $account['method'] . ').', 'admin/withdrawal-requests.php?status=pending');
        return ['withdrawal' => tm_withdrawal_get($id), 'duplicate' => false];
    });
}

/* Puts reserved money back (refused, cancelled, failed). */
function tm_withdraw_release(array $w, string $status, string $note, array $actor, string $event): void
{
    $t = (int) $w['teacher_id'];
    $amount = (int) $w['amount_paise'];
    tm_wallet_post($t, 'withdrawal_release', 0, -$amount,
        [['teacher:' . $t . ':reserved', 'debit', $amount], ['teacher:' . $t . ':available', 'credit', $amount]],
        'withdrawal', (int) $w['id'], 'withdrawal-release:' . (int) $w['id'], 'Withdrawal #' . (int) $w['id'] . ' ' . $status . ': amount back', $actor['actor']);
    tm_update('tm_withdrawal_requests', ['status' => $status, 'admin_note' => $note !== '' ? mb_substr($note, 0, 500) : null,
        'decided_by' => $actor['actor'], 'decided_at' => tm_now()], ['id' => (int) $w['id']]);
    tm_audit($event, 'withdrawal', (int) $w['id'], ['amount' => $amount, 'note' => $note], $actor);
}

function tm_withdraw_cancel(array $teacher, int $id): void
{
    $t = tm_teacher_id($teacher);
    tm_tx(function () use ($teacher, $t, $id) {
        $w = tm_withdrawal_get($id, true);
        if ((int) $w['teacher_id'] !== $t) {
            throw new TmNotFound('Withdrawal request not found.');
        }
        if ($w['status'] !== 'pending') {
            throw new TmConflict('Only a waiting request can be cancelled.');
        }
        tm_withdraw_release($w, 'cancelled', 'Cancelled by the teacher', $teacher, 'withdrawal_cancelled');
    });
}

function tm_withdraw_approve(array $admin, int $id, string $note = ''): void
{
    tm_tx(function () use ($admin, $id, $note) {
        $w = tm_withdrawal_get($id, true);
        if ($w['status'] !== 'pending') {
            throw new TmConflict('This request is not waiting for approval.');
        }
        tm_update('tm_withdrawal_requests', ['status' => 'approved', 'admin_note' => $note !== '' ? $note : null, 'decided_by' => $admin['actor'], 'decided_at' => tm_now()], ['id' => $id]);
        tm_audit('withdrawal_approved', 'withdrawal', $id, ['amount' => (int) $w['amount_paise']], $admin);
        tm_notify('teacher', (int) $w['teacher_id'], 'Withdrawal approved', 'Your request #' . $id . ' for ' . tm_money((int) $w['amount_paise']) . ' was approved. The money is sent next.', 'teacher/withdraw.php');
    });
}

function tm_withdraw_reject(array $admin, int $id, string $note): void
{
    if (mb_strlen(trim($note)) < 3) {
        throw new TmValidationError('Write why the request is refused.', 'note');
    }
    tm_tx(function () use ($admin, $id, $note) {
        $w = tm_withdrawal_get($id, true);
        if (!in_array($w['status'], ['pending', 'approved'], true)) {
            throw new TmConflict('This request can no longer be refused.');
        }
        tm_withdraw_release($w, 'rejected', $note, $admin, 'withdrawal_rejected');
        tm_notify('teacher', (int) $w['teacher_id'], 'Withdrawal refused', 'Request #' . $id . ': ' . $note . ' The money is back in your wallet.', 'teacher/withdraw.php');
    });
}

/* Starts the transfer: manual (the operator sends it), mock, or RazorpayX. */
function tm_withdraw_start_payout(array $admin, int $id, ?string $provider = null): array
{
    if (!tm_is_payout_operator($admin)) {
        throw new TmForbidden('Only a payout operator can send money.');
    }
    $provider = $provider ?: (string) tm_config('payouts.provider', 'manual');
    if (!in_array($provider, ['manual', 'mock', 'razorpayx'], true)) {
        throw new TmValidationError('Unknown payout provider.');
    }
    if ($provider === 'mock' && tm_is_production()) {
        throw new TmForbidden('The mock payout provider only works in development and tests.');
    }
    $prepared = tm_tx(function () use ($admin, $id, $provider) {
        $w = tm_withdrawal_get($id, true);
        if ($w['status'] !== 'approved') {
            throw new TmConflict('Approve the request before sending the money.');
        }
        tm_update('tm_withdrawal_requests', ['status' => 'processing'], ['id' => $id]);
        $payoutId = tm_insert('tm_payout_transactions', ['withdrawal_id' => $id, 'provider' => $provider, 'amount_paise' => (int) $w['amount_paise'],
            'status' => 'initiated', 'operator' => $admin['actor']]);
        tm_audit('payout_started', 'withdrawal', $id, ['provider' => $provider, 'payout' => $payoutId, 'amount' => (int) $w['amount_paise']], $admin);
        return ['withdrawal' => $w, 'payout_id' => $payoutId];
    });
    $payoutId = $prepared['payout_id'];
    if ($provider === 'manual') {
        return ['payout_id' => $payoutId, 'status' => 'initiated', 'message' => 'Send the money now, then confirm it with the bank reference.'];
    }
    try {
        $providerPayoutId = $provider === 'mock'
            ? 'mockpout_' . tm_random_id(8)
            : tm_razorpayx_create_payout($prepared['withdrawal'], $payoutId);
        tm_update('tm_payout_transactions', ['provider_payout_id' => $providerPayoutId, 'status' => 'processing'], ['id' => $payoutId]);
        return ['payout_id' => $payoutId, 'provider_payout_id' => $providerPayoutId, 'status' => 'processing',
                'message' => 'The transfer was sent to ' . $provider . '. It is marked paid when the provider confirms it.'];
    } catch (Throwable $e) {
        // The provider refused before taking the money: release the reserve.
        tm_withdraw_payout_failed($payoutId, 'Provider error: ' . mb_substr($e->getMessage(), 0, 200), tm_principal('system', 'payout', 'system', ''));
        throw new TmConflict('The payout provider refused the transfer: ' . mb_substr($e->getMessage(), 0, 200));
    }
}

/* The transfer is confirmed (provider notice or the operator with the
 * bank reference). Only now does the wallet balance go down. */
function tm_withdraw_payout_success(int $payoutId, string $reference, array $confirmer, string $excerpt = ''): bool
{
    return tm_tx(function () use ($payoutId, $reference, $confirmer, $excerpt) {
        $pt = tm_one('SELECT * FROM tm_payout_transactions WHERE id = ? FOR UPDATE', [$payoutId]);
        if (!$pt) {
            throw new TmNotFound('Payout not found.');
        }
        $w = tm_withdrawal_get((int) $pt['withdrawal_id'], true);
        if ($pt['status'] === 'success') {
            return false;   // already confirmed (repeated notice)
        }
        if (!in_array($pt['status'], ['initiated', 'processing'], true) || $w['status'] !== 'processing') {
            throw new TmConflict('This payout is not waiting for confirmation.');
        }
        $t = (int) $w['teacher_id'];
        $amount = (int) $w['amount_paise'];
        tm_wallet_post($t, 'withdrawal_payout', -$amount, -$amount,
            [['teacher:' . $t . ':reserved', 'debit', $amount], ['platform:payouts', 'credit', $amount]],
            'withdrawal', (int) $w['id'], 'withdrawal-paid:' . (int) $w['id'], 'Withdrawal #' . (int) $w['id'] . ' paid (ref ' . $reference . ')', $confirmer['actor']);
        tm_update('tm_payout_transactions', ['status' => 'success', 'reference_id' => mb_substr($reference, 0, 100), 'confirmed_by' => $confirmer['actor'],
            'response_excerpt' => $excerpt !== '' ? mb_substr($excerpt, 0, 1000) : null], ['id' => $payoutId]);
        tm_update('tm_withdrawal_requests', ['status' => 'paid', 'reference_id' => mb_substr($reference, 0, 100), 'paid_at' => tm_now()], ['id' => (int) $w['id']]);
        tm_audit('payout_confirmed', 'withdrawal', (int) $w['id'], ['payout' => $payoutId, 'reference' => $reference, 'amount' => $amount, 'provider' => $pt['provider']], $confirmer);
        tm_notify('teacher', $t, 'Money sent', tm_money($amount) . ' was sent to you (reference ' . $reference . ').', 'teacher/withdraw.php');
        return true;
    });
}

function tm_withdraw_payout_failed(int $payoutId, string $reason, array $actor): bool
{
    return tm_tx(function () use ($payoutId, $reason, $actor) {
        $pt = tm_one('SELECT * FROM tm_payout_transactions WHERE id = ? FOR UPDATE', [$payoutId]);
        if (!$pt) {
            throw new TmNotFound('Payout not found.');
        }
        $w = tm_withdrawal_get((int) $pt['withdrawal_id'], true);
        if ($pt['status'] === 'failed' || $pt['status'] === 'success' || $w['status'] !== 'processing') {
            return false;
        }
        tm_update('tm_payout_transactions', ['status' => 'failed', 'failure_reason' => mb_substr($reason, 0, 255)], ['id' => $payoutId]);
        tm_withdraw_release($w, 'failed', $reason, $actor, 'payout_failed');
        tm_notify('teacher', (int) $w['teacher_id'], 'Transfer failed', 'Withdrawal #' . (int) $w['id'] . ' could not be sent: ' . $reason . ' The money is back in your wallet.', 'teacher/withdraw.php');
        return true;
    });
}

/* The operator confirms a manual transfer (needs the UTR / bank reference). */
function tm_withdraw_confirm_manual(array $admin, int $withdrawalId, string $reference): void
{
    if (!tm_is_payout_operator($admin)) {
        throw new TmForbidden('Only a payout operator can confirm a transfer.');
    }
    $pt = tm_one('SELECT * FROM tm_payout_transactions WHERE withdrawal_id = ? AND status IN (?, ?) ORDER BY id DESC LIMIT 1', [$withdrawalId, 'initiated', 'processing']);
    if (!$pt) {
        throw new TmConflict('Start the payout first ("Send money").');
    }
    if ($pt['provider'] !== 'manual') {
        throw new TmConflict('This transfer goes through ' . $pt['provider'] . '; it is confirmed by the provider.');
    }
    tm_withdraw_payout_success((int) $pt['id'], $reference, $admin);
}

function tm_withdraw_fail_manual(array $admin, int $withdrawalId, string $reason): void
{
    if (!tm_is_payout_operator($admin)) {
        throw new TmForbidden('Only a payout operator can do this.');
    }
    $pt = tm_one('SELECT * FROM tm_payout_transactions WHERE withdrawal_id = ? AND status IN (?, ?) ORDER BY id DESC LIMIT 1', [$withdrawalId, 'initiated', 'processing']);
    if (!$pt) {
        throw new TmConflict('There is no transfer in progress.');
    }
    if ($pt['provider'] === 'razorpayx') {
        throw new TmConflict('RazorpayX reports the result itself.');
    }
    tm_withdraw_payout_failed((int) $pt['id'], $reason, $admin);
}
