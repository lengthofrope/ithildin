# ADR-015: Approved ontology types in a version-controlled additions file

**Date:** 2026-12-05
**Status:** Proposed (approved on the user's behalf for the night run; needs the user's review)
**Tags:** data
**Phase:** PLAN-005 Phase 5

## Context

PRD-005 #11 says that approving a proposed label or relationship type "adds it to the ontology config file". The ontology lives in `config/ontology.php`, a hand-written PHP file with shared arrays. Having the app rewrite PHP source is fragile (formatting, comments and the shared `$entities` list would be lost), and the ontology must stay the single definition of types and stay under version control.

## Decision

Approved additions are written to `config/ontology-additions.json`, which `config/ontology.php` merges into its labels and relationships. The file is part of the repository (the app container mounts the working tree), is written atomically by `App\Graph\OntologyAdditions`, and records each type with its description, endpoints for relationships, and the approval time. `Ontology` stays the only reader of types; nothing else consults the JSON file directly.

## Deviation from Plan

Refines PRD-005 #11: "the ontology config file" is the config together with its additions file.

## PRD Reference

PRD-005 #11; CLAUDE.md "new types need approval and live in a version-controlled ontology config file".

## Consequences

### Positive
- The hand-written ontology is never rewritten by code; approvals show up as small diffs in one JSON file.
- Tests swap the additions file like they swap the ontology fixture.

### Negative
- An approval on a server without the repository working tree must be committed by hand to survive a redeploy.
- Config caching (`config:cache`) needs a refresh after an approval; `OntologyAdditions` clears the config cache.

### Code/Data Changes
- `config/ontology.php` merge, `config/ontology-additions.json`, `App\Graph\OntologyAdditions`.

### Migration / Operational Impact
- Commit `config/ontology-additions.json` after approving types.
