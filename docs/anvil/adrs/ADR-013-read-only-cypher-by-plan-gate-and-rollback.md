# ADR-013: Read-only Cypher by a plan gate and a rolled-back transaction

**Date:** 2026-12-05
**Status:** Accepted
**Tags:** security
**Phase:** PLAN-004 Phase 2

## Context

ADR-012 relied on Neo4j refusing writes in a READ access-mode transaction. A probe in the test stack showed that standalone Neo4j Community ignores the access mode (it is enforced only in clusters): `CREATE` inside `readTransaction` succeeds. An `EXPLAIN` check on the query type does not help either: laudis computes `ResultSummary::getQueryType()` client-side from the counters, so after `EXPLAIN` it always reports `r`. APOC is installed, and procedures such as `apoc.periodic.iterate` commit in their own transactions.

## Decision

`App\Graph\ReadOnlyCypher` enforces read-only in two server-side layers:

1. **Plan gate.** `EXPLAIN <query>` first; walk the plan tree and refuse with `CypherRefused` when a `ProcedureCall` names a procedure outside a small allow-list constant (`db.labels`, `db.relationshipTypes`, `db.propertyKeys`, `db.schema.visualization`, `db.index.fulltext.queryNodes`, `db.index.vector.queryNodes`), or when the plan contains `LoadCSV`. If the server does not expose the procedure name, every `ProcedureCall` is refused.
2. **Always rolled back.** Run the query in an explicit transaction (session access mode READ, for a later cluster), consume the result, and check the summary counters; any update (data, system, index, constraint) throws `CypherRefused`. The transaction is rolled back in a `finally` and never committed.

The console, the global-admin-only access and the Neo4j Browser bound to localhost from ADR-012 stay.

## Deviation from Plan

Replaces the "READ access mode" mechanism in PLAN-004's Technical Design and ADR-012.

## PRD Reference

PRD-004 #14; PRD-007 `run_cypher`.

## Consequences

### Positive
- "The console cannot change the graph" is enforced by the server's plan and counters, not by keyword scanning.
- Outbound `LOAD CSV` and self-committing APOC procedures are blocked, which matters when `run_cypher` runs LLM-written queries.

### Negative
- One extra round trip per query (`EXPLAIN`); procedures outside the allow-list are unavailable in the console.

### Code/Data Changes
- `ReadOnlyCypher` with the plan gate, the allow-list constant and the rolled-back execution.

### Migration / Operational Impact
- None.
