# PLAN-009: Enrichment and discovery

**Created:** 2026-12-05
**Status:** In Progress
**Author:** Bas de Kort
**PRDs:** PRD-008

## PRD References

| PRD | Title | Status |
|-----|-------|--------|
| [PRD-008](../prds/PRD-008-enrichment-and-discovery.md) | Enrichment and discovery | Approved |

## Problem Statement

Many connections worth finding are in no note: two records on the same label, a film that shares a director with one we liked. Discogs, TMDB and MusicBrainz know them, but nothing personal may leave the machine and pulling in everything would flood the graph (PRD-008). Separately, some connections are worth showing unasked: "you might both like" suggestions and interest clusters per realm. This plan adds id-only enrichment clients per source with rate limiting, caching and a call log, an enrichment pipeline that writes depth-1 results through the single write path with `origin` enrichment and stays rebuildable, a visibility rule for enrichment edges, settings with encrypted keys and "what goes out", permission-filtered common-neighbour suggestions and plain-Cypher interest clusters, the screens for both, and eval coverage for the Enriched link, Gift ideas and Discovery questions.

## Acceptance Criteria

1. PRD-008 #1: for every source client, a test inspects the faked outgoing requests and finds only the external id of the entity (plus fixed, whitelisted query parameters): GET without a body, no note text, person names or other properties in URL, query string, headers or body.
2. PRD-008 #2: enriching a fixture Discogs release adds its label, artists and genres (and styles as genres) as nodes linked by `RELEASED`, `MADE` and `HAS_GENRE`, with `origin` enrichment.
3. PRD-008 #3: entities added by enrichment never trigger enrichment; a test counts exactly one level of new nodes.
4. PRD-008 #4: enriching two releases on the same label creates one `Organization` node matched on its Discogs id; an existing label node with that Discogs id from an import is reused.
5. PRD-008 #5: every enrichment edge has `origin` enrichment, `enrichment_source`, `external_id`, `enrichment_id`, `realm_id` and `valid_from`; Ask answers mark those facts as coming from the named external database.
6. PRD-008 #6: with enrichment switched off globally or for one source, approving entities queues nothing for that source, a job already queued makes no request, and no request leaves the machine.
7. PRD-008 #7: a timeout, 5xx or 429 is retried with backoff (429 honours `Retry-After`); after the last attempt the enrichment is `failed` with the reason, and the graph is unchanged.
8. PRD-008 #8: a result entity whose label or relationship type is not in the ontology (or not allowed between those labels) is dropped and logged, never written.
9. PRD-008 #9: films and series get director (creators for series), main cast and genres from TMDB; recordings get artists, label and genres from MusicBrainz; each tested against faked HTTP.
10. PRD-008 #10: on a fixture realm where two people share 3 liked series, the job suggests the fourth series one of them likes to the other; a suggestion is never shown to a member who cannot see every edge it is based on.
11. PRD-008 #11: the cluster job on a fixture realm with two clearly separated interest groups returns two clusters, each with its members and shared interests; members only see what the underlying edges allow.
12. PRD-008 #12: the Enriched link, Gift ideas and Discovery questions run in the eval (enrichment of the Eval realm from recorded responses, no network), and the report shows that every question type has at least one run on record.
13. In scope: enrichment can be switched off globally and per source, keys are stored encrypted and never shown again, the admin shows what goes out per source, and every outbound request appears in the recent calls.
14. Constraints: enrichment is the only outbound traffic besides opted-in model providers and is off by default; each API's rate limit is respected and responses are cached; no graph framework for discovery (GDS only after a licence ADR, which decides not to add it now); facts are never overwritten; the graph stays rebuildable from notes, import rows, amendments and stored enrichment results; existing installs upgrade by running the new migrations.

## Technical Design

### Approach

**What PLAN-008 adds and this plan builds on (must be merged into develop first)**

- `app/ModelProviders/`: encrypted `api_key` cast with `ModelProvider::maskedKey()` and the blank-key-keeps-stored-key rule in `ProviderAdministration` (pattern reused for enrichment source keys), `LeavesThisMachine` (pattern for "what goes out"), `provider_checks` (not used here).
- Admin-Models screen (PLAN-008 Phase 15): `app/Http/Controllers/Admin/ModelSettingsController.php`, `resources/views/admin/models/`, the "Model providers" item in the `admin` navigation group and the recent calls table over `model_calls`. The Enrichment panel and enrichment rows in recent calls were left out of PLAN-008 for this plan.
- `app/Querying/`: the six tools, `ToolResult` edge items (`origin`, `source_note_id`, validity), `CitationLedger`, `Citation` (kind, label, origin), `AgentPrompt`, `AgentAnswerer`, `FallbackPipeline`; Ask (`AskController`, `resources/views/ask/`) already marks enrichment facts by `origin`.
- `app/Eval/`: `EvalRunner` in agent mode with the tool log per answer, `EvalReport` comparisons, `eval_runs.mode`.

**What already exists (reuse, do not rebuild)**

- `app/Graph/GraphWriter` (the single write path; `writeAll` with a `$prepare` callback; dispatches `EmbedEntityNames` after commit), `GraphWrite`, `NodeWrite` (`createOnly`, `fillMissing`), `EdgeWrite` (uuid5 ids, ADR-018), `Provenance` (exactly one source reference, origins `user` and `enrichment` already allowed), `NodeRedirects`, `GraphRebuilder` (facts, rows, amendments sorted by time), `Ontology`, `GraphSchema`.
- `app/Permissions/PermissionFilter` (`cypher()`, `visibleNode()`, `Validity`).
- `app/Imports/EntityMatcher` (external id keys `source:value`, then normalised name and aliases), `NameNormaliser`, `DiscogsNames` (strips Discogs' ` (n)` suffix), `ImportGraphRemoval` (edges by source, then sweep of edgeless nodes created by that source), `ImportProposer::nodeId` style deterministic node ids.
- `app/ModelProviders/ModelCallLog` (own transaction per log row, never throws): pattern for `EnrichmentCallLog`.
- `app/Eval/EvalGraphFixtures` (Discogs CSV with `release_id`, `facts.json`), `evals/questions.json` (q07 to q09 enriched_link, q24 to q27 gift_ideas, q28 to q30 discovery), `QuestionType`.
- `app/Notes/HomeOverview`, `resources/views/home.blade.php` (aside with counters), `<x-page>`, `<x-empty>`, `_page.scss`, `NavigationComposer` groups `realm`, `admin`, `account` (PLAN-007).
- Scheduler in `routes/console.php` (backup 03:00, duplicate check 03:30); the `queue` service in `compose.yaml` runs `--queue=default`.
- Tests: `tests/Support/RefreshesGraph.php`, `tests/Datasets/RoleMatrix.php`, `Http::fake`.

**Ontology (Phase 1, ADR-025)**

- `Organization` gains `external_ids` (so labels can carry a Discogs or MusicBrainz id, from enrichment and from an import mapping `Organization.external_ids.discogs`).
- New core relationship `RELEASED` (`Organization` to `Work`) for record labels. Directors map to `MADE`, cast to `APPEARS_IN`, genres and Discogs styles to `HAS_GENRE`. The briefing's Data model is updated in the same phase. No other type is added: anything else a source offers (producers, members, writers) is dropped by the ontology filter.

**Provenance and write path (Phase 2)**

- `Provenance` gains a fourth source reference `enrichmentId` (source kind `enrichment`) with `enrichmentSource`, `externalId` and `enrichedNodeId`; origin `enrichment` if and only if the source is an enrichment. `edgeProperties()` adds `enrichment_id`, `enrichment_source`, `external_id`, `enriched_node_id`.
- `GraphWriter`: nodes an enrichment write creates get `created_by_enrichment` (like `created_by_batch`); an enrichment write may not contain `Person` nodes or touch a `Person` (nothing about people comes from outside); a `GraphWrite` may name `skipWhenMissing` node ids, and is skipped (not refused) when one of them is not in the graph, so an enrichment whose entity has gone is dropped quietly, live and in a rebuild.
- After commit `GraphWriter::writeAll()` dispatches `EntitiesWritten(realmId, authorId, nodeIds)` for writes with origin `user`, unless called with `replay: true` (the rebuild). Enrichment writes never raise it, which is the structural half of depth 1.

**Visibility of enrichment edges (Phase 3, ADR-026)**

- An enrichment fact has no note, so it cannot inherit a note's visibility. Rule: an edge with `origin` enrichment passes `PermissionFilter::cypher()` for a user when it is in the realm, not withdrawn or closed at the asked moment, not cross-realm, and its `enriched_node_id` node has at least one non-enrichment edge that passes the normal role rule for that user at that moment. So enrichment about a film only mentioned in someone's private note is visible only to who can see that note, and disappears when the note is withdrawn. Non-enrichment edges keep today's rule. `visibleNode()` needs no change (it already asks for one visible edge).

**Settings (Phase 4)**

- Global tables `enrichment_settings` (one row: `enabled`, default false) and `enrichment_sources` (`source` unique: `discogs`, `tmdb`, `musicbrainz`; `enabled` default false; encrypted, hidden `api_key`), seeded by the migration, both in `ithildin.global_tables`.
- `EnrichmentSource` enum knows per source: whether a key is required (Discogs personal access token, TMDB read access token; MusicBrainz none but a contact in the user agent), the host, and what it pulls. `EnrichmentSettings` (global admins only): `enable()`/`disable()` globally, per source, `setKey()` (blank keeps), `removeKey()`; enabling a source that needs a key without one is refused, as is enabling MusicBrainz without `ithildin.enrichment.contact`. `isActive(source)` = global and source enabled and usable.
- `WhatGoesOut::forSource(source)`: host, the request shapes (for example "GET api.discogs.com/releases/{Discogs release id}"), the user agent string, "never note text, names of people or other facts", and "off" when inactive.
- Config `ithildin.enrichment`: `user_agent` (`Ithildin/{version}`), `contact` (env `ENRICHMENT_CONTACT`, appended to the user agent), `timeout` (10 s), `cache_days` (30), `max_cast` (5), `max_related` (25), `backoff` ([30, 120, 600]), and per source `rate` (attempts and seconds: Discogs 55 per 60, TMDB 40 per 10, MusicBrainz 1 per 1; the builder checks each API's current published limit and keeps the stricter value).

**One outbound gateway per source (Phase 5)**

- `SourceGateway::get(Realm, source, operation, pathTemplate, externalId, query)`: the only class in `app/` that sends enrichment HTTP. It builds the URL from a fixed path template with the url-encoded external id, accepts only whitelisted query keys with fixed values per source (`inc`, `fmt`, `append_to_response`), sends GET without a body, adds the source's auth header (`Authorization: Discogs token=…`, `Authorization: Bearer …`; never a key in the URL) and the user agent.
- Order per call: cache (`EnrichmentCache`, keyed by source and URL, shared across realms because a response holds no personal data), then the local rate limiter (`RateLimiter` per source; when exhausted it throws `SourceRateLimited` with the seconds to wait and sends nothing), then the request, logged in `enrichment_calls` by `EnrichmentCallLog` (realm, source, operation, external id, status code, duration, succeeded, error; never the key or headers).
- Typed exceptions: `SourceRateLimited` (local limit or HTTP 429 with `Retry-After`), `SourceUnavailable` (timeout, connection error, 5xx), `ExternalIdUnknown` (404), `SourceRefused` (401, 403), `SourceResponseInvalid` (not JSON or missing required keys), `SourceInactive` (switched off or no key). A cache-only mode (used by the eval) serves only from the cache and throws on a miss without sending.
- An architecture test asserts no other class in `app/` uses the `Http` facade with a source host.

**Source clients (Phases 6 to 8)**

- Each implements `EnrichmentSourceClient::lookup(Realm, label, externalId, ?kind): SourceResult`, a list of `RelatedEntity` (label, name, kind, external ids, relationship type, direction) and the dropped items. They map only; the ontology filter and resolution come later.
- Discogs: Work with a `discogs` release id: `GET /releases/{id}`: `artists` (Artist, Discogs artist id, name through `DiscogsNames::stripNumber`) `MADE`, `labels` (Organization kind `label`, Discogs label id) `RELEASED`, `genres` and `styles` (Genre) `HAS_GENRE`, `extraartists` with their role as a type (for example `PRODUCED`), which the filter drops. Artists with only a Discogs id are not enriched in v1 (`unsupported`).
- TMDB: Work with a `tmdb` id `movie/{id}` or `tv/{id}`: `GET /3/movie/{id}?append_to_response=credits` or `/3/tv/{id}?append_to_response=credits`: crew `Director` (movie) or `created_by` (tv) as Artist kind `director` `MADE`; the first `max_cast` cast members by `order` as Artist kind `actor` `APPEARS_IN`; `genres` `HAS_GENRE`. People get a `tmdb` id `person/{id}`. Artists with a TMDB id are not enriched (a filmography would flood the graph).
- MusicBrainz: Work with a `musicbrainz` id: kind `album` is a release (`GET /ws/2/release/{mbid}?inc=artist-credits+labels+genres&fmt=json`), anything else a recording (`GET /ws/2/recording/{mbid}?inc=artist-credits+releases+genres&fmt=json`, then the first release `GET /ws/2/release/{mbid}?inc=labels&fmt=json` for the label). Artist with a `musicbrainz` id: `GET /ws/2/artist/{mbid}?inc=genres&fmt=json` for `HAS_GENRE`.

**Pipeline and storage (Phase 9, ADR-028)**

- Table `enrichments` (realm-scoped): realm, `node_id`, `label`, `source`, `external_id`, `status` (`queued`, `running`, `done`, `failed`, `not_found`, `skipped`, `removed`), `reason`, `attempts`, `requested_by`, `result` JSON (the filtered related entities with their resolved node ids and whether they were new), `dropped` JSON, `written_at`, `removed_at`, `removed_by`, timestamps; unique (realm, node, source, external id). This row is the stored source of the enrichment facts, like an import row.
- `Enricher::enrich(Enrichment)`: resolves the node through `NodeRedirects`; skips (`entity_missing`) when it is gone, (`depth`) when it was created by enrichment, (`inactive`) when the source is off or lacks its key; calls the client; `EnrichmentOntologyFilter` drops and logs unknown labels, types and endpoint combinations and anything touching `Person`; `EnrichmentResolver` resolves each related entity inside the realm only, by external id first, then by unique normalised name of the same label without a conflicting id of that source (`EntityMatcher::matchInRealm`, a realm-wide index without a user, since resolution is a system step), else a new node with a deterministic id (uuid5 of realm, label and `source:id`, or normalised name for genres); stores `result`; writes `EnrichmentWrites::forEnrichment()` through `GraphWriter`; marks `done`.
- `EnrichmentWrites::forEnrichment(Enrichment): GraphWrite` is deterministic from the stored row: a create-only `NodeWrite` with the source's own data (name, kind, external ids) for every related node (an existing node is never changed; a missing one is recreated from enrichment data), one edge per related entity, `skipWhenMissing` = the enriched node, and enrichment provenance with `valid_from` = `written_at`.

**Trigger, job and retries (Phase 10)**

- `QueueEnrichment` listens to `EntitiesWritten`: when enrichment is on, it reads the written `Work` and `Artist` nodes without `created_by_enrichment`, and for each active source whose external id the node carries (and a lookup the source supports) creates the `enrichments` row (first write wins on the unique key) and dispatches `EnrichEntity` on queue `enrichment` only for a new row. A later write that adds an external id creates a new row for it ("adding one later").
- `EnrichEntity`: claims the row (`queued` to `running`, otherwise exits), runs `Enricher`; `SourceRateLimited` releases the job after the wait; `SourceUnavailable` and HTTP 429 retry with `ithildin.enrichment.backoff`; after the last attempt `failed` with the reason; `ExternalIdUnknown` gives `not_found`, `SourceRefused` and `SourceResponseInvalid` `failed`, both without retry; `SourceInactive` gives `skipped`. A failed job never writes.
- `ithildin:enrich {realm} {--retry}` queues every eligible entity of a realm (after enabling enrichment on an existing install) and, with `--retry`, re-queues `failed` and `skipped` rows. The `queue` service listens on `default,enrichment`.

**Rebuild and removal (Phase 11)**

- `GraphRebuilder` replays `done` enrichments of the realm, timed by `written_at`, after the facts and rows of the same second and before amendments; `removed` rows are skipped, and an enrichment whose entity is not rebuilt is skipped by `skipWhenMissing`.
- `EnrichmentRemoval::remove(user, enrichment)` (realm admin of the realm or global admin): deletes the edges with that `enrichment_id`, then the realm's edgeless nodes created by a removed enrichment, marks it `removed`; a removed enrichment is never re-queued automatically. `reenrich` turns a removed, failed, not found or skipped row back into `queued` and dispatches the job.

**Discovery (Phases 13 to 15, ADR-027)**

- `CommonNeighbourSuggestions::compute(realm)` (plain Cypher over open, non-withdrawn, non-cross-realm edges of `origin` user): for each ordered pair of people (A, B) with at least 3 shared taste neighbours (`LIKES`, `WATCHED`, `LISTENS_TO`, `OWNS` into `Work`, `Artist` or `Genre`), every item A `LIKES` that B has no edge to becomes a suggestion for B via A, scored by the shared count, at most 5 per person. Stored in `discovery_suggestions` (realm, for person, via person, item, score, `basis_edge_ids`, computed_at).
- `InterestClusters::compute(realm)`: Cypher projects a weighted person-to-person graph (weight = shared interests over the same types plus `DOES` into `Activity`); own deterministic label propagation in PHP (ties by smallest id, fixed iteration cap) groups people; a cluster keeps at least 2 people and its shared interests (items linked to at least 2 members). Stored in `interest_clusters` with members, interests and `basis_edge_ids`. ADR-027 records the GDS licence check and keeps plain Cypher.
- `VisibleDiscovery::suggestions(user, realm)` and `clusters(user, realm)`: one Cypher read counts the basis edges that pass `PermissionFilter::cypher()` for the user now; a suggestion shows only when all pass; a cluster shows only the members and interests whose edges pass, and only while at least 2 members and 1 interest remain.
- `ithildin:discover {--realm=}` recomputes both per realm, replacing the realm's rows in one transaction; scheduled daily at 04:00.

**Screens (Phases 17 to 19)**

- Admin-Models: the Enrichment panel (global switch, per source a checkbox, the description, the key field with "Key saved, ends in ••••abcd" and remove, the "What goes out" text) and enrichment rows in recent calls (role "Enrichment", source as provider, operation as model, duration).
- Admin > Enrichment (realm admins of the active realm and global admins): per status counts, a list with entity, source, external id, status and reason, and retry, remove and re-enrich actions. Ask names the source on enrichment citations ("from Discogs").
- Home aside "Hidden connections" (design Desktop-Home) with visible suggestions and clusters and "Found overnight"; a Discovery page per realm with every visible cluster and suggestion.

### Affected Components

| Component | Action | Description |
|-----------|--------|-------------|
| `config/ontology.php`, `docs/briefing/ithildin-project-briefing.md` | Modify | `Organization.external_ids`, `RELEASED` |
| `app/Graph/Provenance.php`, `GraphWrite.php`, `GraphWriter.php`, `GraphRebuilder.php`, `EntitiesWritten.php` | Modify / Create | Enrichment source, skip-when-missing, event, replay |
| `app/Permissions/PermissionFilter.php` | Modify | Enrichment edge rule |
| `app/Enrichment/` | Create | Settings, gateway, cache, call log, clients, filter, resolver, writes, enricher, job, listener, removal |
| `app/Imports/EntityMatcher.php`, `app/Imports/DiscogsNames.php` | Modify | Realm-wide match, `stripNumber()` |
| `app/Discovery/` | Create | Suggestions, clusters, visibility filter |
| `app/Querying/Citation.php`, `CitationLedger.php`, `ToolResult.php`, `AgentPrompt.php`, `app/Querying/Tools/` | Modify | Source on enrichment citations |
| `app/Eval/`, `evals/fixtures/` | Modify / Create | Recorded enrichment, type coverage |
| `app/Console/Commands/EnrichCommand.php`, `DiscoverCommand.php`, `routes/console.php` | Create / Modify | Commands, schedule |
| `app/Models/EnrichmentSetting.php`, `EnrichmentSourceRecord.php`, `Enrichment.php`, `EnrichmentCall.php`, `DiscoverySuggestion.php`, `InterestCluster.php` | Create | Eloquent models |
| `database/migrations/` | Create | Forward migrations from `2026_12_06_900000` |
| `app/Http/Controllers/Admin/EnrichmentSettingsController.php`, `Admin/EnrichmentController.php`, `DiscoveryController.php`, `Admin/ModelSettingsController.php`, `HomeController.php` | Create / Modify | Screens |
| `routes/web.php`, `app/View/Composers/NavigationComposer.php` | Modify | Routes, admin item |
| `resources/views/admin/models/`, `resources/views/admin/enrichment/`, `resources/views/discovery/`, `resources/views/home.blade.php`, `resources/views/home/`, `resources/views/ask/`, `resources/scss/_admin.scss`, `resources/scss/_discovery.scss` | Modify / Create | Views and styles |
| `config/ithildin.php`, `app/Providers/AppServiceProvider.php`, `compose.yaml`, `Makefile`, `CLAUDE.md`, `docs/operations/enrichment-and-discovery.md` | Modify / Create | Config, wiring, worker, commands, docs |

### Data Flow

```mermaid
flowchart LR
  A[Review, import or manual entry] --> W[GraphWriter origin user]
  W -->|after commit, not replay| E[EntitiesWritten]
  E --> Q[QueueEnrichment: switch on, Work/Artist, external id, not created by enrichment]
  Q --> R[(enrichments row: queued)]
  Q --> J[EnrichEntity job, queue enrichment]
  J --> X[Enricher]
  X --> C[Source client: Discogs, TMDB, MusicBrainz]
  C --> G[SourceGateway: id-only GET, cache, rate limit]
  G -->|miss| API[(External API)]
  G --> L[(enrichment_calls)]
  X --> F[EnrichmentOntologyFilter: drop and log]
  F --> S[EnrichmentResolver: external id, then name, realm only]
  S --> R
  R --> EW[EnrichmentWrites: deterministic GraphWrite, origin enrichment]
  EW --> W2[GraphWriter: no event]
  RB[GraphRebuilder] -->|facts, rows, done enrichments, amendments| W2
```

```mermaid
sequenceDiagram
  participant Sch as Scheduler 04:00
  participant D as ithildin:discover
  participant N as Neo4j
  participant T as discovery tables
  participant H as Home / Discovery page
  Sch->>D: run per realm
  D->>N: common neighbours, cluster projection (origin user edges)
  D->>T: replace realm rows with basis edge ids
  H->>T: read realm rows
  H->>N: count basis edges passing PermissionFilter for the viewer
  H->>H: show only fully visible suggestions, trimmed clusters
```

### Edge Cases & Error Handling

- Source down (timeout, connection error, 5xx): `SourceUnavailable`, retried with backoff; after the last attempt `failed` with the reason; graph unchanged; each attempt in the call log.
- HTTP 429: retried after `Retry-After` (or the backoff when absent); local rate limit reached: the job is released without a request.
- Unknown external id (404): `not_found`, no retry, graph unchanged.
- Wrong key (401, 403): `failed` with "the source refused the key", no retry.
- Malformed response (not JSON, missing keys): `failed`, no retry, graph unchanged.
- Enrichment switched off (globally or per source) after queueing: the job marks `skipped` (`inactive`) and sends nothing.
- Key missing for a source that needs one: enabling it is refused; a job finds it inactive and skips.
- Entity already present: matched by external id (or unique name without a conflicting id) and reused; its properties are never changed.
- Entity in another realm with the same external id: never reused; the realm gets its own node.
- Name clash (two nodes of the label with that name, or one with another id of the same source): a new node is created; the nightly duplicate check can propose a merge.
- Duplicate runs: the unique key keeps one row per entity, source and id; a second job for a running or done row exits; replaying a stored result writes the same edge ids (`ON CREATE` only).
- Enriched entity merged before the job runs: resolved through `NodeRedirects`; deleted or no longer rebuilt: `skipped` (`entity_missing`) live, skipped by `skipWhenMissing` in a rebuild.
- Depth: nodes created by enrichment are never enriched (no event, and the listener and `Enricher` both refuse `created_by_enrichment`).
- Result types outside the ontology, a `Person` label, or endpoints the ontology does not allow: dropped, logged and stored in `dropped`.
- Undo: removal per entity deletes its edges and the orphaned nodes it created; a node another enrichment, a note or an import also holds stays.
- Visibility: enrichment on an entity known only from a private note is visible only to its author and admins; withdrawing that note hides it.
- Discovery: a suggestion based on another member's private note or a hidden or withdrawn fact is not shown to members who cannot see it; a cluster shrinks to what the viewer may see and disappears below 2 people.
- Cache: a second lookup of the same id, also from another realm, sends nothing until `cache_days` pass.

## Implementation Phases

### Phase 1: Ontology for labels from enrichment
- **Goal:** record labels can carry external ids and be linked to works, in the version-controlled ontology.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** none
- **PRD criteria:** #2, #4 (ontology), #8 (types stay fixed)
- **Specs:**
  - [x] `Organization` has property `external_ids`; `Ontology::assertProperties('Organization', ['external_ids' => …])` passes.
  - [x] `RELEASED` from `Organization` to `Work` is a core type; `assertRelationship('RELEASED', 'Organization', 'Work')` returns it and `('RELEASED', 'Work', 'Organization')` is refused.
  - [x] An import mapping with `Organization.external_ids.discogs` and an edge `RELEASED` from Organization to Work is valid, and a written row stores `discogs:{id}` on the label node (test through `ImportMapping` and `WriteImportBatch`).
  - [x] The briefing's Data model lists `external_ids` on Organization and `RELEASED` (record label to work).
  - [x] ADR-025 (record labels as Organization with external ids and RELEASED) and its line in the ADR index.
- **Files:** `config/ontology.php`, `docs/briefing/ithildin-project-briefing.md`, `tests/Feature/Graph/OntologyEnrichmentTypesTest.php`, `tests/Feature/Imports/ImportLabelMappingTest.php`, `docs/anvil/adrs/ADR-025-record-labels-as-organizations-with-released.md`, `docs/anvil/adrs/README.md`

### Phase 2: Enrichment provenance in the write path
- **Goal:** the single write path accepts enrichment writes with their own provenance, marks the nodes they create, never lets them touch people, skips them when their entity is gone, and announces user writes for the trigger.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** none
- **PRD criteria:** #3, #5
- **Specs:**
  - [x] `Provenance` accepts `enrichmentId` with `enrichmentSource`, `externalId` and `enrichedNodeId` as the one source reference; `sourceKind()` is `enrichment`; origin `enrichment` without an enrichment source and an enrichment source with origin `user` are refused with `GraphWriteRefused`.
  - [x] An enrichment edge carries `origin` enrichment, `enrichment_id`, `enrichment_source`, `external_id`, `enriched_node_id`, `realm_id` and `valid_from`, and its id follows ADR-018 with source kind `enrichment` (writing it twice leaves one edge).
  - [x] Nodes created by an enrichment write get `created_by_enrichment`; an existing node written create-only keeps its properties and gets no marker.
  - [x] An enrichment write with a `Person` node or an edge to an existing `Person` is refused.
  - [x] A `GraphWrite` with `skipWhenMissing` ids is skipped without error when one id is not in the realm's graph and written normally otherwise; in `writeAll` the other writes still apply.
  - [x] After commit `writeAll()` dispatches one `EntitiesWritten` per realm with the author and the touched node ids of its origin-user `GraphWrite`s; none for enrichment writes, for a rolled-back write, or with `replay: true`; `GraphRebuilder` passes `replay: true` (test with `Event::fake`).
- **Files:** `app/Graph/Provenance.php`, `app/Graph/GraphWrite.php`, `app/Graph/GraphWriter.php`, `app/Graph/EntitiesWritten.php`, `app/Graph/GraphRebuilder.php`, `tests/Feature/Graph/EnrichmentProvenanceTest.php`, `tests/Feature/Graph/EntitiesWrittenTest.php`

### Phase 3: Visibility of enrichment edges
- **Goal:** enrichment facts are visible exactly to the members who may see the entity they enrich.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 2
- **PRD criteria:** #5, #10 (filter used by discovery)
- **Specs:**
  - [x] Role-matrix test: a film known from another member's shared note shows its enrichment edges to every role that sees that note; known only from another member's private note, only to its author, realm admins and global admins; a `reader_own` sees enrichment on entities with an own fact.
  - [x] Withdrawing the only note about the entity hides its enrichment edges and the nodes reachable only through them (`visibleNode`).
  - [x] An enrichment edge of another realm, a closed one (`valid_to` in the past) and one whose entity has only enrichment edges never pass; a `Validity::at()` before the user fact existed hides it.
  - [x] Non-enrichment edges and note chunks behave as before (existing permission tests stay green).
  - [x] PLAN-008's `GraphToolsPermissionTest` gains a case: `get_neighbors` from a film shows its enrichment edges only to members who see a user edge of that film.
  - [x] ADR-026 (enrichment edges visible through the enriched entity) and its line in the ADR index.
- **Files:** `app/Permissions/PermissionFilter.php`, `tests/Feature/Permissions/EnrichmentEdgeVisibilityTest.php`, `tests/Feature/Querying/GraphToolsPermissionTest.php`, `docs/anvil/adrs/ADR-026-enrichment-edges-visible-through-the-enriched-entity.md`, `docs/anvil/adrs/README.md`

### Phase 4: Enrichment settings
- **Goal:** a global and per-source switch, encrypted keys and the "what goes out" description, off by default.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** none
- **PRD criteria:** #6, in-scope settings, constraints
- **Specs:**
  - [x] Migration `2026_12_06_900000_create_enrichment_settings_tables.php`: `enrichment_settings` (one row, `enabled` false) and `enrichment_sources` (rows `discogs`, `tmdb`, `musicbrainz`, disabled, no key); both in `ithildin.global_tables`; `SchemaRealmColumnTest` stays green.
  - [x] `EnrichmentSource` enum: per source whether it needs a key, its host and its label, `RELEASED`/`MADE`/`APPEARS_IN`/`HAS_GENRE` description for the panel.
  - [x] `EnrichmentSettings` is global-admin only (others get `AuthorizationException`); `enable`/`disable` globally and per source; enabling Discogs or TMDB without a key and MusicBrainz without `ithildin.enrichment.contact` is refused with a clear message; `isActive(source)` is true only when global and source are on and usable.
  - [x] `setKey` stores the key encrypted (raw column differs and decrypts to it), a blank key keeps the stored one, `removeKey` clears it and disables the source; `maskedKey()` shows at most the last four characters; `toArray()` never contains the key.
  - [x] `WhatGoesOut::forSource()` names the host, the request shapes with placeholders, the user agent string and the "never note text, names of people or facts" sentence; an inactive source reads "Nothing: switched off".
  - [x] `config/ithildin.php` gains `enrichment` (`user_agent`, `contact` from `ENRICHMENT_CONTACT`, `timeout` 10, `cache_days` 30, `max_cast` 5, `max_related` 25, `backoff` [30, 120, 600], per source `rate`); `.env.example` documents `ENRICHMENT_CONTACT`.
- **Files:** `database/migrations/2026_12_06_900000_create_enrichment_settings_tables.php`, `app/Models/EnrichmentSetting.php`, `app/Models/EnrichmentSourceRecord.php`, `app/Enrichment/EnrichmentSource.php`, `app/Enrichment/EnrichmentSettings.php`, `app/Enrichment/WhatGoesOut.php`, `config/ithildin.php`, `.env.example`, `tests/Feature/Enrichment/EnrichmentSettingsTest.php`, `tests/Feature/Enrichment/WhatGoesOutTest.php`

### Phase 5: Outbound gateway with rate limiting, caching and the call log
- **Goal:** the only door to the outside for enrichment: id-only GET requests, per-source rate limits, a shared response cache, typed errors and a row per request.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 4
- **PRD criteria:** #1, #6, #7, in-scope call log, constraints
- **Specs:**
  - [x] Migration `2026_12_06_900100_create_enrichment_calls_table.php` (realm-scoped: source, operation, external id, status code, duration_ms, succeeded, error class and message, created_at) and `EnrichmentCall` model; `EnrichmentCallLog` writes one row per sent request in its own transaction and never throws (like `ModelCallLog`).
  - [x] `SourceGateway::get()` builds the URL from the path template and the url-encoded external id, sends GET without a body with the user agent and the source's auth header; a query key outside the source's whitelist, or a path template with anything but the `{id}` placeholder, throws `InvalidArgumentException` before sending.
  - [x] Privacy guard test: with a fixture graph holding note text "Mara wants the Juno-60 for her birthday", person names and private facts, every faked request (URL, query, headers, body) contains none of them and no key in the URL.
  - [x] A second identical call within `cache_days` (also for another realm) sends nothing and logs nothing; after expiry it sends again.
  - [x] The local rate limiter throws `SourceRateLimited` with the wait once the source's budget is spent, without sending; budgets are per source.
  - [x] HTTP 429 throws `SourceRateLimited` with `Retry-After`; timeouts, connection errors and 5xx throw `SourceUnavailable`; 404 `ExternalIdUnknown`; 401 and 403 `SourceRefused`; a non-JSON body `SourceResponseInvalid`; each failure is logged as a failed call.
  - [x] An inactive source throws `SourceInactive` and sends nothing; cache-only mode serves cached responses and throws on a miss without sending, whatever the settings.
  - [x] Architecture test: no class in `app/` other than `SourceGateway` calls the `Http` facade with a Discogs, TMDB or MusicBrainz host.
- **Files:** `database/migrations/2026_12_06_900100_create_enrichment_calls_table.php`, `app/Models/EnrichmentCall.php`, `app/Enrichment/SourceGateway.php`, `app/Enrichment/EnrichmentCache.php`, `app/Enrichment/EnrichmentCallLog.php`, `app/Enrichment/Exceptions/`, `tests/Feature/Enrichment/SourceGatewayTest.php`, `tests/Feature/Enrichment/SourceGatewayPrivacyTest.php`, `tests/Feature/Enrichment/EnrichmentCallLogTest.php`, `tests/Unit/Architecture/OutboundHttpTest.php`

### Phase 6: Discogs client
- **Goal:** a Discogs release becomes its artists, labels and genres as related entities.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** Phase 5
- **PRD criteria:** #1, #2
- **Specs:**
  - [x] `RelatedEntity`, `SourceResult` (related, dropped) and the `EnrichmentSourceClient` interface (`lookup(Realm, label, externalId, ?kind)`, `supports(label, ?kind)`).
  - [x] `DiscogsClient` asks `GET /releases/{id}` through the gateway with `Authorization: Discogs token=…`; against the fixture release it returns the artists (Discogs artist ids, names without ` (2)` through the new `DiscogsNames::stripNumber()`) as `MADE`, the labels (Organization kind `label`, Discogs label ids) as `RELEASED`, genres and styles as Genre `HAS_GENRE` (deduplicated), and extra artists with their role as type (for example `PRODUCED`).
  - [x] Privacy test: the only request is `GET https://api.discogs.com/releases/{id}` with no query and no body, and nothing else of the Work (title, aliases, kind) or the realm appears.
  - [x] `supports()` is true for Work only; a release without labels or genres returns what it has; a body without `id` throws `SourceResponseInvalid`.
- **Files:** `app/Enrichment/RelatedEntity.php`, `app/Enrichment/SourceResult.php`, `app/Enrichment/EnrichmentSourceClient.php`, `app/Enrichment/Sources/DiscogsClient.php`, `app/Imports/DiscogsNames.php`, `tests/Feature/Enrichment/DiscogsClientTest.php`, `tests/Fixtures/enrichment/discogs/`

### Phase 7: TMDB client
- **Goal:** films and series become their director or creators, main cast and genres.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** Phase 6
- **PRD criteria:** #1, #9
- **Specs:**
  - [x] `TmdbClient` maps external id `movie/{id}` to `GET /3/movie/{id}?append_to_response=credits` and `tv/{id}` to `GET /3/tv/{id}?append_to_response=credits` with `Authorization: Bearer …`; any other form throws `ExternalIdUnknown` without a request.
  - [x] For the fixture film: crew members with job `Director` as Artist kind `director` `MADE`, the first `max_cast` cast by `order` as Artist kind `actor` `APPEARS_IN`, genres as `HAS_GENRE`; people carry `tmdb:person/{id}`.
  - [x] For the fixture series: `created_by` as `MADE`, cast and genres as for films.
  - [x] Privacy test: requests carry no `api_key` or other query key besides `append_to_response=credits`, no body, and nothing of the Work but the id.
  - [x] `supports()` is true for Work only.
- **Files:** `app/Enrichment/Sources/TmdbClient.php`, `tests/Feature/Enrichment/TmdbClientTest.php`, `tests/Fixtures/enrichment/tmdb/`

### Phase 8: MusicBrainz client
- **Goal:** recordings, releases and artists from MusicBrainz become their artists, label and genres.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** Phase 6
- **PRD criteria:** #1, #9
- **Specs:**
  - [x] A recording (Work of any kind but `album`) asks `GET /ws/2/recording/{mbid}?inc=artist-credits+releases+genres&fmt=json`, then `GET /ws/2/release/{first release mbid}?inc=labels&fmt=json`; it returns the credited artists `MADE`, the label (Organization kind `label`, `musicbrainz` id) `RELEASED` and the genres `HAS_GENRE`.
  - [x] A Work of kind `album` asks one `GET /ws/2/release/{mbid}?inc=artist-credits+labels+genres&fmt=json`.
  - [x] An Artist asks `GET /ws/2/artist/{mbid}?inc=genres&fmt=json` and returns its genres as `HAS_GENRE`.
  - [x] Privacy test: every request has only `inc` and `fmt` as query keys, the user agent with the configured contact, no body, and no data of the Work or Artist but the MBID; a recording without releases returns no label and makes one request.
  - [x] An id that is not a UUID throws `ExternalIdUnknown` without a request.
- **Files:** `app/Enrichment/Sources/MusicBrainzClient.php`, `tests/Feature/Enrichment/MusicBrainzClientTest.php`, `tests/Fixtures/enrichment/musicbrainz/`

### Phase 9: Enrichment pipeline and stored results
- **Goal:** one enrichment run: filter by the ontology, resolve in the realm, store the result and write it through the single write path.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 1, 2, 3, 6, 7, 8
- **PRD criteria:** #2, #3, #4, #5, #8, #9
- **Specs:**
  - [x] Migration `2026_12_06_900400_create_enrichments_table.php` (realm-scoped, unique realm, node, source, external id) with `Enrichment` model and `EnrichmentStatus` (`queued`, `running`, `done`, `failed`, `not_found`, `skipped`, `removed`).
  - [x] `EnrichmentOntologyFilter` drops an unknown type (`PRODUCED`), an unknown label, a type the ontology does not allow between the labels and any `Person`, logs each (`Log::info` with source, external id and reason) and stores them in `dropped`; synonyms map to their canonical type.
  - [x] `EntityMatcher::matchInRealm(realm, label, name, externalIds)` matches over every node of the label in the realm without a user filter; `EnrichmentResolver` picks external id first, then a unique name without a conflicting id of that source, else a new deterministic id; nodes of other realms are never matched.
  - [x] Fixture release: label, artists and genres are written with `origin` enrichment and the provenance of AC #5; enriching a second release on the same label reuses the label node; an import-created label with `discogs:{id}` is reused and keeps its properties; an existing Genre "Trip-hop" from a note is reused by name.
  - [x] Depth test: after enriching a release, the graph has exactly one level of new nodes, every new node has `created_by_enrichment`, no `enrichments` row exists for them, and `Enricher` refuses (`skipped`, `depth`) a row naming such a node.
  - [x] `EnrichmentWrites::forEnrichment()` builds the same `GraphWrite` from the stored row every time; running `Enricher` twice on a done row sends nothing and changes nothing; an entity merged meanwhile is enriched under its survivor; a deleted entity gives `skipped` (`entity_missing`).
  - [x] TMDB film and MusicBrainz recording fixtures end in the expected nodes and edges through the same pipeline.
  - [x] `AppServiceProvider` binds the three clients in an `EnrichmentSources` registry keyed by source.
  - [x] ADR-028 (id-only gateway per source and stored enrichment results replayed by the rebuild) and its line in the ADR index.
  - [x] Merging a user-origin node into a node created by enrichment clears `created_by_enrichment` on the survivor, so it can be enriched (decision 90).
- **Files:** `database/migrations/2026_12_06_900400_create_enrichments_table.php`, `app/Models/Enrichment.php`, `app/Enrichment/EnrichmentStatus.php`, `app/Enrichment/EnrichmentOntologyFilter.php`, `app/Enrichment/EnrichmentResolver.php`, `app/Enrichment/EnrichmentWrites.php`, `app/Enrichment/Enricher.php`, `app/Enrichment/EnrichmentSources.php`, `app/Imports/EntityMatcher.php`, `app/Providers/AppServiceProvider.php`, `tests/Feature/Enrichment/EnricherTest.php`, `tests/Feature/Enrichment/EnrichmentOntologyFilterTest.php`, `tests/Feature/Enrichment/EnrichmentResolverTest.php`, `tests/Feature/Enrichment/EnrichmentDepthTest.php`, `docs/anvil/adrs/ADR-028-id-only-gateway-and-stored-enrichment-results.md`, `docs/anvil/adrs/README.md`

### Phase 10: Trigger, queued job and retries
- **Goal:** approving a work or artist with an external id queues its enrichment, which retries, fails and skips as the PRD asks.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 9
- **PRD criteria:** #3, #6, #7
- **Specs:**
  - [x] Approving an extraction item, writing an import batch and a manual entry of a Work with `discogs:{id}` each create one `queued` row and dispatch one `EnrichEntity` on queue `enrichment` (`Queue::fake`); a Work without external id, a Genre, or a node with `created_by_enrichment` queue nothing.
  - [x] A later write that adds a `tmdb` id to an enriched Work queues a row for TMDB only; writing the same entity again queues nothing new.
  - [x] Off switch: globally off, or the source off, queues nothing and `Http::assertNothingSent()`; switching off after queueing makes the job mark `skipped` (`inactive`) and send nothing; a source whose key was removed is skipped the same way.
  - [x] A timeout and a 429 are retried (`Retry-After` used as release delay); after the last attempt the row is `failed` with the reason, the graph is unchanged and every attempt is in `enrichment_calls`.
  - [x] 404 gives `not_found`, 401 and malformed JSON give `failed`, all without retry; a local rate limit releases the job without a request or an attempt counted as failure.
  - [x] Two jobs for one row: the second exits without a request.
  - [x] `ithildin:enrich {realm} {--retry}` queues every eligible entity of the realm, and with `--retry` re-queues `failed` and `skipped` rows; `make enrich REALM=3` (`RETRY=1`) runs it; the `queue` service in `compose.yaml` listens on `default,enrichment`.
  - [x] CLAUDE.md gains the `make enrich` row; `docs/operations/enrichment-and-discovery.md` describes keys, the contact, the switches, the worker and `make enrich`.
  - [x] The listener resolves every id from EntitiesWritten through node redirects before queueing, so a node deleted by a later merge in the same batch queues its survivor (decision 91).
- **Files:** `app/Enrichment/QueueEnrichment.php`, `app/Enrichment/EnrichEntity.php`, `app/Console/Commands/EnrichCommand.php`, `compose.yaml`, `Makefile`, `CLAUDE.md`, `docs/operations/enrichment-and-discovery.md`, `tests/Feature/Enrichment/QueueEnrichmentTest.php`, `tests/Feature/Enrichment/EnrichEntityJobTest.php`, `tests/Feature/Enrichment/EnrichCommandTest.php`

### Phase 11: Rebuild replays enrichment; removal per entity
- **Goal:** the graph stays rebuildable with enrichment, and enrichment can be taken off one entity.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 9
- **PRD criteria:** #5, constraints (rebuildable, never overwritten)
- **Specs:**
  - [x] After a rebuild the realm has the same enrichment nodes, edges, edge ids and properties as before (`make rebuild-graph`), with no request sent and no `EntitiesWritten` raised.
  - [x] Enrichments replay after the facts and rows of their second and before amendments; an amendment that closed an enrichment edge is reapplied.
  - [x] An enrichment whose entity's import batch was undone or whose note was withdrawn is skipped in the rebuild; a related node whose user source is gone is recreated from the enrichment's own data, without the user's aliases.
  - [x] `EnrichmentRemoval::remove()` (realm admin or global admin; others `AuthorizationException`) deletes the edges of that enrichment and the realm's edgeless nodes created by removed enrichments, keeps a node another enrichment, a note or an import holds, and marks the row `removed`; a rebuild leaves it out and a new write of the entity does not re-queue it.
  - [x] `reenrich()` turns a `removed`, `failed`, `not_found` or `skipped` row back into `queued` and dispatches the job; a `done` or `running` row is refused.
- **Files:** `app/Graph/GraphRebuilder.php`, `app/Enrichment/EnrichmentRemoval.php`, `tests/Feature/Enrichment/EnrichmentRebuildTest.php`, `tests/Feature/Enrichment/EnrichmentRemovalTest.php`

### Phase 12: Citations name the external source
- **Goal:** answers show enrichment facts as coming from a named external database.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** Phase 9
- **PRD criteria:** #5
- **Specs:**
  - [x] Edge items of the graph tools carry `enrichment_source` and `external_id` when the edge has them; `Citation` exposes `source` (`Discogs`, `TMDB`, `MusicBrainz`) for enrichment edges and null otherwise.
  - [x] `AgentPrompt` states that edges with `origin` enrichment come from an external database and must be named as such; the prompt test checks the sentence and still finds no permission rules.
  - [x] Scripted agent test: a question answered from a `RELEASED` enrichment edge returns a citation with origin enrichment and source Discogs; the `FallbackPipeline` keeps the same fields.
- **Files:** `app/Querying/ToolResult.php`, `app/Querying/Citation.php`, `app/Querying/CitationLedger.php`, `app/Querying/AgentPrompt.php`, `app/Querying/Tools/GetNeighbors.php`, `app/Querying/Tools/CommonNeighbors.php`, `app/Querying/Tools/ShortestPath.php`, `tests/Feature/Querying/EnrichmentCitationTest.php`

### Phase 13: Common-neighbour suggestions
- **Goal:** "you might both like" suggestions computed per realm and shown only when every underlying edge is visible to the viewer.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 3
- **PRD criteria:** #10
- **Specs:**
  - [x] Migration `2026_12_06_900200_create_discovery_suggestions_table.php` (realm-scoped: for person, via person, item node, score, basis edge ids JSON, computed_at) and `DiscoverySuggestion` model.
  - [x] Fixture: Alex and Sam both like series 1 to 3, Alex also likes series 4: `compute()` stores one suggestion of series 4 for Sam via Alex with score 3 and seven basis edges; with only 2 shared series there is none.
  - [x] Items the target already has any taste edge to (or `DISLIKES`) are not suggested; enrichment edges, closed, withdrawn and cross-realm edges are not counted; at most 5 suggestions per person, highest score first.
  - [x] `VisibleDiscovery::suggestions(user, realm)` shows the suggestion to a member who sees all seven edges, hides it from a reader when one basis edge comes from another member's private note or is hidden for them, and from everyone once a basis note is withdrawn (without recomputing).
  - [x] A user without access to the realm gets nothing; recomputing replaces the realm's rows and leaves other realms alone.
- **Files:** `database/migrations/2026_12_06_900200_create_discovery_suggestions_table.php`, `app/Models/DiscoverySuggestion.php`, `app/Discovery/CommonNeighbourSuggestions.php`, `app/Discovery/VisibleDiscovery.php`, `tests/Feature/Discovery/CommonNeighbourSuggestionsTest.php`, `tests/Feature/Discovery/VisibleSuggestionsTest.php`, `tests/Fixtures/discovery/`

### Phase 14: Interest clusters
- **Goal:** clusters of people and their shared interests per realm, in plain Cypher plus own code, after a recorded GDS licence check.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 3
- **PRD criteria:** #11, constraints (no graph framework, GDS ADR)
- **Specs:**
  - [x] Migration `2026_12_06_900300_create_interest_clusters_table.php` (realm-scoped: members JSON, interests JSON, basis edge ids JSON, computed_at) and `InterestCluster` model.
  - [x] Fixture with two separated groups (three people around making music and records, three around films and series, no shared interest across): `InterestClusters::compute()` returns two clusters, each with its three members and its shared interests (items linked to at least 2 members).
  - [x] The result is deterministic (same input, same clusters and order); a person with no shared interest is in no cluster; a group of one is dropped; enrichment, closed and withdrawn edges are not used.
  - [x] `VisibleDiscovery::clusters(user, realm)` shows only members and interests whose basis edges the viewer may see, and drops a cluster below 2 members or 0 interests (role-matrix test with one private-note edge).
  - [x] ADR-027 records the GDS licence check (licence of the GDS version matching the Neo4j image, its terms for Community edition, link and date) and decides not to add the plugin now: label propagation in own code over a Cypher projection.
- **Files:** `database/migrations/2026_12_06_900300_create_interest_clusters_table.php`, `app/Models/InterestCluster.php`, `app/Discovery/InterestClusters.php`, `app/Discovery/LabelPropagation.php`, `app/Discovery/VisibleClusters.php`, `tests/Feature/Discovery/InterestClustersTest.php`, `tests/Unit/Discovery/LabelPropagationTest.php`, `tests/Feature/Discovery/VisibleClustersTest.php`, `tests/Fixtures/discovery/clusters/`, `docs/anvil/adrs/ADR-027-interest-clusters-in-plain-cypher-without-gds.md`, `docs/anvil/adrs/README.md`

### Phase 15: Discovery command and schedule
- **Goal:** suggestions and clusters are recomputed nightly and on demand.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** Phase 10, 13, 14
- **PRD criteria:** #10, #11
- **Specs:**
  - [x] `ithildin:discover {--realm=}` computes suggestions and clusters per realm and replaces the realm's rows in one transaction; a failure in one realm leaves its old rows and the other realms run.
  - [x] `routes/console.php` schedules it daily at 04:00 (schedule test lists the event).
  - [x] `make discover` (`REALM=3`) runs it; CLAUDE.md gains the row; `docs/operations/enrichment-and-discovery.md` gains the discovery section.
- **Files:** `app/Console/Commands/DiscoverCommand.php`, `app/Discovery/Discovery.php`, `routes/console.php`, `Makefile`, `CLAUDE.md`, `docs/operations/enrichment-and-discovery.md`, `tests/Feature/Discovery/DiscoverCommandTest.php`

### Phase 16: Eval for enrichment and discovery
- **Goal:** the Eval realm is enriched from recorded responses without network, and the report shows that every question type has run.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** Phase 10, 12
- **PRD criteria:** #12
- **Specs:**
  - [x] `evals/fixtures/enrichment/` holds recorded Discogs responses for the releases in `discogs.csv` (with the Warp, Ninja Tune and Blue Note labels of q09 and q15) and TMDB responses for the films of q07; `facts.json` gives those films `tmdb` ids.
  - [x] `EvalGraphFixtures` seeds `EnrichmentCache` from the recordings and enriches the Eval realm's works through `Enricher` in cache-only mode; `Http::preventStrayRequests()` proves nothing is sent, also with enrichment switched off globally; a second load adds nothing.
  - [x] After loading, the graph answers q09's expectation by Cypher: the owned Warp records share one `Organization` node.
  - [x] `EvalReport::typeCoverage()` lists per question type the number of recorded answers over all runs and names types without any; `ithildin:eval-report` prints it. Test: a scripted run over all 30 questions leaves no type uncovered.
  - [x] `docs/operations/models-and-eval.md` describes the recorded enrichment and type coverage.
- **Files:** `evals/fixtures/enrichment/`, `evals/fixtures/graph/facts.json`, `app/Eval/EvalGraphFixtures.php`, `app/Eval/EvalReport.php`, `app/Console/Commands/EvalReportCommand.php`, `tests/Feature/Eval/EvalEnrichmentFixtureTest.php`, `tests/Feature/Eval/EvalTypeCoverageTest.php`, `docs/operations/models-and-eval.md`

### Phase 17: Enrichment panel and calls on Admin-Models
- **Goal:** global admins switch enrichment and sources, manage keys and see what goes out and every request, on the Admin-Models screen.
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** Phase 4, 5
- **PRD criteria:** #6, #13 (screens)
- **Specs:**
  - [x] Routes `admin/enrichment/settings` (update global switch, update source, remove key), global admins only (realm admin gets 403).
  - [x] The Enrichment panel (design Admin-Models) shows "Only titles and external IDs go out. Never notes or personal facts.", the global switch, per source a checkbox with its description, the key field empty with "Key saved, ends in ••••abcd" and a remove-key checkbox (MusicBrainz shows the contact instead), and the `WhatGoesOut` text. Test: the page never contains a full key; enabling Discogs without a key shows the refusal.
  - [x] Recent calls merge the last 50 of `model_calls` and `enrichment_calls` by time; enrichment rows show role "Enrichment", the source as provider, the operation as model (for example "Release lookup"), duration and failure.
- **Files:** `app/Http/Controllers/Admin/EnrichmentSettingsController.php`, `app/Http/Controllers/Admin/ModelSettingsController.php`, `routes/web.php`, `resources/views/admin/models/`, `resources/scss/_admin.scss`, `tests/Feature/Admin/EnrichmentPanelTest.php`

### Phase 18: Enrichment status screen and the source on Ask
- **Goal:** admins see and act on enrichment per entity; Ask names the source of enrichment facts.
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** Phase 11, 12, 17
- **PRD criteria:** #5, #7 (failed mark visible)
- **Specs:**
  - [x] Routes under `admin/enrichment` (index for the active realm, retry, remove with a confirmation page, re-enrich), for realm admins of that realm and global admins; others get 403.
  - [x] NavigationComposer adds "Enrichment" to the `admin` group for realm admins and global admins; contributors and readers do not see it.
  - [x] The page uses `<x-page>`: counts per status, a list (entity name, source, external id, status, reason, when) with failed rows marked "Enrichment failed", actions per status, and `<x-empty>` when nothing was enriched.
  - [x] Ask answer citations from enrichment show "from Discogs" (TMDB, MusicBrainz) next to the enrichment mark. Test with a scripted agent answer.
- **Files:** `app/Http/Controllers/Admin/EnrichmentController.php`, `routes/web.php`, `app/View/Composers/NavigationComposer.php`, `resources/views/admin/enrichment/`, `resources/views/ask/`, `resources/scss/_admin.scss`, `tests/Feature/Admin/EnrichmentScreenTest.php`, `tests/Feature/Ask/EnrichmentSourceTest.php`

### Phase 19: Hidden connections and the Discovery page
- **Goal:** members see their visible suggestions and clusters on Home and on a page per realm.
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** Phase 15, 18
- **PRD criteria:** #10, #11 (screens)
- **Specs:**
  - [x] Home's aside gains "Hidden connections" (design Desktop-Home): up to three visible suggestions ("Sam might like Severance: Alex, who shares 3 series with Sam, likes it") and clusters ("A cluster of 3 people around making music"), with "Found overnight" or the computed date and a link to the Discovery page; hidden when there is nothing to show.
  - [x] `GET /discovery` (`discovery`, auth, active realm) lists every visible cluster with members and shared interests and every visible suggestion, with `<x-empty>` when the job has not run; people link to their person page.
  - [x] Test: a reader who may not see one basis edge does not see that suggestion on Home or the page; a user without the realm sees nothing.
- **Files:** `app/Http/Controllers/DiscoveryController.php`, `app/Http/Controllers/HomeController.php`, `routes/web.php`, `resources/views/home.blade.php`, `resources/views/home/`, `resources/views/discovery/`, `resources/scss/_discovery.scss`, `resources/scss/app.scss`, `tests/Feature/Discovery/DiscoveryScreensTest.php`

## Parallelization

**Strategy:** Parallel waves
**Execution method:** Subagents
**Ralph mode:** true

- Wave 1: Phases 1, 2 and 4. Ontology config and the briefing (the only ADR of the wave), the graph write path (`Provenance`, `GraphWriter`, `GraphRebuilder`), and enrichment settings (`config/ithildin.php`, the only migration) touch disjoint files.
- Wave 2: Phases 3 and 5. `PermissionFilter` (the only ADR) and the outbound gateway (`app/Enrichment/` gateway files, its own migration).
- Wave 3: Phases 6, 13 and 14. Discogs client (`DiscogsNames`, own fixture folder), suggestions and clusters (own `app/Discovery/` files and own migrations); only Phase 14 writes an ADR.
- Wave 4: Phases 7 and 8. Two client files with own fixture folders (they depend on Phase 6's interface).
- Wave 5: Phase 9 (migration, `EntityMatcher`, `AppServiceProvider`, ADR).
- Wave 6: Phases 10, 11 and 12. Job and trigger (`compose.yaml`, `Makefile`, `CLAUDE.md`, operations doc), `GraphRebuilder` and removal, and `app/Querying/`; no ADR, no migration, no shared file.
- Wave 7: Phases 15, 16 and 17. Discovery command (`routes/console.php`, `Makefile`, `CLAUDE.md`, operations doc), the eval (`app/Eval/`, `evals/`, `models-and-eval.md`) and the Enrichment panel (the only phase of the wave with `routes/web.php`, Admin-Models views and `_admin.scss`).
- Wave 8: Phase 18 (routes, navigation, Ask view).
- Wave 9: Phase 19 (routes, Home).

Migrations get distinct, ascending prefixes in build order: `2026_12_06_900000` (Phase 4), `900100` (Phase 5), `900200` (Phase 13), `900300` (Phase 14), `900400` (Phase 9). Phases that share `routes/web.php`, `NavigationComposer`, `config/ithildin.php`, `GraphWriter`, `GraphRebuilder`, `AppServiceProvider`, `Makefile`, `CLAUDE.md` or the ADR index never share a wave.

## Review

**Review strategy:** per-phase

The outbound gateway and source clients are the privacy boundary, the enrichment visibility rule and the discovery filter are permission boundaries, and the provenance, rebuild and removal phases change the single write path; wave 1 to 2 contracts (provenance, event, gateway) are built on by every later phase, so mistakes compound.

## Out of Scope

- Live account syncs (Spotify, Letterboxd, Trakt, the Discogs collection API) and any source other than Discogs, TMDB and MusicBrainz.
- Enrichment deeper than one hop, enriching entities enrichment added, and enriching Artists from Discogs or TMDB (filmographies and discographies would flood the graph).
- Lookups by title search; only entities with an external id are enriched.
- Updating existing nodes from enrichment (no properties or external ids added to a matched node).
- The Neo4j Graph Data Science plugin; a seventh agent tool for discovery results.
- Per-source bulk removal of enrichment (per entity only; switching a source off stops new requests and keeps existing facts).
- The VRAM bar and other Admin-Models parts that PLAN-008 left out.

## Open Questions

Settled at planning (defaults chosen; change them before the build if you disagree):

- The ontology gets `Organization.external_ids` and a new core type `RELEASED` (Organization to Work), because PRD #2 and #4 need a label node matched on its Discogs id and the core ontology has no label relationship. Approving this plan approves that ontology change (ADR-025).
- Enrichment sends only external ids, never titles: every lookup in scope is by id, which is stricter than "titles and external IDs".
- Enrichment edges have no note, so their visibility follows the enriched entity (ADR-026) instead of a stored `visibility`; this changes the one permission filter and is reviewed as a security boundary.
- Enrichment results are stored per entity in `enrichments` and replayed by `GraphRebuilder` like import rows (ADR-028); the rebuild never calls an API.
- Enrichment is off by default, globally and per source. MusicBrainz needs a contact in the user agent (`ENRICHMENT_CONTACT`), which is shown under "what goes out" because it leaves the machine.
- Removal is per entity, by realm admins and global admins; a removed enrichment is not re-queued until someone re-enriches it.
- Discovery results are not exposed to the agent as a new tool (the six tools stay); Discovery eval questions run through the existing tools and are expected to score low until a later plan decides otherwise.

Still open:

- Rate limits per source (Discogs 60 per minute authenticated, TMDB, MusicBrainz 1 per second) and API terms must be checked against the current documentation when Phase 4 is built; the config holds conservative defaults.
- The recorded eval responses (Phase 16) must be captured once from the real APIs with a key or written by hand from the documented formats; the builder records which in the decisions table.
- Whether a label matched by name only (no Discogs id) should get the id added later through a reviewed step; out of scope here, possibly a backlog item.

## Decisions during execution

| # | Phase | Question | Decision | Why; rejected alternative | Class | By | ADR |
|---|-------|----------|----------|---------------------------|-------|----|-----|
| 1 | Planning | Open questions at planning | Defaults in Open Questions accepted on the user's behalf (back-to-back run): RELEASED type and Organization.external_ids (ADR-025), ids only, enrichment edge visibility follows the entity (ADR-026), no GDS (ADR-027), stored enrichments replayed on rebuild (ADR-028), off by default | User asked to plan and build PRD-008 back-to-back without questions | planning | Orchestrator | ADR-025..028 |
| 2 | 1 | OntologyTest relationship count 19 -> 20 | updated the existing assertion | RELEASED adds one type | detail | Builder | |
| 3 | 2 | Type of enrichmentId | int (the enrichments row id), parameters appended after realmLinkId as named, nullable constructor args | matches importRowId; all callers use named args, so nothing else changes | detail | Builder | |
| 4 | 2 | Incomplete enrichment reference | enrichmentId without source, external id or enriched node is refused, and those three details without an enrichmentId are refused too | keeps provenance unambiguous; a blank string counts as missing | detail | Builder | |
| 5 | 2 | Provenance::isEnrichment() | new public helper next to isNoteSourced() | GraphWriter and later phases (filter, removal) need the check | detail | Builder | |
| 6 | 2 | Visibility on enrichment provenance | stays a required constructor argument; tests pass Shared | the plan gives enrichment no visibility of its own (ADR-026, Phase 3 filters on origin); Phase 9 should pass Shared and Phase 3 must ignore the stored visibility for origin enrichment edges | detail | Builder | |
| 7 | 2 | created_by_enrichment on merges | added to the properties a NodeMergeChange never copies onto the survivor (next to created_by_batch) | otherwise merging an enrichment-created duplicate into a user node would mark the survivor as enrichment-created, blocking its enrichment and exposing it to removal sweeps | detail | Builder | |
| 8 | 2 | skipWhenMissing check | resolved through NodeRedirects, must exist in the write's realm and not be a Note; checked before any validation, so a skipped write is never refused | an enrichment whose entity was merged is written under the survivor, and a missing or other-realm entity is dropped quietly | detail | Builder | |
| 9 | 2 | EntitiesWritten grouping | one event per (realm, author) pair, node ids in first-touched order, survivor ids after redirects, skipped writes left out | spec says per realm with the author; a single writeAll with two authors in one realm would otherwise lose one author. In practice every caller writes for one author | detail | Builder | |
| 10 | 2 | EntitiesWritten for note-sourced writes | node ids are the touched entity nodes only; the Note node itself is not included | the listener only cares about Work/Artist entities | detail | Builder | |
| 11 | 2 | writeAll replay flag | new named parameter `replay: false`; only GraphRebuilder passes true. GraphAmendments' own replay flags on changes are unrelated and untouched | minimal surface | detail | Builder | |
| 12 | 4 | Shape of the per-source rate config | `ithildin.enrichment.rate.{discogs/tmdb/musicbrainz}` = `['attempts' => n, 'seconds' => s]` (55/60, 40/10, 1/1) | plan says "per source `rate`" without a shape; one map keyed by the enum value is what Phase 5's RateLimiter can read directly | detail | Builder | |
| 13 | 4 | Rate limit values | kept the plan's defaults | each is at or below the published limit (Discogs 60/min authenticated, TMDB roughly 50/s, MusicBrainz 1/s); no live documentation check was possible in the lane, so the stricter plan values stand | detail | Builder | |
| 14 | 4 | User agent version | `user_agent` = fixed `Ithildin/0.1` in config | the app has no version constant or tag yet; bump with releases | detail | Builder | |
| 15 | 4 | Where the user agent is built | `EnrichmentSettings::userAgent()` returns `Ithildin/0.1 ( contact )`, or without the parentheses when no contact | one place for WhatGoesOut and the Phase 5 SourceGateway; MusicBrainz's documented "App/version ( contact )" format | detail | Builder | |
| 16 | 4 | Refusal exception | new `App\Enrichment\EnrichmentSourceUnusable` (RuntimeException) with `missingKey()`/`missingContact()`; messages "Discogs needs a key before it can be enabled." and "MusicBrainz needs a contact in ENRICHMENT_CONTACT before it can be enabled." | "clear message" needs a typed refusal the Phase 17 controller can catch; new file in the planned `app/Enrichment/` directory | detail | Builder | |
| 17 | 4 | Contact requirement | enum `needsContact()` (MusicBrainz only), `isActive()` also false when the contact is later removed from the env | "usable" in the spec covers both key and contact | detail | Builder | |
| 18 | 4 | setKey trims the key and ignores null/blank | blank keeps, as in ProviderAdministration |  | detail | Builder | |
| 19 | 4 | `EnrichmentSourceRecord` casts `source` to the enum, `enabled` boolean, `api_key` encrypted and hidden, `hasKey()` and `maskedKey()` | `maskedKey()` duplicates `ModelProvider::maskedKey()` (6 lines); extracting a shared trait would touch `app/Models/ModelProvider.php`, outside this phase's files; candidate cleanup for a later phase |  | detail | Builder | |
| 20 | 4 | EnrichmentSettings reads (`isEnabled`, `isActive`, `record`, `userAgent`) need no actor | they are used by jobs and the gateway, which have no user |  | detail | Builder | |
| 21 | 4 | WhatGoesOut wording | "Requests to {host}: {shapes}. User agent: {ua}. Your {Source} key goes in the Authorization header. Never note text, names of people or other facts." (key sentence only for Discogs and TMDB; the key itself is never shown); MusicBrainz lists recording, release (two inc variants) and artist shapes | the key header leaves the machine, so it belongs in the notice | detail | Builder | |
| 90 | 9 | Merge of a user node into an enrichment-created node | The survivor loses `created_by_enrichment` so it can be enriched | user-backed entity must not be treated as depth 2; keeping the flag rejected | review | Oracle | none |
| 91 | 10 | EntitiesWritten may name a node a later merge deleted | The listener resolves ids through node redirects before queueing | harmless otherwise but would queue a ghost; fixing in the writer rejected | review | Oracle | none |
| 92 | 3 | Which edges count as the enriched entity's basis | every edge of the `enriched_node_id` node (either direction, MENTIONED_IN included) whose origin is not `enrichment`, under the same role rule and validity as the asked edge | MENTIONED_IN carries the note's visibility, author and valid_from, so it is a correct witness; requiring a typed fact edge would add a special case | detail | Builder | |
| 93 | 3 | Realm match of the enriched node | the EXISTS matches `{id: enriched_node_id, realm_id: $permission_realm_id}` | an enriched id can never pick up a same-id node of another realm | detail | Builder | |
| 94 | 3 | Stored `visibility`/`author_id` on enrichment edges | ignored entirely for origin enrichment (follows decision 6); tests run with stored Private by a stranger and stored Shared to prove neither leaks nor hides | the rule must not depend on what Phase 9 happens to store | detail | Builder | |
| 95 | 3 | `hidden_for` on enrichment edges | still honoured (non-admins do not see an enrichment edge hidden for someone else) | keeps the hide-a-fact amendment working uniformly; realm-and-global-admin bypass unchanged | detail | Builder | |
| 96 | 3 | Edges without an `origin` property (note chunks, older edges) | treated as non-enrichment through `coalesce(origin, '') <> 'enrichment'` | chunks and pre-provenance data keep today's rule exactly | detail | Builder | |
| 97 | 3 | Refactor in PermissionFilter | extracted `realmCondition()` (realm, withdrawn, cross-realm, hidden_for) and `seesEverything()` from `roleCondition()`; added `enrichmentCondition()` and constant `ENRICHMENT` | shared by the note rule and the enrichment rule, no behaviour change for existing roles | detail | Builder | |
| 98 | 3 | Withdrawal simulated in the test | sets `withdrawn_at` on the note's graph edges (as the existing WithdrawnNotesTest does for chunks) | the filter reads `withdrawn_at` on edges; a real undo that removes the edges hides the enrichment the same way (no basis edge left) | detail | Builder | |
| 99 | 3 | Test noise | `neo4j-test` is shared between lanes and every test wipes it, so runs while another lane's test container is up fail at random; the final broad run (Permissions, Querying, Graph, Notes, Ask, Eval: 839 passed) ran with no other test container up, sampled every 10 s | for the orchestrator's interpretation of lane runs | detail | Builder | |
| 100 | 5 | Gateway signature | `get(Realm $realm, EnrichmentSource $source, string $operation, string $pathTemplate, string $externalId, array $query = []): array` returns the decoded JSON (object or list) | the plan's parameter list with the enum for the source; clients (Phases 6 to 8) check required keys themselves and throw `SourceResponseInvalid` | detail | Builder | |
| 101 | 5 | Query whitelist | lives as a constant in `SourceGateway`: Discogs none; TMDB `append_to_response=credits`; MusicBrainz `inc` in {`artist-credits+labels+genres`, `artist-credits+releases+genres`, `labels`, `genres`} and `fmt=json`; a value outside the list is refused like an unknown key | "fixed values per source"; matches the request shapes in WhatGoesOut. Phases 6 to 8 must use exactly these values (or extend the whitelist and WhatGoesOut together) | detail | Builder | |
| 102 | 5 | Query encoding | whitelisted values are appended literally (`inc=artist-credits+labels+genres`), not through http_build_query | MusicBrainz expects `+` as separator; `%2B` would be a literal plus. Safe because only fixed whitelisted values get there | detail | Builder | |
| 103 | 5 | Path template rule | must start with `/`, contain exactly one `{id}`, only `[A-Za-z0-9_-]` in segments, no `..`, no `?`, no other placeholder, no absolute URL | "anything but the {id} placeholder"; keeps the host fixed to `EnrichmentSource::host()` and https | detail | Builder | |
| 104 | 5 | External id encoding | `rawurlencode`, so a `/`, `?` or `&` in an id cannot change the path or add a query | TMDB ids stored as `movie/550` must be stripped to `550` by the client before calling | detail | Builder | |
| 105 | 5 | Auth header and base url | built in `SourceGateway` (`Discogs token=…`, `Bearer …`, none for MusicBrainz; `https://{host}`), not on the enum | `EnrichmentSource.php` is a Phase 4 file, outside this phase's Files | detail | Builder | |
| 106 | 5 | Order inside get() | validate template and query, then (normal mode) `isActive` check, then cache, then local budget, then request | "switched off means nothing goes out": an inactive source also does not serve its cached answers in normal mode; cache-only mode skips the settings entirely | detail | Builder | |
| 107 | 5 | Cache-only mode | `SourceGateway::cacheOnly()` returns a copy (the shared instance keeps sending); a miss throws `SourceInactive` with a "no recorded answer" message | no config key or container binding needed; Phase 16 can bind `app()->instance(SourceGateway::class, app(SourceGateway::class)->cacheOnly())` and seed answers with `EnrichmentCache::put($source, $gateway->url(...), $answer)`. `url()` is public for that reason. SourceInactive fits "nothing may leave the machine", so the job maps it to `skipped` | detail | Builder | |
| 108 | 5 | Cache | `EnrichmentCache` over the default cache store, key `enrichment:{source}:sha256(url)`, TTL `cache_days`; failures are never cached | shared across realms as planned | detail | Builder | |
| 109 | 5 | Local rate limiter | Laravel `Illuminate\Cache\RateLimiter`, key `enrichment-rate:{source}`, attempts and seconds from `ithildin.enrichment.rate.{source}`; only sent requests spend budget (cache hits do not); wait is at least 1 second | plan's "RateLimiter per source" | detail | Builder | |
| 110 | 5 | Exceptions | all extend a new abstract `App\Enrichment\Exceptions\SourceFailure` (RuntimeException); `SourceRateLimited` has `public readonly ?int $retryAfter` | Phase 10 can catch the base; `retryAfter` null for a 429 without (or with an unreadable) `Retry-After`, so the job uses the backoff | detail | Builder | |
| 111 | 5 | Retry-After | parsed as seconds or as an HTTP date (seconds from now, minimum 0); anything else gives null | RFC 9110 allows both | detail | Builder | |
| 112 | 5 | Other non-2xx statuses (400, 405, …) | `SourceResponseInvalid` (no retry) | not a timeout or server error and not about the key; treated as an unusable answer | detail | Builder | |
| 113 | 5 | Status code in the log | null for timeouts and connection errors; otherwise the HTTP status, also on failures / |  | detail | Builder | |
| 114 | 5 | Error messages | name the source and status only (connection errors include Laravel's message, which holds the URL with the id but never the key) | the key is only in the Authorization header; a test asserts no logged message contains it | detail | Builder | |
| 115 | 5 | Privacy test fixture | Neo4j nodes and a private Postgres note created in the test (Person "Mara Velden" with alias, Work "Juno-60 Sessions" with Discogs, TMDB and MusicBrainz ids, private WANTS and MADE facts), every external id looked up with every request shape the clients will use (8 requests); MusicBrainz budget raised in that test | the test is about payloads, not limits | detail | Builder | |
| 116 | 5 | Architecture test scope | a file under `app/` that uses Laravel's HTTP client, Guzzle, curl or file_get_contents on a URL and names a source host or `EnrichmentSource` must be `SourceGateway.php`; a second test asserts the detector matches the gateway itself | a check on host literals alone would be vacuous, since the gateway takes hosts from the enum. `WhatGoesOut.php` names the hosts in display text only and sends nothing, so it passes | detail | Builder | |
| 117 | 5 | Code style | did not apply Pint's `) {}` empty-body rewrite | 129 files in `app/` use the multi-line empty constructor body; only 7 use `) {}` | detail | Builder | |
| 118 | 5 | Follow-ups for later phases | `WhatGoesOut` (Phase 4) repeats the request shapes that the gateway whitelist allows; keep both in step when a client changes a shape / |  | detail | Builder | |
| 119 | 6 | Direction encoding | RelatedEntity::direction is 'in' (edge from related entity to enriched node: MADE, RELEASED) or 'out' (HAS_GENRE), constants FROM_RELATED and TO_RELATED | the filter and writer in Phase 9 need to know which way the edge runs | detail | Builder | |
| 120 | 6 | Dropped shape | SourceResult::dropped is list<string> of reasons; client drops items without id or name (and extra artists without a role); ontology drops are the filter's job | the plan leaves the shape open | detail | Builder | |
| 121 | 6 | Role to type | "Produced By" becomes PRODUCED_BY (upper-case, non-alphanumerics to underscore) | the plan names PRODUCED as an example; the filter drops any such type anyway | detail | Builder | |
| 122 | 6 | Genre dedup | genres and styles merged with array_unique, Genre has no external ids | matches the plan | detail | Builder | |
| 123 | 6 | Extra and main artists share RelatedEntity label Artist with the Discogs id; Phase 9 resolves by that id |  |  | detail | Builder | |
| 124 | 6 | DiscogsNames::clean now delegates to the new stripNumber(); behaviour unchanged |  |  | detail | Builder | |
| 125 | 6 | Gateway cache and rate limit are used as is; no new query keys |  |  | detail | Builder | |
| 126 | 13 | Unique key of discovery_suggestions | (realm_id, for_person_id, item_node_id) | one suggestion per person and item; when several via people suggest the same item the highest score wins, ties by via person id | detail | Builder | |
| 127 | 13 | compute() contract | `CommonNeighbourSuggestions::compute(Realm): Collection<DiscoverySuggestion>` deletes the realm's rows and inserts the new ones in one DB::transaction and returns them; Phase 15 can wrap it in its own transaction (Laravel nests as savepoints) | spec "recomputing replaces the realm's rows" | detail | Builder | |
| 128 | 13 | Ordering and limit | per person: score desc, then item id, then via id; take 5 | deterministic ties | detail | Builder | |
| 129 | 13 | Which edges count | realm_id of the realm, origin = 'user', withdrawn_at IS NULL, linked_realm_id IS NULL, valid now (Validity::now()); applies to shared edges, the liked edge and the target's existing edges | plan's "open, non-withdrawn, non-cross-realm edges of origin user"; hidden_for is not considered at compute time, VisibleDiscovery handles it per viewer | detail | Builder | |
| 130 | 13 | Target's existing edge check | only counted edges exclude an item (a closed or withdrawn LIKES/DISLIKES of the target does not block the suggestion) | consistent with the count rule; a closed taste is no longer a taste | detail | Builder | |
| 131 | 13 | Score | number of distinct shared neighbour items (Work, Artist, Genre via LIKES, WATCHED, LISTENS_TO, OWNS); basis edges are every counted edge of both people to those items plus every LIKES edge of the via person to the item | the fixture's seven edges; two parallel edges to one item both enter the basis, so the suggestion needs both visible | detail | Builder | |
| 132 | 13 | Suggested items | only items the via person LIKES (Work, Artist or Genre), not WATCHED/OWNS/LISTENS_TO | plan wording "every item A LIKES" | detail | Builder | |
| 133 | 13 | VisibleDiscovery::suggestions | returns Collection<DiscoverySuggestion> of the realm sorted by for person, score desc, item; empty without realm access (RealmAccess::allows); one Cypher read `MATCH ()-[r:LIKES/WATCHED/LISTENS_TO/OWNS]->() WHERE r.id IN $ids AND <PermissionFilter::cypher(user, realm, 'r')>` | uses the per-type r.id indexes; no names are resolved yet, Phase 19 can add them | detail | Builder | |
| 134 | 13 | CommonNeighbourSuggestions::TASTE_TYPES | public constant shared with VisibleDiscovery | DRY between compute and the visibility read | detail | Builder | |
| 135 | 13 | Fixtures | `tests/Fixtures/discovery/suggestions.php` (helpers written through GraphWriter from a note, a prefix parameter keeps node ids apart across realms), directly in tests/Fixtures/discovery/ per the orchestrator note (clusters/ belongs to Phase 14) |  | detail | Builder | |
| 136 | 13 | Phase 14 split | `VisibleDiscovery` holds only suggestions(); the plan's Phase 14 Files list `VisibleClusters.php` for clusters, so the Technical Design's `VisibleDiscovery::clusters` lives there | file ownership per phase | detail | Builder | |
| 137 | 13 | Pint | did not apply phpdoc_align, single_line_empty_body or new_with_parentheses rewrites; fixed only the fully qualified class name in a test | same as decision 117, the codebase does not use those styles | detail | Builder | |
| 138 | 13 | Red phase | the tests of specs 3 and 5 passed on first run, because the query written in the spec 2 cycle already held those rules | reported for honesty; each was checked to assert the behaviour (dataset per excluded edge kind) | detail | Builder | |
| 139 | 13 | Test noise | neo4j-test is shared between lanes; runs overlapping another lane's test container failed at random (wiped graph, Neo4jException); final runs were started with no other test container up: Discovery filter 27 passed, VisibleSuggestionsTest 8 passed |  | detail | Builder | |
| 140 | 14 | Where the visible clusters live | `App\Discovery\VisibleClusters::clusters(User, Realm): list<VisibleCluster>` (new readonly `VisibleCluster`: id, members, interests, computedAt) | the phase's Files list VisibleClusters.php while VisibleDiscovery.php belongs to Phase 13; Phase 13/15/19 can make `VisibleDiscovery::clusters()` delegate to it | detail | Builder | |
| 141 | 14 | Stored shapes | members `[{id, name}]`, interests `[{id, label, name}]`, basis_edge_ids sorted list of edge ids; members and interests sorted by id | the visible read looks up each basis edge's ends in Neo4j, so no per-edge mapping is stored | detail | Builder | |
| 142 | 14 | compute() stores | `compute(Realm)` replaces the realm's `interest_clusters` rows in one transaction and returns the created models, largest cluster first | Phase 15's command only has to call it per realm | detail | Builder | |
| 143 | 14 | Cluster order | by member count descending, then by smallest member id; read back ordered by row id | deterministic, no extra position column | detail | Builder | |
| 144 | 14 | Label propagation | asynchronous passes in ascending node id order, ties to the smallest label, cap 20 passes (constructor arg), repeated pairs add up, weight <= 0 and self loops ignored | deterministic regardless of edge order | detail | Builder | |
| 145 | 14 | Projection | Cypher returns person pairs (a.id < b.id) with weight count(DISTINCT item); interest edges = LIKES/WATCHED/LISTENS_TO/OWNS into Work/Artist/Genre plus DOES into Activity; r.origin = 'user', withdrawn_at null, linked_realm_id null, valid now (Validity::at), item and people in the realm | plan's rule; DISLIKES and PLAYS not counted | detail | Builder | |
| 146 | 14 | Visible trimming | an interest stays when visible basis edges link it to >= 2 members; a member stays when a visible edge links them to a kept interest; one pass is a fixpoint | spec's "members and interests whose basis edges the viewer may see" | detail | Builder | |
| 147 | 14 | Non-member | returns [] before any query (RealmAccess::allows) | the filter would also return (false) | detail | Builder | |
| 148 | 14 | Test helpers | shared fixture helpers in tests/Fixtures/discovery/clusters/scene.php (require_once from both feature tests), fixture two-groups.json | Pest helpers are global functions and would collide if defined in both test files; orchestrator asked to keep fixtures inside clusters/ | detail | Builder | |
| 149 | 14 | Pint | did not apply Pint's single_line_empty_body, not_operator_with_successor_space, phpdoc_align | same as decision 117: the project's style differs from Pint's defaults | detail | Builder | |
| 150 | 14 | Test noise | the shared neo4j-test gave DeadlockDetected and wiped data mid-test while other lanes ran; final runs (Discovery filter: 28 passed; SchemaRealmColumnTest: 6 passed) landed in quiet windows through a retry loop | same as decision 99 | detail | Builder | |
| 151 | 17 | Remove key route | one PATCH sources/{source} handles api_key, remove_key checkbox and enabled instead of a separate DELETE route | the design uses a remove-key checkbox in the same form | detail | Builder | |
| 152 | 17 | Operation label | ucfirst(operation).' lookup' ("release" gives "Release lookup") | the gateway logs plain operation strings | detail | Builder | |
| 153 | 17 | Merge logic | private recentCalls() in ModelSettingsController building display rows | small presentation merge, no separate class | detail | Builder | |
| 154 | 17 | Panel only on the Defaults scope | enrichment is global, not per realm | avoids repeating it on each realm tab | detail | Builder | |
| 155 | 17 | Test note | AdminLayoutTest (not in my files) fails intermittently with Neo4j DeadlockDetected on the shared neo4j-test while other lanes run; a different test each run, passes alone sometimes |  | detail | Builder | |
| 156 | 7 | Kind of series creators | "creator" | plan only names kinds director and actor; creator parallels director | detail | Builder | |
| 157 | 7 | Id validation | regex ^(movie/tv)/digits$ (D modifier) in the client, id stripped to digits before the gateway | decision 104 and the wave 3 live decision (digits only) | detail | Builder | |
| 158 | 7 | Items without an integer id or name | dropped with a reason, not thrown | same as DiscogsClient | detail | Builder | |
| 159 | 7 | Genres | deduplicated by name | same as Discogs | detail | Builder | |
| 160 | 7 | Gateway operation label | "movie" or "tv" | plain operation string for the call log | detail | Builder | |
| 161 | 8 | Release id from a recording is also UUID-checked | skipped silently if not UUID | defensive, no request with a bad id | detail | Builder | |
| 162 | 8 | Test raises the musicbrainz rate budget | the recording lookup makes two requests and the default 1/s budget would block the second | tests only; note for Phase 10: a real recording lookup spends two budget hits and may be released by SourceRateLimited between them (cache keeps the first answer, so the retry is cheap) | detail | Builder | |
| 163 | 9 | enrichments columns | written_at is timestamp(6), requested_by and removed_by nullable FKs to users (nullOnDelete), index (realm_id, status), status default queued, attempts default 0 | microsecond written_at keeps valid_from identical between live write and replay; jobs and the command may have no user | detail | Builder | |
| 164 | 9 | Enrichment model casts | source to EnrichmentSource, status to EnrichmentStatus, result/dropped array, written_at/removed_at immutable_datetime | matches neighbouring models | detail | Builder | |
| 165 | 9 | Filter API | `filter(EnrichmentSource, externalId, enrichedLabel, SourceResult): SourceResult` returning kept entities with canonical types and dropped = client reasons + filter reasons (list<string>) | reuses SourceResult instead of a new value class (decision 120 shape) | detail | Builder | |
| 166 | 9 | Filter on an enriched Person | every related entity is dropped ("nothing about a Person") | write path refuses it anyway; dropping keeps it logged | detail | Builder | |
| 167 | 9 | Unsupported entity / switched-off source | Enricher skips with reason `unsupported` (client->supports false) or `inactive` (EnrichmentSettings::isActive false) before any request | Technical Design names inactive; unsupported covers e.g. Discogs artists (Phase 6 says "unsupported") | detail | Builder | |
| 168 | 9 | Statuses Enricher acts on | only queued and running; anything else is left untouched | "twice on a done row changes nothing"; Phase 10 claims queued -> running first | detail | Builder | |
| 169 | 9 | Source exceptions in Enricher | propagated unchanged (row stays as it was, graph unchanged) | Phase 10's job maps them to not_found/failed/skipped/retry | detail | Builder | |
| 170 | 9 | External id shared by several nodes | resolver reuses the first candidate (ordered by node id) instead of creating another | avoids adding a third duplicate; duplicate check proposes merges | detail | Builder | |
| 171 | 9 | New node ids | uuid5 with own namespace in EnrichmentResolver over "realm/label/source:id", or the normalised name when the entity has no id of the source (genres) | plan's rule; separate namespace from ImportProposer | detail | Builder | |
| 172 | 9 | Matcher cache | EnrichmentResolver calls EntityMatcher::forget() before each resolve | nodes created by an earlier enrichment in the same worker must be seen | detail | Builder | |
| 173 | 9 | EntityMatcher refactor | match() and matchInRealm() share matchIn() and a parameterised index(cacheKey, label, where, parameters); realm index key "realm/{id}/{label}" | no behaviour change for match() | detail | Builder | |
| 174 | 9 | Author on enrichment provenance | requested_by, or 0 when null | Provenance needs an int; visibility/author are ignored for enrichment edges (decisions 6, 94) | detail | Builder | |
| 175 | 9 | Node properties written | naming property = name, kind when set, external_ids as "source:value" when any; nodes deduplicated by node id | create-only, source data only | detail | Builder | |
| 176 | 9 | Merge rule (decision 90, Oracle answer 1) | in GraphWriter::foldIn, when the removed node has no created_by_enrichment the survivor's flag is REMOVEd; applies to live merges and replayed NodeMergeChange alike | edit outside Files approved by Oracle | detail | Builder | |
| 177 | 9 | Trip-hop fixture | the Discogs fixture style is "Trip-Hop" so the note's "Trip-hop" matches; NameNormaliser does not fold hyphens, so real Discogs "Trip Hop" would not match a note's "Trip-hop" | follow-up candidate: fold hyphens/spaces in NameNormaliser (outside this phase) | detail | Builder | |
| 178 | 9 | Red phase honesty | the TMDB/MusicBrainz pipeline test passed on first run (behaviour already built in the spec 4 cycle); the filter test was run first only after writing the class | reported for the orchestrator | detail | Builder | |
| 179 | 9 | Test noise | one run of LargeImportTest failed during a broad filter run and passed alone (shared neo4j-test); final run "Enrichment/EntityMatcher/Imports": 555 passed | same as decisions 99/139/150 | detail | Builder | |
| 180 | 10 | Listener registration | `Event::listen(EntitiesWritten::class, QueueEnrichment::class)` in AppServiceProvider::boot() | Oracle answer to query 1 (option a) | detail | Builder | |
| 181 | 10 | Local budget vs HTTP 429 | new `App\Enrichment\Exceptions\LocalBudgetSpent extends SourceRateLimited`, thrown by SourceGateway::spendBudget(); the job catches it first and releases without counting an attempt | Oracle answer to query 2 (option b) | detail | Builder | |
| 182 | 10 | requested_by on automatically queued rows | null (the trigger and the command are system steps); requested_by stays for someone who explicitly asks (re-enrich) | keeps the FK independent of the event's author id, and EnrichmentWrites already falls back to the system author | detail | Builder | |
| 183 | 10 | Listener is synchronous, not a queued listener | it only reads Neo4j and inserts rows; the rows exist when the write returns, which the spec tests and the command rely on | a queued listener would add a second hop for no gain | detail | Builder | |
| 184 | 10 | Row creation | `Enrichment::createOrFirst` on (realm, node, source, external id), job dispatched only when `wasRecentlyCreated` | first write wins under concurrency without a unique-violation error | detail | Builder | |
| 185 | 10 | External id parsing | `source:value` split on the first colon; unknown prefixes (e.g. `imdb:`), empty values, inactive sources and lookups the client does not support (`EnrichmentSourceClient::supports(label, kind)`, so Discogs/TMDB artists) are ignored | plan: "a lookup the source supports" | detail | Builder | |
| 186 | 10 | EnrichEntity dispatch | `onQueue('enrichment')` and `afterCommit()` in the constructor | ManualEntry raises EntitiesWritten inside its DB transaction; the job must not run before the row is committed | detail | Builder | |
| 187 | 10 | Job retry bookkeeping | `$tries = 0` (unlimited releases, attempts counted on the row), `$maxExceptions = 1`, `failed()` marks a queued/running row `failed` with the exception message | rate-limit releases must not burn worker tries; an unexpected exception (e.g. Neo4j down) fails once instead of looping, and never leaves a row stuck in `running` | detail | Builder | |
| 188 | 10 | Attempts | the row's `attempts` counts every run that reached the source or ended (done, skipped, failed, not_found, retried); max attempts = count(ithildin.enrichment.backoff) + 1 = 4; delay for attempt n = backoff[n-1], or Retry-After for a 429 when given | spec: "after the last attempt failed" | detail | Builder | |
| 189 | 10 | Retry reason | while a retry is pending the row is `queued` with the last failure as `reason`; success clears it (Enricher sets reason null) | the status screen (Phase 18) can show why a row is waiting | detail | Builder | |
| 190 | 10 | ExternalIdMalformed (subclass of ExternalIdUnknown) | `failed`, not `not_found` | the stored id has the wrong form; the source was never asked, so "not found" would be misleading | detail | Builder | |
| 191 | 10 | Local budget release delay | `retryAfter ?? 1` seconds | the gateway always gives a wait of at least 1 | detail | Builder | |
| 192 | 10 | QueueEnrichment::queueAll(realmId, ?nodeIds) and retry(realmId) | public methods used by the listener and the command; retry resets status to queued, reason null, attempts 0 and dispatches a job per failed/skipped row of the realm | logic stays out of the command | detail | Builder | |
| 193 | 10 | ithildin:enrich while enrichment is globally off | prints "Enrichment is switched off; switch it on under Admin > Model providers first." and fails, queues nothing | a run that silently queues nothing would look like success; an individual source being off just yields 0 for it | detail | Builder | |
| 194 | 10 | Command output | "{realm}: {n} queued, {m} re-queued" | matches ithildin:reextract style | detail | Builder | |
| 195 | 10 | Existing Phase 9 tests | added `Event::fake([EntitiesWritten::class])` to the beforeEach of EnricherTest, EnrichmentDepthTest and EnrichmentMergeTest | with the listener registered and the sync test queue, their writes now auto-queue and run the job, and their hand-made rows then hit the unique key; they test the Enricher, not the trigger | detail | Builder | |
| 196 | 10 | Heads-up for lanes 11 and 12 (sent to the orchestrator mid-run) | any new test that enables enrichment plus a source and writes a matching Work/Artist through GraphWriter will auto-queue and (sync queue) run EnrichEntity; such tests need `Event::fake([EntitiesWritten::class])` too | merge risk for wave 6 | detail | Builder | |
| 197 | 10 | Red phase honesty | the tests of specs 2, 3 (listener half) and 9 passed on first run because cycle 1's listener already held that behaviour; the redirect test was then checked by mutation (removing the redirect made it fail) and tightened to name only the removed id. The QueueEnrichment tests of cycle 1 were run after the listener was written, not before | for the orchestrator | detail | Builder | |
| 198 | 10 | Test noise | the shared neo4j-test gave random failures while other lanes ran; final runs used a wait-for-quiet loop: "Enrichment/SourceGateway/Extraction/Import/Graph/Manual/Permissions" 1470 passed | same as decisions 99/139/150 | detail | Builder | |
| 199 | 11 | Rebuild sort key | facts 0, rows 1, enrichments 2, amendments 3, each timed by its second (enrichment by written_at) | the plan's order within a second | detail | Builder | |
| 200 | 11 | Rebuild counts | `rebuild()` returns an extra `enrichments` count; RebuildGraphCommand (outside Files) does not print it yet | minimal change; the orchestrator may add it to the command output | detail | Builder | |
| 201 | 11 | Where reenrich lives | `EnrichmentRemoval::reenrich(User, Enrichment)`, same authorisation as remove() (realm admin or global admin) | only file in Phase 11's Files; the screen in Phase 18 calls both | detail | Builder | |
| 202 | 11 | Refused status changes | new `App\Enrichment\EnrichmentChangeRefused` (RuntimeException), thrown by remove() on a running row and by reenrich() on queued, running or done rows | typed like ReviewDecisionRefused; queued is refused too because it is already waiting | detail | Builder | |
| 203 | 11 | Race safety | remove() and reenrich() change status with one conditional UPDATE (status not running / status in the allowed set) before touching the graph or dispatching | a job claiming the row at the same time cannot be overtaken | detail | Builder | |
| 204 | 11 | Removing a removed row | allowed; it repeats the edge delete and the sweep | makes a failed Neo4j step recoverable | detail | Builder | |
| 205 | 11 | Sweep scope | nodes with created_by_enrichment IN ids of every removed enrichment of the realm and no edges left | mirrors ImportGraphRemoval; a node shared with a second enrichment is swept once that one is removed too | detail | Builder | |
| 206 | 11 | reenrich resets | reason null, attempts 0, removed_at and removed_by null; result, dropped and written_at cleared so the Enricher asks the source again instead of replaying and the new facts are valid from their new write (review fixes after the replay-on-retry ruling) | a fresh run with a fresh retry budget | detail | Builder | |
| 207 | 11 | Test infrastructure | lanes share one neo4j-test container (only PostgreSQL is per lane), so concurrent lanes empty the graph mid-test; I reran when no other test container ran | worth fixing in the Makefile (per-lane Neo4j database or container) before the next parallel run | detail | Builder | |
| 208 | 12 | Source display name | Citation::source uses EnrichmentSource::label() via tryFrom; an unknown stored value gives null | reuses the one source enum | detail | Builder | |
| 209 | 12 | Edge shape keys | enrichment_source and external_id are optional in the ToolResult/CitationLedger docblocks and read with ?? null | existing tests and tools that omit them stay valid | detail | Builder | |
| 210 | 12 | CommonNeighbors and ShortestPath | no edit needed; they use GraphTraversal::edgeMap (edited per Oracle answer 1) |  | detail | Builder | |
| 211 | 15 | Failure injection | the test swaps InterestClusters in the container with a subclass that throws for one realm | no other way to force a Neo4j failure | detail | Builder | |
| 212 | 15 | Output and exit | prints "{realm}: N suggestions, M clusters"; exit failure if any realm failed or the realm is unknown/non-numeric | mirrors duplicate-check | detail | Builder | |
| 213 | 16 | Recorded responses | hand-written from the documented formats, not captured from live APIs | no key available; record in decisions table | detail | Builder | |
| 214 | 16 | Cache-only wiring | RecordedEnrichment swaps SourceGateway in the container for the cache-only copy during the run and restores it in finally; Enricher built with makeWith and EvalEnrichmentSettings (always active) | Enricher skips inactive sources, the eval must work with enrichment off | detail | Builder | |
| 215 | 16 | Rows | RecordedEnrichment creates enrichments rows itself (createOrFirst) for Work nodes with discogs/tmdb ids, not through QueueEnrichment | QueueEnrichment returns nothing when enrichment is off and dispatches jobs | detail | Builder | |
| 216 | 16 | typeCoverage scope | all runs of the given run's realm, types taken from questions.json | answers of other realms must not count | detail | Builder | |
| 217 | 16 | ManualEntry::resolve accepts optional external_ids on a new fact end (outside Phase 16 Files; Oracle answer-1 approved) with a test in ManualEntryTest |  |  | detail | Builder | |
| 218 | 16 | Owned films | added as Me OWNS Work facts, plus Parasite as a Me LIKES fact | q07 needs owned films and the liked Bong film in the graph | detail | Builder | |
| 219 | 16 | EvalGraphFixtureTest genre assertion relaxed from toBe to toContain, because enrichment adds genres |  |  | detail | Builder | |
| 220 | 16 | Known edge: with enrichment switched ON, the QueueEnrichment listener may queue real jobs for the fixture works during loading; the rows then exist and the loader enriches them first, so the jobs find them done |  |  | detail | Builder | |
| 221 | 18 | Entity names | read from Neo4j by node id in the controller (enrichments table has no name); falls back to node id | no stored name | detail | Builder | |
| 222 | 18 | Retry vs re-enrich | retry for failed/skipped/not_found, "Enrich again" for removed, both call EnrichmentRemoval::reenrich; Remove hidden for running rows | matches removal rules | detail | Builder | |
| 223 | 18 | Refused changes | EnrichmentChangeRefused becomes a validation error 'enrichment' shown on the page | typed like other admin screens | detail | Builder | |
| 224 | 18 | AskHistory | edited app/Querying/AskHistory.php (outside Files) to store Citation::source, per live decision note from lane 12; AskHistoryTest expectation updated | needed for the Ask spec | detail | Builder | |
| 225 | 18 | Nav item placed in the realm-admin block (with Merge candidates) | global admins with an active realm see it too | screen works on the active realm | detail | Builder | |
| 226 | 19 | Names for suggestions | new DiscoveryOverview class resolves person and item names with one Cypher read | suggestions store only ids | detail | Builder | |
| 227 | 19 | Sentence wording | "{for} might like {item}: {via}, who shares {n} interests with {for}, likes it" | score counts mixed taste types, not only series | detail | Builder | |
| 228 | 19 | Home limit | 3 suggestions and 3 clusters | spec says up to three | detail | Builder | |
| 229 | 19 | Extra files | app/Discovery/DiscoveryOverview.php, resources/views/home/_hidden-connections.blade.php, resources/views/discovery/_suggestion.blade.php | planned directories | detail | Builder | |

## Amendment Log

| Date | Phase | Change | Reason | ADR |
|------|-------|--------|--------|-----|
