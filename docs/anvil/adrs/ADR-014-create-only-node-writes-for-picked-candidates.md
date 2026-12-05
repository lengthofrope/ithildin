# ADR-014: Create-only node writes for picked import candidates

**Date:** 2026-12-05
**Status:** Accepted
**Tags:** data
**Phase:** PLAN-004 Phase 11

## Context

An import row whose conflict was resolved with "pick one" links to an existing graph node. If the batch that created that node is later undone, the node survives while the picking batch's edges hold it. A rebuild then replays the picking row, but no source recreates the node, so the rebuild fails and the graph is no longer rebuildable from notes and import rows alone.

## Decision

`NodeWrite` gains a `createOnly` flag. For a pick on a graph candidate, `ImportRowWrites::forRow()` adds a create-only node write built from the candidate data the row already stores. `GraphWriter` writes it with `MERGE (n:Label {id}) ON CREATE SET n.realm_id, n.created_by_batch, n += properties` and no unconditional `SET`: an existing node is never overwritten with the stored snapshot, and a missing node is recreated, owned by the picking batch so its undo sweeps it when it becomes an orphan.

## Deviation from Plan

Extends the single write path in PLAN-004's Technical Design with a create-only node mode.

## PRD Reference

PRD-004 #5 and #12; CLAUDE.md "the whole graph must be rebuildable from notes and import rows".

## Consequences

### Positive
- Rebuild succeeds after any sequence of undos.
- Live writes behave as before; snapshots never overwrite live nodes.

### Negative
- A recreated node carries the properties as they were when the pick was made.

### Code/Data Changes
- `NodeWrite::$createOnly`, `GraphWriter` create-only MERGE, `ImportRowWrites::forRow()`.

### Migration / Operational Impact
- None.
