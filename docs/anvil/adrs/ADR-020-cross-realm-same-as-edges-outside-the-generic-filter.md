# ADR-020: Cross-realm SAME_AS edges outside the generic filter

**Date:** 2026-12-05
**Status:** Accepted
**Tags:** security
**Phase:** PLAN-006 Phase 10

## Context

Realms are partitions of one Neo4j database. A reviewed `SAME_AS` edge between two admin-linked realms is the only edge allowed to cross them, and traversal must never enter a realm the caller is not a member of. Every graph read filters edges through `PermissionFilter::cypher()`, which passes an edge whose `realm_id` is the asked realm. A `SAME_AS` edge has to carry some `realm_id`; with realm A's, every generic reader that matches `(x)-[r]-(o)` (People and facts, `visibleNode()`, the later agent tools) would hand out realm B's node to members of A only, or make a node of A visible through the link alone.

## Decision

- A `SAME_AS` edge carries `realm_id` of the link's lower-id realm, `linked_realm_id` of the other realm and `realm_link_id`. Its source kind is `link`. It runs from the node in the lower-id realm to the node in the other realm, and its id follows ADR-018.
- `GraphWriter` writes a cross-realm edge only for a `SAME_AS` that comes from an approved proposal of an active link. It refuses a `SAME_AS` in a plain write, swapped ends, two nodes of one realm, different labels and a `Note`.
- `PermissionFilter::cypher()` adds `linked_realm_id IS NULL` for every role, global and realm admins included. A cross-realm edge therefore never passes the generic filter, and `visibleNode()` inherits the rule.
- Only `PersonFacts` crosses on purpose. It follows a `SAME_AS` valid for the asked validity through an active link, and only when the caller is a member of the other realm. It reads that realm with `cypher(user, B, ...)`, so with the caller's role there.
- Approving or rejecting a proposal, and unlinking, are recorded as `same_as` and `unlink` amendments. A rebuild of either realm replays them.

## PRD Reference

PRD-006 #12, #13 and #14; CLAUDE.md realm invariant.

## Consequences

### Positive
- Permissions stay in the one filter, and crossing is explicit and narrow.
- Existing edges have no `linked_realm_id`, so nothing changes for them.

### Negative
- Every future read that should cross (for example the PRD-007 agent tools) has to do so explicitly, the way `PersonFacts` does.

### Code/Data Changes
- `PermissionFilter`, `GraphWriter`, `Provenance` (`realmLinkId`), `SameAsLink`, `SameAsClosure`, `GraphAmendments` (`sameAs`, `unlink`), `GraphRebuilder`, `PersonFacts`, `app/RealmLinks/`, migration `2026_12_05_900500_create_realm_links_tables`; `realm_links` and `same_as_proposals` are global tables (two realms each).

### Migration / Operational Impact
- None beyond running the migrations.
