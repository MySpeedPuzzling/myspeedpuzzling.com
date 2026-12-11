CREATE EXTENSION IF NOT EXISTS vector;
SELECT version();
SELECT extversion FROM pg_extension WHERE extname='vector';
DROP TABLE IF EXISTS e;
CREATE TABLE e (id int primary key, brand int, emb halfvec(1152));
INSERT INTO e SELECT i, i%50, (SELECT array_agg(random()-0.5) FROM generate_series(1,1152) WHERE i>0)::halfvec FROM generate_series(1,50000) i;
\timing on
CREATE INDEX ON e USING hnsw (emb halfvec_cosine_ops);
\timing off
SELECT pg_size_pretty(pg_total_relation_size('e'));
SELECT (SELECT emb FROM e WHERE id=7) AS q \gset
\timing on
SELECT count(*) FROM (SELECT id FROM e ORDER BY emb <=> :'q' LIMIT 50) s;
SELECT count(*) FROM (SELECT id FROM e ORDER BY emb <=> :'q' LIMIT 50) s;
SELECT count(*) FROM (SELECT id FROM e WHERE brand=3 ORDER BY emb <=> :'q' LIMIT 50) s;
