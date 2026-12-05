# ADR-018: Edge ids and graph amendments

**Date:** 2026-12-05
**Status:** Accepted
**Tags:** data
**Phase:** PLAN-006 Phase 1

## Context

Edges had no identity, so a fact could not be closed, hidden or corrected one by one, and writing a source twice doubled its edges. Facts must be closed with `valid_to`, never changed or deleted, and the graph must stay rebuildable from its sources.

## Decision

Every edge gets `id` = uuid5 of a fixed namespace (`EdgeWrite::ID_NAMESPACE`) and `realm|source kind|source id|canonical type|from|to`, with source kind `note` or `row` (`link` follows in Phase 10). `GraphWriter` merges edges on that id with `ON CREATE SET` only, so a rewrite is idempotent and never reopens a closed edge; `MENTIONED_IN` gets an id the same way. `GraphSchema` adds a range index on `id` per relationship type.

Changes that are not new facts are recorded in the append-only `graph_amendments` table (realm, kind, edge_id, node_ids, payload, actor, source_note_id, created_at). `GraphAmendments` is the only class that records them, and it applies each one through `GraphWriter` in the same transaction. `close` sets `valid_to` and `closed_by_amendment`, and refuses unknown, foreign or already closed edges and a `valid_to` at or before `valid_from`. `GraphRebuilder` replays amendments interleaved by time, after the facts and rows of the same second, and skips amendments whose edge no source writes any more.

### Node merges (Phase 5)

Merging node B into A records one `alias` amendment (node ids [A, B], B's name and aliases as payload) and a `node_redirects` row (realm, B, A) pointing at it. `GraphWriter` resolves every node id through the realm's redirects (`NodeRedirects`, chains followed, loops refused) before writing, so live writes and a rebuild that replays facts naming B land on A. Edge and mention ids stay computed from the ids the source named, so a merge keeps edge ids. A write under a merged id only fills properties the survivor lacks (`NodeWrite::fillMissing`). A merge moves B's edges onto A, drops a mention of a note A is already mentioned in, refuses a merge of two nodes that share an edge (it would become a self-loop), moves a member link (logged as `person_linked`) and refuses self, other-realm, other-label and two linked persons. There is no separate `merge` amendment kind: the redirect means B never exists in a rebuild.

## PRD Reference

PRD-006 #6 and #7; the constraint that facts are closed, never updated in place or deleted.

## Consequences

### Positive
- Stable ids for closing, hiding, merging and `SAME_AS` in later phases.
- A rebuild reproduces closed facts.

### Negative
- The id namespace and name format are a contract: changing them orphans every amendment.
- A rebuild after a note is withdrawn silently drops the closures of its edges.
- An untyped `MATCH ()-[r]->() WHERE r.id = $id` does not use the per-type indexes; fine at personal-graph size.

### Code/Data Changes
- `EdgeWrite`, `Provenance` (`sourceKind`, `sourceId`, `validTo`), `EdgeClosure`, `GraphWriter`, `GraphSchema`, `GraphRebuilder`, `GraphAmendments`, `GraphAmendmentKind`, `GraphAmendment` model, migration `2026_12_05_900000_create_graph_amendments_table`.

### Migration / Operational Impact
- Existing installs run `make rebuild-graph` once so existing edges get ids ([docs/operations/upgrades.md](../../operations/upgrades.md)).
