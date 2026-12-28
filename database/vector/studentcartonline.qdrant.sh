#!/usr/bin/env bash
# ==============================================================================================================
# Student Cart Online (studentcartonline.in): the database for Qdrant, schema version 21, tables only (no data).
# Made by html_site/db-copies.php (php deploy/make_all_databases.php writes it again after a change of the tables).
# ==============================================================================================================
# HOW TO USE IT
#  1. Qdrant (Qdrant Cloud free cluster, or: docker run -p 6333:6333 qdrant/qdrant), and bash with curl.
#  2. QDRANT_URL=https://your-cluster:6333 QDRANT_API_KEY=your-key bash this file   (own computer: bash this file).
#     It makes the collection "studentcartonline" (384 numbers, cosine) and puts in one point per item;
#     each point's payload has source_table, source_id, title and the item's subject, class…
#  3. Items like one item: POST /collections/studentcartonline/points/recommend {"positive": ["<point id>"], "limit": 10}
#     Run it again at any time: points are replaced, never doubled.
#
# WHAT IS IN IT
#  One vector (384 numbers) for each exam, question, shop item, library item and notice, and for Teacher Enterprise
#  question banks, questions and exams. The website makes the vectors itself from the words (no AI service, no cost):
#  items that share words come close together. Answers and explanations are left out, so a search cannot give them away.
#  For search by meaning with an AI model, make the vectors with one that gives 384 numbers (e.g. all-MiniLM-L6-v2)
#  and put them in their place.
# ==============================================================================================================

set -u
QDRANT_URL="${QDRANT_URL:-http://localhost:6333}"
QDRANT_URL="${QDRANT_URL%/}"
CURL=(curl -sS -H 'Content-Type: application/json')
if [ -n "${QDRANT_API_KEY:-}" ]; then CURL+=(-H "api-key: $QDRANT_API_KEY"); fi
problems=0

if "${CURL[@]}" "$QDRANT_URL/collections/studentcartonline" | grep -q '"status":"ok"'; then
  echo "Collection studentcartonline: already there"
else
  out=$("${CURL[@]}" -X PUT "$QDRANT_URL/collections/studentcartonline" --data-binary '{"vectors":{"size":384,"distance":"Cosine"}}')
  case "$out" in *'"result":true'*) echo "Collection studentcartonline: made" ;; *) echo "Collection studentcartonline: PROBLEM $out"; exit 1 ;; esac
fi
"${CURL[@]}" -X PUT "$QDRANT_URL/collections/studentcartonline/index?wait=true" --data-binary '{"field_name":"source_table","field_schema":"keyword"}' > /dev/null

# Puts in the points given on stdin; one with the same id is replaced.
points() {
  local out
  out=$("${CURL[@]}" -X PUT "$QDRANT_URL/collections/studentcartonline/points?wait=true" --data-binary @-)
  case "$out" in *'"status":"ok"'*) ;; *) echo "PROBLEM: ${out:0:600}"; problems=$((problems + 1)) ;; esac
}


"${CURL[@]}" -X POST "$QDRANT_URL/collections/studentcartonline/points/count" --data-binary '{"exact":true}'; echo
if [ "$problems" -eq 0 ]; then echo "Done: the collection studentcartonline is ready."; else echo "Done, with $problems problem(s): see above."; exit 1; fi
# End of file (collection only).
