# ADR-022: Hybrid note search with a PostgreSQL fulltext expression index and RRF

**Date:** 2026-12-05
**Status:** Accepted
**Tags:** data, perf
**Phase:** PLAN-008 Phase 6

## Context

The agent tool `search_notes` must find notes by meaning and by exact words such as names and titles. Notes are immutable and permissions live in one filter. Exact cosine search over note chunks already exists (ADR-009), and CandidateLookup already merges two rankings with reciprocal rank fusion (ADR-019).

## Decision

- Fulltext ranking runs in PostgreSQL: `to_tsvector('simple', notes.text) @@ websearch_to_tsquery('simple', ?)`, ordered by `ts_rank`.
- A GIN expression index `notes_text_fulltext_index` backs it, so the immutable notes table gets no tsvector column.
- The query goes only through `PermissionFilter::notes()`.
- The cosine ranking of NoteSearch and the fulltext ranking are merged by `App\Retrieval\ReciprocalRankFusion` (k = 60). That class is extracted from CandidateLookup, which now uses it too.
- When embedding the question fails, the fulltext ranking stands alone and the tool result says so.

Rejected:
- A Neo4j fulltext index on chunks: it would repeat the note permission logic in Cypher and not use the source table.
- A stored tsvector column: it alters the immutable notes table.
- Score-weighted fusion: cosine and `ts_rank` scales are not comparable.

## PRD Reference

PRD-007 acceptance criterion 4 (hybrid search with RRF).

## Consequences

- The `simple` configuration means no stemming and no language stop words. It behaves the same for Dutch and English notes.
- There is one more index to maintain on note inserts.
