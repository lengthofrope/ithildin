# Upgrades

Steps an existing install needs beyond `make rebuild` (which runs the new migrations), newest first. After every upgrade also run `make assets`: `public/build` is not rebuilt by `make rebuild`, and an old build lacks the scripts and styles of new screens.

## PDF import (PLAN-012)

The document import reads text PDFs as well as Word files, through `pdftotext` from poppler-utils. The app image now installs `poppler-utils`, so the image must be rebuilt, and the test image uses the same Dockerfile. No migration is needed. Run:

```sh
make rebuild
make assets
```

Check the tool inside the app container with `make shell`, then `pdftotext -v`. Scanned PDFs without a text layer are refused; see [the briefing](../briefing/ithildin-project-briefing.md#bulk-import) and ADR-031.

## Streamed XLSX imports

XLSX files are now read row by row with OpenSpout, so a large sheet no longer runs out of PHP memory, and uploads may be up to 32 MB (`upload_max_filesize` 32M, `post_max_size` 40M in `docker/app/Caddyfile`). Install the new Composer package and rebuild the image for the Caddyfile:

```sh
make composer install
make rebuild
```

## Graph view (PLAN-011)

The Graph page at `/explore` (navigation item "Graph") draws the active realm with Cytoscape.js. The library is a new npm dependency and is loaded only on that page, in its own chunk, so `make assets` must run once to install it and rebuild `public/build`:

```sh
make rebuild
make assets
```

The page shows only what the user may see, unlike Neo4j Browser on port 7474, which bypasses realms, roles and private notes. Use the Graph page for day-to-day browsing and Neo4j Browser only for administration. See [the briefing](../briefing/ithildin-project-briefing.md#retrieval-and-querying).

## Proposed import mapping (PLAN-010)

A new migration adds the mapping suggestion columns to `import_batches`. Uploads now recognise a saved preset by its headers or queue a mapping suggestion on the `extraction` queue, so the `queue-extraction` worker must run the new code:

```sh
make rebuild
make assets
```

A suggestion sends the headers, at most 10 sample rows and candidate node names to the realm's extraction model; keep it on a local model (or mark the realm local-only) to keep that data on the machine. See [models-and-eval.md](models-and-eval.md).

## Enrichment and discovery (PLAN-009)

The new migrations add the enrichment settings, `enrichments`, `enrichment_calls`, discovery suggestions and interest clusters, and `ithildin:graph-schema` adds the `RELEASED` type. Enrichment is off by default, globally and per source, so nothing leaves the machine until an admin switches it on under Admin > Models. The `queue` worker now also runs the `enrichment` queue, so restart the stack with the new `compose.yaml`:

```sh
make rebuild
make assets
```

After switching enrichment on, queue the existing works and artists with an external id once with `make enrich REALM=3`. Discovery runs nightly; see [enrichment-and-discovery.md](enrichment-and-discovery.md).

## Agentic querying and model providers (PLAN-008)

The new migrations add provider administration, model settings per realm, provider checks, embedding switches and the agent columns on the eval tables. Chunks are now stored per embeddings model, so existing chunks are replaced on their next write. Run:

```sh
make rebuild
make assets
```

Providers and model defaults are managed under Admin > Model providers and Admin > Models; the seeded local Ollama provider stays the default.

## Edge ids and graph amendments (PLAN-006)

Every edge now has a deterministic `id`: the uuid5 of realm, source kind (`note` or `row`), source id, canonical relationship type and both endpoint ids. The write path merges edges on that id, so writing a source again never doubles a fact, and an edge already in the graph keeps its properties. Changes that are not new facts, such as closing an edge with `valid_to`, are recorded in the `graph_amendments` table and replayed by `make rebuild-graph` (ADR-018).

Edges written before this version have no id, so they cannot be closed and a later write of the same source would add a second edge. Run once after upgrading:

```sh
make rebuild
make assets
make rebuild-graph
make embed-entities
```

`make rebuild` runs the migration that adds `graph_amendments` and applies the new range index on `id` for every relationship type through `ithildin:graph-schema`. `make rebuild-graph` then rewrites every ontology edge of every realm from its note facts and import rows, now with ids; `MENTIONED_IN` edges get their ids on the next write of their note or by the same rebuild. Run it before anyone closes, hides or corrects facts; until then the person page shows those facts without Correct and Hide. `make embed-entities` embeds the names and aliases used for candidate lookup.
