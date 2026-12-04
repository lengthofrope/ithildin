# PRD-005: LLM extraction, review and Word import

**Created:** 2026-12-04
**Status:** Approved
**Author:** Bas de Kort
**Source:** docs/briefing/ithildin-project-briefing.md (Roadmap phase 3, Extraction and entity resolution, Bulk import, Access and roles, Risks); docs/design/ (Review, Desktop-Review)

## Problem Statement

Free-text notes only become graph facts if someone structures them, and the promise of Ithildin is that typing a sentence is enough. An LLM can propose nodes and edges, but local models are noisy, so nothing may reach the graph without a human decision, and the proposals must stay inside the fixed ontology. This phase also brings old Word documents (notes, a music diary, a family history) in through the same pipeline, and shows how noisy extraction really is.

## In Scope

- **Extraction job**: after a note is embedded, a queued job asks the factory for the realm's `extraction` client (a model with structured output) and sends the note, its author, the ontology (allowed labels, relationship types and properties) and candidate existing entities from a fulltext lookup on names and aliases, with their ids.
- **JSON schema**: the response is validated against a schema: `nodes[]` (existing id or new, label, properties), `edges[]` (from, type, to, `valid_from`, confidence) and `new_types[]` (proposals only). Synonyms are mapped to canonical types; edges with unknown types and nodes with unknown labels are dropped from the proposal and reported.
- **Robustness**: malformed or partial JSON is retried once with the validation errors; after that the note is marked "extraction failed" with the reason and can be re-queued by hand. Provider timeouts are retried with backoff.
- **Proposals**: stored per note with status `proposed`, confidence, and the suggested existing match for each new node.
- **Review screen** (designs: Review on mobile, Desktop-Review): per note, the proposed nodes and edges with confidence and suggested matches. Actions per item: approve, edit (label, properties, relation type, `valid_from`), link to a suggested existing node, reject. "Approve all" per note. Approved items go through the single graph write path from PRD-004 with `origin` `user` and `source_note_id`.
- **Who reviews**: the note's author, realm admins and global admins; nobody else sees another person's proposals.
- **Review queue**: a counter of notes waiting for review in the active realm (the "Review 3" badge in the design).
- **Ontology governance**: proposed new labels or relationship types appear on an Ontology admin screen; a global admin approves one with a short description, which adds it to the ontology config file, or rejects it. Until approved, proposals using it stay unwritten.
- **Word import**: several `.docx` files at once into the active realm. Each document is split per heading, or per paragraph when it has no headings, into chunks of manageable size; each chunk becomes a note (origin `import`, file name and position as metadata, `import_batch_id`) and goes through the normal embedding, extraction and review flow. Undo per batch and idempotent re-import (row hash on file content and position) as in PRD-004. Undoing a batch withdraws its notes: the only way a note leaves a realm, and never an edit of a note's text.
- **Rebuild with extraction**: the graph can be rebuilt by re-running extraction on all notes (proposals go back to review); the rebuild of approved facts does not require a new review when the extraction output is unchanged.
- **Extraction metrics**: per batch of reviewed notes, the share of proposals approved without edits and the number of duplicate nodes created.
- **Eval**: questions of the types Fuzzy recall and Temporal with fixture notes that go through extraction.

## Out of Scope

- Vector-based candidate lookup, pronoun and role resolution ("I", "dad") beyond passing the author, merge into existing node with alias, temporal closing (PRD-006).
- Auto-approve of high-confidence edges between known nodes (later optimisation).
- External extraction providers and their admin (PRD-007); the extraction role uses the seeded local default here.
- Pandoc or other formats than `.docx`.

## User Roles

| Role | Goals | Key Interactions |
|------|-------|------------------|
| Note author (contributor and up) | Turn own notes into facts with little effort | Review screen |
| Realm admin, global admin | Review anyone's proposals in the realm | Review screen, review queue |
| Global admin | Keep the ontology small and consistent | Ontology admin screen |

## Acceptance Criteria

1. **Schema validation**: a faked extraction response that violates the schema is retried once with the errors; a second invalid response marks the note "extraction failed" with the reason, and nothing is proposed.
2. **Partial JSON**: a truncated JSON response never produces proposals; it follows the same retry and failure path.
3. **Unknown types are dropped**: an edge with a relationship type outside the ontology and not in the synonym map is not proposed and is listed in the extraction report for that note.
4. **Synonyms**: an edge returned as `IS_FAN_OF` is proposed as `LIKES`.
5. **Candidates in the prompt**: the extraction request contains the ontology and the ids of fulltext candidates for names in the note; candidates from other realms or invisible to the author are never included.
6. **Nothing without review**: after extraction, the graph is unchanged until a reviewer approves; rejected items are never written.
7. **Approve writes with provenance**: an approved edge is in Neo4j with `source_note_id`, `origin` `user`, the confidence from the proposal, `status` approved and the note's visibility.
8. **Edit before approve**: changing a relation type or property in review writes the edited version; the original proposal stays stored for the extraction metrics.
9. **Link to existing**: choosing the suggested existing node connects the edges to that node and creates no new node.
10. **Review rights**: a contributor cannot see or act on proposals from another author's notes (403); the realm admin and global admin can.
11. **New types**: a `new_types[]` proposal shows up on the Ontology screen; approving it adds the type with its description to the ontology config file and makes waiting proposals with that type reviewable; rejecting it drops them.
12. **Word import split**: a fixture `.docx` with three headings produces three notes with file name and position; a fixture without headings is split per paragraph, with no note longer than the configured maximum.
13. **Word import is idempotent and undoable**: re-importing the same documents adds no notes; undoing the batch removes its notes from the realm's search and their approved facts from the graph.
14. **Provider timeout**: a faked timeout from the extraction client is retried with backoff and ends in "extraction failed" after the last attempt, without blocking other notes in the queue.
15. **Metrics**: after reviewing a batch, the app shows the share approved without edits and the number of new nodes that duplicate an existing name in the realm.

## Constraints

- Extraction prompts and the schema are own code and live in the repo; no extraction framework.
- Local extraction model within 6 GB VRAM (roughly 3 to 8B, quantized); jobs may run overnight.
- Unit tests fake the extraction client; LLM quality is measured on the eval set, not in unit tests.
- The ontology file stays the single definition of types.

## Dependencies

| Dependency | Impact | Status |
|------------|--------|--------|
| PRD-004 Hand-built graph (ontology, write path, fulltext index, import batches) | Nowhere to write approved facts | pending |
| A local model with reliable structured JSON output | Extraction fails often; compare models on the eval set | pending |
| PhpWord | No Word import | pending |

## Success Metrics

| Metric | Target | How to Measure |
|--------|--------|----------------|
| Proposals approved without edits | Recorded per batch; target set after the first 50 reviewed notes | Extraction metrics |
| Duplicate nodes per batch | Recorded; input for PRD-006 | Extraction metrics |
| Review time per note | Under 30 seconds on average | Manual timing on a batch of 20 notes |

## Changelog

| Date | Change | Reason |
|------|--------|--------|
| 2026-12-04 | Initial draft | n/a |
