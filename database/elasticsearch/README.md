# Elasticsearch: the Student Cart Online database

A script that makes one search index per table and loads the rows. Elastic Cloud or your own server.

The website does not run on it: it is a copy of the website's tables for this program, which needs a server of its
own (cPanel hosting does not have one). The steps below say where to get one.

| File | What it is |
|---|---|
| [`studentcartonline.elasticsearch.sh`](studentcartonline.elasticsearch.sh) | Every table: 61 tables (the website 34, Teacher Enterprise 23, withdrawal approvals 4), no data |
| [`studentcartonline.elasticsearch.console.txt`](studentcartonline.elasticsearch.console.txt) | The same indexes for Kibana → Dev Tools → Console (paste and run) |

## How to use it

1. Elasticsearch 8 (Elastic Cloud, or your own server), and bash with curl (Linux, Mac, or Git Bash on Windows).
2. ES_URL=https://your-server:9200 ES_API_KEY=your-api-key bash `studentcartonline.elasticsearch.sh`
   (or ES_USER=elastic ES_PASSWORD=… instead of the key; own computer without security: bash `studentcartonline.elasticsearch.sh`).
   It makes one index per table, named studentcartonline_<table>, with a mapping for every column, and loads the rows.
3. Kibana → Discover → a data view for "studentcartonline_*". Run it again at any time: documents are replaced.
   Passwords, codes and bank account numbers are never put in (see "left_out" in each index's _meta).

## With all the data

Website admin → Settings → Database → **Copies for other databases** → Elasticsearch: the same file with all the data of that moment.
Passwords, codes and bank account numbers are never put in, but it holds names and emails: keep it private.

Made by `php deploy/make_all_databases.php` from `html_site/db-copies.php`: write it again after a change of the tables.
