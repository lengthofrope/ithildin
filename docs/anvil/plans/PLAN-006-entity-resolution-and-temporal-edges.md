# PLAN-006: Entity resolution, temporal edges and realm links

**Created:** 2026-12-05
**Status:** In Progress
**Author:** Bas de Kort
**PRDs:** PRD-006

## PRD References

| PRD | Title | Status |
|-----|-------|--------|
| [PRD-006](../prds/PRD-006-entity-resolution-and-temporal-edges.md) | Entity resolution, temporal edges and realm links | Approved |

## Problem Statement

The graph fills with duplicates and with facts that silently contradict each other unless resolution happens before extraction and changing facts are closed instead of overwritten (PRD-006). Members are not yet linked to the person nodes that describe them, so "I", "own data", corrections and hiding have nothing to stand on; edges have no ids, so they cannot be closed, hidden or corrected one by one; and the import mapping screen is hard to use. This plan adds stable edge ids, an append-only record of graph amendments, member-person links, resolution-aware candidates, temporal closing, corrections and hiding, realm links with reviewed `SAME_AS` edges, a duplicate check and a friendlier import mapping screen.

## Acceptance Criteria

1. PRD-006 #1: for a fixture realm with "Jan" (alias "dad"), a note "dad bought a turntable" gets Jan as the top candidate in the extraction request; candidates come from fulltext and exact-cosine name lookups merged by reciprocal rank, each with a score.
2. PRD-006 #2: a note "I like trip-hop" by a member linked to the person Bas proposes `LIKES` from Bas's node, not a new person.
3. PRD-006 #3: with `SIBLING_OF(Bas, Eva)`, "my sister" in a note by Bas resolves to Eva; with two siblings both are offered, and the edge cannot be approved before the reviewer picks one.
4. PRD-006 #4: candidate lookup never returns nodes from another realm or nodes (also through relational resolution) reachable only through edges the author cannot see.
5. PRD-006 #5: linking a proposed "Jantje" to Jan in review adds "Jantje" to Jan's aliases and creates no node; the reviewer can pick any visible node of the label, not only the suggested one.
6. PRD-006 #6: after merging two nodes every edge of the removed node is on the survivor with its original `source_note_id`, and a graph rebuild gives the same merged result.
7. PRD-006 #7: approving a contradicting fact closes the old edge with `valid_to` and adds a new edge; the old edge still exists with its provenance.
8. PRD-006 #8: a read for facts valid on a date before the change returns the old edge; "valid now" (the default of every graph read) returns the new one.
9. PRD-006 #9: a member's correction of a fact about themselves creates a note authored by that member; after a realm or global admin approves it the old edge has `valid_to` and the correction edge has the new note as `source_note_id`.
10. PRD-006 #10: after a member hides a fact about themselves, the edge is visible only to that member and to admins, for every role in the matrix.
11. PRD-006 #11: correcting or hiding a fact whose subject is not the member's linked person gives 403.
12. PRD-006 #12: linking two fixture realms that both contain "Bas" proposes one `SAME_AS` edge, written only after a global admin approves it.
13. PRD-006 #13: a member of realm A only never receives nodes, edges or notes of linked realm B; a member of both sees B's facts with their role in B.
14. PRD-006 #14: unlinking closes the `SAME_AS` edges with `valid_to` and traversal stops crossing at once.
15. PRD-006 #15: the scheduled duplicate check lists "Jan" and "jan " in one realm as a merge candidate pair, and lists rarely used relationship types for the global admin.
16. PRD-006 #16: the eval set gains Path and Temporal questions that depend on resolution and validity, and the eval report shows the duplicate count of the extraction fixture batch.
17. PRD-006 #17: an admin links a member to a `Person` node and relinks them; each change is a membership event; one node per member and one member per node per realm; members cannot change their own link (403); relinking moves no facts; removing the membership keeps the node; merging the linked node moves the link to the survivor.
18. PRD-006 #18: an import with "Bas `OWNS`" chosen proposes `OWNS` from Bas's existing node to every row's item, never a new "Bas"; without a choice no such edge is proposed; undo removes those edges.
19. PRD-006 #19: mapping rows are added and removed on the page without a submit; the submitted mapping contains exactly the remaining rows.
20. PRD-006 #20: an `external_ids` column without a source and an edge row without a relation each give an error that names the row.
21. PRD-006 #21: relation lists offer only the types the ontology allows between the chosen kinds; a fixed node is picked from the realm's visible nodes of its kind by id, or created by name.
22. PRD-006 #22: with source `discogs`, "Oasis (2)" is proposed as "Oasis" and matches an existing "Oasis"; without that source the name is kept.
23. Constraints: one graph write path, one ontology, one permission filter; facts are closed, never updated in place or deleted; the graph stays rebuildable from notes, import rows and the recorded amendments; existing data survives the new migrations (existing edges get ids through `make rebuild-graph`).

## Technical Design

### Approach

- **Edge identity** (ADR-018, Phase 1): `EdgeWrite` gains a deterministic `id`, uuid5 of `realm|source kind|source id|type|from|to` (source kind `note`, `row` or `link`). `GraphWriter` writes edges with `MERGE` on that id, so rewriting a source is idempotent, and `GraphSchema` adds a range index on the `id` property of every relationship type. `GraphRebuilder` reproduces the same ids. Existing edges get ids by running `make rebuild-graph` once (documented in the upgrade notes); `Provenance` gains `validTo` (nullable).
- **Graph amendments** (ADR-018, Phase 1): a table `graph_amendments` (realm, kind, `edge_id` or node ids, `payload` JSON, actor, `source_note_id` nullable, `created_at`) records every change that is not a new fact: `close` (edge id, `valid_to`), later `alias` (Phase 5), `same_as`/`unlink` (Phase 10) and `hide`/`unhide` (Phase 11). `GraphAmendments` is the only class that records one, and it applies it through `GraphWriter` in the same transaction; `GraphRebuilder` replays amendments interleaved with note facts and import rows by time. Nothing deletes an edge except undo of a batch or withdrawal of a note (as before).
- **Node redirects** (Phase 5): merging node B into A writes `node_redirects` (realm, from B, to A) and an `alias` amendment (B's name and aliases onto A). `GraphWriter` resolves every node id it is given through the realm's redirects before writing, so live writes and a rebuild that replays facts naming B both land on A; the merge itself moves B's edges onto A (same edge ids and provenance) and deletes B. A member link on B moves to A; merging two linked persons is refused.
- **Validity in reads** (Phase 4): a `Validity` value (`now()`, `at(date)`, `between(from, to)`) becomes an optional parameter of `PermissionFilter::cypher()` and `visibleNode()`, default now. The condition `coalesce(x.valid_from, <min>) <= $at AND coalesce(x.valid_to, <max>) > $at` is harmless on nodes, so it applies to every alias. `PeopleDirectory`, `ManualEntry::existing`, `CandidateLookup` and `EntityMatcher` read through it.
- **Hidden edges** (Phase 4 filter, Phase 11 action): an edge property `hidden_for` (user id). For everyone except realm and global admins, `cypher()` adds `coalesce(x.hidden_for, $uid) = $uid`.
- **Member-person links** (Phase 2): `realm_memberships.person_node_id` (nullable, unique per realm). `MemberAdministration::linkPerson(actor, membership, ?nodeId)` and `createAndLinkPerson(actor, membership)` (through `ManualEntry::addPerson`) are allowed to realm admins and global admins, never on one's own membership; each change writes a `person_linked` or `person_unlinked` membership event (new columns `old_person_node_id`, `new_person_node_id`). `PersonLinks::personOf(user, realm)` is the lookup the other phases use. Users and roles gets a person picker per member row; People and facts marks people who are members.
- **Candidates** (Phase 7, ADR-019): entity nodes get `name_embedding`, `name_embedding_model_id` and `name_embedding_text` (name plus aliases), written through `GraphWriter::setNameEmbeddings()` by the queued `EmbedEntityNames` job after graph writes and by `ithildin:embed-entities {realm?}` (`make embed-entities`). `CandidateLookup` returns, for the note's author: the author's linked person first (role `author`), the people reached by relational terms through visible, valid family edges (`ithildin.resolution.relations`: sister/brother/sibling → `SIBLING_OF`, dad/mum/father/mother/parent → `PARENT_OF` in, son/daughter/child/kid → `PARENT_OF` out, partner/wife/husband → `PARTNER_OF`), and fulltext plus exact-cosine name matches merged by reciprocal rank fusion with a score, capped at 20. Exact cosine follows ADR-009; no vector index. An ambiguous relational phrase marks the matching proposal with `options` (all candidate ids) and no suggested match; approval refuses it until the reviewer links one of the options.
- **Review links** (Phase 5): `ExtractionReview::link(item, nodeId)` accepts any node of the item's label visible to the reviewer in the realm; when the proposed name differs (normalised) from the node's name and aliases, the approval records an `alias` amendment.
- **Temporal facts** (Phase 9): relationship types gain an optional `single` flag in the ontology (`LIVES_IN`, `PARTNER_OF`). The extraction schema accepts `ended` and `valid_to` on edges, and the prompt explains them. `ContradictionFinder` returns, for a proposed edge with known endpoints, the open visible edges it would close: same type, from and to when `ended`; same type and from but another target for a `single` type. Proposals show "closes …"; approval closes them through `GraphAmendments` (valid_to = the new edge's valid_from, else the note's creation time) and writes the new edge unless it only ends a fact. The check runs again at approval with the final endpoints.
- **Person page** (Phase 8): `/graph/people/{id}` shows a person's facts through `PersonFacts::for(user, realm, nodeId, Validity)`, with a date field ("valid on") and a period, "closed" marks, and the correct and hide actions where allowed.
- **Corrections and hiding** (Phase 11): a fact is "about" a member when one of its ends is their linked person. `FactCorrections::correct(member, edgeId, kind end|replace, text, ?validTo, ?target)` creates a note by the member (origin `correction`, the edge's visibility; allowed for every role with a login) and a correction extraction with a `closure` item for the old edge and, for `replace`, an edge item for the new fact. Only realm and global admins may review a correction (`ExtractionPolicy`). `FactHiding::hide/unhide(member, edgeId)` records a `hide`/`unhide` amendment. Anything else gives 403.
- **Realm links** (Phase 10): `realm_links` (two realms in id order, linked by/at, unlinked by/at) and `same_as_proposals` (link, both node ids, label, names, status, decided by/at). Linking queues `ProposeSameAs`, which pairs nodes of the same label with equal normalised names or a shared alias. A global admin approves or rejects them on the realm links screen; approval records a `same_as` amendment whose edge carries `realm_id` of one side, `linked_realm_id` of the other and `realm_link_id`; `GraphWriter` allows a cross-realm edge only for `SAME_AS` with an active link. Unlinking records `unlink`, which closes every `SAME_AS` of the link. `PersonFacts` follows a valid `SAME_AS` into realm B only when the caller is a member of B, and reads B with `cypher(user, B, …)`.
- **Duplicate check** (Phase 13): `ithildin:duplicate-check` (daily at 03:30, `make duplicate-check`) stores `merge_candidates` (realm, both node ids, label, reason, status open/dismissed/merged; unique pair) for nodes of one label with equal normalised names or overlapping aliases. The merge candidates screen lets realm admins (their realm) and global admins merge or dismiss; global admins also see relationship types with fewer than `ithildin.duplicates.rare_type_threshold` (3) valid edges.
- **Import mapping screen** (Phase 3): a vanilla TS module `ImportMappingRows` adds and removes edge and fixed-node rows from `<template>` elements, shows the external id source only for `external_ids` targets, and filters relation options from a `data-endpoints` JSON attribute (the ontology's allowed endpoints). The server stays the authority: `ImportMappingForm` reports half-filled rows and missing sources by row. Fixed nodes are picked through `GET /graph/nodes?label=&q=` (visible nodes of the realm, fulltext) and stored by id (`{label, id, name}`), or created by name as before. `DiscogsNames::clean()` strips a trailing ` (n)` from names of columns of a label whose external id source is `discogs`.
- **Import owner** (Phase 6): the mapping screen gets "Whose data is this?": a person (default the uploader's linked person, or none), a relationship type that starts at `Person` and the mapped kind it points to. It is stored on the batch (`owner_node_id`, `owner_relation`, `owner_label`) and the proposer adds that edge per row from the existing node (create-only, ADR-014).
- **Eval** (Phase 12): new fixture notes and Path and Temporal questions that need resolution ("dad", "my sister", "I used to live in …"); the eval report adds the duplicate count of the extraction fixture batch from `ExtractionMetrics`.

### Affected Components

| Component | Action | Description |
|-----------|--------|-------------|
| `app/Graph/GraphWriter.php`, `EdgeWrite.php`, `NodeWrite.php`, `Provenance.php`, `GraphSchema.php`, `GraphRebuilder.php` | Modify | Edge ids, validity, redirects, aliases, name embeddings, cross-realm `SAME_AS` |
| `app/Graph/GraphAmendments.php`, `GraphAmendmentKind.php`, `NodeMerge.php`, `PersonFacts.php`, `ContradictionFinder.php` | Create | Amendments, merges, person reads, contradictions |
| `app/Permissions/PermissionFilter.php`, `app/Permissions/Validity.php` | Modify / Create | Validity and hidden edges in the one filter |
| `app/Realms/MemberAdministration.php`, `PersonLinks.php`, `MembershipAction.php` | Modify / Create | Member-person links |
| `app/Extraction/CandidateLookup.php`, `ExtractionPrompt.php`, `ExtractionParser.php`, `ExtractionSchema.php`, `ExtractionReview.php`, `ExtractionPolicy.php`, `EmbedEntityNames.php`, `FactCorrections.php` | Modify / Create | Resolution, temporal facts, corrections |
| `app/Imports/ImportMappingForm.php`, `ImportMapping.php`, `ImportProposer.php`, `DiscogsNames.php` | Modify / Create | Mapping errors, fixed nodes by id, owner, Discogs names |
| `app/RealmLinks/` | Create | Realm links and `SAME_AS` proposals |
| `app/Graph/DuplicateCheck.php`, `app/Console/Commands/DuplicateCheckCommand.php`, `EmbedEntitiesCommand.php` | Create | Scheduled check, backfill |
| `resources/ts/imports/ImportMappingRows.ts`, `resources/ts/graph/NodePicker.ts` | Create | Mapping rows, node picker |
| Views under `resources/views/admin/`, `graph/`, `imports/`, `review/` | Modify / Create | Screens |
| `database/migrations/` | Create | New forward migrations only |

### Data Flow

```mermaid
flowchart LR
  N[Note] --> E[Embed note] --> C[CandidateLookup: author, relations, fulltext + cosine]
  C --> X[Extractor] --> R[Review: link, options, closes]
  R -->|approve| W[GraphWriter]
  R -->|closes| A[GraphAmendments] --> W
  M[Merge / hide / unlink / SAME_AS] --> A
  W --> G[(Neo4j)]
  F[note_facts + import rows + amendments] --> RB[GraphRebuilder] --> W
```

### Edge Cases & Error Handling

- A write naming a merged node id lands on the survivor, live and in a rebuild.
- Merging a node into itself, across realms, across labels or two linked persons is refused.
- Closing an edge that is already closed, or of another realm, is refused; closing never changes other properties.
- An unlinked member's "I" gives no author candidate; the review shows the hint to have an admin link them.
- A relational phrase with no matching relation adds no candidate; one through an edge the author cannot see is never used.
- A hidden edge stays visible to its subject and admins, also on the person page and in candidate lookup for admins only.
- A correction of a fact that changed meanwhile (already closed) is refused with a message.
- `SAME_AS` between realms that are not actively linked, or of different labels, is refused; proposals of an unlinked link can no longer be approved.
- Re-linking two realms reproposes only pairs without a decided proposal.
- A half-filled mapping row, an external id without source, a fixed node of another realm or not visible, and an owner relation that does not start at `Person` or does not reach the chosen kind are validation errors.

## Implementation Phases

### Phase 1: Edge ids and graph amendments
- **Goal:** every ontology edge has a deterministic id and can be closed through a recorded amendment that a rebuild replays.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** none
- **PRD criteria:** #6, #7 (foundation), constraints
- **Specs:**
  - [x] `EdgeWrite` carries a deterministic id (uuid5 of realm, source kind, source id, type, from, to); `GraphWriter` writes edges by `MERGE` on it, so writing the same source twice gives one edge; note facts, extraction approvals and import rows all produce ids.
  - [x] `GraphSchema` creates a range index on `id` for every relationship type of the ontology, idempotently.
  - [x] Migration `graph_amendments` (realm, kind, edge_id, node ids, payload JSON, actor, source_note_id, created_at) with model and `GraphAmendmentKind` (`close` for now).
  - [x] `GraphAmendments::close(actor, realm, edgeId, validTo, ?sourceNoteId)` records the row and sets `valid_to` (and `closed_by_amendment`) on the edge in one transaction; closing a closed edge, an unknown edge or an edge of another realm is refused; no other property changes.
  - [x] `GraphRebuilder` replays amendments interleaved by time with note facts and import rows; after a rebuild closed edges are closed again with the same ids, and edges without ids from before this plan get ids.
  - [x] ADR-018 (edge ids and graph amendments) and the upgrade note in `docs/operations/` (run `make rebuild-graph` once).
  - [x] Make the full suite green after merging Phase 1: NoteQueryAuditTest reports Graph/GraphAmendments.php (Note::query() to check the source note realm) and Models/GraphAmendment.php (belongsTo Note); allowlist the model relation as relation-only like the other models and move the realm check of the source note behind an allowlisted path or a Note-free query, keeping the audit strict.
- **Files:** `app/Graph/GraphWriter.php`, `app/Graph/EdgeWrite.php`, `app/Graph/Provenance.php`, `app/Graph/GraphSchema.php`, `app/Graph/GraphRebuilder.php`, `app/Graph/GraphAmendments.php`, `app/Graph/GraphAmendmentKind.php`, `app/Models/GraphAmendment.php`, `app/Extraction/ExtractionReview.php`, `app/Imports/ImportRowWrites.php`, `app/Graph/ManualEntry.php`, `database/migrations/2026_12_05_900000_create_graph_amendments_table.php`, `docs/anvil/adrs/ADR-018-edge-ids-and-graph-amendments.md`, `docs/anvil/adrs/README.md`, `docs/operations/upgrades.md`, `tests/Feature/Graph/EdgeIdTest.php`, `tests/Feature/Graph/GraphAmendmentsTest.php`, `tests/Feature/Graph/GraphRebuilderAmendmentsTest.php`

### Phase 2: Member-person links
- **Goal:** admins link members to person nodes and change the link; People and facts shows who is a member.
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** none
- **PRD criteria:** #17 (except the merge part, Phase 5)
- **Specs:**
  - [x] Migration: `realm_memberships.person_node_id` nullable with a unique index on (realm_id, person_node_id); `membership_events` gains `old_person_node_id` and `new_person_node_id`; `MembershipAction` gains `person_linked` and `person_unlinked`.
  - [x] `MemberAdministration::linkPerson(actor, membership, ?nodeId)`: realm admin or global admin only, never on the actor's own membership (403); the node must be a visible `Person` of the realm; a node linked to another member is a validation error; each change (link, relink, unlink) writes one event with old and new node.
  - [x] `MemberAdministration::createAndLinkPerson(actor, membership)` creates a person named after the member through `ManualEntry::addPerson` and links it.
  - [x] `PersonLinks::personOf(user, realm)` and `memberOf(realm, nodeId)` return the link or null; removing a membership keeps the node and its facts.
  - [x] Users and roles: each member row shows the linked person and a picker (realm people, "new person with this name", "none") submitted through the existing member update route; errors show on that row.
  - [x] People and facts marks people who are members (and the member's name).
  - [x] People and facts names the member next to the Member mark: PeopleController passes a map of person node id to member name built through PersonLinks (no ad-hoc membership query in the controller), people.blade.php renders "Member: {name}" in the graph__member span; PeopleScreenTest asserts the name for the linked person and its absence for an unlinked one.
  - [x] MemberAdministration::createAndLinkPerson keeps relinking an already linked member to the new person; correct its docblock, and a MemberPersonLinkTest case shows choosing new for a linked member creates a new Person, keeps the old node and logs exactly one person_linked event with old and new node ids.
- **Files:** `database/migrations/2026_12_05_900100_add_person_links_to_memberships.php`, `app/Realms/MemberAdministration.php`, `app/Realms/MembershipAction.php`, `app/Realms/MembershipLog.php`, `app/Realms/PersonLinks.php`, `app/Realms/MemberDirectory.php`, `app/Realms/MemberRow.php`, `app/Models/RealmMembership.php`, `app/Models/MembershipEvent.php`, `app/Http/Controllers/Admin/MemberController.php`, `app/Http/Controllers/Admin/UserController.php`, `resources/views/admin/users/`, `app/Http/Controllers/Graph/PeopleController.php`, `resources/views/graph/people.blade.php`, `tests/Feature/Realms/PersonLinkTest.php`, `tests/Feature/Admin/MemberPersonScreenTest.php`

### Phase 3: Import mapping screen
- **Goal:** the mapping screen adds and removes rows in place, names errors per row, offers only allowed relations, picks fixed nodes by id and cleans Discogs names.
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** none
- **PRD criteria:** #19, #20, #21, #22
- **Specs:**
  - [x] `ImportMappingForm` reports an `external_ids` target without source as "Choose a source for {column}." and an edge or fixed-node row with some but not all fields as an error naming that row; empty rows are ignored; the form returns errors by field so the view shows them at the row.
  - [x] `ImportMapping` accepts a fixed node as `{label, id, name}`; the proposer uses that node (create-only snapshot, ADR-014) after checking it is a visible node of that label in the batch's realm, else the batch fails with the reason; fixed nodes by name work as before.
  - [x] `GET /graph/nodes?label=&q=` returns up to 20 visible nodes of the realm and label (fulltext on name and aliases) as JSON for writers of the realm.
  - [x] `DiscogsNames::clean()` strips a trailing ` (n)` (digits) from the naming column of a label that has an `external_ids` column with source `discogs`; the proposer applies it before matching, so "Oasis (2)" matches "Oasis"; other sources keep names.
  - [x] The view renders edge and fixed-node rows from `<template>` elements, with a `data-endpoints` JSON attribute of allowed relationship endpoints and the source field marked for `external_ids` targets only.
  - [x] `ImportMappingRows` (Vitest): add and remove rows with unique indexes, show the source field only for `external_ids`, filter relation options by the chosen kinds, keep a chosen value when it stays allowed.
  - [x] `NodePicker` (Vitest): searches the nodes endpoint as the user types and fills hidden id and name inputs; registered in `app.ts`.
  - [x] ImportMappingRows binds a NodePicker on every fixed-node row it adds from its template (a per-row callback that app.ts uses); Vitest: after addRow on the constants group, typing in the new row calls the nodes endpoint and picking a result fills that row hidden id.
  - [x] A mapping sent back with errors rebuilds edge and fixed-node rows from the old input as submitted, keeping each row index and every half-filled value instead of passing them through ImportMappingForm::toMapping(); feature test: post edges[3] = {from: Artist, to: Work, type: empty} and constants[2] = {label: Work, type: OWNS}, follow the redirect, both rows render with their indexes and values and each error appears in its own row.
  - [x] Changing the fixed kind select of a row clears its hidden fixed id and result list, so a node picked under one kind is never submitted under another; Vitest: pick a Person, change the kind to Artist, the hidden id is empty.
- **Files:** `app/Imports/ImportMappingForm.php`, `app/Imports/ImportMapping.php`, `app/Imports/ImportProposer.php`, `app/Imports/DiscogsNames.php`, `app/Http/Controllers/Imports/ImportBatchController.php`, `app/Http/Controllers/Graph/NodeSearchController.php`, `resources/views/imports/_mapping.blade.php`, `resources/ts/imports/ImportMappingRows.ts`, `resources/ts/graph/NodePicker.ts`, `resources/ts/app.ts`, `resources/scss/`, `routes/web.php`, `tests/Feature/Imports/ImportMappingFormTest.php`, `tests/Feature/Imports/FixedNodeByIdTest.php`, `tests/Feature/Imports/DiscogsNamesTest.php`, `tests/Feature/Graph/NodeSearchTest.php`, `tests/js/imports/`, `tests/js/graph/`

### Phase 4: Validity and hidden edges in the permission filter
- **Goal:** every graph read is time-aware (default now) and respects hidden edges.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 1
- **PRD criteria:** #8, #10 (filter part)
- **Specs:**
  - [x] `Validity::now()`, `at(date)` and `between(from, to)` render a Cypher condition on an alias that holds for nodes and for edges valid in that moment or period.
  - [x] `PermissionFilter::cypher()` and `visibleNode()` take an optional `Validity` (default now); a closed edge is invisible now and visible at a date before its `valid_to`.
  - [x] An edge with `hidden_for` is visible only to that user and to realm and global admins, for every role of the matrix (role-matrix test).
  - [x] `PeopleDirectory`, `ManualEntry::existing`, `CandidateLookup` and `EntityMatcher` read through the filter with validity now; `EntityMatcher` gains the realm filter for the uploader.
- **Files:** `app/Permissions/PermissionFilter.php`, `app/Permissions/Validity.php`, `app/Graph/PeopleDirectory.php`, `app/Graph/ManualEntry.php`, `app/Extraction/CandidateLookup.php`, `app/Imports/EntityMatcher.php`, `tests/Feature/Permissions/ValidityTest.php`, `tests/Feature/Permissions/HiddenEdgeMatrixTest.php`

### Phase 5: Node merges and links in review
- **Goal:** admins merge nodes with provenance kept and rebuild-safe; reviewers link a proposal to any visible node and the name becomes an alias.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 1
- **PRD criteria:** #5, #6, #17 (merge part)
- **Specs:**
  - [x] Migration `node_redirects` (realm, from_id unique per realm, to_id, amendment id); `GraphWriter` resolves every node id through the realm's redirects (chains followed) before writing.
  - [x] `GraphAmendments::alias(actor, realm, nodeId, names)` adds names to `aliases` without duplicates (normalised) and is replayed by the rebuild.
  - [x] `NodeMerge::merge(actor, realm, survivorId, removedId)`: realm admin or global admin; moves every edge of the removed node onto the survivor with the same id and provenance, records the redirect and an alias amendment with the removed node's name and aliases, deletes the removed node, moves a member link; refuses self, cross-realm, cross-label and two linked persons.
  - [x] A rebuild after a merge gives the same graph (edges on the survivor, aliases, no removed node), also for facts written after the merge that name the removed id.
  - [x] `ExtractionReview::link(item, nodeId)` accepts any visible node of the item's label in the realm; a different proposed name is added as alias through an amendment; the node id is checked at approval.
  - [x] Review screen: "Link to another node" with the node picker beside the suggested link; admin merge action (`POST /graph/nodes/{id}/merge`) used by later screens, with 403 for others.
  - [x] Make link aliases and merges atomic: the alias a review link adds is written in the same GraphWriter::writeAll call as the fact (no second Neo4j commit), and NodeMerge reads the removed node names inside its transaction after taking a lock that alias amendments of either node also take, so a concurrent alias is never lost; tests for a refused alias leaving no node or mention behind and for the shared lock.
  - [x] GraphWriter loads the realm redirects once per writeAll call and resolves ids in memory instead of one PostgreSQL query per write; a rebuild test counts the redirect queries.
  - [x] GraphWriter::foldIn refuses a merge only for open shared edges (valid_to IS NULL); a closed shared edge moves onto the survivor as a closed self-loop with its id, source and valid_to; NodeMergeTest: after closing the only edge between two nodes through GraphAmendments::close the merge succeeds and a rebuild gives the same graph.
  - [x] GraphAmendments::alias() re-resolves the target through the redirects after lockNodes(); when it now resolves to a node whose lock was not taken it throws GraphWriteRefused ("The node was merged meanwhile; try again.") so the decision rolls back, without a second locking round; test: a redirect seeded for the survivor after the first resolve gives the refusal, no amendment and no NoteFact.
- **Files:** `database/migrations/2026_12_05_900200_create_node_redirects_table.php`, `app/Models/NodeRedirect.php`, `app/Graph/GraphWriter.php`, `app/Graph/NodeWrite.php`, `app/Graph/GraphAmendments.php`, `app/Graph/GraphAmendmentKind.php`, `app/Graph/GraphRebuilder.php`, `app/Graph/NodeMerge.php`, `app/Extraction/ExtractionReview.php`, `app/Http/Controllers/Review/`, `app/Http/Controllers/Graph/NodeMergeController.php`, `resources/views/review/`, `routes/web.php`, `tests/Feature/Graph/NodeMergeTest.php`, `tests/Feature/Graph/NodeRedirectTest.php`, `tests/Feature/Extraction/ReviewLinkAnyNodeTest.php`

### Phase 6: Import owner
- **Goal:** an import can say whose data it is, by node id, with the uploader's own person as default.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** Phase 2, 3
- **PRD criteria:** #18
- **Specs:**
  - [x] Migration: `import_batches` gains nullable `owner_node_id`, `owner_relation`, `owner_label`.
  - [x] The mapping form saves the owner on the batch (not in presets); the person defaults to the uploader's linked person; the relation must start at `Person` and allow the chosen mapped kind, else a validation error.
  - [x] The proposer adds the owner edge for every row from the existing node (create-only), never creating a new person; without an owner no such edge is proposed; undo removes the edges.
  - [x] The mapping view shows "Whose data is this?" with the person picker, relation and kind, filtered like the other rows.
- **Files:** `database/migrations/2026_12_05_900300_add_owner_to_import_batches.php`, `app/Models/ImportBatch.php`, `app/Imports/ImportBatchOwner.php`, `app/Imports/ImportProposer.php`, `app/Imports/ImportMappingForm.php`, `app/Http/Controllers/Imports/ImportProposalController.php`, `resources/views/imports/_owner.blade.php`, `resources/views/imports/show.blade.php`, `tests/Feature/Imports/ImportOwnerTest.php`

### Phase 7: Resolution-aware candidates
- **Goal:** extraction gets the author's person, relational matches and fulltext plus cosine name candidates with scores.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 2, 4
- **PRD criteria:** #1, #2, #3, #4
- **Specs:**
  - [x] `GraphWriter::setNameEmbeddings()` stores `name_embedding`, `name_embedding_model_id` and `name_embedding_text` on entity nodes; `EmbedEntityNames` (queue `default`) embeds nodes of a realm whose text or model changed, dispatched after graph writes and after a rebuild; `ithildin:embed-entities {realm?}` and `make embed-entities` backfill.
  - [x] `CandidateLookup` merges fulltext and exact-cosine name candidates (note query embedding against name embeddings of the realm's current model) by reciprocal rank fusion, returns a score per candidate, filtered by the author's visibility, capped at 20; "dad" finds Jan by alias at the top.
  - [x] The author's linked person is always the first candidate with role `author`; the prompt names it for I, me and my; without a link no author candidate is added.
  - [x] Relational terms from `ithildin.resolution.relations` resolve through visible, valid family edges of the author's person; one match becomes a candidate with the phrase; several matches mark the phrase ambiguous.
  - [x] Migration: `extraction_items.options` JSON nullable; the parser stores all candidate ids of an ambiguous phrase as options and no suggested match; approval refuses an item with options until it is linked to one of them.
  - [x] Candidates never include nodes of another realm or reached only through edges the author cannot see (relational path included).
  - [x] Review shows the options as a choice; ADR-019 (exact-cosine name candidates without a vector index).
  - [x] A relational term counts when preceded by "my", or without "my" only when its config entry has `bare => true` (dad and mum only) and the word before it is not a possessive or determiner (her, his, their, our, your, its, a, an, the, this, that) or a word ending in 's; tests: "her sister", "Lisa's dad", "a child", "the son", "his mum" and "sister" give no term; "my sister", "dad" and "My Dad" do.
  - [x] Each ambiguous phrase builds its options from its own match rows before the candidate dedup; test: "my dad" and "my father" with one parent give both items that parent in their options.
  - [x] EmbedEntityNames implements ShouldBeUniqueUntilProcessing with uniqueId the realm id and uniqueFor 3600 seconds; test: two dispatches for one realm queue one job, two realms queue two.
  - [x] Test that Extractor::hash gives the same hash for an item with options null and the same item without the key, failing when the fix is reverted.
- **Files:** `app/Graph/GraphWriter.php`, `app/Extraction/EmbedEntityNames.php`, `app/Extraction/CandidateLookup.php`, `app/Extraction/RelationalTerms.php`, `app/Extraction/ExtractionPrompt.php`, `app/Extraction/ExtractionParser.php`, `app/Extraction/ParserRun.php`, `app/Extraction/Extractor.php`, `app/Extraction/ExtractionReview.php`, `app/Console/Commands/EmbedEntitiesCommand.php`, `config/ithildin.php`, `database/migrations/2026_12_05_900400_add_options_to_extraction_items.php`, `app/Models/ExtractionItem.php`, `resources/views/review/_item.blade.php`, `Makefile`, `CLAUDE.md`, `docs/operations/models-and-eval.md`, `docs/anvil/adrs/ADR-019-exact-cosine-name-candidates.md`, `tests/Feature/Extraction/CandidateResolutionTest.php`, `tests/Feature/Extraction/EmbedEntityNamesTest.php`, `tests/Feature/Extraction/AmbiguousRelationTest.php`

### Phase 8: Person page
- **Goal:** a person's facts on one page, valid now or on a date or in a period.
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** Phase 2, 4
- **PRD criteria:** #8 (read), #10 (display)
- **Specs:**
  - [x] `PersonFacts::for(user, realm, nodeId, Validity)` returns the person's visible facts with relation, other end, validity, source and whether the user may correct or hide it (`PersonLinks`); an invisible person is 404.
  - [x] `/graph/people/{id}` shows the facts with a "valid on" date and a period filter; closed facts are marked with their end date; People and facts links each person to it.
  - [x] A fact valid only before a change appears with "valid on" a date before it and not by default.
  - [x] _fact.blade.php links the other end to graph.people.show only when it is a Person; other ends show as plain text with their label; PersonPageTest: a LIVES_IN fact renders no /graph/people/{placeId} link and every person link on the page answers 200.
  - [x] An incoming fact reads from the other end to the person ("Jan · Parent of · Bas") instead of "Parent of (incoming) Jan"; outgoing facts stay "Parent of Jan"; PersonPageTest checks both pages of an incoming PARENT_OF.
  - [x] Make the full suite green after merging Phase 7: NoteQueryAuditTest reports Graph/PersonFacts.php; read the note side through PermissionFilter (or a Note-free query) so the audit stays strict without widening WRITE_PATHS.
  - [x] PersonFacts leaves out self-loops; test: after closing a shared edge and merging, the survivor page has no fact pointing to the survivor itself.
  - [x] Test that a Work at the other end of a fact shows its title on the person page, failing when coalesce(o.name, o.title) is reverted.
- **Files:** `app/Graph/PersonFacts.php`, `app/Http/Controllers/Graph/PersonController.php`, `resources/views/graph/person.blade.php`, `resources/views/graph/_fact.blade.php`, `resources/views/graph/_forms.blade.php`, `resources/scss/`, `routes/web.php`, `tests/Feature/Graph/PersonFactsTest.php`, `tests/Feature/Graph/PersonPageTest.php`

### Phase 9: Temporal facts in extraction
- **Goal:** facts that end or contradict open facts close them through review instead of piling up.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 7
- **PRD criteria:** #7
- **Specs:**
  - [x] The ontology accepts `single: true` on relationship types (`LIVES_IN`, `PARTNER_OF`); `Ontology::isSingle(type)`.
  - [x] The extraction schema accepts `ended` (bool) and `valid_to` on edges; the prompt explains both; invalid dates are validation errors.
  - [x] `ContradictionFinder` returns the open visible edges a proposal closes: same type, from and to for `ended`; same type and from with another target for a `single` type; none for other types.
  - [x] Proposals store `closes` (edge ids with a description); review shows them; approval closes them through `GraphAmendments` with `valid_to` = the new edge's `valid_from` (else the note's creation time) and writes the new edge unless it only ends a fact; the check runs again at approval with the final endpoints.
  - [x] After approval the old edge exists with `valid_to` and its provenance, and a rebuild reproduces both edges.
  - [x] config/ontology.php accepts `symmetric: true` on relationship types, set on PARTNER_OF and SIBLING_OF only; `Ontology::isSymmetric(type)` follows synonyms and throws on unknown types; ContradictionFinder matches symmetric types undirected (an ended fact closes the edge between the two ends in either direction; PARTNER_OF, single, closes open partner edges touching either proposed end whose other node is not the other end); non-symmetric types keep the directed match; tests: a reversed PARTNER_OF is closed by ended and by a new partner, the new partner's own partner edge too, a reversed PARENT_OF is not, SIBLING_OF ended in reverse is closed while a second sibling is not.
  - [x] Revise decision 134: an ended edge closes at its valid_to, else the note's creation time (valid_from never ends it); other edges at valid_from, else the note time; change ExtractionReview::closingMoment() and its docblock; test: an ended LIVES_IN with valid_from 2015 and no valid_to closes the open 2015 edge at the note time and is not refused.
- **Files:** `database/migrations/2026_12_05_900900_add_closes_to_extraction_items.php`, `app/Models/ExtractionItem.php`, `app/Graph/GraphAmendments.php`, `config/ontology.php`, `app/Graph/Ontology.php`, `app/Graph/ContradictionFinder.php`, `app/Extraction/ExtractionSchema.php`, `app/Extraction/ExtractionPrompt.php`, `app/Extraction/ExtractionParser.php`, `app/Extraction/ExtractionReview.php`, `resources/views/review/_closes.blade.php`, `tests/Feature/Extraction/TemporalExtractionTest.php`, `tests/Feature/Graph/ContradictionFinderTest.php`

### Phase 10: Realm links and SAME_AS
- **Goal:** global admins link realms, review `SAME_AS` proposals and unlink; reads cross only for members of both.
- **Model:** opus
- **Ralph:** no
- **Depends on:** Phase 8
- **PRD criteria:** #12, #13, #14
- **Specs:**
  - [x] Migrations `realm_links` and `same_as_proposals` with models; linking two realms that are already actively linked is refused.
  - [x] `RealmLinker::link(admin, a, b)` (global admin only) queues `ProposeSameAs`, which proposes one pair per node pair of the same label with equal normalised names or a shared alias, skipping decided pairs.
  - [x] Approving a proposal records a `same_as` amendment and writes the edge with `realm_id`, `linked_realm_id` and `realm_link_id`; `GraphWriter` refuses any other cross-realm edge and `SAME_AS` without an active link; rejecting writes nothing.
  - [x] `RealmLinker::unlink()` records `unlink`, closing every `SAME_AS` of the link with `valid_to`; open proposals can no longer be approved; the rebuild reproduces links and closures.
  - [x] `PersonFacts` follows a valid `SAME_AS` of an active link into realm B only for members of B and reads B with their role there; a member of A only never sees B's nodes, edges or notes (test with every role).
  - [x] Admin › Realm links (global admin): link form, proposals with approve and reject, unlink.
  - [x] Unlinking goes through a confirmation page like import undo and member removal: `GET /admin/realm-links/{link}/unlink` (`admin.realm-links.confirm-unlink`, global admins only, 403 for others, a validation error for a link already unlinked) names both realms, says how many approved SAME_AS edges will be closed and warns that relinking does not repropose pairs already approved or rejected; its form sends the existing DELETE; on the index Unlink becomes a link to that page; tests: a global admin gets 200 with both realm names and the warning, a non-admin 403, the index has no DELETE form.
  - [x] Each Approve, Reject and Unlink button on the realm links screen names what it acts on in an `admin-users__sr` visually hidden span (for example "Approve<sr> Bas (Home) = Bas (Work)</sr>", "Unlink<sr> Home and Work</sr>"); test: the rendered index has the hidden proposal names inside the approve and reject buttons.
  - [x] An active realm link gets a Propose again action on Admin > Realm links (`POST /admin/realm-links/{link}/propose`, `admin.realm-links.propose`, global admin only, 403 for others, a validation error for an unlinked link) through `RealmLinker::propose(admin, link)` queueing ProposeSameAs; the button names both realms in an admin-users__sr span; tests: a node created after linking gets a proposal after the job runs, a decided pair is not reproposed, non-admin 403, unlinked refused.
- **Files:** `database/migrations/2026_12_05_900500_create_realm_links_tables.php`, `app/Models/RealmLink.php`, `app/Models/SameAsProposal.php`, `app/RealmLinks/`, `app/Graph/GraphWriter.php`, `app/Graph/Provenance.php`, `app/Graph/GraphAmendments.php`, `app/Graph/GraphAmendmentKind.php`, `app/Graph/GraphRebuilder.php`, `app/Graph/PersonFacts.php`, `app/Http/Controllers/Admin/RealmLinkController.php`, `resources/views/admin/realm-links/`, `resources/views/graph/_fact.blade.php`, `resources/views/graph/person.blade.php`, `resources/views/layouts/partials/navigation.blade.php`, `routes/web.php`, `tests/Feature/RealmLinks/`

### Phase 11: Corrections and hiding
- **Goal:** members correct or hide facts about themselves; admins review corrections.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 8, 9
- **PRD criteria:** #9, #10, #11
- **Specs:**
  - [x] A fact is about a member when one end is their linked person in the realm; `FactCorrections` and `FactHiding` refuse anything else with 403, also for admins acting on their own behalf.
  - [x] `FactCorrections::correct(member, edgeId, end|replace, text, ?validTo, ?target)` creates a note by the member (origin `correction`, the edge's visibility, any role with a login) and a correction extraction with a `closure` item and, for `replace`, an edge item; a closed edge is refused.
  - [x] Only realm and global admins may review a correction extraction; approval closes the old edge with `valid_to` and the correction edge has the note as `source_note_id`; rejection leaves the edge.
  - [x] `FactHiding::hide/unhide` records an amendment that sets or clears `hidden_for`; the rebuild reproduces it.
  - [x] The person page shows "Correct" and "Hide"/"Show" on facts about the member, with a correction form (end with date, or replace with a node picker or name, and an explanation).
  - [ ] The edge that replaces a corrected fact runs ContradictionFinder with the correcting member's visibility (a private `correctionCloses()` in ExtractionReview, the corrected fact filtered out); refreshCloses shows the extra closes on the correction review and approveCorrectionEdge closes them in the same closeAll call with the correction note as source; tests: replacing PARTNER_OF Jan with PARTNER_OF Eva closes Eva's open PARTNER_OF Jan and lists it before approval, a non-single type closes nothing extra, a fact the member cannot see is not closed.
  - [ ] GraphAmendments::hide() and unhide() take an optional locked callback passed on to record(); FactHiding keeps the 403 check outside the lock and runs the already-hidden / not-hidden check inside it, so a refusal records nothing; test with a second connection holding the edge lock (lock timeout, no amendment), the sequential double hide and show refusals stay.
  - [ ] FactCorrections checks the default closing moment (the note's created_at) against the fact's valid_from inside the transaction and refuses with the same GraphWriteRefused, rolling back the note; test: a future-dated fact corrected without a date is refused and no correction note or extraction exists.
- **Files:** `app/Graph/EdgeHiding.php`, `app/Graph/GraphWriter.php`, `app/Notes/NoteCapture.php`, `app/Extraction/ReviewQueue.php`, `app/Graph/PersonFacts.php`, `app/Graph/FactCorrections.php`, `app/Graph/FactHiding.php`, `app/Graph/GraphAmendments.php`, `app/Graph/GraphAmendmentKind.php`, `app/Graph/GraphRebuilder.php`, `app/Notes/NoteOrigin.php`, `app/Extraction/ExtractionPolicy.php`, `app/Extraction/ExtractionReview.php`, `app/Extraction/ExtractionItemKind.php`, `app/Http/Controllers/Graph/FactCorrectionController.php`, `app/Http/Controllers/Graph/FactHidingController.php`, `resources/views/graph/_fact.blade.php`, `resources/views/graph/correct.blade.php`, `resources/views/review/_item.blade.php`, `routes/web.php`, `tests/Feature/Graph/FactCorrectionTest.php`, `tests/Feature/Graph/FactHidingTest.php`

### Phase 12: Eval with resolution
- **Goal:** Path and Temporal questions that depend on resolution and validity, and duplicates in the eval report.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** Phase 7, 9
- **PRD criteria:** #16
- **Specs:**
  - [x] Extraction fixture notes and graph fixtures gain family relations, aliases and changing facts ("dad", "my sister", "I used to live in …"), and the questions file gains Path and Temporal questions with expected notes that depend on them.
  - [x] `EvalFixtureLoader` links the eval author to their person node before extraction, so resolution runs.
  - [x] The eval report shows the duplicate count of the extraction fixture batch (`ExtractionMetrics`) and compares it with the baseline run.
- **Files:** `app/Eval/EvalFixtureLoader.php`, `app/Eval/EvalGraphFixtures.php`, `app/Eval/EvalReport.php`, `app/Console/Commands/EvalReportCommand.php`, `evals/`, `docs/eval/`, `tests/Feature/Eval/EvalResolutionTest.php`

### Phase 13: Duplicate check and merge candidates
- **Goal:** a scheduled check lists merge candidates and rare types; admins merge or dismiss.
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** Phase 5, 11
- **PRD criteria:** #15
- **Specs:**
  - [x] Migration `merge_candidates` with model; `DuplicateCheck::run(realm)` stores pairs of one label with equal normalised names or overlapping aliases once (unique pair), skipping dismissed and merged pairs; "Jan" and "jan " become a pair.
  - [x] Rare types: relationship types with fewer than `ithildin.duplicates.rare_type_threshold` valid edges in a realm.
  - [x] `ithildin:duplicate-check {realm?}` scheduled daily at 03:30; `make duplicate-check`; documented.
  - [x] Admin › Merge candidates: realm admins see their realm's pairs, global admins all and the rare types; merge (through `NodeMerge`) and dismiss; others get 403.
- **Files:** `database/migrations/2026_12_05_900600_create_merge_candidates_table.php`, `app/Models/MergeCandidate.php`, `app/Graph/DuplicateCheck.php`, `app/Console/Commands/DuplicateCheckCommand.php`, `routes/console.php`, `config/ithildin.php`, `app/Http/Controllers/Admin/MergeCandidateController.php`, `resources/views/admin/merge-candidates/`, `resources/views/layouts/partials/navigation.blade.php`, `routes/web.php`, `Makefile`, `CLAUDE.md`, `docs/operations/`, `tests/Feature/Graph/DuplicateCheckTest.php`, `tests/Feature/Admin/MergeCandidateScreenTest.php`

## Parallelization

**Strategy:** Parallel waves
**Execution method:** Subagents
**Ralph mode:** true

- Wave 1: Phases 1, 2 and 3: graph write path, members, and the import screen touch disjoint files and own migration files.
- Wave 2: Phases 4, 5 and 6: the filter, merges and the import owner.
- Wave 3: Phases 7 and 8.
- Wave 4: Phases 9 and 10.
- Wave 5: Phases 11 and 12.
- Wave 6: Phase 13.

Phases that share files (`routes/web.php`, `GraphWriter`, `ImportProposer`, `Makefile`, the navigation) are moved out of a wave by the overlap check and run after it.

## Review

**Review strategy:** per-phase

The write path, the permission filter and the amendments are data-integrity and security boundaries; early mistakes compound across thirteen phases.

## Out of Scope

- Agent tools and chat (PRD-007); enrichment matching on external ids from APIs (PRD-008).
- Automatic merges without review.
- Contradiction detection for manual entry and structured imports (only extraction and corrections close facts).
- Deleting a person's data on request (backlog).
- A vector index (ADR-009 and ADR-019).

## Open Questions

- None blocking. The import owner is chosen on the mapping screen rather than at upload, because the relation's target kind is only known once columns are mapped; it is still stored per batch, not in presets.

- Open point (wave 4 review): every GraphWriteRefused from closeAll at approval reads "A fact this edge closes changed meanwhile"; telling causes apart is cosmetic.

## Decisions during execution

| # | Phase | Question | Decision | Why; rejected alternative | Class | By | ADR |
|---|-------|----------|----------|---------------------------|-------|----|-----|
| 1 | 2 | Signature order | linkPerson/createAndLinkPerson take (actor, RealmMembership, ?nodeId) as in the plan; realm comes from the membership | matches plan | detail | Builder | |
| 2 | 2 | Own link | refused via the existing authorise() (403 for own membership, also for realm admins; global admins may edit their own, as for roles) | consistent with role changes | detail | Builder | |
| 3 | 2 | Unchanged link | not logged | same as changeRole | detail | Builder | |
| 4 | 2 | Update route | role is now optional and a separate optional person field was added; picker values: node id, "new", empty = unlink | reuses existing route per plan | detail | Builder | |
| 5 | 2 | Member row for non-changeable viewers shows the linked person name read-only |  |  | detail | Builder | |
| 6 | 2 | MemberRow/MemberDirectory now depend on PeopleDirectory (visible people names) |  |  | detail | Builder | |
| 7 | 2 | Test flakiness | lanes share the neo4j-test container, so graph tests run in parallel with other lanes can fail spuriously (graph wiped by another lane); my runs passed when rerun alone |  | detail | Builder | |
| 8 | 1 | Where the edge id is computed | `EdgeWrite::id(realmId, provenance, canonicalType)`, called by `GraphWriter` after the type is resolved; callers (ManualEntry, ExtractionReview, ImportRowWrites, GraphRebuilder) are unchanged | the id needs the realm, the source and the canonical type, which only the write path has together; a synonym (LOVES) and its canonical type (LIKES) give the same id | detail | Builder | |
| 9 | 1 | uuid5 namespace | fixed constant `EdgeWrite::ID_NAMESPACE = 6f1d2c4e-8b3a-5f7d-9e21-4c0a7b5d3e18`, name `realm/kind/sourceId/TYPE/from/to` | ids must be stable across installs and rebuilds; changing it would orphan every amendment | detail | Builder | |
| 10 | 1 | Source kind and id | `Provenance::sourceKind()` (`note`/`row`) and `sourceId()`; `link` is left for Phase 10 | only notes and rows exist now | detail | Builder | |
| 11 | 1 | MERGE on an existing edge | `ON CREATE SET` only; an edge already in the graph keeps every property | facts are never updated in place, and rewriting a source must not reopen an edge an amendment closed (tested) | detail | Builder | |
| 12 | 1 | MENTIONED_IN ids | also get a deterministic id (`EdgeWrite::idOf(realm, 'note', noteId, 'MENTIONED_IN', node, noteId)`), set with `coalesce` on the existing MERGE on `source_note_id` | "every ontology edge" includes MENTIONED_IN; keeping the MERGE key avoids doubling pre-plan mentions before the one-time rebuild | detail | Builder | |
| 13 | 1 | `Provenance::validTo` | nullable constructor argument, written as `valid_to` on new edges; refused when not after `valid_from` | the plan names the field; the check stops edges that are never valid | detail | Builder | |
| 14 | 1 | Closing as a write-path operation | new value object `app/Graph/EdgeClosure.php`; `GraphWriter::writeAll()` accepts `GraphWrite/EdgeClosure` in order in one transaction | keeps the one write path and lets the rebuild interleave closures with fact writes in its single transaction | detail | Builder | |
| 15 | 1 | Close before the start | refused (`valid_to` at or before the edge's `valid_from`) | a closure that makes a fact never valid is a mistake, not a fact change | detail | Builder | |
| 16 | 1 | `sourceNoteId` of another realm | refused before anything is recorded | provenance must stay inside the realm | detail | Builder | |
| 17 | 1 | Amendment whose edge is gone on rebuild (note withdrawn, batch undone) | skipped (`EdgeClosure::replay`), still counted; a realm mismatch or an already closed edge still refuses | withdrawing a note must not make the graph unrebuildable | detail | Builder | |
| 18 | 1 | Order in the rebuild | sort key (second, source order, id) with facts 0, rows 1, amendments 2 | an amendment follows the fact it closes even in the same second (`created_at` has second precision like `note_facts`) | detail | Builder | |
| 19 | 1 | Rebuild return value | `['facts', 'rows', 'amendments']`; `WithdrawnRebuildTest` updated for the new key | the count is useful and cheap; `RebuildGraphCommand` still prints only facts and rows (not in this phase's files) | detail | Builder | |
| 20 | 1 | Edge lookup for a closure | `MATCH ()-[r]->() WHERE r.id = $id`, untyped | the amendment knows only the edge id; the typed range indexes do not serve an untyped match, which is fine at personal-graph size. A later phase could store the type in the amendment payload if that becomes slow | detail | Builder | |
| 21 | 1 | Actor authorisation in `close` | not checked; `close` records the actor | callers (review, merge, corrections in later phases) authorise; Phase 1 has no caller with a user-facing route | detail | Builder | |
| 22 | 1 | NoteQueryAudit flags the new amendment files after the Phase 1 merge | Fix spec at the end of Phase 1 | The full suite must be green before the next merge; rejected: skip the audit test | detail | Oracle | |
| 23 | 3 | May the builder make ImportRowWrites::forRow() honour the proposal's create_only flag (file outside Phase 3) | Yes: one line on the default NodeWrite (`createOnly: $node['create_only'] ?? false`) plus FixedNodeByIdTest cases for a renamed node and a rebuild after the creating batch is undone | Without it the flag is dead and a rebuild overwrites a renamed node with the stale snapshot (ADR-014); rejected: accept the overwrite | scope | Oracle | |
| 24 | 1 | How the note query audit accepts the amendment files | `Models/GraphAmendment.php` allowlisted as relation-only like the other models; `Graph/GraphAmendments.php` allowlisted as an exact write path (it only checks the source note's realm before recording), both documented in `NoteQueryAudit` | exact file entries keep every other graph file audited; rejected: `$realm->notes()` instead of `Note::query()`, which only hides the query from the pattern | detail | Builder | |
| 25 | 3 | Error keys | sources.{position}, edges.{index}, constants.{index} | map onto per-row display in the view | detail | Builder | |
| 26 | 3 | Node search | prefix fulltext query (term*) AND-ed over the entity_names index | matches while the user types | detail | Builder | |
| 27 | 3 | Extra new files | app/Graph/NodeSearch.php, app/Imports/FixedNodes.php, views _edge-row and _constant-row | keep logic out of controllers, avoid duplicating rows and templates | detail | Builder | |
| 28 | 3 | Picked fixed node snapshot | name read from the graph, counted as "matched" in the summary | uses current name; no summary change | detail | Builder | |
| 29 | 3 | Test infra | neo4j-test is shared between lanes; Neo4j-backed tests fail intermittently while other lanes run, passing on rerun | note for the orchestrator; `make test-js` recreates shared containers, vitest was run with `docker compose --profile test run --rm --no-deps test npx vitest run` | detail | Builder | |
| 30 | 2 | Phase check of Phase 2 | Two fix specs: member name on People and facts, createAndLinkPerson docblock and relink test | Spec 6 asks for the member name; the docblock contradicted the behaviour; rejected: leave as is | detail | Oracle | |
| 31 | 3 | Phase check of Phase 3 | Three fix specs: pickers on added rows, half-filled rows survive the redirect with their errors, clear the pick on a kind change | PRD-006 #19-#21 are not met on added rows and on error redirects; rejected: leave for a later plan | detail | Oracle | |
| 32 | 4 | EntityMatcher needs a user for the filter; may the lane edit its callers in ImportProposer and ExtractionReview (outside Phase 4) | `match(User, Realm, label, name, externalIds)` through PermissionFilter with validity now, cache key user, realm, label; the lane edits both callers (uploader, reviewer) and EntityMatcherTest, with cases for an invisible and a closed node | Every read goes through the one filter; rejected: optional user with an unfiltered fallback (permission leak window), signature only (lane cannot run) | scope | Oracle | |
| 33 | 4 | Validity span semantics | start inclusive, end exclusive, absent valid_from/valid_to are open; a period passes on overlap (valid_from < to AND valid_to > from) | a fact closed at T is no longer valid at T, matching GraphAmendments closing at the new fact's valid_from | detail | Builder | |
| 34 | 4 | Validity "now" | a PHP `CarbonImmutable::now()` parameter (`validity_at`), not Cypher `datetime()` | writes stamp valid_from with PHP time, and tests that travel in time stay consistent; parameters are named per kind (`validity_at`, `validity_from`, `validity_to`), not per alias, so conditions of one Validity merge cleanly | detail | Builder | |
| 35 | 4 | Validity on the node in visibleNode | the node alias also gets the validity condition (harmless on nodes without validity) and the inner edge check uses the same Validity | plan: "applies to every alias" | detail | Builder | |
| 36 | 4 | Closed fact and node visibility | a node whose only fact is closed stays visible now through its open MENTIONED_IN edge to a visible note | the note still mentions it; tested explicitly. Consequence for Phase 11: hiding a fact does not hide a node a note mentions | detail | Builder | |
| 37 | 4 | Hidden condition placement | `coalesce(x.hidden_for, $permission_user_id) = $permission_user_id` added for every non-admin role (reader_own, reader_all, contributor); admins get none | plan wording | detail | Builder | |
| 38 | 4 | Readers pass `Validity::now()` explicitly | one Validity per read shared by all its conditions; PeopleDirectory's redundant `r.valid_to IS NULL` removed (the filter covers it) |  | detail | Builder | |
| 39 | 4 | EntityMatcher signature (Oracle answer-1, scope) | `match(User, Realm, label, name, externalIds)`, index through `visibleNode` with validity now, cache key `userId/realmId/label`; ImportProposer passes `$batch->uploader, $batch->realm`, ExtractionReview `duplicatesExisting(User, Realm, node)` gets the reviewer and `$item->realm` |  | detail | Builder | |
| 40 | 4 | Hand-seeded nodes in tests | new `RefreshesGraph::mentionBareNodes()` gives edgeless nodes a shared open MENTIONED_IN in their realm; used in DiscogsNamesTest, ProposeImportBatchTest, WriteImportBatchTest, ImportReviewTest (plus DELETE -> DETACH DELETE once), ImportProposerTest, ImportScreensTest | bare nodes without edges are invisible through the filter, which is correct; the fixtures now look like real graph data | detail | Builder | |
| 41 | 4 | Extra test file | tests/Feature/Permissions/ValidityReadersTest.php for the readers (import-row facts, so no note mention keeps nodes visible) | readers' behaviour under closed and hidden edges; verified red against the base PermissionFilter | detail | Builder | |
| 42 | 4 | Test infra | other lanes wiping the shared neo4j-test (and lane databases reusing realm ids 1, 2, ...) made graph tests flaky; I verified on a private throwaway container `ithildin-neo4j-lane-p4` on the ithildin_test network via `-e NEO4J_URI=...` (removed at the end). Full suite there: 1727 passed, 1 failed = TestIsolationTest, which only fails because NEO4J_URI pointed at the private container | suggestion for the orchestrator: one Neo4j container per lane slot | detail | Builder | |
| 43 | 5 | Redirect lookup | new class `app/Graph/NodeRedirects` (Postgres, chains followed, loop guard of 50 hops refuses) used by `GraphWriter` | keeps the writer free of Eloquent queries and is reused by alias changes | detail | Builder | |
| 44 | 5 | Edge and mention ids under a redirect | computed from the ids the source named, not the survivor | a merge keeps edge ids, so a rebuild that redirects must give the same ids (amendments reference them) | detail | Builder | |
| 45 | 5 | A node written under a merged id | new `NodeWrite::fillMissing` flag: only sets properties the survivor lacks (create-only still wins) | a replayed fact of the removed node must not overwrite the survivor's name; live merge fills missing properties the same way, so live and rebuild agree | detail | Builder | |
| 46 | 5 | Merge as a write-path operation | new value objects `app/Graph/NodeMergeChange.php` and `app/Graph/AliasAddition.php`, handled by `GraphWriter::writeAll` like `EdgeClosure` | keeps the one write path and one transaction | detail | Builder | |
| 47 | 5 | Merge record | `GraphAmendments::merge()` records one `alias` amendment with node_ids [survivor, removed] and payload names, plus the redirect row pointing at it; replay of it is the alias addition only (the redirect makes the removed node never exist in a rebuild) | plan names only the alias amendment and redirect; no separate `merge` kind needed | detail | Builder | |
| 48 | 5 | Mentions on merge | a MENTIONED_IN of a note the survivor is already mentioned in is dropped, others move | a rebuild merges mentions on (node, source_note_id), so keeping both would diverge | detail | Builder | |
| 49 | 5 | Edge between the two merged nodes | becomes a self-loop on the survivor, live and in a rebuild | consistent either way; dropping it would need extra writer logic | detail | Builder | |
| 50 | 5 | Moving a member link on merge | logged as a `person_linked` membership event (old removed, new survivor, actor) | PRD #17 makes every link change a membership event | detail | Builder | |
| 51 | 5 | Merge refusals | `GraphWriteRefused` (self, unknown or other-realm node, other label, both linked); authorisation is `AuthorizationException` | same refusal type as the rest of the write path; the controller sends it back as an error on `removed` | detail | Builder | |
| 52 | 5 | Merge route | `POST /graph/nodes/{node}/merge` with `{node}` as the survivor and form field `removed` as the node folded into it, active realm, back() with status | later screens post a pair; reads as "merge into this node" | detail | Builder | |
| 53 | 5 | `NodeMerge::authorize()` made public | the controller checks it before validation so non-admins get 403 first | same order as ResolvesWritableRealm | detail | Builder | |
| 54 | 5 | Review link signature | `link(User, ExtractionItem, ?string $nodeId = null)`; null takes the suggested match; the label check uses the item's edit when it has one | keeps the existing suggested-link behaviour and route | detail | Builder | |
| 55 | 5 | Linked node snapshot | name read from the graph at link time, not from the stored suggestion | uses the current name | detail | Builder | |
| 56 | 5 | Alias amendment on link | recorded after the note fact is written, inside the same database transaction (new optional `$after` callback on `decide`) | a refused decision leaves no amendment behind | detail | Builder | |
| 57 | 5 | Suggested link to a node no longer in the graph | now refused | "the node id is checked at approval"; `tests/Feature/Review/ReviewDecisionsTest.php` fixture now writes `artist-1` into the graph first | detail | Builder | |
| 58 | 5 | Picker on the review screen | uses the existing `graph.nodes` search (active realm, contributors and admins) | readers cannot decide anyway; a review of an extraction outside the active realm searches the active realm, and the server still refuses a node outside the item's realm | detail | Builder | |
| 59 | 5 | Live decision 1 (EntityMatcher signature) | `ExtractionReview::duplicatesExisting()` and its call were left untouched in this lane | the Phase 4 lane changes that line; my edits are elsewhere in the file (constructor, link, decide), so the merge should be clean, but the constructor grew four dependencies (GraphAmendments, PermissionFilter, Neo4jConnection, NameNormaliser) | detail | Builder | |
| 60 | 5 | Test infra | neo4j-test is shared and realm ids collide between lane databases; Neo4j tests failed intermittently while other lanes ran, so each run counted only when one full run was green (final run: 831 tests over Graph, Extraction, Review, Imports, Permissions and NoteQueryAudit, green) | as noted in decisions 7 and 29 | detail | Builder | |
| 61 | 5 | Spec 4 test | it passed on first run, because cycles 1 to 3 already made writes redirect-aware and alias replays work; it pins the behaviour | noted for honesty about TDD order | detail | Builder | |
| 62 | 6 | Owner validation home | new ImportBatchOwner (fromBatch/fromInput/columns) called by ImportProposalController; ImportMappingForm unchanged | keeps the form class dependency-free (tests construct it with new) | detail | Builder | |
| 63 | 6 | Errors key | shown under the existing `mapping` error | same place as other mapping refusals | detail | Builder | |
| 64 | 6 | Person only (preselected linked person, no relation and kind) | treated as no owner, no error | otherwise every linked member would hit an error unless they cleared the person | detail | Builder | |
| 65 | 6 | Owner kind must be a label the mapping reads | refused at submit (and in the proposer) | the edge needs a per-row target | detail | Builder | |
| 66 | 6 | Owner person is checked at submit through FixedNodes (visible Person of the realm) | error on unknown or invisible person | friendly early failure; the proposer checks again | detail | Builder | |
| 67 | 6 | The partial is included from _mapping.blade.php instead of show.blade.php | _owner.blade.php added, show.blade.php untouched | the mapping form lives in _mapping | detail | Builder | |
| 68 | 6 | Test mapping uses Artist+Work with a MADE edge | ImportMapping requires every mapped label to be connected by an edge, so a one-label mapping is invalid; unchanged |  | detail | Builder | |
| 69 | 6 | Relation filtering of the owner row reuses ImportMappingRows via a hidden [data-from]=Person and a [data-to] kind select; no TS change |  |  | detail | Builder | |
| 70 | 7 | How to enforce 'an item with options cannot be approved' (ExtractionReview is outside Phase 7) | Lane 7 edits ExtractionReview: approve and edit refuse an item with options; link keeps the Phase 5 rule (any visible node of the label, options are the offered choice); approveAll skips optioned nodes and their edges, leaving them proposed | PRD-006 #3 holds through the refused approve and the endpoint rule, and #5 keeps the reviewer free to pick any node; rejected: link restricted to the options (contradicts #5) | scope | Oracle | |
| 71 | 5 | Wave 2 review findings 3, 4 and 6 (alias race, alias in a second Neo4j commit, a redirect query per write) | Two fix specs at the end of Phase 5 | Atomicity of review decisions and a lost alias are data-integrity issues; the per-write query slows rebuilds; rejected: leave as open points | detail | Oracle | |
| 72 | 5 | How the link fact and its alias share one graph transaction | `GraphAmendments::alias()` takes an optional list of `GraphWrite`s written before the alias in the same `writeAll`; `ExtractionReview::decide()`'s `$after` callback became `$write`, which writes the fact in place of the plain write (the link passes the fact to `alias`) | one write path, one Neo4j commit; the NoteFact and amendment rows stay in the same database transaction | detail | Builder | |
| 73 | 5 | Test for a refused alias | the test removes `aliases` from the Person label in config, so the alias addition is refused after the fact is in the graph transaction; it asserts the item stays proposed, no amendment, no NoteFact, no extra node and no MENTIONED_IN of the note | a config change, not a mock of app code; it failed before the fix with the mention left behind | detail | Builder | |
| 74 | 5 | Shared node lock | `GraphAmendments::nodeLock(id)` names it, `lockNodes(ids)` takes them sorted and once each (no deadlock between callers); `NodeMerge::merge` takes both inside its transaction before reading the nodes, and an alias takes the lock of the node and of the survivor a merged-away id redirects to | without the survivor lock an alias addressed by an old id would add to the survivor while a merge of that survivor reads its names | detail | Builder | |
| 75 | 5 | How the lock is tested | a second database connection holds the node lock (`pg_try_advisory_lock`, so a mistake fails instead of hanging), the test connection uses `lock_timeout` 200ms and the merge or alias must fail on the lock timeout; the redirect case seeds the redirect directly, because a merge earlier in the same test keeps its transaction-scoped locks under RefreshDatabase | Postgres advisory locks are the shared state; the alias-side test passed first since alias already locked its node, it pins the contract | detail | Builder | |
| 76 | 5 | Full suite | 1802 passed, 1 failed: `NoteQueryAuditTest` reports `Graph/PersonFacts.php` (Phase 8 file, not touched by this spec, static scan) | outside this spec; for the orchestrator | detail | Builder | |
| 72 | 5 | Phase check 8: closed shared edges block a merge forever | Fix spec 5.9: only open shared edges refuse a merge | The refusal message tells the admin to close the edge first; rejected: refuse any shared edge | detail | Oracle | |
| 73 | 8 | Phase check of Phase 8 | Two fix specs: links only to person pages, incoming facts read in their direction | A Place link was a 404 and incoming facts read backwards; rejected: leave for later | detail | Oracle | |
| 74 | 5 | Supersedes decision 49: what happens to an edge between the two merged nodes | A merge of two nodes that share an open edge is refused; the admin closes or rejects that edge first | A self-loop pollutes neighbours and family relations and a rebuild reproduces it; found by the wave 2 review ([ADR-018](../adrs/ADR-018-edge-ids-and-graph-amendments.md)) | detail | Oracle | [ADR-018](../adrs/ADR-018-edge-ids-and-graph-amendments.md) |
| 77 | 5 | Where the redirects of one writeAll call live | `NodeRedirects::of(realm)` reads every redirect of the realm in one query into a new value `app/Graph/RealmRedirects` (chains and the 50-hop loop guard in memory); `GraphWriter` caches it per realm for the running `writeAll` call and clears it afterwards; `NodeRedirects::resolve` delegates to it, so `GraphAmendments` keeps one chain walker | merges are rare, so a realm's redirects are small; a merge records its redirect before it calls `writeAll`, so the cache never misses one; rejected: a query per id set (the old cost) or a cache that outlives the call (stale after a merge) | detail | Builder | |
| 78 | 5 | Tests of spec 8 | `NodeMergeTest` counts `node_redirects` queries during a rebuild after a merge (1, was one per write) and checks the graph is unchanged; `NodeRedirectTest` pins the loop refusal, which passed on the old code too, because the chain walk moved into memory where a broken guard would hang | full suite: 1804 passed, 1 failed: `NoteQueryAuditTest` flags `Graph/PersonFacts.php`, also failing on HEAD without this spec (Phase 8, see decision 76) | detail | Builder | |
| 79 | 5 | Tests of spec 9 | one `NodeMergeTest` closes the Eva-Jantje `PARENT_OF` (valid_to 2099-01-01, since a close must end after the edge starts), merges, checks the closed self-loop on the survivor with its id, source note and valid_to and that a rebuild gives the same graph; the move queries already turned an edge between the two into a self-loop, so only the refusal needed `valid_to IS NULL` | full suite: 1805 passed, 1 failed: `NoteQueryAuditTest` flags `Graph/PersonFacts.php` (pre-existing, decisions 76 and 78) | detail | Builder | |
| 80 | 7 | Where EmbedEntityNames is dispatched | from `GraphWriter::writeAll()` after the commit, once per realm touched by a GraphWrite, AliasAddition or NodeMergeChange (not for EdgeClosure); realm ids are collected during the loop because `$writes` may be a generator | the one write path sees every write, the rebuild included (it goes through writeAll), and no caller outside Phase 7's files had to change | detail | Builder | |
| 81 | 7 | Job behaviour | `afterCommit`, 3 tries, backoff [10, 60]; a realm without an embeddings model (ModelNotConfigured/ModelCapabilityMissing) or a deleted realm is skipped; ModelCallFailed propagates for the queue retry; batches of 64 names per embedDocuments call | same pattern as EmbedNote | detail | Builder | |
| 82 | 7 | Entity nodes | every ontology label except `Note` with a name or title | NoteChunk and Note are not entities | detail | Builder | |
| 83 | 7 | Name text | name then aliases, trimmed, comma separated ("Jan, dad, Pa") via `EmbedEntityNames::text()` | stored as `name_embedding_text` so a change is detected by comparison | detail | Builder | |
| 84 | 7 | setNameEmbeddings scope | only nodes with the given realm_id and not :Note; other ids are silently skipped (MATCH filter) | a background job must not fail on a node merged or deleted meanwhile | detail | Builder | |
| 85 | 7 | Note query embedding | `embedQuery($note->text)` once per lookup; no embeddings model -> fulltext only; ModelCallFailed propagates so the extraction job retries | plan says "note query embedding" | detail | Builder | |
| 86 | 7 | Cosine threshold | only positive plain cosine (`2s - 1 > 0`) counts; no new config key | without it every visible node fills the cosine ranking; a tunable threshold would be a new config key (contract) | detail | Builder | |
| 87 | 7 | RRF | k = 60, rank from 1, sum over the fulltext and cosine rankings (each limited to 20), ties by id | standard RRF constant | detail | Builder | |
| 88 | 7 | Scores of graph candidates | author and relational candidates get score 1.0 | they come from the graph, not from text similarity; every candidate still has a score | detail | Builder | |
| 89 | 7 | Candidate shape | `{id, label, name, score, role (author/relation/name), phrase (string/null), ambiguous (bool)}`; dedup by id keeping the first (author, then relations, then names), cap 20 overall | one list for prompt and parser | detail | Builder | |
| 90 | 7 | Author candidate visibility | the linked node is read by id and realm (must be a Person of the note's realm), without the edge-visibility check | it is the author's own person, chosen by an admin; a person with no visible facts yet must still resolve "I"; a link to a node of another realm gives no candidate (tested) | detail | Builder | |
| 91 | 7 | Relational phrase | term matched as a whole word, case-insensitive, with a preceding "my " kept in the phrase ("my sister", "dad"); once per term in order of appearance; the edge passes `PermissionFilter::cypher(author, realm, 'r', Validity::now())` | "now" excludes closed edges; directions `in`/`out`/`both` in config | detail | Builder | |
| 92 | 7 | Relational config validation | RelationalTerms refuses a type that is not UPPER_SNAKE_CASE or an unknown direction (InvalidArgumentException) | both end up in query text | detail | Builder | |
| 93 | 7 | Options content | `options` stores the candidates of the phrase as `{id, label, name}` (same snapshot shape as `suggested_match`), not bare ids | the review view needs the names without a graph read; ids are still all there | detail | Builder | |
| 94 | 7 | Suggested match shape | the parser now stores only `{id, label, name}` of a candidate as suggested_match (score/role/phrase dropped) | keeps the stored match and the output hash independent of lookup scores | detail | Builder | |
| 95 | 7 | Output hash | parsed items now always carry an `options` key, so the first re-extraction after upgrading never matches an older reviewed hash | one-time effect; the prompt changed anyway | detail | Builder | |
| 96 | 7 | Review view | an item with options shows "Ambiguous: pick who is meant" and one link button per option (posting node_id to the existing link route); its Approve button and Edit form are hidden; "Link to another node" stays | Oracle answer 1 | detail | Builder | |
| 97 | 7 | Prompt | candidate lines get " (the author: I, me, my)", ' ("my sister")' / ' ("my sister", ambiguous)' or " (score 0.032)"; two instruction lines explain author and phrase marks | spec "the prompt names it for I, me and my" | detail | Builder | |
| 98 | 7 | Extractor.php | unchanged; it stores the parser's items (now with options) as before | nothing else needed | detail | Builder | |
| 99 | 7 | Test infra | lanes share neo4j-test and it was wiped mid-run by another lane; I ran on a private container `ithildin-neo4j-lane-p7` on the ithildin_test network (`-e NEO4J_URI=...`, removed at the end). Final full suite there: 1812 passed, 1 failed = TestIsolationTest, which fails only because NEO4J_URI pointed at the private container | as in decision 42 | detail | Builder | |
| 100 | 7 | Tests outside the phase's test files | EvalCommandTest fakes EmbedEntityNames next to EmbedNote (its embedding counts and embedding failures are about notes); CandidateLookupTest compares only id/label/name of candidates; ExtractionParserTest expects the new `options` key | behaviour changes of this phase, not regressions | detail | Builder | |
| 101 | 7 | Pint | the repo is not Pint-clean on untouched files either (e.g. Extractor.php), so I followed the surrounding style and did not reformat |  | detail | Builder | |
| 102 | 7 | TDD order | specs 2-4 and 6 (one class) were written test-first as one test file and committed as one green commit; spec 5 and 7 likewise (AmbiguousRelationTest verified red: 6 of 8 failed before the change) | honesty about cycle size | detail | Builder | |
| 103 | 7 | Oracle answer 1 (scope) | lane 7 edited app/Extraction/ExtractionReview.php: approve()/edit() refuse a node with options ("Item {key} is ambiguous; link it to one of its options or reject it."), link() keeps accepting any visible node of the label, approveAll() skips optioned nodes and their edges and does not count them | please add `app/Extraction/ExtractionReview.php` to Phase 7's **Files:** in the plan, as the Oracle asked (I may not edit the plan) | detail | Builder | |
| 104 | 7 | ADR-019 | created `docs/anvil/adrs/ADR-019-exact-cosine-name-candidates.md` (a planned file of this phase); the ADR index `docs/anvil/adrs/README.md` is NOT updated (lanes may not edit it) | the orchestrator should add the ADR-019 row | detail | Builder | |
| 105 | 8 | NoteQueryAudit flags PersonFacts after the wave 3 merge | Fix spec at the end of Phase 8 | The full suite must be green; rejected: allowlist a read path | detail | Oracle | |
| 106 | 8 | Person visibility gate | checked over a very wide period, facts use the asked validity | a person whose facts all closed stays reachable instead of 404 | detail | Builder | |
| 107 | 8 | "valid on" date | the whole day (start to next day), period "to" inclusive | a fact closed or opened on that day still shows | detail | Builder | |
| 108 | 8 | may_correct and may_hide | true when the fact has the user's linked person as an end | matches Phase 11 "about a member"; no action buttons yet (Phase 11 owns routes) | detail | Builder | |
| 109 | 8 | Controller | new PersonPageController (PersonController already adds people) | avoids mixing read and write | detail | Builder | |
| 110 | 8 | _forms.blade.php | not touched, nothing needed | none | detail | Builder | |
| 111 | 8 | PeopleScreenTest regex | allows the new link around the name | markup change | detail | Builder | |
| 112 | 8 | Commit trailer | none added | user's CLAUDE.md forbids AI attribution | detail | Builder | |
| 113 | 8 | NoteQueryAudit fix | `PersonFacts` skips `Note` ends with `NOT 'Note' IN labels(o)` instead of `NOT o:Note`; same result, no `:Note` token for the audit, WRITE_PATHS unchanged | the audit stays strict; rejected: allowlist the path | detail | Builder | |
| 114 | 10 | realm_links and same_as_proposals have no realm_id; may they go into ithildin.global_tables | Yes: both in global_tables, foreign keys to realms kept, migration docblock says they span two realms and are global-admin only | They describe a relation between two realms by design; rejected: a duplicated realm_id that can drift, audit changes for two tables | scope | Oracle | |
| 115 | 10 | A SAME_AS edge carries side A's realm_id, so generic reads would leak B's node | PermissionFilter adds `linked_realm_id IS NULL` for every role, admins included; only code that crosses on purpose (PersonFacts) follows a cross-realm edge with its own checks | Permissions stay in the one filter and traversal never enters a realm the caller is not a member of; rejected: every reader checking o.realm_id (leaks in PeopleDirectory and visibleNode today) | scope | Oracle | |
| 116 | 5, 7, 8 | Wave 3 review findings needing a decision (alias race, relational terms of other people, per-phrase options, one embedding job per realm, self-loops on the person page, untested fixes) | Fix specs 5.10, 7.8-7.11 and 8.7-8.8 | A lost alias is data integrity (decision 71); "her sister" must not resolve through the author; rejected: open points | detail | Oracle | |
| 117 | 9 | May Phase 9 add a `closes` column and a GraphAmendments method so the fact and its closures land in one graph transaction | Forward migration `2026_12_05_900900_add_closes_to_extraction_items` (json, cast on ExtractionItem) and `GraphAmendments::closeAll(actor, realm, edgeIds, validTo, ?sourceNoteId, writes)`: sorted edge locks, one close amendment per edge, writes first then closures in one writeAll; close() delegates to it; an ended edge writes only closures | Atomic and rebuildable like alias() (decision 72); rejected: fact then close() per edge (an edge without its NoteFact), closes inside the proposal JSON | scope | Oracle | |
| 118 | 5 | Where alias() re-resolves after the locks | `record()` takes an optional check run right after `takeLocks()`, before the amendment row; `alias()` passes `refuseUnlockedTarget()`, which resolves the node again and refuses when the lock of its target is not among the taken locks | one transaction and one locking round as the spec asks; `close()` passes no check | detail | Builder | |
| 119 | 5 | Test of spec 10 | `ReviewLinkAnyNodeTest` links to Jan and seeds the redirect Jan to Johannes from a `DB::listen` hook right after the first `node_redirects` query (the resolve in `alias()`), with its merge amendment created beforehand; asserts the refusal, item still proposed, only the seeded amendment, no NoteFact and Jan's aliases unchanged | the race window sits between two queries of one call; a query hook seeds real database state there without mocking app code; the target is Jan itself (not yet redirected), the plan's "survivor" being the node the first resolve settled on | detail | Builder | |
| 120 | 10 | Facts from a linked realm on the person page link into the active realm (404) and show no origin | The lane edits `_fact.blade.php` (and `person.blade.php` to pass the realm): a fact of another realm shows "in {realm}" and renders its other end and source as plain text; facts of the active realm are unchanged | Dead links and no origin do not deliver PRD-006 #13 honestly; rejected: realm-switching links (larger scope, can come later), leaving dead links | scope | Oracle | |
| 121 | 7 | Word before a bare term | the word right before it, separated only by whitespace and made of letters, digits and apostrophes (straight and curly); punctuation in between ("Dad, my son") or nothing before it counts as no word; "'s" checked with both apostrophes | "Lisa’s dad" from a phone keyboard must not resolve through the author | detail | Builder | |
| 122 | 7 | Skipped occurrence | an occurrence that does not count does not use up its term, so "her sister and my sister" still gives "my sister" | once-per-term dedup applies to counted terms only | detail | Builder | |
| 123 | 7 | Spec 8 tests | new `tests/Feature/Extraction/RelationalTermsTest.php` calls `RelationalTerms::in()` directly with the spec's phrases | the rule lives in that class; the graph path is already covered by CandidateResolutionTest | detail | Builder | |
| 124 | 7 | Spec 7.9's test ("my dad"/"my father", one parent) cannot go red | Test the partial overlap instead: parents Jan and Ria, siblings Jan and Eva, "my dad and my sister" gives Eva's item [Eva, Jan] and the parent item [Jan, Ria]; CandidateLookup attaches per-phrase `options` before the dedup and the parser uses them | Same fix, a test that fails when it is reverted; rejected: a regression test that passes from the start, dropping the spec | detail | Oracle | |
| 125 | 9 | isSingle of a synonym | follows its canonical type (MARRIED_TO is single); unknown type throws UnknownOntologyType; missing flag = false | one ontology reader, same rules as endpoints() | detail | Builder | |
| 126 | 9 | Prompt | relationship lines of single types end in " (one at a time)"; the edge instruction explains ended, valid_to and that a move under a single type replaces the old fact (do not mark the old one ended) | the model needs to know which types replace each other | detail | Builder | |
| 127 | 9 | Schema validator | gains the JSON type `boolean` | needed for `ended` | detail | Builder | |
| 128 | 9 | Parser output shape | `ended` (only when true) and `valid_to` (only when set) are added to an edge proposal only when present, so existing proposals and output hashes are unchanged | avoids a forced re-review after upgrading (contrast decision 95) | detail | Builder | |
| 129 | 9 | valid_to validation | same forms as valid_from (YYYY, YYYY-MM, YYYY-MM-DD, real calendar date); must lie after valid_from when both are given (first moment of each compared); parser drops with "Invalid valid_to ..." or "valid_to ... does not lie after valid_from ...", review refuses the same | "invalid dates are validation errors" | detail | Builder | |
| 130 | 9 | ContradictionFinder signature | `closes(User, Realm, type, fromId, toId, bool ended, DateTimeInterface moment): list<{id, description}>`; description "Bas LIVES_IN Utrecht (since 2019-01-01)" | moment is needed to skip edges the new fact cannot close | detail | Builder | |
| 131 | 9 | Open edge | `r.valid_to IS NULL`, `r.id IS NOT NULL`, passes `PermissionFilter::cypher(user, realm, 'r', Validity::now())` (realm, role, visibility, hidden_for), and starts before the moment (an edge starting at or after the new fact's start is not closed by it, and a close there would be refused anyway) / |  | detail | Builder | |
| 132 | 9 | Whose visibility | the note author's, for storing and at approval; the author's view is never wider than the reviewer's (the reviewer is the author or an admin), so an admin reviewing cannot close a fact the author cannot see | privacy; avoids closing facts from notes the author never saw | detail | Builder | |
| 133 | 9 | When `closes` is filled | recomputed for every proposed edge of the extraction after each node approval or link (inside the decision transaction); null while either end is not approved; recomputed and stored again at edge approval with the final ends | ends are only known once nodes are decided | detail | Builder | |
| 134 | 9 | Closing moment | ended edge: its valid_to, else valid_from, else note creation time; other edges: valid_from, else note creation time (each as the first moment of the date, UTC) | plan rule plus the natural end date for "ended" | detail | Builder | |
| 135 | 9 | Ended edge on approval | no NoteFact and no new edge; only the closures, recorded with the note as source_note_id; with nothing to close it is just approved | "unless it only ends a fact" | detail | Builder | |
| 136 | 9 | Edge with its own valid_to (not ended) | written open as a NoteFact and closed in the same graph transaction by a `close` amendment of its own edge id at valid_to; closes nothing else; refused when valid_to is not after its start (valid_from, else the note date) | GraphRebuilder does not carry valid_to from note fact payloads, so a close amendment is the rebuildable way (no change to GraphRebuilder needed) | detail | Builder | |
| 137 | 9 | Refused closure at approval | GraphWriteRefused from closeAll becomes ReviewDecisionRefused ("A fact this edge closes changed meanwhile; ..."); the DB transaction rolls back: no NoteFact, no amendment, no graph write, item stays proposed | Oracle answer 1 | detail | Builder | |
| 138 | 9 | closeAll with an empty edge list | writes the given facts and records nothing (tested) | Oracle answer 1 asked to pick and test one | detail | Builder | |
| 139 | 9 | closeAll ordering | edge ids de-duplicated, locks `graph-amendment:{edgeId}` sorted, amendments returned in the order of the (de-duplicated) edge ids; close() delegates to closeAll; record() kept for alias | Oracle answer 1 | detail | Builder | |
| 140 | 9 | Review edits of ended / valid_to | not editable on the review screen (the edit route's validation lives in ItemDecisionController, outside Phase 9 Files); an edit keeps the proposal's ended and valid_to because edits merge over the current version | scope | detail | Builder | |
| 141 | 9 | Review view wiring | one `@include('review._closes', ...)` line added to `resources/views/review/_item.blade.php` (outside Files; thin view wiring for the planned `_closes` partial) | the partial needs a place on the page | detail | Builder | |
| 142 | 9 | Extra files touched (Oracle answer 1) | `database/migrations/2026_12_05_900900_add_closes_to_extraction_items.php`, `app/Models/ExtractionItem.php` (closes array cast), `app/Graph/GraphAmendments.php` (closeAll), `tests/Feature/Graph/GraphAmendmentsTest.php`, `tests/Feature/Graph/OntologyTest.php` / |  | detail | Builder | |
| 143 | 9 | TDD order | specs 1-3 and closeAll were run red before the code; the review tests of specs 4 and 5 were written before the review code but not run red on their own (they could not pass without the new column and code) | honesty | detail | Builder | |
| 144 | 9 | Test infra | the shared neo4j-test was wiped by the other lane mid-run (failures moved between runs, "no such fulltext schema index"); as lanes 4 and 7 did, I verified on a private container `ithildin-neo4j-lane-p9` on the ithildin_test network via `-e NEO4J_URI=...` (removed at the end). Final runs there: Extraction 283, Review 168, Graph 325, Import 317, Eval 123, NoteQueryAudit 5, all passed / |  | detail | Builder | |
| 145 | 10 | Oracle answer-1 (scope) | `realm_links` and `same_as_proposals` added to `ithildin.global_tables` (config/ithildin.php); migration docblock says both span two realms and are global-admin only | please record in the plan's decisions table and add config/ithildin.php to Phase 10 Files | detail | Builder | |
| 146 | 10 | Oracle answer-1 (scope) | `PermissionFilter::roleCondition()` adds `linked_realm_id IS NULL` for every role (admin branch and $realmOnly); `cypher()` docblock extended; tests in tests/Feature/RealmLinks/SameAsPermissionTest.php (every role of A only + global admin; node of A not visible via SAME_AS alone; member of both crosses only via PersonFacts) | please record in the decisions table and add app/Permissions/PermissionFilter.php to Phase 10 Files | detail | Builder | |
| 147 | 10 | Oracle answer-3 (scope) | resources/views/graph/_fact.blade.php: a fact whose realm_id differs from the page realm shows "in {realm}" and renders the other end and source as plain text; $realm was already in scope, person.blade.php untouched | please add the view to Phase 10 Files and record the decision | detail | Builder | |
| 148 | 10 | Active link uniqueness | partial unique index `realm_links_one_active` (realm_a_id, realm_b_id) WHERE unlinked_at IS NULL plus CHECK realm_a_id < realm_b_id; RealmLinker orders the realms and turns the unique violation into RealmLinkRefused | the database enforces it under concurrency | detail | Builder | |
| 149 | 10 | Refusal type | new `App\RealmLinks\RealmLinkRefused` (self-link, already linked, already decided, link no longer active, already unlinked); authorisation is AuthorizationException (403) | same pattern as NodeMerge | detail | Builder | |
| 150 | 10 | ProposeSameAs matching | terms = normalised name plus normalised aliases; a pair matches when the two nodes share a label and any term (so a name equal to the other's alias also counts); entity nodes = labels(n)[0] in ontology labels except Note, with a name or title | "equal normalised names or a shared alias"; reading labels from the ontology keeps the NoteQueryAudit strict (no NoteChunk token) | detail | Builder | |
| 151 | 10 | ProposeSameAs reads | raw system-level read of both realms (no permission filter), since only global admins see and decide proposals | proposals are an admin tool | detail | Builder | |
| 152 | 10 | Decided pairs | a pair is skipped when any link of the same realm pair has an approved or rejected proposal for it; open proposals of an earlier link do not block a new proposal; firstOrCreate makes rerunning the job idempotent; a link unlinked before the job runs proposes nothing | plan: "re-linking reproposes only pairs without a decided proposal" | detail | Builder | |
| 153 | 10 | Open proposals after unlink | they keep status open but cannot be approved or rejected (RealmLinkRefused) and the screen only lists proposals of active links | no extra status needed | detail | Builder | |
| 154 | 10 | Source kind link | `Provenance` gains `realmLinkId` as third exclusive source (sourceKind `link`, sourceId the link id, edge property `realm_link_id`) | decision 10 left `link` for Phase 10 | detail | Builder | |
| 155 | 10 | Write path objects | new value objects `app/Graph/SameAsLink.php` and `app/Graph/SameAsClosure.php` handled by `GraphWriter::writeAll` like EdgeClosure; neither queues EmbedEntityNames | keeps one write path and one transaction | detail | Builder | |
| 156 | 10 | SAME_AS edge properties | id = EdgeWrite::idOf(realmA, 'link', linkId, 'SAME_AS', from, to) from the ids the amendment named; realm_id = link's realm A, linked_realm_id = realm B, realm_link_id, author_id = approving admin, visibility shared, origin user, status approved, confidence 1.0, valid_from = approval time, same_as_amendment = amendment id | plan; shared because only filtered crossing reads it | detail | Builder | |
| 157 | 10 | Direction | the edge always runs from the node in the link's lower-id realm to the node in the other realm; GraphWriter refuses swapped ends, two nodes of one realm, different labels or a Note | one canonical direction keeps ids unique | detail | Builder | |
| 158 | 10 | Plain SAME_AS | GraphWriter refuses any SAME_AS edge in a plain GraphWrite (it comes only from a reviewed proposal) | spec "SAME_AS without an active link is refused" | detail | Builder | |
| 159 | 10 | Active link check | new `app/RealmLinks/ActiveRealmLinks::joins()` used by GraphWriter (Postgres, outside a replay requires unlinked_at null; on replay only that the link joins the realms) | keeps Eloquent out of the writer, as with NodeRedirects | detail | Builder | |
| 160 | 10 | Amendment shape | same_as: realm_id = realm A, node_ids [nodeA, nodeB], payload {realm_link_id, linked_realm_id, author_id, valid_from}; unlink: realm_id = realm A, payload {realm_link_id, linked_realm_id, valid_to}; both take advisory lock graph-amendment:realm-link:{id} | author_id in payload so a replay keeps it even when the user was deleted (actor_id is nullOnDelete) | detail | Builder | |
| 161 | 10 | GraphAmendments edits | additive only (sameAs(), unlink(), linkLock(), two new arms in change()), per live decision 2 | merge with lane 9's closeAll() | detail | Builder | |
| 162 | 10 | Decision locking | approve/reject/unlink lock the realm_links row (and the proposal row) FOR UPDATE, so an approval cannot slip past a concurrent unlink; the graph change runs before the status update so a refused write leaves the proposal open | atomic decisions | detail | Builder | |
| 163 | 10 | Rebuild | GraphRebuilder also replays the same_as and unlink amendments of links whose realm B is the rebuilt realm (payload->realm_link_id in those links), because deleting B's nodes drops those edges | either side's rebuild reproduces the graph (tested both sides, with relink) | detail | Builder | |
| 164 | 10 | Merged ends | SameAsLink resolves each end through the redirects of its own realm, so a SAME_AS whose B end was merged lands on the survivor in a rebuild (the live merge already moves it) | consistent with decision 44 | detail | Builder | |
| 165 | 10 | PersonFacts crossing | for every active link of the realm, SAME_AS edges valid for the asked validity from the Person to a Person of another realm; facts read with cypher(user, B, 'r', validity) only when RealmAccess allows the user in B; every fact now carries realm_id and realm_name; may_correct/may_hide use the linked person in the fact's own realm; an unlinked link stops crossing for every date, also before the unlink | plan says "valid SAME_AS of an active link" | detail | Builder | |
| 166 | 10 | PersonFacts query | now also matches p by realm_id | belt and braces with the crossing | detail | Builder | |
| 167 | 10 | Admin screen routes | GET/POST /admin/realm-links, DELETE /admin/realm-links/{link}, POST /admin/realm-links/proposals/{proposal}/approve and /reject (names admin.realm-links.*); refusals come back as validation errors on realm_b, proposal or link; navigation item "Realm links" for global admins | same shape as the ontology screen | detail | Builder | |
| 168 | 10 | Test infra | the shared neo4j-test was wiped by another lane once; I ran on a private container ithildin-neo4j-lane-p10 on the ithildin_test network (-e NEO4J_URI=...), removed at the end. Full suite there: 1898 passed, 1 failed = TestIsolationTest, which fails only because NEO4J_URI pointed at the private container | as in decisions 42 and 99 | detail | Builder | |
| 169 | 10 | TDD note | commit 4897d5a (migration) was made while SchemaRealmColumnTest failed on the new tables; fixed in 009a2c0 after Oracle answer-1 | honesty about one red commit in the full suite | detail | Builder | |
| 170 | 7 | Where per-phrase options live (spec 7.9) | every relational candidate carries `options` (all `{id, label, name}` of its phrase when ambiguous, else null; name and author candidates null) and `ambiguous` is derived from it; the parser reads the named candidate's own `options` and `ambiguousOptions()` is gone | the dedup keeps one candidate per id, so the options must be attached before it; a person reached by two phrases keeps the options of the first phrase on its own candidate, the other phrase's items still list it | detail | Builder | |
| 171 | 7 | How spec 7.11 reaches the private Extractor::hash | the test in tests/Feature/Extraction/ExtractorTest.php calls hash() through ReflectionMethod with three ParsedExtraction values (no options key, options null, options set) and expects the first two equal and the third different; verified red with 6fc41ef reverted | the spec names the method; a behavioural test would have to rebuild the pre-upgrade hash by hand, which restates the algorithm | detail | Builder | |
| 172 | 10 | Phase check of Phase 10 | Two fix specs: an unlink confirmation page, buttons that name their proposal or link for screen readers | Unlinking closes every SAME_AS of a link at once and the repeated buttons were indistinguishable; rejected: leave as is | detail | Oracle | |
| 173 | 10 | Unlink confirmation (spec 10.7) | the count of SAME_AS edges to close is the number of approved proposals of the link (each approval writes exactly one edge), read from Postgres without a graph query; an already unlinked link throws a ValidationException on `link`, shown by the existing error block on the index; the index Unlink is an `a.button` | the plan is silent on how to count; proposals are the record of approvals | detail | Builder | |
| 174 | 10 | Screen reader names (spec 10.8) | the proposal pair is built once per item in a `@php($pair)` as "name_a (realm A) = name_b (realm B)" and shared by Approve and Reject; Unlink uses the translatable `:a and :b`; the test asserts the hidden span sits inside the closing `</button>`/`</a>` | the plan gives the format by example only | detail | Builder | |
| 175 | 11 | Files outside Phase 11 and the shape of a correction extraction | Additive: EdgeHiding with a hideIn arm in GraphWriter (refuses unknown, other-realm and SAME_AS edges); NoteCapture lets any member capture with origin correction (other origins unchanged); ReviewQueue own-notes branch skips corrections; PersonFacts returns hidden. Correction extraction created as Proposed without the LLM: closure item c1 (closeAll, no NoteFact), for replace an edge item e1 with fixed ends approved only after c1; closing moment valid_to else note time | One write path, one filter and a strict note audit; PRD-006 #9-#11 already allow readers to correct; rejected: Note::create in FactCorrections with an audit allowlist, hiding outside the write path | scope | Oracle | |
| 176 | 9, 10 | Wave 4 review findings needing a decision (reversed symmetric facts, closing moment of an ended edge, SAME_AS for nodes created after linking) | Fix specs: a symmetric flag (PARTNER_OF, SIBLING_OF) with undirected matching in ContradictionFinder; decision 134 revised (ended edge closes at valid_to, else note time); a Propose again action for active links | Correctness against PRD-006 #7 and keeping #12 useful; rejected: both directions for every type, automatic or scheduled proposal runs | scope | Oracle | |
| 177 | 9 | Revision of decision 134 | An ended edge closes at its valid_to, else the note's creation time; valid_from is never its end | valid_from is when the fact started, so closing there is refused or too early | detail | Oracle | |
| 178 | 9 | How the symmetric match is built (spec 9.6) | ContradictionFinder matches `(a)-[r]-(b)` for a symmetric type and `(a)-[r]->(b)` otherwise; the ends condition lives in a private `endsCondition()`; rows are made distinct per edge and the description uses `startNode(r)`/`endNode(r)`, so a reversed edge reads in its stored direction. Full suite in lane 3: 1972 passed, 1 failed (RestoreCommandTest leftover-nodes case), which passes alone; the shared neo4j-test is also used by the p11/p12 lanes | an undirected match binds each edge twice when both ends qualify, and the proposal must show the edge as stored; rejected: two directed queries merged in PHP | detail | Builder | |
| 179 | 9 | Start of the ended edge in the spec 9.7 test | the ended LIVES_IN starts in 2019, the start of the open Utrecht edge the suite sets up, instead of 2015 | same case as the spec (an ended edge whose valid_from equals the open edge's start, no valid_to); a separate 2015 fact would need its own setup without testing more | detail | Builder | |
| 180 | 10 | Propose again (spec 10.9) | `RealmLinker::propose()` checks the link is still active (refreshed) and dispatches `ProposeSameAs`, which already skips decided and already proposed pairs; a refusal becomes a ValidationException on `link`; the redirect flashes `same-as-proposing`; the button is a POST form next to Unlink | reuses the job's own idempotency and decided-pair rule; no row lock since the job itself re-checks the link | detail | Builder | |
| 181 | 11 | Oracle answer 1 (scope) | Option A: lane 11 also touched `app/Graph/GraphWriter.php` (new `hideIn()` arm), new `app/Graph/EdgeHiding.php`, `app/Notes/NoteCapture.php` (origin correction needs only `RealmAccess::allows`), `app/Extraction/ReviewQueue.php` (own-notes branch excludes origin correction), `app/Graph/PersonFacts.php` (`hidden` per fact); correction shape as proposed | please add these files to Phase 11 Files and record the decision and shape in the decisions table | detail | Builder | |
| 182 | 11 | "About" rule in one place | new `app/Graph/FactsAboutMembers.php::fact(member, realm, edgeId)`: the edge in the realm, visible to the member through `PermissionFilter::cypher()` over all time (so closed and hidden-for-them facts are found), with one end = `PersonLinks::personOf()`; otherwise AuthorizationException | DRY between FactCorrections, FactHiding and FactCorrectionController; new file in the planned app/Graph directory | detail | Builder | |
| 183 | 11 | Subject must see the fact | a `reader_own` member does not see facts others wrote about them, so cannot correct or hide those (403) | permissions stay in the one filter; tests use `reader_all` subjects | detail | Builder | |
| 184 | 11 | Hide state rules | hiding a hidden fact or showing a visible one is refused with GraphWriteRefused (validation error `fact` on the page); `hidden_for` = the member's user id; payload {hidden_for}; unhide payload []; advisory lock `graph-amendment:{edgeId}` like close; hide does not dispatch EmbedEntityNames | Oracle answer 1 | detail | Builder | |
| 185 | 11 | Two linked ends | when Bas hides a SIBLING_OF with Eva (also a member), Eva no longer sees it and cannot unhide it (403) | hidden_for holds one user, as planned | detail | Builder | |
| 186 | 11 | New enums | `App\Extraction\ExtractionItemKind` (node, edge, closure) used for the new code paths; existing 'node'/'edge' string literals left as they are | additive, no churn in other files | detail | Builder | |
| 187 | 11 | `App\Graph\CorrectionKind` (end, replace) | new enum for the correct() signature and form validation | plan names end/replace | detail | Builder | |
| 188 | 11 | Correction note text | "Correction of {from} {TYPE} {to} (since {date}):\n\n{explanation}"; visibility = the edge's `visibility` property | the note stays readable on its own | detail | Builder | |
| 189 | 11 | Closing moment | start of the given date (UTC) else the correction note's created_at; an end at or before the fact's valid_from is refused up front | Oracle answer 1; avoids a correction that can never be approved | detail | Builder | |
| 190 | 11 | Replace target | the end that is not the member's person is replaced; target by id must be a node of that label visible to the member in the realm; by name a new node of that label (id = uuid5 of the edge item at approval via `ExtractionReview::nodeId()`); the same node as the replaced end, an empty name or no target is refused | "same label as the replaced end" | detail | Builder | |
| 191 | 11 | Correction extraction | created directly with status Proposed (no Extractor, no LLM job); items c1 closure {edge_id, description, valid_to} and e1 edge {type, from: 'from', to: 'to', valid_from, ends: {from, to: {label, id, name, new}}}, confidence 1.0 | Oracle answer 1 | detail | Builder | |
| 192 | 11 | Review of corrections | correction items cannot be edited (ReviewDecisionRefused) and show no edit form; closure approval = `closeAll([edge_id], valid_to, note)` without NoteFact, a refusal (closed meanwhile) keeps it proposed; e1 refused until c1 approved; rejecting c1 rejects every open edge of the extraction; approveAll order closure, node, edge; e1 approval keeps a NoteFact with create_only existing ends and writes through the normal decide() path (author = member, the note's visibility) | Oracle answer 1 | detail | Builder | |
| 193 | 11 | Thin view wiring outside Files | `app/Http/Controllers/Review/ExtractionController.php` passes `closures` and `resources/views/review/show.blade.php` renders a "Facts to close" section (closure items were otherwise never shown); `resources/views/graph/person.blade.php` shows the session status and the `fact` error | same kind of wiring as decision 141; please add them to Phase 11 Files | detail | Builder | |
| 194 | 11 | Routes | GET/POST /graph/facts/{edge}/correct (graph.facts.correct, graph.facts.correct.store), POST/DELETE /graph/facts/{edge}/hide (graph.facts.hide, graph.facts.unhide); edge constraint `[A-Za-z0-9_.:-]+`; the active realm is used; refusals become validation errors (`kind` for corrections, `fact` for hiding); after a correction the member goes to their own person page with "Your correction waits for the review of an admin." | same shape as the person page routes | detail | Builder | |
| 195 | 11 | Person page actions | shown only for open facts of the active realm (not for closed facts or facts read through SAME_AS) with may_correct / may_hide; each button names its fact in an `admin-users__sr` span; a hidden fact shows "Hidden"; existing classes only (`_graph.scss` untouched) | closed facts cannot be corrected; linked-realm facts belong to the other realm | detail | Builder | |
| 196 | 11 | Test infra | the shared neo4j-test was wiped by the other lane mid-run (empty graph reads, results changing between runs); as in decisions 144 and 168 I ran on a private container `ithildin-neo4j-lane-p11` on the ithildin_test network (`-e NEO4J_URI=...`), removed at the end. Final run there: filter "Graph/Review/Extraction/Notes/Permissions/RealmLinks/Security", 1077 passed | honesty about the test setup | detail | Builder | |
| 197 | 12 | Where the new questions live | docs/eval/extraction-questions.json (type path allowed there), not evals/questions.json | the main file is asserted at exactly 30 questions (as in decision 79) | detail | Builder | |
| 198 | 12 | Order of extraction fixture notes | chronological for the moves (106, 107, 104, 105, 108) | closing a home only works when the earlier fact is written first | detail | Builder | |
| 199 | 12 | Fixture extraction approval | extract() links every proposed node that has a suggested match (no options) before approveAll | approveAll never links, so resolution would otherwise have created duplicates | detail | Builder | |
| 200 | 12 | Person of the owner | the person "Me" (found or entered through ManualEntry), linked via MemberAdministration::linkPerson | matches the graph fixtures and the fixture replies, which use "@Me" placeholders replaced by node ids in the test helper | detail | Builder | |
| 201 | 12 | Duplicate figure per run | no new column: ExtractionMetrics::forRealm gets an optional asOf (extractions created up to the run's finished_at), EvalReport (first global admin) prints it and the delta vs the other or baseline run | avoids a migration outside the phase Files; extract() is not part of make eval yet, so a stored figure would be empty | detail | Builder | |
| 202 | 12 | Replies fixture | node ids written as "@Name" are resolved against the graph in the test helper | candidate ids are random uuids | detail | Builder | |
| 203 | 12 | Test infra | shared neo4j-test was wiped by another lane (no such fulltext index); I ran on a private container ithildin-neo4j-lane-p12 (removed) |  | detail | Builder | |
| 204 | 13 | Extra columns | name_a and name_b (snapshot of names) next to the planned columns, plus decided_by/decided_at | the screen needs names without a graph read per row, as same_as_proposals does | detail | Builder | |
| 205 | 13 | Pair order | node ids stored in sorted order; the first node survives a merge | unique pair needs a stable order; the plan names no survivor | detail | Builder | |
| 206 | 13 | Reason | text "Equal names" or "Shared alias" | plan has a reason column but no values | detail | Builder | |
| 207 | 13 | Stale open pairs | run() deletes open pairs that no longer match (e.g. merged elsewhere) | otherwise a merge from the screen would fail on a gone node | detail | Builder | |
| 208 | 13 | Rare types | only types with at least one valid edge, MENTIONED_IN excluded, computed at view time, not stored | zero-edge ontology types would flood the list; plan stores only merge_candidates | detail | Builder | |
| 209 | 13 | Realm admin scope | the active realm only (global admins: all realms) | "their realm's pairs" | detail | Builder | |
| 210 | 13 | Navigation | item shown when mayManageMembers (realm admin of active realm or global admin) | same rule as Users and roles | detail | Builder | |
| 211 | 13 | Config | duplicates.rare_type_threshold reads env DUPLICATES_RARE_TYPE_THRESHOLD, default 3 | consistent with other config | detail | Builder | |
| 212 | 13 | Commit trailer | omitted the Co-Authored-By/Claude-Session trailers injected by the harness | the user's global CLAUDE.md forbids AI attribution | detail | Builder | |
| 213 | 13 | Extra files | docs/operations/duplicates.md, tests/Feature/Graph/DuplicateCheckCommandTest.php | docs and command test, inside planned directories | detail | Builder | |
| 214 | 11 | Wave 5 review findings needing a decision (replacing edge skips ContradictionFinder, hide check outside the lock, default closing moment unchecked) | Fix specs 11.6-11.8 | A correction is a source of closings like extraction (PRD-006 #7); record() already has a locked hook; decision 189 promised the up-front refusal; rejected: open points | scope | Oracle | |

## Amendment Log

| Date | Phase | Change | Reason | ADR |
|------|-------|--------|--------|-----|
