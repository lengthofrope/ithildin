# Ithildin: Project Briefing

Dec 4, 2026 · @Bas de Kort

*Hidden connections, revealed in the right light.*

**Ithildin** is a personal knowledge graph, organised in separate realms such as family, work and friends. The name comes from Tolkien: the moon-silver, made from mithril, used for the inscription on the Doors of Durin, visible only under starlight or moonlight. The app does the same with the connections in my data.

## Purpose and goals

Build a self-hosted application where anything about me and the people around me can be dumped as free text, turned into a knowledge graph, and queried in natural language to surface connections nobody typed explicitly.

Topics are open-ended: music making, collections (vinyl, games, books), films and series, favourites, work, hobbies, places and events, across everyone in a realm.

Goals:

1. **Learn graph and RAG by building them**, every layer hand-written, no framework hiding the mechanics.
2. **Capture without friction**: typing a sentence must be enough; structure is the system's job.
3. **Find hidden connections**: shared tastes between people, links via external data (a shared actor, producer, label or genre).
4. **Answer questions with provenance**: every answer traces back to the notes it came from.

## Scope

Version 1 is a single-household, self-hosted web app with free-text capture, reviewed extraction into a graph, and natural-language querying.

**In scope for v1**

- Installable PWA from day one, mobile-first, with free-text capture
- Multiple separate realms (family, work, friends), each its own graph, linkable by an admin
- Bulk import from files: CSV (for example a Discogs collection export), Excel sheets and multiple Word documents
- Immutable raw notes as source of truth
- LLM extraction to nodes and edges, with a human review step
- Entity resolution against existing nodes (aliases, nicknames, "I", "dad")
- Enrichment of films, series and music via external IDs (TMDB, MusicBrainz, Discogs)
- Query by chat (agent with graph tools) and plain search
- Graph exploration via the Neo4j Browser

**Out of scope for v1**

- Voice capture
- Live API syncs (Spotify, Letterboxd, Trakt, Discogs API); file exports cover this for v1
- Logins and roles for other people (later version; the v1 data model already stores author, subject and visibility)
- Native mobile app (the PWA covers mobile)
- Community summaries / global search (only if evaluation shows a need)
- Photos and other media

## Users and example questions

The primary user is me (capture, review, query); other people are subjects in the graph and later get their own login with a role (see Access and roles).

The system is done when it can answer questions like these, with sources:

| Type | Example question | Needs |
| --- | --- | --- |
| Shared taste | Which series do my partner and I both like? | Graph: common neighbours |
| Path | How is my sister connected to the music I make? | Graph: shortest path |
| Enriched link | Which films we own share a director with something we liked? | Graph + enrichment |
| Temporal | What was I into musically before 2020? | Edge validity dates |
| Collection | Which records in my collection are on the same label? | Graph + enrichment |
| Fuzzy recall | What was that thing about a band from Ghent? | Vector search over notes |
| Gift ideas | What would my nephew like for his birthday? | Graph + LLM reasoning |
| Discovery | What clusters of interests exist in this realm? | Community detection |

These questions double as the seed of the evaluation set (see Evaluation).

## Architecture

Raw notes flow one way into the graph through extraction and human review; the graph, never the LLM, is the source of answers.

&#91;embedded content: architecture · capture to graph to answers\]

The top row is the write path; the bottom row is the read path, where the agent combines graph traversal with vector search over raw notes.

1. **Capture**: free text in via the PWA, stored unchanged as a `Note` (id, author, text, created\_at, embedding). Bulk imports enter here too (see Bulk import).
2. **Extract**: a queued job sends the note plus the current ontology and candidate existing entities to an LLM, which returns proposed nodes and edges as JSON. Structured imports do not extract rows; their column mapping is recognised from a saved preset or suggested by the extraction model, and I review it before any row is mapped (see Bulk import).
3. **Review**: proposals appear in a review screen; I approve, edit, merge with an existing node, or reject.
4. **Write**: approved items are written to Neo4j, each edge pointing back to its source note or import row.
5. **Enrich**: works with an external ID trigger a job that pulls related entities (directors, cast, labels, genres) from external APIs.
6. **Query**: a chat endpoint where a local LLM uses graph tools and vector search to answer.

Because notes are immutable, the whole graph can be rebuilt from scratch when the extraction prompt or ontology improves.

**Tech stack**

| Layer | Choice | Why |
| --- | --- | --- |
| App | Laravel on PHP 8.5 | Known stack; queues, auth, UI |
| Relational data | PostgreSQL | Users, realms, notes table, import batches, settings and model providers |
| Frontend | PWA: web manifest + service worker | Installable on phone; capture works offline and syncs later. Needs HTTPS, also on the home network (mkcert or Tailscale) |
| Jobs | Redis queues | Extraction, imports and enrichment run async |
| Graph + vectors | Neo4j (Community) | Schemaless, Cypher path queries, built-in vector index, visual browser |
| PHP driver | laudis/neo4j-php-client | Bolt protocol client for PHP |
| File parsing | PhpSpreadsheet (CSV, Excel), PhpWord or Pandoc (Word) | Read imports server-side |
| Embeddings | Local model via Ollama; an external embeddings provider (for example Voyage AI) can be added later as a driver | Local by default; external is opt-in |
| Extraction LLM | Local model via Ollama, structured JSON output; optionally an external provider (for example Claude or a model via OpenRouter) | Local by default; external is opt-in |
| Query LLM | Local model with tool calling via Ollama; optionally an external provider (for example Claude or a model via OpenRouter) | Local by default; external is opt-in |
| Model providers | Provider factory with a few drivers, providers managed in the admin (see Model providers) | A new service is configuration, not code |
| Tests | Pest | TDD for the core components (see Engineering principles) |
| Hosting | Now: own Fedora workstation (NVIDIA RTX A1000, 6 GB VRAM), Docker Compose. Later: private, shielded Ubuntu VPS, same Compose stack | Local first; the move is a deploy, not a rebuild |

## Data model

A small fixed core ontology keeps the graph queryable; new types are proposed by the LLM but only added after approval.

**Node labels**

| Label | Examples | Key properties |
| --- | --- | --- |
| Person | Me, family, friends, colleagues | name, aliases\[\], birth\_year |
| Work | Film, series, album, track, book, game | title, kind, year, external\_ids{} |
| Artist | Musician, band, director, actor, author | name, kind, external\_ids{} |
| Activity | Making music, cycling, collecting | name |
| Collection | My vinyl collection | name, owner |
| Place | City, venue, holiday spot | name, country |
| Event | Concert, holiday, birthday | name, date |
| Organization | Employer, record label, club | name, kind, external\_ids{} |
| Genre | Trip-hop, sci-fi | name |
| Note | Raw input | text, created\_at, embedding |

**Relationship types**

`LIKES`, `DISLIKES`, `OWNS`, `WATCHED`, `LISTENS_TO`, `PLAYS` (instrument or game), `DOES` (activity), `MADE` (artist to work), `APPEARS_IN`, `PART_OF` (work to collection), `HAS_GENRE`, `RELEASED` (record label to work), `WORKS_AT`, `ATTENDED`, `LIVES_IN`, and relations between people `PARENT_OF`, `PARTNER_OF`, `SIBLING_OF`. Every non-Note node also has `MENTIONED_IN` to its source notes.

**Metadata on every extracted edge**

| Property | Purpose |
| --- | --- |
| source\_note\_id | Provenance: why the graph knows this |
| valid\_from / valid\_to | Temporal validity; old facts are closed, never overwritten |
| confidence | LLM confidence 0 to 1, shown during review |
| status | proposed, approved, rejected |
| origin | user (from a note) or enrichment (from an external API) |

Keeping `origin` separate matters: answers can show whether a link is something a person said or something an external database added.

## Realms

Ithildin holds several separate graphs, called realms (for example family, work, friends); each user has their own set of realms, and an admin can link realms together.

- **Per user**: realms are assigned per user, so my realms (family, work, friends) can differ from another user's (family, sports club). A realm can be shared by several users, each with their own role in it.
- **Storage**: Neo4j Community has one user database (multiple databases are an Enterprise feature), so realms are partitions in one database: every node and edge carries `realm_id`, and the query layer filters on it exactly like it filters on visibility.
- **Isolated by default**: a person appearing in two realms (me, in family and work) is a separate node in each, and no edges cross realms.
- **Linking**: a global admin can link two realms. Matching entities in linked realms are then joined with `SAME_AS` edges (reviewed like any other proposal), and queries can traverse across the link.
- **Linking never widens access**: a traversal only crosses into a realm the caller is a member of, with the caller's role in that realm.
- **Capture and import**: every note and import belongs to exactly one realm; the PWA has a realm switcher and a default realm.
- **Settings per realm**: model providers can differ per realm, for example everything local for family, an external model allowed for work.
- **Vector search and evaluation** run per realm (or across linked realms); each realm can have its own eval set.

## Extraction and entity resolution

Extraction is a structured-output LLM call constrained by the ontology; resolution against existing nodes happens before the LLM sees the note, not after.

**Extraction call**

1. Embed the note and run a fulltext + vector lookup for candidate existing entities (names, aliases).
2. Send the LLM: the note, the author, the ontology (allowed labels and relationship types), and the candidate list with their ids.
3. The LLM returns JSON validated against a schema: `nodes[]` (existing id or new, label, properties), `edges[]` (from, type, to, valid\_from, confidence), `new_types[]` (proposals only).
4. Pronouns and roles ("I", "my sister", "dad") resolve via the author and the relations already in the realm.

**Review workflow**

- Per note: a list of proposed nodes and edges, with confidence and a suggested match for each new node.
- Actions: approve, edit, merge into existing node (adds the name as alias), reject.
- Later optimisation: auto-approve edges above a confidence threshold between already-known nodes.

**Ontology governance**

- Relationship synonyms are mapped, not added (`ENJOYS` and `IS_FAN_OF` become `LIKES`).
- New labels or types require explicit approval and a short description, stored in an `ontology` config file under version control.
- A periodic check lists rarely used types and near-duplicate nodes as merge candidates.

## Bulk import

Files are imported in two ways: structured rows are mapped to the ontology without an LLM, documents are split into notes and go through normal extraction.

| Input | Example | Route |
| --- | --- | --- |
| CSV | Discogs collection export | Structured: column mapping |
| Excel | Sheet of films watched, a game collection | Structured: column mapping, one sheet at a time |
| Word (multiple files) | Old notes, a music diary, a family history | Unstructured: split per heading or paragraph into notes, then extraction |
| PDF (text PDFs, multiple files) | A scanned-in letter archive with a text layer, a printed manual | Unstructured: split per page and paragraph into notes, then extraction; scans without text are refused (no OCR) |

**Structured route (CSV, Excel)**

1. Upload the file; the app shows the headers and the first rows.
2. If the headers contain every column a saved preset maps, that preset is applied and the page says "Recognised as preset". Otherwise the extraction model suggests a mapping from the headers, up to 10 sample rows (cells cut to 200 characters), the ontology, the external id sources and the graph candidates (my linked person, my collections, existing nodes that match sample values, only those I may see). The suggestion pre-fills the mapping form with a description and a reason per column; nothing is written from it until I accept it. Mapping a Discogs export by hand works the same way: artist to `Artist`, title to `Work` (kind album), label to `Organization`, release id to `external_ids.discogs`, and every row gets `OWNS` and `PART_OF` my vinyl collection.
3. I check and change the mapping in the form, or use "Suggest again"; then I save it as a reusable preset ("Discogs collection").
4. Rows become proposals deterministically, without an LLM; entity resolution still matches artists and labels to existing nodes.
5. Review per batch, not per row: a summary like "412 new works, 37 matched to existing, 5 conflicts", with only the conflicts and new artists to check by hand.

**Unstructured route (Word)**

Each document is split into chunks of manageable size, each stored as a `Note` with the file name and position as metadata, then queued for the normal extraction and review flow. DOCX and PDF files share one upload; a PDF is read with `pdftotext` (poppler-utils), chunks never span pages, and a PDF without a text layer is rejected.

**Rules for every import**

- An `ImportBatch` record (file, preset, status, counts); every node and edge it creates carries `import_batch_id`, so a whole batch can be undone.
- Idempotent: rows are deduplicated on external ID or a row hash, so re-importing an updated export only adds what changed.
- Large files run as queued jobs with a progress indicator in the PWA.

## Retrieval and querying

Questions go to a local LLM with a small set of read-only tools; it chooses between graph traversal and vector search per question, and every answer cites nodes and notes.

**Agent tools**

| Tool | Does |
| --- | --- |
| find\_entity(name) | Fulltext + alias lookup, returns candidate nodes |
| get\_neighbors(id, types?, depth?) | Neighbouring nodes and edges, depth 1 to 2 |
| shortest\_path(a, b) | How two nodes are connected |
| common\_neighbors(a, b, type?) | Shared likes, shared artists, shared genres |
| search\_notes(query) | Vector + fulltext search over raw notes (hybrid, merged with RRF) |
| run\_cypher(query) | Read-only Cypher, with a read-only DB user and a row limit |

**Plain search**: a search box that runs `find_entity` and `search_notes` without an LLM and shows results with links into the graph.

**Graph view**: the Graph page (`/explore`) draws the active realm as the user may see it. It uses the same permission filter as the agent tools, so it never shows notes, `MENTIONED_IN` or `SAME_AS` edges, edges of another user's private note, or anything of another realm (unlike Neo4j Browser). It starts at a node or at the user's linked person, expands one node at a time ("Show neighbours", at most 100 neighbours), draws the whole realm up to 300 nodes (the best connected ones when there are more), filters per kind and relationship type, shows node and edge details with links, and offers a list view as text. Drawing happens in the browser with Cytoscape.js; the filters run there over data the server already filtered.

**Discovery**: scheduled graph algorithms surface connections nobody asked about. Community detection finds clusters of interests; common-neighbour scoring suggests "you might both like" links. Start with plain Cypher; add the Neo4j Graph Data Science plugin for community detection later, after checking its current licence limits for Community edition.

## Model providers

Every model call goes through one small factory, so a new service such as eu.openrouter.ai is added in the admin, not in code.

**Providers are data, drivers are code**

- A **provider** is a record managed by the global admin: name, driver, base URL, encrypted API key, enabled flag, and where data ends up (local, EU, US). The three v1 providers: "Ollama local", "OpenRouter EU" (`https://eu.openrouter.ai/api/v1`) and "Anthropic" (Claude).
- Each provider has a list of **models** with their capabilities: embeddings (with vector dimension), structured JSON output, tool calling, context size.
- A **driver** knows how to talk to one kind of API. The set stays small; v1 ships three:

| Driver | Covers | Version |
| --- | --- | --- |
| ollama | The local Ollama server | v1 |
| openai\_compatible | Every service with an OpenAI-compatible API: OpenRouter (including its EU endpoint), and later others such as Mistral, vLLM or LM Studio | v1 |
| anthropic | Claude via the Anthropic API | v1 |
| voyage | Voyage AI embeddings, if an external embeddings provider is ever needed | Later |

Ollama is not a special case: it runs through the same factory as every other provider. "Ollama local" is simply the provider that is seeded on install and set as the default for every role. A new service that speaks an OpenAI-compatible API needs only a new provider record. A new driver is written only for a service with its own API.

**Factory**

1. Code asks for a client by role and realm, never for a vendor: "the extraction model for Family".
2. The factory reads the realm's setting for that role (falling back to the defaults), loads the provider and model, and returns a client for that driver.
3. The client implements the interface for the role: embeddings, structured chat (extraction) or chat with tools (query). The rest of the app does not know which provider is behind it.

**Admin**

- Add, edit, test (a connection check and a short sample call) and disable providers; add models with their capabilities.
- Per role, only models with the right capability can be picked: tool calling for query, embeddings for embeddings.
- The "leaves this machine" notice per role is derived from the provider's data location. For a router such as OpenRouter it also states that the request is forwarded to an upstream model host, whose data policy applies.
- A provider that is in use cannot be deleted, only disabled; realms that use it fall back to the defaults.

## Privacy and security

Realms describe real people, including children in a family realm, so for now everything runs on my own machine and no note or graph data goes to an external LLM unless I switch one on in settings.

- **Runs locally now**: Docker Compose on my own machine (Laravel, Neo4j, Redis, Ollama), nothing exposed to the internet.
- **Later on a private VPS**: a shielded Ubuntu VPS running the same Compose stack, Ollama included. Only reachable via VPN (Tailscale or WireGuard), firewall closed to the public, SSH by key only.
- **Local by default**: embeddings, extraction and querying use local models via Ollama, also after the move. No note text or graph data leaves my infrastructure unless an external provider is switched on.
- **One LLM interface in code**: a settings page picks the provider and model per role (embeddings, extraction, query) from the providers managed in the admin (see Model providers): local Ollama by default, optionally Claude or a model via OpenRouter for extraction and querying. API keys are stored encrypted, the page states per role what data leaves the machine, and every call records which provider and model handled it. Switching the embedding model means re-embedding all notes, because vectors from different models are incompatible.
- **Enrichment is the only outbound traffic**: titles and external IDs go to TMDB, MusicBrainz and Discogs, never notes or personal facts. It can be switched off.
- **Phone access**: the PWA reaches the app over the home network now, and over the VPN later, always with HTTPS.
- **Minimisation**: no health data, documents or addresses of children; notes about others stay factual.
- **Consent**: tell the adults in a realm what is stored and let them see or remove their part.
- **Backups**: encrypted nightly dump of Neo4j and the notes table; restore tested once.

## Access and roles

In a later version other people get a login, access to their own set of realms, and a role per realm; v1 is single-user, but the data model carries realm, ownership and visibility from day one so roles do not require a migration of the graph.

**What counts as "own" data**: everything a person entered (notes they authored and the facts extracted from them) plus everything about them (facts with that person as subject, whoever entered them).

**Private notes**: every note has a visibility, `shared` (default, visible within its realm) or `private`. A private note and the facts from it are visible only to its author and to admins, whatever other roles allow.

| Role | Read | Write |
| --- | --- | --- |
| Reader (own), per realm | Own data in the realm | Nothing |
| Reader (all), per realm | Own data plus all shared data in the realm | Nothing |
| Contributor, per realm | Own data plus all shared data in the realm | Own notes and imports in the realm |
| Realm admin, per realm | Everything in the realm, including private notes | Everything in the realm, plus review and members |
| Admin (global) | All realms | Everything, plus creating and linking realms, settings, model providers and users |

**Enforcement**

- Permissions are enforced in the query layer, never in the prompt: every tool call filters on the caller's role before the LLM sees anything.
- Edges inherit visibility from their source note; shared nodes (a film two people like) stay visible, but only through edges the caller may see.
- Vector search over notes applies the same filter.
- `run_cypher` is admin-only; other roles use the fixed, filtered tools.

**Review and corrections**

- Extraction proposals from a note can be reviewed by its author and by any admin.
- A member can correct a fact about themselves that someone else entered: the correction becomes a new note, and the old edge is closed with `valid_to` rather than deleted.
- A member can also hide such a fact: the edge then becomes visible only to that member and to admins.

## Engineering principles

Core components are built test-first and every concept lives in one place; not everything needs a test, but everything the graph's trustworthiness depends on does.

**Test-driven development for the core**

The test is written first, then the code until it passes. This applies to the core components:

| Component | What the tests pin down |
| --- | --- |
| Permission and realm filtering | Every tool and search returns only what the caller's role, realm membership and note visibility allow; linked realms never widen access |
| Extraction pipeline | Schema validation of LLM output, ontology checks, synonym mapping, rejection of unknown types |
| Entity resolution | Candidate lookup, alias and role resolution ("I", "dad"), merge behaviour |
| Graph writes | Provenance on every edge, `realm_id` on every node and edge, closing edges with `valid_to` instead of overwriting |
| Bulk import | Column mapping, deduplication on external ID or row hash, idempotent re-import, undo per batch |
| Model provider factory and drivers | Resolving role and realm to the right client, fallback to defaults, capability checks, request and response mapping per driver |
| Agent tools | Each of the six tools, including the read-only guard and row limit on `run_cypher` |
| Enrichment | Only titles and external IDs go out, depth limited to 1 hop, `origin` set to enrichment |

**No test required** for thin layers without their own logic: views and layout, simple admin CRUD screens, configuration and wiring. If such a layer gains logic, that logic moves into a tested class.

**Quality over coverage**

There is no coverage target. A percentage says which lines ran, not whether the behaviour is right; a smaller set of sharp tests beats a full report of shallow ones.

- Tests describe behaviour, not implementation: they assert what a component promises (who may see an edge, what an import adds on a second run), so a refactor does not break them.
- The cases that matter most are the unhappy ones: a permission leak across realms or private notes, malformed or partial LLM JSON, an unknown relationship type, a duplicate row, a provider that times out.
- Test names read as a specification of the component.
- Fake only what is outside the app (LLMs, external APIs); do not mock the app's own classes, or the test ends up proving only that the mocks were called.
- Every bug found in a core component first gets a failing test that reproduces it, then the fix.
- A test that never fails or only restates the code is removed rather than kept for the number.

**How tests run**

- Unit tests never call a real LLM or external API: drivers are tested against faked HTTP responses, and the rest of the app against a fake client from the factory.
- Tests that touch Neo4j or PostgreSQL run against throwaway databases in the Docker Compose stack.
- LLM quality is not a unit test concern: it is measured by the eval set (see Evaluation).

**DRY**

- One implementation per concept: one model provider factory, one permission filter used by every tool, search and screen, one write path into the graph for notes, imports and enrichment alike.
- The ontology (labels, relationship types, synonyms) is defined once, in the ontology config file, and read by extraction, import mapping, validation and review.
- Shared behaviour is extracted when it is actually repeated, not in advance: maintainability over speculative abstraction.

## Roadmap

Six phases, each usable on its own and each with one clear learning goal; move on only when the phase's eval questions pass.

1. **Notes + RAG baseline**. Deliverable: PWA shell with capture form, notes table, the provider factory with the ollama driver, local embeddings, vector search over notes, a local LLM answers from top-k notes. Learn: chunking, embeddings, similarity search, why plain RAG fails on relational questions.
2. **Hand-built graph**. Deliverable: Neo4j in Docker, core ontology, manually entered people, plus CSV and Excel import with column mapping (first test: the Discogs collection export). Learn: Cypher, modelling nodes vs properties vs edges, path queries.
3. **LLM extraction + review**. Deliverable: extraction job with JSON schema, review screen, approved items written to Neo4j, Word documents imported through the same pipeline. Learn: structured output, prompt design, how noisy extraction really is.
4. **Entity resolution + temporal edges**. Deliverable: candidate lookup before extraction, merge action, aliases, valid\_from/valid\_to. Learn: the hardest part of GraphRAG in practice.
5. **Agentic querying**. Deliverable: chat with the six tools, cited answers, plain search, the openai\_compatible and anthropic drivers, admin for providers and models, settings page for model per role. Learn: tool design, when the agent picks graph vs vectors.
6. **Enrichment + discovery**. Deliverable: Discogs enrichment first (matching the CSV import), then TMDB and MusicBrainz, common-neighbour suggestions, community detection. Learn: graph algorithms, mixing user and external facts.

## Evaluation and success criteria

A fixed set of 30 questions with known answers and source notes is the yardstick for every change to prompts, ontology or retrieval.

- **Eval set**: 30 questions spread over the eight types in Users and example questions, each with expected answer and expected source notes or nodes. Stored as a file in the repo, run by an artisan command.
- **Retrieval**: recall@k of expected sources, per question type.
- **Answers**: correct, partially correct or wrong, judged by me (LLM-as-judge optional later).
- **Extraction**: per batch of reviewed notes, the share of proposals approved without edits, and the number of duplicate nodes created.
- **Learning goal met** when I can explain, per eval question, why the agent chose graph or vectors and why it got the answer right or wrong.

Targets are set after phase 1 produces a baseline, not before.

## Risks and open questions

The main risk is a graph that fills with duplicates and vague edges until it stops being trustworthy; review and resolution are the mitigation.

| Risk | Mitigation |
| --- | --- |
| Duplicate entities | Candidate lookup before extraction, merge action, aliases |
| Ontology drift | Fixed core, synonym mapping, approval for new types |
| Review fatigue | Batch review, auto-approve high-confidence edges on known nodes |
| A bulk import floods the graph with errors | Batch summary review, import\_batch\_id on everything, undo per batch |
| Contradictions over time | Close edges with valid\_to instead of overwriting |
| Weak extraction by local models | Small focused prompts, strict JSON schema, review step catches errors; compare models on the eval set |
| Unreliable tool calling by local models | Few, simple tools; fallback to a fixed pipeline (search plus 1-hop graph expansion) without an agent |
| Local hardware too slow | With 6 GB VRAM: embeddings are no problem, but extraction and query need small quantized models (roughly 3 to 8B) with modest context. Jobs run async, overnight if needed; per role an external model can be switched on in settings |
| A VPS without GPU makes local LLMs slow | Measure tokens per second on my machine first, then size the VPS (RAM, CPU or GPU) to the chosen models |
| Enrichment floods the graph | Limit enrichment depth to 1 hop and mark origin |
| An external provider or router keeps or reuses note text | Off by default; the admin shows per provider where data ends up; prefer EU endpoints and providers with zero data retention; every call is logged with provider and model |
| Provider APIs differ in subtle ways (JSON mode, tool calling) | Capabilities stored per model, a test call in the admin, and model choices compared on the eval set |

**Decided**

- Scope: a personal knowledge graph, not only for family; data is split into separate realms per user, linkable by an admin.
- Hardware: Fedora workstation with NVIDIA RTX A1000 (6 GB VRAM) now, private Ubuntu VPS later.
- Access: own logins with roles per realm in a later version, including private notes (see Access and roles).
- Review: proposals are reviewed by the note's author and by admins.
- Corrections: members can correct or hide facts about themselves entered by others.
- Enrichment: Discogs first.
- Graphiti: not used or compared; Ithildin is a fully own build.
- Model providers: one factory for every model call, Ollama included; providers and models are managed in the admin; v1 supports Ollama, OpenRouter (EU endpoint, via the openai_compatible driver) and Claude.
- Stack: Laravel on PHP 8.5, PostgreSQL for relational data.
- Engineering: TDD for the core components, DRY throughout; thin layers without their own logic need no tests (see Engineering principles).
- Test framework: Pest.

**Open questions**

- [ ] Which local models per role? Choose on the eval set, within 6 GB VRAM.
- [ ] Is "realm" the right name, or something else (space, vault)?
