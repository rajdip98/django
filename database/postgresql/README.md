# PostgreSQL: the Student Cart Online database

For psql or pgAdmin → Query Tool. The website can run on it (Settings → Database above).

The website itself can run on this database: website admin → Settings → Database chooses it and moves the data.

| File | What it is |
|---|---|
| [`../studentcartonline_complete.pgsql.sql`](../studentcartonline_complete.pgsql.sql) | Every table: 61 tables (the website 34, Teacher Enterprise 23, withdrawal approvals 4), no data |

## How to use it

1. A new database and a user who owns it (pgAdmin, your hosting's panel, or: createdb -O youruser studentcart).
2. psql -h localhost -U youruser -d studentcart -f `../studentcartonline_complete.pgsql.sql`   (or pgAdmin → Query Tool → open `../studentcartonline_complete.pgsql.sql` → Execute).
3. Website admin → Settings → Database: PostgreSQL, the server, database name, user and password → Connect.

## With all the data

Website admin → Settings → Database → **Copies for other databases** → PostgreSQL: the same file with all the data of that moment.
It holds students' emails, phone numbers and scrambled passwords: keep it private.

Made by `php deploy/make_all_databases.php` from `html_site/db-copies.php`: write it again after a change of the tables.
