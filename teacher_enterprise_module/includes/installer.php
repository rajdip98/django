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

/* The six triggers that keep the money and audit rows from being changed or deleted. */
const TM_APPEND_ONLY_TRIGGERS = [
    'tm_ledger_no_update' => ['tm_wallet_ledger', 'UPDATE'], 'tm_ledger_no_delete' => ['tm_wallet_ledger', 'DELETE'],
    'tm_wallet_txn_no_update' => ['tm_wallet_transactions', 'UPDATE'], 'tm_wallet_txn_no_delete' => ['tm_wallet_transactions', 'DELETE'],
    'tm_audit_no_update' => ['tm_admin_audit_logs', 'UPDATE'], 'tm_audit_no_delete' => ['tm_admin_audit_logs', 'DELETE'],
];

/* What is in the database now: tables and triggers of the module. */
function tm_install_status(PDO $pdo): array
{
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $names = "'" . implode("','", array_keys(TM_APPEND_ONLY_TRIGGERS)) . "'";
    if ($driver === 'pgsql') {
        $tables = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = current_schema() AND table_name LIKE 'tm\\_%'")->fetchColumn();
        $triggers = (int) $pdo->query("SELECT COUNT(DISTINCT trigger_name) FROM information_schema.triggers WHERE trigger_schema = current_schema() AND trigger_name IN ($names)")->fetchColumn();
    } elseif ($driver === 'sqlite') {
        $tables = (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name LIKE 'tm\\_%' ESCAPE '\\'")->fetchColumn();
        $triggers = (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'trigger' AND name IN ($names)")->fetchColumn();
    } else {
        $tables = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE 'tm\\_%'")->fetchColumn();
        $triggers = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME IN ($names)")->fetchColumn();
    }
    return ['tables' => $tables, 'triggers' => $triggers, 'driver' => $driver,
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
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $done = 0;
    $warnings = [];
    foreach (tm_schema_statements($driver, $root) as $stmt) {
        try {
            $pdo->exec($stmt);
            $done++;
        } catch (PDOException $e) {
            $code = (string) ($e->errorInfo[1] ?? '');
            if ($driver === 'mysql' && ($code === '1061' || $code === '1359')) {
                continue;   // the index or trigger is there already
            }
            if (preg_match('/^(CREATE|DROP) (OR REPLACE )?(TRIGGER|FUNCTION)/i', $stmt)) {
                $warnings[] = 'A safety trigger was not created (' . $e->getMessage() . ').';
                continue;
            }
            throw new RuntimeException('The table set-up stopped: ' . $e->getMessage());
        }
    }
    return ['statements' => $done, 'warnings' => $warnings];
}

/*
 * The statements that make the module's tables on this kind of database.
 * database/teacher_module_schema.sql and indexes.sql are written for MySQL;
 * for PostgreSQL and SQLite each table is translated line by line:
 *   AUTO_INCREMENT id        → BIGSERIAL (PostgreSQL) / INTEGER PRIMARY KEY AUTOINCREMENT (SQLite)
 *   ENUM('a','b')            → VARCHAR with CHECK (column IN ('a','b'))
 *   UNSIGNED                 → CHECK (column >= 0)
 *   DATETIME                 → TIMESTAMP(0) (PostgreSQL)
 *   ON UPDATE CURRENT_TIMESTAMP → a trigger that sets updated_at
 *   KEY / UNIQUE KEY         → CREATE INDEX / a UNIQUE constraint
 *   SIGNAL triggers          → triggers that refuse the change
 */
function tm_schema_statements(string $driver, ?string $root = null): array
{
    $root = $root ?? dirname(__DIR__);
    $files = [];
    foreach (['teacher_module_schema.sql', 'indexes.sql'] as $file) {
        $sql = @file_get_contents($root . '/database/' . $file);
        if ($sql === false) {
            throw new RuntimeException('The file database/' . $file . ' of the Teacher Enterprise Module is missing.');
        }
        $files[$file] = tm_sql_statements($sql);
    }
    if ($driver === 'mysql') {
        return array_merge($files['teacher_module_schema.sql'], $files['indexes.sql']);
    }
    if ($driver !== 'pgsql' && $driver !== 'sqlite') {
        throw new RuntimeException('The Teacher Enterprise Module works with MySQL, PostgreSQL or SQLite, not ' . $driver . '.');
    }
    $tables = [];
    $indexes = [];
    $touch = [];
    $rest = [];
    foreach ($files['teacher_module_schema.sql'] as $stmt) {
        if (preg_match('/^SET NAMES/i', $stmt) || preg_match('/^DROP TRIGGER/i', $stmt)) {
            continue;
        }
        if (preg_match('/^CREATE TABLE IF NOT EXISTS (\w+) \((.*)\)\s*ENGINE=/s', $stmt, $m)) {
            list($create, $idx, $hasUpdated) = tm_schema_table($m[1], $m[2], $driver);
            $tables[] = $create;
            $indexes = array_merge($indexes, $idx);
            if ($hasUpdated) {
                $touch[] = $m[1];
            }
        } elseif (preg_match('/^INSERT IGNORE INTO/i', $stmt)) {
            $rest[] = $driver === 'sqlite' ? preg_replace('/^INSERT IGNORE INTO/i', 'INSERT OR IGNORE INTO', $stmt)
                                           : preg_replace('/^INSERT IGNORE INTO/i', 'INSERT INTO', $stmt) . ' ON CONFLICT DO NOTHING';
        } elseif (!preg_match('/^CREATE TRIGGER/i', $stmt)) {
            throw new RuntimeException('Cannot translate this statement of the schema: ' . substr($stmt, 0, 80));
        }
    }
    foreach ($files['indexes.sql'] as $stmt) {
        $indexes[] = preg_replace('/^CREATE INDEX /i', 'CREATE INDEX IF NOT EXISTS ', $stmt);
    }
    $out = array_merge($tables, $indexes, $rest);
    if ($driver === 'pgsql') {
        $out[] = "CREATE OR REPLACE FUNCTION tm_touch_updated_at() RETURNS trigger AS \$\$ BEGIN NEW.updated_at := (now() AT TIME ZONE 'UTC'); RETURN NEW; END \$\$ LANGUAGE plpgsql";
        foreach ($touch as $table) {
            $out[] = "DROP TRIGGER IF EXISTS tm_touch_$table ON $table";
            $out[] = "CREATE TRIGGER tm_touch_$table BEFORE UPDATE ON $table FOR EACH ROW EXECUTE PROCEDURE tm_touch_updated_at()";
        }
        $out[] = "CREATE OR REPLACE FUNCTION tm_append_only() RETURNS trigger AS \$\$ BEGIN RAISE EXCEPTION '% is append-only', TG_TABLE_NAME; END \$\$ LANGUAGE plpgsql";
        foreach (TM_APPEND_ONLY_TRIGGERS as $name => list($table, $event)) {
            $out[] = "DROP TRIGGER IF EXISTS $name ON $table";
            $out[] = "CREATE TRIGGER $name BEFORE $event ON $table FOR EACH ROW EXECUTE PROCEDURE tm_append_only()";
        }
    } else {
        foreach ($touch as $table) {
            $out[] = "CREATE TRIGGER IF NOT EXISTS tm_touch_$table AFTER UPDATE ON $table FOR EACH ROW WHEN NEW.updated_at IS OLD.updated_at " .
                     "BEGIN UPDATE $table SET updated_at = CURRENT_TIMESTAMP WHERE id = NEW.id; END";
        }
        foreach (TM_APPEND_ONLY_TRIGGERS as $name => list($table, $event)) {
            $out[] = "CREATE TRIGGER IF NOT EXISTS $name BEFORE $event ON $table BEGIN SELECT RAISE(ABORT, '$table is append-only'); END";
        }
    }
    return $out;
}

/* One MySQL CREATE TABLE body → [CREATE TABLE, [CREATE INDEX…], has an updated_at that MySQL keeps up to date]. */
function tm_schema_table(string $table, string $body, string $driver): array
{
    $cols = [];
    $indexes = [];
    $hasUpdated = false;
    $autoId = null;
    foreach (preg_split('/\r?\n/', $body) as $line) {
        $line = rtrim(trim($line), ',');
        if ($line === '') {
            continue;
        }
        if (preg_match('/^PRIMARY KEY \((\w+)\)$/', $line, $m) && $m[1] === $autoId && $driver === 'sqlite') {
            continue;   // already INTEGER PRIMARY KEY AUTOINCREMENT
        }
        if (preg_match('/^(PRIMARY KEY|CONSTRAINT) /', $line)) {
            $cols[] = $line;
            continue;
        }
        if (preg_match('/^UNIQUE KEY (\w+) (\(.*\))$/', $line, $m)) {
            $cols[] = 'CONSTRAINT ' . $m[1] . ' UNIQUE ' . $m[2];
            continue;
        }
        if (preg_match('/^KEY (\w+) (\(.*\))$/', $line, $m)) {
            $indexes[] = 'CREATE INDEX IF NOT EXISTS ' . $m[1] . ' ON ' . $table . ' ' . $m[2];
            continue;
        }
        if (!preg_match('/^(\w+)\s+(.*)$/', $line, $m)) {
            throw new RuntimeException("Cannot translate a line of $table: $line");
        }
        list(, $name, $def) = $m;
        $def = preg_replace("/\s*COMMENT '(?:[^'\\\\]|\\\\.|'')*'/", '', $def);
        if (stripos($def, 'ON UPDATE CURRENT_TIMESTAMP') !== false) {
            $hasUpdated = true;
            $def = str_ireplace(' ON UPDATE CURRENT_TIMESTAMP', '', $def);
        }
        if (!preg_match('/^(ENUM\((.*?)\)|(BIGINT|INT|TINYINT)(\(\d+\))?( UNSIGNED)?|VARCHAR\(\d+\)|CHAR\(\d+\)|TEXT|DATETIME|DECIMAL\((\d+),(\d+)\))\s*(.*)$/i', $def, $t)) {
            throw new RuntimeException("Cannot translate the type of $table.$name: $def");
        }
        $type = strtoupper($t[1]);
        $mods = trim($t[8] ?? '');
        $checks = [];
        if (stripos($mods, 'AUTO_INCREMENT') !== false) {
            $autoId = $name;
            $cols[] = $driver === 'pgsql' ? "$name BIGSERIAL NOT NULL" : "$name INTEGER PRIMARY KEY AUTOINCREMENT";
            continue;
        }
        if (strpos($type, 'ENUM(') === 0) {
            preg_match_all("/'([^']*)'/", $t[2], $vals);
            $type = 'VARCHAR(' . max(array_map('strlen', $vals[1])) . ')';
            $checks[] = "$name IN ('" . implode("','", $vals[1]) . "')";
        } elseif (!empty($t[3])) {
            $int = strtoupper($t[3]);
            $unsigned = !empty($t[5]);
            $type = $driver === 'sqlite' ? 'INTEGER'
                : ($int === 'BIGINT' || ($int === 'INT' && $unsigned) ? 'BIGINT' : ($int === 'TINYINT' ? 'SMALLINT' : 'INTEGER'));   // INT UNSIGNED goes past PostgreSQL's INTEGER
            if (!empty($t[5])) {
                $checks[] = "$name >= 0";
            }
        } elseif ($type === 'DATETIME') {
            $type = $driver === 'pgsql' ? 'TIMESTAMP(0)' : 'DATETIME';
        } elseif (!empty($t[6])) {
            $type = 'NUMERIC(' . $t[6] . ',' . $t[7] . ')';
        }
        if ($driver === 'pgsql') {
            $mods = preg_replace('/DEFAULT CURRENT_TIMESTAMP/i', "DEFAULT (now() AT TIME ZONE 'UTC')", $mods);
        }
        $line = trim("$name $type $mods");
        foreach ($checks as $c) {
            $line .= " CHECK ($c)";
        }
        $cols[] = $line;
    }
    return ["CREATE TABLE IF NOT EXISTS $table (\n  " . implode(",\n  ", $cols) . "\n)", $indexes, $hasUpdated];
}
