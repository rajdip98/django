# SQLite: the Student Cart Online database

One database file. Open it with DB Browser for SQLite, or use it as the website’s own database file.

The website itself can run on this database: website admin → Settings → Database chooses it and moves the data.

| File | What it is |
|---|---|
| [`studentcartonline.sqlite.sql`](studentcartonline.sqlite.sql) | Every table: 61 tables (the website 34, Teacher Enterprise 23, withdrawal approvals 4), no data |

## How to use it

1. Get the free "DB Browser for SQLite" (sqlitebrowser.org) or the sqlite3 program.
2. sqlite3 studentcartonline.sqlite < `studentcartonline.sqlite.sql`   (DB Browser: New Database → Execute SQL → open `studentcartonline.sqlite.sql` → Run).
3. The admin's download (Settings → Database → Copies) is a ready .sqlite file with all the data.

## With all the data

Website admin → Settings → Database → **Copies for other databases** → SQLite: the same file (or a ready .sqlite database file) with all the data of that moment.
It holds students' emails, phone numbers and scrambled passwords: keep it private.

Made by `php deploy/make_all_databases.php` from `html_site/db-copies.php`: write it again after a change of the tables.
