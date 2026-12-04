# ADR-009: Exact cosine search over permitted chunks instead of a vector index

**Date:** 2026-12-04
**Status:** Accepted
**Tags:** data, security
**Phase:** PLAN-002 Phase 5

## Context

PRD-002 asks for top-k notes by similarity "with a vector index", with the permission filter applied inside the query, before ranking and before any LLM sees data. Neo4j 5 Community offers `db.index.vector.queryNodes`, which returns an approximate top-k over the whole index and can only be filtered afterwards. That breaks the rule in two ways: ranking happens before the realm and visibility filter, and a small realm next to a large one gets fewer than k hits (or none) because the nearest neighbours belong to other realms or to other users' private notes. Raising k and filtering afterwards only shrinks the gap; it never closes it.

Alternatives considered:

- **Vector index with post-filtering**: fast, but violates the filter-before-ranking rule and loses hits in small realms.
- **One vector index per realm**: Community has no per-property index partitions; one index per realm label would need dynamic labels and still not cover visibility.
- **Cypher 25 filtered `SEARCH`**: the clean answer, but not available on the Neo4j 5 Community image the stack runs.
- **Exact scan with `vector.similarity.cosine`** over the chunks the permission filter allows.

## Decision

`App\Retrieval\NoteSearch` matches the `NoteChunk` nodes that pass `PermissionFilter::cypher()` (realm, visibility, author, global admin) and carry the realm's current `embedding_model_id`, scores each with exact cosine similarity, drops scores below `ithildin.retrieval.min_similarity`, keeps the best chunk per note and returns the top `k` notes (`ithildin.retrieval.top_k`, overridable per call). Ties are broken by note id and chunk position so the order is stable, also after a rebuild.

Neo4j's `vector.similarity.cosine` returns `(1 + cos) / 2` in `[0, 1]`. `NoteSearch` converts it back to plain cosine (`2s - 1`, from -1 to 1), so the threshold and the reported score mean what their name says and stay comparable with other tools.

No vector index is created.

## Deviation from Plan

None from PLAN-002 (its Approach already prescribes the exact scan). It reinterprets PRD-002's "with a vector index".

## PRD Reference

PRD-002 scope "Vector search" and criteria 9 (realm isolation), 10 (private notes) and 12 (similarity threshold).

## Consequences

### Positive
- The permission filter applies before ranking; a realm always gets its own top k, however large the realms next to it are.
- Results are exact and deterministic, which keeps eval runs and the rebuild check comparable.
- Chunks of an older embeddings model are skipped by the same query, so a model switch never mixes vector spaces or dimensions.

### Negative
- Cost grows linearly with the permitted chunks in the realm; fine for tens of thousands of chunks, slow well beyond that.

### Code/Data Changes
- `App\Retrieval\NoteSearch` and `App\Retrieval\NoteHit`; `retrieval.top_k` (5) and `retrieval.min_similarity` (0.5, plain cosine) in `config/ithildin.php`.

### Migration / Operational Impact
- None. Revisit when Cypher 25's filtered `SEARCH` is available on the stack's Neo4j, or when a realm grows large enough to make the scan noticeably slow; the threshold is tuned with the eval set.
