# PLAN-011: Graph view

**Created:** 2026-12-06
**Status:** In Progress
**Author:** Bas de Kort
**PRDs:** PRD-011

## PRD References

| PRD | Title | Status |
|-----|-------|--------|
| [PRD-011](../prds/PRD-011-graph-view.md) | Graph view | Approved |

## Problem Statement

The graph is only visible as lists, and Neo4j Browser bypasses realms, roles and private notes (PRD-011). This plan adds a Graph page at `/explore` that draws the active realm's graph as the user may see it: it starts at a node or the user's linked person, expands neighbours step by step, draws the whole graph up to a limit, filters per label and relationship type, shows details and links, and offers a text list. Data comes from two JSON endpoints built on the graph tools' traversal and the one permission filter; drawing is done in the browser by Cytoscape.js, loaded only on that page.

## Acceptance Criteria

1. PRD-011 #1: a "Graph" item in the realm navigation for every member of the active realm; none without an active realm.
2. PRD-011 #2: `/explore?node={id}` starts at a visible node, else at the linked person when visible, else shows the search box and an empty drawing; an unknown, invisible or other-realm id gives 404.
3. PRD-011 #3: the neighbourhood endpoint gives the node, its visible one-hop neighbours (at most 100) and the edges between them, with `cut` when there are more.
4. PRD-011 #4: "Show neighbours" adds a neighbourhood to the drawing without removing or duplicating what is drawn.
5. PRD-011 #5: the overview gives every visible node and edge when there are at most 300 visible nodes, else the 300 best connected nodes and their edges, with `cut`, and the page says so.
6. PRD-011 #6: no node or edge of another realm, edges of another user's private note, edges a reader-own user did not author, hidden or closed edges, Note nodes, `MENTIONED_IN` or `SAME_AS`; a node only when a visible edge reaches it.
7. PRD-011 #7: a toggle per label and relationship type present in the drawing hides and shows nodes or edges without a request.
8. PRD-011 #8: node details (label, name, non-empty describing properties, page link) and edge details (type, valid from, valid to when set, origin, source note link when present).
9. PRD-011 #9: search over every label by name or alias in the active realm, for readers too; choosing a result restarts the drawing there.
10. PRD-011 #10: a text list of the drawn nodes and edges that follows expansions and filters; the start neighbourhood is in it without JavaScript.
11. PRD-011 #11: node colours per label from design tokens, phone and desktop layouts, no inline styles, inline scripts or `<script>` tags in the HTML.
12. PRD-011 #12: Cytoscape.js is in its own chunk, loaded only on the graph page.
13. PRD-011 #13: briefing and operations docs describe the graph view.

## Technical Design

### Approach

**What already exists (reuse, do not rebuild)**

- `app/Querying/Tools/GraphTraversal`: `visibleNode()`, `edgeCondition()`, `nodeCondition()`, `typePattern(null)` (every followed type: no `MENTIONED_IN`, no `SAME_AS`), `nodeMap()` (id, label, name, origin, details from the ontology's describing properties), `edgeMap()`, `run()`, `shown()`. It takes a `ToolContext(user, realm)`.
- `app/Querying/Tools/GetNeighbors`: the one-hop query pattern with the permission conditions on every edge and node of the path; the new service follows the same pattern for depth 1.
- `app/Permissions/PermissionFilter::visibleNode()` / `cypher()`, `Validity::now()`.
- `app/Graph/NodeSearch::anyLabel(user, realm, typed)`: fulltext over names and aliases of every entity label, permission-filtered (the existing route `graph.nodes` requires write access, so the graph page gets its own read route).
- `app/Realms/PersonLinks::personOf(user, realm)`, `app/Realms/ActiveRealmResolver`, `app/Realms/RealmAccess`.
- `app/View/Composers/NavigationComposer::realmItems()` and `item()`.
- Node pages: `route('graph.people.show', $id)` opens Person nodes only (amended at the wave 2 review); other nodes link to `explore.show?node={id}`; notes: `route('notes.show', $id)`.
- `resources/ts/graph/NodePicker.ts`: debounced search that drops stale answers; extend it rather than copying it.
- Design tokens in `resources/scss/_tokens.scss` and `docs/design/theme.css`; card and panel patterns in `_graph.scss` and `_ask.scss`.

**Service (Phase 1)**

`App\Querying\GraphView` (constructor: `GraphTraversal`, `int $neighbourLimit = 100`, `int $overviewLimit = 300`) returns a `App\Querying\GraphSlice` (readonly: `?array $node`, `list<array> $nodes`, `list<array> $edges`, `bool $cut`, `toArray()`):

- `neighbourhood(User $user, Realm $realm, string $id): ?GraphSlice`: null when `visibleNode()` is null; else the start node plus up to `neighbourLimit` visible one-hop neighbours (ordered by name, then id) and the visible edges between the start and them, `cut` when more neighbours exist.
- `overview(User $user, Realm $realm): GraphSlice`: every visible edge (permission condition on the edge, node condition on both ends, followed types only) and its end nodes; when more than `overviewLimit` distinct nodes, keep the `overviewLimit` nodes with the most visible edges (ties by id), only edges between kept nodes, `cut` true. `node` is null.

Node shape: `{id, label, name, details}` where `details` holds only non-null describing properties (from `GraphTraversal::nodeMap()` / `shown()`). Edge shape: `{id, type, from, to, origin, valid_from, valid_to, source_note_id}` (`from`/`to` are the stored direction).

**HTTP (Phase 2)**

Routes in `routes/web.php`, `Route::middleware('auth')->prefix('explore')->name('explore.')`:

| Route | Name | Answers |
|-------|------|---------|
| `GET /explore` (`?node=`) | `explore.show` | The page |
| `GET /explore/neighbourhood/{node}` | `explore.neighbourhood` | `GraphSlice::toArray()` JSON; 404 when null |
| `GET /explore/overview` | `explore.overview` | `GraphSlice::toArray()` JSON |
| `GET /explore/search?q=` | `explore.search` | `{nodes: [{id, label, name}]}` from `NodeSearch::anyLabel()` |

Every route needs an active realm the user is a member of (any role); without one, 404. `{node}` uses the same pattern as `graph.people.show` (`[A-Za-z0-9_.:-]+`).

**Page contract (shared by Phase 2 and Phase 3)**

`resources/views/explore/show.blade.php` renders, inside the app layout:

```html
<section class="explore" data-graph-explorer
  data-neighbourhood-url="{{ route('explore.neighbourhood', '__ID__') }}"
  data-overview-url="{{ route('explore.overview') }}"
  data-search-url="{{ route('explore.search') }}"
  data-node-page-url="{{ route('graph.people.show', '__ID__') }}"
  data-note-url="{{ route('notes.show', '__ID__') }}"
  data-start-node="{{ $start['id'] ?? '' }}">
  <form class="explore__search" data-explore-search role="search">
    <label> Search input: <input type="search" data-explore-search-input>
    <ul data-explore-search-results></ul>
  </form>
  <div class="explore__toolbar">
    <button type="button" data-explore-overview>Whole graph</button>
    <button type="button" data-explore-expand disabled>Show neighbours</button>
    <p data-explore-notice hidden></p>
  </div>
  <div class="explore__filters">
    <fieldset data-explore-labels><legend>Kinds</legend></fieldset>
    <fieldset data-explore-types><legend>Relationships</legend></fieldset>
  </div>
  <div class="explore__canvas" data-explore-canvas></div>
  <aside class="explore__details" data-explore-details hidden></aside>
  <details class="explore__list" data-explore-list>
    <summary>List view</summary>
    <ul data-explore-list-nodes> one <li data-node-id> per node: label and a link to its page </ul>
    <ul data-explore-list-edges> one <li data-edge-id> per edge: "{from name} {TYPE} {to name}" </ul>
  </details>
</section>
```

The server renders the start neighbourhood into the two list `<ul>`s (no JavaScript needed); `__ID__` in a URL template is replaced by the encoded id. Without a start node the list is empty and a short hint asks to search.

JSON from the neighbourhood and overview endpoints:

```json
{"node": {"id": "n1", "label": "Person", "name": "Bas", "details": {"birth_year": 1980}} | null,
 "nodes": [{"id": "n1", "label": "Person", "name": "Bas", "details": {}}],
 "edges": [{"id": "e1", "type": "OWNS", "from": "n1", "to": "n2", "origin": "user", "valid_from": "2024-01-01T00:00:00Z", "valid_to": null, "source_note_id": "42"}],
 "cut": false}
```

**Browser (Phase 3)**

- Dependency `cytoscape` (MIT, ships its own types), installed with `make npm install cytoscape`; loaded with a dynamic `import('cytoscape')` from the renderer so Vite puts it in its own chunk.
- `resources/ts/explore/GraphModel.ts`: holds drawn nodes and edges by id, `add(slice)` returns what is new, `replace(slice)`, the labels and types present, the hidden labels and types, and the visible nodes and edges (an edge is hidden when its type or either end is hidden).
- `resources/ts/explore/GraphRenderer.ts`: the interface the explorer draws through (`mount(container)`, `add(nodes, edges)`, `replace(nodes, edges)`, `setHidden(nodeIds, edgeIds)`, `onSelect(callback)`, `select(id)`), so tests use a fake.
- `resources/ts/explore/CytoscapeRenderer.ts`: implements it with Cytoscape (`cose` layout after adding, node colour from the CSS custom property `--explore-label-{label lowercased}` read with `getComputedStyle` on the container, fallback `--explore-label-default`; label text is the name).
- `resources/ts/explore/GraphExplorer.ts`: binds to `[data-graph-explorer]`; loads the start neighbourhood, wires "Show neighbours" (on the selected node), "Whole graph", the label and type toggles (checkboxes it builds with `document.createElement`), the details panel and the list view, the notice for `cut` and errors, and the search (through the extended `NodePicker` behaviour); a chosen search result restarts the drawing and updates `?node=` with `history.replaceState`. All text goes in through `textContent`, never `innerHTML`.
- `resources/scss/_explore.scss` (imported in `app.scss`): layout (canvas beside the details on desktop, stacked on a phone), the canvas height in `rem`/`vh`, and the `--explore-label-*` custom properties mapped to existing tokens; no px.
- `resources/ts/app.ts` creates a `GraphExplorer` per `[data-graph-explorer]`.

### Data Model

No migrations. Nothing is written.

### Key Interfaces

- `GraphView::neighbourhood(User, Realm, string): ?GraphSlice`, `GraphView::overview(User, Realm): GraphSlice`, `GraphSlice::toArray(): array`.
- The page contract and JSON above.

## Implementation Phases

### Phase 1: GraphView service with the permission filter
- **Goal:** the neighbourhood and the overview of the active realm, exactly as the user may see it.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** none
- **PRD criteria:** #3, #5, #6
- **Specs:**
  - [x] `GraphView::neighbourhood()` returns the start node and its visible one-hop neighbours with the edges between them in the node and edge shapes of the design (details only non-null describing properties); null for an unknown id, a node of another realm and a node the user may not see.
  - [x] Neither `neighbourhood()` nor `overview()` returns an edge supported only by another user's private note, an edge a reader-own user did not author, a hidden edge, an edge with `valid_to` in the past, a `MENTIONED_IN` or `SAME_AS` edge, a Note node, or anything of another realm; a node reached only through such edges is left out (two users, two realms, one test per case).
  - [x] `neighbourhood()` returns at most `neighbourLimit` neighbours ordered by name then id and sets `cut` when there are more (test with a limit of 3 and 5 neighbours); edges to left-out neighbours are not returned.
  - [x] `overview()` returns every visible node and edge of the realm with `node` null and `cut` false when there are at most `overviewLimit` visible nodes.
  - [x] Above `overviewLimit`, `overview()` keeps the nodes with the most visible edges (ties by id), only edges between kept nodes, and sets `cut` (test with a limit of 3).
- **Files:** `app/Querying/GraphView.php`, `app/Querying/GraphSlice.php`, `app/Querying/Tools/GraphTraversal.php`, `tests/Feature/Querying/GraphViewTest.php`

### Phase 2: Graph page, endpoints and navigation
- **Goal:** members open `/explore`, the JSON endpoints answer through `GraphView` and `NodeSearch`, and the page renders the contract with the start neighbourhood as a list.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** Phase 1
- **PRD criteria:** #1, #2, #3, #5, #9, #10
- **Specs:**
  - [x] The realm navigation has a "Graph" item (route `explore.show`, match `explore.*`) for every member of the active realm, readers included, after "People and facts"; no item without an active realm.
  - [x] `GET /explore?node={id}` renders the page contract with `data-start-node` set and the start neighbourhood in the list view; an unknown, invisible or other-realm id answers 404.
  - [x] Without `node`, the page starts at the user's linked person in the realm when it is visible; otherwise `data-start-node` is empty, the list is empty and a hint asks to search.
  - [x] `GET /explore/neighbourhood/{node}` returns the JSON of the design for a visible node, for readers too, and 404 for an unknown, invisible or other-realm id.
  - [x] `GET /explore/overview` returns the overview JSON of the active realm.
  - [x] `GET /explore/search?q=` returns `{nodes: [{id, label, name}]}` of visible nodes of any label for every member, readers included; an empty `q` returns an empty list; `q` longer than 200 characters is a validation error.
  - [x] Every `/explore` route answers 404 for a signed-in user without an active realm and redirects a guest to the login page.
  - [x] Phase check fix: `<p data-explore-notice>` has `role="status"` and the search input has a visible label; a feature test checks both.
- **Files:** `routes/web.php`, `app/Http/Controllers/Explore/`, `app/View/Composers/NavigationComposer.php`, `resources/views/explore/`, `tests/Feature/Explore/`, `tests/Feature/Layout/NavigationComposerTest.php`, `tests/Feature/Layout/SidebarNavigationTest.php`, `tests/Feature/Layout/MenuPageTest.php`

### Phase 3: Drawing in the browser
- **Goal:** the page draws, expands, filters, details and lists the graph with Cytoscape.js in its own chunk.
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** none
- **PRD criteria:** #4, #7, #8, #9, #10, #11, #12
- **Specs:**
  - [x] `cytoscape` is a dependency (`make npm install cytoscape`); `GraphModel.add()` adds nodes and edges once by id and returns only the new ones; `replace()` drops what was drawn before.
  - [x] `GraphModel` lists the labels and types present and hides an edge when its type or either end node's label is hidden.
  - [x] `GraphExplorer` loads the start neighbourhood from `data-neighbourhood-url` when `data-start-node` is set and draws it through the renderer; without a start node it draws nothing and fetches nothing.
  - [x] Selecting a node enables "Show neighbours"; using it fetches that node's neighbourhood, adds only new nodes and edges, and a `cut` answer shows the notice; a failed request shows an error notice and keeps the drawing.
  - [x] "Whole graph" fetches the overview and replaces the drawing; a `cut` answer shows that the drawing is limited to the best connected nodes.
  - [x] The label and type toggles list what is present; turning one off hides those nodes or edges in the renderer and the list view, turning it on shows them again.
  - [x] Selecting a node shows its label, name, non-empty details and a link from `data-node-page-url`; selecting an edge shows its type, valid from, valid to when set, origin and a link from `data-note-url` when it has a source note.
  - [x] Typing in the search lists results from `data-search-url` (debounced, stale answers dropped, through the extended `NodePicker` behaviour); choosing one restarts the drawing at that node and sets `?node=` with `history.replaceState`.
  - [x] The list view follows additions, replacement and filters.
  - [x] `CytoscapeRenderer` loads Cytoscape through a dynamic import, colours nodes from `--explore-label-{label}` (fallback `--explore-label-default`) and reports taps through `onSelect` (test with a fake Cytoscape module); `make npm run build` emits Cytoscape in a chunk separate from the `app` entry.
  - [x] `_explore.scss` lays out canvas and details beside each other on desktop and stacked on a phone, defines `--explore-label-*` from existing tokens, uses no px; `app.ts` binds a `GraphExplorer` per `[data-graph-explorer]`.
  - [x] Phase check fix: `_explore.scss` label colours follow `config/ontology.php`: `--explore-label-organization` (not `organisation`), plus `--explore-label-activity` and `--explore-label-genre` from existing tokens.
  - [x] Phase check fix: a node whose `name` is null shows its id in the list view, the details and the Cytoscape label; `ExploreNode.name` is typed `string | null`; a GraphExplorer test covers it.
  - [x] Review fix: the details panel's page link and the script-drawn list rows link a Person to `data-node-page-url` and every other node to a new `data-explore-url` (`route('explore.show', ['node' => '__ID__'])`, added to the root in `resources/views/explore/show.blade.php`), because `graph.people.show` only opens Person nodes; tests for both.
- **Files:** `package.json`, `package-lock.json`, `resources/ts/explore/`, `resources/views/explore/show.blade.php`, `resources/ts/graph/NodePicker.ts`, `resources/ts/app.ts`, `resources/scss/_explore.scss`, `resources/scss/app.scss`, `tests/js/explore/`, `tests/js/graph/`

### Phase 4: Docs and ADR
- **Goal:** the graph view and its dependency are documented.
- **Model:** haiku
- **Ralph:** yes
- **Depends on:** none
- **PRD criteria:** #13
- **Specs:**
  - [x] The briefing's Querying section gets a "Graph view" paragraph: the Graph page draws the active realm as the user may see it (same permission filter as the agent tools, no notes, no `MENTIONED_IN`/`SAME_AS`), starts at a node or the linked person, expands per node, draws the whole graph up to 300 nodes, filters per kind and relationship, and has a list view.
  - [x] `docs/operations/upgrades.md` gets a PLAN-011 section (`make assets` to install Cytoscape.js and build), and `docs/operations/duplicates.md` or the most fitting operations doc mentions that the Graph page shows only permitted data, unlike Neo4j Browser on port 7474.
  - [x] ADR-030 (Cytoscape.js for the graph view, filtering in the browser) with its row in the ADR index: why a drawing library (MIT, maintained, layouts built in, no server) over a hand-written force layout or Sigma.js, why filters are client-side over data the server already filtered, and that Cytoscape sets styles on its own canvas container (not in our HTML).
- **Files:** `docs/briefing/ithildin-project-briefing.md`, `docs/operations/upgrades.md`, `docs/operations/duplicates.md`, `docs/operations/models-and-eval.md`, `docs/anvil/adrs/ADR-030-cytoscape-for-the-graph-view.md`, `docs/anvil/adrs/README.md`

## Parallelization

**Strategy:** Parallel waves
**Execution method:** Subagents
**Ralph mode:** true

- Wave 1: Phases 1, 3 and 4 (service, browser code against the page contract, docs); disjoint files.
- Wave 2: Phase 2 (routes, controllers, the Blade view and navigation).

## Review

**Review strategy:** per-phase

Phase 1 is the only data path and must hold the permission filter; Phase 3 renders untrusted node names and must never use `innerHTML`.

## Out of Scope

- Editing from the drawing, history, saved layouts, several realms, graph algorithms (PRD-011 Out of Scope).

## Open Questions

Settled at planning (defaults chosen on the user's behalf, back-to-back run):
- The page lives at `/explore` (route names `explore.*`) so the existing "People and facts" item, which matches `graph.*`, does not light up on it; the navigation label is "Graph".
- Cytoscape.js over Sigma.js or a hand-written layout: built-in force layout, MIT, types included, one dependency.
- Filters run in the browser over data the server already filtered; the endpoints stay two simple reads.
- The overview limit is 300 nodes and a neighbourhood 100 neighbours, so a local browser stays responsive.

## Decisions during execution

| # | Phase | Question | Decision | Why; rejected alternative | Class | By | ADR |
|---|-------|----------|----------|---------------------------|-------|----|-----|
| 1 | Planning | Open questions at planning | Defaults in Open Questions accepted on the user's behalf (back-to-back run) | User asked for PRD, plan and build at once | planning | Orchestrator | ADR-030 |
| 2 | 4 | Neo4j Browser note location | upgrades.md PLAN-011 section, not duplicates.md | upgrades is where operators read what changed; duplicates.md is about merge candidates. | detail | Builder | |
| 3 | 4 | Briefing paragraph placement | after "Plain search", before "Discovery" | keeps the Querying section's bold-lead paragraph style. | detail | Builder | |
| 4 | 3 | Renderer methods async | GraphRenderer methods return Promises | dynamic import makes mount async | detail | Builder | |
| 5 | 3 | NodePicker options (onPick, selector overrides) and omitting empty label param | extends rather than copies | keeps existing tests | detail | Builder | |
| 6 | 3 | Start node is selected after load (Show neighbours enabled) | convenient | none | detail | Builder | |
| 7 | 3 | types.ts shared types; GraphRenderer.ts interface file | structure |  | detail | Builder | |
| 8 | 3 | Label colours in SCSS map to avatar/brand/ember tokens (no new colours) |  |  | detail | Builder | |
| 9 | 3 | Edge list item text uses node names; node list has link + label |  |  | detail | Builder | |
| 10 | 1 | Where the node shape lives | private `GraphView::node()` (nested `details`, nulls dropped) instead of a new `GraphTraversal` method | `shown()` flattens details for the model; the view needs them nested; `GraphTraversal.php` left unchanged | detail | Builder | |
| 11 | 1 | "Visible" for null-ness of `neighbourhood()` | exactly `GraphTraversal::visibleNode()` (any visible edge, `MENTIONED_IN` to a visible note included) | plan says so; a node only mentioned in a visible note opens with no drawn neighbours, while nothing it reaches through excluded edges is drawn. Phase 2's 404 follows the same rule | detail | Builder | |
| 12 | 1 | Order of `nodes` | neighbourhood: start node first, then neighbours by name then id; overview: by name then id; edges by id | deterministic output, matches the neighbour ordering spec | detail | Builder | |
| 13 | 1 | Degree count in the overview | each visible followed edge counts once for each distinct end (a self loop once) | plain reading of "most visible edges" | detail | Builder | |
| 14 | 1 | Overview computation | one Cypher read of every visible edge with both end nodes, degree ranking and cut in PHP | keeps the query simple; fine at the realm sizes the 300-node limit targets | detail | Builder | |
| 15 | 1 | Neighbourhood query | two reads: neighbours (limit + 1, for `cut`), then the edges between start and kept neighbours | edges to left-out neighbours are never fetched | detail | Builder | |
| 16 | 1 | Test for an incoming edge | uses `MADE` (Artist/Person to Work) since the ontology refuses LIKES Artist to Person | ontology constraint | detail | Builder | |
| 17 | 1 | Test-first order | `overview()` was written together with `neighbourhood()` in the first green cycle; its tests passed at once, so I checked them by mutation (tie order, name order, cut threshold all made tests fail) | record of a TDD deviation | detail | Builder | |
| 18 | 2 | Controller placement | single App\Http\Controllers\Explore\ExploreController with four actions | simple thin controller, no extra logic | detail | Builder | |
| 19 | 2 | Start-node 404 | node query param rejected via GraphView::neighbourhood null (same rule as phase 1) | consistent with the JSON endpoint | detail | Builder | |
| 20 | 2 | Linked person invisible | silently falls back to empty start | spec says so | detail | Builder | |
| 21 | 2 | Search response | maps NodeSearch::anyLabel rows to id/label/name only | drops aliases/origin per contract | detail | Builder | |
| 22 | 2 | Navigation icon | new ICON_GRAPH constant | none existed | detail | Builder | |
| 23 | 2 | List-view edge text uses node names from the start slice, falling back to the id |  |  | detail | Builder | |
| 24 | 2 | Hint text "Search for a node to start." in a graph__meta paragraph |  |  | detail | Builder | |
| 25 | 3 | Phase check of Phase 3 | Fixes added as specs: label colour names, null name falls back to id; search URL and Enter submit were already fixed by the wave 1 review | Phase check verdict fix | detail | Oracle | |
| 26 | 2 | Phase check note for Phase 2 (notice and search label accessibility) | Added as a Phase 2 fix spec | Screen reader users must hear notices and the search needs a name | detail | Oracle | |
| 27 | 3 | Review: `graph.people.show` only opens Person nodes | Person nodes link to their page, other nodes restart the graph view at them (`data-explore-url`); plan text amended | The plan's assumption was wrong; rejected: a generic node page (out of scope) | detail | Oracle | |

## Amendment Log

| Date | Change | Reason |
|------|--------|--------|
| 2026-12-06 | Initial plan | n/a |
| 2026-12-06 | Node page link: Person only; fix specs from the phase check and wave 2 review | Review finding |
