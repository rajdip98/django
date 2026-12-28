-- ==============================================================================================================
-- Student Cart Online (studentcartonline.in): the database for pgvector (PostgreSQL), schema version 21, tables only (no data).
-- Made by html_site/db-copies.php (php deploy/make_all_databases.php writes it again after a change of the tables).
-- ==============================================================================================================
-- HOW TO USE IT
--  1. PostgreSQL 13 or newer with the pgvector extension (Supabase and Neon have it; or apt install postgresql-16-pgvector).
--  2. psql "postgresql://USER:PASSWORD@HOST:5432/DATABASE" -f this file
--     It makes the table sco_vectors (one row per item), an HNSW index and the function sco_embed(text).
--  3. Search, e.g.: SELECT source_table, source_id, title FROM sco_vectors
--                   ORDER BY embedding <=> sco_embed('photosynthesis in plants') LIMIT 10;
--     Run it again at any time: rows are updated, never doubled.
--
-- WHAT IS IN IT
--  One vector (384 numbers) for each exam, question, shop item, library item and notice, and for Teacher Enterprise
--  question banks, questions and exams. The website makes the vectors itself from the words (no AI service, no cost):
--  items that share words come close together. Answers and explanations are left out, so a search cannot give them away.
--  For search by meaning with an AI model, make the vectors with one that gives 384 numbers (e.g. all-MiniLM-L6-v2)
--  and put them in their place.
-- ==============================================================================================================

SET client_encoding = 'UTF8';
SET standard_conforming_strings = on;
SET client_min_messages = warning;

CREATE EXTENSION IF NOT EXISTS vector;

-- One row per item: where it comes from, its title and words, facts about it (info) and its vector.
CREATE TABLE IF NOT EXISTS sco_vectors (
  id BIGSERIAL PRIMARY KEY,
  source_table VARCHAR(64) NOT NULL,
  source_id VARCHAR(255) NOT NULL,
  title TEXT NOT NULL,
  body TEXT NOT NULL,
  info JSONB NOT NULL DEFAULT '{}',
  embedding vector(384) NOT NULL,
  made_at TIMESTAMP(0) NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE (source_table, source_id)
);

CREATE INDEX IF NOT EXISTS sco_vectors_embedding ON sco_vectors USING hnsw (embedding vector_cosine_ops);
CREATE INDEX IF NOT EXISTS sco_vectors_source ON sco_vectors (source_table);

-- The vector of a search text, made as the website makes the vectors (html_site/db-copies.php, dbc_embed()).
CREATE OR REPLACE FUNCTION sco_embed(t text) RETURNS vector AS $$
DECLARE
  v float8[] := array_fill(0::float8, ARRAY[384]);
  w text;
  h text;
  i int;
  n float8;
BEGIN
  FOR w IN SELECT x FROM regexp_split_to_table(translate(coalesce(t, ''), 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz'),
                                              '[\x01-\x2F\x3A-\x40\x5B-\x60\x7B-\x7F\u00A0-\u00BF\u0964\u0965\u2000-\u206F\u3000-\u303F\uFEFF]+') AS x LOOP
    CONTINUE WHEN char_length(w) < 2 OR w = ANY (ARRAY['the','and','for','are','was','were','with','that','this','from','what','which','who','how','why','when','where','into','its','his','her','their','them','they','you','your','our','has','have','had','not','but','can','all','any','of','to','in','is','on','at','by','an','as','be','or','it','if','do','so','no']);
    h := md5(w);
    i := (('x' || substr(h, 1, 8))::bit(32)::bigint % 384)::int + 1;
    v[i] := v[i] + CASE WHEN ('x' || substr(h, 9, 2))::bit(8)::int % 2 = 1 THEN -1 ELSE 1 END;
  END LOOP;
  SELECT sqrt(sum(x * x)) INTO n FROM unnest(v) AS x;
  IF n > 0 THEN
    v := ARRAY(SELECT round((x / n)::numeric, 4)::float8 FROM unnest(v) WITH ORDINALITY AS u(x, k) ORDER BY k);
  END IF;
  RETURN v::vector;
END
$$ LANGUAGE plpgsql IMMUTABLE;

-- Search, e.g.:
--   SELECT source_table, source_id, title, round((1 - (embedding <=> sco_embed('photosynthesis in plants')))::numeric, 3) AS match
--   FROM sco_vectors ORDER BY embedding <=> sco_embed('photosynthesis in plants') LIMIT 10;
-- Items like one item:
--   SELECT b.source_table, b.source_id, b.title FROM sco_vectors a JOIN sco_vectors b ON b.id <> a.id
--   WHERE a.source_table = 'site_exams' AND a.source_id = '1' ORDER BY b.embedding <=> a.embedding LIMIT 10;

-- End of file (table only).
