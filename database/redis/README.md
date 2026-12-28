# Redis: the Student Cart Online database

redis-cli commands: every row as a hash, with lists to find rows. Redis Cloud or your own server.

The website does not run on it: it is a copy of the website's tables for this program, which needs a server of its
own (cPanel hosting does not have one). The steps below say where to get one.

| File | What it is |
|---|---|
| [`studentcartonline.redis.txt`](studentcartonline.redis.txt) | Every table: 61 tables (the website 34, Teacher Enterprise 23, withdrawal approvals 4), no data |

## How to use it

1. Redis 6 or newer (Redis Cloud, or your own server), and redis-cli.
2. redis-cli -h HOST -p PORT -a PASSWORD < `studentcartonline.redis.txt`   (own computer: redis-cli < `studentcartonline.redis.txt`).
   Keys (sco = Student Cart Online):
     sco:meta                      the copy: database, schema version, when it was made
     sco:tables                    the set of table names
     sco:schema:<table>            each column and its type (_primary: the key columns, _note: what the table holds)
     sco:<table>:row:<key>         one row as a hash (empty columns are left out; a key of several columns: a|b)
     sco:<table>:rows              all keys of the table, in order (a sorted set)
     sco:<table>:by:<col>:<value>  the keys of the rows with that value (for the columns the website searches by)
   Run it again at any time. To start again from nothing: redis-cli --scan --pattern "sco:*" | xargs redis-cli del

## With all the data

Website admin → Settings → Database → **Copies for other databases** → Redis: the same file with all the data of that moment.
It holds students' emails, phone numbers and scrambled passwords: keep it private.

Made by `php deploy/make_all_databases.php` from `html_site/db-copies.php`: write it again after a change of the tables.
