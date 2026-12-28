# Vector database (pgvector and Qdrant): the Student Cart Online database

**pgvector (PostgreSQL):** Search by meaning in PostgreSQL with pgvector (Supabase, Neon or your own).

**Qdrant:** The same vectors for Qdrant (Qdrant Cloud or your own server).

The website does not run on it: it is a copy of the website's tables for this program, which needs a server of its
own (cPanel hosting does not have one). The steps below say where to get one.

| File | What it is |
|---|---|
| [`studentcartonline.pgvector.sql`](studentcartonline.pgvector.sql) | The pgvector (PostgreSQL) setup (384 numbers per vector), no data |
| [`studentcartonline.qdrant.sh`](studentcartonline.qdrant.sh) | The Qdrant setup (384 numbers per vector), no data |

## How to use pgvector (PostgreSQL)

1. PostgreSQL 13 or newer with the pgvector extension (Supabase and Neon have it; or apt install postgresql-16-pgvector).
2. psql "postgresql://USER:PASSWORD@HOST:5432/DATABASE" -f `studentcartonline.pgvector.sql`
   It makes the table sco_vectors (one row per item), an HNSW index and the function sco_embed(text).
3. Search, e.g.: SELECT source_table, source_id, title FROM sco_vectors
                 ORDER BY embedding <=> sco_embed('photosynthesis in plants') LIMIT 10;
   Run it again at any time: rows are updated, never doubled.

## How to use Qdrant

1. Qdrant (Qdrant Cloud free cluster, or: docker run -p 6333:6333 qdrant/qdrant), and bash with curl.
2. QDRANT_URL=https://your-cluster:6333 QDRANT_API_KEY=your-key bash `studentcartonline.qdrant.sh`   (own computer: bash `studentcartonline.qdrant.sh`).
   It makes the collection "studentcartonline" (384 numbers, cosine) and puts in one point per item;
   each point's payload has source_table, source_id, title and the item's subject, class…
3. Items like one item: POST /collections/studentcartonline/points/recommend {"positive": ["<point id>"], "limit": 10}
   Run it again at any time: points are replaced, never doubled.

## With all the data

Website admin → Settings → Database → **Copies for other databases** → pgvector (PostgreSQL) and Qdrant: the same file with all the data of that moment.
Passwords, codes and bank account numbers are never put in, but it holds names and emails: keep it private.

Made by `php deploy/make_all_databases.php` from `html_site/db-copies.php`: write it again after a change of the tables.
