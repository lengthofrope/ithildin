# ADR-030: Cytoscape.js for the graph view, filtering in the browser

**Date:** 2026-12-06
**Status:** Accepted
**Tags:** frontend, stack
**Phase:** PLAN-011 Phase 4

## Context

PRD-011 asks for a Graph page that draws the active realm as the user may see it: a neighbourhood per node, a whole-graph overview, filters per kind and relationship, details and a list view. Drawing needs a force layout, pan and zoom, and tap handling. The server already applies the permission filter, so the browser only receives data the user may see.

## Decision

- Use Cytoscape.js (MIT, maintained, ships its own types, layouts built in such as `cose`, no server component) as the one drawing dependency. It is loaded with a dynamic import on the graph page only, so it lands in its own chunk.
- Filters per label and relationship type run in the browser over the data already returned by the two JSON endpoints. The endpoints stay plain reads and the permission filter stays in the query layer.
- Cytoscape sets styles on its own canvas container, not in our HTML, so the page keeps no inline styles. Node colours come from `--explore-label-*` custom properties that read the design tokens.

## Alternatives considered

- **Hand-written force layout**: no dependency, but a layout algorithm, hit testing and zoom would be our code to maintain. Rejected for maintainability.
- **Sigma.js**: fast for very large graphs, but needs a separate layout library for force-directed placement and has less built-in styling. Our limits (300 overview nodes, 100 neighbours) do not need its scale. Rejected.

## Consequences

- One new npm dependency, `cytoscape`, installed through `make npm install cytoscape`; `make assets` builds it into `public/build`.
- Filtering is client-side: toggling a kind or relationship never calls the server. The server remains the only permission boundary.
- Cytoscape renders to a canvas, so the text list view stays as the accessible alternative.

## PRD Reference

PRD-011, all acceptance criteria; the briefing's Retrieval and querying section (Graph view).
