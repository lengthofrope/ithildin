# PLAN-010: Proposed import mapping

**Created:** 2026-12-06
**Status:** In Progress
**Author:** Bas de Kort
**PRDs:** PRD-010

## PRD References

| PRD | Title | Status |
|-----|-------|--------|
| [PRD-010](../prds/PRD-010-proposed-import-mapping.md) | Proposed import mapping | Approved |

## Problem Statement

A structured import only becomes useful after the user fills in the whole mapping form by hand, and the form knows nothing about the file or the graph (PRD-010). This plan recognises saved presets by their headers, and otherwise asks the realm's extraction model for a mapping suggestion built from the headers, a few sample rows, the ontology and candidates from the graph (the uploader's person, the realm's collections, existing nodes that match sample values). The suggestion is validated against the ontology with the one mapping validation, stored on the batch, and fills the existing mapping form with a description and a reason per column. The user still decides, and rows still go through the existing proposal and review.

## Acceptance Criteria

1. PRD-010 #1: a file whose headers contain every header a realm preset maps gets that preset (most mapped headers, then newest), the page says "Recognised as preset {name}", and no model call is made.
2. PRD-010 #2: an upload that matches no preset queues one `SuggestImportMapping` job; the batch page shows that a suggestion is being made and reloads when it is done.
3. PRD-010 #3: the request holds the headers, at most 10 sample rows with cells cut to 200 characters, the ontology's labels, properties and relationship types with their allowed kinds, the external id sources and the graph candidates; nothing else.
4. PRD-010 #4: the candidates are the uploader's linked person, at most 20 visible Collection nodes of the realm and the visible nodes that sample values match; nothing invisible or from another realm.
5. PRD-010 #5: the reply is schema-constrained JSON (description, a target and reason per header, edges, fixed nodes by id or new name, owner relation); malformed or truncated JSON is invalid.
6. PRD-010 #6: invalid parts are dropped with a reason each and the rest is kept when it forms a valid mapping.
7. PRD-010 #7: one retry with the validation errors; a second invalid reply ends with "no suggestion could be made" and an empty form.
8. PRD-010 #8: the form opens with the suggestion, "Ithildin thinks this is: {description}" and the reason per mapped column; every field stays editable; rows go through the existing proposal and review.
9. PRD-010 #9: a fixed node picked from the candidates is filled in by id; a new one by name, marked as new.
10. PRD-010 #10: the suggestion is stored on the batch and shown again without a model call; "Suggest again" replaces it.
11. PRD-010 #11: no model, a refused call, a timeout or an HTTP error ends the suggestion with the reason and a usable empty form.
12. PRD-010 #12: the page says whether the suggestion's data leaves the machine; a local-only realm never sends to an external provider; every call is a model call log row with role extraction.
13. PRD-010 #13: saving a preset prefills its name with the description.
14. PRD-010 #14: only a member who may import in the realm can see, start or repeat a suggestion; others get a 404.
15. PRD-010 #15: briefing and operations docs describe the suggestion.

## Technical Design

### Approach

**What already exists (reuse, do not rebuild)**

- `app/Imports/`: `ImportBatches::upload()` (rows stored at upload, sheet picked before), `ImportFileReader` (`headers()`, `preview()`), `ImportMapping::fromArray()` (the one mapping validation: targets, external id targets `Label.external_ids.{source}`, edges, constants with fixed ends `{label, name}` or `{label, id, name}`, connectedness), `ImportMappingForm` (`toForm()` from a mapping array to form values), `ImportPresets` (`save()`, `apply()`), `FixedNodes` (a fixed id must be a visible node of that label in the realm), `EntityMatcher::match(user, realm, label, name, externalIds)`, `ImportBatchOwner` / the batch's `owner_node_id`, `owner_relation`, `owner_label`.
- `app/Http/Controllers/Imports/`: `ImportController::store()` (two upload paths: direct and after picking a sheet), `ImportBatchController::show()` (`formValues()`: submitted, then the proposed mapping, then the applied preset; `ownerValues()`), `ImportProgressController`, `ImportPresetController`.
- `resources/views/imports/` (`show`, `_mapping`, `_owner`, `_progress`, `_constant-row`), `resources/ts/imports/ImportProgress.ts` (polls and reloads).
- `app/ModelProviders/ModelClientFactory::chat(ModelRole::Extraction, $realm)` (refuses external providers for local-only realms, logs every call in `model_calls`), `ChatClient::chat($messages, $format)` with a JSON schema, `LeavesThisMachine::forRole()`.
- `app/Extraction/Extractor` (schema-constrained call, one retry with validation errors, malformed JSON as a validation error): the pattern for the suggester. `ExtractionSchema` (schema plus validator).
- `app/Realms/PersonLinks::personOf()`, `app/Querying/Tools/GraphTraversal::visibleNode()` / `app/Permissions/PermissionFilter::visibleNode()`, `app/Graph/Ontology` (`labels()`, `properties()`, `relationshipTypes()`, `endpoints()`), `app/Enrichment/EnrichmentSource` (the known external id sources).
- The `queue-extraction` worker runs queue `extraction`.

**Naming**

The row proposal (`ImportProposer`, `ProposeImportBatch`, `proposal_run`) already exists, so the new thing is called a **mapping suggestion** in code (`MappingSuggestion…`, columns `mapping_suggestion…`); the UI says "suggestion".

**Storage (Phase 1)**

- Migration `2026_12_07_900000_add_mapping_suggestion_to_import_batches`: `mapping_suggestion` JSON nullable, `mapping_suggestion_status` string nullable (`MappingSuggestionStatus`: `recognised`, `queued`, `running`, `done`, `failed`), `mapping_suggestion_reason` text nullable.
- The stored suggestion: `{description, mapping (the preset-shaped array ImportMapping accepts), reasons: {header: reason}, new_fixed: [index], dropped: [{part, reason}], owner: {node_id, relation} | null, preset_id | null}`.

**Preset recognition (Phase 1)**

- `PresetRecognition::for(ImportBatch): ?ImportPreset`: the realm's presets whose mapped headers (the keys of `columns`) are all in the batch's headers, most mapped headers first, then newest. `MappingSuggestions::begin(ImportBatch)` (Phase 4) applies it through `ImportPresets::apply()` and stores status `recognised` with the preset's name.

**Request (Phase 2)**

- `SuggestionSample::of(ImportBatch)`: headers and the first 10 stored rows, each cell cut to 200 characters.
- `SuggestionCandidates::for(User, Realm, SuggestionSample)`: the linked person (`PersonLinks` plus a visibility check), at most 20 visible `Collection` nodes of the realm by name, and per distinct sample value of each column (at most 40 lookups) the visible node `EntityMatcher::match()` finds for the labels Artist, Work, Organization, Person, Genre, Place, Collection, Event, Activity, as `{value, column, id, label, name}`.
- `MappingSuggestionPrompt::messages(sample, candidates)`: system text with the ontology (labels with properties, relationship types with allowed kinds), the external id sources (`EnrichmentSource` values) and the rules (use only these, reuse candidate ids, skip columns that fit nowhere); user message with headers, rows and candidates as JSON.
- `MappingSuggestionSchema`: the JSON schema (`description`, `columns: [{header, target: "Label.property" | "Label.external_ids" | "skip", source?, reason}]`, `edges: [{type, from, to}]`, `fixed: [{label, id?, name, type, direction: out|in, mapped}]`, `owner: {relation} | null`) and `validate()` returning errors.

**Suggester (Phase 3)**

- `MappingSuggester::suggest(ImportBatch): MappingSuggestionResult`: factory client for Extraction and the batch's realm; chat with the schema; decode and validate; one retry with the errors (Extractor's pattern); then `SuggestionToMapping::convert()`, which drops, each with a reason: unknown headers, labels, properties or sources; edges the ontology does not allow; fixed nodes whose id is not visible (`FixedNodes`) or whose type is not allowed; an owner relation not allowed from Person or with no linked person. It converts to the preset-shaped array and runs `ImportMapping::fromArray()`; when that refuses the whole, the result is invalid with its message. Model and transport failures (`RuntimeException` from the factory or client) become a failed result with the reason.

**Job, trigger and repeat (Phase 4)**

- `MappingSuggestions::begin(ImportBatch)`: recognition first; otherwise status `queued` and dispatch `SuggestImportMapping` (queue `extraction`, one try, timeout from config). Called from both upload paths of `ImportController::store()`.
- `SuggestImportMapping`: claims `queued` to `running`, runs the suggester, stores `done` with the suggestion or `failed` with the reason; never touches `mapping`, rows or the graph.
- `POST imports/{batch}/suggestion` (`imports.suggestion.store`): "Suggest again" for members who may write in the batch's realm and only while the batch is `uploaded`, `review` or `failed`; 404 otherwise, like the other import screens. `ImportProgressController` adds `suggestion` (status) to its JSON.

**Form (Phase 5)**

- `ImportBatchController::formValues()`: submitted, then the proposed mapping, then the stored suggestion, then the applied preset. `ownerValues()` uses the suggestion's owner when nothing was submitted or saved.
- `resources/views/imports/_suggestion.blade.php`: "Ithildin is suggesting a mapping…" while queued or running (with the progress poller reloading when done), "Ithildin thinks this is: {description}", "Recognised as preset {name}", the failure reason, the dropped parts, "Suggest again", and the privacy line from `LeavesThisMachine::forRole($realm, ModelRole::Extraction)`. The reason per header next to its column select; a fixed node by name marked "new". The preset name field prefilled with the description.

### Key Decisions

| Decision | Choice | Rationale |
|----------|--------|-----------|
| Model role | Extraction (no new role) | User's choice; it already has structured output and local-only routing |
| Recognition before the model | Preset by headers, no call | Cheap, deterministic, and the common case for repeat exports |
| Validation | Convert, then `ImportMapping::fromArray()` | One mapping validation for typed and suggested mappings |
| Trigger place | Controller upload paths through `MappingSuggestions::begin()` | Keeps `ImportBatches::upload()` free of model work and its many tests unaffected |
| Briefing principle | Structured rows stay deterministic; only the mapping is suggested (ADR-029) | Nothing reaches the graph without review |

### Data Model Changes

Three nullable columns on `import_batches` (forward migration only).

## Implementation Phases

### Phase 1: Suggestion storage and preset recognition
- **Goal:** a batch can hold a mapping suggestion with its status, and a preset is recognised by its headers.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** none
- **PRD criteria:** #1, #10 (storage)
- **Specs:**
  - [x] Migration adds `mapping_suggestion` (json), `mapping_suggestion_status` and `mapping_suggestion_reason` (nullable) to `import_batches`; `ImportBatch` casts the suggestion to array and the status to `MappingSuggestionStatus` (`recognised`, `queued`, `running`, `done`, `failed`).
  - [x] `PresetRecognition::for($batch)` returns the realm preset whose mapped headers are all in the batch's headers; with several, the one mapping the most headers, then the newest; null when none fits, and presets of other realms are never returned.
  - [x] A preset with a header the file lacks is not recognised, also when every other header fits.
- **Files:** `database/migrations/2026_12_07_900000_add_mapping_suggestion_to_import_batches.php`, `app/Models/ImportBatch.php`, `app/Imports/Suggestion/MappingSuggestionStatus.php`, `app/Imports/Suggestion/PresetRecognition.php`, `tests/Feature/Imports/Suggestion/PresetRecognitionTest.php`

### Phase 2: Suggestion request: sample, candidates, prompt and schema
- **Goal:** everything the model gets is built from the batch and the graph, limited and permission-filtered.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** none
- **PRD criteria:** #3, #4, #5
- **Specs:**
  - [x] `SuggestionSample::of($batch)` gives the headers and at most the first 10 stored rows, each cell cut to 200 characters; a batch with 3 rows gives 3.
  - [x] `SuggestionCandidates::for($user, $realm, $sample)` names the user's linked person (id, label, name) only when it is visible to them, at most 20 visible Collection nodes of the realm, and per distinct sample value the visible node that `EntityMatcher` matches, with the value and column; at most 40 lookups.
  - [x] Candidates never include a node of another realm, a node only a private note of someone else supports, or the linked person when it is not visible (test with two users and two realms).
  - [x] `MappingSuggestionPrompt::messages()` holds the ontology labels with their properties (no Note), the relationship types with allowed kinds (no MENTIONED_IN or SAME_AS), the `EnrichmentSource` values, the headers, the sample rows and the candidates, and no other rows (test with a 30-row batch: row 11 text is absent).
  - [x] `MappingSuggestionSchema::validate()` accepts a full valid reply and returns errors for a missing description, a column without a header or target, an unknown direction, and a non-object reply.
- **Files:** `app/Imports/Suggestion/SuggestionSample.php`, `app/Imports/Suggestion/SuggestionCandidates.php`, `app/Imports/Suggestion/MappingSuggestionPrompt.php`, `app/Imports/Suggestion/MappingSuggestionSchema.php`, `tests/Feature/Imports/Suggestion/SuggestionRequestTest.php`, `tests/Feature/Imports/Suggestion/SuggestionCandidatesTest.php`, `tests/Unit/Imports/MappingSuggestionSchemaTest.php`

### Phase 3: Suggester with validation against the ontology
- **Goal:** a model reply becomes a valid mapping suggestion, or a failure with a reason.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 1, 2
- **PRD criteria:** #5, #6, #7, #9, #11, #12 (local-only and log)
- **Specs:**
  - [x] With a fake extraction client replying a valid suggestion for the Discogs fixture (Artist.name, Work.title, Organization.name, release_id as Work.external_ids discogs, Work.kind, Work.year, MADE, RELEASED, fixed Collection by candidate id, owner OWNS), `MappingSuggester::suggest()` returns a mapping that `ImportMapping::fromArray()` accepts, the description, a reason per mapped header and owner relation OWNS with the linked person.
  - [x] Unknown label, property, header or source, an edge the ontology does not allow, a fixed id that is not a visible node of that label, and an owner relation not allowed from Person are each dropped with a reason; the rest is kept.
  - [x] A fixed node without id becomes a fixed node by name and is listed in `new_fixed`; a fixed node with a candidate id keeps id and name.
  - [x] Malformed or truncated JSON, or a schema-invalid reply, is sent back once with the errors; a valid second reply is used; a second invalid reply gives a failed result "No suggestion could be made" with the errors.
  - [x] No extraction model, a refused external provider for a local-only realm, a timeout and an HTTP error each give a failed result with the reason and no exception; a local-only realm never calls an external provider (fake HTTP asserts nothing sent).
  - [x] Each model call of a suggestion is a `model_calls` row with role extraction.
- **Files:** `app/Imports/Suggestion/MappingSuggester.php`, `app/Imports/Suggestion/MappingSuggestionResult.php`, `app/Imports/Suggestion/SuggestionToMapping.php`, `tests/Feature/Imports/Suggestion/MappingSuggesterTest.php`, `tests/Feature/Imports/Suggestion/SuggestionToMappingTest.php`

### Phase 4: Job, trigger on upload and "Suggest again"
- **Goal:** every upload is recognised or gets one queued suggestion; members may repeat it.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** Phase 3
- **PRD criteria:** #1, #2, #10, #11, #14
- **Specs:**
  - [x] Uploading a CSV that fits a realm preset (direct and after picking a sheet) applies it, stores status `recognised` with the preset id in the suggestion, and dispatches nothing (`Queue::fake`).
  - [x] Uploading a CSV that fits no preset stores status `queued` and dispatches exactly one `SuggestImportMapping` on queue `extraction`.
  - [x] The job claims `queued` to `running` (a second run exits), stores `done` with the suggestion, or `failed` with the reason; it never changes `mapping`, the rows or the graph.
  - [x] `POST imports/{batch}/suggestion` re-queues for a member who may write in the batch's realm while the batch is `uploaded`, `review` or `failed`, replacing the stored suggestion when done; a reader, a member of another realm and a batch in `proposing`, `writing` or `done` get 404.
  - [x] The progress JSON has `suggestion` with the status.
- **Files:** `app/Imports/Suggestion/MappingSuggestions.php`, `app/Imports/Suggestion/SuggestImportMapping.php`, `app/Http/Controllers/Imports/ImportController.php`, `app/Http/Controllers/Imports/MappingSuggestionController.php`, `app/Http/Controllers/Imports/ImportProgressController.php`, `routes/web.php`, `tests/Feature/Imports/Suggestion/MappingSuggestionFlowTest.php`

### Phase 5: Pre-filled mapping form
- **Goal:** the user sees and edits the suggestion in the existing form.
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** Phase 4
- **PRD criteria:** #2, #8, #9, #12 (notice), #13
- **Specs:**
  - [x] With a `done` suggestion and no proposed mapping, the form shows its columns, sources, edges, fixed nodes and owner, "Ithildin thinks this is: {description}", the reason per mapped column, "new" on a fixed node by name, and the dropped parts; a submitted or proposed mapping still wins over the suggestion.
  - [x] While `queued` or `running`, the page shows "Ithildin is suggesting a mapping…" and the poller reloads when the status changes; `failed` shows the reason above an empty form; `recognised` shows "Recognised as preset {name}".
  - [x] The page shows whether the suggestion's data leaves the machine for the realm's extraction model, and a "Suggest again" button for members who may write.
  - [x] The preset name field is prefilled with the description.
  - [x] "Suggest again" shows while the suggestion is `queued` (a lost job must be recoverable) and is hidden only while `running`; test in MappingSuggestionScreenTest for both states.
  - [ ] The privacy line names what a suggestion sends: `LeavesThisMachine::forImportSuggestion(Realm)` reuses the extraction model resolution and returns "Nothing." for a local or unconfigured model, else "Column headers, up to 10 sample rows and candidate node names go to {provider} in the {location}." plus the upstream sentence; `ImportBatchController` uses it. Tests: external extraction model shows the sentence with the provider name; a local or local-only realm shows "Nothing.".
  - [ ] Only one progress poller renders on the batch page: when the proposal progress (`_progress`) is shown, the suggestion section renders no second `[data-import-progress]` root; test that a batch with a queued proposal and a queued suggestion has exactly one.
- **Files:** `app/Http/Controllers/Imports/ImportBatchController.php`, `resources/views/imports/`, `resources/ts/imports/ImportProgress.ts`, `tests/js/imports/ImportProgress.test.ts`, `resources/scss/_imports.scss`, `tests/Feature/Imports/Suggestion/MappingSuggestionScreenTest.php`

### Phase 6: Briefing, operations docs and ADR
- **Goal:** the changed import principle and the suggestion are documented.
- **Model:** haiku
- **Ralph:** yes
- **Depends on:** none
- **PRD criteria:** #15
- **Specs:**
  - [x] The briefing's Architecture step 2 and Bulk import section say that a structured import's column mapping is suggested by the extraction model (or recognised from a preset) and reviewed by the user, while rows are mapped without an LLM.
  - [x] `docs/operations/models-and-eval.md` has an "Import mapping suggestions" section: what is sent (headers, 10 sample rows cut to 200 characters, node names and ids), the extraction role, how to keep it local (local model or local-only realm), and "Suggest again".
  - [x] ADR-029 (LLM-suggested mappings for structured imports) and its row in the ADR index.
- **Files:** `docs/briefing/ithildin-project-briefing.md`, `docs/operations/models-and-eval.md`, `docs/anvil/adrs/ADR-029-llm-suggested-mappings-for-structured-imports.md`, `docs/anvil/adrs/README.md`

## Parallelization

**Strategy:** Parallel waves
**Execution method:** Subagents
**Ralph mode:** true

- Wave 1: Phases 1, 2 and 6 (storage and recognition, the request builders, docs); disjoint files, one migration.
- Wave 2: Phase 3.
- Wave 3: Phase 4 (routes, controllers).
- Wave 4: Phase 5 (views, form values).

## Review

**Review strategy:** per-phase

Phase 2 builds the only data that leaves the machine and filters graph candidates by permission; Phase 3 decides what of a model reply is trusted.

## Out of Scope

- An LLM per row, new ontology types, Word imports, a separate model role, several sheets per batch (PRD-010 Out of Scope).
- Learning from corrections (comparing the suggestion with the final mapping is a metric, not a feature).

## Open Questions

Settled at planning (defaults chosen on the user's behalf, back-to-back run):
- The code name is "mapping suggestion" to keep it apart from the existing row proposal.
- The suggestion runs on queue `extraction`, so it waits behind running extractions instead of competing with them.
- Candidate lookups are capped at 40 and collections at 20 to keep the prompt small for local models.

## Decisions during execution

| # | Phase | Question | Decision | Why; rejected alternative | Class | By | ADR |
|---|-------|----------|----------|---------------------------|-------|----|-----|
| 1 | Planning | Open questions at planning | Defaults in Open Questions accepted on the user's behalf (back-to-back run); extraction role per the user's answer | User asked for PRD, plan and build at once | planning | Orchestrator | ADR-029 |
| 2 | 2 | How MappingSuggestionSchema validates without duplicating ExtractionSchema's checker | Extract the generic JSON Schema subset checker to app/ModelProviders/JsonSchemaValidator.php; ExtractionSchema delegates unchanged, MappingSuggestionSchema uses it | One validator for every structured model reply; rejected: subclassing ExtractionSchema (false is-a), a hand-written copy (duplication), a new app/Support module | detail | Oracle | |
| 3 | 1 | Recognition tie-break on equal header count | newest by created_at then id | plan says "then newest"; ties in created_at resolved by id; presets with empty columns are never recognised / an empty preset would match every file | detail | Builder | |
| 4 | 2 | Where the sample's headers come from | the keys of the first stored row (every stored row is keyed by all headers of the picked sheet) | no file read, and an upload always stores at least one row | detail | Builder | |
| 5 | 2 | Shape of the candidates | array {person: {id,label,name}/null, collections: [{id,label,name}], matches: [{value,column,id,label,name}]}; `SuggestionCandidates` is an injectable service | Phase 3 consumes it as plain data | detail | Builder | |
| 6 | 2 | What counts as a lookup | one distinct non-empty (column, value) pair, columns in header order then values in row order; each lookup tries all nine labels; only Matched results (no conflicts) are named, one entry per matching label | keeps the cap of 40 predictable and conflicts would name several nodes for one value | detail | Builder | |
| 7 | 2 | External id matching of sample values | a value is also tried as an external id of each EnrichmentSource whose idPattern it fits, through the same EntityMatcher::match (visible nodes only) | PRD-010 #4 names "by external id, name or alias"; a release_id column then finds the existing release | detail | Builder | |
| 8 | 2 | Collections order | by name, then id, first 20 | deterministic | detail | Builder | |
| 9 | 2 | Prompt format | system text with rules, labels ("- Label (named by x; properties: ...)"), relationship types ("- TYPE: From | From -> To") and sources ("discogs, tmdb, musicbrainz"); user message is compact JSON {headers, rows, importing_person, collections, matching_entities} / small for local models, reuses ExtractableTypes (excludes Note, SAME_AS, MENTIONED_IN) | detail | Builder | |
| 10 | 2 | Fixed node direction | "out" = the relationship runs from the mapped label to the fixed node (Work PART_OF Collection), "in" = from the fixed node to the mapped label (Organization RELEASED Work) | Phase 3's SuggestionToMapping must convert with this meaning | detail | Builder | |
| 11 | 2 | Target syntax in the schema | pattern ^(skip/[A-Za-z]+\.[A-Za-z_]+)$, optional "source" (string or null), "reason" required string, fixed "id" optional string or null, owner object {relation} or null | unknown labels/properties are Phase 3's ontology check | detail | Builder | |
| 12 | 2 | Small duplication | the label and relationship line formatting (~15 lines) is repeated from ExtractionPrompt, whose helpers are private and outside the phase; the suggestion version leaves out "(one at a time)" | not worth a shared class yet | detail | Builder | |
| 13 | 2 | JSON schema checker (Oracle answer 1) | moved to app/ModelProviders/JsonSchemaValidator.php; ExtractionSchema::validate() delegates (all 315 Extraction tests green unchanged); no separate validator unit test, the extraction and schema tests cover it | live decision 2 | detail | Builder | |
| 14 | 3 | Signature of the converter | `SuggestionToMapping::convert(ImportBatch $batch, array $reply, list<string> $headers, ?array $person): array` returning the stored suggestion shape; throws InvalidImportMapping/UnknownOntologyType when what is left is refused as a whole | the suggester already holds the sample headers and the candidates' person, no second read | detail | Builder | |
| 15 | 3 | Stored owner shape | `{node_id, relation, label}` (plan named `{node_id, relation}`); label = first mapped label (column order) the relation may point to from Person | ImportBatchOwner and Phase 5's ownerValues() need the kind; additive to the plan's shape | detail | Builder | |
| 16 | 3 | Result shape | `MappingSuggestionResult` final readonly with public `?array $suggestion` and `?string $failure`, named constructors `suggested()` / `failed()` | two states only; Phase 4's job stores done or failed from it | detail | Builder | |
| 17 | 3 | A mapping refused as a whole counts as an invalid reply | the `ImportMapping::fromArray()` message (e.g. "Map at least one column.") is a validation error that triggers the one retry, and after the second ends in "No suggestion could be made: ..." | PRD-010 #7 "one retry with the validation errors"; the model can repair it | detail | Builder | |
| 18 | 3 | Extra drops so the rest stays valid (PRD #6) | also dropped with a reason: a header mapped twice, a target already mapped by another column, a source on a non-external-id property, an external id column without source, the columns of a label without its naming column, the columns of a label no edge or fixed node connects, an edge or fixed node whose end is not a mapped label | each would otherwise make ImportMapping::fromArray() refuse the whole suggestion | detail | Builder | |
| 19 | 3 | Allowed labels and types | `ExtractableTypes` (no Note, SAME_AS, MENTIONED_IN), the same set the prompt lists; types are canonicalised (synonyms accepted) | the prompt and the check use one list | detail | Builder | |
| 20 | 3 | Fixed node by id | name taken from `FixedNodes::name()` (the node's current name), its refusal message is the drop reason | one rule for visible fixed nodes | detail | Builder | |
| 21 | 3 | `new_fixed` | indexes into `mapping.constants` of constants whose fixed node has no id | Phase 5 marks those "new" | detail | Builder | |
| 22 | 3 | Dropped part names | "Column {header}", "Edge {from} {type} {to}", "Fixed {label} {name}", "Owner" | readable on the batch page | detail | Builder | |
| 23 | 3 | Failure catch scope | only ModelNotConfigured (incl. ExternalModelRefused), ModelCapabilityMissing and ModelCallFailed (timeout, HTTP error, auth, invalid response) become failed results; a Neo4j failure still throws | plan: "model and transport failures"; a graph outage should not look like a model refusal | detail | Builder | |
| 24 | 3 | Retry wording | same RETRY text as Extractor; failure "No suggestion could be made: {errors joined by '; '}" | consistent with the extraction pattern | detail | Builder | |
| 25 | 4 | Full suite died with "Allowed memory size of 134217728 bytes exhausted" in an XLSX upload test after the merge (the test passes alone) | memory_limit 512M for the test run in phpunit.xml | Memory builds up over 3100+ tests; this also explains earlier first-run SUITE RED results; rejected: splitting the suite | detail | Orchestrator | |
| 26 | 4 | Suggestion shape when recognised | {preset_id, preset_name} | plan says preset id; name added for Phase 5 display | detail | Builder | |
| 27 | 4 | Failed run | suggestion set to null, reason stored | a failure means no suggestion; Phase 5 shows reason above an empty form | detail | Builder | |
| 28 | 4 | Suggest again while already queued/running | no second dispatch, silent redirect | avoids duplicate jobs | detail | Builder | |
| 29 | 4 | Job connection | redis-extraction, queue extraction, timeout config ithildin.extraction.timeout, like ExtractNote | existing pattern | detail | Builder | |
| 30 | 4 | Existing tests ImportScreensTest, ImportMappingFormTest, ImportScreensLayoutTest | Queue::fake([SuggestImportMapping::class]) in beforeEach; assertNothingPushed became assertNotPushed(ProposeImportBatch); the preset test now expects automatic recognition of the second upload | upload now dispatches the job (sync queue ran it with the fake model driver) | detail | Builder | |
| 31 | 4 | Unreadable-preset (InvalidImportMapping on apply) | falls back to queueing a suggestion |  | detail | Builder | |
| 32 | 4 | Review: Suggest again does nothing for a batch stuck at queued after a lost job | re-dispatch unless running; the job's claim stops a duplicate run (overrides the builder's queued-or-running skip) | a lost job would block suggestions for that batch forever | detail | Orchestrator | |
| 33 | 5 | Order of form values | submitted, proposed mapping, done suggestion, applied preset | plan | detail | Builder | |
| 34 | 5 | Reason per column | extra "Why" column in the mapping table | next to the target select | detail | Builder | |
| 35 | 5 | "new" marker and prefilled preset name only when the suggestion actually fills the form (no submitted values, no batch mapping) | otherwise indexes could not match |  | detail | Builder | |
| 36 | 5 | Suggestion section only inside the mayWrite block; hidden from readers | PRD #14 |  | detail | Builder | |
| 37 | 5 | Poller | new data-suggestion-status attribute; keeps polling while progress.suggestion is queued/running | no change for other roots | detail | Builder | |
| 38 | 5 | Suggest again hidden while queued/running | controller no-ops anyway |  | detail | Builder | |
| 39 | 5 | Privacy line | "Leaves this machine: {LeavesThisMachine::forRole text}", hidden when recognised (no model call) |  | detail | Builder | |
| 40 | 5 | Owner from suggestion | node_id/relation/label of stored owner, only when the batch has no saved owner |  | detail | Builder | |
| 41 | 5 | Full Imports filter showed 9 Neo4j test failures (ImportOwnerTest etc.) that pass alone; shared neo4j-test is used by parallel lanes, not caused by this phase |  |  | detail | Builder | |
| 42 | 5 | Phase check: Suggest again hidden while queued conflicts with the re-dispatch decision | show it while queued, hide only while running | lost jobs must be recoverable from the screen | detail | Oracle | |
| 43 | 5 | Phase check: privacy line uses the extraction role's generic text | a suggestion-specific sentence through LeavesThisMachine::forImportSuggestion | the user should see exactly what a suggestion sends | detail | Oracle | |

## Amendment Log

| Date | Phase | Change | Reason | ADR |
|------|-------|--------|--------|-----|
