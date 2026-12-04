# Ubiquitous Language

The canonical glossary for this project. Every role and every team member uses these terms with these meanings. When a term in code, conversation, or documentation diverges from this glossary, one of them is wrong.

**Last audited:** 2026-12-04
**Last audited commit:** 969c884

---

## How to use this file

- Maintained by the Lexicographer (`/anvil glossary [add|update|audit]`).
- The Inquisitor appends new terms here as a side effect of clarification rounds.
- Specifier, Architect, Builder, and Reviewer read this file as prompt context. Reviewer flags naming drift.
- Entries are sorted alphabetically by term.
- `[[slug]]` marks intra-glossary links. Unresolved links are fine; they mark terms worth defining later.

---

### Driver

**Slug:** `driver`
**Aliases:** none
**Definition:** Code that talks to one kind of model API (`ollama`, `openai_compatible`, `anthropic`) and implements the role interfaces it supports. A new service with an existing API kind needs a provider record, not a new driver.
**Related:** [[provider]]

### Enrichment

**Slug:** `enrichment`
**Aliases:** none
**Definition:** A depth-1 lookup of entities related to a work or artist in Discogs, TMDB or MusicBrainz, sending only titles and external IDs. Its edges carry `origin` enrichment.
**Related:** [[origin]], [[provenance]]

### Eval set

**Slug:** `eval-set`
**Aliases:** evaluation set
**Definition:** The 30 questions across eight question types, each with an expected answer and expected source notes or nodes, stored in the repo and run with `php artisan ithildin:eval`. It is the yardstick for every change to prompts, ontology or retrieval.
**Related:** [[note]]

### Import batch

**Slug:** `import-batch`
**Aliases:** batch, ImportBatch
**Definition:** One run of an uploaded file into a realm, with its file, mapping preset, visibility, status and counts. Every node and edge it creates carries its `import_batch_id`, so the batch can be undone as a whole.
**Related:** [[mapping-preset]], [[review]]

### Mapping preset

**Slug:** `mapping-preset`
**Aliases:** preset, column mapping
**Definition:** A saved mapping from the columns of a CSV or Excel layout to ontology labels, properties and constant edges, reused for later uploads of the same layout (for example "Discogs collection").
**Related:** [[import-batch]], [[ontology]]

### Note

**Slug:** `note`
**Aliases:** raw note
**Definition:** Immutable raw text captured by a person or produced by an import, belonging to exactly one realm with an author and a visibility. Notes are the source of truth from which the graph can be rebuilt.
**Related:** [[realm]], [[visibility]], [[provenance]]

### Ontology

**Slug:** `ontology`
**Aliases:** core ontology
**Definition:** The fixed set of node labels, relationship types and synonyms, defined once in a version-controlled config file and read by extraction, import mapping, validation and review. New types are added only after admin approval.
**Related:** [[proposal]]

### Origin

**Slug:** `origin`
**Aliases:** none
**Definition:** The property on an edge that says where a fact came from: `user` (stated in a note or import) or `enrichment` (added from an external database).
**Related:** [[provenance]], [[enrichment]]

### Permission filter

**Slug:** `permission-filter`
**Aliases:** none
**Definition:** The single query-layer component that restricts every read (screens, search, agent tools) to the caller's realms, role and visibility before any data reaches a screen or an LLM.
**Related:** [[realm]], [[visibility]]

### Proposal

**Slug:** `proposal`
**Aliases:** none
**Definition:** A node or edge suggested by extraction or by an import mapping, with status `proposed` and a confidence. A proposal is written to the graph only after review.
**Related:** [[review]], [[provenance]]

### Provenance

**Slug:** `provenance`
**Aliases:** none
**Definition:** The metadata on every edge that explains it: source note or import row, `valid_from` and `valid_to`, confidence, status, origin, visibility and `realm_id`.
**Related:** [[note]], [[origin]]

### Provider

**Slug:** `provider`
**Aliases:** model provider
**Definition:** An admin-managed record for a model service: name, driver, base URL, encrypted API key, enabled flag and data location, with its models and their capabilities. "Ollama local" is the seeded default.
**Related:** [[driver]]

### Realm

**Slug:** `realm`
**Aliases:** none
**Definition:** A separate partition of the graph, such as family, work or friends, with its own members and roles. Every note, node and edge carries its `realm_id`, and no edge crosses realms except reviewed `SAME_AS` edges between linked realms.
**Related:** [[permission-filter]], [[note]]

### Review

**Slug:** `review`
**Aliases:** none
**Definition:** The human step in which the note's author or an admin approves, edits, links, merges or rejects proposals before they reach the graph. Imports are reviewed per batch.
**Related:** [[proposal]], [[import-batch]]

### Subject

**Slug:** `subject`
**Aliases:** none
**Definition:** The person a fact is about. A member's own data is the notes they authored plus the facts with them as subject.
**Related:** [[visibility]]

### Visibility

**Slug:** `visibility`
**Aliases:** none
**Definition:** A note's access level: `shared` (default, visible within its realm) or `private` (visible only to its author and admins). Edges inherit the visibility of their source note.
**Related:** [[note]], [[permission-filter]]
