# MySQL / MariaDB: the Student Cart Online database

For cPanel → phpMyAdmin → Import. Everything, Teacher Enterprise and withdrawals too.

The website itself can run on this database: website admin → Settings → Database chooses it and moves the data.

| File | What it is |
|---|---|
| [`../studentcartonline_complete.mysql.sql`](../studentcartonline_complete.mysql.sql) | Every table: 61 tables (the website 34, Teacher Enterprise 23, withdrawal approvals 4), no data |

## How to use it

1. cPanel → MySQL® Databases: a new database (e.g. youruser_studentcart) and a user with ALL PRIVILEGES on it.
2. cPanel → phpMyAdmin → click the database → Import → choose `../studentcartonline_complete.mysql.sql` → Import.
3. Website admin → Settings → Database: MySQL / MariaDB, localhost, the database name, user and password → Connect.
   The safety triggers are at the end: if your hosting does not allow triggers, phpMyAdmin stops there; all is made.

## With all the data

Website admin → Settings → Database → **Copies for other databases** → MySQL / MariaDB: the same file with all the data of that moment.
It holds students' emails, phone numbers and scrambled passwords: keep it private.

Made by `php deploy/make_all_databases.php` from `html_site/db-copies.php`: write it again after a change of the tables.
