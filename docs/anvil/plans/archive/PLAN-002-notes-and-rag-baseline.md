# PLAN-002: Notes and RAG baseline

**Created:** 2026-12-04
**Status:** Complete
**Author:** Bas de Kort
**PRDs:** PRD-002

## PRD References

| PRD | Title | Status |
|-----|-------|--------|
| [PRD-002](../../prds/PRD-002-notes-and-rag-baseline.md) | Notes and RAG baseline | Approved |

## Problem Statement

PLAN-001 delivered the stack, sign-in and realms, but nothing can be captured or asked yet. PRD-002 (roadmap phase 1) adds immutable notes with offline capture, the single provider factory with the `ollama` driver, embeddings in Neo4j, the first version of the single permission filter, plain RAG with cited answers, and the eval harness whose first run becomes the baseline for every later phase.

## Acceptance Criteria

Derived one-to-one from PRD-002:

1. Submitting text creates exactly one note in the active realm with author, visibility and `created_at`; empty or whitespace-only text is rejected (PRD 1).
2. No route updates or deletes a note; the `Note` model refuses updates and deletes after creation (PRD 2).
3. A note captured offline reaches the server after reconnecting; replaying the same sync request creates no second note (PRD 3).
4. The factory returns the seeded "Ollama local" default for a realm without override, a realm override wins, and a role whose model lacks the capability throws a clear error (PRD 4).
5. The `ollama` driver maps embedding and chat requests to the right Ollama HTTP calls and back; a timeout or non-2xx response becomes a typed exception (faked HTTP) (PRD 5).
6. Every model call writes one log row with realm, role, provider, model, duration and success or failure (PRD 6).
7. After capture a queued job writes the `Note` node with its embedded chunks and `realm_id`; a failing embedding call is retried and the notes list shows the note as failed after the last retry (PRD 7).
8. `php artisan ithildin:rebuild-notes` recreates every `Note` node and embedding from PostgreSQL; the vector search returns the same top-k for a fixed question afterwards (PRD 8).
9. A vector search in realm A never returns a realm B note, also when that note is the closest match (PRD 9).
10. A `private` note is returned only to its author and to global admins, in search and in Ask citations (PRD 10).
11. Ask returns an answer and the cited note ids; every cited id was retrieved and is visible to the caller (PRD 11).
12. When nothing is retrieved above the similarity threshold, the query model is not called and the user sees that no matching notes were found (PRD 12).
13. `php artisan ithildin:eval` loads the fixture notes into the eval realm, runs every question, prints recall@k per question type and stores the run with its answers; two runs give two comparable runs (PRD 13).
14. The eval file holds 30 questions across the eight briefing question types, and a first run is stored as the baseline (PRD 14).

## Technical Design

### Approach

Everything is own code on top of what PLAN-001 built. Reused: `App\Graph\Neo4jConnection` (the single Neo4j client), `App\Realms\RealmAccess` and `ActiveRealmResolver` (who may be in which realm, the active realm), `RealmColumnAudit` with `config('ithildin.global_tables')` (every new realm-scoped table gets a non-null `realm_id` FK, global tables are added to the allowlist), the `queue` service on Redis, the PWA `ShellWorker` and the `shell` layout and SCSS tokens from `docs/design/theme.css`.

New modules:

| Module | Holds |
|--------|-------|
| `app/Notes/` | `NoteCapture` (validation, idempotent `client_id`, write rule), `NoteVisibility` and `NoteOrigin` enums, `Chunker`, `NoteEmbedder`, `EmbedNote` job, `NoteGraphWriter` |
| `app/ModelProviders/` | `ModelRole` enum, `ModelClientFactory`, `DriverRegistry`, contracts `EmbeddingsClient` and `ChatClient`, the logging decorators, `Drivers/OllamaDriver`, typed exceptions (`ModelCallFailed` with `ModelTimeout`, `ModelHttpError`, `ModelResponseInvalid`; `ModelCapabilityMissing`, `ModelNotConfigured`) |
| `app/Permissions/` | `PermissionFilter`: one rule, rendered as an Eloquent constraint for PostgreSQL reads and as a Cypher condition with parameters for Neo4j reads |
| `app/Retrieval/` | `NoteSearch` (top-k notes), `RagAnswerer` (Ask), `Answer` and `NoteHit` value objects |
| `app/Eval/` | fixture loader, runner, recall@k, run storage and report |

**Notes stay immutable.** The `notes` row is never touched after insert; the derived embedding status lives in its own realm-scoped table `note_embeddings` (`note_id`, `realm_id`, `status` `pending`/`embedded`/`failed`, `provider_model_id`, `attempts`, `error`, `embedded_at`).

**Provider data.** Global tables `model_providers` (name, driver, base URL, encrypted API key, enabled, data location), `provider_models` (provider, model name, capabilities: `embeddings`, `dimensions`, `structured_output`, `tool_calling`, `context_size`, plus optional `document_prefix` / `query_prefix` for embedding models such as `nomic-embed-text`) and `model_role_defaults` (one row per role). Realm-scoped `realm_model_settings` (realm, role, model; unique per realm and role) and `model_calls` (the call log). A data migration seeds "Ollama local" (`http://ollama:11434`) with an embeddings model and a chat model, names and dimension taken from `config('ithildin.ollama')` (defaults `nomic-embed-text`, 768 dimensions; `qwen3:4b` for query and extraction), and sets it as the default for all three roles.

**Factory.** `ModelClientFactory::embeddings(Realm)` and `::chat(ModelRole, Realm)` resolve: realm override (when its provider is enabled), else the role default; check the role's required capability (`embeddings` → embeddings, `query` → tool calling, `extraction` → structured output); ask `DriverRegistry` for the driver of the provider; wrap the client in a decorator that writes one `model_calls` row per call, success or failure, and rethrows. Nothing else in the app names a vendor. In the test suite the registry resolves every driver to `Tests\Support\FakeModelDriver` (deterministic token-hash embeddings with the model's dimension, scripted chat replies), and stray HTTP is forbidden; only the Ollama driver tests use the real driver against `Http::fake()`.

**Graph shape.** `(:Note {id, realm_id, author_id, visibility, created_at})` and `(:NoteChunk {id, note_id, realm_id, author_id, visibility, position, start, length, embedding, embedding_model_id})-[:CHUNK_OF]->(:Note)`. Every note has at least one chunk; long notes are split by `Chunker` into overlapping chunks on word boundaries (`config('ithildin.chunking')`, 1500 characters, 200 overlap). Chunks carry `realm_id`, `author_id` and `visibility` copied from the note so the permission filter applies on the chunk itself. Text is not stored in Neo4j: chunks hold offsets, and the text is read from PostgreSQL through the same permission filter (PostgreSQL stays the only text source, and Ask gets a second permission check for free). `NoteGraphWriter` merges the note node and replaces its chunks in one transaction, so writing twice is idempotent.

**Vector search filters before ranking.** Neo4j 5 Community's vector index (`db.index.vector.queryNodes`) returns an approximate top-k first and can only be filtered afterwards, which breaks the PRD rule that the permission filter applies before ranking (and would return fewer than k hits in a small realm next to a large one). `NoteSearch` therefore matches the chunks the permission filter allows (`realm_id`, visibility, current `embedding_model_id`), scores them with exact `vector.similarity.cosine`, keeps the best chunk per note, drops scores below `config('ithildin.retrieval.min_similarity')` and returns the top `k` notes. This is exact and fine for tens of thousands of chunks; no vector index is created in this phase. This reinterprets the PRD's "with a vector index" and gets an ADR in Phase 5; the revisit trigger is Cypher 25's filtered `SEARCH` clause or a realm big enough to make the scan slow.

**Permission filter, first version.** Input: user and realm. A user who may not be in the realm (`RealmAccess`) sees nothing. Inside the realm: every `shared` note, plus `private` notes the user authored; global admins see all notes, private included. PRD-003 extends this same class with roles.

**Ask.** `RagAnswerer::ask(User, Realm, question)`: embed the question with the model's query prefix, run `NoteSearch`; with no hits, return a "no matching notes" answer without calling the query model. Otherwise send the query model a system prompt that allows only the given notes, each labelled with its id, and request JSON (`answer`, `cited_note_ids`) through the structured output format. Cited ids not among the retrieved notes are dropped. Malformed JSON gives a typed failure that the screen shows as "could not answer", never an uncited answer.

**Offline capture.** The capture form is progressively enhanced: without JS it posts normally; with JS, `OfflineCaptureQueue` (IndexedDB) stores every note with a client-generated UUID first, then `NoteSync` posts queued notes as JSON to `POST /notes` with the CSRF token of the current page, on submit, on page load and on the `online` event. `201` (new) and `200` (replay of a known `client_id`) remove the note from the queue; network errors and `419` keep it for the next attempt; `403` and `422` mark it rejected and show it. The service worker serves the last successful `/` page from the cache when a navigation fails, so the form opens without a connection. The TypeScript logic gets unit tests with Vitest (`fake-indexeddb`), a new dev dependency recorded in an ADR in Phase 3.

**Eval.** `evals/questions.json` (id, type from the eight briefing types, question, expected answer, expected fixture note ids) and `evals/fixtures/notes.json` (fixed UUIDs, text, visibility, `created_at`, author key). `ithildin:eval` makes sure the realm "Eval" exists, inserts missing fixture notes (immutable, skipped when present), embeds what is not embedded with the realm's current model, runs every question through `RagAnswerer` and stores `eval_runs` (realm, models, k, threshold, `is_baseline`, timestamps) and `eval_answers` (question id, type, answer, retrieved ids, cited ids, recall, `judgement` null until judged). Recall@k per question is |expected ∩ retrieved| / |expected|; questions without expected notes (discovery) count as `n/a`, not as zero. The first run without an existing baseline becomes the baseline; `--baseline` makes a later run the baseline. `ithildin:eval-judge {run}` asks correct / partially correct / wrong per answer; `ithildin:eval-report {run} [other]` prints recall and judgements per type side by side.

### Affected Components

| Component | Action | Description |
|-----------|--------|-------------|
| `database/migrations/` | Create | `notes`, `note_embeddings`, provider tables, seed of "Ollama local", `model_calls`, `realm_model_settings`, `eval_runs`, `eval_answers` |
| `app/Models/` | Create | `Note`, `NoteEmbedding`, `ModelProvider`, `ProviderModel`, `ModelRoleDefault`, `RealmModelSetting`, `ModelCall`, `EvalRun`, `EvalAnswer` |
| `app/Notes/`, `app/ModelProviders/`, `app/Permissions/`, `app/Retrieval/`, `app/Eval/` | Create | See Approach |
| `app/Graph/` | Modify | `NoteGraphWriter` uses `Neo4jConnection` |
| `app/Console/Commands/` | Create | `RebuildNotesCommand`, `ReembedCommand`, `EvalCommand`, `EvalJudgeCommand`, `EvalReportCommand` |
| `app/Http/Controllers/Notes/`, `app/Http/Controllers/AskController.php` | Create | Capture, list, show, Ask |
| `config/ithildin.php` | Modify | `global_tables`, `ollama`, `chunking`, `retrieval` |
| `resources/views/`, `resources/scss/`, `resources/ts/` | Create / Modify | Capture screen, notes list, note page, Ask screen, offline queue and sync, service worker fallback |
| `tests/Support/`, `tests/TestCase.php` | Create / Modify | Fake model driver, Neo4j cleanup helper |
| `evals/` | Create | Questions and fixture notes |
| `Makefile`, `CLAUDE.md`, `docs/operations/` | Modify | `test-js`, `models`, `eval`, `rebuild-notes`, `reembed` |

### Data Flow

```mermaid
sequenceDiagram
  participant P as PWA
  participant Q as IndexedDB queue
  participant A as App
  participant PG as PostgreSQL
  participant R as Redis queue
  participant O as Ollama
  participant N as Neo4j
  P->>Q: store note with client_id
  Q->>A: POST /notes (on submit, load, online)
  A->>PG: insert note once per (author, client_id)
  A-->>R: EmbedNote (after commit)
  R->>O: embed chunks (factory, logged)
  R->>N: MERGE Note, replace NoteChunks
  R->>PG: note_embeddings status
  P->>A: POST /ask
  A->>O: embed question
  A->>N: permission-filtered exact cosine top-k
  A->>PG: note text through the permission filter
  A->>O: chat with the retrieved notes only (JSON)
  A-->>P: answer with cited notes
```

### Edge Cases & Error Handling

- Empty, whitespace-only or over-long text (over 20,000 characters): `422`, no note.
- Visibility missing defaults to `shared`; an unknown value is rejected.
- Capture into a realm the user may not be in, also from an offline note captured before access was lost: `403`, the queue marks the note rejected.
- Replay of a known `client_id` by the same author: `200` with the existing note, also when the text differs; the same `client_id` from another author is a separate note.
- Save or delete on an existing `Note` throws; there are no update or delete routes.
- Realm override pointing at a disabled provider: falls back to the role default. No default for a role: `ModelNotConfigured`. Model without the role's capability: `ModelCapabilityMissing` naming role, model and capability.
- Ollama timeout, connection refused, non-2xx, missing fields, wrong embedding count or dimension: typed exceptions, never an empty result; each still writes a failed `model_calls` row.
- Embedding job fails: retried (3 tries, backoff); after the last try `note_embeddings.status = failed` with the error, and the list shows it as failed.
- Chunks embedded with an older model are ignored by search until re-embedded.
- Rebuild on an empty Neo4j and rebuild run twice give the same graph.
- Search in a realm with no notes, or all below threshold: empty result; Ask then does not call the query model.
- Realm B note nearest to the question: never returned in realm A. Another user's private note nearest: never returned or cited; global admin does see it.
- The query model cites an id that was not retrieved: dropped. Returns malformed JSON or no answer: typed failure, shown as "could not answer".
- Eval with a question referencing an unknown fixture id: the command fails before running. Fixture loaded twice: no duplicate notes. Discovery questions without expected notes: recall `n/a`.

## Implementation Phases

### Phase 1: Immutable notes and capture endpoint
- **Goal:** Notes can be captured into a realm through one endpoint, exactly once per client id, and listed through the first permission filter.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** none
- **PRD criteria:** 1, 2, 3 (server side), 10 (list)
- **Specs:**
  - [x] Migration `notes` (uuid primary key, `realm_id` non-null FK, `author_id` FK to users, `text`, `visibility`, `origin`, `client_id`, `created_at`; unique `(author_id, client_id)`) passes the realm column schema test; `NoteVisibility` (`shared`, `private`) and `NoteOrigin` (`capture`) enums.
  - [x] The `Note` model throws on save of an existing note and on delete; creating a note works.
  - [x] `NoteCapture` creates one note in the given realm with author, visibility (default `shared`) and origin `capture`; empty, whitespace-only and over-20,000-character text are rejected with a validation error.
  - [x] `NoteCapture` returns the existing note, without creating a second one, when the same author sends a known `client_id` (also with different text); another author with the same `client_id` gets a new note.
  - [x] `NoteCapture` refuses a realm the user may not be in (by `RealmAccess`) and creates nothing.
  - [x] `POST /notes` (auth) accepts form posts (redirect back with a status message, realm = active realm) and JSON (`client_id`, `text`, `visibility`, `realm_id`; `201` new, `200` replay, `403` foreign realm, `422` invalid); there are no update or delete routes for notes.
  - [x] `PermissionFilter` constrains an Eloquent note query to the realm when the user may be in it (none otherwise), returning shared notes plus the user's own private notes, and every note for a global admin.
- **Files:** `database/migrations/2026_12_04_100000_create_notes_table.php`, `app/Models/Note.php`, `database/factories/NoteFactory.php`, `app/Notes/`, `app/Permissions/`, `app/Http/Controllers/Notes/NoteController.php`, `routes/web.php`, `tests/Feature/Notes/`, `tests/Feature/Permissions/`

### Phase 2: Provider factory and the ollama driver
- **Goal:** Every model call goes through one factory that resolves role and realm to a logged client; the Ollama driver speaks the real API.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** none
- **PRD criteria:** 4, 5, 6
- **Specs:**
  - [x] Migrations for `model_providers`, `provider_models`, `model_role_defaults` (global, added to `config('ithildin.global_tables')`), `realm_model_settings` and `model_calls` (realm-scoped); the realm column schema test stays green. API keys are encrypted casts.
  - [x] A data migration seeds "Ollama local" (`ollama`, `http://ollama:11434`, local, enabled) with the embeddings model (`embeddings`, `dimensions`, `document_prefix` `search_document: `, `query_prefix` `search_query: `) and the chat model (`structured_output`, `tool_calling`, `context_size`) from `config('ithildin.ollama')`, and makes it the default for `embeddings`, `query` and `extraction`; running it on a database that already has the provider adds nothing.
  - [x] `ModelClientFactory` returns the default model's client for a realm without override, the override's client when set, and the default when the override's provider is disabled; `ModelNotConfigured` without a default; `ModelCapabilityMissing` (naming role, model, capability) when the resolved model lacks the role's capability.
  - [x] `OllamaDriver` embeddings: `POST {base}/api/embed` with model and inputs (document or query prefix applied), returns one vector per input; a wrong count or dimension raises `ModelResponseInvalid` (tested with `Http::fake`).
  - [x] `OllamaDriver` chat: `POST {base}/api/chat` with model, messages, `stream: false` and an optional JSON schema `format`, returns the message content; a timeout raises `ModelTimeout`, a non-2xx response `ModelHttpError` with status, a missing message `ModelResponseInvalid`.
  - [x] Every call through a factory client writes exactly one `model_calls` row (realm, role, provider, model, duration in ms, success, error class and message on failure) and rethrows failures unchanged.
  - [x] In the test suite `DriverRegistry` resolves every driver to `Tests\Support\FakeModelDriver` (deterministic token-hash embeddings of the model's dimension, scripted or failing chat replies) and stray HTTP requests fail the test; driver tests can still build the real `OllamaDriver`.
  - [x] `ModelCallLog::record()` never lets a failing log write change the call's outcome: the insert runs inside `DB::transaction()` (a savepoint when nested), a write failure goes to `report()` and is swallowed, a successful result is still returned and a model failure is rethrown unchanged; tested by forcing the insert to fail (FK on an unknown realm id), with `Exceptions::fake()`, and inside an outer transaction a later query still succeeds.
  - [x] `OllamaDriver::chat()` sends `options: {num_ctx: context_size}` when the provider model's `context_size` is a positive integer and no `options` key otherwise (exact-body test updated, one test without `context_size`); the default `ithildin.ollama.chat_context_size` drops from 32768 to 8192 (decision 52).
- **Files:** `database/migrations/2026_12_04_200000_create_model_provider_tables.php`, `database/migrations/2026_12_04_200001_seed_ollama_local_provider.php`, `app/Models/ModelProvider.php`, `app/Models/ProviderModel.php`, `app/Models/ModelRoleDefault.php`, `app/Models/RealmModelSetting.php`, `app/Models/ModelCall.php`, `app/ModelProviders/`, `app/Providers/AppServiceProvider.php`, `config/ithildin.php`, `tests/Support/FakeModelDriver.php`, `tests/TestCase.php`, `tests/Feature/ModelProviders/`

### Phase 3: Capture screen and offline capture
- **Goal:** The mobile-first capture screen and notes list, with notes typed offline queued on the device and synced exactly once.
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** Phase 1
- **PRD criteria:** 1, 3, notes list
- **Specs:**
  - [x] Vitest with `fake-indexeddb` runs the TypeScript unit tests through `npm run test` and a new `make test-js` target (Makefile and CLAUDE.md updated); ADR for the dependency.
  - [x] `OfflineCaptureQueue` stores a note (client UUID, text, visibility, realm id, captured at) in IndexedDB, lists pending notes oldest first, removes synced ones and marks rejected ones; it survives a reopen.
  - [x] `NoteSync` posts each pending note as JSON with the page's CSRF token: `201` and `200` remove it, a network error or `419` keeps it and stops the round, `403` and `422` mark it rejected; two concurrent sync rounds never post the same note twice.
  - [x] Capture form on `/` (design: Main, Desktop-Home "New note"): textarea, active realm shown, Shared/Private toggle, Save note; with JS a submit goes through the queue and sync (on submit, page load and `online`), shows "Saved", "Saved on this device, will sync" or the rejection, and keeps a draft in `localStorage` until saved ("Draft saved on this device"); without JS it posts the form.
  - [x] The service worker caches the last successful `/` response and serves it when a navigation to `/` fails, falling back to `/offline` otherwise.
  - [x] "Recent notes" on `/` (five newest) and `/notes` (all, newest first, paginated) list the active realm's notes through `PermissionFilter`, with text excerpt, author, date and a lock for private notes.
  - [x] Make the full suite green after merging Phase 3: `make test-js` fails with 10 unhandled rejections from the `navigate` helper in `tests/js/ShellWorker.test.ts` (the default `Promise.reject(new Error('not handled'))` is created eagerly and never handled); make the helper reject only when the worker did not respond, without changing what the tests assert.
  - [x] The service worker deletes the cached `/` when it sees a POST navigation to `/logout` (before the request goes out) and when an online `/` comes back redirected; Vitest: logout drops the cached home, an offline `/` afterwards gets `/offline`, a redirected `/` drops it, the IndexedDB queue is untouched.
  - [x] The capture form carries `data-user-id`; queued entries store `authorId`; `NoteSync` posts only the signed-in user's entries and does not sync without a user id (entries without `authorId` are skipped, never posted); the draft key is `ithildin.capture.draft.{userId}`.
  - [x] After a JS submit or sync round that saved at least one note (SyncResult.synced > 0), CaptureForm refreshes the "Recent notes" section: home.blade.php marks the section body with `data-recent-notes`, CaptureForm fetches `/` (same-origin, Accept text/html) and replaces that element's contents with the same element from the response; a failed fetch leaves the list as it was. Vitest: a 201 sync replaces the list with the fetched markup, a network error or a round with synced 0 does not fetch, a failed fetch keeps the old list.
  - [x] Refused notes become recoverable and dismissable: the `data-capture-rejected` list is preceded by a "Not saved" heading that is only rendered while the list has items, and each item gets two buttons, "Edit" (puts the refused text back into the textarea, saves it as the draft and removes the entry from the queue) and "Dismiss" (removes the entry from the queue); both re-render the list. Vitest for both buttons and for the heading hiding when the list is empty.
  - [x] The live region stops announcing on every keystroke: CaptureForm sets "Draft saved on this device" only when the feedback does not already show that message, so typing does not rewrite the `role="status"` text on each input event. Vitest: ten input events change the feedback text once.
  - [x] The textarea carries `maxlength="20000"` (the value of `NoteCapture::MAX_LENGTH`, passed to the view rather than hard-coded), so an over-long note is stopped on the device instead of being cleared from the form and refused after sync. Feature test asserts the attribute on `/`.
- **Files:** `package.json`, `package-lock.json`, `vitest.config.ts`, `resources/ts/notes/`, `resources/ts/pwa/ShellWorker.ts`, `resources/ts/app.ts`, `tests/js/`, `resources/views/home.blade.php`, `resources/views/notes/`, `resources/scss/_capture.scss`, `resources/scss/_notes.scss`, `resources/scss/app.scss`, `app/Http/Controllers/Notes/NoteListController.php`, `app/Http/Controllers/HomeController.php`, `routes/web.php`, `Makefile`, `CLAUDE.md`, `docs/anvil/adrs/`

### Phase 4: Embedding pipeline and rebuild
- **Goal:** Every captured note is chunked, embedded through the factory and written to Neo4j; the Neo4j side is rebuildable and re-embeddable from PostgreSQL.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** Phase 1, 2
- **PRD criteria:** 7, 8 (command), re-embedding
- **Specs:**
  - [x] Tests that touch Neo4j use a helper that empties the `neo4j-test` graph before each test.
  - [x] `Chunker` returns one chunk for a short text and overlapping chunks on word boundaries (configured size and overlap) for a long one, each with position, start and length that cover the whole text.
  - [x] Migration `note_embeddings` (realm-scoped) and `NoteEmbedding` model; a note without a row counts as `pending`.
  - [x] `NoteGraphWriter` merges `(:Note)` with id, `realm_id`, `author_id`, visibility, `created_at`, and replaces its `(:NoteChunk)-[:CHUNK_OF]->` nodes (offsets, copied `realm_id`/`author_id`/visibility, embedding, `embedding_model_id`) in one transaction; writing the same note twice leaves one note node and one set of chunks.
  - [x] `NoteEmbedder` embeds a note's chunks with the realm's embeddings client (document prefix) and writes them, setting status `embedded`, the model and `embedded_at`.
  - [x] Capturing a note dispatches `EmbedNote` after commit; the job retries a failing call (3 tries, backoff) and after the last try sets status `failed` with the error.
  - [x] `php artisan ithildin:rebuild-notes [--realm=]` removes the `Note` and `NoteChunk` nodes in scope and re-embeds every note in scope from PostgreSQL; running it twice gives the same graph.
  - [x] `php artisan ithildin:reembed {model}` re-embeds every note of the realms whose embeddings client resolves to that provider model, and reports the count per realm.
  - [x] `NoteCapture` catches and `report()`s a failing `EmbedNote` dispatch and still returns the committed note; a replay (early lookup or unique-violation fallback) of a note whose status is still pending dispatches `EmbedNote` again, an embedded or failed note dispatches nothing.
  - [x] `ithildin:rebuild-notes` no longer clears first: it re-embeds note by note (a failing note keeps its nodes and is marked failed), then `NoteGraphWriter::prune(?realmId)` removes in-scope `Note` nodes missing from PostgreSQL, chunks without a note and, without `--realm`, nodes of no realm; it prunes even after failures and exits non-zero; with the provider failing the old nodes survive; twice or on an empty graph gives the same graph ([ADR-008](../../adrs/ADR-008-rebuild-notes-by-re-embedding-then-pruning.md)).
  - [x] `EmbedNote::failed()` records `$this->attempts()`, `RealmEmbedder` records 1, and a successful embed resets `attempts` to 0.
  - [x] The unique-violation replay test in `tests/Feature/Embedding/EmbedNoteTest.php` reproduces the race without subclassing `NoteCapture` (for example a clashing row inserted from a DB listener), and `NoteCapture::existing()` is private again (CLAUDE.md: never mock the app's own classes).
- **Files:** `database/migrations/2026_12_04_300000_create_note_embeddings_table.php`, `app/Models/NoteEmbedding.php`, `app/Notes/Chunker.php`, `app/Notes/NoteEmbedder.php`, `app/Notes/EmbedNote.php`, `app/Notes/NoteCapture.php`, `app/Graph/NoteGraphWriter.php`, `app/Console/Commands/RebuildNotesCommand.php`, `app/Console/Commands/ReembedCommand.php`, `tests/Support/RefreshesGraph.php`, `tests/Feature/Embedding/`

### Phase 5: Permission-filtered vector search and Ask
- **Goal:** Top-k notes by meaning with the permission filter inside the query, and RAG answers that cite only retrieved, visible notes.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 4
- **PRD criteria:** 8, 9, 10, 11, 12
- **Specs:**
  - [x] `PermissionFilter` renders a Cypher condition with parameters for a chunk alias (realm, visibility, author, global admin) that matches the Eloquent rule, and a match-nothing condition for a realm the user may not be in.
  - [x] `NoteSearch` returns the top-k notes in the active realm by exact cosine similarity over permitted chunks of the realm's current embeddings model (best chunk per note, threshold applied), with score and chunk; ADR for exact search instead of a vector index.
  - [x] Realm isolation: a realm B note with exactly the question's text is never returned in realm A, also when realm A has no other notes.
  - [x] Private notes: another user's private note that matches best is not returned; its author and a global admin do get it.
  - [x] Chunks embedded with a model other than the realm's current one are ignored.
  - [x] After `ithildin:rebuild-notes`, a fixed question returns the same top-k ids in the same order as before.
  - [x] `RagAnswerer` sends the query model only the retrieved notes (text read through `PermissionFilter`) with their ids and a JSON schema, and returns the answer with the cited ids that were retrieved; ids that were not retrieved are dropped.
  - [x] With no note above the threshold, `RagAnswerer` returns "no matching notes" and the query model is not called (no `model_calls` row for `query`).
  - [x] Malformed or empty JSON from the query model, or a failed call, gives a typed failure instead of an answer.
  - [x] `RagAnswerer` keeps the prompt within a character budget from the query model's `context_size` (x3 chars per token, minus a reserve of 25% or 1,024 tokens, whichever is larger; `ithildin.retrieval.fallback_context_size` 8192 without one): notes whole in retrieval order while they fit, the first that does not fit cut to a window around its best chunk if that chunk fits, later notes left out, the top note always included; notes left out are removed from `hits` and the allowed citations ([ADR-010](../../adrs/ADR-010-context-budget-for-rag-answers.md)). Tests: short notes sent in full; five 20,000-character notes with a small `context_size` stay within the budget; the cut note contains its best chunk; a dropped note cannot be cited and is not in hits.
  - [x] `RagAnswerer` normalises cited ids before intersecting (trim, strip surrounding `[]`, case-insensitive, mapped back to the retrieved id, deduplicated); an unretrieved id is still dropped and an empty `cited_note_ids` returns the answer without citations.
  - [x] `ContextBudget`: a cut note is labelled `[id] (excerpt)` with the marker counted, and the system prompt explains excerpts (citation normalisation still maps the id); the question's character length is subtracted from the note budget (floor 0, the top note still included); a `context_size` that is null or <= 0 falls back to `ithildin.retrieval.fallback_context_size` (decision 52).
- **Files:** `app/Permissions/PermissionFilter.php`, `app/Retrieval/`, `config/ithildin.php`, `tests/Feature/Retrieval/`, `docs/anvil/adrs/`

### Phase 6: Ask screen, note page and statuses
- **Goal:** The Ask screen shows cited answers, every note has a permission-checked page, and the notes lists show the embedding status.
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** Phase 3, 5
- **PRD criteria:** 7 (list status), 11, 12 (screens)
- **Specs:**
  - [x] `GET /ask` and `POST /ask` (design: Ask): question field "Ask the {realm} realm", the answer, and "Sources" with date and excerpt linking to each cited note; "No matching notes found" and "Could not answer" states; the realm and model location ("Family · local") in the header; the Ask navigation item is live. `POST /ask` validates the question as required, string, at most 2000 characters (422 with a field error), with a test.
  - [x] `GET /notes/{note}` shows the note through `PermissionFilter`: `404` for a note in another realm or another user's private note, visible to its author and to global admins.
  - [x] The recent notes and `/notes` show the status per note: "Embedding" (pending), "Searchable" (embedded) and "Failed".
  - [x] Desktop Home's Ask card posts to `/ask`.
  - [x] In `resources/views/notes/_rows.blade.php` the note text cell links to `route('notes.show', $note->id)` (lock icon and excerpt inside the link, styled with the existing tokens, visible focus), so the recent notes on Home and `/notes` open the note page; today the page is only reachable from Ask sources and a note longer than the 140-character excerpt cannot be read anywhere else. Test in `tests/Feature/Notes/NoteListTest.php`: both Home and `/notes` render an `href` to `/notes/{id}` for each listed note.
  - [x] The answer on the Ask screen keeps the model's line breaks: `.ask__text` in `resources/scss/_ask.scss` gets `white-space: pre-line`, so a multi-paragraph or listed answer no longer collapses into one run-on paragraph (escaping stays as it is).
  - [x] Ask shows that it is working while a local model answers (often 10 to 30 seconds on the 6 GB GPU): a small `resources/ts` module (wired in `app.ts`) enhances every `.ask__form` (Ask screen and the Home Ask card) so that on submit the button is disabled, the form gets `aria-busy="true"` and a `role="status"` line in the form reads "Searching your notes…"; a second submit is ignored. Without JS the form posts as now. Vitest test: submitting a form with a non-empty question disables the button, sets `aria-busy` and the status text; a form whose question fails native validation does not.
- **Files:** `app/Http/Controllers/AskController.php`, `app/Http/Controllers/Notes/NoteShowController.php`, `routes/web.php`, `resources/views/ask/`, `resources/views/notes/`, `resources/views/home.blade.php`, `resources/views/layouts/partials/navigation.blade.php`, `resources/scss/_ask.scss`, `resources/scss/_notes.scss`, `resources/scss/app.scss`, `resources/ts/ask/AskForm.ts`, `resources/ts/app.ts`, `tests/Feature/Ask/`, `tests/Feature/Notes/NoteListTest.php`, `tests/js/AskForm.test.ts`

### Phase 7: Eval harness and baseline
- **Goal:** The eval set and the commands that run, judge and compare it, the operational make targets, and the recorded baseline.
- **Model:** opus
- **Ralph:** no
- **Depends on:** Phase 6
- **PRD criteria:** 13, 14
- **Specs:**
  - [x] Migrations `eval_runs` and `eval_answers` (realm-scoped) with their models.
  - [x] `evals/fixtures/notes.json` (fixed UUIDs) and `evals/questions.json` with 30 questions across the eight question types (at least two each), each with expected answer and expected fixture note ids (empty only for discovery); a test validates the files: 30 questions, all eight types, every referenced id exists.
  - [x] The fixture loader creates the realm "Eval" if missing and inserts missing fixture notes only; loading twice creates no duplicates.
  - [x] Recall@k: |expected ∩ retrieved top-k| / |expected| per question, averaged per type; questions without expected notes count as `n/a`.
  - [x] `php artisan ithildin:eval` loads and embeds the fixture, runs every question through `RagAnswerer`, prints recall@k per type with k and the models, and stores the run with its answers; the first run without a baseline becomes the baseline, `--baseline` marks a later one; a second run is a separate, comparable run (fake client in tests).
  - [x] `ithildin:eval-judge {run}` records correct / partially correct / wrong per unjudged answer; `ithildin:eval-report {run} [other]` prints recall and judgements per type side by side.
  - [x] Make targets `models` (pull the configured Ollama models), `eval`, `rebuild-notes` and `reembed MODEL=`, documented in CLAUDE.md and `docs/operations/models-and-eval.md`.
  - [x] `OllamaDriver::chat()` always sends `"think": false` in the `/api/chat` payload, with or without `format`; the driver test asserts it in both cases and the existing payload assertions stay green (decision 72).
  - [x] `CouldNotAnswer::malformedReply($raw, array $hits)` carries the hits sent to the query model (public readonly `hits`, empty for `callFailed`); `RagAnswerer` passes the fitted hits when `reply()` rejects; `EvalRunner` stores them as `retrieved_note_ids` and computes recall from them (a `callFailed` still stores none); `RagAnswerer::FORMAT` gives `answer` `minLength: 1`. Tests: a scripted blank reply gives `CouldNotAnswer` with the hits; the eval stores those ids with a non-zero recall; the format sent includes `minLength` (decision 73).
  - [x] With the models pulled, `make eval BASELINE=1` runs against the development stack and the stored run is the baseline (manual verification of answer quality).
  - [x] `EvalFixtureLoader` refuses, inside its transaction and before adding membership or notes, an existing realm "Eval" that holds a note whose id is not in the fixture file (`InvalidArgumentException` naming the ids); an empty or fixture-only "Eval" realm is still used. Test: refused, nothing inserted, no membership added (decision 76).
  - [x] `CouldNotAnswer::callFailed($failure, array $hits = [])`: `RagAnswerer` catches a `ModelCallFailed` from the chat call only and passes the fitted hits; failures before fitting still carry none. Tests: a chat failure after retrieval carries the hits and the eval stores them with a non-zero recall and the error; an embedding failure carries none (decision 76, amends 67, 73, 74).
  - [x] `EvalCommand` catches `ModelNotConfigured` and `ModelCapabilityMissing`, prints the message on one line and exits non-zero. Test: no enabled query model gives a non-zero exit, the message and no `eval_runs` row (decision 76).
  - [x] `EvalRunner` makes a run the baseline automatically only when every answer has no error and no fixture note is left unembedded for the run's embeddings model; `--baseline` still forces it. Tests: failing embeddings without a baseline store a non-baseline run and a later clean run becomes the baseline; one `CouldNotAnswer` answer leaves `is_baseline` false; `--baseline` with errors still sets it; `docs/operations/models-and-eval.md` says "The first finished run without errors or unembedded fixture notes becomes its baseline" (decision 77, amends 67).
- **Files:** `database/migrations/2026_12_04_400000_create_eval_tables.php`, `app/Models/EvalRun.php`, `app/Models/EvalAnswer.php`, `app/Eval/`, `app/Console/Commands/EvalCommand.php`, `app/Console/Commands/EvalJudgeCommand.php`, `app/Console/Commands/EvalReportCommand.php`, `evals/`, `tests/Feature/Eval/`, `Makefile`, `CLAUDE.md`, `docs/operations/models-and-eval.md`

## Parallelization

**Strategy:** Parallel waves
**Execution method:** Subagents
**Ralph mode:** true

Waves: **1** = Phase 1 + Phase 2; **2** = Phase 3 + Phase 4; **3** = Phase 5; **4** = Phase 6; **5** = Phase 7.

- Wave 1: notes and the provider factory share no files, contracts or migrations. Only Phase 2 edits `config/ithildin.php` and `tests/TestCase.php`; neither touches Neo4j.
- Wave 2: Phase 3 is frontend plus list controllers; Phase 4 is the backend embedding pipeline. The only shared contract is `NoteCapture`, which Phase 4 changes and Phase 3 only calls through the route. `Makefile`/`CLAUDE.md` belong to Phase 3 here; the embedding make targets are deferred to Phase 7.
- **Neo4j rule:** lanes get their own PostgreSQL database but share the single `neo4j-test` container, and their realm ids collide. So at most one phase per wave touches Neo4j (Phase 4 in wave 2). Phases 5, 6 and 7 all hit Neo4j and run one after another.

## Review

**Review strategy:** per-phase

Every phase builds on the previous ones (notes → embeddings → search → Ask → eval). The permission filter and the provider factory are security- and correctness-critical, and early mistakes there compound.

## Out of Scope

- Fulltext and hybrid search with RRF, agent tools, plain search, the `openai_compatible` and `anthropic` drivers, provider admin screens and the per-role settings page (PRD-007).
- Roles beyond member and global admin, invitations (PRD-003).
- Ontology, people, "About" subjects on the capture form, imports (PRD-004).
- Editing or deleting notes; voice, photos and media.
- A Neo4j vector index (see Approach; revisited when filtered vector search is available or a realm outgrows the exact scan).
- Streaming answers and a stored Ask history.

## Open Questions

- Default models: `nomic-embed-text` (768 dimensions) for embeddings and `qwen3:4b` for query and extraction, chosen to fit next to each other in 6 GB VRAM. Both come from `config('ithildin.ollama')` and can be changed before the seed migration first runs. After that a change is a re-embed (`ithildin:reembed`), not a code change.

## Decisions during execution

| # | Phase | Question | Decision | Why; rejected alternative | Class | By | ADR |
|---|-------|----------|----------|---------------------------|-------|----|-----|
| 1 | 1 | Model guard scope | Eloquent `updating`/`deleting` events throw `LogicException` | Spec names save and delete on the model; query-builder bulk updates stay unguarded | detail | Builder | |
| 2 | 1 | Capture API shape | `NoteCapture::capture(User, Realm, text, visibility, clientId)` returns `CaptureResult(note, created)` | The controller needs created vs replay for 201/200 | detail | Builder | |
| 3 | 1 | Race on `client_id` | A unique-constraint violation on insert falls back to the existing note | Concurrent syncs of one note stay idempotent | detail | Builder | |
| 4 | 1 | Form post without active realm | 422 with a `realm_id` error | Plan silent | detail | Builder | |
| 5 | 1 | JSON without `realm_id` | Falls back to the active realm | Plan silent | detail | Builder | |
| 6 | 1 | Text trimming | `TrimStrings` trims on HTTP; `NoteCapture` stores text verbatim | Framework default | detail | Builder | |
| 7 | 1 | `PermissionFilter` API | `notes(User, Realm): Builder` and `apply(Builder, User, Realm): Builder` | Phase 5 adds the Cypher rendering to the same class | detail | Builder | |
| 8 | 2 | Driver and client contract | `ModelDriver::embed(ProviderModel, list, EmbeddingPurpose)` and `chat(ProviderModel, messages, ?format)`; the factory hands out `EmbeddingsClient` (`embedDocuments`, `embedQuery`, `model()`) and `ChatClient` (`chat`, `model()`) | `model()` gives Phase 4 the `embedding_model_id`; `EmbeddingPurpose` applies the prefix | detail | Builder | |
| 9 | 2 | Where logging lives | In the two factory clients, delegating to one `ModelCallLog::record()` | Same behaviour as decorator classes, two fewer classes | detail | Builder | |
| 10 | 2 | `model_calls` columns | Adds `operation` (`embed`/`chat`); provider and model FKs restrict on delete; index on (`realm_id`, `created_at`) | Distinguishes query embedding from chat; a provider in use is disabled, never deleted | detail | Builder | |
| 11 | 2 | Default whose provider is disabled | `ModelNotConfigured` | A disabled provider must not be called and there is nothing to fall back to | detail | Builder | |
| 12 | 2 | `chat()` on the embeddings role | `InvalidArgumentException` | The embeddings role only has `embeddings()` | detail | Builder | |
| 13 | 2 | Connection refused or DNS failure | Base `ModelCallFailed`; `ModelTimeout` only for cURL error 28 | A refusal is not a timeout | detail | Builder | |
| 14 | 2 | Ollama timeout and config keys | `ithildin.ollama.*` (`base_url`, `timeout` 120 s, models, dimensions, prefixes, `chat_context_size` 32768) with env overrides | Everything the seed reads comes from one place | detail | Builder | |
| 15 | 2 | Seed migration `down()` and idempotency | `down()` is a no-op; skip when "Ollama local" exists; role defaults via `insertOrIgnore` | Never overrides an admin's choice or drops served data | detail | Builder | |
| 16 | 2 | `DataLocation` enum | `local`, `eu`, `us` on `model_providers.data_location` | Values from the briefing | detail | Builder | |
| 17 | 2 | Fake driver and registry in tests | `FakeModelDriver` records requests, `failEmbeddingsWith()`, unscripted chat throws; `TestCase::fakeModels()`; `DriverRegistry::names()` maps every driver to the fake | Phases 4 and 5 need failing embeddings and a no-chat check; covers future drivers | detail | Builder | |
| 18 | 2 | Provider records in tests | Created directly, no model factories | `database/factories/` was outside the phase's files | detail | Builder | |
| 19 | 2 | Wave 1 review: override fallback, log-write masking, model_calls FKs, immutability outside Eloquent | Keep the fallback for every role (BL-006 for the admin warning); fix spec for `ModelCallLog::record()`; keep restrict FKs (disable only); keep the Eloquent guard (BL-007 for a trigger) | PRD-007 prescribes the fallback and the local-only guard; the log bug breaks Phase 2's "rethrows unchanged" contract. Rejected: refusing embeddings fallback, which turns a model switch into an outage | detail | Oracle | |
| 20 | 4 | Chunk offsets | Counted in multibyte characters; length excludes trailing whitespace | Text is sliced with `mb_substr`; Phase 5 must read chunks the same way | detail | Builder | |
| 21 | 4 | Chunker configuration | Built by `NoteEmbedder` from `config('ithildin.chunking')` (size 1500, overlap 200) | Avoids a container binding outside the phase's files | detail | Builder | |
| 22 | 4 | Chunk node id | `{note_id}:{position}` | Stable and unique, keeps rewrites idempotent | detail | Builder | |
| 23 | 4 | Shared embedding code | `EmbeddingStatus` enum and `RealmEmbedder` (embeds a realm's notes, marks failures, continues), plus `Note::embedding()`/`embeddingStatus()` | Shared by rebuild and reembed; no row means pending | detail | Builder | |
| 24 | 4 | Rebuild scope | `NoteGraphWriter::clear(?realmId)` removes nodes in scope, orphans included; an unknown `--realm` fails before touching the graph | Safety and a clean rebuild | detail | Builder | |
| 25 | 4 | Failures in rebuild and reembed | A failing note is marked failed, the command continues and exits non-zero | One bad note must not block the rest | detail | Builder | |
| 26 | 4 | Reembed argument | Provider model name or numeric id; realms whose client cannot resolve are skipped | Plan silent | detail | Builder | |
| 27 | 3 | Vitest environment and `make test-js` | jsdom with `fake-indexeddb/auto`; `make test-js` runs `npm run test` in the `test` service; tests typechecked via `tsconfig` | The capture form needs a DOM; works without the app container | detail | Builder | [ADR-007](../../adrs/ADR-007-vitest-with-fake-indexeddb-and-jsdom.md) |
| 28 | 3 | Queue store and sync stop rule | IndexedDB `ithildin-capture`/`notes` keyed by `clientId`; any status other than 200/201/403/422 keeps the note and stops the round; concurrent calls join one round per page | Cross-tab duplicates are caught by the server's unique (author, client_id) | detail | Builder |  |
| 29 | 3 | Home route and guests | `HomeController@show`; guests and users without a realm see only the lede | No realm, nothing to capture into | detail | Builder |  |
| 30 | 3 | Notes pagination | `simplePaginate(25)` with own Newer/Older links | The default pagination view is Tailwind markup the SCSS does not style | detail | Builder |  |
| 31 | 3 | Home page cache scope | Only 200, non-redirected `/` responses, in the build's shell cache; a new build drops it | Avoids caching sign-in redirects | detail | Builder |  |
| 32 | 3 | Draft and navigation | One localStorage key `ithildin.capture.draft` (not per realm); `/notes` reached via "All notes", no navigation entry; refused notes listed with the reason | Plan silent | detail | Builder |  |
| 33 | 3, 4 | Wave 2 review: cached `/` after logout, shared offline queue and draft, lost `EmbedNote` dispatch, destructive rebuild, wrong `attempts` | Five fix specs: the worker drops the cached `/` on logout and redirect; queue and draft keyed by user id (replaces the single draft key of decision 32); report a failed dispatch and re-dispatch on a pending replay; rebuild re-embeds then prunes (replaces decision 24); real `attempts` | Privacy on shared devices (PRD criterion 10) and a rebuild that never loses the graph (criteria 7, 8). Rejected: `Clear-Site-Data`, which misses Cache Storage under `cache` and wipes the unsynced queue under `storage` | deviation | Oracle | [ADR-008](../../adrs/ADR-008-rebuild-notes-by-re-embedding-then-pruning.md) |
| 34 | 3 | Capture form without a user id | The form posts normally (no queue, no draft) when `data-user-id` is missing | An entry without author could never sync; a normal post still reaches the server | detail | Builder | |
| 35 | 4 | `NoteCapture::existing()` visibility | Made `protected` (was `private`) so a test can simulate the lost unique-violation race by overriding the first lookup | Only way to reach the fallback branch without a second DB connection; no behaviour change | detail | Builder | |
| 36 | 4 | Replay test without subclassing | A `DB::listen` hook inserts the clashing note right after the first lookup query; `existing()` is private again (supersedes decision 35) | Reproduces the race without overriding app code | detail | Builder | |
| 37 | 3 | Phase check: recent notes stale after a JS save; status region announces every keystroke; no `maxlength` | Fix specs: refresh the recent notes section after a round that saved a note, announce the draft message once, `maxlength` from `NoteCapture::MAX_LENGTH` | Phase goal is a usable capture screen; an over-long note was cleared and refused after sync | detail | Oracle | |
| 38 | 3 | Phase check: refused notes are listed but cannot be acted on | Fix spec: "Not saved" heading, Edit (back into the textarea and draft) and Dismiss per refused note | A refused note's text was otherwise stuck on the device; adds behaviour beyond the phase goal | scope | Oracle | |
| 39 | 5 | Cypher permission API | `PermissionFilter::cypher(User, Realm, alias): CypherCondition` (parenthesised `where` plus `parameters` prefixed `permission_`); match-nothing is `(false)`; an alias that is not a plain identifier throws `InvalidArgumentException` | The alias is written into the query text, so it must not carry Cypher; prefixed parameters avoid clashes with the caller's | detail | Builder | |
| 40 | 5 | `NoteSearch` API | `search(User, Realm, question, ?k): list<NoteHit>` embeds the question itself (`embedQuery`, the realm's embeddings client, whose model is the current one); `NoteHit(noteId, score, chunkPosition, chunkStart, chunkLength)` | The search owns which model is current, so the vector and the model filter can never disagree; `RagAnswerer` reads the text by note id through `PermissionFilter` | detail | Builder | [ADR-009](../../adrs/ADR-009-exact-cosine-search-instead-of-a-vector-index.md) |
| 41 | 5 | Score scale | Plain cosine (-1 to 1): Neo4j's `vector.similarity.cosine` gives `(1 + cos) / 2`, converted back with `2s - 1` | The threshold and the score mean what their name says; rejected keeping Neo4j's scale, where unrelated text scores 0.5 | detail | Builder | [ADR-009](../../adrs/ADR-009-exact-cosine-search-instead-of-a-vector-index.md) |
| 42 | 5 | Retrieval config | `ithildin.retrieval.top_k` 5 and `min_similarity` 0.5, no env overrides | Plan names the `retrieval` section; 0.5 is a starting point that the eval set tunes | detail | Builder | |
| 43 | 5 | Result order | Score descending, then note id and chunk position ascending | Equal scores give the same order every time, which the rebuild spec relies on | detail | Builder | |
| 44 | 5 | Spec 5 already satisfied by spec 2's query | Test only, no code change: a stale chunk of the same dimension that matches best stays in the graph and is not returned; verified red by removing the `embedding_model_id` condition | The model filter shipped with spec 2 (decision 40); rejected a second filter elsewhere | detail | Builder | |
| 45 | 5 | Spec 6 already satisfied by decision 43 | Test only, no code change: three notes with the same text (equal scores) embedded in reverse order, then `ithildin:rebuild-notes`, give the same top-4 ids in the same order; verified red by removing the note id and chunk position tie-breaks from the query | Rebuild rewrites chunk nodes in a different order, so only the explicit tie-break keeps equal scores stable | detail | Builder | |
| 46 | 5 | `RagAnswerer` shape | `ask(User, Realm, question): Answer(text, citedNoteIds, hits)`; full note text (not only the best chunk) in the system prompt as `[id]` blocks in retrieval order, the question as the user message; hits the permission filter no longer returns from PostgreSQL (stale graph) are dropped from the prompt, the hits and the allowed citations; cited ids are deduplicated | The spec sends "the notes"; `hits` gives Ask and the eval the retrieved ids. Rejected best chunk only, which loses context of long notes; revisit if long notes overflow the query model context | detail | Builder | |
| 47 | 5 | "No matching notes" shape | `Answer::noMatchingNotes()` (text `Answer::NO_MATCHING_NOTES`, no citations, no hits) and `Answer::foundNotes()`; also returned when every retrieved hit is hidden by the permission filter (stale graph) | The Ask screen in Phase 6 branches on `foundNotes()` instead of comparing text; rejected a separate result type or exception, since no matches is a normal answer | detail | Builder | |
| 48 | 5 | Typed Ask failure | `App\Retrieval\CouldNotAnswer` (`malformedReply`, `callFailed` keeping the cause as previous) is the only failure `RagAnswerer::ask` throws: a reply that is not a JSON object with a non-blank `answer` string and a `cited_note_ids` list of strings, and any `ModelCallFailed` from embedding the question or calling the query model | Phase 6 catches one type for "Could not answer"; a blank answer counts as malformed so it never shows as an empty uncited answer. Rejected reusing `ModelResponseInvalid`, which would leave the malformed-reply `model_calls` row logged as succeeded yet be indistinguishable from a provider fault | detail | Builder | |
| 49 | 5 | Phase 5 review: prompt can overflow the query model's context; differently formatted cited ids drop every citation | Fix specs: a context budget from the model's `context_size` (amends decision 46); normalise cited ids; zero citations stays a valid answer | Ollama truncates silently, corrupting grounding; honest "not in the notes" replies cite nothing and the eval measures citation quality. Rejected: best chunk only (decision 46), zero citations as `CouldNotAnswer` | deviation | Oracle | [ADR-010](../../adrs/ADR-010-context-budget-for-rag-answers.md) |
| 50 | 5 | Context budget details (spec 10) | `App\Retrieval\ContextBudget::forContextSize(tokens)->fit(hits, notes)` returns the note context and the hits that made it in; the budget counts the rendered `[id]` blocks with their labels and separators (instructions and question fall under the reserve); the cut note's window fills the remaining room, centred on its best chunk and moved inward at either end of the text; a top note whose best chunk alone exceeds the budget is still sent as a window of that chunk's length; the context size comes from `ChatClient::model()`, so the factory is unchanged | Keeps `RagAnswerer` small and the arithmetic in one tested place; counting labels makes the budget an upper bound for everything the notes add. Rejected resolving the model a second time outside the factory | detail | Builder | [ADR-010](../../adrs/ADR-010-context-budget-for-rag-answers.md) |
| 51 | 5 | Cited id normalisation (spec 11) | `RagAnswerer::citations()`: trim, strip one pair of surrounding `[]` (then trim again), lowercase, look up in a map of lowercased retrieved ids to the retrieved id; citation order kept, each note once. The empty-citations test was already green and was verified red by temporarily rejecting an empty `cited_note_ids` | Matches the `[id]` labels the prompt uses; rejected fuzzy or prefix matching, which could cite a note the model did not name | detail | Builder | |
| 52 | 2, 5, 6 | Review of the decision 49 fixes: Ollama never receives `num_ctx`; 32k context does not fit 6 GB; excerpts unmarked; question length uncounted; `context_size` <= 0 | `OllamaDriver` sends `num_ctx` from `context_size`, default 8192; `[id] (excerpt)` label; question length subtracted; <= 0 falls back; Ask caps questions at 2000 characters | Without `num_ctx` Ollama truncates silently at its default and ADR-010 does not hold; qwen3:4b KV cache is ~1.2 GB at 8k vs ~4.7 GB at 32k. Rejected: `OLLAMA_CONTEXT_LENGTH` in compose, a global setting that contradicts the per-model record | scope | Oracle | [ADR-010](../../adrs/ADR-010-context-budget-for-rag-answers.md) |
| 53 | 5 | Context budget fixes (spec 12) | The cut note's label is `[id] (excerpt)` and the marker's characters come off its window; the system prompt says an `(excerpt)` note is part of a note, cited by its id; `ContextBudget::withoutQuestion(question)` takes the question's characters off the note budget (floor 0) and the top note is still sent as a window of its best chunk; `RagAnswerer::budget()` uses the fallback for a null or non-positive `context_size`. The floor is not observable through `fit()` (a negative budget already sends only the top note's chunk) and keeps `characters` meaningful | Keeps the arithmetic in `ContextBudget` and the model lookup in `RagAnswerer`; rejected a question parameter on `forContextSize()`, which mixes tokens and characters | detail | Builder | [ADR-010](../../adrs/ADR-010-context-budget-for-rag-answers.md) |
| 54 | 6 | Ask screen shape (spec 1) | `AskController@show`/`@store` (routes `ask.show`, `ask.store`); `POST` renders the same view with the answer (no redirect), so a validation failure redirects back for forms and gives `422` for JSON; the header shows `{realm} · {data_location}` of the realm's query model (realm name only when none is configured); each source links to `url('/notes/{id}')` (the route arrives with spec 2) and shows date and a 140-character excerpt, in citation order, read through `PermissionFilter`; `CouldNotAnswer` shows "Could not answer", `foundNotes()` false shows "No matching notes found" | Plan silent on the shape; `url()` avoids a dependency on the unbuilt `notes.show` route | detail | Builder | |
| 55 | 6 | Note page shape (spec 2) | `NoteShowController@show` (route `notes.show`, `auth`); the note is looked up through `PermissionFilter::notes()` in the user's active realm, so another realm, another user's private note, an unknown id and no active realm all give `404`; view `notes/show` with text, author and date | Plan silent on which realm applies; the active realm matches the notes list and the Ask sources | detail | Builder | |
| 56 | 6 | Status column (spec 3) | `EmbeddingStatus::label()` gives "Embedding", "Searchable", "Failed"; the shared `notes/_rows` partial adds a Status column (`data-embedding-status`), and both list controllers eager-load `embedding` (one query for the statuses) | One partial serves the recent notes and `/notes`; rejected a per-view label map | detail | Builder | |
| 57 | 6 | Phase check: listed notes do not link to the note page; Ask answers lose their line breaks | Fix specs: note rows link to `notes.show`; `.ask__text` keeps line breaks | A note longer than the excerpt could not be read; multi-paragraph answers collapsed | detail | Oracle | |
| 58 | 6 | Phase check: a local answer takes 10 to 30 seconds with no feedback | Fix spec: a progressive-enhancement busy state on every Ask form (button disabled, `aria-busy`, "Searching your notes…") | Without it the screen looks frozen and invites double submits; adds behaviour beyond the phase goal | scope | Oracle | |
| 59 | 6 | Busy state details (spec 7) | `AskForm` lives in `resources/ts/ask/AskForm.ts`; it appends the `role="status"` paragraph (`.ask__status`, hidden while empty) at bind so the live region exists before its text changes; the first submit that passes native validation disables the submit button and sets `aria-busy`; later submits are `preventDefault`ed | Native validation runs before `submit`, so no extra check is needed; creating the region up front lets screen readers announce it | detail | Builder | |
| 60 | 7 | Eval migration file name | `2026_12_04_500000_create_eval_tables.php` instead of the planned `..._400000_...` | `2026_12_04_400000` is already taken by `lower_seeded_ollama_chat_context_size`; a unique timestamp keeps the order unambiguous | detail | Builder | |
| 61 | 7 | Eval table columns | `eval_runs`: `realm_id`, `embedding_model_id` and `query_model_id` (FKs to `provider_models`, restrict), `k`, `min_similarity`, `is_baseline` (default false), `started_at`, `finished_at`, timestamps; `eval_answers`: `eval_run_id`, `realm_id`, `question_id`, `question_type` (string), `answer` and `error` (both nullable, so a `CouldNotAnswer` is stored, not skipped), `retrieved_note_ids` and `cited_note_ids` (JSON), `recall` (nullable double: null is `n/a`), `judgement` (nullable `App\Eval\EvalJudgement`: `correct`, `partially_correct`, `wrong`); unique (`eval_run_id`, `question_id`) | Models by FK like `model_calls`; one answer per question per run; the question type stays a string until spec 2 defines the eight types | detail | Builder | |
| 62 | 7 | Question type values | `App\Eval\QuestionType` enum: `shared_taste`, `path`, `enriched_link`, `temporal`, `collection`, `fuzzy_recall`, `gift_ideas`, `discovery`, the briefing's eight types as snake_case; `eval_answers.question_type` stays a string holding these values | One place for the types, used by the file test now and by recall per type later; no migration change | detail | Builder | |
| 63 | 7 | Eval file shapes | Both files are top-level JSON arrays. Fixture note: `id` (fixed UUID `0e7a1000-0000-4000-8000-0000000000NN`), `author` (key, all `owner`), `visibility` (all `shared`), `created_at` (ISO 8601 UTC), `text`. Question: `id` (`q01`..`q30`), `type`, `question`, `expected_answer`, `expected_note_ids`. 41 English notes about one fictional user (partner Mara, sister Ilse, nephew Daan, friend Joris, band Lantern Field, records, films), three of them distractors; per type 3 shared taste, 3 path, 3 enriched link, 5 temporal, 4 collection, 5 fuzzy recall, 4 gift ideas, 3 discovery; all discovery questions expect no notes | All shared with one author keeps the eval user's view simple for the loader spec; graph-type questions spread their answer over several notes so the baseline shows where plain RAG falls short | detail | Builder | |
| 64 | 7 | Fixture loader shape and author | `App\Eval\EvalFixtureLoader::load(User $owner, path = 'evals/fixtures/notes.json'): Realm`; the owner must be a global admin (checked first, `AuthorizationException`); a missing "Eval" realm is created through `RealmManager::create`, an existing one gets the owner as realm admin through `MembershipManager::add` when not yet a member; every note is written by the owner (author key `owner`; any other key throws `InvalidArgumentException` before anything is inserted) with origin `capture` and the fixture's `created_at`; notes are skipped by id when present, in one transaction; the loader writes PostgreSQL only and leaves embedding to the eval command | Reuses the existing realm and membership paths with their global-admin rule; without membership the permission filter would hide every fixture note from the eval. Rejected a dedicated eval user account, which would add a login account nobody uses, and a new `NoteOrigin` value, which nothing reads yet | detail | Builder | |
| 65 | 7 | Recall@k shape | `App\Eval\RecallAtK(k)`: `forQuestion(expectedNoteIds, retrievedNoteIds): ?float` cuts the retrieved ids to the first k in retrieval order and returns \|expected ∩ top k\| / \|expected\|, null (`n/a`) when nothing is expected; `averagePerType(iterable of {type, recall}): array<type, ?float>` in order of first appearance, n/a questions left out of the mean, a type with only n/a questions null | A pure class the eval command and the report share; null matches the nullable `eval_answers.recall` (decision 61). Rejected counting n/a as 0 or 1, which would skew the per-type mean | detail | Builder | |
| 66 | 7 | Eval command shape (spec 5) | `App\Eval\EvalRunner::run(User $owner, bool $baseline): EvalRun` does the work, `EvalCommand` only resolves the owner and prints; the owner is the first global admin by id (no option; none gives a failure pointing to `ithildin:create-admin`); only notes without an `embedded` row for the realm's current embeddings model are embedded, a failing note is marked failed and the run continues; the stored retrieved ids are `Answer::hits` (the notes sent to the query model) | One tested class next to `RecallAtK`; embedding only what is missing keeps a second run cheap. Rejected `RealmEmbedder`, which re-embeds every note on every run and lives outside the phase's files | detail | Builder | |
| 67 | 7 | Unanswerable questions and baseline | A `CouldNotAnswer` is stored with `answer` null, the message in `error`, empty retrieved and cited ids and recall computed from no retrieved notes (0, or null for `n/a`); the command then exits non-zero after printing, the run kept; a realm has at most one baseline: the first finished run without one, or the `--baseline` run, which unflags the previous one in the same transaction | The run stays comparable and the failure visible, as with `ithildin:rebuild-notes`; one baseline gives `eval-report` a single reference | detail | Builder | |
| 68 | 7 | Eval output | `Run {id} (baseline)`, `k {k}, min similarity {x}`, `Embeddings:` and `Query:` as `provider / model`, then a table `Type` / `Recall@{k}` per type in order of first appearance, two decimals or `n/a`; recall is read back from the stored answers (PostgreSQL rounds doubles to about 15 digits, so tests compare with a delta) | Plan silent on the format | detail | Builder | |
| 69 | 7 | Eval judge shape (spec 6) | `EvalJudgeCommand` walks the run's unjudged answers by question id, shows id and type, question, expected answer (read through the new `App\Eval\EvalQuestions`, which `EvalRunner` now uses too), the answer or `Could not answer: {error}` and the cited ids, then asks a `choice` of the three `EvalJudgement` values and stores it at once; answers that could not be given are judged like any other; judged answers are never asked again | Storing per answer means an interrupted session keeps its work; one reader for the questions file. Rejected a skip option, which the spec does not ask for (rerun the command instead) | detail | Builder | |
| 70 | 7 | Eval report shape (spec 6) | `ithildin:eval-report {run} {other?}`: per run its header (the lines `ithildin:eval` prints) and `unjudged {n}`, then one table `Type`, then per run `#{id} Recall@{k}` and `#{id} Correct / partial / wrong` (counts as `c / p / w`); types in order of first appearance across the runs, `-` where a run has no answers of that type; without `other` the run's realm baseline is the comparison unless the run is the baseline; an unknown or non-numeric id fails with `Eval run {id} does not exist.` (`EvalRun::findByArgument`) | Decision 67 makes the baseline the single reference for the report; the counts live in `App\Eval\EvalRunSummary`, which `ithildin:eval` now also prints through. Rejected separate columns per judgement, which doubles the table width for two runs | detail | Builder | |
| 71 | 7 | Make targets (spec 7) | `ithildin:ollama-models` (`app/Console/Commands/OllamaModelsCommand.php`) prints each distinct model name of the enabled `ollama` providers; `make models` pulls each with `ollama pull` in the `ollama` container and fails when there are none; `make eval` takes `BASELINE=1`, `make rebuild-notes` takes `REALM=`, `make reembed` requires `MODEL=`; judge and report go through `make artisan` (interactive, take run ids); help column widened to 14 | The models are database records, so the app lists them instead of the Makefile reading `.env`; a new command file in the planned commands directory | detail | Builder | |
| 72 | 2, 7 | qwen3:4b thinks by default, so 4 of 5 eval chat calls hit the 120 s timeout | `OllamaDriver::chat()` always sends `think: false` (amends the Phase 2 driver contract like decision 52); timeout stays 120 s; the baseline is run with `BASELINE=1`; partial runs 1 and 2 stay in the dev database; per-model thinking goes to BL-008 | Same answer about 7 times faster (3.6 s vs 25 s); the baseline must measure the shipped configuration. Rejected: a per-model setting now (PRD-007), raising the timeout (an hour-long, unshippable baseline) | scope | Oracle | |
| 73 | 5, 7 | Baseline run 3: 13 of 30 qwen3:4b replies were a blank answer (not reproducible by hand), and their recall was zeroed | Fix spec: the malformed-reply failure carries the retrieved hits and the eval scores recall from them (amends decision 67); `minLength: 1` on `answer` in the schema; decision 48 unchanged; then one `BASELINE=1` run, accepted even with some blanks left, with the remaining blank count recorded here | A baseline must measure retrieval, and an empty string was valid under the schema at temperature 0.6. Rejected: blank as "not in the notes" (reverses 48), `temperature` now (BL-008), logging prompts (copies private note text into `model_calls`) | scope | Oracle | |
| 74 | 5, 7 | `CouldNotAnswer` hits (spec 9) | A private constructor takes message, `hits` (default empty) and previous, so only the named constructors build it; `RagAnswerer::reply()` takes the fitted hits to pass on; `EvalRunner` shares one `noteIds()` mapping for answers and failures; the eval test scripts a blank reply for every question at min similarity -1 and checks five stored ids, recall per question and at least one recall above zero | Plan silent on the internals; keeps a `callFailed` with no hits by construction | detail | Builder | |
| 75 | 7 | Baseline run (spec 10) | `make models` then `make eval BASELINE=1`: run 4 is the realm "Eval" baseline (nomic-embed-text, qwen3:4b, k 5, min similarity 0.5); 30 answers, 0 errors, 0 blank answers left (decision 73); recall@5 shared_taste 0.89, path 0.83, enriched_link 0.67, temporal 0.77, collection 0.94, fuzzy_recall 1.00, gift_ideas 0.67, discovery n/a; answers spot-checked as grounded and cited, a few wrong (for example q02, q12, q25); judging with `ithildin:eval-judge 4` is left to the user | Records the remaining blank count decision 73 asks for; runs 1 to 3 stay in the dev database unflagged | detail | Builder | |
| 76 | 7 | Phase 7 review: eval realm found by name, recall 0 after a chat failure, raw stack trace without a model | Fix specs: refuse an "Eval" realm holding non-fixture notes; a chat failure carries the fitted hits (amends 67, 73, 74); one-line error in `EvalCommand` | Notes are immutable, so fixtures in a user's realm cannot be undone; recall measures retrieval. Rejected: an `is_eval` column (permanent migration), a realm-name config key, null recall for errored answers (skews the per-type mean) | detail | Oracle | |
| 77 | 7 | Phase check: a first `make eval` before `make models` becomes the baseline with 30 errored answers | Fix spec: automatic baseline only for a run without errors or unembedded fixture notes; `--baseline` still forces it (amends 67) | Every later run is compared against the baseline | detail | Oracle | |
| 78 | 7 | Foreign notes in the Eval realm (spec 11) | `EvalFixtureLoader::realm()` takes the fixture ids and, for an existing realm, throws `InvalidArgumentException` (`The realm "Eval" holds notes that are not in the fixture: {ids}`) before `MembershipManager::add`; the empty and fixture-only cases stay covered by the existing tests | Keeps the check next to the membership step it must precede; the transaction already rolls back any partial work | detail | Builder | |
| 79 | 7 | Chat failure hits (spec 12) | `RagAnswerer::answer()` wraps only `$client->chat()` in a `try` that rethrows `ModelCallFailed` as `CouldNotAnswer::callFailed($failure, $hits)` with the fitted hits; `ask()` keeps its outer catch for failures before fitting (no hits); the existing eval chat-timeout test now runs at min similarity -1 and checks five stored ids, recall per question, the error and at least one recall above zero | Plan silent on where the catch sits; the narrowest `try` cannot attach hits to an embedding or configuration failure | detail | Builder | |
| 80 | 7 | Clean-run baseline (spec 14) | `EvalRunner::isClean()` checks for no answer with an `error` and `unembeddedCount() === 0` (the realm holds only fixture notes, decision 76); `FakeModelDriver::failEmbeddingsWith()` takes an optional `EmbeddingPurpose` and accepts null to stop failing, so one test fails only document embeddings (every answer succeeds, a fixture note stays unembedded) and another runs a clean run after a failing one | Plan silent on internals; failing every embedding also fails every answer, which would not show a missing unembedded check | detail | Builder | |

## Amendment Log

| Date | Phase | Change | Reason | ADR |
|------|-------|--------|--------|-----|
