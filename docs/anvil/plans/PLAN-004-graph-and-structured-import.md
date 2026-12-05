# PLAN-004: Hand-built graph and structured import

**Created:** 2026-12-05
**Status:** In Progress
**Author:** Bas de Kort
**PRDs:** PRD-004

## PRD References

| PRD | Title | Status |
|-----|-------|--------|
| [PRD-004](../prds/PRD-004-graph-and-structured-import.md) | Hand-built graph and structured import | Approved |

## Problem Statement

Plain RAG cannot answer relational questions. The graph has to exist with a fixed ontology, one write path and full provenance before an LLM may write to it (PRD-004). Today Neo4j holds only `Note` and `NoteChunk` nodes; there is no ontology, no constraints, no way to enter facts by hand and no structured import.

## Acceptance Criteria

1. PRD-004 #1: a test swaps the ontology config for a fixture and the write path, import mapping and validation follow it; an unknown label or relationship type is rejected with an error naming it.
2. PRD-004 #2: a configured synonym (`ENJOYS`) is written as its canonical type (`LIKES`).
3. PRD-004 #3: every edge from every route carries `realm_id`, `source_note_id` or `import_row_id`, `valid_from`, `confidence`, `status`, `origin`, `visibility` (plus `author_id`, and `import_batch_id` for imports); a write without a source reference is refused.
4. PRD-004 #4: an edge whose endpoints are in different realms is refused.
5. PRD-004 #5: a person and relation entered by hand create a `manual` note; after `ithildin:rebuild-graph {realm}` the same nodes and edges exist.
6. PRD-004 #6: table-driven tests per role: edges from a private note are invisible except to its author and the admins, a node reached only through invisible edges is not returned, nothing from another realm is returned.
7. PRD-004 #7: uploading the Discogs fixture CSV shows its headers and first rows; a mapping saved as a preset is reapplied to a second upload without remapping.
8. PRD-004 #8: of a two-sheet Excel file only the picked sheet is imported.
9. PRD-004 #9: the same file imported into two empty realms gives identical proposals.
10. PRD-004 #10: the Discogs fixture gives counts of new, matched and conflicting items; two artists with the same name are a conflict resolved by "pick one" or "keep both".
11. PRD-004 #11: re-importing the same export adds nothing; an export with 3 extra rows adds exactly those rows' items.
12. PRD-004 #12: undoing a batch removes its edges and the nodes it created that nothing else supports, and leaves everything else.
13. PRD-004 #13: a 5,000-row fixture imports as a queued job with progress shown until done; a failed write marks the batch failed and leaves nothing partial.
14. PRD-004 #14, reinterpreted by [ADR-012](../adrs/ADR-012-read-only-cypher-console-instead-of-a-read-only-browser-user.md): Neo4j Community has no read-only users, so global admins explore the graph in a read-only Cypher console in the app; any write query there is refused and the Neo4j Browser stays bound to localhost.
15. PRD-004 #15: Collection, Path and Shared taste questions have graph fixtures loaded into the Eval realm; an eval run reports them per type next to the PRD-002 baseline.
16. Constraints: one write path, one ontology file, one permission filter; imports never use an LLM; every batch is reviewed before it reaches the graph; existing data survives the new migrations.

## Technical Design

### Approach

- **Ontology** (`config/ontology.php`, read only through `App\Graph\Ontology`): labels with allowed properties and the property that names them (`name` or `title`), relationship types with allowed start and end labels, and a synonym map (`ENJOYS` → `LIKES`). `Ontology::canonicalRelationship()` resolves synonyms; `assertLabel()`, `assertRelationship()` and `assertProperties()` throw `UnknownOntologyType` naming the offending type. Tests replace `config('ontology')` with a fixture; nothing else defines types.
- **Graph schema** (`App\Graph\GraphSchema::apply()`, idempotent, run by `ithildin:graph-schema` and by `make migrate`): a uniqueness constraint on `id` per ontology label, an index on `realm_id` per label, and one fulltext index `entity_names` over `name`, `title` and `aliases` of every non-Note label.
- **One write path** (`App\Graph\GraphWriter::write(GraphWrite $write)`): a `GraphWrite` holds the realm, a `Provenance` and lists of `NodeWrite` (label, `id` uuid, properties) and `EdgeWrite` (type, from id, to id, properties). `Provenance` carries exactly one of `source_note_id` / `import_row_id`, plus `import_batch_id` (imports), `author_id`, `visibility`, `origin` (`user` / `enrichment`), `status` (`approved` for everything this plan writes), `confidence` (1.0 for manual and imports) and `valid_from`. The writer validates every label, property and type against the ontology (synonyms canonicalised), refuses a missing source reference, refuses endpoints in another realm (checked in Neo4j for existing nodes), refuses a new node that no edge in the same write connects, MERGEs nodes on `id` with `realm_id` (setting `created_by_batch` for import-created nodes), CREATEs edges with the full provenance, and for note-sourced writes adds `MENTIONED_IN` from every touched node to the `Note` node, carrying the same provenance. Everything runs in one Neo4j write transaction.
- **Visibility on the graph**: edges carry `realm_id`, `visibility` and `author_id`, so the existing `PermissionFilter::cypher(User, Realm, alias)` applies to a relationship alias unchanged. A new `PermissionFilter::visibleNode(User, Realm, nodeAlias)` returns a `CypherCondition` "node in realm and at least one edge the caller may see" (an `EXISTS { MATCH (n)-[r]-() WHERE <edge condition> }`). Every graph read in this plan composes these two conditions; nothing filters in PHP after the query.
- **Manual entry** (`App\Graph\ManualEntry`): `addPerson()` and `addFact()` check `RealmAccess::mayWrite`, capture a note with `NoteOrigin::Manual` through `NoteCapture` (gains an `origin` argument), store the approved write in `note_facts` (note id, payload JSON) and pass it to `GraphWriter` with `source_note_id`. The note text is a readable sentence ("Bas is the parent of Anna.") so search finds it.
- **Imports**: `ImportFileReader` (PhpSpreadsheet; CSV and XLSX, sheet names, headers, first 10 rows, row iteration) → an `ImportBatch` (realm, uploader, preset, file, sheet, visibility, status, counts, progress) with its `ImportRow`s (row number, `row_hash`, `external_id`, data, proposal, decision) → an `ImportMapping` (column → label.property or `external_ids.<source>`, row edges between mapped labels, constant edges to fixed nodes, labels to "check by hand"), validated against the ontology and saveable as an `ImportPreset` per realm → `ImportProposer` (queued `ProposeImportBatch`) turns rows into proposals deterministically; `EntityMatcher` matches mapped entities to existing nodes in the realm by external ID, then by normalised name or alias (lowercase, trimmed, collapsed whitespace, diacritics stripped), and marks two or more candidates, or a same-name candidate with a different external ID, as a conflict → batch review (summary counts; decisions only for conflicts and new entities of check-by-hand labels) → approval queues `WriteImportBatch`, which writes all rows in one transaction through `GraphWriter` (`import_row_id`, `import_batch_id`) → undo deletes the batch's edges and then the nodes with `created_by_batch` = batch that have no edges left.
- **Idempotency**: a row whose external ID, or else row hash, already belongs to an approved, not undone row in the same realm is marked `duplicate` and proposes nothing.
- **Rebuild** (`ithildin:rebuild-graph {realm}`): deletes the realm's ontology nodes (not `Note`/`NoteChunk`), then replays `note_facts` and approved import rows (with their decisions) through `GraphWriter` in creation order.
- **Read-only console** ([ADR-012](../adrs/ADR-012-read-only-cypher-console-instead-of-a-read-only-browser-user.md)): `App\Graph\ReadOnlyCypher::run(string $cypher, int $limit = 200)` refuses writes by an `EXPLAIN` plan gate (procedure allow-list, no `LoadCSV`) and an always rolled-back transaction whose counters must show no update ([ADR-013](../adrs/ADR-013-read-only-cypher-by-plan-gate-and-rollback.md)); rows beyond the limit are cut off. Exposed at `/admin/graph` to global admins only. PRD-007's `run_cypher` will reuse it.

### Affected Components

| Component | Action | Description |
|-----------|--------|-------------|
| `config/ontology.php` | Create | Labels, properties, relationship types with endpoints, synonyms |
| `app/Graph/Ontology.php`, `app/Graph/UnknownOntologyType.php` | Create | The only reader of the ontology |
| `app/Graph/GraphSchema.php`, `app/Console/Commands/GraphSchemaCommand.php` | Create | Constraints and indexes |
| `app/Graph/GraphWriter.php`, `app/Graph/GraphWrite.php`, `app/Graph/NodeWrite.php`, `app/Graph/EdgeWrite.php`, `app/Graph/Provenance.php`, `app/Graph/GraphWriteRefused.php` | Create | The single write path |
| `app/Permissions/PermissionFilter.php` | Modify | `visibleNode()` |
| `app/Notes/NoteOrigin.php`, `app/Notes/NoteCapture.php` | Modify | `Manual` origin |
| `app/Graph/ManualEntry.php`, `app/Models/NoteFact.php` | Create | Manual facts |
| `app/Imports/` | Create | Reader, mapping, proposer, matcher, jobs, undo |
| `app/Models/ImportBatch.php`, `app/Models/ImportRow.php`, `app/Models/ImportPreset.php` | Create | Import records |
| `app/Graph/GraphRebuilder.php`, `app/Console/Commands/RebuildGraphCommand.php` | Create | Rebuild |
| `app/Graph/ReadOnlyCypher.php`, `app/Http/Controllers/Admin/GraphConsoleController.php` | Create | Console |
| `app/Http/Controllers/Graph/`, `app/Http/Controllers/Imports/` | Create | Screens |
| `resources/views/graph/`, `resources/views/imports/`, `resources/views/admin/graph/` | Create | Views |
| `resources/ts/imports/` | Create | Progress polling |
| `evals/` , `app/Eval/` | Modify | Graph fixtures |
| `Makefile`, `CLAUDE.md`, `docs/operations/` | Modify | `graph-schema` in migrate, `rebuild-graph` target |

### Data Flow

```mermaid
flowchart LR
  M[Manual form] --> ME[ManualEntry] --> N[Note origin manual] --> F[note_facts]
  ME --> W[GraphWriter]
  U[Upload] --> B[ImportBatch + rows] --> P[ProposeImportBatch] --> R[Batch review] --> J[WriteImportBatch] --> W
  W --> G[(Neo4j)]
  F --> RB[rebuild-graph] --> W
  B --> RB
```

### Edge Cases & Error Handling

- Unknown label, property or type, in a write or a mapping: refused, error names it.
- Synonym in a mapping or a write: stored as the canonical type.
- Edge without source reference, with both references, or across realms: refused, nothing written.
- New node without any edge in the write: refused.
- Reader roles: manual entry and upload answer 403 (`mayWrite`); approving and undoing need `mayManageMembers`-level rights (realm admin, global admin).
- Private manual note or private batch: its edges, and nodes reachable only through them, are invisible to other members except admins.
- Empty file, file with only headers, unsupported extension, file over 20 MB: validation error, no batch.
- CSV with a BOM, semicolon delimiter or quoted newlines: read correctly.
- A row missing the value for a mapped identifying column: the row is `skipped` with a reason, the rest continues.
- Two artists with the same name in the realm: conflict; "pick one" links to the chosen node, "keep both" creates a new node.
- Same name within one file: one proposed node, not two.
- Re-import of an approved file: every row `duplicate`, nothing written; after undo the rows count as new again.
- Undo of a batch whose node later gained an edge from another batch or a note: the node stays.
- Write job failure halfway: transaction rolled back, batch `failed`, nothing written; the batch can be approved again.
- Approving a batch that is not in `review`, or undoing one that is not `done`: refused.
- Write query in the console (`CREATE`, `MERGE`, `SET`, `DELETE`, `CALL` with writes): Neo4j refuses it; the error is shown, nothing changes.

## Implementation Phases

### Phase 1: Ontology config
- **Goal:** One file defines every label, property, relationship type and synonym.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** none
- **PRD criteria:** #1, #2
- **Specs:**
  - [x] `config/ontology.php` holds the briefing's ten labels with their properties and naming property, the 18 relationship types plus `MENTIONED_IN` with allowed start and end labels, and the synonym map (at least `ENJOYS`→`LIKES`, `LOVES`→`LIKES`, `HATES`→`DISLIKES`, `LISTENED_TO`→`LISTENS_TO`, `SAW`→`WATCHED`, `MARRIED_TO`→`PARTNER_OF`)
  - [x] `Ontology` exposes labels, relationship types, the naming property of a label and `canonicalRelationship()` (synonyms resolved, case-insensitive, unknown types throw `UnknownOntologyType` naming the type)
  - [x] `Ontology::assertLabel()`, `assertProperties()` and `assertRelationship(type, startLabel, endLabel)` throw `UnknownOntologyType` naming the label, property or type, including a relationship between labels it does not allow
  - [x] A test replaces `config('ontology')` with a fixture containing an extra label and relationship type, and `Ontology` accepts them and rejects a briefing type left out of the fixture
- **Files:** `config/ontology.php`, `app/Graph/Ontology.php`, `app/Graph/UnknownOntologyType.php`, `tests/Feature/Graph/OntologyTest.php`, `tests/Fixtures/ontology.php`

### Phase 2: Read-only Cypher console
- **Goal:** Global admins explore the graph without any way to change it (ADR-012).
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** none
- **PRD criteria:** #14
- **Specs:**
  - [x] `ReadOnlyCypher::run()` returns the rows of a read query against the test Neo4j, cut off at the row limit (default 200) with a flag that rows were cut
  - [x] `ReadOnlyCypher::run()` refuses `CREATE`, `MERGE`, `SET`, `DELETE` and a write procedure through Neo4j's read access mode with a `CypherRefused` error, and the graph is unchanged afterwards
  - [x] `/admin/graph` shows a query form and the result table to global admins; every other role, realm admins included, gets 403; a refused or invalid query shows the error message
  - [x] The navigation shows "Graph console" to global admins only
  - [x] The console result table prints booleans as `true` / `false` and null as `null` through one cell formatter (on `CypherResult` or a view helper); a GraphConsoleTest case for `RETURN true AS a, false AS b, null AS c` asserts all three appear
- **Files:** `app/Graph/ReadOnlyCypher.php`, `app/Graph/CypherRefused.php`, `app/Http/Controllers/Admin/GraphConsoleController.php`, `resources/views/admin/graph/`, `app/View/Composers/NavigationComposer.php`, `routes/web.php`, `resources/scss/_admin.scss`, `tests/Feature/Graph/ReadOnlyCypherTest.php`, `tests/Feature/Admin/GraphConsoleTest.php`

### Phase 3: Graph schema
- **Goal:** Constraints and indexes follow the ontology and are applied by `make migrate`.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** Phase 1
- **Specs:**
  - [x] `GraphSchema::apply()` creates a uniqueness constraint on `id` and an index on `realm_id` for every ontology label, and the fulltext index `entity_names` over `name`, `title` and `aliases` of the non-Note labels; running it twice changes nothing and raises no error
  - [x] A label added to the ontology fixture gets its constraint and index on the next `apply()`
  - [x] `ithildin:graph-schema` runs `apply()` and prints what it created; `make migrate` runs it after the migrations, and `CLAUDE.md` and `docs/operations/` mention it
- **Files:** `app/Graph/GraphSchema.php`, `app/Console/Commands/GraphSchemaCommand.php`, `Makefile`, `CLAUDE.md`, `docs/operations/setup.md`, `tests/Feature/Graph/GraphSchemaTest.php`

### Phase 4: The single graph write path
- **Goal:** One service writes every node and edge, with provenance, inside one realm.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 1
- **PRD criteria:** #1, #2, #3, #4
- **Specs:**
  - [x] `GraphWriter::write()` MERGEs nodes on `id` with `realm_id` and their ontology properties, and CREATEs edges carrying `realm_id`, the source reference, `import_batch_id` (imports), `author_id`, `visibility`, `origin`, `status`, `confidence` and `valid_from`, in one transaction
  - [x] An unknown label, property or relationship type (from the fixture ontology too) is refused with `UnknownOntologyType` naming it, and nothing of the write is stored
  - [x] A synonym relationship type is stored as its canonical type
  - [x] A `Provenance` without a source reference, or with both `source_note_id` and `import_row_id`, cannot be built; a write whose edge has an endpoint in another realm (an existing node) is refused with `GraphWriteRefused`, and nothing is stored
  - [x] A new node that no edge of the same write connects is refused with `GraphWriteRefused`
  - [x] A note-sourced write adds `MENTIONED_IN` from every node it touches to the `Note` node, with the same provenance; an import write sets `created_by_batch` on the nodes it creates and leaves existing nodes' `created_by_batch` alone
  - [x] Writing the same node id again updates its properties without duplicating it
  - [x] Make the full suite green after merging Phase 4: `NoteQueryAudit` lists `app/Graph/GraphWriter.php` as a known write path (it matches `Note` nodes only to write `MENTIONED_IN`), so `NoteQueryAuditTest` passes; the audit still flags a read of `Note` nodes in any other new file
- **Files:** `app/Graph/GraphWriter.php`, `app/Graph/GraphWrite.php`, `app/Graph/NodeWrite.php`, `app/Graph/EdgeWrite.php`, `app/Graph/Provenance.php`, `app/Graph/GraphWriteRefused.php`, `tests/Feature/Graph/GraphWriterTest.php`

### Phase 5: Import files, mapping and presets
- **Goal:** An upload becomes a batch with rows, a validated mapping and reusable presets.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** Phase 1
- **PRD criteria:** #7, #8, constraint on existing data
- **Specs:**
  - [x] `phpoffice/phpspreadsheet` is required; `ImportFileReader` returns the sheet names, headers and the first 10 rows of a CSV (BOM, comma or semicolon delimiter, quoted newlines) and of an XLSX sheet, and iterates all rows of one sheet
  - [x] Migrations create `import_presets` (realm, name unique per realm, mapping JSON, creator), `import_batches` (realm, uploader, preset, original file name, stored path, sheet, visibility, status, counts JSON, processed and total rows, error) and `import_rows` (batch, row number, `row_hash`, nullable `external_id`, data JSON, nullable proposal and decision JSON, status) with models; existing tables are unchanged
  - [x] `ImportBatches::upload(User, Realm, UploadedFile, visibility, ?sheet)` checks `RealmAccess::mayWrite`, refuses empty, header-only, unsupported or over-20 MB files, stores the file on the `local` disk and creates the batch in status `uploaded` with its rows and their hashes; only the picked sheet's rows are stored
  - [x] `ImportMapping` maps columns to `label.property` or `label.external_ids.<source>`, row edges between mapped labels, constant edges to fixed named nodes, and check-by-hand labels; it validates against `Ontology` (synonyms canonicalised, unknown types rejected naming them, every mapped label connected by an edge)
  - [x] `ImportPresets::save(User, Realm, name, ImportMapping)` stores a preset; applying it to a second upload of the same columns gives the same mapping; a preset whose columns are missing from the file is refused naming the columns
  - [x] The Discogs fixture `tests/Fixtures/imports/discogs-collection.csv` (Discogs export columns, 40 rows, two different artists named "Nova", one row without a title) and a two-sheet XLSX fixture exist
  - [x] Make the full suite green after merging Phase 5: `import_rows` gets a non-null `realm_id` foreign key (cascade on realm delete, filled from its batch) so `SchemaRealmColumnTest`, `NoteModelTest`, `ProviderSchemaTest` and `EvalStorageTest` pass; the unreleased import tables migration may be changed since it exists only on this feature branch
- **Files:** `composer.json`, `composer.lock`, `database/migrations/2026_12_05_700000_create_import_tables.php`, `database/factories/`, `app/Models/ImportBatch.php`, `app/Models/ImportRow.php`, `app/Models/ImportPreset.php`, `app/Imports/ImportFileReader.php`, `app/Imports/ImportBatches.php`, `app/Imports/ImportMapping.php`, `app/Imports/ImportPresets.php`, `app/Imports/ImportBatchStatus.php`, `app/Imports/ImportRowStatus.php`, `tests/Feature/Imports/ImportFileReaderTest.php`, `tests/Feature/Imports/ImportUploadTest.php`, `tests/Feature/Imports/ImportMappingTest.php`, `tests/Feature/Imports/ImportPresetTest.php`, `tests/Fixtures/imports/`, `docker/app/Dockerfile`

### Phase 6: Graph permission filter
- **Goal:** Graph reads apply realm, role and edge visibility in Cypher.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 4
- **PRD criteria:** #6
- **Specs:**
  - [x] `PermissionFilter::cypher()` applied to a relationship alias returns exactly the allowed edges in a table-driven test reusing the role matrix dataset: every role against edges of own shared, own private, others' shared, others' private and other-realm sources
  - [x] `PermissionFilter::visibleNode()` returns a node only when it is in the realm and at least one of its edges passes the edge condition; a node reached only through a private note's edges is invisible to other non-admin members and visible to its author and the admins
  - [x] A two-hop path query composed with both conditions returns no path through an invisible edge and nothing from another realm
- **Files:** `app/Permissions/PermissionFilter.php`, `tests/Feature/Permissions/GraphPermissionFilterTest.php`, `tests/Datasets/RoleMatrix.php`

### Phase 7: Manual entry
- **Goal:** People and facts are entered by hand as rebuildable manual notes.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** Phase 4
- **PRD criteria:** #5 (entry part), #3
- **Specs:**
  - [x] `NoteOrigin` gains `Manual`; `NoteCapture::capture()` takes an optional origin (default `Capture`) and stores it; existing capture behaviour is unchanged
  - [x] A migration creates `note_facts` (note, realm, payload JSON, `created_at`) with a `NoteFact` model
  - [x] `ManualEntry::addPerson(User, Realm, name, aliases, ?birthYear, visibility)` refuses readers, captures a manual note "{name} is a person.", stores the fact and writes a `Person` node with `MENTIONED_IN` to the note through `GraphWriter`
  - [x] `ManualEntry::addFact(User, Realm, subject, relationship type, object, visibility)` (subject and object are existing node ids or a new label and name) captures a readable manual note ("Bas is the parent of Anna."), stores the fact and writes the edge with `source_note_id`; synonyms are canonicalised and an unknown type or a pair the ontology does not allow is refused before any note is stored
  - [x] Make the full suite green after merging Phase 7: `NoteQueryAudit` lists `app/Models/NoteFact.php` with the other model files that define note relations, so `NoteQueryAuditTest` passes; the audit still flags a note query in any other new file
- **Files:** `app/Notes/NoteOrigin.php`, `app/Notes/NoteCapture.php`, `database/migrations/2026_12_05_700001_create_note_facts_table.php`, `app/Models/NoteFact.php`, `app/Graph/ManualEntry.php`, `tests/Feature/Graph/ManualEntryTest.php`, `tests/Feature/Notes/NoteCaptureTest.php`, `app/Graph/GraphWriter.php`, `tests/Feature/Graph/GraphWriterTest.php`

### Phase 8: Proposals and entity matching
- **Goal:** Rows become deterministic proposals matched to existing nodes, as a queued job with progress.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 3, 4, 5
- **PRD criteria:** #9, #10, #11, #13 (proposal part)
- **Specs:**
  - [x] `ImportProposer` turns each row into a proposal of nodes and edges from the mapping; node ids are derived deterministically (uuid v5 from realm, label and normalised identity), so the same file in two empty realms gives identical proposals apart from the realm
  - [x] `EntityMatcher` matches a mapped entity to an existing node of the realm by external ID first, then by normalised name or alias; one candidate is `matched`, none is `new`, two or more, or a same-name node with a different external ID, is a `conflict` listing the candidates
  - [x] The same entity in several rows of one file becomes one proposed node
  - [x] A row whose external ID, or else row hash, belongs to an approved, not undone row of the same realm is `duplicate`; a row missing a mapped identifying value is `skipped` with a reason
  - [x] `ProposeImportBatch` (queued) processes the rows, updates processed rows as it goes, stores counts of new, matched, conflicting, duplicate and skipped items, and leaves the batch in `review`; a failure marks it `failed` with the error
  - [x] The Discogs fixture gives the expected summary, with the two "Nova" artists as a conflict when both exist in the realm
  - [x] Make the full suite green after merging Phase 8: `make test` no longer dies with "Allowed memory size of 134217728 bytes exhausted" (last seen in `ProposeImportBatchTest`, via `FileinfoMimeTypeGuesser` on a fixture); find what accumulates across tests (for example PhpSpreadsheet spreadsheets not released with `disconnectWorksheets()`, large generated fixtures kept in memory, or fixture files read whole) and fix that at the source; raise the test memory limit only if a measured per-test need remains, and record why
  - [x] `ImportProposer` joins a name-only entity onto the one in-batch entity of the same label and normalised name that has external ids, independent of row order, through a chunked pre-pass indexing "Label|name" to the distinct external-id entities; with none it keeps its name identity; with two or more it is a `conflict` whose candidates are those in-batch entities (`in_batch: true`) and whose derived id is its name identity; constant ends follow the same rule; tests cover both row orders, the conflict and two empty realms (Oracle decision 4)
  - [x] `ProposeImportBatch` claims the batch with one conditional update from `uploaded`, `review` or `failed` to `proposing` (resetting error, counts and processed rows) and does nothing when no row was claimed; `proposing` is no longer proposable; a batch already in `proposing` is left untouched (amends decision 74)
- **Files:** `app/Imports/ImportProposer.php`, `app/Imports/EntityMatcher.php`, `app/Imports/NameNormaliser.php`, `app/Imports/ProposeImportBatch.php`, `app/Imports/ImportSummary.php`, `tests/Feature/Imports/ImportProposerTest.php`, `tests/Feature/Imports/EntityMatcherTest.php`, `tests/Feature/Imports/ProposeImportBatchTest.php`

### Phase 9: Batch decisions, write and undo
- **Goal:** A reviewed batch is written through the write path in one go, and can be undone.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 8
- **PRD criteria:** #10, #11, #12, #13
- **Specs:**
  - [x] `ImportReview::decide(User, ImportBatch, item, decision)` records "pick one" (a candidate id) or "keep both" for a conflict and "accept" or "reject" for a new entity of a check-by-hand label; only realm admins and global admins may decide, approve and undo
  - [x] `ImportReview::approve()` refuses while conflicts are undecided or the batch is not in `review`, then queues `WriteImportBatch`
  - [x] `WriteImportBatch` writes every row's proposal (with decisions applied) through `GraphWriter` with `import_row_id` and `import_batch_id` in one transaction, marks the batch `done` and its rows `approved`; when the write fails nothing is in the graph and the batch is `failed` and can be approved again
  - [x] Re-importing the Discogs fixture after approval adds nothing; the fixture plus 3 new rows adds exactly those rows' nodes and edges
  - [x] `ImportUndo::undo(User, ImportBatch)` deletes the batch's edges and then the nodes with `created_by_batch` = this batch that have no edges left, marks the batch `undone` (refused unless the batch is `done`); a node the batch created that later gained an edge from another batch or a manual note stays, and nothing of other batches changes
  - [x] A 5,000-row generated fixture is proposed and written through the queued jobs with processed rows reaching the total
  - [x] Make the full suite green after merging Phase 9: `make test` no longer dies with memory exhaustion in `LargeImportTest` (PhpSpreadsheet holds the whole 5,000-row sheet in memory); `ImportFileReader` streams CSV rows with native `fgetcsv` (BOM, comma or semicolon, quoted newlines, repeated headers as before) and reads XLSX rows in chunks with a read filter, releasing each chunk; the existing reader tests stay green and `LargeImportTest` passes within the default 128 MB test memory limit
  - [x] The order-dependent `NoteListTest` failure ("it shows Embedding for a note...", the status order on `/notes` and `/`) gets a reproducing test and a fix at its cause, so it passes in every suite order
  - [x] The orphan sweep: after deleting a batch's edges, every edgeless node of the batch's realm whose `created_by_batch` is the removed batch or a batch of that realm that is `undone` or `failed` is deleted; the chain A creates N, B adds edges, undo A, undo B removes N; a manual note or a done batch still holding N keeps it; other realms are untouched (Oracle decision 7 B)
  - [x] `ImportGraphRemoval::remove(ImportBatch)` holds the edge deletion and the orphan sweep in one Neo4j transaction and is used by `ImportUndo`; `WriteImportBatch` calls it before `writeAll` and in `failed()` (after marking the batch failed, errors reported); when the PostgreSQL step fails after Neo4j committed, the batch is `failed` with none of its edges in the graph, and a re-approval writes every edge exactly once (Oracle decision 7 A)
  - [x] Pin the wave 4 review fixes with tests that fail when the fix is stashed: re-propose clears decisions and refuses a stale pick; an XLSX with an empty chunk yields all later rows; a tab-delimited CSV reads its columns; an imported person shows on the People screen while one visible only through another user's private note or another realm does not; a relation the ontology does not allow returns a form error, not a 500
- **Files:** `app/Imports/ImportReview.php`, `app/Imports/WriteImportBatch.php`, `app/Imports/ImportUndo.php`, `tests/Feature/Imports/ImportReviewTest.php`, `tests/Feature/Imports/WriteImportBatchTest.php`, `tests/Feature/Imports/ImportUndoTest.php`, `tests/Feature/Imports/ImportIdempotencyTest.php`, `tests/Feature/Imports/LargeImportTest.php`, `app/Graph/GraphWriter.php`, `tests/Feature/Graph/GraphWriterTest.php`, `compose.yaml`, `docker/app/php-test.ini`, `app/Imports/ImportGraphRemoval.php`, `tests/Feature/Imports/ImportGraphRemovalTest.php`

### Phase 10: People and facts screen
- **Goal:** Contributors add people and facts by hand in the active realm.
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** Phase 6, 7
- **PRD criteria:** #5 (entry part), #6
- **Specs:**
  - [x] `/graph/people` lists the people of the active realm the user may see (through `visibleNode()`), with their visible relations, newest first
  - [x] The add-person form (name, aliases, birth year, visibility) and the add-relation form (person, `PARENT_OF` / `PARTNER_OF` / `SIBLING_OF`, person or new name, visibility) post through `ManualEntry`, flash a status and show validation errors with kept values; readers see no forms and get 403 on posting
  - [x] A generic add-fact form offers the ontology's labels and relationship types (allowed pairs only) for other core facts
  - [x] The navigation shows "People and facts" to every member
  - [x] Make the full suite green after merging Phase 10: `PeopleDirectory` no longer trips `NoteQueryAudit`: either its Cypher stops naming `Note` nodes (people and relations are read through ontology labels and `visibleNode()` only), or, if it must match `Note`, it is allowlisted with `NoteSearch.php` as a read that applies `PermissionFilter`; the audit still flags other new files
  - [x] The three forms on `/graph/people` validate into their own error bags (`addPerson`, `addRelation`, `addFact`) and read only their own bag for errors and old values; a failing fact post with an invalid `type` shows its error under the fact form only and leaves the relation form's selects untouched
  - [x] Every field with an error gets `aria-invalid="true"` and `aria-describedby` naming its error paragraph's id, as on the Users screen; after a failed person post without a name, `#person-name` carries both
  - [x] The add-fact form offers for subject and object a select of the visible people ("A new one" first, default); a chosen person is passed by id to `ManualEntry::addFact` and kind and name are then optional; an id that is not a visible Person gives a form error; adding LIKES with an existing person creates no second Person node
  - [x] The add-relation form refuses a relation from a person to themselves (`different:person_id` on `other_person_id`) with a validation error and writes no note or edge
- **Files:** `app/Http/Controllers/Graph/`, `app/Graph/PeopleDirectory.php`, `resources/views/graph/`, `resources/scss/_graph.scss`, `resources/scss/app.scss`, `routes/web.php`, `app/View/Composers/NavigationComposer.php`, `tests/Feature/Graph/PeopleScreenTest.php`

### Phase 11: Rebuild the graph
- **Goal:** The realm's graph is rebuilt from notes and import rows.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** Phase 7, 9
- **PRD criteria:** #5
- **Specs:**
  - [x] `GraphRebuilder::rebuild(Realm)` deletes the realm's ontology nodes and edges (not `Note`/`NoteChunk`, nothing of other realms) and replays `note_facts` and approved, not undone import rows with their decisions through `GraphWriter` in creation order
  - [x] After manual entries and an approved import, a rebuild leaves the same nodes (ids, labels, properties) and edges (type, endpoints, provenance) as before
  - [x] `ithildin:rebuild-graph {realm}` runs it (all realms without an argument) and prints the counts; `make rebuild-graph` (`REALM=` optional) exists and is documented in `CLAUDE.md` and `docs/operations/`
  - [x] Make the full suite green after merging Phase 11: `NoteQueryAudit` lists `app/Graph/GraphRebuilder.php` as a known write path (it reads note facts and their notes only to replay them through `GraphWriter`), so `NoteQueryAuditTest` passes; other new files are still flagged
  - [x] A picked graph candidate becomes a create-only node write: `NodeWrite` gains `createOnly` (default false); `GraphWriter` writes it with MERGE ON CREATE SET only (realm, `created_by_batch`, properties) and never overwrites an existing node; `ImportRowWrites::forRow()` adds it for picks on non-in-batch candidates; batch A creates X, batch B picks X, A is undone, a rebuild succeeds with X recreated from the candidate data and B's edge; a live pick of an edited existing node leaves its properties unchanged; undo of B after the rebuild removes the recreated X (ADR-014)
- **Files:** `app/Graph/GraphRebuilder.php`, `app/Console/Commands/RebuildGraphCommand.php`, `Makefile`, `CLAUDE.md`, `docs/operations/models-and-eval.md`, `tests/Feature/Graph/GraphRebuilderTest.php`, `app/Graph/NodeWrite.php`, `app/Graph/GraphWriter.php`, `app/Imports/ImportRowWrites.php`, `tests/Feature/Graph/GraphWriterTest.php`, `tests/Feature/Imports/WriteImportBatchTest.php`

### Phase 12: Import screens
- **Goal:** The Import screen as designed: upload, sheet, mapping, presets, progress, review, approve, undo.
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** Phase 9
- **PRD criteria:** #7, #8, #10, #13
- **Specs:**
  - [x] `/imports` lists the active realm's batches (file, preset, status, counts, date) and offers the upload form (file, visibility); an XLSX with several sheets asks for the sheet before the batch is created; readers see no form and get 403
  - [x] The batch page shows headers and the first rows, the mapping form (column → label.property or external id, row edges, constant edges, check-by-hand labels, all choices from the ontology) and a preset picker; saving a preset and applying it to a second upload fills the mapping without remapping
  - [x] Starting proposals queues the job; while it runs the page shows processed and total rows, refreshed by a TypeScript module polling `GET /imports/{batch}/progress` (JSON) until the status leaves `proposing` or `writing`
  - [x] The review page shows the summary counts, the conflicts with their candidates ("pick one" / "keep both") and the new entities of check-by-hand labels ("accept" / "reject"), and an Approve button that is disabled until every conflict is decided; realm admins and global admins approve and undo, others see the summary only
  - [x] A done batch offers Undo through a confirmation page; status flashes after every action
  - [x] The navigation shows "Import" to contributors and up
  - [x] A new forward migration adds `proposal_run` (unsigned integer, default 0) to `import_batches`; `ProposeImportBatch`'s claim increments it in the same conditional update; the progress JSON returns it and the page renders it as `data-run`; `ImportProgress` leaves its awaiting-start state when a poll returns a different `proposal_run` or status, then reloads once the status is not running; Vitest: same status with a higher run reloads, same status and run keeps polling; Pest: a claim increments the run, a refused claim does not
  - [ ] While a workbook waits for its sheet, `/imports` also shows the upload form; posting a new file creates its batch and removes the pending workbook from `imports/pending/`
  - [ ] On the review page "Pick one" buttons name their candidate (with aliases or external ids to tell same-name candidates apart), Accept/Reject buttons name their item, and a decided pick shows which candidate was picked
  - [ ] A new forward migration adds a nullable JSON `mapping` to `import_batches`; proposing saves the validated mapping on the batch, and the batch page falls back to it before the preset, so a batch back in review or failed shows the mapping it was proposed with; a preset applied after the last proposal still wins
- **Files:** `app/Http/Controllers/Imports/`, `resources/views/imports/`, `resources/ts/imports/`, `resources/ts/app.ts`, `resources/scss/_imports.scss`, `resources/scss/app.scss`, `routes/web.php`, `app/View/Composers/NavigationComposer.php`, `tests/Feature/Imports/ImportScreensTest.php`, `tests/js/imports/`, `database/migrations/2026_12_05_700002_add_proposal_run_to_import_batches.php`, `app/Imports/ProposeImportBatch.php`, `app/Models/ImportBatch.php`, `database/migrations/2026_12_05_700003_add_mapping_to_import_batches.php`

### Phase 13: Eval fixtures for the graph
- **Goal:** Collection, Path and Shared taste questions have graph fixtures in the Eval realm.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** Phase 7, 9
- **PRD criteria:** #15
- **Specs:**
  - [x] `evals/fixtures/graph/` holds a Discogs-style CSV with a preset mapping and a manual facts JSON (people, relations, likes) that support the existing collection, path and shared taste questions
  - [x] `EvalFixtureLoader` loads the graph fixtures into the Eval realm through `ManualEntry` and the import pipeline (auto-approved, no conflicts), idempotently on a second run
  - [x] Questions of those three types gain `expected_nodes` (label and name); `ithildin:eval-report` shows the per-type results next to the baseline run as before
  - [x] `EvalRunner::run()` loads the note fixtures, runs both model checks, then loads the graph fixtures (`loadGraph`) and embeds missing notes (including the manual notes) before the questions; an eval run leaves the expected nodes in the Eval realm, a second run adds no duplicates, and a misconfigured run still makes no embedding call and no graph write
- **Files:** `evals/`, `app/Eval/`, `tests/Feature/Eval/EvalGraphFixtureTest.php`, `app/Eval/EvalRunner.php`, `tests/Feature/Eval/EvalCommandTest.php`

## Parallelization

**Strategy:** Parallel waves
**Execution method:** Subagents
**Ralph mode:** true

- Wave 1: Phase 1 (ontology) and Phase 2 (console): no shared files.
- Wave 2: Phases 3, 4 and 5 all build on the ontology only; their files are disjoint (each its own migration file and test files).
- Wave 3: Phases 6 and 7 build on the write path; Phase 8 needs 3, 4 and 5.
- Wave 4: Phases 9 and 10.
- Wave 5: Phases 11, 12 and 13. Phases that share `routes/web.php`, `NavigationComposer.php`, `Makefile` or `CLAUDE.md` are taken out of a wave by the overlap check and run after it.

## Review

**Review strategy:** per-phase

The write path and the permission filter are data-integrity and security boundaries that every later phase builds on; mistakes there compound.

## Out of Scope

- LLM extraction, the note review screen and Word import (PRD-005).
- Embedding-based candidate lookup, merges and temporal closing (PRD-006).
- Enrichment (PRD-008) and live API syncs.
- Answering graph questions in Ask (PRD-007 adds the agent tools).

## Open Questions

- None blocking. ADR-012 replaces the read-only Browser user; flag for the user's morning review.

## Decisions during execution

| # | Phase | Question | Decision | Why; rejected alternative | Class | By | ADR |
|---|-------|----------|----------|---------------------------|-------|----|-----|
| 1 | plan | Neo4j Community has no read-only users (no RBAC), so PRD-004 #14 cannot be met as written | A read-only Cypher console for global admins in the app (READ access mode, row limit); the Neo4j Browser stays bound to localhost | Writes are refused by a plan gate and a rolled-back transaction ([ADR-013](../adrs/ADR-013-read-only-cypher-by-plan-gate-and-rollback.md)); reused by `run_cypher` later; rejected: Enterprise (licence), a read-only database (blocks the app), exposing the Browser with the admin user (writes possible) | deviation | Plan | [ADR-012](../adrs/ADR-012-read-only-cypher-console-instead-of-a-read-only-browser-user.md) |
| 2 | 1 | The 18th relationship type | `SAME_AS` (briefing realm linking) | the briefing lists 17 types plus MENTIONED_IN; the plan says 18 | detail | Builder | |
| 3 | 1 | Endpoint rules per type | chosen sensibly in config (e.g. LIKES: Person to most entity labels; MADE: Artist/Person to Work) | the briefing gives no endpoints; easy to adjust in the config | detail | Builder | |
| 4 | 1 | Naming property of `Note` | `text` | keeps `namingProperty()` always a string | detail | Builder | |
| 5 | 1 | Extra methods | `Ontology::properties($label)` | needed by `assertProperties` | detail | Builder | |
| 6 | 1 | Label properties | `aliases` added to every entity label except Note | the plan's fulltext index covers `aliases` | detail | Builder | |
| 7 | 1 | Property allow-list excludes system properties (`id`, `realm_id`) | the writer sets them itself (phase 4) |  | detail | Builder | |
| 8 | 2 | Standalone Neo4j Community ignores READ access mode, and laudis computes the query type client-side; how does the console refuse writes? | `EXPLAIN` plan gate (procedure allow-list constant, refuse `LoadCSV`; refuse every `ProcedureCall` if the name is not exposed) plus an explicit transaction that is always rolled back, refusing when any counter shows an update; tests use real writes and `apoc.periodic.iterate` | Server-side guarantees; rejected: EXPLAIN plus `getQueryType()` (always `r`), PHP keyword scan (bypassable) | deviation | Oracle | [ADR-013](../adrs/ADR-013-read-only-cypher-by-plan-gate-and-rollback.md) |
| 9 | 2 | Nav item | added in resources/views/layouts/partials/navigation.blade.php next to the Realms item (same is_global_admin check) instead of NavigationComposer | the Realms item already works this way; the composer only feeds mayManageMembers | detail | Builder | |
| 10 | 2 | Route shape | GET /admin/graph (admin.graph.show) and POST /admin/graph (admin.graph.run) | plain form post, no JS | detail | Builder | |
| 11 | 2 | Result type | CypherResult value object (columns, rows, truncated) | carries the truncation flag | detail | Builder | |
| 12 | 2 | Extra tests | allow-listed procedure (db.labels) passes; LOAD CSV refused | cover the gate both ways | detail | Builder | |
| 13 | 2 | Phase check: booleans and null are unreadable in the console table | One cell formatter printing true, false and null | Blade echoes true as 1 and false/null as empty; rejected: leaving it | detail | Oracle | |
| 14 | 5 | PhpSpreadsheet requires `ext-gd`, which the app image lacks | Add `gd` to `install-php-extensions` in `docker/app/Dockerfile` (added to Phase 5 Files), build with `make build` only (no recreate), then require the package without platform overrides | The image is the deployment artifact; rejected: a `config.platform` override or `--ignore-platform-req` (platform lie, fatal on drawings) | scope | Oracle | |
| 15 | 3 | names | constraints {Label}_id_unique, indexes {Label}_realm_id | deterministic names allow idempotence checks | detail | Builder | |
| 16 | 3 | apply() return | list of created names, empty when nothing changed | lets the command print it | detail | Builder | |
| 17 | 3 | test isolation | the test drops all constraints and indexes of the shared neo4j-test before and after each test | needed for a clean schema; may interfere with other lanes running schema-dependent tests at the same time | detail | Builder | |
| 18 | 3 | commit trailers | none added | the user's global CLAUDE.md forbids AI attribution | detail | Builder | |
| 19 | 5 | ext-gd missing | Oracle answer-1: added gd to docker/app/Dockerfile (own commit), built the image with make build, composer require without override | image is the deployment artifact | detail | Builder | |
| 20 | 5 | Mapping array shape | {columns: {Column: "Label.property" | "Label.external_ids.source"}, edges: [{type, from, to}], constants: [{type, from, to}] where an end is a mapped label or {label, name}, check_labels: [label]} / plan is silent | detail | Builder | |
| 21 | 5 | Every mapped label must map its naming property | validation error otherwise | rows are matched and skipped by it | detail | Builder | |
| 22 | 5 | ImportPresets::save replaces a preset of the same name in the realm (updateOrCreate); apply(ImportPreset, ImportBatch) links the preset and returns the mapping, refuses another realm's preset |  |  | detail | Builder | |
| 23 | 5 | Row hash = sha256 of the JSON of the row values in column order; row_number = sheet row number (header is row 1) |  |  | detail | Builder | |
| 24 | 5 | CSV cells are read as strings (StringValueBinder) so leading zeros survive; XLSX numbers are cast to strings |  |  | detail | Builder | |
| 25 | 5 | Statuses: batch uploaded/proposing/review/writing/done/failed/undone; row pending/proposed/duplicate/skipped/written/undone |  |  | detail | Builder | |
| 26 | 5 | Extra files: ImportFileReader tests use temp files for BOM/semicolon cases; InvalidImportMapping exception class added |  |  | detail | Builder | |
| 27 | 5 | Full suite red after merging Phase 5: the realm-column audit flags `import_rows` without `realm_id` | Add a non-null `realm_id` FK to `import_rows` | Every realm-scoped table carries realm_id (architecture invariant); rejected: putting import_rows on the global tables list | detail | Oracle | |
| 28 | 4 | EdgeWrite properties | EdgeWrite holds only type, from id and to id; no free edge properties | the ontology defines no edge properties, so free ones could not be validated; provenance is the only edge payload | detail | Builder | |
| 29 | 4 | Provenance shape | public constructor (authorId, NoteVisibility visibility, sourceNoteId, importRowId, importBatchId, origin = user, status = approved, confidence = 1.0, validFrom = now) that throws GraphWriteRefused | "cannot be built" enforced at construction; also refuses a row without batch, a batch on a note write, an origin other than user/enrichment, confidence outside 0..1 | detail | Builder | |
| 30 | 4 | GraphWrite realm | `realmId` int, not a Realm model | the writer only needs the id; callers already hold it | detail | Builder | |
| 31 | 4 | valid_from storage | native Neo4j `datetime` on edges | comparable and typed for PRD-006 temporal closing; ReadOnlyCypher already prints it | detail | Builder | |
| 32 | 4 | Map property values | refused with GraphWriteRefused naming the property (only scalars, null or lists of scalars) | Neo4j cannot store maps; the encoding of `external_ids` (a map in the mapping) is left to Phase 5/8, e.g. a list like `discogs:23755` or flattened keys. Flag for Phase 8's EntityMatcher | detail | Builder | |
| 33 | 4 | Existing node id with another label or realm | refused with GraphWriteRefused | a MERGE on label would otherwise create a second node with the same id | detail | Builder | |
| 34 | 4 | Note node for MENTIONED_IN | MERGEd on id, ON CREATE gets realm_id, author_id, visibility from the provenance; an existing Note node in another realm refuses the write | the embedding job may not have written the note yet; NoteGraphWriter MERGEs the same node later. The note's existence in PostgreSQL is not checked (same for import rows, whose table is Phase 5) | detail | Builder | |
| 35 | 4 | MENTIONED_IN uniqueness | MERGE per (node, note) on source_note_id, ON CREATE sets the provenance | a second write from the same note does not duplicate mentions; fact edges are always CREATEd | detail | Builder | |
| 36 | 4 | MENTIONED_IN validation | checked against the ontology (entity label to Note) before any statement runs | the ontology stays the only definition | detail | Builder | |
| 37 | 4 | Existing node updated without edge | allowed (only new nodes must be connected) | needed for "writing the same node id again updates its properties" | detail | Builder | |
| 38 | 4 | Edge endpoint MATCH | label-less `MATCH (a {id, realm_id})` and a label-less existing-node lookup | simple; once Phase 3's per-label constraints exist a per-label lookup could be faster if needed | detail | Builder | |
| 39 | 4 | Pint | not run as a gate | existing app/Graph files fail `pint --test` too; matched the project's current style | detail | Builder | |
| 40 | 4 | Shared neo4j-test | lanes share the neo4j-test container; RefreshesGraph wipes it per test | no flake seen in this lane, but parallel lanes can interfere | detail | Builder | |
| 41 | 4 | Full suite red after merging Phase 4: the note query audit flags `GraphWriter` | Add `GraphWriter` to the audit's write-path allowlist | It is the single graph write path, not a read; rejected: moving the MENTIONED_IN match elsewhere | detail | Oracle | |
| 42 | 4 | How to prove the GraphWriter allowlist entry is exact | Fixtures `Graph/GraphWriter.php` and `Graph/NoteNodeReader.php` under tests/Fixtures/NoteQueryAudit; with the default allowlist the writer is skipped and the `:Note` reader is still reported | catches allowlisting the whole `Graph/` directory instead of the one file | detail | Builder | |
| 43 | 6 | Spec 1 red step | cypher() already worked on relationship aliases unchanged (as the plan predicted), so the test passed on first run; kept as a characterization test and only widened the docblock | the edge properties match the chunk properties; the admin rows prove the test is not vacuous | detail | Builder | |
| 44 | 6 | visibleNode() inner edge alias | `{nodeAlias}_permission_edge`, undirected `(n)-[e]-()` over every relationship type, MENTIONED_IN included | MENTIONED_IN carries the same provenance as the fact edges, so it never widens visibility | detail | Builder | |
| 45 | 6 | visibleNode() parameters | reuses cypher()'s parameter names (permission_realm_id, permission_user_id, permission_shared), so several conditions merge with array_merge without collisions | the values are identical for one user and realm | detail | Builder | |
| 46 | 6 | visibleNode() for a non-member | `(false)` with no parameters, same as cypher() | avoids an unbound $permission_realm_id | detail | Builder | |
| 47 | 6 | Alias validation | extracted a private assertAlias() shared by cypher() and visibleNode() | DRY; visibleNode refuses a non-identifier alias with InvalidArgumentException | detail | Builder | |
| 48 | 6 | tests/Datasets/RoleMatrix.php | left unchanged; the existing roleMatrixScene()/roleMatrixKinds() were enough, with graph-writing helpers in the test file | no new dataset needed | detail | Builder | |
| 49 | 6 | Spec 3 red step | passed on first run because it only composes specs 1 and 2; without the conditions it would return the private and other-realm paths | a composition test, not new behaviour | detail | Builder | |
| 50 | 7 | `GraphWriter` refuses a lone new node in a note-sourced write, so `addPerson` cannot write a Person | A note-sourced write counts as connecting every node (MENTIONED_IN follows, Note node MERGEd); only import-sourced writes need an edge per new node; `GraphWriter.php` and its test join Phase 7's Files | The no-orphan invariant still holds; rejected: an explicit MENTIONED_IN EdgeWrite from ManualEntry (fails without the Note node, duplicates writer logic) | scope | Oracle | |
| 51 | 7 | Return type | addPerson and addFact return the NoteFact (payload holds node ids, edges, note id) | one consistent result that rebuild can replay | detail | Builder | |
| 52 | 7 | Fact payload | {nodes: [{label,id,properties}] new nodes only, edges: [{type canonical, from, to}]} | Phase 11 replays it through GraphWriter with the note's provenance | detail | Builder | |
| 53 | 7 | Fact ends | string = existing node id in the realm (looked up in Neo4j), array {label,name} = new node | plan silent | detail | Builder | |
| 54 | 7 | Sentence | PARENT_OF -> "is the parent of", PART_OF -> "is part of", others lowercased words ("likes") | readable text for search | detail | Builder | |
| 55 | 7 | Readers | RealmAccess::mayWrite checked first in ManualEntry, before any lookup |  | detail | Builder | |
| 56 | 7 | Not done on purpose | existing node ids are not checked against PermissionFilter visibility (Phase 6 runs in parallel); a writer may link to any node id of the realm, incl. a private one | flag for review once Phase 6 merges | detail | Builder | |
| 57 | 7 | Oracle scope change (live decision 3): GraphWriter::assertNewNodesConnected returns early for note-sourced writes, with a test; own commit |  |  | detail | Builder | |
| 58 | 7 | Full suite red after merging Phase 7: the audit flags the `NoteFact` model | Allowlist `Models/NoteFact.php` like `Models/Note.php` | Models define relations, they do not read notes for a screen or a model; rejected: dropping the relation | detail | Oracle | |
| 59 | 8 | Build order | NameNormaliser + EntityMatcher before ImportProposer (spec 2 before spec 1) | the proposer depends on the matcher | detail | Builder | |
| 60 | 8 | external_ids on nodes | stored as a list of "source:value" strings (e.g. discogs:100007); a matched node's proposal gets the union of its existing and the row's external ids | Neo4j cannot store maps (plan decision 32 flagged this for Phase 8); the union keeps `SET n += properties` in Phase 9 from dropping existing ids | detail | Builder | |
| 61 | 8 | Row external_id column | the first mapped external-id column with a value, in mapping order, as "source:value" | avoids collisions between sources; set by the proposer, as upload has no mapping yet | detail | Builder | |
| 62 | 8 | Node identity | the entity's first external id (sorted by source) "source:value", else "name:" + normalised naming value; key = "Label/identity"; id = uuid5(fixed namespace, "realm/Label/identity") | deterministic and realm-scoped, since node ids are unique graph-wide | detail | Builder | |
| 63 | 8 | Matched / conflict ids | matched → the existing node's id; conflict → the derived id (what "keep both" would create), with candidates listed | Phase 9 replaces it with the picked candidate on "pick one" | detail | Builder | |
| 64 | 8 | Proposal JSON | {nodes: [{key, label, id, properties, match: new/matched/conflict, candidates: [{id, name, aliases, external_ids}], check}], edges: [{type, from, to}]} (node ids); skipped → {reason: "Column Title (Work.title) is empty."}; duplicate → {duplicate_of: row id} | every row proposal is self-contained for WriteImportBatch and rebuild | detail | Builder | |
| 65 | 8 | check flag | true only for a new entity of a check-by-hand label | conflicts need a decision anyway | detail | Builder | |
| 66 | 8 | Identifying value | the naming-property column of every mapped label (plan decision 21) | matches mapping validation | detail | Builder | |
| 67 | 8 | "Approved, not undone" row | status `written` (decision 25 enum) in another batch of the same realm | the row enum has no `approved`; Phase 9's "marks rows approved" should use `written` | detail | Builder | |
| 68 | 8 | In-batch repeats | a later row with the same external id (or else hash) as an earlier proposed row of the same batch is `duplicate` too | avoids duplicate edges within one file | detail | Builder | |
| 69 | 8 | aliases column | split on ";" and trimmed | the plan is silent; Discogs has no alias column | detail | Builder | |
| 70 | 8 | Counts | {new, matched, conflict, duplicate, skipped}: new/matched/conflict count distinct proposed nodes (constants included), duplicate/skipped count rows; stored on batch.counts | "items" per the spec | detail | Builder | |
| 71 | 8 | Matcher loading | EntityMatcher reads all nodes of a label in the realm once per run (cached, `forget()` resets at the start of each propose) and compares normalised names in PHP | diacritic stripping is not possible in the fulltext index; fine for v1 sizes | detail | Builder | |
| 72 | 8 | Matching scope | against every node of the realm, not filtered by edge visibility | node identity is realm-level; filtering would duplicate nodes. Flag: a conflict listing can reveal a node reachable only through another member's private edges (irrelevant while v1 is single-user; revisit with Phase 6's visibleNode when the review screen shows candidates) | detail | Builder | |
| 73 | 8 | Job payload | ProposeImportBatch(int batchId, array mapping); the mapping array is validated when the job runs (an invalid one fails the batch) | import_batches has no mapping column; proposals carry everything later phases need | detail | Builder | |
| 74 | 8 | Job states | runs from uploaded/proposing/review/failed (resets error, counts, processed rows); leaves writing/done/undone batches untouched; tries = 1, failed() sets status failed + error | re-proposing a done batch would break idempotency | detail | Builder | |
| 75 | 8 | Progress | processed_rows updated after each chunk (ImportProposer $chunkSize, default 100) | tests set the chunk size through the container | detail | Builder | |
| 76 | 8 | Diacritics | intl Normalizer NFD + strip \p{Mn}, plus a small transliteration table (ð, þ, ø, æ, œ, ß, ł, đ, ı) | these letters do not decompose | detail | Builder | |
| 77 | 8 | New files in app/Imports beyond the Files list | EntityMatch (value object), MatchStatus (enum) | the matcher's result type | detail | Builder | |
| 78 | 8 | Pint | not run as a gate | same as plan decision 39; new files follow the existing style | detail | Builder | |
| 79 | 8 | Follow-up for Phase 9 | a matched node's properties come from the row and overwrite the node's on write (e.g. name casing) | decide in WriteImportBatch whether matched nodes are only linked | detail | Builder | |
| 80 | 8 | Full suite dies with PHP memory exhaustion (128 MB) after merging Phase 8 | Find and fix the accumulation at the source; a higher test memory limit only with a measured reason | A leak would hit queued imports in production too; rejected: raising the limit blindly | detail | Oracle | |
| 81 | 8 | Source of the memory accumulation | `ImportFileReader::grid()` releases the loaded spreadsheet with `disconnectWorksheets()` in a `finally`; covered by a test that reads the Discogs CSV 20 times and allows less than 1 MB growth | Measured per call: `ImportBatches::upload()` kept ~349 KB per CSV read alive (not freed by `gc_collect_cycles()`), 0.7 KB after the fix; the same leak would grow a long-running queue worker. `ImportFileReader.php` is outside Phase 8's Files list, but this spec names the fix | detail | Builder | |
| 82 | 8 | Test memory limit | stays at PHP's default 128 MB; not raised | No measured per-test need: after the fix the full suite peaks at 119.6 MB, of which 43 MB is Pest collecting 1086 tests and 29 MB the first app boot (compiled code, as `opcache.enable_cli` is off); the remaining growth is ~3 KB per test of framework overhead plus first-use class loading. Flag: only ~8 MB headroom; enabling `opcache.enable_cli` in the test container lowers the peak to 53.7 MB (measured), a follow-up for the Docker config, not done here | detail | Builder | |
| 83 | 8 | Review: one entity becomes two new nodes in a batch (empty vs filled external id), and concurrent propose jobs | Order-independent in-batch join with a pre-pass and in-batch conflicts; an atomic claim of the batch. Phase 9: pick one on an in_batch candidate copies that entity into the row; Phase 12: no re-propose while proposing | Edge case: one proposed node per entity per file; deterministic proposals; rejected: ShouldBeUnique (second mechanism, drops newer dispatches), joining only already-seen entities (order dependent) | detail | Oracle | |
| 84 | 8 | In-batch join details | the pre-pass reads every row of the batch (all statuses, skipped rows included) and keeps per external identity the first seen name and aliases; in-batch candidates are sorted by external identity; a candidate's id is the graph node it matches by `EntityMatcher`, else its derived id; an in-batch conflict has `check: false` (decision 65) and lists only the in-batch entities, not graph candidates | follows Oracle decision 83 literally; sorting keeps proposals deterministic regardless of row order | detail | Builder | |
| 85 | 8 | Claim details | `ProposeImportBatch::claim()` is one `UPDATE ... WHERE id = ? AND status IN (uploaded, review, failed)` that sets proposing and resets error, counts and processed rows; zero affected rows (not proposable, or a missing batch) returns without proposing or failing; the final move to review stays unconditional | the atomicity itself is not unit-tested (two concurrent workers cannot be reproduced in one process); the test pins the observable guarantee, a batch already in proposing keeps its status, counts and processed rows and gets no proposals. A missing batch no longer fails the job through `findOrFail` before the claim | detail | Builder | |
| 86 | 10 | "Newest first" ordering | by the earliest visible MENTIONED_IN valid_from, since nodes carry no created_at | avoids a schema change | detail | Builder | |
| 87 | 10 | Allowed pairs for the fact form | probed through Ontology::assertRelationship in PeopleController, MENTIONED_IN and SAME_AS excluded | Ontology stays the only config reader and is untouched | detail | Builder | |
| 88 | 10 | NavigationComposer not changed | the nav item needs no extra data | the spec only needs an item for every member | detail | Builder | |
| 89 | 10 | Readers get 403 before validation via the ResolvesWritableRealm trait | consistent 403 regardless of input | - | detail | Builder | |
| 90 | 10 | Generic fact form creates two new nodes by label and name (no existing-node pick) | keeps the form simple; entity resolution is a later phase | - | detail | Builder | |
| 91 | 10 | SCSS build not run in the worktree (no node_modules); plain SCSS added, @use 'graph' in app.scss |  |  | detail | Builder | |
| 92 | 10 | Commits carry no Co-Authored-By trailer | the user's global CLAUDE.md forbids AI attribution and overrides the session reminder | - | detail | Builder | |
| 93 | 10 | Full suite red after merging Phase 10: the audit flags `PeopleDirectory` | Prefer Cypher that does not name Note nodes; else allowlist as a filtered read like NoteSearch | Keeps the audit meaningful; rejected: allowlisting by default | detail | Oracle | |
| 94 | 9 | A batch is one `GraphWrite` per row, but `GraphWriter::write()` commits its own transaction; how to write a batch atomically? | Add `GraphWriter::writeAll(iterable)`: one transaction, the existing per-write validation and statements in order (later rows see earlier rows' nodes), commit once, roll back and rethrow on failure; `write()` delegates; `WriteImportBatch` passes all rows to one call; GraphWriter and its test join Phase 9's Files | Real atomicity in the single write path; rejected: per-row transactions with compensating undo (not atomic), a per-edge row id (changes the Provenance contract) | scope | Oracle | |
| 95 | 9 | Item identifier for decide | the proposed node's `key` ("Label/identity", decision 62) | it is stable across the rows that share the entity | detail | Builder | |
| 96 | 9 | Decision value | new value object `App\Imports\ImportDecision` (pick(candidateId), keepBoth(), accept(), reject(); toArray/fromArray) | typed instead of loose strings; stored form {action, candidate?} | detail | Builder | |
| 97 | 9 | Where decisions live | `import_rows.decision` JSON, a map item key => decision, written on every proposed row whose proposal holds that key | each row stays self-contained for WriteImportBatch and Phase 11's rebuild ("approved import rows with their decisions"); no new column | detail | Builder | |
| 98 | 9 | Finding rows of an item | Postgres `(proposal::jsonb -> 'nodes') @> ?::jsonb` containment query | no PHP scan of every row; the project runs on PostgreSQL only | detail | Builder | |
| 99 | 9 | Refusal type | new `App\Imports\ImportReviewRefused` (RuntimeException) for decide/approve/undo refusals; authorization uses AuthorizationException via `RealmAccess::mayManageMembers` | mirrors GraphWriteRefused; mayManageMembers is exactly "realm admins and global admins" | detail | Builder | |
| 100 | 9 | Decisions that do not fit | refused: accept/reject on a conflict, pick/keep both on a non-conflict, pick of a non-candidate id, accept/reject on a new entity that is not check-by-hand, an item the batch does not propose | keeps the stored decisions valid for the write | detail | Builder | |
| 101 | 9 | Undecided check-by-hand entities | count as accepted; only undecided conflicts block approval | the spec and Phase 12 only gate on conflicts | detail | Builder | |
| 102 | 9 | Reviewable batch | `review`, or `failed` with counts set (a failed write); a batch that failed while proposing has counts null (reset by the propose claim) and cannot be decided or approved | "failed ... can be approved again" without allowing approval of an incomplete proposal | detail | Builder | |
| 103 | 9 | Approve claim | one conditional update from the batch's current status (review/failed) to `writing`, clearing error and processed rows, then dispatch; zero rows refuses | prevents a double approval queuing two writes (same pattern as decision 85) | detail | Builder | |
| 104 | 9 | WriteImportBatch state | runs only when the batch is `writing`, otherwise does nothing; tries = 1; failed() sets `failed` + error | mirrors ProposeImportBatch | detail | Builder | |
| 105 | 9 | Rows marked | proposed rows become `written` (decision 67: the row enum has no `approved`); duplicate and skipped rows keep their status / |  | detail | Builder | |
| 106 | 9 | Edge author | the batch's uploader (`uploader_id`), visibility the batch's visibility, origin user, status approved, confidence 1.0 | the uploader is the source of the facts, not the approver | detail | Builder | |
| 107 | 9 | Row-to-write builder | new class `App\Imports\ImportRowWrites::forRow(ImportBatch, ImportRow): ?GraphWrite` | Phase 11 can replay rows with their decisions through the same code (DRY) | detail | Builder | |
| 108 | 9 | Pick one on a graph candidate | only linked: no NodeWrite, edges point at the candidate id, its properties are untouched | the row's identity differs from the candidate's (that is why it is a conflict); merging the row's properties would mix identities | detail | Builder | |
| 109 | 9 | Pick one on an in-batch candidate | written as that entity: NodeWrite with the candidate's id, naming property, aliases and external ids (Oracle decision 83) | the entity may be new; the same id written by its own rows merges onto one node | detail | Builder | |
| 110 | 9 | Keep both | the conflict node is written with its derived id and properties / |  | detail | Builder | |
| 111 | 9 | Reject | the node is dropped with every edge touching it, and so is any new node of the row whose only edges were those; a row left empty writes nothing but is still marked written | GraphWriter refuses unconnected new nodes in import writes | detail | Builder | |
| 112 | 9 | Matched nodes (decision 79 follow-up) | written with the row's properties as proposed (SET +=), so e.g. name casing follows the row | decision 60 deliberately unions external ids for exactly this write; changing it is a later concern | detail | Builder | |
| 113 | 9 | Write progress | processed_rows reset to 0 at the start of the write and updated per chunk (default 500) while the row writes are handed to writeAll; set to total_rows when done | lets Phase 12 poll progress while `writing` | detail | Builder | |
| 114 | 9 | Undo statements | `MATCH ()-[r {import_batch_id, realm_id}]->() DELETE r`, then `MATCH (n {created_by_batch, realm_id}) WHERE NOT (n)--() DELETE n`, in one Neo4j transaction; then written rows -> `undone` and batch -> `undone` in one DB transaction | MENTIONED_IN from a manual note counts as an edge, so such nodes stay; undone rows count as new on re-import (decision 67 query uses `written`) | detail | Builder | |
| 115 | 9 | Spec 4 red step | passed on first run: the behaviour comes from Phase 8's duplicate detection plus spec 3's write; kept as a characterization test of PRD #11 | not vacuous: the diffs require the earlier Nova and collection nodes | detail | Builder | |
| 116 | 9 | Shared neo4j-test interference | ManualEntryTest failed with varying counts (2, 3, 6) while another test container ran on the shared neo4j-test; green (54/54) once idle | same as decision 40; not caused by this lane | detail | Builder | |
| 117 | 9 | Large test runtime | the 5,000-row test takes ~20 s (propose + one 5,000-write transaction) | acceptable; no optimisation of writeAll needed now | detail | Builder | |
| 118 | 9 | Full suite dies with memory exhaustion in `LargeImportTest` after merging Phase 9 | Stream CSV natively, read XLSX in chunks | Large real exports would hit the same limit in the queue worker; rejected: raising memory_limit | detail | Oracle | |
| 119 | 9 | The suite's 111 MB baseline (uncached compiled code) leaves no room for the 5,000-row proposer peak within 128 MB | Test-only `docker/app/php-test.ini` with `opcache.enable_cli=1`, mounted read-only into the test service's `conf.d` (after the opcache ini); no change to app, queue or production config; resolves the follow-up of decision 82 | Removes the cause, keeps 128 MB and 5,000 rows; rejected: shrinking proposer state (reopens decisions 71/83/84), raising the limit, fewer rows | scope | Oracle | |
| 120 | 9 | `NoteListTest` fails depending on suite order (seen four times tonight) | Reproduce and fix at the cause as its own spec | Flaky suites hide real failures; rejected: retrying | scope | Oracle | |
| 121 | 9 | Test ini file name in the container | `docker/app/php-test.ini` mounted as `conf.d/zz-ithildin-test.ini` so it is parsed after every extension ini | full suite after the change: 1169 passed, `LargeImportTest` green at 128 MB; the one failure left is the order-dependent `NoteListTest` (spec 8, decision 120) | detail | Builder | |
| 122 | 9 | Cause of the order-dependent `NoteListTest` failure | `created_at` has second precision and `/` and `/notes` ordered only by it, so same-second notes came back in plan order (a backward index scan gives newest first, a seq scan plus sort keeps insertion order, and the plan follows table statistics, hence suite order). Fix: `Note::scopeNewestFirst()` orders by `created_at` then the time-ordered UUIDv7 `id`, used by `HomeController` and `NoteListController`; the reproducing test freezes time and disables index scans with `SET LOCAL` | fixes the cause in one place; rejected: microsecond `created_at` (migration, still ties), retrying. Follow-up: `Account\DataController` orders a user's notes by `created_at` alone, same latent tie | detail | Builder | |
| 123 | 9 | Review: double write after Neo4j committed but PostgreSQL failed; orphans after overlapping undos; five review fixes without tests | Shared ImportGraphRemoval (edges + orphan sweep over undone/failed batches) used by undo and by the write job before writing and on failure; tests pinning the five fixes | Keeps edge CREATE semantics and one removal path; rejected: MERGE on import_row_id (changes edge semantics), reassigning created_by_batch (more state) | detail | Oracle | |
| 124 | 9 | Orphan sweep shape | the batch ids to sweep (this batch plus the realm's `undone` and `failed` batches) are read from PostgreSQL and passed as a list: `MATCH (n {realm_id: $realmId}) WHERE n.created_by_batch IN $sweptBatchIds AND NOT (n)--() DELETE n`; built in `ImportUndo` for now, spec 10 moves it into `ImportGraphRemoval` | the Cypher `realm_id` match is the realm boundary (a mutation dropping the PostgreSQL realm filter stays green because of it); rejected: a per-batch loop of statements | detail | Builder | |
| 125 | 9 | Spec 9 red steps | the chain test failed first; the failed-batch, done-batch and other-realm tests passed on the first run against the sweep and were checked by mutation (dropping `Failed`, or the Cypher realm match, turns them red) | they guard the scope of the sweep, not new behaviour | detail | Builder | |
| 126 | 9 | How `failed()` gets the removal | resolved from the container inside `failed()` (Laravel does not inject into `failed()`); a missing batch skips the removal; any removal error goes to `report()` so the batch stays failed with the original error | "errors reported"; `handle()` takes it by injection | detail | Builder | |
| 127 | 9 | Reproducing "PostgreSQL fails after Neo4j committed" | a test-only PostgreSQL trigger raising on `import_batches` updates to `done`, created and dropped inside the test transaction; the failing cleanup in `failed()` is reproduced with an unreachable `Neo4jConnection` bound in the container | real failures of the systems outside the app; no app class faked | detail | Builder | |
| 128 | 9 | `tests/Feature/Imports/ImportGraphRemovalTest.php` | not created: the removal's behaviour is pinned through `ImportUndoTest` (edges, sweep scope, realms) and `WriteImportBatchTest` (before write, on failure); a direct test would restate them | the spec 10 tests were red before the change, except the reporting test, which was checked by mutation (removing the try/catch turns it red) | detail | Builder | |
| 129 | 9 | How the spec 11 tests were checked red | each fix commit's app change (5102e50, f951faf, 0ee610b, a4a20fb) reverted with `git apply -R`; every new test failed for its own reason (decisions kept, ErrorException instead of the refusal, PhpSpreadsheet start-row exception, one tab-joined column, imported person missing, 500), then restored | the spec asks for tests that fail when the fix is stashed | detail | Builder | |
| 130 | 9 | Stale pick and the empty XLSX chunk | the stale pick is put on the row directly and `ImportRowWrites::forRow` is called (a re-propose now clears it, so the real flow cannot produce one); the gap XLSX is generated in the test with PhpSpreadsheet (4 rows, chunk size 2) rather than a fixture | small file, the gap stays readable in the test; the large chunked fixture (decision for 803a389) was about write time | detail | Builder | |
| 131 | 9 | People screen hidden cases | the private-note and other-realm people stay hidden through both `visibleNode` and the edge filter; mutating either alone stays green, mutating both turns the test red | defence in depth; the imported-person assertion is the one that pins the 0ee610b fix | detail | Builder | |
| 132 | 10 | Phase check: shared error bags, missing aria attributes, facts always create new subject/object nodes, self-relations allowed | Four fix specs: own error bags, aria-invalid/describedby, pick existing people in the fact form, refuse self-relations | Matches the Users screen; prevents duplicate people; rejected: leaving it | detail | Oracle | |
| 133 | 11 | Creation order | facts by note created_at, import rows by their batch updated_at (then id); fact edges keep the note's created_at as valid_from, import edges get a new valid_from | import rows have no own timestamp and Provenance is fixed by ImportRowWrites | detail | Builder | |
| 134 | 11 | Safety | all writes are built before deletion and replayed in one writeAll transaction | a broken source leaves the graph untouched | detail | Builder | |
| 135 | 11 | Return value | rebuild() returns {facts, rows} counts of replays | printed by the command | detail | Builder | |
| 136 | 11 | Docs | new section "Rebuild the ontology graph" in docs/operations/models-and-eval.md | next to rebuild-notes | detail | Builder | |
| 137 | 11 | Full suite red after merging Phase 11: the audit flags `GraphRebuilder` | Allowlist it as a write path | The rebuild replays approved facts; it serves no reader; rejected: none | detail | Oracle | |
| 138 | 12 | Where the sheet question keeps the file | pending upload stored under `imports/pending/` on the local disk, referenced from the session (`imports.pending`), removed when the batch is created or replaced | the form cannot re-post a file | detail | Builder | |
| 139 | 12 | CSV vs XLSX sheet | the sheet is only passed for XLSX uploads (CSV batches keep sheet null; a single-sheet workbook stores its sheet name) | matches ImportBatches | detail | Builder | |
| 140 | 12 | Batch visibility on screens | a batch is visible in the active realm when shared or uploaded by the viewer; anything else is a 404 (also other realms) | batches carry visibility; avoids leaking private file names | detail | Builder | |
| 141 | 12 | Readers | may open the list, batch page and review summary (no forms); POSTs answer 403 | spec: "readers see no form and get 403" | detail | Builder | |
| 142 | 12 | Mapping form shape | `columns[position]`, `sources[position]`, `edges[i][type/from/to]`, `constants[i][type/label/direction/fixed_label/fixed_name]`, `check_labels[]`; converted by new `App\Imports\ImportMappingForm` | header names may contain dots/brackets | detail | Builder | |
| 143 | 12 | Routes | presets saved by `POST /imports/{batch}/presets`, applied by `POST /imports/{batch}/preset`, proposals `POST .../proposals`, review `GET .../review`, decisions `POST .../decisions`, approval `POST .../approval`, undo `GET/DELETE .../undo` | no spec constraint | detail | Builder | |
| 144 | 12 | Re-propose guard | proposals refused (error on the page) unless status is uploaded, review or failed; mapping form hidden while proposing/writing | live decision 83 note | detail | Builder | |
| 145 | 12 | Queue start | after dispatch the page shows the progress block (flash `queued`) and the TS module keeps polling while the status is still the initial one | job claims the batch asynchronously | detail | Builder | |
| 146 | 12 | New files outside the planned dirs | `app/Imports/ImportMappingForm.php`, `app/Imports/ImportReviewItems.php` | logic moved out of controllers (tested through the screens test); no existing class changed | detail | Builder | |
| 147 | 12 | Commits carry no Co-Authored-By trailer | user's global CLAUDE.md forbids AI attribution |  | detail | Builder | |
| 148 | 12 | Vitest needed `npm ci` inside the lane worktree (`docker compose --profile test run --rm --no-deps test sh -c "npm ci && npm run test"`); `make test-js` was not used because it recreates shared containers |  |  | detail | Builder | |
| 149 | 13 | Loader API | `EvalFixtureLoader::loadGraph(User $owner, Realm $realm)` delegating to new `App\Eval\EvalGraphFixtures` | keeps the loader small | detail | Builder | |
| 150 | 13 | Async queue | propose and write run with `dispatchSync`; the batch is moved to Writing directly instead of `ImportReview::approve` | approve queues the write asynchronously and the facts need the imported nodes; a conflict count above 0 throws | detail | Builder | |
| 151 | 13 | Import idempotency | skipped when a Done batch of discogs.csv exists in the realm | row-level idempotency alone would still create a second batch | detail | Builder | |
| 152 | 13 | Facts idempotency | nodes looked up by label and naming property; a fact is skipped when a valid edge already exists | manual notes get random ids | detail | Builder | |
| 153 | 13 | "On the same label" is not expressible in the fixed ontology (no Work to Organization relation), so q15 expects the six Work nodes |  |  | detail | Builder | |
| 154 | 13 | `expected_nodes` added to q01-q06 and q15-q18 as {label, name} |  |  | detail | Builder | |
| 155 | 13 | Test caveat: lanes share one `neo4j-test` and `RefreshesGraph` wipes it, so Neo4j tests fail at random while another lane runs; EvalGraphFixtureTest and the neighbouring Eval tests passed repeatedly when not interleaved. |  |  | detail | Builder | |
| 156 | 11 | Review: rebuild fails when a picked node's creating batch was undone | Create-only node write for picked graph candidates | Keeps the graph rebuildable; rejected: refusing undo (changes the contract), leaving it | deviation | Oracle | [ADR-014](../adrs/ADR-014-create-only-node-writes-for-picked-candidates.md) |
| 157 | 12 | Review: the progress page can poll forever when a re-proposed batch finishes before the first poll | A proposal_run counter incremented by the atomic claim | Reliable regardless of timing; rejected: comparing updated_at (second precision), claiming in the controller (conflicts with decision 83) | detail | Oracle | |
| 158 | 13 | Review: the graph fixtures never reach a real eval run (PRD-004 #15) | EvalRunner loads the graph fixtures after the model checks | Meets #15 through the documented command; rejected: a separate fixtures command | detail | Oracle | |
| 159 | 12 | Phase check: no way to replace a pending workbook, indistinguishable pick buttons, the mapping is lost after proposing | Three fix specs: upload form while pending, named pick/accept/reject buttons, store the mapping on the batch | Usable review of conflicts and re-proposals; rejected: leaving it | detail | Oracle | |

## Amendment Log

| Date | Phase | Change | Reason | ADR |
|------|-------|--------|--------|-----|
