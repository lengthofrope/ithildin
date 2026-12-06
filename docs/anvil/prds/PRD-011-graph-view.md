# PRD-011: Graph view

**Created:** 2026-12-06
**Status:** Approved
**Author:** Bas de Kort
**Source:** direct input ("can the graph with all its nodes and links be shown graphically"); docs/briefing/ithildin-project-briefing.md (Querying, Access and roles)

## Problem Statement

The graph is only visible as lists: People and facts, a person page, search results and the admin Cypher console. Nobody can see how the nodes of a realm hang together, which is the whole point of a knowledge graph. Neo4j Browser can draw the graph, but it bypasses realms, roles and private notes and shows internal nodes such as notes, so it is not usable for anyone but the owner of the machine. Ithildin needs its own drawing of the graph that shows exactly what the user may see.

## In Scope

- **Graph page** in the realm navigation for every member of the active realm, readers included.
- **Start node**: the page starts at the node given in the URL, else at the user's linked person in the realm, else it shows a search box to pick a start node.
- **Expand**: the start node's neighbours (one hop) are drawn; selecting a node and choosing "Show neighbours" adds its neighbours to the drawing, so the user walks the graph step by step.
- **Overview**: a "Whole graph" action draws every visible node and edge of the realm, up to a limit; above the limit it draws the best connected nodes and says the drawing is cut.
- **Filters**: show or hide nodes per label and edges per relationship type, without a new request.
- **Details**: selecting a node shows its label, name and describing properties (kind, year, country, ...) with a link to its page; selecting an edge shows its type, its validity, its origin and a link to its source note when it has one.
- **Search**: find a node of any label by name or alias and make it the start node.
- **List view**: the drawn nodes and edges are also available as a text list, for keyboard and screen reader users and for a phone.
- **Permissions**: everything comes through the permission filter: only the active realm, only edges the user may see now (role, private notes, hidden and closed facts), no Note nodes, no `MENTIONED_IN` and no `SAME_AS` edges.

## Out of Scope

- Editing the graph from the drawing (adding, merging or deleting nodes and edges); that stays on the existing screens.
- History: the drawing shows the graph as it holds now, not at an earlier moment.
- Saved layouts or positions.
- Drawing several realms at once or following `SAME_AS` into a linked realm.
- Graph algorithms in the drawing (clusters, paths); discovery keeps them.

## User Roles

| Role | Goals | Key Interactions |
|------|-------|------------------|
| Member (any role) | See how the people, works and other nodes of a realm are connected | Opens Graph, expands nodes, filters, reads details, follows links |
| Reader with own notes only | Explore only what they may see | Same, with a smaller graph |

## Acceptance Criteria

1. **Navigation**: every member of the active realm sees a "Graph" item in the realm navigation; a signed-in user without an active realm does not.
2. **Start node**: `/explore?node={id}` starts at that node when the user may see it; without `node` it starts at the user's linked person in the realm when visible; otherwise the page shows the search box and an empty drawing. An unknown, invisible or other-realm id gives a 404.
3. **Neighbourhood**: the neighbourhood endpoint returns the node and its visible one-hop neighbours with the edges between them, at most 100 neighbours; when there are more, it says the result is cut.
4. **Expand**: choosing "Show neighbours" on a drawn node adds its neighbourhood to the drawing without removing what is already drawn, and nodes and edges already drawn are not duplicated.
5. **Overview**: "Whole graph" returns every visible node and edge of the realm when there are at most 300 visible nodes; above that, the 300 nodes with the most visible edges and the edges between them, marked as cut, and the page says so.
6. **Permissions**: neither endpoint ever returns a node or edge of another realm, an edge only a private note of another user supports, an edge a reader-own user did not author, a hidden or closed (`valid_to` in the past) edge, a Note node, a `MENTIONED_IN` or a `SAME_AS` edge; a node is returned only when at least one edge the user may see reaches it.
7. **Filters**: the page lists the labels and relationship types present in the drawing with a toggle each; turning one off hides those nodes or edges immediately, and turning it on shows them again.
8. **Details**: selecting a node shows its label, name, its non-empty describing properties and a link to its page; selecting an edge shows its type, valid from, valid to when set, origin and a link to its source note when it has one.
9. **Search**: typing in the search box lists matching visible nodes of any label in the active realm (name or alias), for readers too; choosing one starts the drawing there.
10. **List view**: the page offers the drawn nodes and edges as a text list that follows expansions and filters; the start node's neighbourhood is in the list without JavaScript.
11. **Colours and design**: nodes are coloured per label from the design system's tokens, the page works on a phone width and on desktop, and no inline styles, inline scripts or `<script>` tags are added to the HTML.
12. **Performance**: the drawing library is loaded only on the graph page, not with every page.
13. **Docs**: the briefing and the operations docs mention the graph view and that it shows only what the user may see.

## Constraints

- One permission filter: the endpoints reuse the graph tools' traversal and the permission filter, not a second rule.
- The drawing library is a dependency; it must be MIT- or similarly licensed, maintained and need no server.
- No GraphRAG or agent framework (the drawing library only draws).

## Dependencies

| Dependency | Impact | Status |
|------------|--------|--------|
| PLAN-008 graph tools (`GraphTraversal`, `get_neighbors`) | Shapes, permission conditions and followed types are reused | resolved |
| PLAN-003 roles and the permission filter | What each member may see | resolved |
| PLAN-006 node search (fulltext on names and aliases) | Start node search | resolved |

## Success Metrics

| Metric | Target | How to Measure |
|--------|--------|----------------|
| Time to see how a vinyl collection hangs together | One click from the navigation | Manual check on the imported Discogs collection |
| Permission leaks | Zero | Feature tests with private notes, reader-own users and two realms |

## Changelog

| Date | Change | Reason |
|------|--------|--------|
| 2026-12-06 | Initial draft, approved by the user's "PRD + plan, build it right away" | n/a |
