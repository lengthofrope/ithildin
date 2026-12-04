# PRD-008: Enrichment and discovery

**Created:** 2026-12-04
**Status:** Approved
**Author:** Bas de Kort
**Source:** docs/briefing/ithildin-project-briefing.md (Roadmap phase 6, Architecture step 5, Retrieval and querying: Discovery, Privacy and security, Risks); docs/design/Admin-Models.dc.html (Enrichment panel)

## Problem Statement

Many of the connections worth finding are not in anyone's notes: two records on the same label, a film that shares a director with something we liked. External databases know these links, but sending personal data to them is not acceptable, and pulling in everything they know would flood the graph. Separately, some connections are worth showing without being asked: clusters of shared interests in a realm and "you might both like" suggestions. This phase adds both, Discogs first because it matches the collection import.

## In Scope

- **Enrichment jobs**: approving a `Work` or `Artist` with an external ID (or adding one later) queues an enrichment job for that entity.
- **Discogs first**: for a release, pull its artists, label, genres and styles; then TMDB for films and series (director, main cast, genres), then MusicBrainz for music (artists, label, genres).
- **What goes out**: only titles and external IDs; never note text, person names or any other personal fact. One client per source with its own rate limiting and caching.
- **Depth 1**: enrichment adds the entities directly related to the enriched entity, and never enriches the entities it added.
- **Written through the single write path** with `origin` `enrichment`, the source and external ID as provenance, and the realm of the enriched entity. Enriched entities are resolved against existing nodes by external ID first, then by name.
- **Settings**: enrichment can be switched off globally and per source; API keys stored encrypted; the admin shows what goes out per source (design: the Enrichment panel on Admin-Models). Calls appear in the call log.
- **Discovery: common-neighbour suggestions**: a scheduled job scores pairs of people in a realm on shared neighbours and proposes "you might both like" items, shown to members who may see both people's underlying edges.
- **Discovery: interest clusters**: community detection over a realm, first in plain Cypher; clusters shown per realm. The Neo4j Graph Data Science plugin is only added after checking its licence for Community edition (recorded as an ADR).
- **Eval**: Enriched link, Gift ideas and Discovery questions.

## Out of Scope

- Live API syncs of user accounts (Spotify, Letterboxd, Trakt, Discogs collection API).
- Enrichment deeper than 1 hop.
- Sending notes or personal facts to any external service.
- Enrichment from sources other than Discogs, TMDB and MusicBrainz.

## User Roles

| Role | Goals | Key Interactions |
|------|-------|------------------|
| Any member with a login | See connections nobody typed | Ask answers, suggestions, cluster view |
| Global admin | Control what leaves the machine | Enrichment settings |

## Acceptance Criteria

1. **Only titles and IDs go out**: for every enrichment client, a test inspects the faked outgoing requests and finds only the title and external ID of the entity; no note text, person names or other properties.
2. **Discogs enrichment**: enriching a fixture release adds its label, artists and genres as nodes with `origin` enrichment, linked by the right relationship types from the ontology.
3. **Depth limit**: entities added by enrichment do not trigger enrichment themselves; a test counts exactly one level of new nodes.
4. **Resolution on external ID**: enriching two releases on the same label creates one label node, matched on its Discogs ID; an existing label node with the same Discogs ID from the import is reused.
5. **Provenance and origin**: every enrichment edge has `origin` enrichment, the source and external ID, `realm_id` and `valid_from`; answers show these facts as coming from an external database.
6. **Off switch**: with enrichment switched off (globally or for one source), approving entities queues no enrichment and no request leaves the machine.
7. **Failures are contained**: a source that times out or returns 429 is retried with backoff; after the last attempt the entity is marked "enrichment failed" and the graph is unchanged.
8. **Ontology still rules**: an enrichment result type that is not in the ontology is dropped and logged, not written.
9. **TMDB and MusicBrainz**: films and series get director, main cast and genres from TMDB; recordings get artists, label and genres from MusicBrainz, each tested against faked HTTP.
10. **Common-neighbour suggestions**: on a fixture realm where two people share 3 liked series, the job suggests the fourth series one of them likes; a suggestion is never shown to a member who cannot see the edges it is based on.
11. **Clusters**: the cluster job on a fixture realm with two clearly separated interest groups returns two clusters, each listing its members and shared interests.
12. **Eval**: Enriched link, Gift ideas and Discovery questions run, and every type in the eval set has at least one run on record.

## Constraints

- Enrichment is the only outbound traffic besides opted-in model providers; switchable off.
- Respect each API's terms and rate limits; cache responses.
- No graph framework for discovery; plain Cypher first.

## Dependencies

| Dependency | Impact | Status |
|------------|--------|--------|
| PRD-007 Agentic querying | Enriched links are not used in answers | pending |
| PRD-004 Structured import (Discogs IDs) | Nothing to enrich from the collection | pending |
| Discogs, TMDB and MusicBrainz API access (keys, user agent) | Source unavailable | pending |
| Neo4j Graph Data Science licence check | Community detection stays in plain Cypher | pending |

## Success Metrics

| Metric | Target | How to Measure |
|--------|--------|----------------|
| Enriched link and Collection eval questions | Answered with sources | `ithildin:eval` |
| Personal data sent to external APIs | None | Outgoing request tests, call log review |
| Useful suggestions | At least one suggestion per month that was news to me | Manual |

## Changelog

| Date | Change | Reason |
|------|--------|--------|
| 2026-12-04 | Initial draft | n/a |
