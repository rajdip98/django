<?php
/*
 * Teacher Enterprise Module: tamper-evident audit log.
 * Each row stores an HMAC of its own content and of the previous row's
 * hash. Changing or deleting a row breaks the chain, and the key lives in
 * the configuration, not in the database. The table is append-only (the
 * schema adds triggers that refuse UPDATE and DELETE).
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath((string) $_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    http_response_code(404);   // a library file, never a page of its own
    exit;
}

const TM_AUDIT_GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

function tm_audit_actor(?array $user): array
{
    if (!$user) {
        return ['system', 'system'];
    }
    return [(string) $user['type'], (string) ($user['actor_id'] ?? $user['id'])];
}

/* Writes one audit row. Called inside the same transaction as the change,
 * so a change and its audit row are saved together or not at all. */
function tm_audit(string $action, string $targetType, $targetId, array $details = [], ?array $user = null): void
{
    if ($user === null) {
        try {
            $user = tm_user();
        } catch (Throwable $e) {
            $user = null;
        }
    }
    list($actorType, $actorId) = tm_audit_actor($user);
    tm_tx(function () use ($action, $targetType, $targetId, $details, $actorType, $actorId) {
        // Locks the newest row so two writers cannot fork the chain.
        $prev = tm_val('SELECT entry_hash FROM tm_admin_audit_logs ORDER BY id DESC LIMIT 1 FOR UPDATE');
        $row = [
            'actor_type' => $actorType,
            'actor_id' => mb_substr($actorId, 0, 191),
            'action' => mb_substr($action, 0, 60),
            'target_type' => mb_substr($targetType, 0, 40),
            'target_id' => mb_substr((string) $targetId, 0, 64),
            'details' => $details ? tm_json_encode($details) : null,
            'ip' => tm_is_cli() ? null : tm_client_ip(),
            'user_agent' => tm_is_cli() ? null : tm_user_agent(),
            'prev_hash' => $prev ? (string) $prev : TM_AUDIT_GENESIS,
            'created_at' => tm_now(),
        ];
        $row['entry_hash'] = tm_audit_hash($row);
        tm_insert('tm_admin_audit_logs', $row);
    });
}

function tm_audit_hash(array $row): string
{
    $parts = [$row['prev_hash'], $row['actor_type'], $row['actor_id'], $row['action'], $row['target_type'],
              $row['target_id'], (string) $row['details'], (string) $row['ip'], (string) $row['user_agent'], $row['created_at']];
    return tm_hmac(implode("\x1f", $parts), 'audit-chain');
}

/* Checks the whole chain. Returns ['ok' => bool, 'checked' => n, 'broken_at' => id|null]. */
function tm_audit_verify(): array
{
    $prev = TM_AUDIT_GENESIS;
    $checked = 0;
    $lastId = 0;
    do {
        $rows = tm_all('SELECT * FROM tm_admin_audit_logs WHERE id > ? ORDER BY id LIMIT 1000', [$lastId]);
        foreach ($rows as $row) {
            $checked++;
            $lastId = (int) $row['id'];
            if ($row['prev_hash'] !== $prev || !hash_equals(tm_audit_hash($row), (string) $row['entry_hash'])) {
                return ['ok' => false, 'checked' => $checked, 'broken_at' => $lastId];
            }
            $prev = (string) $row['entry_hash'];
        }
    } while (count($rows) === 1000);
    return ['ok' => true, 'checked' => $checked, 'broken_at' => null];
}
