# PRD-002: Notes and RAG baseline

**Created:** 2026-12-04
**Status:** Approved
**Author:** Bas de Kort
**Source:** docs/briefing/ithildin-project-briefing.md (Roadmap phase 1, Architecture, Model providers, Access and roles, Evaluation); docs/design/ (Main, Ask, Desktop-Home)

## Problem Statement

Capturing a thought must take no more than typing a sentence on a phone, also without a connection, and those notes must be findable again by meaning, not just by keyword. This phase also sets the learning baseline: plain RAG (embed, retrieve top-k, let a local LLM answer) is built by hand and measured on an eval set, so later phases can show where a graph does better, especially on relational questions. The single permission filter and the single provider factory are born here, because every later read path and model call goes through them.

## In Scope

- **Capture**: a mobile-first capture form (design: Main / Capture) with free text, the active realm preselected and a visibility toggle (`shared` default, `private`).
- **Immutable notes**: a PostgreSQL `notes` table (uuid, `realm_id`, `author_id`, text, visibility, origin `capture`, created_at, client id). No update or delete through the app.
- **Offline capture**: notes typed offline are stored on the device and synced when the connection returns; the client-generated id makes a retried sync idempotent.
- **Notes list**: the notes of the active realm, newest first, with their embedding status.
- **Provider factory with the `ollama` driver**: providers and models as database records with capabilities (embeddings with vector dimension, structured output, tool calling, context size). "Ollama local" is seeded as the default for every role. Code asks for a client by role (`embeddings`, `query`; `extraction` reserved) and realm, never by vendor. Every call is logged with realm, role, provider, model, duration and outcome.
- **Embedding**: a queued job embeds each note and writes a `Note` node (id, `realm_id`, `author_id`, visibility, created_at, embedding) to Neo4j with a vector index. Long notes are split into overlapping chunks for embedding, each chunk pointing to its note. PostgreSQL stays the source of truth; the Neo4j side is rebuildable with an artisan command.
- **Re-embedding**: an artisan command re-embeds all notes of the realms that use a given embeddings model, for when that model changes.
- **Permission filter (first version)**: one filter used by every read path. In this phase it restricts results to realms the caller is a member of and hides `private` notes from everyone but their author and global admins. PRD-003 extends it with roles.
- **Vector search**: top-k notes by similarity within the active realm, with the permission filter applied inside the query, before ranking and before any LLM sees data.
- **Ask (RAG baseline)**: a question is embedded, the top-k notes are retrieved, and the query model answers from those notes only, citing the note ids it used; the Ask screen (design: Ask) shows the answer with links to the cited notes.
- **Eval harness**: an eval file in the repo (question, question type, expected answer, expected source notes) plus a fixture file of notes that is loaded into a dedicated eval realm. `php artisan ithildin:eval` runs the set per realm, reports recall@k of expected sources per question type, stores the answers for manual judgement (correct, partially correct, wrong) and keeps each run for comparison. The first run is recorded as the baseline.

## Out of Scope

- Fulltext and hybrid search with RRF, agent tools and plain search (PRD-007).
- Graph ontology, people and imports (PRD-004).
- Roles beyond member/global admin, invitations (PRD-003).
- The `openai_compatible` and `anthropic` drivers and the provider admin screens (PRD-007).
- Editing or deleting notes.
- Voice capture, photos and media.

## User Roles

| Role | Goals | Key Interactions |
|------|-------|------------------|
| Global admin (v1: Bas) | Dump thoughts quickly, find them back, ask questions | Capture form, notes list, Ask screen, eval command |
| Realm member (prepared for PRD-003) | Only see notes they may see | Every read path goes through the permission filter |

## Acceptance Criteria

1. **Capture stores a note**: submitting text creates exactly one note in the active realm with the author, visibility and created_at; an empty or whitespace-only text is rejected.
2. **Notes are immutable**: no route updates or deletes a note; a test asserts that the note model refuses updates after creation.
3. **Offline capture syncs once**: a note captured offline appears on the server after reconnecting; replaying the same sync request does not create a second note.
4. **Factory resolves by role and realm**: asking the factory for the `embeddings` client of a realm with no override returns the seeded "Ollama local" default; a realm-level override wins over the default; asking for a role whose configured model lacks the capability throws a clear error.
5. **Ollama driver mapping**: the driver turns embedding and chat requests into the right Ollama HTTP calls and maps responses back; a timeout or a non-2xx response becomes a typed exception, not a silent empty result (tested against faked HTTP).
6. **Calls are logged**: every model call writes one log row with realm, role, provider, model, duration and success or failure.
7. **Embedding job**: after capture a queued job writes a `Note` node with the embedding and `realm_id`; a failed embedding call retries and the notes list shows the note as failed after the last retry.
8. **Rebuild**: `php artisan ithildin:rebuild-notes` recreates every `Note` node and embedding from PostgreSQL; afterwards the vector search returns the same top-k for a fixed question.
9. **Realm isolation**: a vector search in realm A never returns a note from realm B, also when the realm B note is the closest match.
10. **Private notes**: a `private` note is returned to its author and to a global admin, and to no one else, in search and in Ask citations.
11. **RAG answer with citations**: Ask returns an answer and the ids of the notes it cites; every cited id is among the retrieved notes and visible to the caller.
12. **No notes, no LLM**: when retrieval finds nothing above the similarity threshold, the query model is not called and the user sees that no matching notes were found.
13. **Eval run**: `php artisan ithildin:eval` loads the fixture notes into the eval realm, runs every question, prints recall@k per question type, and stores the run with its answers; running it twice gives two comparable runs.
14. **Baseline recorded**: the eval file holds 30 questions across the eight question types from the briefing, and a first run is stored as the baseline (targets are set from it, not before).

## Constraints

- Local models only in this phase: embedding and query models must fit in 6 GB VRAM next to each other or be loaded one at a time.
- Unit tests never call a real Ollama; drivers are tested against faked HTTP, the rest of the app against a fake client from the factory.
- No GraphRAG or agent frameworks; retrieval, prompts and citation handling are own code.
- Nothing reaches the LLM that the permission filter has not passed.

## Dependencies

| Dependency | Impact | Status |
|------------|--------|--------|
| PRD-001 Foundation (stack, sign-in, realms, Neo4j) | Nowhere to store, nobody to authenticate | pending |
| `laudis/neo4j-php-client` | No Neo4j access from PHP | pending |
| Local embeddings and query models pulled into Ollama | Phase cannot run end to end | pending |

## Success Metrics

| Metric | Target | How to Measure |
|--------|--------|----------------|
| Capture time on the phone | Under 10 seconds from opening the PWA to saved | Manual timing |
| Baseline recall@k per question type | Recorded (no target yet) | `ithildin:eval` baseline run |
| Learning goal | Can explain per eval question why plain RAG got it right or wrong | Notes per question in the eval run |

## Changelog

| Date | Change | Reason |
|------|--------|--------|
| 2026-12-04 | Initial draft | n/a |
