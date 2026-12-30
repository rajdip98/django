<?php
/*
 * The website's database for eight database programs (website admin → Settings → Database → "Copies for other databases"):
 *   sqlite, mysql, pgsql      the website itself can run on these (site-db.php): the very tables it makes
 *   mongodb, cassandra,       copies of all the data, for those programs. The website does not run on them: they need
 *   elasticsearch, redis      servers of their own, which cPanel hosting does not have.
 *   pgvector, qdrant          the vector database: exams, questions, shop items, library and notices as search vectors
 * dbc_catalog() is one list of every table: the website (site-db.php), Teacher Enterprise (teacher_enterprise_module,
 * tables starting with tm_) and the withdrawal approvals (teacher_withdrawal_system.php).
 *   dbc_export($kind, null, $emit)   tables only (database/<kind>/ in the project: deploy/make_all_databases.php)
 *   dbc_export($kind, $pdo, $emit)   the same with every row of the database $pdo
 *   dbc_download($kind)              the admin's download, with the data of now
 * Used by admin.php and deploy/make_all_databases.php. Not a page of its own.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/db-export.php';

const DBC_NAME = 'studentcartonline';   // the database, keyspace, collection and index names of the copies
const DBC_BATCH = 100;                  // rows in one INSERT / one insert call
const DBC_BULK = 500;                   // rows in one Elasticsearch request
const DBC_DIMS = 384;                   // numbers in one search vector
// What separates the words of a vector: spaces, punctuation (ASCII, Latin-1, the danda । ॥, general and CJK punctuation).
// Fixed code points, so that PostgreSQL (sco_embed) splits the same way whatever its language settings.
const DBC_SPLIT = '\x00-\x2F\x3A-\x40\x5B-\x60\x7B-\x7F\x{A0}-\x{BF}\x{964}\x{965}\x{2000}-\x{206F}\x{3000}-\x{303F}\x{FEFF}';
const DBC_SPLIT_PG = '\x01-\x2F\x3A-\x40\x5B-\x60\x7B-\x7F\u00A0-\u00BF\u0964\u0965\u2000-\u206F\u3000-\u303F\uFEFF';

/* The copies: name, file ending, what it is. 'db' groups the two vector databases. */
function dbc_kinds() {
    return [
        'sqlite' => ['db' => 'SQLite', 'name' => 'SQLite', 'ext' => 'sqlite', 'type' => 'application/vnd.sqlite3',
                     'about' => 'One database file. Open it with DB Browser for SQLite, or use it as the website’s own database file.'],
        'mysql' => ['db' => 'MySQL / MariaDB', 'name' => 'MySQL / MariaDB', 'ext' => 'mysql.sql', 'type' => 'application/sql',
                    'about' => 'For cPanel → phpMyAdmin → Import. Everything, Teacher Enterprise and withdrawals too.'],
        'pgsql' => ['db' => 'PostgreSQL', 'name' => 'PostgreSQL', 'ext' => 'pgsql.sql', 'type' => 'application/sql',
                    'about' => 'For psql or pgAdmin → Query Tool. The website can run on it (Settings → Database above).'],
        'mongodb' => ['db' => 'MongoDB', 'name' => 'MongoDB', 'ext' => 'mongodb.js', 'type' => 'text/plain',
                      'about' => 'A mongosh script: one collection per table, checked by rules. MongoDB Atlas or your own server.'],
        'cassandra' => ['db' => 'Cassandra', 'name' => 'Apache Cassandra', 'ext' => 'cql', 'type' => 'text/plain',
                        'about' => 'A cqlsh file: keyspace, tables, search indexes and rows. Cassandra 5 or DataStax Astra DB.'],
        'elasticsearch' => ['db' => 'Elasticsearch', 'name' => 'Elasticsearch', 'ext' => 'elasticsearch.sh', 'type' => 'text/plain',
                            'about' => 'A script that makes one search index per table and loads the rows. Elastic Cloud or your own server.'],
        'redis' => ['db' => 'Redis', 'name' => 'Redis', 'ext' => 'redis.txt', 'type' => 'text/plain',
                    'about' => 'redis-cli commands: every row as a hash, with lists to find rows. Redis Cloud or your own server.'],
        'pgvector' => ['db' => 'Vector database', 'name' => 'pgvector (PostgreSQL)', 'ext' => 'pgvector.sql', 'type' => 'application/sql',
                       'about' => 'Search by meaning in PostgreSQL with pgvector (Supabase, Neon or your own).'],
        'qdrant' => ['db' => 'Vector database', 'name' => 'Qdrant', 'ext' => 'qdrant.sh', 'type' => 'text/plain',
                     'about' => 'The same vectors for Qdrant (Qdrant Cloud or your own server).'],
    ];
}

/* The three parts of the database. */
function dbc_parts() {
    return [
        'site' => 'The website (html_site/site-db.php)',
        'tm' => 'Teacher Enterprise (teacher_enterprise_module): tables starting with tm_',
        'tws' => 'Withdrawal approvals (html_site/teacher_withdrawal_system.php)',
    ];
}

/* Where Teacher Enterprise is: public_html/teacher_enterprise_module on the server, next to html_site in the project. */
function dbc_module_dir() {
    foreach ([__DIR__ . '/teacher_enterprise_module', dirname(__DIR__) . '/teacher_enterprise_module'] as $dir) {
        if (is_file($dir . '/includes/installer.php')) {
            return $dir;
        }
    }
    return '';
}

/* The statements that make every table on $driver (sqlite, mysql or pgsql), by part, in the order to run them. */
function dbc_statements($driver) {
    $parts = ['site' => db_schema($driver), 'tm' => [], 'tws' => []];
    $dir = dbc_module_dir();
    if ($dir !== '') {
        require_once $dir . '/includes/installer.php';
        $parts['tm'] = tm_schema_statements($driver, $dir);
    }
    $tws = __DIR__ . '/teacher_withdrawal_system.php';
    if (is_file($tws)) {
        if (!defined('TWS_LIBRARY')) {
            define('TWS_LIBRARY', true);   // its functions only: the page itself does not run
        }
        require_once $tws;
        $parts['tws'] = tws_schema_sql($driver);
    }
    return $parts;
}

/*
 * Every table, read from the MySQL statements above:
 *   [table => ['part', 'note', 'cols' => [name => column], 'primary' => [cols], 'unique' => [name => cols],
 *              'keys' => [name => cols], 'foreign' => [['cols', 'table', 'to']]]]
 * A column: ['kind' => string|text|small|int|bigint|decimal|double|datetime|date, 'sql' (its MySQL type), 'null',
 *            'auto', 'default', 'len', 'scale', 'values' (of an ENUM), 'note'].
 */
function dbc_catalog() {
    static $catalog = null;
    if ($catalog !== null) {
        return $catalog;
    }
    $notes = db_export_notes();
    $catalog = [];
    foreach (dbc_statements('mysql') as $part => $list) {
        foreach ($list as $sql) {
            $sql = trim($sql);
            if (preg_match('/^CREATE TABLE IF NOT EXISTS `?(\w+)`?\s*\((.*)\)([^()]*)$/s', $sql, $m)) {
                $catalog[$m[1]] = dbc_parse_table($m[2], $m[3], $part, $notes[$m[1]] ?? ['', []]);
            } elseif (preg_match('/^CREATE\s+(UNIQUE\s+)?INDEX\s+(?:IF NOT EXISTS\s+)?`?(\w+)`?\s+ON\s+`?(\w+)`?\s*\(([^)]*)\)/i', $sql, $m)
                      && isset($catalog[$m[3]])) {
                $catalog[$m[3]][$m[1] !== '' ? 'unique' : 'keys'][$m[2]] = dbc_names($m[4]);
            }
        }
    }
    return $catalog;
}

function dbc_names($list) {
    return array_values(array_filter(array_map(function ($c) { return trim($c, " `\"\t\r\n"); }, explode(',', $list)), 'strlen'));
}

function dbc_unquote($s) {
    return strtr($s, ["''" => "'", "\\'" => "'", '\\\\' => '\\', '\\n' => "\n"]);
}

function dbc_parse_table($body, $tail, $part, $note) {
    $t = ['part' => $part, 'note' => $note[0], 'cols' => [], 'primary' => [], 'unique' => [], 'keys' => [], 'foreign' => []];
    if ($t['note'] === '' && preg_match("/COMMENT\s*=?\s*'((?:[^'\\\\]|''|\\\\.)*)'/", $tail, $c)) {
        $t['note'] = dbc_unquote($c[1]);
    }
    foreach (preg_split('/,\s*\n/', trim($body)) as $line) {
        $line = trim($line);
        if (preg_match('/^PRIMARY KEY\s*\(([^)]*)\)/i', $line, $m)) {
            $t['primary'] = dbc_names($m[1]);
        } elseif (preg_match('/^UNIQUE\s+(?:KEY|INDEX)\s+`?(\w+)`?\s*\(([^)]*)\)/i', $line, $m)) {
            $t['unique'][$m[1]] = dbc_names($m[2]);
        } elseif (preg_match('/^(?:KEY|INDEX)\s+`?(\w+)`?\s*\(([^)]*)\)/i', $line, $m)) {
            $t['keys'][$m[1]] = dbc_names($m[2]);
        } elseif (preg_match('/^(?:CONSTRAINT\s+`?\w+`?\s+)?FOREIGN KEY\s*\(([^)]*)\)\s*REFERENCES\s+`?(\w+)`?\s*\(([^)]*)\)/i', $line, $m)) {
            $t['foreign'][] = ['cols' => dbc_names($m[1]), 'table' => $m[2], 'to' => dbc_names($m[3])];
        } elseif (preg_match('/^(?:CONSTRAINT\s+`?\w+`?\s+)?CHECK\b/i', $line)) {
            continue;
        } elseif (preg_match('/^`?(\w+)`?\s+([A-Za-z]+)\s*(?:\(([^)]*)\))?(.*)$/s', $line, $m)) {
            $t['cols'][$m[1]] = dbc_parse_column(strtoupper($m[2]), $m[3], $m[4], $note[1][$m[1]] ?? '');
        } else {
            throw new RuntimeException('db-copies.php does not understand this line of a table: ' . $line);
        }
    }
    return $t;
}

function dbc_parse_column($type, $args, $rest, $note) {
    $unsigned = (bool) preg_match('/\bUNSIGNED\b/i', $rest);
    $col = ['kind' => '', 'sql' => $type . ($args !== '' ? '(' . $args . ')' : '') . ($unsigned ? ' UNSIGNED' : ''),
            'null' => !preg_match('/\bNOT\s+NULL\b/i', $rest), 'auto' => (bool) preg_match('/\bAUTO_INCREMENT\b/i', $rest),
            'default' => null, 'len' => 0, 'scale' => 0, 'values' => [], 'char' => $type === 'CHAR', 'note' => $note];
    if (preg_match("/\bDEFAULT\s+('(?:[^'\\\\]|''|\\\\.)*'|[-+\w.]+)/i", $rest, $d)) {
        $col['default'] = $d[1][0] === "'" ? dbc_unquote(substr($d[1], 1, -1)) : $d[1];
    }
    if ($note === '' && preg_match("/\bCOMMENT\s+'((?:[^'\\\\]|''|\\\\.)*)'/i", $rest, $c)) {
        $col['note'] = dbc_unquote($c[1]);
    }
    switch ($type) {
        case 'VARCHAR':
        case 'CHAR':
            $col['kind'] = 'string';
            $col['len'] = (int) $args;
            break;
        case 'ENUM':
            $col['kind'] = 'string';
            preg_match_all("/'((?:[^'\\\\]|''|\\\\.)*)'/", $args, $v);
            $col['values'] = array_map('dbc_unquote', $v[1]);
            $col['len'] = max(array_map('strlen', $col['values']));
            break;
        case 'TINYTEXT':
        case 'TEXT':
        case 'MEDIUMTEXT':
        case 'LONGTEXT':
            $col['kind'] = 'text';
            break;
        case 'TINYINT':
        case 'SMALLINT':
            $col['kind'] = 'small';
            break;
        case 'MEDIUMINT':
        case 'INT':
        case 'INTEGER':
            $col['kind'] = $unsigned ? 'bigint' : 'int';
            break;
        case 'BIGINT':
            $col['kind'] = 'bigint';
            break;
        case 'DECIMAL':
        case 'NUMERIC':
            $col['kind'] = 'decimal';
            $p = array_map('intval', explode(',', $args . ',0'));
            $col['len'] = $p[0];
            $col['scale'] = $p[1];
            break;
        case 'DATETIME':
        case 'TIMESTAMP':
            $col['kind'] = 'datetime';
            break;
        case 'DATE':
            $col['kind'] = 'date';
            break;
        case 'FLOAT':
        case 'DOUBLE':
            $col['kind'] = 'double';
            break;
        default:
            throw new RuntimeException('db-copies.php does not know the column type ' . $type);
    }
    return $col;
}

/* The column's type, as in the MySQL table: e.g. "VARCHAR(191) NOT NULL DEFAULT ''". */
function dbc_type_text($col) {
    return $col['sql'] . ($col['null'] ? ' NULL' : ' NOT NULL') . ($col['auto'] ? ' AUTO_INCREMENT' : '') .
           ($col['default'] !== null ? ' DEFAULT ' . (preg_match('/^[-\d.]+$|^CURRENT_TIMESTAMP$/i', $col['default']) ? $col['default'] : "'" . $col['default'] . "'") : '');
}

/* Columns left out of the search copies (Elasticsearch, vectors): passwords, codes, keys, bank account numbers. */
function dbc_secret($name) {
    return (bool) preg_match('/password|secret|token|otp|reset_hash|vault_hash|code_hash|backup_codes|account_number|api_key|cookie/i', $name);
}

function dbc_is_int($col) {
    return in_array($col['kind'], ['small', 'int', 'bigint'], true);
}

/* A value of the database, made right for its column: a whole number, a number as text, a time "YYYY-MM-DD HH:MM:SS"… */
function dbc_value($col, $v) {
    if ($v === null) {
        return null;
    }
    switch ($col['kind']) {
        case 'small':
        case 'int':
        case 'bigint':
            if (is_int($v)) {
                return $v;
            }
            $v = trim((string) $v);
            if (preg_match('/^-?\d+$/', $v)) {
                return (int) $v;
            }
            return is_numeric($v) ? (int) round((float) $v) : ($col['null'] ? null : 0);
        case 'decimal':
            $v = trim((string) $v);
            return is_numeric($v) ? $v : ($col['null'] ? null : '0');
        case 'double':
            return is_numeric($v) ? (float) $v : ($col['null'] ? null : 0.0);
        case 'datetime':
            $v = trim((string) $v);
            if (preg_match('/^(\d{4}-\d{2}-\d{2})(?:[ T](\d{2}:\d{2})(:\d{2})?)?/', $v, $m) && $m[1] !== '0000-00-00') {
                return $m[1] . ' ' . (isset($m[2]) && $m[2] !== '' ? $m[2] . ($m[3] ?? '' ?: ':00') : '00:00:00');
            }
            return null;                       // not a time
        case 'date':
            return preg_match('/^(\d{4}-\d{2}-\d{2})/', trim((string) $v), $m) && $m[1] !== '0000-00-00' ? $m[1] : null;
        default:
            return $col['char'] ? rtrim((string) $v, ' ') : (string) $v;   // CHAR: PostgreSQL adds spaces, MySQL takes them off
    }
}

/* Text as UTF-8 (a wrong byte becomes ?), for the programs that refuse anything else. */
function dbc_utf8($s) {
    return mb_check_encoding($s, 'UTF-8') ? $s : mb_convert_encoding($s, 'UTF-8', 'UTF-8');
}

/* The tables of the catalog that are in the database $pdo, with their number of rows. */
function dbc_live_tables($pdo) {
    $have = [];
    foreach (array_keys(dbc_catalog()) as $table) {
        try {
            $st = @$pdo->query('SELECT COUNT(*) FROM ' . $table);
            if ($st) {
                $have[$table] = (int) $st->fetchColumn();
            }
        } catch (PDOException $e) {
            // not made yet (Teacher Enterprise and the withdrawal page make their tables on their first visit)
        }
    }
    return $have;
}

/* The rows of $table, oldest first. $raw: texts and times exactly as the database gives them (for the SQL copies). */
function dbc_rows($pdo, $table, $t, $raw = false) {
    $q = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? '`' : '"';
    $order = array_map(function ($c) use ($q) { return $q . $c . $q; }, $t['primary'] ?: [array_key_first($t['cols'])]);
    $st = $pdo->query("SELECT * FROM $table ORDER BY " . implode(', ', $order));
    while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
        $row = [];
        foreach ($t['cols'] as $name => $col) {
            $v = $r[$name] ?? null;
            $row[$name] = $raw && !dbc_is_int($col) ? ($v === null ? null : ($col['char'] ? rtrim((string) $v, ' ') : (string) $v)) : dbc_value($col, $v);
        }
        yield $row;
    }
}

/* A row's primary key as one text (several columns joined by |). */
function dbc_key($t, $row) {
    return implode('|', array_map(function ($c) use ($row) { return (string) $row[$c]; }, $t['primary']));
}

/* ------------------------------------------------------------------------------------------------------------ */
/* The writing of one copy                                                                                       */
/* ------------------------------------------------------------------------------------------------------------ */

/*
 * Writes the copy $kind through $emit (a function given each piece of text). With $pdo every row of that database is
 * written too, otherwise only the tables. Returns the number of rows (or vectors) written.
 */
function dbc_export($kind, $pdo, $emit) {
    $writers = ['sqlite' => 'dbc_write_sql', 'mysql' => 'dbc_write_sql', 'pgsql' => 'dbc_write_sql', 'mongodb' => 'dbc_write_mongodb',
                'cassandra' => 'dbc_write_cassandra', 'elasticsearch' => 'dbc_write_elasticsearch', 'redis' => 'dbc_write_redis',
                'pgvector' => 'dbc_write_pgvector', 'qdrant' => 'dbc_write_qdrant'];
    if (!isset($writers[$kind])) {
        throw new RuntimeException('Unknown copy: ' . $kind);
    }
    $have = $pdo !== null ? dbc_live_tables($pdo) : [];
    return $writers[$kind]($kind, $pdo, $emit, $have);
}

/* The copy as text. */
function dbc_export_text($kind, $pdo = null) {
    $out = '';
    dbc_export($kind, $pdo, function ($s) use (&$out) { $out .= $s; });
    return $out;
}

/* The heading of a copy: what it is, how to use it, and its tables. $c: the comment sign of that language. */
function dbc_heading($kind, $pdo, $have, $c) {
    $k = dbc_kinds()[$kind];
    $line = str_repeat('=', 110);
    $search = in_array($kind, ['elasticsearch', 'pgvector', 'qdrant'], true);
    $out = [$line, 'Student Cart Online (studentcartonline.in): the database for ' . $k['name'] . ', schema version ' . DB_SCHEMA_VERSION .
            ($pdo !== null ? ', with the data of ' . date('Y-m-d H:i') . ' (server time).' : ', tables only (no data).'),
            'Made by html_site/db-copies.php' . ($pdo !== null ? ' (website admin → Settings → Database → Copies for other databases).'
                                                            : ' (php deploy/make_all_databases.php writes it again after a change of the tables).'),
            $line];
    if ($pdo !== null) {
        $out[] = $search ? 'A COPY OF THE DATA FOR SEARCHING. Passwords, codes and bank account numbers are left out, but it holds names and'
                         : 'A COPY OF ALL THE DATA. It holds students\' emails, phone numbers and scrambled passwords:';
        $out[] = $search ? 'emails: keep it private.' : 'keep it private.';
        $out[] = '';
    }
    $out[] = 'HOW TO USE IT';
    foreach (dbc_howto($kind, true) as $step) {
        $out[] = ' ' . $step;
    }
    if ($kind === 'pgvector' || $kind === 'qdrant') {
        $out[] = '';
        $out[] = 'WHAT IS IN IT';
        $out[] = ' One vector (' . DBC_DIMS . ' numbers) for each exam, question, shop item, library item and notice, and for Teacher Enterprise';
        $out[] = ' question banks, questions and exams. The website makes the vectors itself from the words (no AI service, no cost):';
        $out[] = ' items that share words come close together. Answers and explanations are left out, so a search cannot give them away.';
        $out[] = ' For search by meaning with an AI model, make the vectors with one that gives ' . DBC_DIMS . ' numbers (e.g. all-MiniLM-L6-v2)';
        $out[] = ' and put them in their place.';
        if ($pdo !== null) {
            $out[] = '';
            foreach (dbc_vector_sources() as $table => $src) {
                if (isset($have[$table])) {
                    $out[] = sprintf(' %-28s %d rows', $table, $have[$table]);
                }
            }
        }
    } else {
        $out[] = '';
        $out[] = 'TABLES' . ($pdo !== null ? ' (rows now)' : '');
        $part = '';
        foreach (dbc_catalog() as $table => $t) {
            if ($t['part'] !== $part) {
                $part = $t['part'];
                $out[] = ' ' . dbc_parts()[$part] . ':';
            }
            $rows = $pdo === null ? '' : (isset($have[$table]) ? ' [' . $have[$table] . ']' : ' [not made yet: no data]');
            $out[] = sprintf('   %-28s %s%s', $table, $t['note'] !== '' ? mb_strimwidth($t['note'], 0, 78, '…') : '', $rows);
        }
    }
    $out[] = $line;
    return implode("\n", array_map(function ($l) use ($c) { return rtrim($c . ' ' . $l); }, $out)) . "\n\n";
}

/* The steps at the top of each copy. */
function dbc_howto($kind, $copy = false) {
    $f = 'this file';
    switch ($kind) {
        case 'sqlite':
            return ['1. Get the free "DB Browser for SQLite" (sqlitebrowser.org) or the sqlite3 program.',
                    '2. sqlite3 studentcartonline.sqlite < ' . $f . '   (DB Browser: New Database → Execute SQL → open ' . $f . ' → Run).',
                    '3. The admin\'s download (Settings → Database → Copies) is a ready .sqlite file with all the data.'];
        case 'mysql':
            return ['1. cPanel → MySQL® Databases: a new database (e.g. youruser_studentcart) and a user with ALL PRIVILEGES on it.',
                    '2. cPanel → phpMyAdmin → click the database → Import → choose ' . $f . ' → Import.',
                    '3. Website admin → Settings → Database: MySQL / MariaDB, localhost, the database name, user and password → Connect.',
                    '   The safety triggers are at the end: if your hosting does not allow triggers, phpMyAdmin stops there; all is made.',
                    ...($copy ? ['   Importing it again into the same database is safe: rows that are there already stay as they are.'] : [])];
        case 'pgsql':
            return ['1. A new database and a user who owns it (pgAdmin, your hosting\'s panel, or: createdb -O youruser studentcart).',
                    '2. psql -h localhost -U youruser -d studentcart -f ' . $f . '   (or pgAdmin → Query Tool → open ' . $f . ' → Execute).',
                    '3. Website admin → Settings → Database: PostgreSQL, the server, database name, user and password → Connect.',
                    ...($copy ? ['   Importing it again into the same database is safe: rows that are there already stay as they are.'] : [])];
        case 'mongodb':
            return ['1. A MongoDB 6 or newer: a free cluster on MongoDB Atlas (mongodb.com/atlas), or your own server.',
                    '2. The MongoDB Shell, mongosh (mongodb.com/try/download/shell).',
                    '3. mongosh "mongodb+srv://USER:PASSWORD@your-cluster.mongodb.net/" --file ' . $f . '   (own computer: mongosh --file ' . $f . ').',
                    '   It makes the database "' . DBC_NAME . '": one collection per table, with rules for each field and the same indexes.',
                    '   Run it again at any time: documents are replaced, never doubled. _id is the row\'s primary key.'];
        case 'cassandra':
            return ['1. Apache Cassandra 5 (or DataStax Astra DB: make the keyspace "' . DBC_NAME . '" there and leave out the CREATE KEYSPACE line).',
                    '2. cqlsh -f ' . $f . '   (Astra: open the CQL Console and paste the file).',
                    '   It makes the keyspace "' . DBC_NAME . '" with one table per table of the website. The first column of each primary',
                    '   key is the partition key; search indexes (SAI) are made for the columns the website looks rows up by.',
                    '   The replication factor is 1 (one server); on a cluster, ALTER KEYSPACE it to 3.'];
        case 'elasticsearch':
            return ['1. Elasticsearch 8 (Elastic Cloud, or your own server), and bash with curl (Linux, Mac, or Git Bash on Windows).',
                    '2. ES_URL=https://your-server:9200 ES_API_KEY=your-api-key bash ' . $f,
                    '   (or ES_USER=elastic ES_PASSWORD=… instead of the key; own computer without security: bash ' . $f . ').',
                    '   It makes one index per table, named ' . DBC_NAME . '_<table>, with a mapping for every column, and loads the rows.',
                    '3. Kibana → Discover → a data view for "' . DBC_NAME . '_*". Run it again at any time: documents are replaced.',
                    '   Passwords, codes and bank account numbers are never put in (see "left_out" in each index\'s _meta).'];
        case 'redis':
            return ['1. Redis 6 or newer (Redis Cloud, or your own server), and redis-cli.',
                    '2. redis-cli -h HOST -p PORT -a PASSWORD < ' . $f . '   (own computer: redis-cli < ' . $f . ').',
                    '   Keys (sco = Student Cart Online):',
                    '     sco:meta                      the copy: database, schema version, when it was made',
                    '     sco:tables                    the set of table names',
                    '     sco:schema:<table>            each column and its type (_primary: the key columns, _note: what the table holds)',
                    '     sco:<table>:row:<key>         one row as a hash (empty columns are left out; a key of several columns: a|b)',
                    '     sco:<table>:rows              all keys of the table, in order (a sorted set)',
                    '     sco:<table>:by:<col>:<value>  the keys of the rows with that value (for the columns the website searches by)',
                    '   Run it again at any time. To start again from nothing: redis-cli --scan --pattern "sco:*" | xargs redis-cli del'];
        case 'pgvector':
            return ['1. PostgreSQL 13 or newer with the pgvector extension (Supabase and Neon have it; or apt install postgresql-16-pgvector).',
                    '2. psql "postgresql://USER:PASSWORD@HOST:5432/DATABASE" -f ' . $f,
                    '   It makes the table sco_vectors (one row per item), an HNSW index and the function sco_embed(text).',
                    '3. Search, e.g.: SELECT source_table, source_id, title FROM sco_vectors',
                    '                 ORDER BY embedding <=> sco_embed(\'photosynthesis in plants\') LIMIT 10;',
                    '   Run it again at any time: rows are updated, never doubled.'];
        case 'qdrant':
            return ['1. Qdrant (Qdrant Cloud free cluster, or: docker run -p 6333:6333 qdrant/qdrant), and bash with curl.',
                    '2. QDRANT_URL=https://your-cluster:6333 QDRANT_API_KEY=your-key bash ' . $f . '   (own computer: bash ' . $f . ').',
                    '   It makes the collection "' . DBC_NAME . '" (' . DBC_DIMS . ' numbers, cosine) and puts in one point per item;',
                    '   each point\'s payload has source_table, source_id, title and the item\'s subject, class…',
                    '3. Items like one item: POST /collections/' . DBC_NAME . '/points/recommend {"positive": ["<point id>"], "limit": 10}',
                    '   Run it again at any time: points are replaced, never doubled.'];
    }
    return [];
}

function dbc_rule($c, $text) {
    return "$c " . str_repeat('-', 106) . "\n$c $text\n$c " . str_repeat('-', 106) . "\n";
}

/* ----- SQLite, MySQL, PostgreSQL: the same statements the website runs, then the rows ----------------------- */

function dbc_write_sql($kind, $pdo, $emit, $have) {
    $driver = $kind;
    $data = $pdo !== null;
    $catalog = dbc_catalog();
    $emit(dbc_heading($kind, $pdo, $have, '--'));
    $emit([
        'mysql' => "SET NAMES utf8mb4;\nSET time_zone = '+00:00';\nSET FOREIGN_KEY_CHECKS = 0;\nSET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n\n",
        'pgsql' => "SET client_encoding = 'UTF8';\nSET standard_conforming_strings = on;\nSET client_min_messages = warning;\n\n",
        'sqlite' => "PRAGMA foreign_keys = OFF;\nBEGIN;\n\n",
    ][$driver]);
    $later = [];
    $rows = 0;
    $siteTables = db_tables();
    $statements = dbc_statements($driver);
    // MySQL has no CREATE INDEX IF NOT EXISTS: the extra indexes go inside their CREATE TABLE IF NOT EXISTS, so that
    // importing the file a second time works.
    $folded = [];
    if ($driver === 'mysql') {
        foreach ($statements as $list) {
            foreach ($list as $sql) {
                if (preg_match('/^\s*CREATE\s+(UNIQUE\s+)?INDEX\s+`?(\w+)`?\s+ON\s+`?(\w+)`?\s*(\(.*\))\s*;?\s*$/is', $sql, $m)) {
                    $folded[$m[3]][] = ($m[1] !== '' ? 'UNIQUE KEY ' : 'KEY ') . $m[2] . ' ' . $m[4];
                }
            }
        }
    }
    foreach ($statements as $part => $list) {
        $emit(dbc_rule('--', dbc_parts()[$part]));
        foreach ($list as $sql) {
            $sql = rtrim(trim($sql), "; \n");
            if (preg_match('/^SET NAMES/i', $sql) || ($data && preg_match('/^INSERT/i', $sql))) {
                continue;                       // with the data: its rows take the place of the first rows a table is made with
            }
            if ($driver === 'mysql' && preg_match('/^(DROP|CREATE) TRIGGER/i', $sql)) {
                $later[] = $sql;                // at the very end (see "How to use it")
                continue;
            }
            if ($driver === 'mysql' && preg_match('/^CREATE\s+(UNIQUE\s+)?INDEX\s+`?\w+`?\s+ON\s+`?(\w+)/i', $sql, $m) && isset($folded[$m[2]])) {
                continue;                       // already inside its CREATE TABLE
            }
            $table = preg_match('/^CREATE TABLE IF NOT EXISTS `?(\w+)/', $sql, $m) ? $m[1] : '';
            if ($driver === 'mysql' && $part === 'site' && isset($siteTables[$table])) {
                $sql = rtrim(db_mysql_create($table, $siteTables[$table]), "; \n");   // with the notes as COMMENTs
            }
            if ($driver === 'mysql' && isset($folded[$table])) {
                $sql = preg_replace('/\n\)(?=[^\n]*$)/', ",\n  " . implode(",\n  ", $folded[$table]) . "\n)", $sql, 1, $done);
                if (!$done) {
                    unset($folded[$table]);     // not as expected: its CREATE INDEX statements stay as they are
                }
            }
            if ($driver === 'pgsql' && $data && $table !== '') {
                list($sql, $links) = dbc_pg_split_links($table, $sql);   // added after all the rows
                $later = array_merge($later, $links);
            }
            $emit($sql . ";\n\n");
            if ($data && $table !== '' && isset($have[$table], $catalog[$table])) {
                $rows += dbc_sql_rows($driver, $pdo, $table, $catalog[$table], $emit);
            }
        }
        if ($part === 'site' && !$data) {
            $emit(['mysql' => 'INSERT IGNORE INTO site_meta (name, value)', 'pgsql' => 'INSERT INTO site_meta (name, value)',
                   'sqlite' => 'INSERT OR IGNORE INTO site_meta (name, value)'][$driver] .
                  " VALUES ('schema', '" . DB_SCHEMA_VERSION . "')" . ($driver === 'pgsql' ? ' ON CONFLICT DO NOTHING' : '') . ";\n\n");
        }
    }
    if ($driver === 'mysql') {
        $emit("SET FOREIGN_KEY_CHECKS = 1;\n\n");
        $emit(dbc_rule('--', 'Safety triggers: the wallet ledger, wallet transactions and audit log can only be added to, never changed'));
        foreach ($later as $sql) {
            $emit($sql . ";\n\n");
        }
    }
    if ($driver === 'pgsql' && $later) {
        $emit(dbc_rule('--', 'The links between tables (foreign keys), added after the rows. NOT VALID: the copied rows are not checked again'));
        $emit("-- (a row whose linked row was removed long ago does not stop the copy); every new or changed row is checked.\n");
        foreach ($later as $sql) {
            $emit($sql . ";\n");
        }
        $emit("\n");
    }
    if ($driver === 'sqlite') {
        $emit("COMMIT;\n");
    }
    $emit('-- End of file (' . ($data ? "$rows rows" : 'tables only') . ").\n");
    return $rows;
}

/* A PostgreSQL CREATE TABLE without its FOREIGN KEY lines, and those lines as ALTER TABLE … NOT VALID (same names). */
function dbc_pg_split_links($table, $sql) {
    if (!preg_match('/^(CREATE TABLE IF NOT EXISTS \w+ \()(.*)(\)[^()]*)$/s', $sql, $m)) {
        return [$sql, []];
    }
    $keep = [];
    $links = [];
    foreach (preg_split('/,\s*\n/', trim($m[2], "\n")) as $line) {
        if (preg_match('/^\s*(?:CONSTRAINT\s+(\w+)\s+)?(FOREIGN KEY\s*\(([^)]*)\)\s*REFERENCES\s.*)$/s', $line, $f)) {
            $name = $f[1] !== '' ? $f[1] : $table . '_' . implode('_', dbc_names($f[3])) . '_fkey';   // the name PostgreSQL gives
            $links[] = "DO \$\$ BEGIN ALTER TABLE $table ADD CONSTRAINT $name " . trim($f[2]) .
                       ' NOT VALID; EXCEPTION WHEN duplicate_object THEN NULL; END $$';   // already there: kept
        } else {
            $keep[] = $line;
        }
    }
    return [$m[1] . "\n" . implode(",\n", $keep) . "\n" . $m[3], $links];
}

function dbc_sql_value($driver, $col, $v) {
    if ($v === null) {
        return 'NULL';
    }
    if (is_int($v)) {
        return (string) $v;
    }
    if ($col['kind'] === 'decimal' && preg_match('/^-?\d+(\.\d+)?$/', $v)) {
        return $v;
    }
    if ($driver === 'mysql') {
        return db_mysql_value($v, 'TEXT');                      // \n \r \0 written as escapes
    }
    if (!preg_match('/[\x00-\x1f\x7f]/', $v)) {
        return "'" . str_replace("'", "''", $v) . "'";
    }
    if ($driver === 'sqlite') {
        return "CAST(X'" . bin2hex($v) . "' AS TEXT)";          // the exact bytes (SQLite texts have no escapes)
    }
    return dbc_pg_text($v);
}

function dbc_sql_rows($driver, $pdo, $table, $t, $emit) {
    $q = function ($c) use ($driver) { return $driver === 'mysql' ? '`' . $c . '`' : '"' . $c . '"'; };
    $head = ['mysql' => 'INSERT IGNORE INTO ', 'pgsql' => 'INSERT INTO ', 'sqlite' => 'INSERT OR IGNORE INTO '][$driver] .
            $table . ' (' . implode(', ', array_map($q, array_keys($t['cols']))) . ") VALUES\n";
    $end = $driver === 'pgsql' ? "\nON CONFLICT DO NOTHING;\n" : ";\n";
    $batch = [];
    $n = 0;
    foreach (dbc_rows($pdo, $table, $t, true) as $row) {
        $vals = [];
        foreach ($t['cols'] as $name => $col) {
            $vals[] = dbc_sql_value($driver, $col, $row[$name]);
        }
        $batch[] = '(' . implode(', ', $vals) . ')';
        $n++;
        if (count($batch) >= DBC_BATCH) {
            $emit($head . implode(",\n", $batch) . $end);
            $batch = [];
        }
    }
    if ($batch) {
        $emit($head . implode(",\n", $batch) . $end);
    }
    if ($driver === 'pgsql' && $n > 0) {
        foreach ($t['cols'] as $name => $col) {
            if ($col['auto']) {                 // the id counter goes on after the copied ids
                $emit("SELECT setval(pg_get_serial_sequence('$table', '$name'), (SELECT COALESCE(MAX($name), 0) + 1 FROM $table), false);\n");
            }
        }
    }
    $emit("\n");
    return $n;
}

/* The SQLite copy as a ready database file $file (the admin's download). Returns the number of rows. */
function dbc_sqlite_file($pdo, $file) {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        throw new RuntimeException('PHP cannot make SQLite files on this server (pdo_sqlite is not there).');
    }
    if (is_file($file)) {
        unlink($file);
    }
    $have = dbc_live_tables($pdo);
    $catalog = dbc_catalog();
    $lite = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $lite->exec('PRAGMA foreign_keys = OFF');
    $lite->beginTransaction();
    $rows = 0;
    foreach (dbc_statements('sqlite') as $list) {
        foreach ($list as $sql) {
            if (preg_match('/^\s*INSERT/i', $sql)) {
                continue;
            }
            $lite->exec($sql);
            if (preg_match('/^CREATE TABLE IF NOT EXISTS (\w+)/', trim($sql), $m) && isset($have[$m[1]], $catalog[$m[1]])) {
                $cols = array_keys($catalog[$m[1]]['cols']);
                $ins = $lite->prepare('INSERT OR IGNORE INTO ' . $m[1] . ' (' . implode(', ', array_map(function ($c) { return '"' . $c . '"'; }, $cols)) .
                                      ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')');
                foreach (dbc_rows($pdo, $m[1], $catalog[$m[1]], true) as $row) {
                    $ins->execute(array_values($row));
                    $rows++;
                }
            }
        }
    }
    $lite->commit();
    $lite = null;
    return $rows;
}

/* ----- MongoDB: a mongosh script ---------------------------------------------------------------------------- */

function dbc_bson_type($col) {
    return ['string' => 'string', 'text' => 'string', 'small' => 'int', 'int' => 'long', 'bigint' => 'long', 'decimal' => 'decimal',
            'double' => 'double', 'datetime' => 'date', 'date' => 'date'][$col['kind']];
}

function dbc_json($v) {
    return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
}

function dbc_js_value($col, $v) {
    if ($v === null) {
        return 'null';
    }
    switch ($col['kind']) {
        case 'small':
            return 'NumberInt(' . (int) $v . ')';
        case 'int':
        case 'bigint':
            return 'NumberLong("' . (int) $v . '")';
        case 'decimal':
            return 'NumberDecimal("' . $v . '")';
        case 'double':
            return dbc_json((float) $v);
        case 'datetime':
            return 'ISODate("' . str_replace(' ', 'T', $v) . 'Z")';
        case 'date':
            return 'ISODate("' . $v . 'T00:00:00Z")';
    }
    return dbc_json((string) $v);
}

/* A unique index skips rows whose columns are empty (as in MySQL, where empty values never clash). */
function dbc_mongo_index($t, $cols, $options) {
    $keys = [];
    $partial = [];
    foreach ($cols as $c) {
        $keys[$c] = 1;
        if (!empty($options['unique']) && $t['cols'][$c]['null']) {
            $partial[$c] = ['$type' => dbc_bson_type($t['cols'][$c])];
        }
    }
    if ($partial) {
        $options['partialFilterExpression'] = $partial;
    }
    return '[' . dbc_json($keys) . ', ' . dbc_json($options) . ']';
}

function dbc_write_mongodb($kind, $pdo, $emit, $have) {
    $emit(dbc_heading($kind, $pdo, $have, '//'));
    $emit("const sco = db.getSiblingDB('" . DBC_NAME . "');\nconst counts = {};\nlet problems = 0;\n\n" .
          "// Makes the collection (once) with its rules, or puts the new rules on it; then its indexes.\n" .
          "function table(name, schema, indexes) {\n" .
          "  if (sco.getCollectionNames().indexOf(name) < 0) {\n" .
          "    sco.createCollection(name, { validator: { \$jsonSchema: schema } });\n" .
          "  } else {\n" .
          "    sco.runCommand({ collMod: name, validator: { \$jsonSchema: schema } });\n" .
          "  }\n" .
          "  indexes.forEach(([keys, options]) => sco.getCollection(name).createIndex(keys, options));\n" .
          "  counts[name] = 0;\n" .
          "}\n\n" .
          "// Puts in the documents; one with the same _id is replaced.\n" .
          "function rows(name, docs) {\n" .
          "  try {\n" .
          "    sco.getCollection(name).bulkWrite(docs.map(d => ({ replaceOne: { filter: { _id: d._id }, replacement: d, upsert: true } })), { ordered: false });\n" .
          "  } catch (e) {\n" .
          "    problems++;\n" .
          "    print('PROBLEM in ' + name + ': ' + e.message);\n" .
          "  }\n" .
          "  counts[name] += docs.length;\n" .
          "}\n\n");
    $rows = 0;
    foreach (dbc_catalog() as $table => $t) {
        $props = ['_id' => ['description' => 'The row\'s primary key (' . implode(', ', $t['primary']) . ')']];
        $required = ['_id'];
        foreach ($t['cols'] as $name => $col) {
            $type = dbc_bson_type($col);
            $p = ['bsonType' => $col['null'] ? [$type, 'null'] : $type];
            $note = trim($col['note'] . ($col['values'] ? ' (one of: ' . implode(', ', $col['values']) . ')' : ''));
            if ($note !== '') {
                $p['description'] = $note;
            }
            $props[$name] = $p;
            if (!$col['null']) {
                $required[] = $name;
            }
        }
        $schema = ['bsonType' => 'object', 'required' => $required, 'properties' => $props];
        if ($t['note'] !== '') {
            $schema['title'] = $t['note'];
        }
        $indexes = [dbc_mongo_index($t, $t['primary'], ['name' => 'primary', 'unique' => true])];
        foreach ($t['unique'] as $name => $cols) {
            $indexes[] = dbc_mongo_index($t, $cols, ['name' => $name, 'unique' => true]);
        }
        foreach ($t['keys'] as $name => $cols) {
            $indexes[] = dbc_mongo_index($t, $cols, ['name' => $name]);
        }
        $emit("// $table" . ($t['note'] !== '' ? ': ' . $t['note'] : '') . "\n" .
              "table('$table', " . dbc_json($schema) . ",\n  [" . implode(",\n   ", $indexes) . "]);\n");
        if (isset($have[$table])) {
            $batch = [];
            foreach (dbc_rows($pdo, $table, $t) as $row) {
                $doc = [];
                foreach ($t['cols'] as $name => $col) {
                    $doc[] = dbc_json($name) . ': ' . dbc_js_value($col, $row[$name] === null ? null : (is_string($row[$name]) ? dbc_utf8($row[$name]) : $row[$name]));
                }
                if (count($t['primary']) === 1) {
                    $id = dbc_js_value($t['cols'][$t['primary'][0]], $row[$t['primary'][0]]);
                } else {
                    $id = '{' . implode(', ', array_map(function ($c) use ($t, $row) { return dbc_json($c) . ': ' . dbc_js_value($t['cols'][$c], $row[$c]); }, $t['primary'])) . '}';
                }
                $batch[] = '  {_id: ' . $id . ', ' . implode(', ', $doc) . '}';
                $rows++;
                if (count($batch) >= DBC_BATCH) {
                    $emit("rows('$table', [\n" . implode(",\n", $batch) . "\n]);\n");
                    $batch = [];
                }
            }
            if ($batch) {
                $emit("rows('$table', [\n" . implode(",\n", $batch) . "\n]);\n");
            }
        }
        $emit("\n");
    }
    $emit("Object.keys(counts).forEach(name => print(name.padEnd(30) + sco.getCollection(name).countDocuments() + ' documents'));\n" .
          "print(problems === 0 ? 'Done: the database \"" . DBC_NAME . "\" is ready.' : 'Done, with ' + problems + ' problem(s): see above.');\n" .
          "// End of file (" . ($pdo !== null ? "$rows documents" : 'collections only') . ").\n");
    return $rows;
}

/* ----- Cassandra: a cqlsh file ------------------------------------------------------------------------------ */

function dbc_cql_type($col) {
    return ['string' => 'text', 'text' => 'text', 'small' => 'smallint', 'int' => 'int', 'bigint' => 'bigint', 'decimal' => 'decimal',
            'double' => 'double', 'datetime' => 'timestamp', 'date' => 'date'][$col['kind']];
}

/* A Cassandra text: plain, or blobAsText(0x…) (its exact bytes) when it has line breaks or other control characters. */
function dbc_cql_text($s) {
    $s = dbc_utf8($s);
    if (preg_match('/[\x00-\x1f\x7f]/', $s)) {
        return 'blobAsText(0x' . bin2hex($s) . ')';
    }
    return "'" . str_replace("'", "''", $s) . "'";
}

function dbc_cql_value($col, $v) {
    switch ($col['kind']) {
        case 'small':
        case 'int':
        case 'bigint':
            return (string) (int) $v;
        case 'decimal':
        case 'double':
            return (string) $v;
        case 'datetime':
            return "'" . $v . "+0000'";
        case 'date':
            return "'" . $v . "'";
    }
    return dbc_cql_text((string) $v);
}

function dbc_write_cassandra($kind, $pdo, $emit, $have) {
    $emit(dbc_heading($kind, $pdo, $have, '--'));
    $emit("CREATE KEYSPACE IF NOT EXISTS " . DBC_NAME . " WITH replication = {'class': 'SimpleStrategy', 'replication_factor': 1};\n" .
          "USE " . DBC_NAME . ";\n\n");
    $rows = 0;
    foreach (dbc_catalog() as $table => $t) {
        $lines = [];
        foreach ($t['cols'] as $name => $col) {
            $lines[] = '  "' . $name . '" ' . dbc_cql_type($col);
        }
        $partition = $t['primary'][0];
        $lines[] = '  PRIMARY KEY (("' . $partition . '")' . implode('', array_map(function ($c) { return ', "' . $c . '"'; }, array_slice($t['primary'], 1))) . ')';
        $emit("-- $table\nCREATE TABLE IF NOT EXISTS \"$table\" (\n" . implode(",\n", $lines) . "\n)" .
              ($t['note'] !== '' ? ' WITH comment = ' . dbc_cql_text($t['note']) : '') . ";\n");
        $indexed = [$partition => true];      // the partition key needs no index (and cannot have one)
        foreach (array_merge(array_values($t['unique']), array_values($t['keys'])) as $cols) {
            $c = $cols[0];
            if (!isset($indexed[$c])) {
                $indexed[$c] = true;
                $emit("CREATE CUSTOM INDEX IF NOT EXISTS {$table}_{$c}_sai ON \"$table\" (\"$c\") USING 'StorageAttachedIndex';\n");
            }
        }
        if (isset($have[$table])) {
            foreach (dbc_rows($pdo, $table, $t) as $row) {
                if ((string) $row[$partition] === '') {
                    $emit('-- left out: a row of ' . $table . ' with an empty ' . $partition . " (Cassandra needs a partition key)\n");
                    continue;
                }
                $cols = [];
                $vals = [];
                foreach ($t['cols'] as $name => $col) {
                    if ($row[$name] !== null) {          // empty columns are left out (no tombstones)
                        $cols[] = '"' . $name . '"';
                        $vals[] = dbc_cql_value($col, $row[$name]);
                    }
                }
                $emit("INSERT INTO \"$table\" (" . implode(', ', $cols) . ') VALUES (' . implode(', ', $vals) . ");\n");
                $rows++;
            }
        }
        $emit("\n");
    }
    $emit('-- End of file (' . ($pdo !== null ? "$rows rows" : 'tables only') . ").\n");
    return $rows;
}

/* ----- Elasticsearch: a bash script with curl --------------------------------------------------------------- */

function dbc_es_field($col) {
    switch ($col['kind']) {
        case 'string':
            return $col['len'] >= 100 ? ['type' => 'text', 'fields' => ['keyword' => ['type' => 'keyword', 'ignore_above' => 256]]]
                                      : ['type' => 'keyword'];
        case 'text':
            return ['type' => 'text', 'fields' => ['keyword' => ['type' => 'keyword', 'ignore_above' => 256]]];
        case 'small':
            return ['type' => 'short'];
        case 'int':
            return ['type' => 'integer'];
        case 'bigint':
            return ['type' => 'long'];
        case 'decimal':
            return $col['scale'] > 0 ? ['type' => 'scaled_float', 'scaling_factor' => 10 ** $col['scale']] : ['type' => 'long'];
        case 'double':
            return ['type' => 'double'];
        case 'datetime':
            return ['type' => 'date', 'format' => 'yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second'];
        case 'date':
            return ['type' => 'date', 'format' => 'yyyy-MM-dd'];
    }
    return ['type' => 'keyword'];
}

/* The index of a table: [settings, mappings] (columns left out: see dbc_secret). */
function dbc_es_index($table, $t) {
    $props = [];
    $out = [];
    foreach ($t['cols'] as $name => $col) {
        if (dbc_secret($name)) {
            $out[] = $name;
            continue;
        }
        $props[$name] = dbc_es_field($col);
    }
    $meta = ['table' => $table, 'part' => $t['part'], 'primary' => $t['primary'], 'schema' => DB_SCHEMA_VERSION];
    if ($t['note'] !== '') {
        $meta['note'] = $t['note'];
    }
    if ($out) {
        $meta['left_out'] = $out;
    }
    return ['settings' => ['number_of_shards' => 1], 'mappings' => ['dynamic' => 'strict', '_meta' => $meta, 'properties' => $props]];
}

function dbc_es_doc($t, $row) {
    $doc = [];
    foreach ($t['cols'] as $name => $col) {
        $v = $row[$name];
        if ($v === null || dbc_secret($name)) {
            continue;
        }
        if ($col['kind'] === 'decimal' || $col['kind'] === 'double') {
            $v = (float) $v;
        } elseif (is_string($v)) {
            $v = dbc_utf8($v);
        }
        $doc[$name] = $v;
    }
    return $doc ?: new stdClass();
}

function dbc_write_elasticsearch($kind, $pdo, $emit, $have) {
    $emit("#!/usr/bin/env bash\n" . dbc_heading($kind, $pdo, $have, '#'));
    $emit("set -u\n" .
          "ES_URL=\"\${ES_URL:-http://localhost:9200}\"\nES_URL=\"\${ES_URL%/}\"\n" .
          "CURL=(curl -sS)\n" .
          "if [ -n \"\${ES_API_KEY:-}\" ]; then CURL+=(-H \"Authorization: ApiKey \$ES_API_KEY\"); fi\n" .
          "if [ -n \"\${ES_USER:-}\" ]; then CURL+=(-u \"\$ES_USER:\${ES_PASSWORD:-}\"); fi\n" .
          "problems=0\n\n" .
          "# Makes the index \$1 (once) from the settings and mappings given on stdin.\n" .
          "index() {\n" .
          "  local body code out\n" .
          "  body=\$(cat)\n" .
          "  code=\$(\"\${CURL[@]}\" -o /dev/null -w '%{http_code}' -I \"\$ES_URL/\$1\")\n" .
          "  if [ \"\$code\" = \"200\" ]; then echo \"\$1: already there\"; return; fi\n" .
          "  out=\$(printf '%s' \"\$body\" | \"\${CURL[@]}\" -H 'Content-Type: application/json' -X PUT \"\$ES_URL/\$1\" --data-binary @-)\n" .
          "  case \"\$out\" in *'\"acknowledged\":true'*) echo \"\$1: made\" ;; *) echo \"\$1: PROBLEM \$out\"; problems=\$((problems + 1)) ;; esac\n" .
          "}\n\n" .
          "# Sends the documents given on stdin (the _bulk format); one with the same _id is replaced.\n" .
          "bulk() {\n" .
          "  local out\n" .
          "  out=\$(\"\${CURL[@]}\" -H 'Content-Type: application/x-ndjson' -X POST \"\$ES_URL/_bulk\" --data-binary @-)\n" .
          "  case \"\$out\" in *'\"errors\":false'*) ;; *) echo \"PROBLEM in \$1: \${out:0:600}\"; problems=\$((problems + 1)) ;; esac\n" .
          "}\n\n");
    $rows = 0;
    foreach (dbc_catalog() as $table => $t) {
        $index = DBC_NAME . '_' . $table;
        $emit("index $index <<'SCO_JSON'\n" . dbc_json(dbc_es_index($table, $t)) . "\nSCO_JSON\n");
        if (isset($have[$table])) {
            $batch = '';
            $n = 0;
            foreach (dbc_rows($pdo, $table, $t) as $row) {
                $batch .= dbc_json(['index' => ['_index' => $index, '_id' => dbc_utf8(dbc_key($t, $row))]]) . "\n" . dbc_json(dbc_es_doc($t, $row)) . "\n";
                $rows++;
                if (++$n >= DBC_BULK) {
                    $emit("bulk $table <<'SCO_ROWS'\n" . $batch . "SCO_ROWS\n");
                    $batch = '';
                    $n = 0;
                }
            }
            if ($batch !== '') {
                $emit("bulk $table <<'SCO_ROWS'\n" . $batch . "SCO_ROWS\n");
            }
        }
        $emit("\n");
    }
    $emit("\"\${CURL[@]}\" -X POST \"\$ES_URL/" . DBC_NAME . "_*/_refresh\" > /dev/null\n" .
          "\"\${CURL[@]}\" \"\$ES_URL/_cat/indices/" . DBC_NAME . "_*?v&s=index&h=index,docs.count,store.size\"\n" .
          "if [ \"\$problems\" -eq 0 ]; then echo \"Done: the " . DBC_NAME . "_* indexes are ready.\"; else echo \"Done, with \$problems problem(s): see above.\"; exit 1; fi\n" .
          "# End of file (" . ($pdo !== null ? "$rows documents" : 'indexes only') . ").\n");
    return $rows;
}

/* The same indexes for Kibana → Dev Tools → Console (tables only; in the project's database/elasticsearch folder). */
function dbc_elasticsearch_console() {
    $out = "# Student Cart Online (studentcartonline.in): the Elasticsearch indexes, schema version " . DB_SCHEMA_VERSION . ", no data.\n" .
           "# Kibana → Dev Tools → Console: paste this file, select all, and press the ▶ button (or Ctrl/Cmd + Enter).\n" .
           "# The data: website admin → Settings → Database → Copies for other databases → Elasticsearch (a script).\n\n";
    foreach (dbc_catalog() as $table => $t) {
        $out .= 'PUT ' . DBC_NAME . '_' . $table . "\n" . json_encode(dbc_es_index($table, $t), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
    }
    return $out;
}

/* ----- Redis: redis-cli commands ---------------------------------------------------------------------------- */

function dbc_redis_arg($s) {
    $s = (string) $s;
    if ($s !== '' && preg_match('#^[A-Za-z0-9_:.@/+=|-]+$#', $s)) {
        return $s;
    }
    return '"' . preg_replace_callback('/[\x00-\x1f\x7f"\\\\]/', function ($m) {
        $map = ['"' => '\\"', '\\' => '\\\\', "\n" => '\\n', "\r" => '\\r', "\t" => '\\t'];
        return $map[$m[0]] ?? sprintf('\\x%02x', ord($m[0]));
    }, $s) . '"';
}

function dbc_redis_cmd(...$args) {
    return implode(' ', array_map('dbc_redis_arg', $args)) . "\n";
}

function dbc_write_redis($kind, $pdo, $emit, $have) {
    // redis-cli has no comments: the heading is ECHO lines (redis-cli shows them as it runs the file)
    foreach (explode("\n", rtrim(dbc_heading($kind, $pdo, $have, ''))) as $line) {
        $line = preg_replace('/^ /', '', $line);
        $emit(dbc_redis_cmd('ECHO', $line === '' ? '-' : $line));
    }
    $catalog = dbc_catalog();
    $emit(dbc_redis_cmd('HSET', 'sco:meta', 'database', DBC_NAME, 'schema', DB_SCHEMA_VERSION, 'tables', (string) count($catalog),
                        'made', $pdo !== null ? date('Y-m-d H:i:s') : 'tables only', 'data', $pdo !== null ? 'yes' : 'no'));
    $rows = 0;
    foreach ($catalog as $table => $t) {
        $emit(dbc_redis_cmd('SADD', 'sco:tables', $table));
        $fields = ['_part', $t['part'], '_primary', implode(',', $t['primary'])];
        if ($t['note'] !== '') {
            array_push($fields, '_note', $t['note']);
        }
        foreach ($t['cols'] as $name => $col) {
            array_push($fields, $name, dbc_type_text($col));
        }
        $emit(dbc_redis_cmd('DEL', "sco:schema:$table") . dbc_redis_cmd('HSET', "sco:schema:$table", ...$fields));
        if (!isset($have[$table])) {
            continue;
        }
        $by = [];                             // the columns the website looks rows up by
        foreach (array_merge(array_values($t['unique']), array_values($t['keys'])) as $cols) {
            $by[$cols[0]] = true;
        }
        unset($by[$t['primary'][0]]);
        foreach (dbc_rows($pdo, $table, $t) as $row) {
            $key = dbc_utf8(dbc_key($t, $row));
            $fields = [];
            foreach ($t['cols'] as $name => $col) {
                if ($row[$name] !== null) {
                    array_push($fields, $name, is_string($row[$name]) ? dbc_utf8($row[$name]) : (string) $row[$name]);
                }
            }
            $out = dbc_redis_cmd('DEL', "sco:$table:row:$key") . dbc_redis_cmd('HSET', "sco:$table:row:$key", ...$fields) .
                   dbc_redis_cmd('ZADD', "sco:$table:rows", (string) $rows, $key);
            foreach (array_keys($by) as $c) {
                if ($row[$c] !== null && strlen((string) $row[$c]) <= 200) {
                    $out .= dbc_redis_cmd('SADD', "sco:$table:by:$c:" . dbc_utf8((string) $row[$c]), $key);
                }
            }
            $emit($out);
            $rows++;
        }
    }
    $emit(dbc_redis_cmd('ECHO', 'Done: ' . ($pdo !== null ? "$rows rows" : 'tables only') . ' (End of file).'));
    return $rows;
}

/* ----- Vector databases: pgvector and Qdrant ---------------------------------------------------------------- */

/* What becomes a vector: the title, the words of the vector (body) and the facts kept with it (info). No answers. */
function dbc_vector_sources() {
    return [
        'site_exams' => ['title' => 'title', 'body' => ['title', 'subject', 'class_level', 'chapter', 'board', 'description'],
                         'info' => ['subject', 'class_level', 'chapter', 'board', 'published']],
        'site_questions' => ['title' => 'question', 'body' => ['question', 'options', 'topic', 'level'],
                             'info' => ['exam_id', 'question_type', 'topic', 'level', 'marks']],
        'site_products' => ['title' => 'title', 'body' => ['title', 'kind', 'subject', 'class_level', 'description'],
                            'info' => ['kind', 'subject', 'class_level', 'price_paise', 'published']],
        'site_library' => ['title' => 'title', 'body' => ['title', 'kind', 'subject', 'class_level', 'description'],
                           'info' => ['kind', 'subject', 'class_level', 'published']],
        'site_notices' => ['title' => 'title', 'body' => ['title', 'kind', 'body', 'place'], 'info' => ['kind', 'event_date', 'audience']],
        'tm_question_banks' => ['title' => 'title', 'body' => ['title', 'subject', 'class_level', 'description'],
                                'info' => ['teacher_id', 'subject', 'class_level', 'status']],
        'tm_questions' => ['title' => 'question_text', 'body' => ['question_text', 'options_json'],
                           'info' => ['bank_id', 'teacher_id', 'qtype', 'difficulty', 'status'], 'gone' => 'deleted_at'],
        'tm_teacher_exams' => ['title' => 'title', 'body' => ['title', 'subject', 'class_level', 'description'],
                               'info' => ['teacher_id', 'subject', 'class_level', 'status', 'price_paise'], 'gone' => 'deleted_at'],
    ];
}

/* Plain words of a value: the texts inside a JSON list (the options of a question), without HTML. */
function dbc_plain($v) {
    $v = trim((string) $v);
    if ($v !== '' && ($v[0] === '[' || $v[0] === '{')) {
        $data = json_decode($v, true);
        if (is_array($data)) {
            $words = [];
            array_walk_recursive($data, function ($x) use (&$words) {
                if (is_string($x) || is_int($x) || is_float($x)) {
                    $words[] = (string) $x;
                }
            });
            $v = implode(' ', $words);
        }
    }
    return trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(dbc_utf8($v)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
}

/* Words that say little (left out of the vectors). The same list is in sco_embed() of the pgvector file. */
function dbc_stop_words() {
    return ['the', 'and', 'for', 'are', 'was', 'were', 'with', 'that', 'this', 'from', 'what', 'which', 'who', 'how', 'why', 'when',
            'where', 'into', 'its', 'his', 'her', 'their', 'them', 'they', 'you', 'your', 'our', 'has', 'have', 'had', 'not', 'but',
            'can', 'all', 'any', 'of', 'to', 'in', 'is', 'on', 'at', 'by', 'an', 'as', 'be', 'or', 'it', 'if', 'do', 'so', 'no'];
}

/*
 * The vector of a text: each word (A-Z made small; split at spaces and punctuation, DBC_SPLIT; 2 characters or more;
 * not a stop word) adds +1 or -1 to one of the DBC_DIMS numbers, both chosen by the word's MD5; then the length is made 1.
 * sco_embed() in the pgvector file does the same inside PostgreSQL. Returns [] for a text without words.
 */
function dbc_embed($text) {
    static $stop = null;
    $stop = $stop ?? array_flip(dbc_stop_words());
    $v = array_fill(0, DBC_DIMS, 0.0);
    $any = false;
    $text = strtr(dbc_utf8((string) $text), 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
    foreach (preg_split('/[' . DBC_SPLIT . ']+/u', $text, -1, PREG_SPLIT_NO_EMPTY) as $w) {
        if (mb_strlen($w, 'UTF-8') < 2 || isset($stop[$w])) {
            continue;
        }
        $h = md5($w);
        $v[hexdec(substr($h, 0, 8)) % DBC_DIMS] += (hexdec(substr($h, 8, 2)) & 1) ? -1.0 : 1.0;
        $any = true;
    }
    $norm = sqrt(array_sum(array_map(function ($x) { return $x * $x; }, $v)));
    if (!$any || $norm == 0) {
        return [];
    }
    return array_map(function ($x) use ($norm) { return round($x / $norm, 4); }, $v);
}

function dbc_vector_text($v) {
    return '[' . implode(',', array_map(function ($x) { return $x == 0 ? '0' : rtrim(rtrim(sprintf('%.4f', $x), '0'), '.'); }, $v)) . ']';
}

/* The items of the database $pdo that become vectors: [table, id, title, body, info, vector]. */
function dbc_vector_items($pdo, $have) {
    $catalog = dbc_catalog();
    foreach (dbc_vector_sources() as $table => $src) {
        if (!isset($have[$table], $catalog[$table])) {
            continue;
        }
        $t = $catalog[$table];
        foreach (dbc_rows($pdo, $table, $t) as $row) {
            if (isset($src['gone']) && $row[$src['gone']] !== null) {
                continue;                       // deleted
            }
            $body = [];
            foreach ($src['body'] as $c) {
                if (isset($row[$c]) && !dbc_secret($c)) {
                    $body[] = dbc_plain($row[$c]);
                }
            }
            $body = mb_substr(implode(' · ', array_filter($body, 'strlen')), 0, 2000, 'UTF-8');
            $vector = dbc_embed($body);
            if (!$vector) {
                continue;                       // no words
            }
            $info = [];
            foreach ($src['info'] as $c) {
                if (isset($t['cols'][$c]) && $row[$c] !== null) {
                    $info[$c] = in_array($t['cols'][$c]['kind'], ['decimal', 'double'], true) ? (float) $row[$c] : (is_string($row[$c]) ? dbc_utf8($row[$c]) : $row[$c]);
                }
            }
            yield [$table, dbc_utf8(dbc_key($t, $row)), mb_substr(dbc_plain($row[$src['title']] ?? ''), 0, 200, 'UTF-8'), $body, $info, $vector];
        }
    }
}

/* A PostgreSQL text: plain, or E'…' with escapes when it has line breaks or other control characters. */
function dbc_pg_text($s) {
    $s = str_replace("\0", '', (string) $s);              // PostgreSQL texts cannot hold it
    if (!preg_match('/[\x00-\x1f\x7f]/', $s)) {
        return "'" . str_replace("'", "''", $s) . "'";
    }
    return "E'" . preg_replace_callback('/[\x00-\x1f\x7f\\\\\']/', function ($m) {
        $map = ["\\" => '\\\\', "'" => "\\'", "\n" => '\\n', "\r" => '\\r', "\t" => '\\t'];
        return $map[$m[0]] ?? sprintf('\\x%02X', ord($m[0]));
    }, $s) . "'";
}

function dbc_write_pgvector($kind, $pdo, $emit, $have) {
    $emit(dbc_heading($kind, $pdo, $have, '--'));
    $stop = implode(',', array_map(function ($w) { return "'$w'"; }, dbc_stop_words()));
    $emit("SET client_encoding = 'UTF8';\nSET standard_conforming_strings = on;\nSET client_min_messages = warning;\n\n" .
          "CREATE EXTENSION IF NOT EXISTS vector;\n\n" .
          "-- One row per item: where it comes from, its title and words, facts about it (info) and its vector.\n" .
          "CREATE TABLE IF NOT EXISTS sco_vectors (\n" .
          "  id BIGSERIAL PRIMARY KEY,\n" .
          "  source_table VARCHAR(64) NOT NULL,\n" .
          "  source_id VARCHAR(255) NOT NULL,\n" .
          "  title TEXT NOT NULL,\n" .
          "  body TEXT NOT NULL,\n" .
          "  info JSONB NOT NULL DEFAULT '{}',\n" .
          "  embedding vector(" . DBC_DIMS . ") NOT NULL,\n" .
          "  made_at TIMESTAMP(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,\n" .
          "  UNIQUE (source_table, source_id)\n" .
          ");\n\n" .
          "CREATE INDEX IF NOT EXISTS sco_vectors_embedding ON sco_vectors USING hnsw (embedding vector_cosine_ops);\n" .
          "CREATE INDEX IF NOT EXISTS sco_vectors_source ON sco_vectors (source_table);\n\n" .
          "-- The vector of a search text, made as the website makes the vectors (html_site/db-copies.php, dbc_embed()).\n" .
          "CREATE OR REPLACE FUNCTION sco_embed(t text) RETURNS vector AS \$\$\n" .
          "DECLARE\n" .
          "  v float8[] := array_fill(0::float8, ARRAY[" . DBC_DIMS . "]);\n" .
          "  w text;\n  h text;\n  i int;\n  n float8;\n" .
          "BEGIN\n" .
          "  FOR w IN SELECT x FROM regexp_split_to_table(translate(coalesce(t, ''), 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz'),\n" .
          "                                              '[" . DBC_SPLIT_PG . "]+') AS x LOOP\n" .
          "    CONTINUE WHEN char_length(w) < 2 OR w = ANY (ARRAY[$stop]);\n" .
          "    h := md5(w);\n" .
          "    i := (('x' || substr(h, 1, 8))::bit(32)::bigint % " . DBC_DIMS . ")::int + 1;\n" .
          "    v[i] := v[i] + CASE WHEN ('x' || substr(h, 9, 2))::bit(8)::int % 2 = 1 THEN -1 ELSE 1 END;\n" .
          "  END LOOP;\n" .
          "  SELECT sqrt(sum(x * x)) INTO n FROM unnest(v) AS x;\n" .
          "  IF n > 0 THEN\n" .
          "    v := ARRAY(SELECT round((x / n)::numeric, 4)::float8 FROM unnest(v) WITH ORDINALITY AS u(x, k) ORDER BY k);\n" .
          "  END IF;\n" .
          "  RETURN v::vector;\n" .
          "END\n\$\$ LANGUAGE plpgsql IMMUTABLE;\n\n" .
          "-- Search, e.g.:\n" .
          "--   SELECT source_table, source_id, title, round((1 - (embedding <=> sco_embed('photosynthesis in plants')))::numeric, 3) AS match\n" .
          "--   FROM sco_vectors ORDER BY embedding <=> sco_embed('photosynthesis in plants') LIMIT 10;\n" .
          "-- Items like one item:\n" .
          "--   SELECT b.source_table, b.source_id, b.title FROM sco_vectors a JOIN sco_vectors b ON b.id <> a.id\n" .
          "--   WHERE a.source_table = 'site_exams' AND a.source_id = '1' ORDER BY b.embedding <=> a.embedding LIMIT 10;\n\n");
    $n = 0;
    if ($pdo !== null) {
        $head = "INSERT INTO sco_vectors (source_table, source_id, title, body, info, embedding) VALUES\n";
        $end = "\nON CONFLICT (source_table, source_id) DO UPDATE SET title = EXCLUDED.title, body = EXCLUDED.body, info = EXCLUDED.info,\n" .
               "  embedding = EXCLUDED.embedding, made_at = CURRENT_TIMESTAMP;\n";
        $batch = [];
        foreach (dbc_vector_items($pdo, $have) as list($table, $id, $title, $body, $info, $vector)) {
            $batch[] = '(' . dbc_pg_text($table) . ', ' . dbc_pg_text($id) . ', ' . dbc_pg_text($title) . ', ' . dbc_pg_text($body) . ', ' .
                       dbc_pg_text(dbc_json($info ?: new stdClass())) . ', ' . "'" . dbc_vector_text($vector) . "')";
            $n++;
            if (count($batch) >= DBC_BATCH) {
                $emit($head . implode(",\n", $batch) . $end);
                $batch = [];
            }
        }
        if ($batch) {
            $emit($head . implode(",\n", $batch) . $end);
        }
        $emit("\nSELECT source_table, count(*) AS vectors FROM sco_vectors GROUP BY source_table ORDER BY source_table;\n");
    }
    $emit('-- End of file (' . ($pdo !== null ? "$n vectors" : 'table only') . ").\n");
    return $n;
}

/* A point id (Qdrant takes numbers or UUIDs): a UUID made from the item's table and key, the same every time. */
function dbc_point_id($table, $id) {
    $h = md5($table . '|' . $id);
    return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20, 12);
}

function dbc_write_qdrant($kind, $pdo, $emit, $have) {
    $c = DBC_NAME;
    $emit("#!/usr/bin/env bash\n" . dbc_heading($kind, $pdo, $have, '#'));
    $emit("set -u\n" .
          "QDRANT_URL=\"\${QDRANT_URL:-http://localhost:6333}\"\nQDRANT_URL=\"\${QDRANT_URL%/}\"\n" .
          "CURL=(curl -sS -H 'Content-Type: application/json')\n" .
          "if [ -n \"\${QDRANT_API_KEY:-}\" ]; then CURL+=(-H \"api-key: \$QDRANT_API_KEY\"); fi\n" .
          "problems=0\n\n" .
          "if \"\${CURL[@]}\" \"\$QDRANT_URL/collections/$c\" | grep -q '\"status\":\"ok\"'; then\n" .
          "  echo \"Collection $c: already there\"\n" .
          "else\n" .
          "  out=\$(\"\${CURL[@]}\" -X PUT \"\$QDRANT_URL/collections/$c\" --data-binary '{\"vectors\":{\"size\":" . DBC_DIMS . ",\"distance\":\"Cosine\"}}')\n" .
          "  case \"\$out\" in *'\"result\":true'*) echo \"Collection $c: made\" ;; *) echo \"Collection $c: PROBLEM \$out\"; exit 1 ;; esac\n" .
          "fi\n" .
          "\"\${CURL[@]}\" -X PUT \"\$QDRANT_URL/collections/$c/index?wait=true\" --data-binary '{\"field_name\":\"source_table\",\"field_schema\":\"keyword\"}' > /dev/null\n\n" .
          "# Puts in the points given on stdin; one with the same id is replaced.\n" .
          "points() {\n" .
          "  local out\n" .
          "  out=\$(\"\${CURL[@]}\" -X PUT \"\$QDRANT_URL/collections/$c/points?wait=true\" --data-binary @-)\n" .
          "  case \"\$out\" in *'\"status\":\"ok\"'*) ;; *) echo \"PROBLEM: \${out:0:600}\"; problems=\$((problems + 1)) ;; esac\n" .
          "}\n\n");
    $n = 0;
    if ($pdo !== null) {
        $batch = [];
        foreach (dbc_vector_items($pdo, $have) as list($table, $id, $title, $body, $info, $vector)) {
            $payload = ['source_table' => $table, 'source_id' => $id, 'title' => $title, 'body' => mb_substr($body, 0, 1000, 'UTF-8')] + $info;
            $batch[] = '{"id":"' . dbc_point_id($table, $id) . '","vector":' . dbc_vector_text($vector) . ',"payload":' . dbc_json($payload) . '}';
            $n++;
            if (count($batch) >= DBC_BATCH) {
                $emit("points <<'SCO_POINTS'\n{\"points\":[\n" . implode(",\n", $batch) . "\n]}\nSCO_POINTS\n");
                $batch = [];
            }
        }
        if ($batch) {
            $emit("points <<'SCO_POINTS'\n{\"points\":[\n" . implode(",\n", $batch) . "\n]}\nSCO_POINTS\n");
        }
    }
    $emit("\n\"\${CURL[@]}\" -X POST \"\$QDRANT_URL/collections/$c/points/count\" --data-binary '{\"exact\":true}'; echo\n" .
          "if [ \"\$problems\" -eq 0 ]; then echo \"Done: the collection $c is ready.\"; else echo \"Done, with \$problems problem(s): see above.\"; exit 1; fi\n" .
          "# End of file (" . ($pdo !== null ? "$n points" : 'collection only') . ").\n");
    return $n;
}

/* ------------------------------------------------------------------------------------------------------------ */
/* The admin's download                                                                                          */
/* ------------------------------------------------------------------------------------------------------------ */

function dbc_download($kind) {
    $kinds = dbc_kinds();
    if (!isset($kinds[$kind])) {
        throw new RuntimeException('There is no such copy.');
    }
    $pdo = db();
    dbc_catalog();                              // a problem with the tables shows before the download starts
    @set_time_limit(0);
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();                  // other admin pages keep working during a big download
    }
    $name = DBC_NAME . '-' . date('Y-m-d-His') . '.' . $kinds[$kind]['ext'];
    if ($kind === 'sqlite') {
        $dir = function_exists('contact_storage_dir') ? contact_storage_dir() : null;
        $file = ($dir ?: sys_get_temp_dir()) . '/copy-' . bin2hex(random_bytes(8)) . '.sqlite';
        try {
            dbc_sqlite_file($pdo, $file);
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            dbc_download_headers($kinds[$kind]['type'], $name);
            header('Content-Length: ' . filesize($file));
            readfile($file);
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
        }
        exit;
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    dbc_download_headers($kinds[$kind]['type'] . ($kinds[$kind]['type'] === 'text/plain' ? '; charset=utf-8' : ''), $name);
    dbc_export($kind, $pdo, function ($s) { echo $s; });
    exit;
}

function dbc_download_headers($type, $name) {
    header('Content-Type: ' . $type);
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
}
