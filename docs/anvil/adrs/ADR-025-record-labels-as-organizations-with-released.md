# ADR-025: Record labels as Organization with external ids and RELEASED

**Date:** 2026-12-05
**Status:** Accepted
**Tags:** data
**Phase:** PLAN-009 Phase 1

## Context

Enrichment from Discogs and MusicBrainz returns the record label of a release. The core ontology has `Organization` (employer, record label, club) but no way to link a label to a work, and a label node cannot carry an external id, so it cannot be matched on its Discogs or MusicBrainz id.

## Decision

- `Organization` gains the property `external_ids`, like `Work` and `Artist`.
- `RELEASED` (`Organization` to `Work`) becomes a core relationship type.
- Directors map to `MADE`, cast to `APPEARS_IN`, genres and Discogs styles to `HAS_GENRE`. No other type is added; anything else a source offers (producers, members, writers) is dropped by the ontology filter.
- The ontology config file stays the only definition; the briefing's Data model is updated with it.

Rejected:
- Reusing `MADE` from `Organization`: it is defined as artist to work and would blur label and creator questions.
- A new `Label` node label: the briefing already names record labels as `Organization`.

## PRD Reference

PRD-008 acceptance criteria 2 and 4 (label, artists and genres of an enriched release) and 8 (types stay fixed).

## Consequences

- Import mappings can set `Organization.external_ids.discogs` and add a `RELEASED` edge.
- Existing installs need no migration; the graph is unchanged until labels are written.
