<?php
/*
 * Teacher Enterprise Module: creates its tables (database/teacher_module_schema.sql
 * and indexes.sql) through PHP, for hosts where nobody imports SQL files by hand.
 * The website admin's "Teacher Enterprise → Set up" page uses it. Running it
 * again changes nothing (CREATE TABLE IF NOT EXISTS; existing indexes and
 * triggers are skipped). Only tm_ tables are created.
 */
declare(strict_types=1);

if (basename((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

/* The tables the schema makes (used to tell whether the module is installed). */
const TM_INSTALL_TABLES = 23;
const TM_INSTALL_TRIGGERS = 6;

/* Splits an SQL file into statements: ; ends one, except inside quotes; "-- " comments are dropped. */
function tm_sql_statements(string $sql): array
{
    $out = [];
    $buf = '';
    $len = strlen($sql);
    $quote = null;
    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        if ($quote !== null) {
            $buf .= $ch;
            if ($ch === '\\') {
                $buf .= $sql[++$i] ?? '';
            } elseif ($ch === $quote) {
                $quote = null;
            }
            continue;
        }
        if ($ch === '-' && substr($sql, $i, 3) === '-- ') {
            $end = strpos($sql, "\n", $i);
            $i = $end === false ? $len : $end;
            $buf .= "\n";
            continue;
        }
        if ($ch === "'" || $ch === '"' || $ch === '`') {
            $quote = $ch;
        }
        if ($ch === ';') {
            if (trim($buf) !== '') {
                $out[] = trim($buf);
            }
            $buf = '';
            continue;
        }
        $buf .= $ch;
    }
    if (trim($buf) !== '') {
        $out[] = trim($buf);
    }
    return $out;
}

/* What is in the database now: tables and triggers of the module. */
function tm_install_status(PDO $pdo): array
{
    $tables = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'tm\\_%'")->fetchColumn();
    $triggers = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME LIKE 'tm\\_%'")->fetchColumn();
    return ['tables' => $tables, 'triggers' => $triggers,
            'installed' => $tables >= TM_INSTALL_TABLES, 'protected' => $triggers >= TM_INSTALL_TRIGGERS];
}

/*
 * Runs the schema and the indexes. Returns ['statements' => n, 'warnings' => [...]].
 * A trigger the database refuses (some shared hosts allow none) is a warning, not
 * a failure: the module's own code never changes ledger rows either.
 * Throws RuntimeException when a table cannot be made.
 */
function tm_install_schema(PDO $pdo, ?string $root = null): array
{
    $root = $root ?? dirname(__DIR__);
    $done = 0;
    $warnings = [];
    foreach (['teacher_module_schema.sql', 'indexes.sql'] as $file) {
        $sql = @file_get_contents($root . '/database/' . $file);
        if ($sql === false) {
            throw new RuntimeException('The file database/' . $file . ' of the Teacher Enterprise Module is missing.');
        }
        foreach (tm_sql_statements($sql) as $stmt) {
            try {
                $pdo->exec($stmt);
                $done++;
            } catch (PDOException $e) {
                $code = (string) ($e->errorInfo[1] ?? '');
                if ($code === '1061' || $code === '1359') {
                    continue;   // the index or trigger is there already
                }
                if (stripos($stmt, 'CREATE TRIGGER') === 0) {
                    $warnings[] = 'A safety trigger was not created (' . $e->getMessage() . ').';
                    continue;
                }
                throw new RuntimeException('The table set-up stopped: ' . $e->getMessage());
            }
        }
    }
    return ['statements' => $done, 'warnings' => $warnings];
}
