# PLAN-005: LLM extraction, review and Word import

**Created:** 2026-12-05
**Status:** Complete
**Author:** Bas de Kort
**PRDs:** PRD-005

## PRD References

| PRD | Title | Status |
|-----|-------|--------|
| [PRD-005](../../prds/PRD-005-llm-extraction-and-review.md) | LLM extraction, review and Word import | Approved |

## Problem Statement

Notes reach the graph only when someone enters facts by hand or maps a spreadsheet (PRD-004). Typing a sentence should be enough: a local LLM proposes nodes and edges inside the fixed ontology, a human approves them, and approved facts go through the single write path with provenance. Old Word documents enter through the same flow. Local models are noisy, so validation, retries, review and metrics are part of the feature, not extras.

## Acceptance Criteria

1. PRD-005 #1: a faked extraction response that violates the schema is retried once with the validation errors; a second invalid response marks the extraction failed with the reason and proposes nothing.
2. PRD-005 #2: a truncated JSON response never produces proposals and follows the same retry and failure path.
3. PRD-005 #3: an edge with a type outside the ontology and its synonym map is not proposed and is listed in the extraction report of that note.
4. PRD-005 #4: an edge returned as `IS_FAN_OF` is proposed as `LIKES`.
5. PRD-005 #5: the extraction request contains the ontology and the ids of fulltext candidates for names in the note; candidates from other realms or invisible to the author are never included.
6. PRD-005 #6: after extraction the graph is unchanged until a reviewer approves; rejected items are never written.
7. PRD-005 #7: an approved edge is in Neo4j with `source_note_id`, `origin` `user`, the proposal's confidence, `status` `approved` and the note's visibility.
8. PRD-005 #8: editing a relation type or property before approval writes the edited version; the original proposal stays stored.
9. PRD-005 #9: linking a proposed node to its suggested existing node connects the edges to that node and creates no node.
10. PRD-005 #10: a contributor gets 403 on proposals of another author's note; the realm admin and global admin can see and act on them.
11. PRD-005 #11: a `new_types[]` proposal appears on the Ontology admin screen; approving it adds the type with its description to the version-controlled ontology additions file and makes waiting proposals with that type reviewable; rejecting it drops them.
12. PRD-005 #12: a fixture `.docx` with three headings gives three notes with file name and position; one without headings is split per paragraph with no note over the configured maximum.
13. PRD-005 #13: re-importing the same documents adds no notes; undoing the batch removes its notes from the realm's search and their approved facts from the graph.
14. PRD-005 #14: a faked timeout is retried with backoff and ends in "extraction failed" after the last attempt, without blocking other notes in the queue.
15. PRD-005 #15: after reviewing, the app shows the share approved without edits and the number of new nodes that duplicate an existing name in the realm.
16. PRD-005 scope: re-running extraction on all notes sends changed output back to review and keeps approved facts without a new review when the output is unchanged; the eval set gains Fuzzy recall and Temporal questions whose fixture notes go through extraction.
17. Constraints: prompts and the schema are own code (no extraction framework); one write path, one ontology, one permission filter; notes stay immutable (withdrawal is the only way out of a realm); existing data survives the new migrations.

## Technical Design

### Approach

- **Data** (new forward migrations, every table with `realm_id`):
  - `extractions`: one row per extraction run of a note (note, realm, status `queued`/`running`/`proposed`/`failed`/`reviewed`/`superseded`, attempts, error, `report` JSON with dropped items, `output_hash` of the normalised proposal, provider model id, timestamps).
  - `extraction_items`: one row per proposed node or edge (extraction, realm, `kind` node/edge, `key` the item's local reference in the response, `proposal` JSON as validated, `edited` JSON nullable, `suggested_match` JSON nullable, `linked_node_id` nullable, confidence, status `proposed`/`waiting_type`/`approved`/`rejected`/`dropped`, `duplicate_of_existing` bool, decided_by, decided_at).
  - `ontology_type_proposals`: realm, kind `label`/`relationship`, name, description, status `proposed`/`approved`/`rejected`, first extraction, decided_by, decided_at; unique on (kind, name) while proposed.
  - `notes` gains nullable `import_batch_id`, `metadata` JSON and `withdrawn_at`; `import_batches` gains `kind` (`structured` default, `word`); `import_rows` gains nullable `note_id`.
- **Withdrawn notes**: `PermissionFilter::apply()` and `cypher()` exclude notes with `withdrawn_at`; this is the only change to the filter, so search, Ask, lists and graph reads all follow. `NoteOrigin` gains `Import`.
- **Extraction** (`app/Extraction/`, own code): `ExtractionSchema` holds the JSON schema sent as the `format` of the chat call and validates a decoded response itself (no library), returning a list of errors with paths. `CandidateLookup` queries the `entity_names` fulltext index for name-like tokens of the note in the note's realm, filtered by `PermissionFilter::visibleNode()` for the note's author, capped at 20. `ExtractionPrompt` builds the messages: the ontology (labels, naming properties, allowed properties, relationship types with endpoints), the author's name, the candidates with their ids and the note text. `ExtractionParser` turns a valid response into items: synonyms canonicalised through `Ontology`, unknown labels or types or disallowed endpoints dropped into the report, edges whose endpoints were dropped dropped too, `new_types[]` turned into `ontology_type_proposals` and items using them stored as `waiting_type`. `Extractor::extract(Note)` asks `ModelClientFactory` for the realm's `extraction` client, calls it, retries once with the validation errors appended as a user message, and on a second failure marks the extraction failed with the reason. Malformed and truncated JSON are validation failures.
- **Job**: `ExtractNote` (queue `extraction`, tries 3, backoff 30/120/300 seconds) runs `Extractor`; `ModelTimeout` and `ModelHttpError` are rethrown so the queue retries, and `failed()` marks the extraction failed with the reason. `EmbedNote` dispatches `ExtractNote` after a successful embedding for notes with origin `capture` or `import` (manual notes already carry their facts). A failed extraction can be re-queued by hand, which creates a new extraction and supersedes the old one.
- **Review** (`app/Extraction/ExtractionReview.php`): the reviewer must be the note's author, a realm admin of the note's realm or a global admin (`ExtractionPolicy`, 403 otherwise, also for listing). Actions: approve, edit (label, properties, relation type, `valid_from`) then approve, link a node item to its suggested existing node, reject, approve all for a note. Approving an edge requires both endpoints approved or linked (approve all orders nodes first). Each approval writes through `GraphWriter` with `source_note_id`, `origin` `user`, `status` `approved`, the item's confidence, the edge's `valid_from` (else the note's creation time) and the note's visibility and author, and stores the write in `note_facts` (payload gains per-edge `confidence` and `valid_from`, which `GraphRebuilder` replays; manual facts keep 1.0). A linked node is written create-only as in ADR-014: the edge points at the existing id and no node is created. At approval, a new node whose normalised name equals an existing node of the same label in the realm sets `duplicate_of_existing`. The extraction becomes `reviewed` when no item is `proposed` or `waiting_type`.
- **Review queue**: `ReviewQueue::count(User, Realm)` counts extractions with status `proposed` that the user may review in the active realm; the navigation shows it as a badge on "Review".
- **Ontology governance** ([ADR-015](../../adrs/ADR-015-approved-ontology-types-in-a-version-controlled-additions-file.md)): `config/ontology.php` merges `config/ontology-additions.json` (labels and relationship types with description, endpoints for relationships, `approved_at`); `OntologyAdditions` writes that file atomically. Approving a proposal at `/admin/ontology` (global admins) adds the type and moves its `waiting_type` items to `proposed`; rejecting moves them to `dropped`. The fulltext index is re-applied through `GraphSchema` when a label is added.
- **Word import** (`app/Imports/Word/`): `DocxSplitter` (PhpWord) reads headings and paragraphs; with headings each heading starts a chunk (heading text included), without headings each paragraph is a chunk; any chunk over `ithildin.word_import.max_chars` (default 2,000) is split on paragraph then sentence boundaries. `WordImport::import(User, Realm, files, visibility)` creates one `word` batch, one `import_row` per chunk (`row_hash` = sha256 of the file content hash and position, `data` file name, position and heading) and, for rows whose hash is not already in a done, not undone batch of the realm, a note through `NoteCapture` (origin `import`, `import_batch_id`, `metadata` file name and position). Undo of a `word` batch sets `withdrawn_at` on its notes, deletes their `Note`/`NoteChunk` nodes, deletes every edge with their `source_note_id` and then the nodes left without edges that were created from those notes, and supersedes their open extractions; `GraphRebuilder` skips withdrawn notes.
- **Re-extraction** (`ithildin:reextract {realm}`): queues a new extraction for every not withdrawn capture and import note. When the new `output_hash` equals the hash of the note's last reviewed extraction, the new extraction copies its decisions and becomes `reviewed` without writing (the facts are already in `note_facts`); otherwise it waits in review and the old reviewed facts stay until a reviewer approves the new ones.
- **Metrics** (`ExtractionMetrics`): over a set of reviewed extractions (a Word batch, or the last 50 reviewed notes of the realm), the share of decided items approved without edits and the count of `duplicate_of_existing` nodes; shown on the review queue page and the Word batch page.
- **Eval**: `tests/Fixtures/eval/` gains notes for Fuzzy recall and Temporal; `EvalFixtureLoader` runs them through `Extractor` and approves every proposal in the Eval realm (eval only; documented), so the questions measure extraction plus retrieval.

### Affected Components

| Component | Action | Description |
|-----------|--------|-------------|
| `database/migrations/` | Create | Extraction tables, ontology type proposals, note and batch columns |
| `app/Models/Extraction.php`, `ExtractionItem.php`, `OntologyTypeProposal.php` | Create | Eloquent models |
| `app/Permissions/PermissionFilter.php` | Modify | Exclude withdrawn notes |
| `app/Notes/NoteOrigin.php`, `NoteCapture.php`, `EmbedNote.php` | Modify | `Import` origin, batch and metadata, dispatch extraction |
| `app/Extraction/` | Create | Schema, candidates, prompt, parser, extractor, job, review, queue, metrics |
| `app/Graph/Ontology.php`, `config/ontology.php`, `config/ontology-additions.json`, `app/Graph/OntologyAdditions.php` | Create/Modify | Approved additions |
| `app/Graph/GraphRebuilder.php` | Modify | Per-edge confidence and `valid_from`, skip withdrawn notes |
| `app/Imports/Word/` | Create | Splitter, import, undo |
| `app/Http/Controllers/Review/`, `Admin/OntologyController.php`, `Imports/WordImportController.php` | Create | Screens |
| `resources/views/review/`, `admin/ontology/`, `imports/` | Create/Modify | Views |
| `app/Console/Commands/ReextractCommand.php`, `Makefile`, `CLAUDE.md`, `docs/operations/` | Create/Modify | Re-extraction |
| `app/Eval/EvalFixtureLoader.php`, `tests/Fixtures/eval/`, eval set file | Modify | Fuzzy recall and Temporal |

### Data Flow

1. Capture or Word import creates a note → `EmbedNote` → `ExtractNote`.
2. `Extractor`: candidates (realm, author visibility) → prompt → chat with schema → validate → retry once → parse → `extractions` + `extraction_items` (+ `ontology_type_proposals`).
3. Reviewer opens the queue → note review → approve, edit, link, reject → `GraphWriter` + `note_facts`.
4. Global admin approves a new type → additions file → waiting items become reviewable.
5. Undo of a Word batch → notes withdrawn → graph facts of those notes removed.

### Edge Cases & Error Handling

- Response is not JSON, is truncated, or violates the schema: one retry with the errors, then failed with the reason; no items stored.
- Response references a candidate id that was not offered or belongs to another realm: the item is dropped into the report.
- Edge whose endpoint was dropped: dropped too, reported.
- Empty proposal (valid, no items): extraction `reviewed` at once with nothing to do.
- Timeout or HTTP error: queue retries with backoff; other notes continue (no `WithoutOverlapping` on the realm).
- No extraction model configured for the realm: extraction failed with the `ModelNotConfigured` reason; re-queue after configuring.
- Reviewer loses rights between list and action: 403 on the action.
- Approving an edge whose endpoint is still proposed: refused with a message; approve all handles ordering.
- Two reviewers act at once: decisions use an optimistic status check (`where status = proposed`), the second gets a stale message.
- A note withdrawn while its extraction waits: the extraction is superseded and leaves the queue.
- A proposed type approved after its note was withdrawn: its items stay superseded.
- Word file that is not a valid `.docx`, or empty: rejected per file with a message; other files continue.

## Implementation Phases

### Phase 1: Extraction data and withdrawn notes
- **Goal:** The tables and columns exist and withdrawn notes are invisible everywhere.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** none
- **PRD criteria:** #13 (filter part), constraints
- **Specs:**
  - [x] Migrations create `extractions`, `extraction_items` and `ontology_type_proposals` with `realm_id` foreign keys, and add `notes.import_batch_id`, `notes.metadata`, `notes.withdrawn_at`, `import_batches.kind` (default `structured`) and `import_rows.note_id`; existing rows keep working (SchemaRealmColumnTest passes)
  - [x] Models `Extraction`, `ExtractionItem` and `OntologyTypeProposal` with status enums (`ExtractionStatus`, `ExtractionItemStatus`, `OntologyTypeProposalStatus`) and relations to note, realm and items
  - [x] `PermissionFilter` excludes notes with `withdrawn_at` in both the Eloquent filter and the Cypher condition; table-driven tests show a withdrawn note is invisible to every role in lists, search and graph reads (search covered in Phase 6, decision 3)
  - [x] `NoteOrigin::Import` exists and `NoteCapture` accepts an import batch id and metadata
- **Files:** `database/migrations/`, `app/Models/Extraction.php`, `app/Models/ExtractionItem.php`, `app/Models/OntologyTypeProposal.php`, `app/Extraction/ExtractionStatus.php`, `app/Extraction/ExtractionItemStatus.php`, `app/Extraction/OntologyTypeProposalStatus.php`, `app/Permissions/PermissionFilter.php`, `app/Notes/NoteOrigin.php`, `app/Notes/NoteCapture.php`, `tests/Feature/Extraction/ExtractionModelsTest.php`, `tests/Feature/Permissions/WithdrawnNotesTest.php`

### Phase 2: Extraction pipeline
- **Goal:** A note is turned into stored, validated proposals inside the ontology, or a clear failure.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 1
- **PRD criteria:** #1, #2, #3, #4, #5, #14
- **Specs:**
  - [x] `ExtractionSchema` exposes the JSON schema (nodes with existing id or new key, label and properties; edges with from, type, to, `valid_from`, confidence; `new_types`) and validates a decoded response with path-named errors
  - [x] `CandidateLookup` returns fulltext candidates with ids for names in the note, only from the note's realm and only nodes the author may see (a private node of another author and a node in another realm are never returned)
  - [x] `ExtractionPrompt` includes the ontology, the author, the candidates with ids and the note text; a test asserts the faked client received the ontology types and candidate ids
  - [x] `ExtractionParser` maps synonyms (`IS_FAN_OF` → `LIKES`), drops unknown labels, unknown types, disallowed endpoints, unknown candidate ids and edges with dropped endpoints into the report, and stores items using a proposed new type as `waiting_type` with an `ontology_type_proposals` row
  - [x] `Extractor` retries once with the validation errors on invalid, malformed or truncated JSON and marks the extraction failed with the reason after the second failure, storing no items
  - [x] `ExtractNote` retries timeouts and HTTP errors with backoff, marks the extraction failed after the last attempt, and a failing note does not stop the next note's job
  - [x] `EmbedNote` dispatches `ExtractNote` after a successful embedding for capture and import notes, not for manual notes; extraction never writes to Neo4j (graph unchanged after extraction)
  - [x] Extraction runs on its own connection and worker ([ADR-016](../../adrs/ADR-016-dedicated-queue-connection-and-worker-for-extraction.md)): `ithildin.extraction.timeout` (default 2 × `OLLAMA_TIMEOUT` + 30), a `redis-extraction` connection with `retry_after` above it, `ExtractNote` with that `$timeout` on that connection and queue, a `queue-extraction` compose service with the same `--timeout`, the default worker back on `--queue=default`, and `make ps`/Makefile listings updated; tests assert the job's connection, queue and timeout and that `retry_after` exceeds the timeout
- **Files:** `app/Extraction/`, `app/Notes/EmbedNote.php`, `tests/Feature/Extraction/`, `tests/Fixtures/extraction/`

### Phase 3: Review core
- **Goal:** Reviewers decide on proposals and approved items reach the graph through the single write path.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 2
- **PRD criteria:** #6, #7, #8, #9, #10
- **Specs:**
  - [x] `ExtractionPolicy`: the note's author, realm admins and global admins may view and decide; a contributor on another author's note is refused (403 at the HTTP layer in Phase 4)
  - [x] Approving an edge writes it through `GraphWriter` with `source_note_id`, `origin` `user`, `status` `approved`, the proposal's confidence, its `valid_from` (else the note's time) and the note's visibility, and stores the write in `note_facts`; rejecting writes nothing
  - [x] Editing label, properties, relation type or `valid_from` stores `edited` next to the untouched `proposal` and writes the edited version; an edit to a type outside the ontology is refused
  - [x] Linking a node item to its suggested existing node points its edges at that node and creates no node
  - [x] An edge cannot be approved while an endpoint is still proposed; approve all approves nodes before edges and skips `waiting_type` items; concurrent decisions on the same item give a stale error to the second
  - [x] A new node whose normalised name equals an existing node of the same label in the realm is flagged `duplicate_of_existing` at approval; the extraction becomes `reviewed` when nothing is open
  - [x] `GraphRebuilder` replays extraction facts with their per-edge confidence and `valid_from`, giving the same graph after `ithildin:rebuild-graph`
  - [x] `ReviewQueue::count()` counts open extractions the user may review in the active realm
  - [x] Reproducing tests (each failing before its fix) pin the Phase 3+5 review fixes in the review path: calendar-checked `valid_from` in edits, edges re-checked after an endpoint label edit, waiting edges checked against edited labels, the additions write order inside the transaction, and the note re-read after embedding before queueing extraction
- **Files:** `app/Extraction/ExtractionReview.php`, `app/Extraction/ExtractionPolicy.php`, `app/Extraction/ReviewQueue.php`, `app/Extraction/ReviewDecisionRefused.php`, `app/Graph/GraphRebuilder.php`, `app/Providers/AppServiceProvider.php`, `tests/Feature/Extraction/ExtractionReviewTest.php`, `tests/Feature/Extraction/ReviewQueueTest.php`, `tests/Feature/Graph/GraphRebuilderExtractionTest.php`

### Phase 4: Review screens
- **Goal:** The Review and Desktop-Review designs work on the real data.
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** Phase 3
- **PRD criteria:** #6 to #10 (screens), review queue
- **Specs:**
  - [x] `/review` lists notes with open proposals in the active realm that the user may review, newest first, plus failed extractions with their reason and a re-queue button
  - [x] `/review/{extraction}` shows the note, proposed nodes and edges with confidence and suggested matches, and the dropped items of the report; another author's note gives 403 to a contributor
  - [x] Per item: approve, edit (form for label, properties, relation type, `valid_from`), link to suggested match, reject; "Approve all" per note; errors shown next to the item
  - [x] The navigation shows "Review" with the open count badge from `ReviewQueue`
  - [x] Re-queue creates a new extraction, supersedes the failed one and dispatches `ExtractNote`
  - [x] `/review/{extraction}` renders array property values (such as `aliases`) in the edit form instead of crashing (list inputs since decision 99); `ItemDecisionController::edit` turns a submitted value for a property whose current value is an array, and always `aliases`, into a list of trimmed non-empty strings; tests: a proposed `Artist` with `aliases: ['Bjork']` renders 200 with "Bjork" in the input, and saving "Bjork, Björk G." writes `['Bjork', 'Björk G.']` in `edited` and the graph
  - [x] Changing a node's label in the edit form works across labels with a different naming property: the old naming property's value moves to the new one unless that key was submitted non-empty, blank submitted properties are dropped, still-disallowed properties are refused next to the item; test: editing `Artist {name: "Homogenic"}` to `Work` approves `Work {title: "Homogenic"}`
  - [x] A refused edit keeps the reviewer's input: with an error for the item, its edit `<details>` renders open and label, properties, relation type and `valid_from` come from `old()`; test: an edge edit with `valid_from` "2019-13" shows the error inside that item, the details open and "2019-13" in the input
  - [x] List-valued properties (always `aliases`, and any property whose current value is an array) render as one input per item (`properties[aliases][]`) plus one empty input to add an item; the controller trims items, drops blanks and never splits on commas; tests: editing only the label of a node with `aliases: ['Earth, Wind & Fire']` keeps that one alias, filling the empty input adds one, blanking one removes it, the Bjork test uses the list inputs, and `old()` restores list inputs after a refused edit
- **Files:** `app/Http/Controllers/Review/`, `resources/views/review/`, `resources/views/layouts/partials/navigation.blade.php`, `app/View/`, `routes/web.php`, `resources/scss/`, `tests/Feature/Review/`

### Phase 5: Ontology governance
- **Goal:** Proposed types are approved or rejected by a global admin and the ontology follows.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** Phase 2
- **PRD criteria:** #11
- **Specs:**
  - [x] `config/ontology.php` merges `config/ontology-additions.json`; a test with an addition in a fixture file shows `Ontology` accepts the added label and relationship type
  - [x] `OntologyAdditions::add()` writes a type with description (and endpoints for a relationship) atomically, refuses names that already exist with a different definition (re-adding an identical approved type is idempotent) or are not uppercase snake case (relationships) or PascalCase (labels)
  - [x] Approving a proposal adds it, moves its `waiting_type` items to `proposed` and re-applies the graph schema for a new label; rejecting moves them to `dropped`
  - [x] `/admin/ontology` lists proposals with example notes for global admins only (403 for others) and offers approve with description and reject
  - [x] `RestoreCommandTest` "a backup restores into…" passes in the full suite again after the Phase 5 merge (it fails only in the full run since then, exit code 1 from `ithildin:restore`); find the cause in the Phase 5 changes or test isolation and fix it without weakening the test
  - [x] `OntologyAdditions::add()` is idempotent for an identical approved type (same kind, relationship endpoints compared as sets): it overwrites the entry instead of refusing; same name with other endpoints, the other kind or a base-ontology name is still refused; a failed approval transaction after `add()` can be retried to completion with one file entry (decision of Oracle 9)
  - [x] Reproducing tests (each failing before its fix) pin the governance review fixes: ontology validation on every approval path, extractions closed when dropped items leave nothing open, `queue:restart` after approval, and the additions lock
- **Files:** `config/ontology.php`, `config/ontology-additions.json`, `app/Graph/OntologyAdditions.php`, `app/Extraction/OntologyGovernance.php`, `app/Http/Controllers/Admin/OntologyController.php`, `resources/views/admin/ontology/`, `routes/web.php`, `tests/Feature/Graph/OntologyAdditionsTest.php`, `tests/Feature/Extraction/OntologyGovernanceTest.php`, `tests/Feature/Admin/OntologyScreenTest.php`, `tests/Fixtures/ontology-additions.json`

### Phase 6: Word import
- **Goal:** Word documents become notes in a batch that is idempotent and undoable.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** Phase 1
- **PRD criteria:** #12, #13
- **Specs:**
  - [x] PhpWord is installed; `DocxSplitter` splits a fixture with three headings into three chunks with position and heading, and one without headings per paragraph, with no chunk over the configured maximum; an invalid file throws a named error
  - [x] `WordImport` creates one `word` batch with one row per chunk and a note per new row (origin `import`, batch id, file name and position in metadata, chosen visibility); re-importing the same documents adds no notes
  - [x] Undoing a `word` batch withdraws its notes, deletes their `Note`/`NoteChunk` nodes, their edges and the nodes left without edges that came from them, and supersedes their open extractions; other notes' facts stay; in the same step as setting `withdrawn_at` the `Note`/`NoteChunk` nodes are deleted, and a test shows a withdrawn note gives no `NoteSearch` hits and cannot be cited in Ask, for every role (draft test in `docs/anvil/.private/runs/PLAN-005-llm-extraction-and-review/withdrawn-search-test.txt`)
  - [x] `NoteEmbedder` does nothing for a withdrawn note (a queued embed job after withdrawal), `RealmEmbedder` skips withdrawn notes, and `NoteGraphWriter::prune()` treats withdrawn notes as unbacked so `make rebuild-notes` removes their nodes
  - [x] `GraphRebuilder` skips withdrawn notes' facts
  - [x] The import page accepts several `.docx` files at once; the batch page shows the created notes and the undo action, and invalid files are reported per file
  - [x] The structured imports index lists only `structured` batches and links to the Word import pages (`/imports/word`); a Word batch never opens on the structured batch page
  - [x] `NoteEmbedder::embed()` re-reads the note with a share lock (`whereNull('withdrawn_at')->sharedLock()->value('id')`) inside a transaction around `NoteGraphWriter::write()` and the status record, so an embed racing an undo never writes a withdrawn note back; docblocks on `embed()` and `WordImportUndo::undo()` state the ordering; a test passes a stale withdrawn note and finds no Note/NoteChunk node and no Embedded status (decision 38)
  - [x] `WordImportResult::$rejected` is a list of `{file, reason}` in upload order; the view and flash follow; two rejected uploads with the same name both show their message
  - [x] `config/ithildin.php` and `docs/operations/` document that changing `word_import.max_chars` re-chunks documents, so re-importing an imported document adds notes (undo the old batch first)
  - [x] The structured import test helpers `writtenBatch` and `reviewableBatch` no longer write the same node id, so `ImportUndoTest` "keeps undo from contributors…" passes in any order
- **Files:** `composer.json`, `composer.lock`, `config/ithildin.php`, `app/Imports/Word/`, `app/Http/Controllers/Imports/WordImportController.php`, `app/Notes/NoteEmbedder.php`, `app/Notes/RealmEmbedder.php`, `app/Graph/NoteGraphWriter.php`, `resources/views/imports/word/`, `routes/web.php`, `tests/Feature/Imports/Word/`, `tests/Fixtures/word/`

### Phase 7: Re-extraction and metrics
- **Goal:** The graph can be rebuilt through extraction and its quality is visible.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** Phase 4, 6
- **PRD criteria:** #15, scope (rebuild with extraction)
- **Specs:**
  - [x] `ithildin:reextract {realm}` (and `make reextract REALM=`) queues a new extraction for every not withdrawn capture and import note
  - [x] When the new output hash equals the last reviewed extraction's, decisions are copied and the extraction is `reviewed` without a graph write; otherwise it waits in review and the old facts stay
  - [x] `ExtractionMetrics` gives the share approved without edits and the duplicate count for a Word batch and for the last 50 reviewed notes of the realm; shown on the review list and the Word batch page
  - [x] `CLAUDE.md` and `docs/operations/` document `make reextract` and the extraction queue worker
  - [x] `Reextraction::queue()` skips notes with a queued, running or proposed extraction and returns queued, skipped and failed counts (the command prints skipped); queueing a note supersedes its failed extractions ([ADR-017](../../adrs/ADR-017-re-extraction-skips-notes-with-open-work.md)); tests for a skipped proposed note and a superseded failed one
  - [x] `Extractor::store()` creates `ontology_type_proposals` only when the output is not carried over; test: a type rejected after the first extraction is not proposed again by an unchanged re-extraction
  - [x] `ExtractionMetrics::forBatch(User, ImportBatch)` restricts the batch's notes through `PermissionFilter`; `WordImportController::show` passes the user; test: a member who may not see a private note of the batch does not get its extraction counted
- **Files:** `app/Console/Commands/ReextractCommand.php`, `app/Extraction/Reextraction.php`, `app/Extraction/ExtractionMetrics.php`, `resources/views/review/_metrics.blade.php`, `resources/views/review/index.blade.php`, `resources/views/imports/word/show.blade.php`, `Makefile`, `CLAUDE.md`, `docs/operations/`, `tests/Feature/Extraction/ReextractionTest.php`, `tests/Feature/Extraction/ExtractionMetricsTest.php`

### Phase 8: Eval through extraction
- **Goal:** Fuzzy recall and Temporal questions measure extraction plus retrieval.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** Phase 3
- **PRD criteria:** scope (eval)
- **Specs:**
  - [x] The eval set gains Fuzzy recall and Temporal questions with fixture notes; the set file validation passes
  - [x] `EvalFixtureLoader` runs the fixture notes through `Extractor` and approves every proposal in the Eval realm only, after the model checks pass; a test with a faked extraction client shows the facts in the graph
- **Files:** `app/Eval/EvalFixtureLoader.php`, `tests/Fixtures/eval/`, `docs/eval/`, `tests/Feature/Eval/EvalExtractionFixtureTest.php`

## Parallelization

**Strategy:** Parallel waves
**Execution method:** Subagents
**Ralph mode:** true

- Wave 1: Phase 1.
- Wave 2: Phase 2.
- Wave 3: Phases 3, 5 and 6: review core, governance and Word import touch disjoint files.
- Wave 4: Phases 4 and 8.
- Wave 5: Phase 7. Phases that share `routes/web.php`, the navigation, `Makefile` or `CLAUDE.md` are taken out of a wave by the overlap check and run after it.

## Review

**Review strategy:** per-phase

The review path is the gate that keeps LLM output out of the graph, and the policy is a permission boundary; mistakes there compound.

## Out of Scope

- Vector candidate lookup, pronoun and role resolution, merges with aliases, temporal closing (PRD-006).
- Auto-approve of high-confidence edges.
- External extraction providers and their admin (PRD-007).
- Formats other than `.docx`.
- Showing a user's own withdrawn notes on Account › Data (backlog, decision 6 of the Oracle).

## Open Questions

- None blocking. ADR-015 (approved types in a version-controlled additions file written by the app) needs the user's review.

## Decisions during execution

| # | Phase | Question | Decision | Why; rejected alternative | Class | By | ADR |
|---|-------|----------|----------|---------------------------|-------|----|-----|
| 1 | 1 | May relation-only `Models/Extraction.php` (`belongsTo(Note::class)`) be allowlisted in `NoteQueryAudit::WRITE_PATHS`, outside Phase 1 Files? | Yes: add it after `Models/NoteFact.php` and extend the docblock line on relation-only models; `Extraction.php` stays free of note queries. The earlier attempt is stashed as "anvil: Phase 1 spec 2" and may be popped and finished. Also: enums in `app/Extraction/`, `kind` columns plain strings, `$guarded = []`, `decider()` relation | Precedent NoteFact/NoteEmbedding, visible allowlist keeps the audit honest; rejected dodging the `Note::` pattern or dropping the relation | scope | Oracle | |
| 2 | 1 | Exact columns beyond the plan's list | `extractions.model` holds the provider model id, `ontology_type_proposals.extraction_id` is the nullable first extraction (null on delete), `extraction_items.linked_node_id` is a string node id, `confidence` is decimal(4,3), item `key` is unique per extraction; `import_batches.kind` and `notes.import_batch_id` are plain additive columns | Plan is silent; additive and unchanged in behaviour | detail | Builder | |
| 3 | 1 | Must spec 1.3 make search ignore withdrawn notes through the filter alone? | No: keep the Eloquent and defensive Cypher conditions; search is covered in Phase 6, where undo deletes Note/NoteChunk nodes in the same step and embedders and prune skip withdrawn notes; never copy `withdrawn_at` onto graph nodes | Withdrawal only exists from Phase 6; rebuild paths must not bring withdrawn notes back; rejected node property and PostgreSQL post-filter | scope | Oracle | |
| 4 | 1 | May `'metadata' => 'array'` be added to `Note::casts()` outside Phase 1 Files; and may builders make minimal enabling changes outside Files? | Yes to the cast (no `withdrawn_at` cast yet); `NoteCapture::capture()` gains optional `?int $importBatchId`, `?array $metadata` after `$origin`. Standing rule for PLAN-005: without asking, a builder may add an Eloquent cast, a relation method, a `NoteQueryAudit::WRITE_PATHS` entry for a relation-only or listed write-path file, a container binding, or a following docblock, when a current spec needs it and it is additive; each is recorded here (scope, Builder) in its own commit. Still ask for behaviour changes, `PermissionFilter`/realm/visibility rules, the `Note` immutability guard, allowlisting a file that queries notes, migrations, dependencies, routes, config keys or shared public signatures | Codebase convention casts JSON columns to array; ends round trips for wiring that cannot change a result; rejected `json_encode` in capture | scope | Oracle | |
| 5 | 6 | Where does the splitter get max_chars | #[Config('ithildin.word_import.max_chars')] on the DocxSplitter constructor, new config key word_import.max_chars (env WORD_IMPORT_MAX_CHARS, default 2000) | no provider binding needed | detail | Builder | |
| 6 | 6 | Content before the first heading | becomes its own chunk with heading null | nothing is lost | detail | Builder | |
| 7 | 6 | Row hash and dedupe scope | sha256(file content hash:position); a chunk is a duplicate when a done word batch of the realm that the user may see (shared or own) holds it as written, or it repeats within the upload; duplicates are stored as Duplicate rows | undone batches free the hashes; private batches do not leak | detail | Builder | |
| 8 | 6 | Batch columns for word batches | stored_path '', original_name file name or "N Word documents", status Done at once, counts {notes, skipped} | no file is kept; notes are created synchronously | detail | Builder | |
| 9 | 6 | No batch when nothing is new | result batch null, page shows "Nothing new to import" | avoids empty batches | detail | Builder | |
| 10 | 6 | GraphRebuilder also replays only kind=structured import rows | word rows have no proposal | needed so rebuild does not choke on word rows | detail | Builder | |
| 11 | 6 | Undo order | PostgreSQL withdraw + supersede, then one Neo4j transaction (facts, Note/NoteChunk nodes, touched entities left edgeless), then rows and batch marked undone | a failed graph step leaves the batch done so undo can be repeated; nodes touched by the notes' edges (every note write adds MENTIONED_IN) identify the entities to sweep | detail | Builder | |
| 12 | 6 | Word pages | own routes under /imports/word (index, store, show, undo confirm/destroy) in one WordImportController | structured batch screens untouched | detail | Builder | |
| 13 | 6 | Oracle q1 (answer-1): WordImportUndo.php allowlisted in NoteQueryAudit::WRITE_PATHS, own commit (scope, Oracle, decision 4) |  |  | detail | Builder | |
| 14 | 6 | Oracle decision 6 part 3 (answer-2): NoteCapture origin/batch consistency (detail, Oracle) |  |  | detail | Builder | |
| 15 | 6 | Test helper docx fixtures are generated with PhpWord at test time in tests/Fixtures/word/docx-fixture.php instead of binary files |  |  | detail | Builder | |
| 16 | 6 | Imports index shows Word batches as structured ones (lane follow-up) | Add a Phase 6 fix spec: index filters `structured`, links to Word pages | Lane could not touch ImportController | detail | Orchestrator | |
| 17 | 2 | Response shape | every node has a model-chosen `key` and `id` (an offered candidate id or null); edges reference node keys; an edge's item key is `{from}-{CANONICAL_TYPE}->{to}`, which also deduplicates repeated edges (a repeated node or edge key is dropped as "Repeated key") | plan says "existing id or new key"; one local key per node keeps edges simple and gives every item the unique `key` the table requires | detail | Builder | |
| 18 | 2 | Node with a candidate id | stored as a proposal with `suggested_match` = {id, label, name} of the candidate; an id that was not offered, or whose candidate label differs from the node label, drops the node | Phase 3 links via `suggested_match`; the label check keeps a Person from being linked to an Artist id | detail | Builder | |
| 19 | 2 | Properties | a property the label does not allow is removed and reported (kind `property`); a node without a non-empty naming property is dropped | dropping the whole node for one stray property loses good facts; an unnamed node cannot be reviewed or written | detail | Builder | |
| 20 | 2 | Not proposable by extraction | label `Note` and relationship types `SAME_AS`, `MENTIONED_IN` are dropped and reported (new `ExtractableTypes`, used by prompt and parser) | `MENTIONED_IN` is written by `GraphWriter`, `SAME_AS` is a reviewed admin link between realms | detail | Builder | |
| 21 | 2 | New type names | names are canonicalised (labels PascalCase from words, relationship types UPPER_SNAKE); a name that is already in the ontology (synonyms included) or has no letter is dropped into the report as kind `new_type`; items match new types by canonical name | Oracle decision 6 asks for canonicalising; avoids proposals Phase 5 could never approve | detail | Builder | |
| 22 | 2 | Parser purity (deviation in wording from decision 6) | `ExtractionParser::parse()` is pure and returns `ParsedExtraction` (items, dropped, newTypes); `Extractor` stores items, the report and type proposals in one transaction, writing proposals with `createOrFirst(['kind','name','status' => proposed], [realm_id, description, extraction_id])` exactly as decision 6 specifies | testable without a database; the write path and the constraint are as decided, only the class that issues the insert differs | detail | Builder | |
| 23 | 2 | Waiting items | a node with a proposed new label, an edge with a proposed new relationship type, and an edge touching a waiting node are all `waiting_type`; endpoint rules are only checked when type and both labels are known | the ontology has no rule yet for a new type | detail | Builder | |
| 24 | 2 | Report format | `extractions.report` = `{"dropped": [{kind, key, reason, item}]}` | the plan names the report but not its shape; Phase 4 renders it | detail | Builder | |
| 25 | 2 | `output_hash` | sha256 of the items and new types with keys sorted and items sorted by kind and key | Phase 7 compares hashes; order-independent so a reordered but equal answer counts as unchanged | detail | Builder | |
| 26 | 2 | `extractions.attempts` | counts runs of `Extractor::extract()` (one per job attempt), not model calls | matches the job's retries; the validation retry is inside one attempt | detail | Builder | |
| 27 | 2 | Extractor API | `extract(Note, ?Extraction = null): Extraction` (creates one when not given, for eval), `queue(Note): Extraction` (queued row plus `ExtractNote` after commit; a failing dispatch marks it failed with the reason and rethrows), `fail(Extraction, reason)` | Phase 4 re-queue and Phase 7 re-extraction reuse `queue()`; `ExtractNote` carries the extraction id | detail | Builder | |
| 28 | 2 | Model errors | `ModelNotConfigured` and `ModelCapabilityMissing` fail the extraction at once with their message; every other `ModelCallFailed` (timeout, HTTP error, invalid driver response) is rethrown for the queue; `failed()` marks the extraction failed with the exception message | the plan names timeout and HTTP errors; one rule for all transport failures | detail | Builder | |
| 29 | 2 | Withdrawn note | `extract()` marks the extraction `superseded` without calling the model | plan edge case "a note withdrawn while its extraction waits" | detail | Builder | |
| 30 | 2 | First extraction only | `EmbedNote` queues an extraction only when the note has no extraction yet, and resolves `Extractor` from the container so `handle(NoteEmbedder)` keeps its signature; a failing dispatch is reported and never fails the embedding | a replayed capture can run `EmbedNote` twice; re-queue and re-extraction are explicit elsewhere | detail | Builder | |
| 31 | 2 | `ExtractNote` | queue `extraction`, tries 3, backoff [30, 120, 300] as planned (with 3 tries only the first two delays apply), `afterCommit`, no middleware | as in the plan; no `WithoutOverlapping` per plan edge case | detail | Builder | |
| 32 | 2 | Candidate query | distinct lowercased words of 2+ letters or digits (max 64), each quoted and ORed, so note text never becomes Lucene syntax; ranked by score then id, limit 20; name is `coalesce(name, title)` | the plan says "name-like tokens"; quoting removes injection of Lucene operators | detail | Builder | |
| 33 | 2 | Prompt | system message: instructions, labels with naming property and properties, relationship types with endpoints; user message: author name, note date ("Written on"), candidates as `[id] Label: name` (or "none") and the note text; the retry appends the raw reply as assistant and the errors as user message | plan lists the contents; the date helps `valid_from` | detail | Builder | |
| 34 | 2 | Prompt constant renamed | `self::NOTE` tripped `NoteQueryAudit` (`:Note\b`, case-insensitive), renamed to `USER_MESSAGE` | keeps the audit meaningful without an allowlist entry | detail | Builder | |
| 35 | 2 | Test support | `FakeModelDriver::replyWith()` accepts a `Throwable` in the queue (thrown by that call) | needed to fail one note's call and answer the next in the worker test | detail | Builder | |
| 36 | 2 | Migration name | `2026_12_05_800100_add_open_type_proposal_unique_index.php` | leaves 8000xx free for parallel lanes; index name `ontology_type_proposals_open_kind_name_unique` | detail | Builder | |
| 37 | 2 | Plan Decisions table entries to add (cannot edit the plan from a lane) | (5) Phase 2, `Ontology::endpoints()` accessor, scope, Oracle (decision-5.md); (6) Phase 2, partial unique index on open type proposals plus `createOrFirst`, detail, Oracle (decision-6.md part 1); and append the decision-6 spec to Phase 2's spec list, checked | per answers 1 and 2 | detail | Builder | |
| 38 | 6 | Phase 6 review: embed racing undo, same-named rejections, max_chars re-chunking, shared test node id | Fix specs: share-lock re-read in NoteEmbedder (no cleanup job); rejections as list; document re-chunking; separate helper node ids | Only a lock closes the race; rejected re-check plus cleanup job and position-independent hashes | detail | Oracle | |
| 39 | 2 | ExtractNote timeout versus worker timeout and retry_after | Dedicated `redis-extraction` connection and `queue-extraction` worker; no ShouldBeUnique; follow-up: EmbedNote has the same mismatch on the default worker | Laravel rule timeout < retry_after per connection; rejected raising global retry_after and ShouldBeUnique | deviation | Oracle | [ADR-016](../../adrs/ADR-016-dedicated-queue-connection-and-worker-for-extraction.md) |
| 40 | 5 | Full suite red after merging Phase 5 (RestoreCommandTest) | Fix spec in Phase 5 before checking it off | Lane tests were green; suite must be green before check-off | detail | Orchestrator | |
| 41 | 5 | Additions path | OntologyAdditions(?string $path = null) defaults to base_path('config/ontology-additions.json'); static merge($base, $path) is called from config/ontology.php; no new config key | tests pass a temp path through a container instance | detail | Builder | |
| 42 | 5 | Name checks | existing names include synonyms (case-insensitive); relationship endpoints must be non-empty known labels; description required; new labels get naming_property name and properties [name, aliases] | plan silent | detail | Builder | |
| 43 | 5 | Running config | add() also sets config('ontology.*') so the same request sees the type | GraphSchema::apply() reads it right after | detail | Builder | |
| 44 | 5 | New file | app/Graph/OntologyAdditionRefused.php (RuntimeException) | one class per file | detail | Builder | |
| 45 | 5 | Waiting items | after an approval every waiting item of non-superseded extractions (all realms) is re-evaluated: node released when its label is known, edge released when its type is known, no endpoint node still waits and the ontology allows the endpoints; edge with a known type but forbidden endpoints becomes dropped | an approved label does not extend existing relationship endpoints, so e.g. LIKES to a new Pet label is dropped; the approve form lets the admin pick endpoints only for a new relationship type | detail | Builder | |
| 46 | 5 | Rejection | drops items using the type plus edges touching dropped nodes of that label | plan says dropped | detail | Builder | |
| 47 | 5 | Extraction status | governance does not touch extraction status; an extraction left with no proposed/waiting items is not marked reviewed here | Phase 3 ExtractionReview owns that rule; it should also treat a queue entry with only dropped items as reviewed | detail | Builder | |
| 48 | 5 | Privacy | the screen shows the example note text only for shared notes; private notes show the proposed items only | a global admin is not a member of every realm | detail | Builder | |
| 49 | 5 | Routes | GET /admin/ontology, POST /admin/ontology/{proposal}/approve and /reject (admin.ontology.*) | plan silent | detail | Builder | |
| 50 | 5 | Navigation | no link added to the main navigation (file outside Phase 5 Files, Phase 4 also edits it); /admin/ontology is reachable by URL only | orchestrator to add a nav item for global admins when merging | detail | Builder | |
| 51 | 3 | Policy for a demoted author | the author reviews only while `RealmAccess::mayWrite` holds (contributor or above); realm admins and global admins via `mayManageMembers` | plan edge case "reviewer loses rights between list and action: 403"; approving writes to the graph, so a reader must not; narrows, never widens | detail | Builder | |
| 52 | 3 | Policy registration | `Gate::policy(Extraction::class, ExtractionPolicy::class)` in `AppServiceProvider::boot()`; abilities `view` and `decide`; public helpers `reviewsEveryNote(User, Realm)` and `reviewsOwnNotes(User, Realm)` shared by the policy and `ReviewQueue` | policy lives in `app/Extraction/` per the plan, so no auto-discovery; one rule for row checks and the queue query | detail | Builder | |
| 53 | 3 | ExtractionReview API | `approve(User, ExtractionItem)`, `edit(User, ExtractionItem, array $changes)` (stores `edited` and approves in one step), `link(User, ExtractionItem)`, `reject(User, ExtractionItem)`, `approveAll(User, Extraction): int`, public `nodeId(ExtractionItem)` | plan says "edit ... then approve"; Phase 4 calls these directly and catches `AuthorizationException` (403) and `ReviewDecisionRefused` (message next to the item) | detail | Builder | |
| 54 | 3 | Graph id of a new node item | `linked_node_id` when linked, else uuid5 of `extraction-item/{item id}` in a fixed namespace | no node id column; deterministic so edge payloads and rebuilds agree; precedent `ImportProposer` uuid5 | detail | Builder | |
| 55 | 3 | Fact granularity | one `note_facts` row per approved item: a node fact `{nodes: [{label, id, properties, create_only?}], edges: []}` or an edge fact `{nodes: [], edges: [{type, from, to, confidence, valid_from}]}` | each decision is its own write; per-edge provenance replays exactly | detail | Builder | |
| 56 | 3 | Node write provenance | node approvals and links write with confidence 1.0 and the note's `created_at`, so their `MENTIONED_IN` edge is identical after a rebuild | "same graph after rebuild"; node items have no edge of their own | detail | Builder | |
| 57 | 3 | valid_from | `YYYY`, `YYYY-MM`, `YYYY-MM-DD` start at the first moment of the period in UTC; null takes the note's `created_at`; stored in the fact as RFC3339 | schema pattern allows partial dates | detail | Builder | |
| 58 | 3 | Linked node write | create-only `NodeWrite` with `{naming property: suggested name}` from `suggested_match` (ADR-014), `linked_node_id` set, status `approved`, never flagged as duplicate | plan: "written create-only as in ADR-014"; a rebuild recreates the node if its source is gone (tested) | detail | Builder | |
| 59 | 3 | Edit fields | node: `label`, `properties` (label must be extractable, properties allowed by the ontology, naming property non-empty); edge: `type` (canonicalised, synonym accepted, extractable, endpoints checked against the endpoint items' edited-or-proposed labels), `valid_from` (schema pattern or null); any other field is refused | plan lists these fields; refusals throw `ReviewDecisionRefused` and leave the item proposed | detail | Builder | |
| 60 | 3 | Rejecting a node | also rejects its open (`proposed` or `waiting_type`) edges, with the same decider | such edges can never be approved (endpoint edits are not offered), and would otherwise keep the extraction open forever | detail | Builder | |
| 61 | 3 | Waiting items | reviewers cannot decide `waiting_type` items (only `proposed` items are claimable); `approveAll` skips them; the extraction stays `proposed` while one waits | plan: governance moves them to `proposed` or `dropped` | detail | Builder | |
| 62 | 3 | Closed extraction | decisions on an extraction whose status is not `proposed` (superseded, reviewed, failed) are refused with "This extraction is no longer open for review."; each decision locks the extraction row (`lockForUpdate`) inside its transaction | plan edge case "a note withdrawn while its extraction waits"; the lock also makes `closeIfDone` race-free | detail | Builder | |
| 63 | 3 | Concurrency | claim with `UPDATE ... WHERE status = proposed`; zero rows gives "Item {key} was already decided."; claim, note fact and graph write share one DB transaction so a refused graph write leaves the item proposed | plan edge case "two reviewers act at once" | detail | Builder | |
| 64 | 3 | Duplicate check | reuses `EntityMatcher::match()` (after `forget()`) on label and naming property; any non-`New` result flags the node, so an existing alias also counts | DRY with the import matcher; aliases are names | detail | Builder | |
| 65 | 3 | ReviewQueue | `extractions(User, Realm): Builder` (open = status `proposed`) plus `count()`; notes constrained through `PermissionFilter::apply()` inside `whereHas('note')` (so withdrawn notes drop out), plus `author_id = user` for authors | one permission filter; Phase 4 can list from the same query | detail | Builder | |
| 66 | 3 | GraphRebuilder replay | per fact: one write with the nodes (honouring `create_only`) and edges without `confidence` at 1.0 and the note's time (manual facts unchanged), then one write per edge carrying `confidence`/`valid_from`; empty writes are skipped so no bare Note node is merged | per-edge provenance needs its own `GraphWrite` | detail | Builder | |
| 67 | 3 | Note for Phase 5 (not built here) | when `OntologyGovernance` drops or releases `waiting_type` items, the extraction should be marked `reviewed` if nothing is left open; `ExtractionReview::closeIfDone()` is private today, so Phase 5 needs either its own check or that method made public | otherwise an extraction whose last open item was dropped by a type rejection stays `proposed` | detail | Builder | |
| 68 | 3 | Test environment | lanes share the `neo4j-test` container: other lanes' `RefreshesGraph` wipes and node ids collide (`artist-bjork`, realm ids from separate lane databases), causing random failures and deadlocks; my graph assertions are scoped to the test realm and use unique node ids, and every suite named here passed in two consecutive full runs (202 tests: `GraphRebuilder/ManualEntryTest/Extraction/GraphWriterTest`), plus `NoteQueryAuditTest/RealmColumn/ReviewQueueTest` | worth an orchestrator follow-up: one Neo4j database per lane, or no parallel graph tests | detail | Builder | |
| 69 | 3 | Style | `vendor/bin/pint --test` is not configured and fails on existing files the same way (`! $x`, empty bodies); new files follow the codebase's style | no pint.json in the repo | detail | Builder | |
| 70 | 4 | Failed list query | ReviewQueue::failed() next to extractions(), both through one private reviewable() | one permission rule for both lists | detail | Builder | |
| 71 | 4 | Re-queue logic | new App\Extraction\ExtractionRequeue (policy check, only failed extractions, withdrawn notes refused, old one superseded in a transaction, Extractor::queue() for the new one) | the controller stays thin and the logic is tested; the plan's Files list names no class for it | detail | Builder | |
| 72 | 4 | Item errors | refusals redirect back with an error keyed item_{id}, rendered inside the item's article | spec says errors next to the item | detail | Builder | |
| 73 | 4 | Show visibility | show() also requires the note to pass PermissionFilter::notes() for the extraction's realm, 403 otherwise | a global admin must not read private notes outside their reach | detail | Builder | |
| 74 | 4 | Edit form | node: label select plus one input per ontology property of the current label (blank values dropped); edge: relation type select plus valid_from; a label change with properties the new label disallows is refused and shown | no JavaScript needed | detail | Builder | |
| 75 | 4 | Routes | review.index, review.show, review.approve-all, review.requeue, review.items.{approve,edit,link,reject} with scoped bindings | plan silent | detail | Builder | |
| 76 | 4 | Nav badge | NavigationComposer binds openReviews; badge hidden at 0 | plan silent | detail | Builder | |
| 77 | 4 | Test support | tests/Support/ReviewScreens.php static builders | Pest global helper functions collide across files | detail | Builder | |
| 78 | 4 | Commit trailer | omitted the Co-Authored-By line the harness suggested | your global CLAUDE.md forbids AI attribution | detail | Builder | |
| 79 | 8 | Where the new set lives | `docs/eval/extraction-notes.json` and `docs/eval/extraction-questions.json` (4 notes, 4 questions: 2 fuzzy_recall, 2 temporal, each with `expected_facts`), scripted fake replies in `tests/Fixtures/eval/extraction-responses.json` | the plan's Files list `docs/eval/` and `tests/Fixtures/eval/`, not `evals/`; adding to `evals/questions.json` would break the existing 30-question and 41-note assertions | detail | Builder | |
| 80 | 8 | Loader API | `EvalFixtureLoader::extract(User, Realm, path = EXTRACTION_NOTES): int` (approved items); checks global admin, resolves the extraction model client first (ModelNotConfigured/ModelCapabilityMissing before any insert), inserts missing notes, skips notes that already have an extraction, throws RuntimeException when an extraction does not end `proposed`, approves via `ExtractionReview::approveAll` as the owner | idempotent, no graph write outside the realm | detail | Builder | |
| 81 | 8 | Not wired into `EvalRunner`/`make eval` | left out | `EvalRunner` is outside the phase Files and existing EvalCommand tests have no scripted extraction replies; a follow-up spec should call `extract()` in `EvalRunner::run()` after the model checks and add the extraction questions to the run | detail | Builder | |
| 82 | 8 | `load()` realm check | the ids of the extraction notes are now also accepted as known notes of the realm | otherwise `load()` refused a realm that already holds extracted fixtures | detail | Builder | |
| 83 | 8 | Constructor of `EvalFixtureLoader` gains `ModelClientFactory`, `Extractor`, `ExtractionReview` | container-resolved, no other `new` callers | needed for the new method | detail | Builder | |
| 84 | 8 | Commit trailer | the attribution reminder asked for a Co-Authored-By trailer; commits carry none | the global CLAUDE.md forbids AI attribution | detail | Builder | |
| 85 | 8 | Test environment | with another lane's tests running, the shared `neo4j-test` gives random failures (decision 68); all 122 `Eval` tests passed in a quiet run |  | detail | Builder | |
| 86 | 3, 5 | Review fixes without tests; a failed type approval blocks re-approval | Fix specs: reproducing tests in Phase 3 and Phase 5; idempotent `OntologyAdditions::add()` for identical types | Retries must converge; rejected compensating remove() and writing after commit | detail | Oracle | |
| 87 | 2 | Extraction timeout and retry_after source | `ithildin.extraction.timeout` and `redis-extraction.retry_after` are both computed from `OLLAMA_TIMEOUT` (timeout + 60), no new env var; a test asserts retry_after exceeds the timeout; the compose worker hardcodes `--timeout=270` (the default), because the job's own `$timeout` wins over the worker option | compose cannot compute; rejected a new `EXTRACTION_TIMEOUT` env var and reading `config('ithildin...')` inside `config/queue.php` (load-order dependent) | detail | Builder | |
| 88 | 2 | Extraction jobs in tests | `Tests\TestCase::setUp()` sets the `redis-extraction` driver to `sync`; the worker test swaps it for the database connection | jobs pinned to their connection would otherwise reach Redis from the test profile; rejected an env-configurable driver | detail | Builder | |
| 89 | 3 | Proving the fix tests red | the fixes were already committed, so each new test was run once with its fix undone by hand in the working tree (not committed) and failed, then passed with the fix restored | the spec asks for tests that fail before their fix | detail | Builder | |
| 90 | 4 | Refused edit input scope | `_item.blade.php` reads `old()` only for the item whose error key is set (`withInput()` is session-wide), including the label that picks the property inputs; a second test shows other items keep their stored values | plan silent on scoping | detail | Builder | |
| 90 | 3 | Where the fix tests live | review edits in `ExtractionReviewTest`, waiting edges and the additions order in `OntologyGovernanceTest` (inserted mid-file, not appended, to ease merging with Phase 5 spec 7), the re-read in `ExtractAfterEmbeddingTest` | each test sits with the behaviour it pins | detail | Builder | |
| 91 | 3 | Simulated failures | a database failure while recording the approval is an `OntologyTypeProposal::updating` listener that throws; a withdrawal during embedding is a `NoteEmbedding::saved` listener that sets `withdrawn_at` | no mocks of app classes; model events hit the real code paths | detail | Builder | |
| 92 | 4 | Phase check 4 | Verdict fix: array properties crash the review page, label change across naming properties, refused edit keeps input; three fix specs | Found by the phase check in the user's place | detail | Oracle | |
| 93 | 4 | Naming property move | done in `ExtractionReview::edit()` (private `carryNamingProperty`), not the controller: the old naming key is removed and its value moves to the new label's naming key unless that key was submitted non-empty; other disallowed keys stay refused by `assertProperties` | the logic lives in the tested review class; blank dropping stays in the controller | detail | Builder | |
| 94 | 5 | Proving the governance tests red | each test was run once with its fix undone by hand in the working tree (not committed): the unvalidated approve, the missing reviewed update in `markDropped`, the removed `queue:restart` and the removed lock all failed it | the spec asks for tests that fail before their fix | detail | Builder | |
| 95 | 7 | Reextraction API | `Reextraction::queue(Realm): array{queued, failed}` queues through `Extractor::queue()` for notes with origin capture or import and `withdrawn_at` null; a failing dispatch is reported, counted and does not stop the rest; the command takes a required realm id, fails on an unknown realm or any failed dispatch; earlier extractions are left untouched (superseding belongs to spec 2) | one realm per run as the spec says; manual notes never had extraction | detail | Builder | |
| 96 | 7 | Realm notes relation | `Realm::notes()` and `Models/Realm.php` in `NoteQueryAudit::WRITE_PATHS` (relation-only, standing rule of decision 4) so `Reextraction` does not query `Note::` outside the filter | additive, no allowlisting of a querying file | scope | Builder | |
| 97 | 7 | Decision copy | `Extractor::store()` compares the new `output_hash` with the newest earlier `reviewed` extraction of the note (not older matches); when equal, items copy status, edit, linked node, duplicate flag and decider by kind and key and the extraction is `reviewed`, with no graph or `note_facts` write; otherwise `proposed`, old extraction untouched; tests live in `ExtractorTest` (it has the graph and model fakes) | the hash is computed where the items are stored, so first extractions and re-extractions share one path | detail | Builder | |
| 98 | 7 | Metrics definitions | `ExtractionMetrics::forBatch(ImportBatch)` and `forRealm(User, Realm)` return a `MetricsResult` (reviewedNotes, decidedItems, approvedWithoutEdits, duplicates, `share()` null when nothing decided); measured over `reviewed` extractions only; decided = approved or rejected items (dropped and waiting excluded); without edits = approved with `edited` null (linked counts); duplicates = items flagged `duplicate_of_existing`; the realm figures cover the 50 newest reviewed extractions of notes the user passes `PermissionFilter` for, the batch figures every reviewed extraction of the batch's notes | the plan says "share of decided items"; the filter keeps private notes out of aggregates; new class `MetricsResult` and shared partial `review/_metrics.blade.php`, controllers gain the injected `ExtractionMetrics` (additive) | detail | Builder | |
| 99 | 4, 7 | Final review: second open extraction on re-extract, comma split of aliases, rejected types re-proposed on carry-over, batch metrics without the filter | Fix specs: skip notes with open work and supersede failed ones; list inputs per alias; no type proposals on carry-over; PermissionFilter in batch metrics | Keeps reviewer work and names with commas intact; one permission filter; rejected superseding open work and split-when-changed | deviation | Oracle | [ADR-017](../../adrs/ADR-017-re-extraction-skips-notes-with-open-work.md) |

## Amendment Log

| Date | Phase | Change | Reason | ADR |
|------|-------|--------|--------|-----|
| 2026-12-05 | 7 | Re-extraction skips notes with open work (amends decision 95) | Final review | [ADR-017](../../adrs/ADR-017-re-extraction-skips-notes-with-open-work.md) |
| 2026-12-05 | 6 | Undo spec also proves search invisibility; new spec for embedders and prune skipping withdrawn notes | Decision 3 | |
