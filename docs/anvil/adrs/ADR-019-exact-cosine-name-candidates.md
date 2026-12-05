# ADR-019: Exact-cosine name candidates without a vector index

**Date:** 2026-12-05
**Status:** Accepted
**Tags:** data, security
**Phase:** PLAN-006 Phase 7

## Context

PRD-006 asks for candidate lookup before extraction with "fulltext and vector lookups over names and aliases in the note's realm", and its dependency table names a "Neo4j vector index on entity names and aliases". The same problem ADR-009 settled for note chunks applies to entity names: `db.index.vector.queryNodes` ranks over the whole index first and can only be filtered afterwards, so realm, visibility, hidden edges and validity would be applied after ranking, and a small realm next to a large one would get fewer candidates or none. Candidate lookup is a permission boundary (PRD-006 #4): the LLM must never see a node the author cannot see.

Alternatives considered:

- **Vector index on name embeddings with post-filtering**: fast, but filters after ranking and loses candidates in small realms.
- **Vector index per realm**: Community has no partitioned indexes and visibility is per edge, not per realm.
- **Fulltext only**: no index problem, but misses spelling variants, translations and descriptions ("the Icelandic singer").
- **Exact scan with `vector.similarity.cosine`** over the name embeddings of the nodes `PermissionFilter::visibleNode()` allows.

## Decision

Every entity node (every ontology label except `Note`) carries `name_embedding`, `name_embedding_model_id` and `name_embedding_text`: the embedding of its name followed by its aliases, comma separated, made with the realm's embeddings model. Only `GraphWriter::setNameEmbeddings()` writes them. `GraphWriter::writeAll()` queues `EmbedEntityNames` (queue `default`) for every realm it wrote nodes, aliases or merges in, after the commit; the job embeds only nodes whose text or model differs from what they carry, so repeated runs are cheap. `ithildin:embed-entities {realm?}` (`make embed-entities`) runs the same job at once, for the upgrade and after a change of embeddings model.

`CandidateLookup` embeds the note text as a query and scores the visible nodes of the realm whose `name_embedding_model_id` is the realm's current model with exact cosine, converted to plain cosine (`2s - 1`) as in ADR-009; only positive scores count, so unrelated names do not fill the list. It merges that ranking with the fulltext ranking of the `entity_names` index by reciprocal rank fusion (`1 / (60 + rank)` summed per node), best first, ties by id, and returns the fused score with each name candidate. The author's linked person and relational matches come first, from the graph, with score 1; the total is capped at 20.

No vector index is created.

## Deviation from Plan

None from PLAN-006 (its Approach prescribes exact cosine). It reinterprets PRD-006's "Neo4j vector index on entity names and aliases" as a scan, as ADR-009 did for note chunks.

## PRD Reference

PRD-006 scope "Candidate lookup before extraction" and criteria 1 (candidates by alias and vector) and 4 (candidates respect permissions).

## Consequences

### Positive
- The permission filter, including hidden edges and validity, applies before ranking; every realm gets its own candidates.
- Results are deterministic, so eval runs and the extraction fixture batch stay comparable.
- Names of an older embeddings model are skipped by the same query, so a model switch never mixes vector spaces.

### Negative
- One extra query embedding per extraction, and cost linear in the visible entity nodes of the realm; fine for a personal graph, slow far beyond tens of thousands of nodes.
- Until `EmbedEntityNames` has run after a write or a model change, the new or changed names are found by fulltext only.
- Under a synchronous queue (the test suite) every graph write runs the job inline.

### Code/Data Changes
- `App\Extraction\EmbedEntityNames`, `App\Console\Commands\EmbedEntitiesCommand`, `GraphWriter::setNameEmbeddings()`, `CandidateLookup` (fusion, author, relational terms through `App\Extraction\RelationalTerms` and `ithildin.resolution.relations`).

### Migration / Operational Impact
- Run `make embed-entities` once after upgrading, and again after changing a realm's embeddings model. Revisit together with ADR-009 when filtered vector search is available on the stack's Neo4j.
