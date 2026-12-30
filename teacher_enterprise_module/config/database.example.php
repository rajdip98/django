<?php
/*
 * Teacher Enterprise Module: example database settings.
 *
 * Copy this file to config/database.php and fill it in, OR set the
 * environment variables below. Never write the real password into this
 * example file and never commit database.php.
 *
 * The module only creates and uses tables whose names start with tm_, so
 * it can share the portal's database (or use a database of its own).
 * A different file can be named with TM_DATABASE_FILE (an absolute path).
 */

$env = function (string $name, $default = '') {
    $value = getenv($name);
    return ($value === false || $value === '') ? $default : $value;
};

/* TM_DB_DRIVER: mysql (MySQL / MariaDB, the default), pgsql (PostgreSQL) or sqlite (a database file,
   named in TM_DB_PATH, outside the public folder). The module makes its tables by itself on the first visit. */
$driver = $env('TM_DB_DRIVER', 'mysql');
if ($driver === 'sqlite') {
    return ['driver' => 'sqlite', 'path' => $env('TM_DB_PATH')];
}

return [
    'driver' => $driver === 'pgsql' ? 'pgsql' : 'mysql',
    'host' => $env('TM_DB_HOST', '127.0.0.1'),
    'port' => (int) $env('TM_DB_PORT', $driver === 'pgsql' ? '5432' : '3306'),
    'socket' => $env('TM_DB_SOCKET'),          // e.g. /var/run/mysqld/mysqld.sock (optional)
    'name' => $env('TM_DB_NAME'),
    'user' => $env('TM_DB_USER'),
    'password' => $env('TM_DB_PASSWORD'),
    'charset' => 'utf8mb4',
];
