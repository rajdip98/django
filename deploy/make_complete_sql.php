<?php
/*
 * Writes the two complete database files:
 *   database/studentcartonline_complete.mysql.sql   MySQL / MariaDB (cPanel → phpMyAdmin → Import)
 *   database/studentcartonline_complete.pgsql.sql   PostgreSQL (psql or pgAdmin)
 * Each holds every table of the website in one go: the website's own tables (html_site/site-db.php),
 * the Teacher Enterprise Module's tables (teacher_enterprise_module/includes/installer.php) and the
 * withdrawal approval tables (html_site/teacher_withdrawal_system.php). No data, no passwords.
 *
 *   php deploy/make_complete_sql.php            write both files
 *   php deploy/make_complete_sql.php mysql      print one of them (the tests compare it with the file)
 *
 * Write them again after changing any of those tables.
 */

$root = dirname(__DIR__);
$site = $root . '/html_site';
chdir($site);
require_once $site . '/db-export.php';
require_once $root . '/teacher_enterprise_module/includes/installer.php';
require_once $site . '/teacher_withdrawal_system.php';     // on the command line it only defines its functions

function complete_rule($text) {
    return "-- -------------------------------------------------------------------------------------\n-- $text\n" .
           "-- -------------------------------------------------------------------------------------\n";
}

function complete_sql($driver, $root) {
    $mysql = $driver === 'mysql';
    $line = str_repeat('=', 85);
    $out = "-- $line\n" .
           "-- Student Cart Online (studentcartonline.in): the COMPLETE database, " . ($mysql ? 'MySQL / MariaDB' : 'PostgreSQL') . "\n" .
           "-- Every table of the website, no data yet:\n" .
           "--   1. the website (students, exams, results, shop, wallet, teachers, earnings…): " . count(db_schema($driver)) . " statements\n" .
           "--   2. Teacher Enterprise (teachers' question vaults, exams, wallets, withdrawals, audit log): " . TM_INSTALL_TABLES . " tables, all starting with tm_\n" .
           "--   3. Withdrawal approvals (teacher_withdrawal_system.php: teachers ask, the admin approves and pays by UPI,\n" .
           "--      PhonePe, Google Pay or bank): " . count(tws_tables()) . " tables\n" .
           "-- $line\n" .
           "-- Made by deploy/make_complete_sql.php from the website's own code: write it again after changing the tables.\n" .
           "-- Importing is optional: the website, Teacher Enterprise and the withdrawal page also make their tables by\n" .
           "-- themselves the first time. Import it into a NEW, EMPTY database.\n--\n";
    if ($mysql) {
        $out .= "-- HOW TO USE IT ON CPANEL\n" .
                "--  1. cPanel → MySQL® Databases → Create New Database, for example: studentcart\n" .
                "--     (cPanel adds your account name in front, e.g. youruser_studentcart).\n" .
                "--  2. Same page → Add New User: a user name and a strong password (write them down).\n" .
                "--     Then \"Add User To Database\": choose that user and database → ALL PRIVILEGES → Make Changes.\n" .
                "--  3. cPanel → phpMyAdmin → click the database on the left → Import → choose this file → Import.\n" .
                "--  4. Website admin (https://studentcartonline.in/admin.html) → Settings → Database:\n" .
                "--       Database: MySQL / MariaDB   Server: localhost   Port: 3306 (or empty)\n" .
                "--       Database name: youruser_studentcart   User: youruser_…   Password: the user's password\n" .
                "--     → Connect. The website copies its data (students, exams, results, orders, Teacher Enterprise…) into it.\n" .
                "--  The six safety triggers are at the very end. If your hosting does not allow triggers, phpMyAdmin stops\n" .
                "--  there with an error: everything above is already made, and the website works without them.\n" .
                "-- $line\n\n";
        // 1. The website: the same file as "Download the database", without its own heading and last lines.
        $web = db_mysql_export_text();
        $web = substr($web, strpos($web, "SET NAMES utf8mb4;"));
        $web = substr($web, 0, strrpos($web, "SET FOREIGN_KEY_CHECKS = 1;"));
        $out .= rtrim($web) . "\n\n";
    } else {
        $out .= "-- HOW TO USE IT\n" .
                "--  1. Make a new database, for example studentcart, and a user who owns it (pgAdmin, your hosting's panel,\n" .
                "--     or: createdb -O youruser studentcart).\n" .
                "--  2. psql -h localhost -U youruser -d studentcart -f studentcartonline_complete.pgsql.sql\n" .
                "--     (or pgAdmin → the database → Query Tool → open this file → Execute).\n" .
                "--  3. Website admin (https://studentcartonline.in/admin.html) → Settings → Database:\n" .
                "--       Database: PostgreSQL   Server: your PostgreSQL server   Port: 5432 (or empty)\n" .
                "--       Database name: studentcart   User and password: the database user's\n" .
                "--     → Connect. The website copies its data (students, exams, results, orders, Teacher Enterprise…) into it.\n" .
                "-- $line\n\n" .
                "SET client_encoding = 'UTF8';\nSET client_min_messages = warning;   -- no \"does not exist, skipping\" notes on a new database\n\n";
        $out .= complete_rule('1. The website (html_site/site-db.php)');
        $out .= implode(";\n\n", db_schema('pgsql')) . ";\n\n";
        $out .= "INSERT INTO site_meta (name, value) VALUES ('schema', '" . DB_SCHEMA_VERSION . "') ON CONFLICT DO NOTHING;\n\n";
    }

    // 2. Teacher Enterprise: the statements its installer runs on this database.
    $later = [];
    $out .= complete_rule('2. Teacher Enterprise (teacher_enterprise_module/includes/installer.php): tables starting with tm_');
    foreach (tm_schema_statements($driver, $root . '/teacher_enterprise_module') as $stmt) {
        if ($mysql && preg_match('/^(DROP|CREATE) TRIGGER/', $stmt)) {
            $later[] = $stmt;                    // at the very end (see above)
            continue;
        }
        $out .= rtrim($stmt) . ";\n\n";
    }

    // 3. The withdrawal approvals.
    $out .= complete_rule('3. Withdrawal approvals (html_site/teacher_withdrawal_system.php)');
    foreach (tws_schema_sql($driver) as $stmt) {
        $out .= rtrim($stmt) . ";\n\n";
    }

    if ($mysql) {
        $out .= "SET FOREIGN_KEY_CHECKS = 1;\n\n";
        $out .= complete_rule('Safety triggers: the wallet ledger, wallet transactions and audit log can only be added to, never changed');
        foreach ($later as $stmt) {
            $out .= $stmt . ";\n\n";
        }
    }
    return rtrim($out) . "\n-- End of file (tables only).\n";
}

$want = $argv[1] ?? '';
if ($want !== '') {
    echo complete_sql($want === 'pgsql' ? 'pgsql' : 'mysql', $root);
    exit;
}
foreach (['mysql', 'pgsql'] as $driver) {
    $file = $root . '/database/studentcartonline_complete.' . $driver . '.sql';
    file_put_contents($file, complete_sql($driver, $root));
    echo 'Written: database/', basename($file), ' (', filesize($file), " bytes)\n";
}
