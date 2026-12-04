# ADR-008: Rebuild the note graph by re-embedding first, then pruning

**Date:** 2026-12-04
**Status:** Accepted
**Tags:** data
**Phase:** PLAN-002 Phase 4

## Context

`ithildin:rebuild-notes` first deleted every `Note` and `NoteChunk` node in scope and then re-embedded every note from PostgreSQL. When the embeddings provider was down, the command left an empty graph, with every note marked failed, so Ask found nothing until the provider came back and the command ran again. The wave 2 review flagged this and the Oracle ruled on it (PLAN-002 decision 33).

## Decision

The rebuild no longer clears the graph first. It re-embeds note by note through `RealmEmbedder`; `NoteGraphWriter` already replaces a note's chunks one note at a time, so a note that succeeds is rewritten and a note that fails keeps its existing nodes and is marked failed. After that, `NoteGraphWriter::prune()` deletes within scope the `Note` nodes whose id is no longer among the PostgreSQL notes in scope, plus `NoteChunk` nodes without a note. Without `--realm`, nodes whose `realm_id` matches no realm are pruned as well. The prune runs even when some notes failed, and the command then exits non-zero.

## Deviation from Plan

PLAN-002 Phase 4 says the command "removes the `Note` and `NoteChunk` nodes in scope and re-embeds every note in scope", and decision 24 implemented that as clear-then-rebuild. When the provider is healthy, the end graph is the same. When it fails, the old graph stays.

## PRD Reference

PRD-002 criteria 7 and 8: every note is embedded, and the graph can be rebuilt from PostgreSQL.

## Consequences

### Positive
- A provider outage during a rebuild never empties search.
- Running it twice, or on an empty graph, gives the same graph.

### Negative
- A note whose re-embed fails keeps vectors from the previous run, which may come from an older model. Phase 5 ignores chunks of a model other than the realm's current one, so such a note is simply not found until it embeds.
