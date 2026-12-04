# ADR-003: APOC streamed Cypher export for Neo4j backups

**Date:** 2026-12-04
**Status:** Accepted
**Tags:** data
**Phase:** PLAN-001 Phase 7

## Context

PRD-001 needs an encrypted nightly dump of Neo4j and a restore command. Neo4j Community only supports offline dumps with `neo4j-admin database dump`, which means stopping the database every night and running the dump in the Neo4j container rather than the app.

## Decision

The app exports Neo4j with `apoc.export.cypher.all` in streaming mode over Bolt, so the database stays online and the backup runs from the app's scheduler like the PostgreSQL dump. The stream is encrypted with `BACKUP_KEY` (libsodium secretstream) before it touches disk. Restore replays the Cypher into an empty database and recreates indexes.

## PRD Reference

PRD-001 criterion 14.

## Consequences

### Positive
- No downtime, one backup command for both stores, no shell access into the Neo4j container.

### Negative
- APOC core must be enabled in the Neo4j container.
- A Cypher export is larger and slower to restore than a binary dump; acceptable because the graph is rebuildable from notes.

### Code/Data Changes
- `app/Backups/` holds the exporters, encryption and restore.

### Migration / Operational Impact
- `NEO4J_PLUGINS` includes `apoc` in `compose.yaml`.
