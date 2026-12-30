<?php
/*
 * Writes the database for eight database programs into database/ (from html_site/db-copies.php):
 *   database/README.md                  which file is for which database, and every table
 *   database/sqlite/                     SQLite        studentcartonline.sqlite.sql
 *   database/mysql/                      MySQL         (the file is database/studentcartonline_complete.mysql.sql)
 *   database/postgresql/                 PostgreSQL    (the file is database/studentcartonline_complete.pgsql.sql)
 *   database/mongodb/                    MongoDB       studentcartonline.mongodb.js
 *   database/cassandra/                  Cassandra     studentcartonline.cql
 *   database/elasticsearch/              Elasticsearch studentcartonline.elasticsearch.sh, …console.txt
 *   database/redis/                      Redis         studentcartonline.redis.txt
 *   database/vector/                     pgvector and Qdrant
 * Tables only: no data, no passwords. The data: website admin → Settings → Database → Copies for other databases.
 *
 *   php deploy/make_all_databases.php           write them
 *   php deploy/make_all_databases.php --check   exit 1 and name the files that are out of date (the tests use it)
 *
 * Write them again after changing any table (with php deploy/make_complete_sql.php).
 */

$root = dirname(__DIR__);
chdir($root . '/html_site');
require_once $root . '/html_site/db-copies.php';

/* The folders: [folder, title, [file => kind or 'console'], the complete SQL file (MySQL, PostgreSQL)]. */
function all_db_folders() {
    return [
        'sqlite' => ['sqlite', 'SQLite', ['studentcartonline.sqlite.sql' => 'sqlite'], ''],
        'mysql' => ['mysql', 'MySQL / MariaDB', [], 'studentcartonline_complete.mysql.sql'],
        'pgsql' => ['postgresql', 'PostgreSQL', [], 'studentcartonline_complete.pgsql.sql'],
        'mongodb' => ['mongodb', 'MongoDB', ['studentcartonline.mongodb.js' => 'mongodb'], ''],
        'cassandra' => ['cassandra', 'Apache Cassandra', ['studentcartonline.cql' => 'cassandra'], ''],
        'elasticsearch' => ['elasticsearch', 'Elasticsearch', ['studentcartonline.elasticsearch.sh' => 'elasticsearch',
                                                               'studentcartonline.elasticsearch.console.txt' => 'console'], ''],
        'redis' => ['redis', 'Redis', ['studentcartonline.redis.txt' => 'redis'], ''],
        'vector' => ['vector', 'Vector database (pgvector and Qdrant)', ['studentcartonline.pgvector.sql' => 'pgvector',
                                                                          'studentcartonline.qdrant.sh' => 'qdrant'], ''],
    ];
}

function all_db_table_count() {
    $parts = [];
    foreach (dbc_catalog() as $t) {
        $parts[$t['part']] = ($parts[$t['part']] ?? 0) + 1;
    }
    return count(dbc_catalog()) . ' tables (the website ' . $parts['site'] . ', Teacher Enterprise ' . $parts['tm'] .
           ', withdrawal approvals ' . $parts['tws'] . ')';
}

function all_db_readme($key, $folder) {
    list($dir, $title, $files, $complete) = $folder;
    $kinds = dbc_kinds();
    $kindList = $key === 'vector' ? ['pgvector', 'qdrant'] : [$key];
    $out = "# $title: the Student Cart Online database\n\n";
    foreach ($kindList as $k) {
        $out .= ($key === 'vector' ? '**' . $kinds[$k]['name'] . ':** ' : '') . $kinds[$k]['about'] . "\n\n";
    }
    if (in_array($key, ['sqlite', 'mysql', 'pgsql'], true)) {
        $out .= "The website itself can run on this database: website admin → Settings → Database chooses it and moves the data.\n\n";
    } else {
        $out .= "The website does not run on it: it is a copy of the website's tables for this program, which needs a server of its\n" .
                "own (cPanel hosting does not have one). The steps below say where to get one.\n\n";
    }
    $out .= "| File | What it is |\n|---|---|\n";
    if ($complete !== '') {
        $out .= "| [`../$complete`](../$complete) | Every table: " . all_db_table_count() . ", no data |\n";
    }
    foreach ($files as $file => $kind) {
        $what = $kind === 'console' ? 'The same indexes for Kibana → Dev Tools → Console (paste and run)'
              : ($kind === 'pgvector' || $kind === 'qdrant' ? 'The ' . $kinds[$kind]['name'] . ' setup (' . DBC_DIMS . ' numbers per vector), no data'
              : 'Every table: ' . all_db_table_count() . ', no data');
        $out .= "| [`$file`]($file) | $what |\n";
    }
    foreach ($kindList as $k) {
        $out .= "\n## How to use " . ($key === 'vector' ? $kinds[$k]['name'] : 'it') . "\n\n";
        $file = $complete !== '' ? '../' . $complete : array_search($k, $files, true);
        foreach (dbc_howto($k) as $line) {
            $out .= str_replace('this file', '`' . $file . '`', $line) . "\n";
        }
    }
    $names = implode(' and ', array_map(function ($k) use ($kinds) { return $kinds[$k]['name']; }, $kindList));
    $out .= "\n## With all the data\n\n" .
            "Website admin → Settings → Database → **Copies for other databases** → $names: the same file" .
            ($key === 'sqlite' ? ' (or a ready .sqlite database file)' : '') . " with all the data of that moment.\n" .
            (in_array($key, ['elasticsearch', 'vector'], true)
                ? "Passwords, codes and bank account numbers are never put in, but it holds names and emails: keep it private.\n"
                : "It holds students' emails, phone numbers and scrambled passwords: keep it private.\n") .
            "\nMade by `php deploy/make_all_databases.php` from `html_site/db-copies.php`: write it again after a change of the tables.\n";
    return $out;
}

function all_db_overview() {
    $kinds = dbc_kinds();
    $out = "# The database, for eight database programs\n\n" .
           "The website keeps its data in **one** database at a time: on cPanel, MySQL / MariaDB (or the database file, SQLite,\n" .
           "until you connect one; PostgreSQL works too). Website admin → Settings → Database chooses it and moves the data.\n\n" .
           "The other five are **copies** of the same tables for other programs. They need servers of their own (cPanel hosting\n" .
           "does not have them); each folder says where to get one (most have a free plan) and how to load its file.\n\n" .
           "| Database | Folder | The website runs on it | What the file is |\n|---|---|---|---|\n";
    foreach (all_db_folders() as $key => $f) {
        $about = $key === 'vector' ? $kinds['pgvector']['about'] . ' ' . $kinds['qdrant']['about'] : $kinds[$key]['about'];
        $out .= "| {$f[1]} | [`{$f[0]}/`]({$f[0]}/) | " . (in_array($key, ['sqlite', 'mysql', 'pgsql'], true) ? 'yes' : 'no: a copy') . " | $about |\n";
    }
    $out .= "\nEvery one has the same " . all_db_table_count() . ". No data and no passwords are in\n" .
            "these files. **With all the data:** website admin → Settings → Database → *Copies for other databases*: one\n" .
            "download for each database, made at that moment (keep them private).\n\n" .
            "## The tables\n";
    $part = '';
    foreach (dbc_catalog() as $table => $t) {
        if ($t['part'] !== $part) {
            $part = $t['part'];
            $out .= "\n### " . dbc_parts()[$part] . "\n\n";
        }
        $out .= "- `$table`" . ($t['note'] !== '' ? ' – ' . $t['note'] : '') . ' (' . count($t['cols']) . ' columns; key: ' . implode(', ', $t['primary']) . ")\n";
    }
    $out .= "\n## The other files here\n\n" .
            "- `studentcartonline_complete.mysql.sql`, `studentcartonline_complete.pgsql.sql`: every table for MySQL and PostgreSQL\n" .
            "  (`php deploy/make_complete_sql.php`).\n" .
            "- `student2_exam_portal.mysql.sql`, `student2_exam_portal.pgsql.sql`, `student2_exam_portal_full.mysql.sql`: the website's\n" .
            "  own tables only (without Teacher Enterprise and the withdrawal approvals).\n" .
            "\nMade by `php deploy/make_all_databases.php` from `html_site/db-copies.php`: write it again after a change of the tables.\n";
    return $out;
}

/* Every file: [path under database/ => text]. */
function all_db_files() {
    $files = ['README.md' => all_db_overview()];
    foreach (all_db_folders() as $key => $folder) {
        $files[$folder[0] . '/README.md'] = all_db_readme($key, $folder);
        foreach ($folder[2] as $file => $kind) {
            $files[$folder[0] . '/' . $file] = $kind === 'console' ? dbc_elasticsearch_console() : dbc_export_text($kind);
        }
    }
    return $files;
}

$check = in_array('--check', $argv, true);
$stale = [];
foreach (all_db_files() as $path => $text) {
    $file = $root . '/database/' . $path;
    if ($check) {
        if (!is_file($file) || file_get_contents($file) !== $text) {
            $stale[] = 'database/' . $path;
        }
        continue;
    }
    if (!is_dir(dirname($file))) {
        mkdir(dirname($file), 0777, true);
    }
    file_put_contents($file, $text);
    if (substr($file, -3) === '.sh') {
        chmod($file, 0755);
    }
    echo 'Written: database/', $path, ' (', strlen($text), " bytes)\n";
}
if ($check) {
    if ($stale) {
        echo "Out of date (run php deploy/make_all_databases.php):\n  ", implode("\n  ", $stale), "\n";
        exit(1);
    }
    echo "All database files are up to date.\n";
}
