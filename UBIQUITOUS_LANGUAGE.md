# Ubiquitous Language

The canonical glossary for this project. Every role and every team member uses these terms with these meanings. When a term in code, conversation, or documentation diverges from this glossary, one of them is wrong.

**Last audited:** 2026-12-06
**Last audited commit:** 9a965be

---

## How to use this file

- Maintained by the Lexicographer (`/anvil glossary [add|update|audit]`).
- The Inquisitor appends new terms here as a side effect of clarification rounds.
- Specifier, Architect, Builder, and Reviewer read this file as prompt context. Reviewer flags naming drift.
- Entries are sorted alphabetically by term.
- `[[slug]]` marks intra-glossary links. Unresolved links are fine; they mark terms worth defining later.

---

### Active realm

**Slug:** `active-realm`
**Aliases:** none
**Definition:** The realm a user currently works in, stored as `active_realm_id` so it survives a new session. It falls back to the default realm when it is empty or no longer allowed.
**Related:** [[realm]], [[default-realm]], [[realm-membership]]


### Active source

**Slug:** `active-source`
**Aliases:** none
**Definition:** An enrichment source that may send requests: enrichment on globally, the source on, and its key or contact present.
**Related:** [[enrichment]], [[source-gateway]]


### Agent loop

**Slug:** `agent-loop`
**Aliases:** none
**Definition:** The own loop that lets the query model call the data tools until it calls the answer tool, or until a stop condition hands over to the fallback pipeline.
**Related:** [[agent-tool]], [[answer-tool]], [[fallback-pipeline]]


### Agent tool

**Slug:** `agent-tool`
**Aliases:** none
**Definition:** A read-only function the query model may call (`find_entity`, `get_neighbors`, `shortest_path`, `common_neighbors`, `search_notes`, `run_cypher`); permissions are applied inside it, never in the prompt.
**Related:** [[permission-filter]], [[tool-result]]


### Ambiguous phrase

**Slug:** `ambiguous-phrase`
**Aliases:** options
**Definition:** A relational term or name in a note that reaches more than one person. Its candidates are stored as the proposed node's options, and the reviewer must link the node to one of them, or reject it, before the node or its edges can be approved.
**Related:** [[relational-term]], [[review]], [[proposal]]


### Answer tool

**Slug:** `answer-tool`
**Aliases:** none
**Definition:** The terminal tool `answer` the query model calls with its answer and the node, edge and note ids it cites. It is not one of the six data tools.
**Related:** [[agent-loop]], [[tool-result]]


### Backup timestamp

**Slug:** `backup-timestamp`
**Aliases:** none
**Definition:** The `YYYYMMDD-HHMMSS` prefix that names one backup: an encrypted PostgreSQL dump plus an encrypted Neo4j Cypher file. `ithildin:restore` takes it as its argument, and retention is judged by it.
**Related:** none


### Basis edge

**Slug:** `basis-edge`
**Aliases:** basis edges
**Definition:** An edge a discovery result (suggestion or interest cluster) rests on. The result is shown, or trimmed, per viewer by whether its basis edges pass the permission filter now.
**Related:** [[discovery-suggestion]], [[interest-cluster]], [[permission-filter]]


### Capture queue

**Slug:** `capture-queue`
**Aliases:** offline queue
**Definition:** The IndexedDB store on a device that holds notes captured there, each with its client id and author, until the server has accepted them.
**Related:** [[note]], [[sync-round]], [[rejected-note]]


### Closing

**Slug:** `closing`
**Aliases:** closed fact
**Definition:** Ending an open edge by setting `valid_to` through a `close` graph amendment. The edge and its provenance stay; a closed fact is never overwritten or deleted.
**Related:** [[graph-amendment]], [[validity]], [[provenance]]


### Default realm

**Slug:** `default-realm`
**Aliases:** none
**Definition:** The one membership per user marked `is_default`. A user's first membership becomes the default, and setting another one unsets the previous one.
**Related:** [[realm-membership]], [[active-realm]]


### Discovery suggestion

**Slug:** `discovery-suggestion`
**Aliases:** none
**Definition:** An item suggested to a person in a realm because another person who shares at least three taste neighbours with them likes it. Shown only when every basis edge is visible to the viewer.
**Related:** [[taste-neighbour]], [[basis-edge]]


### Driver

**Slug:** `driver`
**Aliases:** none
**Definition:** Code that talks to one kind of model API (`ollama`, `openai_compatible`, `anthropic`) and implements the role interfaces it supports. A new service with an existing API kind needs a provider record, not a new driver.
**Related:** [[provider]]


### Dropped part

**Slug:** `dropped-part`
**Aliases:** none
**Definition:** A part of a mapping suggestion reply (a column, edge, fixed node or the owner) that is left out with a reason because the ontology, the file or the uploader's view of the graph does not allow it. The rest of the suggestion is kept when it still forms a valid mapping.
**Related:** [[mapping-suggestion]]

### Edge id

**Slug:** `edge-id`
**Aliases:** none
**Definition:** The deterministic uuid5 of realm, source kind, source id, canonical type and endpoints that names one edge, so the same fact keeps the same id across writes and rebuilds.
**Related:** [[graph-amendment]], [[provenance]]


### Embedding purpose

**Slug:** `embedding-purpose`
**Aliases:** none
**Definition:** Document or Query: whether a text is embedded to be stored or to search with, which decides the prefix the embedding model gets.
**Related:** [[provider-model]]


### Embedding status

**Slug:** `embedding-status`
**Aliases:** none
**Definition:** The state of a note's embedding, kept in `note_embeddings`: pending (no row yet), embedded or failed.
**Related:** [[note]], [[note-chunk]]


### Embedding switch

**Slug:** `embedding-switch`
**Aliases:** open switch
**Definition:** A realm's move from one embeddings model to another. Its notes are re-embedded in the background while search keeps the old model until every note has the new vectors; queued or running it is an open switch, and a realm has at most one.
**Related:** [[note-chunk]], [[realm-model-setting]], [[local-only-realm]]


### Enriched entity

**Slug:** `enriched-entity`
**Aliases:** enriched node
**Definition:** The existing node an enrichment fact is about (`enriched_node_id` on its edges). Its visible non-enrichment edges decide who sees the enrichment (ADR-026).
**Related:** [[enrichment]], [[permission-filter]]


### Enrichment

**Slug:** `enrichment`
**Aliases:** none
**Definition:** A depth-1 lookup of entities related to a work or artist in Discogs, TMDB or MusicBrainz, sending only external ids (ADR-028). Its edges carry `origin` enrichment and enrichment provenance.
**Related:** [[origin]], [[provenance]]


### Enrichment call

**Slug:** `enrichment-call`
**Aliases:** none
**Definition:** One logged request to an external source (`enrichment_calls`), success or failure, without key or headers.
**Related:** [[source-gateway]]


### Enrichment provenance

**Slug:** `enrichment-provenance`
**Aliases:** none
**Definition:** The source reference of an enrichment write: enrichment id, source, external id and enriched node. A write has origin `enrichment` if and only if it carries one.
**Related:** [[provenance]], [[origin]], [[enrichment]]


### Enrichment row

**Slug:** `enrichment-row`
**Aliases:** none
**Definition:** The stored lookup of one entity at one source by its external id (`enrichments`). Its stored result is the source of the enrichment facts and is replayed by the rebuild, which never calls an API.
**Related:** [[enrichment]], [[enriched-entity]]


### Entities written

**Slug:** `entities-written`
**Aliases:** EntitiesWritten
**Definition:** The event raised after a committed origin-user graph write (never on replay or enrichment), naming realm, author and touched node ids. It triggers queueing enrichment.
**Related:** [[enrichment]], [[active-source]]


### Eval set

**Slug:** `eval-set`
**Aliases:** evaluation set
**Definition:** The 30 questions across eight question types, each with an expected answer and expected source notes or nodes, stored in the repo and run with `php artisan ithildin:eval`. It is the yardstick for every change to prompts, ontology or retrieval.
**Related:** [[note]]


### Fallback pipeline

**Slug:** `fallback-pipeline`
**Aliases:** none
**Definition:** The fixed `search_notes`, `find_entity` and one-hop `get_neighbors` pipeline with one chat call that answers when the agent loop cannot. Its answers say so and give the fallback reason.
**Related:** [[agent-loop]]


### Forced factor setup

**Slug:** `forced-factor-setup`
**Aliases:** forced setup
**Definition:** The screen a global admin without a confirmed second factor is sent to after the password step. Every other page redirects back to it until a TOTP secret or security key is confirmed, which completes the sign-in.
**Related:** [[global-admin]], [[second-factor]], [[sign-in-completion]]


### Global admin

**Slug:** `global-admin`
**Aliases:** admin
**Definition:** A user with `is_global_admin`, who can create and rename realms and switch to every realm. A global admin must have a confirmed second factor.
**Related:** [[forced-factor-setup]], [[realm]]


### Graph amendment

**Slug:** `graph-amendment`
**Aliases:** amendment
**Definition:** An append-only record of a change to the graph that is not a new fact: closing an edge, adding an alias, a SAME_AS link or its closing, unlinking, hiding or showing a fact. The graph rebuild replays amendments after the notes and import rows.
**Related:** [[closing]], [[edge-id]], [[hidden-fact]]


### Graph slice

**Slug:** `graph-slice`
**Aliases:** slice
**Definition:** The part of a realm's graph the graph view draws at once: an optional start node, the nodes and edges the user may see, and a cut flag when the neighbour or overview limit left nodes out.
**Related:** [[graph-view]], [[permission-filter]]

### Graph view

**Slug:** `graph-view`
**Aliases:** Graph page, explore
**Definition:** The Graph page at `/explore` that draws the active realm's graph as the user may see it, starting at a node or the linked person, expanding per node, drawing the whole graph up to 300 nodes, with filters per kind and relationship and a list view.
**Related:** [[graph-slice]], [[permission-filter]]

### Hidden fact

**Slug:** `hidden-fact`
**Aliases:** hidden edge
**Definition:** An edge with `hidden_for` set to a member, because that member hid a fact about themselves. Only that member and realm and global admins still see it.
**Related:** [[graph-amendment]], [[permission-filter]], [[person-link]]


### Hybrid note search

**Slug:** `hybrid-note-search`
**Aliases:** none
**Definition:** `search_notes`: the exact-cosine and PostgreSQL fulltext rankings of the notes a caller may see, merged by reciprocal rank fusion.
**Related:** [[reciprocal-rank-fusion]], [[permission-filter]]


### Import batch

**Slug:** `import-batch`
**Aliases:** batch, ImportBatch
**Definition:** One run of an uploaded file into a realm, with its file, mapping preset, visibility, status and counts. Every node and edge it creates carries its `import_batch_id`, so the batch can be undone as a whole.
**Related:** [[mapping-preset]], [[review]]


### Import owner

**Slug:** `import-owner`
**Aliases:** owner
**Definition:** The person an import batch's data belongs to, with a relation type; by default the uploader's own linked person. Each row then proposes an owner edge to that person.
**Related:** [[import-batch]], [[person-link]]


### Interest cluster

**Slug:** `interest-cluster`
**Aliases:** none
**Definition:** A group of at least two people in a realm with the interests at least two of them share, computed nightly by label propagation over shared-interest weights in plain Cypher (ADR-027).
**Related:** [[basis-edge]], [[taste-neighbour]]


### Local budget

**Slug:** `local-budget`
**Aliases:** none
**Definition:** The per-source request allowance Ithildin keeps itself (`ithildin.enrichment.rate`). When it is spent nothing is sent, and the job waits without counting a failed attempt (`LocalBudgetSpent`).
**Related:** [[source-gateway]]


### Local-only realm

**Slug:** `local-only-realm`
**Aliases:** none
**Definition:** A realm with `local_models_only` set. The factory never hands it a model whose provider is not local, and the settings refuse external models for it.
**Related:** [[realm]], [[provider]], [[realm-model-setting]]


### Mapping preset

**Slug:** `mapping-preset`
**Aliases:** preset, column mapping
**Definition:** A saved mapping from the columns of a CSV or Excel layout to ontology labels, properties and constant edges, reused for later uploads of the same layout (for example "Discogs collection").
**Related:** [[import-batch]], [[ontology]]


### Mapping suggestion

**Slug:** `mapping-suggestion`
**Aliases:** suggestion, MappingSuggestion
**Definition:** The column mapping the extraction model proposes for a structured import batch from its suggestion sample and suggestion candidates, validated against the ontology and stored on the batch. It only pre-fills the mapping form; it is not the row proposal.
**Related:** [[import-batch]], [[mapping-preset]], [[suggestion-sample]], [[suggestion-candidates]], [[dropped-part]]

### Merge candidate

**Slug:** `merge-candidate`
**Aliases:** none
**Definition:** A pair of nodes of one label in a realm that share a normalised name or alias, found by the daily duplicate check and waiting on Admin > Merge candidates to be merged or dismissed.
**Related:** [[node-redirect]]


### Model call

**Slug:** `model-call`
**Aliases:** none
**Definition:** One logged call to a model in `model_calls`, with realm, role, operation, provider, model, duration and outcome.
**Related:** [[provider]], [[model-role]]


### Model role

**Slug:** `model-role`
**Aliases:** role (of a model)
**Definition:** What the app asks a model to do: `embeddings`, `query` or `extraction`. Each role requires one capability of the model that serves it.
**Related:** [[role-default]], [[realm-model-setting]]


### Node redirect

**Slug:** `node-redirect`
**Aliases:** survivor
**Definition:** The record that a merged-away node id of a realm lives on as its survivor, the node that stays after a merge. Every later write that names the old id lands on the survivor.
**Related:** [[merge-candidate]], [[edge-id]]


### Note

**Slug:** `note`
**Aliases:** raw note
**Definition:** Immutable raw text captured by a person or produced by an import, belonging to exactly one realm with an author and a visibility. Notes are the source of truth from which the graph can be rebuilt.
**Related:** [[realm]], [[visibility]], [[provenance]]


### Note chunk

**Slug:** `note-chunk`
**Aliases:** chunk
**Definition:** An overlapping slice of a note, stored as a `NoteChunk` node with offsets into the note text and its embedding; search ranks notes by their best chunk.
**Related:** [[note]], [[embedding-status]]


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


### Pending second step

**Slug:** `pending-second-step`
**Aliases:** none
**Definition:** The session state after a correct password for a user who still owes a second factor. The user stays signed out, and the state expires after 10 minutes or on logout.
**Related:** [[second-step]], [[sign-in-completion]]


### Permission filter

**Slug:** `permission-filter`
**Aliases:** none
**Definition:** The single query-layer component that restricts every read (screens, search, agent tools) to the caller's realms, role and visibility before any data reaches a screen or an LLM.
**Related:** [[realm]], [[visibility]]


### Person link

**Slug:** `person-link`
**Aliases:** linked person
**Definition:** The link from a realm membership to the Person node that describes the member (`realm_memberships.person_node_id`), set and changed by an admin on Users and roles. It makes I, me and my resolvable and lets a member correct or hide facts about themselves.
**Related:** [[realm-membership]], [[relational-term]], [[hidden-fact]]


### Preset recognition

**Slug:** `preset-recognition`
**Aliases:** recognised preset
**Definition:** Applying a saved mapping preset to an upload without a model call because every header the preset maps is in the file; with several, the one mapping the most headers, then the newest.
**Related:** [[mapping-preset]], [[mapping-suggestion]]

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


### Provider check

**Slug:** `provider-check`
**Aliases:** none
**Definition:** A provider test or tokens-per-second measurement made by an admin outside any realm, stored in `provider_checks`.
**Related:** [[provider]], [[model-call]]


### Provider model

**Slug:** `provider-model`
**Aliases:** model
**Definition:** A model a provider offers, with its capabilities (embeddings with dimensions, structured output, tool calling, context size) and optional document and query prefixes.
**Related:** [[provider]], [[model-role]]


### Provider usage

**Slug:** `provider-usage`
**Aliases:** none
**Definition:** The reasons a provider or model is in use (role default, realm setting, open embedding switch, call, embedding or eval history). Any reason blocks deletion; only role defaults block disabling.
**Related:** [[provider]], [[role-default]], [[embedding-switch]]


### Realm

**Slug:** `realm`
**Aliases:** none
**Definition:** A separate partition of the graph, such as family, work or friends, with its own members and roles. Every note, node and edge carries its `realm_id`, and no edge crosses realms except reviewed `SAME_AS` edges between linked realms.
**Related:** [[permission-filter]], [[note]]


### Realm link

**Slug:** `realm-link`
**Aliases:** linked realms
**Definition:** A global admin's link between two realms that allows reviewed `SAME_AS` edges between their nodes. Unlinking closes every SAME_AS edge of the link.
**Related:** [[realm]], [[same-as]]


### Realm membership

**Slug:** `realm-membership`
**Aliases:** membership
**Definition:** A user's link to a realm, with a role (`realm_admin` or `member`) and an `is_default` flag. A user can switch only to realms they are a member of, unless they are a global admin.
**Related:** [[realm]], [[default-realm]], [[global-admin]]


### Realm model setting

**Slug:** `realm-model-setting`
**Aliases:** override
**Definition:** A realm's choice of model for one role, used instead of the role default while its provider is enabled.
**Related:** [[role-default]], [[realm]]


### Reciprocal rank fusion

**Slug:** `reciprocal-rank-fusion`
**Aliases:** RRF
**Definition:** Merging rankings by summing 1 / (k + rank) per id over the rankings it appears in (k = 60), ties broken by id. Also called RRF.
**Related:** [[hybrid-note-search]]


### Recovery code

**Slug:** `recovery-code`
**Aliases:** none
**Definition:** One of 10 single-use codes shown once, stored only as hashes, that can replace the second factor. Regenerating them invalidates all previous codes.
**Related:** [[second-factor]], [[second-step]]


### Rejected note

**Slug:** `rejected-note`
**Aliases:** refused note
**Definition:** A queued note the server refused (403 or 422). It stays on the device with the reason until its author edits or dismisses it, and is never posted again.
**Related:** [[capture-queue]]


### Relational term

**Slug:** `relational-term`
**Aliases:** none
**Definition:** A word like "my sister" or "dad" that resolves through a family edge of the author's linked person (`ithildin.resolution.relations`); it resolves only after "my", or as bare dad or mum.
**Related:** [[person-link]], [[ambiguous-phrase]]


### Review

**Slug:** `review`
**Aliases:** none
**Definition:** The human step in which the note's author or an admin approves, edits, links, merges or rejects proposals before they reach the graph. Imports are reviewed per batch.
**Related:** [[proposal]], [[import-batch]]


### Role default

**Slug:** `role-default`
**Aliases:** none
**Definition:** The provider model that serves a role in every realm without its own realm model setting.
**Related:** [[model-role]], [[realm-model-setting]]


### Role interface

**Slug:** `role-interface`
**Aliases:** none
**Definition:** One of `EmbeddingsDriver`, `ChatDriver` and `ToolChatDriver`; a driver implements those its API allows, next to the `ModelDriver` connection check.
**Related:** [[driver]], [[model-role]]


### SAME_AS

**Slug:** `same-as`
**Aliases:** none
**Definition:** A reviewed edge between nodes of two linked realms that say they are the same entity. It is the only edge that crosses realms, and traversal follows it only for members of the other realm.
**Related:** [[realm-link]], [[realm]]


### Second factor

**Slug:** `second-factor`
**Aliases:** MFA factor, factor
**Definition:** A confirmed TOTP secret or a registered security key on a user. Recovery codes are a fallback, not a second factor.
**Related:** [[security-key]], [[recovery-code]], [[second-step]]


### Second step

**Slug:** `second-step`
**Aliases:** verify step, MFA step
**Definition:** The sign-in screen after the password where the user proves a second factor, a recovery code or a trusted device. It runs only while a pending second step exists.
**Related:** [[pending-second-step]], [[second-factor]], [[trusted-device]]


### Security key

**Slug:** `security-key`
**Aliases:** WebAuthn credential, passkey
**Definition:** A named WebAuthn credential registered by a user and used as a second factor. A removed key or another user's key is rejected.
**Related:** [[second-factor]]


### Sign-in completion

**Slug:** `sign-in-completion`
**Aliases:** none
**Definition:** The single step that ends a sign-in: it logs the user in, clears the pending second step and, when asked, trusts the device.
**Related:** [[pending-second-step]], [[trusted-device]]


### Source gateway

**Slug:** `source-gateway`
**Aliases:** none
**Definition:** The single class (`SourceGateway`) through which every enrichment request leaves the machine: id-only GET with the id format checked per source, whitelisted query, no redirects, cache, local budget and call log.
**Related:** [[enrichment-call]], [[local-budget]], [[what-goes-out]]


### Subject

**Slug:** `subject`
**Aliases:** none
**Definition:** The person a fact is about. A member's own data is the notes they authored plus the facts with them as subject.
**Related:** [[visibility]]


### Suggestion candidates

**Slug:** `suggestion-candidates`
**Aliases:** none
**Definition:** The existing nodes a mapping suggestion may reuse, all visible to the uploader in the batch's realm: their linked person, up to 20 collections, and the nodes that sample values match by name, alias or external id (at most 40 lookups).
**Related:** [[mapping-suggestion]], [[person-link]]

### Suggestion sample

**Slug:** `suggestion-sample`
**Aliases:** none
**Definition:** The headers and at most the first 10 stored rows of an import batch, each cell cut to 200 characters; the only file content a mapping suggestion sends to the model.
**Related:** [[mapping-suggestion]]

### Sync round

**Slug:** `sync-round`
**Aliases:** none
**Definition:** One pass that posts the signed-in user's pending notes from the capture queue; it ends at the first failure that can be retried.
**Related:** [[capture-queue]]


### Taste neighbour

**Slug:** `taste-neighbour`
**Aliases:** none
**Definition:** A Work, Artist or Genre a person has an open user edge LIKES, WATCHED, LISTENS_TO or OWNS to.
**Related:** [[discovery-suggestion]]


### Tool call

**Slug:** `tool-call`
**Aliases:** none
**Definition:** A model's request to run a named tool with an argument object, carrying the id its tool result answers to (`ToolCall`).
**Related:** [[agent-tool]], [[tool-result]]


### Tool result

**Slug:** `tool-result`
**Aliases:** none
**Definition:** The compact JSON payload a tool returns to the model, plus the nodes, edges and notes the answer may cite from that call.
**Related:** [[tool-call]], [[answer-tool]]


### Trusted device

**Slug:** `trusted-device`
**Aliases:** none
**Definition:** A browser that skips the second step for 30 days through a cookie whose token is stored hashed. Revoking trusted devices deletes all of a user's tokens.
**Related:** [[second-step]], [[sign-in-completion]]


### Validity

**Slug:** `validity`
**Aliases:** none
**Definition:** The moment or period a graph read asks about: `now` (the default), `at` a date or `between` two dates. The permission filter keeps only edges valid for it.
**Related:** [[closing]], [[permission-filter]]


### Visibility

**Slug:** `visibility`
**Aliases:** none
**Definition:** A note's access level: `shared` (default, visible within its realm) or `private` (visible only to its author and admins). Edges inherit the visibility of their source note.
**Related:** [[note]], [[permission-filter]]


### What goes out

**Slug:** `what-goes-out`
**Aliases:** none
**Definition:** The per-source notice in the admin naming exactly what an enrichment request sends (host, request shapes, user agent, key header) and what it never sends.
**Related:** [[source-gateway]]
