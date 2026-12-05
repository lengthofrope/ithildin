# ADR-012: Read-only Cypher console instead of a read-only Browser user

**Date:** 2026-12-05
**Status:** Accepted (mechanism superseded by ADR-013)
**Tags:** security
**Phase:** PLAN-004 Phase 2

## Context

PRD-004 #14 asks for the Neo4j Browser on the LAN for global admins, with a database user that cannot create, update or delete anything. The briefing assumes the same read-only user for the `run_cypher` agent tool (PRD-007). Neo4j Community, the edition this project runs, has native users but no role-based access control: every user can write. A read-only database setting would block the app itself, and Enterprise is not an option for a personal self-hosted project.

## Decision

Graph exploration for global admins happens in a read-only Cypher console inside the app (`/admin/graph`), built on `App\Graph\ReadOnlyCypher`. It runs every query in a READ access-mode transaction, which Neo4j enforces server side (a write fails with an access-mode error), and cuts results off at a row limit (default 200). The Neo4j Browser stays bound to `127.0.0.1` for local maintenance only. PRD-007's `run_cypher` tool reuses `ReadOnlyCypher`.

## Deviation from Plan

PRD-004 #14 and the briefing's "read-only DB user" are reinterpreted: the guarantee "cannot write" is kept, delivered by the access mode instead of a user's privileges.

## PRD Reference

PRD-004 #14; PRD-007 (`run_cypher` read-only guard and row limit).

## Consequences

### Positive
- The read-only guarantee is enforced by Neo4j itself and is testable against the test container.
- One read-only entry point for the console and the agent tool.

### Negative
- No visual graph exploration in the Neo4j Browser over the LAN; the console shows tables.

### Code/Data Changes
- `App\Graph\ReadOnlyCypher`, `App\Graph\CypherRefused`, `Admin\GraphConsoleController`.

### Migration / Operational Impact
- None; `compose.yaml` keeps the Browser on localhost.
