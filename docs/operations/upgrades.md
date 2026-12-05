# Upgrades

Steps an existing install needs beyond `make rebuild` (which runs the new migrations), newest first. After every upgrade also run `make assets`: `public/build` is not rebuilt by `make rebuild`, and an old build lacks the scripts and styles of new screens.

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
