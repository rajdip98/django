# MongoDB: the Student Cart Online database

A mongosh script: one collection per table, checked by rules. MongoDB Atlas or your own server.

The website does not run on it: it is a copy of the website's tables for this program, which needs a server of its
own (cPanel hosting does not have one). The steps below say where to get one.

| File | What it is |
|---|---|
| [`studentcartonline.mongodb.js`](studentcartonline.mongodb.js) | Every table: 61 tables (the website 34, Teacher Enterprise 23, withdrawal approvals 4), no data |

## How to use it

1. A MongoDB 6 or newer: a free cluster on MongoDB Atlas (mongodb.com/atlas), or your own server.
2. The MongoDB Shell, mongosh (mongodb.com/try/download/shell).
3. mongosh "mongodb+srv://USER:PASSWORD@your-cluster.mongodb.net/" --file `studentcartonline.mongodb.js`   (own computer: mongosh --file `studentcartonline.mongodb.js`).
   It makes the database "studentcartonline": one collection per table, with rules for each field and the same indexes.
   Run it again at any time: documents are replaced, never doubled. _id is the row's primary key.

## With all the data

Website admin → Settings → Database → **Copies for other databases** → MongoDB: the same file with all the data of that moment.
It holds students' emails, phone numbers and scrambled passwords: keep it private.

Made by `php deploy/make_all_databases.php` from `html_site/db-copies.php`: write it again after a change of the tables.
