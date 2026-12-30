# Apache Cassandra: the Student Cart Online database

A cqlsh file: keyspace, tables, search indexes and rows. Cassandra 5 or DataStax Astra DB.

The website does not run on it: it is a copy of the website's tables for this program, which needs a server of its
own (cPanel hosting does not have one). The steps below say where to get one.

| File | What it is |
|---|---|
| [`studentcartonline.cql`](studentcartonline.cql) | Every table: 61 tables (the website 34, Teacher Enterprise 23, withdrawal approvals 4), no data |

## How to use it

1. Apache Cassandra 5 (or DataStax Astra DB: make the keyspace "studentcartonline" there and leave out the CREATE KEYSPACE line).
2. cqlsh -f `studentcartonline.cql`   (Astra: open the CQL Console and paste the file).
   It makes the keyspace "studentcartonline" with one table per table of the website. The first column of each primary
   key is the partition key; search indexes (SAI) are made for the columns the website looks rows up by.
   The replication factor is 1 (one server); on a cluster, ALTER KEYSPACE it to 3.

## With all the data

Website admin → Settings → Database → **Copies for other databases** → Apache Cassandra: the same file with all the data of that moment.
It holds students' emails, phone numbers and scrambled passwords: keep it private.

Made by `php deploy/make_all_databases.php` from `html_site/db-copies.php`: write it again after a change of the tables.
