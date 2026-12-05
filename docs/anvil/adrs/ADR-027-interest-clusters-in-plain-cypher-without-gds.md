# ADR-027: Interest clusters in plain Cypher without GDS

**Date:** 2026-12-05
**Status:** Accepted
**Tags:** data
**Phase:** PLAN-009 Phase 14

## Context

PRD-008 asks for interest clusters per realm: groups of people with the interests they share. Community detection is what the Neo4j Graph Data Science library (GDS) offers out of the box (Label Propagation, Louvain, Leiden). The project rule is no graph or GraphRAG frameworks, and GDS only after a licence check recorded in an ADR.

Licence check (2026-12-05):

- The stack runs `neo4j:5-community`, currently Neo4j 5.26.34. Per the GDS "Supported Neo4j versions" page (https://neo4j.com/docs/graph-data-science/current/installation/supported-neo4j-versions/), only GDS 2.13 supports Neo4j 5.26.
- The open part, OpenGDS, is "licensed under the GNU Public License version 3.0" (https://github.com/neo4j/graph-data-science); the distributed plugin "includes the sources in this repository as well a suite of closed sources" and is "available to download and use under the constraints of its license".
- Without a licence file GDS "will operate as the Community Edition" (https://neo4j.com/docs/graph-data-science/current/introduction/): every algorithm, but concurrency capped at 4 CPU cores and at most 3 models in the model catalog. Enterprise features (unlimited cores, write workloads in a cluster, backup and restore of the catalog, Arrow import and export, persisted models) need "a valid Neo4j Graph Data Science Enterprise license file".
- So GDS Community could legally run next to Neo4j Community on the workstation and the VPS, but it is a plugin with partly closed sources, an extra install step in the image, its own version coupling to the Neo4j minor, and an in-memory graph catalog to manage.

## Decision

- No GDS plugin for now.
- `InterestClusters` projects a weighted person-to-person graph in one Cypher read: two people are linked with weight = the number of items both have an interest edge to (`LIKES`, `WATCHED`, `LISTENS_TO`, `OWNS` into `Work`, `Artist` or `Genre`, and `DOES` into `Activity`), counting only open, non-withdrawn, non-cross-realm edges of origin `user`.
- `LabelPropagation` groups that graph in own PHP code: every person starts with their own id as label and, in ascending id order, takes the label with the highest summed weight among their neighbours (ties go to the smallest label), until nothing changes or 20 passes are done. The result is deterministic for the same input, whatever order the edges come in.
- A group keeps at least two people and its shared interests (items linked to at least two members); the cluster stores its members, interests and basis edge ids in `interest_clusters`, and `VisibleClusters` trims it per viewer through `PermissionFilter::cypher()`.

## PRD Reference

PRD-008 acceptance criterion 11 and the constraint "no graph framework for discovery (GDS only after a licence ADR)".

## Consequences

- Learning goal kept: the clustering is readable own code with unit tests, no black box.
- Scale: one Cypher read plus an in-PHP pass is fine for a personal graph with tens to a few thousand people per realm; the projection is quadratic in people per shared item, so a realm with very popular items and many people would need GDS or a smarter projection.
- Label propagation is a simple algorithm: it can merge loosely linked groups or split along weak ties, and has no quality score like Louvain's modularity. Good enough for "Hidden connections"; revisit with GDS (Community Edition is enough) if clusters prove poor.
- Rejected: GDS Community 2.13 now (partly closed plugin, version coupling, catalog management for a nightly job on a small graph); Louvain in own code (more code for little gain at this size).
