# PRD-004: Hand-built graph and structured import

**Created:** 2026-12-04
**Status:** Approved
**Author:** Bas de Kort
**Source:** docs/briefing/ithildin-project-briefing.md (Roadmap phase 2, Data model, Bulk import, Engineering principles); docs/design/Import.dc.html

## Problem Statement

Plain RAG cannot answer relational questions ("which records in my collection are on the same label?"). The graph has to exist, with a fixed ontology and full provenance, before an LLM is allowed to write to it. This phase builds the graph by hand and from structured exports, so the modelling choices (nodes versus properties versus edges) and Cypher path queries are learned on clean, deterministic data. The first real test is a Discogs collection export of several hundred records.

## In Scope

- **Ontology config file**: one version-controlled file that defines the node labels, relationship types, their allowed properties and the synonym map from the briefing's Data model. Extraction, import mapping, validation and review all read it; nothing else defines types.
- **Single graph write path**: one service writes nodes and edges for manual entry, imports and (later) extraction and enrichment. Every node and edge gets `realm_id`; every edge gets `source_note_id` or `import_row_id`, `valid_from`, `valid_to`, `confidence`, `status`, `origin`, `visibility` and, for imports, `import_batch_id`. Every non-Note node gets `MENTIONED_IN` to its source notes. Unknown labels or relationship types are rejected.
- **Neo4j schema**: uniqueness constraints, indexes on `realm_id`, and a fulltext index on names, titles and aliases.
- **Manual entry**: forms to add people and their relations (`PARENT_OF`, `PARTNER_OF`, `SIBLING_OF`) and other core facts in the active realm. A manual entry is recorded as a note with origin `manual` so the graph stays rebuildable from notes and import rows.
- **Permission filter on the graph**: the PRD-003 filter extended to Cypher: realm membership, role, and edge visibility inherited from the source note or import batch. Shared nodes stay visible, but only through edges the caller may see.
- **Structured import (CSV, Excel)** as designed (Import screen):
  1. Upload a file into the active realm; the app shows the headers and the first rows. Excel imports one sheet at a time.
  2. Map columns to labels and properties, including `external_ids.*`, and add constant edges for every row (for example: Bas `OWNS` it, it is `PART_OF` "My vinyl collection").
  3. Save the mapping as a named preset and reuse it ("Discogs collection").
  4. Rows become proposals deterministically. Artists and labels are matched to existing nodes by normalised name, alias or external ID.
  5. Batch review: a summary of new, matched and conflicting items; only conflicts and new entities of the mapped "check by hand" labels are shown for a decision; approving the batch writes it through the single write path.
- **Import batches**: an `ImportBatch` record (file, preset, realm, visibility, status, counts). Imports are idempotent (dedupe on external ID or row hash) and a whole batch can be undone.
- **Queued imports with progress**: large files run as queued jobs; the PWA shows progress.
- **Graph exploration**: the Neo4j Browser is reachable on the LAN for global admins only, with a read-only database user.
- **Rebuild**: an artisan command rebuilds the realm's graph from notes and import rows.
- **Eval**: questions of the types Collection, Path and Shared taste are added to the eval set with fixture data for this phase.

## Out of Scope

- LLM extraction and the note review screen (PRD-005).
- Word import (PRD-005).
- Candidate lookup with embeddings, merge actions and temporal edge closing (PRD-006).
- Enrichment from external APIs (PRD-008).
- Live API syncs (Discogs API, Spotify, Letterboxd, Trakt).

## User Roles

| Role | Goals | Key Interactions |
|------|-------|------------------|
| Contributor and up | Add people and facts by hand, import collections | Manual entry forms, Import screen |
| Realm admin, global admin | Approve or undo import batches | Batch review, undo |
| Global admin | Explore the graph directly | Neo4j Browser (read-only user) |

## Acceptance Criteria

1. **Ontology is the only source of types**: a test changes the ontology file in a fixture and the write path, import mapping and validation all follow it; a label or relationship type not in the ontology is rejected with an error naming it.
2. **Synonyms map**: a mapping or proposal using a configured synonym (for example `ENJOYS`) is written as its canonical type (`LIKES`).
3. **Provenance on every edge**: every edge written by any route has `realm_id`, a source reference (`source_note_id` or `import_row_id`), `valid_from`, `confidence`, `status`, `origin` and `visibility`; a write without a source reference is refused.
4. **No cross-realm edges**: the write path refuses an edge whose endpoints are in different realms.
5. **Manual entry is rebuildable**: a person and relation entered by hand create a `manual` note; after `php artisan ithildin:rebuild-graph {realm}` the same nodes and edges exist.
6. **Graph permission filter**: table-driven tests per role show that edges from a private note are invisible to everyone except its author and the admins, that a shared node reached only through invisible edges is not returned, and that nothing from another realm is returned.
7. **Preview and mapping**: uploading the Discogs fixture CSV shows its headers and first rows; a mapping can be saved as a preset and reapplied to a second upload without remapping.
8. **Excel per sheet**: an Excel file with two sheets lets the user pick one sheet; only that sheet's rows are imported.
9. **Deterministic proposals**: importing the same file twice into empty realms gives identical proposals.
10. **Batch summary**: the Discogs fixture produces a summary with counts of new works, matched existing items and conflicts; two artists with the same name are shown as a conflict to resolve (pick one or keep both).
11. **Idempotent re-import**: re-importing the same export adds nothing; re-importing an export with 3 extra rows adds exactly those 3 rows' items.
12. **Undo batch**: undoing a batch removes every node and edge carrying its `import_batch_id` that no other batch or note also supports, and leaves everything else untouched.
13. **Queued with progress**: a 5,000-row fixture imports as a queued job and the PWA shows progress until done; a failed job marks the batch failed and writes nothing partial.
14. **Read-only browser user**: the Neo4j user exposed to the Browser cannot create, update or delete anything.
15. **Eval**: the eval set has questions for Collection, Path and Shared taste with fixtures; an eval run reports them per type next to the PRD-002 baseline.

## Constraints

- One write path for every route into the graph; one ontology file; one permission filter.
- Imports never use an LLM.
- Imported data is reviewed per batch before it reaches the graph.
- No migration that has been released may be edited later; this phase adds its own.

## Dependencies

| Dependency | Impact | Status |
|------------|--------|--------|
| PRD-003 Multi-user access and roles | Graph filter has no roles to apply | pending |
| PhpSpreadsheet | No CSV or Excel parsing | pending |
| A real Discogs collection export as fixture | First real test missing; a synthetic fixture with the same columns is the fallback | pending |

## Success Metrics

| Metric | Target | How to Measure |
|--------|--------|----------------|
| Discogs collection imported | Whole collection in the graph, conflicts resolved | Batch summary and Neo4j Browser |
| Manual review effort for the Discogs import | Only conflicts and new artists checked by hand | Count of items shown for review |
| Collection questions in the eval | Better than the RAG baseline | `ithildin:eval` comparison |

## Changelog

| Date | Change | Reason |
|------|--------|--------|
| 2026-12-04 | Initial draft | n/a |
