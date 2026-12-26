<?php
/*
 * Teacher Enterprise Module inside the website: the database is the website's
 * own MySQL / MariaDB database (website admin → Settings → Database). The
 * website's zip makes config/database.php, which only loads this file.
 * No password is written here: it is read from the website's settings.
 */

$bridge = dirname(__DIR__, 2) . '/teacher-module-bridge.php';
if (is_file($bridge)) {
    require_once $bridge;
}
return function_exists('sco_tm_database_config')
    ? sco_tm_database_config()
    : ['error' => 'The website file teacher-module-bridge.php is missing: upload the website zip again.'];
