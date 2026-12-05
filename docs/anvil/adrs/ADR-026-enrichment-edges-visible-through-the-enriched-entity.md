# ADR-026: Enrichment edges visible through the enriched entity

**Date:** 2026-12-05
**Status:** Accepted
**Tags:** security
**Phase:** PLAN-009 Phase 3

## Context

Every edge inherits its visibility from its source note. An enrichment fact has no note: it comes from an external database (Discogs, TMDB, MusicBrainz) about an entity that is already in the graph. Its stored `visibility` and `author_id` say nothing about who may know that entity. A film mentioned only in someone's private note must not become visible to the whole realm because enrichment added its director.

## Decision

- In `PermissionFilter::cypher()`, an edge with `origin` enrichment passes for a user when:
  - it is in the realm, not withdrawn and not cross-realm;
  - it is not hidden for someone else (for non-admins);
  - it is valid at the asked moment or period;
  - its `enriched_node_id` node (same realm) has at least one edge without origin enrichment that passes the normal role rule and validity for that user at that moment.
- The enrichment edge's own `visibility` and `author_id` are ignored.
- In `visibleNode()`, an enrichment edge only makes a node visible when enrichment created that node (`created_by_enrichment`); an existing node is never revealed through an enrichment edge alone.
- Every edge of the enriched node counts as a witness, in either direction, `MENTIONED_IN` included, because it carries the note's visibility, author and validity.

## PRD Reference

PRD-008 acceptance criteria 5 and 10 (enrichment facts with provenance; suggestions never shown to a member who cannot see every edge they are based on), and the briefing's rule that permissions live in the query layer.

## Consequences

- Enrichment on an entity known only from a private note is visible only to its author, realm admins and global admins.
- Withdrawing or closing the last user fact hides the enrichment, and through the unchanged `visibleNode()` also the nodes reached only through it. An entity left with only enrichment edges shows nothing.
- Every reader of the one filter (agent tools, search, discovery) follows automatically.
- Cost: one nested EXISTS per enrichment edge check.
- Rejected: copying the source note's visibility onto enrichment edges at write time (goes stale when notes are withdrawn or new notes mention the entity, and breaks rebuild independence); treating enrichment as always shared (leaks the existence of privately known entities).
