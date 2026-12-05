# ADR-028: Id-only gateway per source and stored enrichment results replayed by the rebuild

**Date:** 2026-12-05
**Status:** Accepted
**Tags:** data, security
**Phase:** PLAN-009 Phase 9

## Context

Enrichment is the only outbound traffic of the app besides opted-in model providers. Discogs, TMDB and MusicBrainz know connections no note holds (labels, directors, cast, genres), but nothing personal may leave the machine, and a fact that comes from outside must stay as traceable and undoable as one that comes from a note or an import row. The graph must also stay rebuildable from its stored sources: notes, import rows, amendments and now enrichments. Asking the sources again during a rebuild would make the rebuild depend on the network, on rate limits and on answers that change over time.

## Decision

- **One gateway per source.** `SourceGateway` is the only class in `app/` that sends enrichment HTTP. It builds every URL from a fixed path template with the url-encoded external id of the entity, accepts only whitelisted query keys with fixed values, sends GET without a body and puts keys only in the Authorization header. Responses are cached per source and URL (shared across realms, since an answer holds no personal data), a local rate limiter guards each source, and every request is logged in `enrichment_calls`. An architecture test keeps other classes from talking to a source host.
- **Clients only map.** Each source client turns an answer into `RelatedEntity` items; `EnrichmentOntologyFilter` drops (and logs and stores) unknown labels, unknown types, endpoints the ontology does not allow and anything touching a `Person`; `EnrichmentResolver` resolves what remains inside the realm only, by external id first, then by a unique normalised name without a conflicting id of that source, else a new node with a deterministic id (uuid5 of realm, label and `source:id`, or the normalised name for genres).
- **The stored row is the source.** One `enrichments` row per realm, node, source and external id holds the resolved, filtered result (`result`, with the node id each entity resolved to and whether it was new), what was dropped and `written_at`. `EnrichmentWrites::forEnrichment()` turns that row into the same `GraphWrite` every time: create-only nodes with the source's own data, one edge per related entity, `skipWhenMissing` on the enriched node and enrichment provenance (`enrichment_id`, `enrichment_source`, `external_id`, `enriched_node_id`, origin `enrichment`, `valid_from` = `written_at`). The rebuild replays done rows without asking the source.
- **Save before write, replay on retry.** `Enricher` saves `result`, `dropped` and `written_at` (kept when already set) on the row before the graph write, and a running row that already holds a result replays it through the same write path without asking the source, so a worker that died after the Neo4j commit gives identical edges and `new` flags on retry. Enrichment edges always carry the system author (0), so live writes and rebuild replays match.
- **Depth 1.** Nodes an enrichment creates carry `created_by_enrichment`; the write path never announces enrichment writes, and `Enricher` skips (`depth`) a row naming such a node.

## PRD Reference

PRD-008 acceptance criteria 1 (only the external id leaves the machine), 2, 4 and 9 (what each source adds, labels reused by external id), 3 (one level only), 5 (provenance on every enrichment edge), 8 (ontology filter) and 14 (rebuildable from stored sources, facts never overwritten).

## Consequences

- A rebuild needs no network and gives the same edge ids, since edge ids follow from the enrichment id and the endpoints the row names; a merged entity is written under its survivor, a deleted one is skipped.
- Removing one enrichment (a later phase) can delete exactly its edges by `enrichment_id` and sweep the nodes it created.
- An existing node is never changed by enrichment: a matched node keeps its name, aliases and ids, and a node recreated in a rebuild gets only the source's data.
- A new answer from a source only reaches the graph through a new enrichment (re-enrich), never by silently rewriting the stored one.
- Cost: the result JSON is stored per row, and new nodes from an enrichment may duplicate a node whose name clashes or carries another id of the same source; the nightly duplicate check can propose a merge.
- Rejected: asking the source again during a rebuild (network-dependent, rate limited and not reproducible); writing enrichment results as notes (they are no personal text and would mix outside data into the immutable notes); letting each client send its own HTTP (no single place to enforce id-only requests, caching, rate limits and the call log).
