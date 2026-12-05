# PRD-006: Entity resolution, temporal edges and realm links

**Created:** 2026-12-04
**Status:** Approved
**Author:** Bas de Kort
**Source:** docs/briefing/ithildin-project-briefing.md (Roadmap phase 4, Extraction and entity resolution, Realms, Access and roles: Review and corrections, Risks); docs/design/ (Review, Admin-Graphs)

## Problem Statement

The biggest risk to Ithildin is a graph that fills with duplicates ("dad", "Dad", "Jan", "my father") and with facts that silently contradict each other over time, until nobody trusts it. Resolution has to happen before the LLM sees a note, with real candidates and their ids, and facts that change ("I used to play bass") have to be closed, not overwritten. The same matching is needed to link realms with reviewed `SAME_AS` edges, and members need a way to correct or hide facts about themselves that someone else entered.

## In Scope

- **Candidate lookup before extraction**: the note is embedded, then fulltext and vector lookups over names and aliases in the note's realm return candidate entities with their ids and a score; they replace the fulltext-only candidates of PRD-005.
- **Role and pronoun resolution**: "I", "me", "my" resolve to the author's person node; relational terms ("my sister", "dad", "my partner") resolve through the relations already in the realm (`SIBLING_OF`, `PARENT_OF`, `PARTNER_OF`); ambiguous cases are proposed with all candidates for the reviewer.
- **Members and person nodes**: people are created in People and facts, through the graph write path like any other node. In Users and roles a realm or global admin links a member, with or without a login, to one `Person` node of that realm, and can change or remove the link later (the first admin exists before their own person node does). The picker can also create a new person with the member's name, through the same write path. A link is per membership, unique in both directions, and every change is a membership event. Members cannot change their own link. Relinking moves no facts; it only changes whose facts count as "own" for corrections, hiding and "I" resolution. People and facts shows which people are members. Until a member is linked, "I" in their notes is proposed for review without an author candidate, and the app asks them to have an admin link them.
- **Whose data an import is**: the upload step has an optional person (default: the uploader's own person node) and one relationship type limited to those that start at `Person` (`OWNS`, `LIKES`, `WATCHED`, `LISTENS_TO` and the like). It becomes a fixed-node edge for every row, chosen by node id instead of a typed name; the generic fixed-node edges stay for other cases.
- **A friendlier import mapping screen**: rows for edges between columns and edges to a fixed node can be added and removed on the page without submitting it; the external id source field appears only for an `external_ids` target and is required there; a half-filled row is reported instead of dropped; the relation lists offer only the types the ontology allows between the chosen kinds; a fixed node is picked from the realm's existing nodes of that kind (or created by name); and Discogs disambiguation suffixes such as "Oasis (2)" are stripped from artist names when the external id source is `discogs`.
- **Merge in review**: "merge into existing node" moves the proposal onto the existing node and adds the new name as an alias.
- **Merge existing nodes**: an admin action that merges two nodes in a realm: edges move to the survivor, names become aliases, provenance is kept, and the merge is recorded so a rebuild reproduces it.
- **Temporal edges**: edges carry `valid_from` and `valid_to`. A new fact that contradicts an open one (for example a new `LIVES_IN`, or "I stopped playing bass") proposes closing the old edge with `valid_to` instead of changing it. Nothing is overwritten or deleted.
- **Time-aware reads**: the graph read path can ask for facts valid at a date or within a period; the default is "valid now".
- **Corrections by members**: a member can correct a fact about themselves that someone else entered. The correction is stored as a new note by that member; after review, the old edge is closed with `valid_to`.
- **Hiding facts about yourself**: a member can hide such a fact; the edge then becomes visible only to that member and to admins, enforced by the permission filter.
- **Realm links** (design: Admin-Graphs): a global admin links two realms. Matching entities across the linked realms are proposed as `SAME_AS` edges and reviewed like any other proposal; the admin can unlink, which closes the `SAME_AS` edges.
- **Cross-realm traversal**: read paths may follow `SAME_AS` into a linked realm only when the caller is a member of that realm, and then with the caller's role there.
- **Duplicate and ontology check**: a scheduled job lists near-duplicate nodes as merge candidates and rarely used relationship types for the admin.
- **Eval**: Path and Temporal questions that depend on resolution and validity dates.

## Out of Scope

- Agent tools and chat (PRD-007).
- Enrichment-driven matching on external IDs from APIs (PRD-008).
- Automatic merges without review.
- Deleting a person's data on request (backlog).

## User Roles

| Role | Goals | Key Interactions |
|------|-------|------------------|
| Reviewer (author, realm admin, global admin) | Attach facts to the right existing entities | Review screen: candidates, merge |
| Member with a login | Correct or hide facts about themselves | Fact detail: correct, hide |
| Realm admin, global admin | Keep the realm free of duplicates | Merge candidates list, merge action |
| Global admin | Connect realms without widening access | Realm links on Admin-Graphs |

## Acceptance Criteria

1. **Candidates by alias and vector**: for a fixture realm with "Jan" (alias "dad"), a note "dad bought a turntable" gets Jan as the top candidate in the extraction request.
2. **"I" resolves to the author**: a note "I like trip-hop" by Bas proposes `LIKES` from Bas's person node, not a new person.
3. **Relational resolution**: with `SIBLING_OF(Bas, Eva)` in the realm, "my sister" in a note by Bas resolves to Eva; with two sisters, both are offered as candidates and no edge is written without a reviewer's choice.
4. **Candidates respect permissions**: candidate lookup never returns nodes from another realm or nodes reachable only through edges the author cannot see.
5. **Merge in review adds an alias**: merging a proposed "Jantje" into Jan adds "Jantje" to Jan's aliases and creates no new node.
6. **Node merge keeps provenance**: after merging two nodes, every edge of the removed node is on the survivor with its original `source_note_id`; a graph rebuild gives the same merged result.
7. **Close, never overwrite**: approving a contradicting fact closes the old edge with `valid_to` and adds a new edge; the old edge still exists with its provenance.
8. **Facts at a date**: a query for facts valid on a date before the change returns the old edge; "valid now" returns the new one.
9. **Correction flow**: a member's correction of a fact about themselves creates a note authored by that member; after approval the old edge has `valid_to` set and the correction edge points to the new note.
10. **Hidden facts**: after a member hides a fact about themselves, the role-matrix tests show the edge only to that member and admins.
11. **Only own facts**: a member cannot correct or hide facts whose subject is someone else (403).
12. **Realm link proposes SAME_AS**: linking two fixture realms that both contain "Bas" proposes one `SAME_AS` edge, written only after review.
13. **Links never widen access**: a member of realm A only, querying in A, never receives nodes, edges or notes from linked realm B; a member of both gets B's data with their role in B.
14. **Unlink**: unlinking closes the `SAME_AS` edges with `valid_to`, and traversal stops crossing immediately.
15. **Duplicate check**: the scheduled check lists "Jan" and "jan " in the same realm as a merge candidate pair.
16. **Eval**: Path and Temporal questions run with resolution enabled, and the duplicate count per batch from PRD-005 drops on the same fixture.
17. **Member link**: an admin links a member to an existing `Person` node and later relinks them to another; each change is a membership event; a second member cannot be linked to the same node (validation error); a member cannot change their own link (403); after relinking, corrections and hiding apply to the new node's facts only; removing the membership or the link keeps the node and its facts; a merge of the linked node moves the link to the survivor.
18. **Import owner**: an import with "Bas `OWNS`" chosen at upload proposes an `OWNS` edge from Bas's existing person node to every row's item, never a new "Bas"; without a choice no such edge is proposed; undoing the batch removes those edges.
19. **Mapping rows on the page**: a user adds a second and third fixed-node edge and removes one again without a page submit; the submitted mapping contains exactly the remaining rows.
20. **Mapping errors name the problem**: an `external_ids` column without a source gives "choose a source for release_id", and an edge row with kinds but no relation gives an error for that row; neither is silently dropped or reported as a missing label.property target.
21. **Only allowed relations**: with `Artist` and `Work` chosen, the relation list offers `MADE` and `APPEARS_IN`, not `HAS_GENRE` from Work or `OWNS`; a person fixed node offers only types that start at `Person`.
22. **Discogs names**: importing "Oasis (2)" with source `discogs` proposes the artist "Oasis" and matches an existing "Oasis"; without that source the name stays as it is.

## Constraints

- No GraphRAG or entity-resolution framework; lookup, scoring and merge are own code.
- No edge crosses realms except reviewed `SAME_AS` edges between admin-linked realms.
- Facts are closed with `valid_to`, never updated in place or deleted.

## Dependencies

| Dependency | Impact | Status |
|------------|--------|--------|
| PRD-005 LLM extraction and review | No extraction to resolve against | pending |
| Neo4j vector index on entity names and aliases | No vector candidates | pending |

## Success Metrics

| Metric | Target | How to Measure |
|--------|--------|----------------|
| Duplicate nodes per reviewed batch | Lower than the PRD-005 baseline on the same fixture | Extraction metrics |
| Path and Temporal eval questions | Better than the previous run | `ithildin:eval` comparison |

## Changelog

| Date | Change | Reason |
|------|--------|--------|
| 2026-12-04 | Initial draft | n/a |
