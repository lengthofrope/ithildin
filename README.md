# Ithildin

*Hidden connections, revealed in the right light.*

Ithildin is a self-hosted personal knowledge graph. Anything about you and the people around you goes in as plain text; Ithildin turns it into a graph, and you can ask questions in natural language to find connections nobody typed in. Every answer links back to the notes it came from.

The name comes from Tolkien: the moon-silver used for the inscription on the Doors of Durin, which only shows under starlight or moonlight.

> **Status:** design phase. This repository holds the project briefing and the UI design; the application has not been built yet.

![Capture, review, ask and import on mobile](docs/design/screenshots/main.png)

## What it does

- **Capture without friction.** Type a sentence in the installable PWA, even offline. Ithildin takes care of the structure.
- **Reviewed extraction.** A local LLM proposes nodes and edges from each note. You approve, edit, merge or reject them before anything is written to the graph.
- **Realms.** Separate graphs for, say, family, work and friends. An admin can link realms; linking never gives anyone more access.
- **Bulk import.** CSV (such as a Discogs collection export) and Excel go in through a column mapping, and Word documents are split into notes. Imports are reviewed per batch, and you can undo a whole batch.
- **Enrichment.** Films, series and music are linked to external data from Discogs, TMDB and MusicBrainz, so shared directors, labels or genres show up.
- **Ask with sources.** A chat agent with read-only graph tools and hybrid vector search over your notes. There is also plain search without an LLM.
- **Local first.** Embeddings, extraction and querying run on local models through Ollama. External providers (Claude, OpenRouter, any OpenAI-compatible service) are managed in the admin and opt-in, set per role and per realm.

Example questions it should answer: *Which series do my partner and I both like?* · *How is my sister connected to the music I make?* · *Which records in my collection are on the same label?* · *What was that thing about a band from Ghent?*

## Architecture

```
Write path:  Capture ──▶ Extract (LLM, queued) ──▶ Review (human) ──▶ Graph ──▶ Enrich
Read path:   Question ──▶ Agent ──▶ graph tools + vector search ──▶ answer with cited notes
```

- Raw notes are immutable and are the source of truth, so the graph can always be rebuilt from them.
- Every edge records where it came from (source note or import row), when it was valid (`valid_from` / `valid_to`), how confident the extraction was, and whether a person stated it or enrichment added it.
- Permissions are enforced in the query layer, never in the prompt.

## Tech stack

| Layer | Choice |
| --- | --- |
| App | Laravel on PHP 8.5 |
| Relational data | PostgreSQL |
| Graph and vectors | Neo4j Community via `laudis/neo4j-php-client` |
| Queues | Redis |
| Frontend | PWA (web manifest + service worker) |
| File parsing | PhpSpreadsheet, PhpWord |
| LLMs and embeddings | Provider factory, managed in the admin: Ollama (local, default); Claude and OpenRouter (EU) supported from the start, other OpenAI-compatible services by configuration |
| Tests | Pest |
| Runtime | Docker Compose; first a local workstation, later a VPN-only VPS |

## Design

The UI uses a night-only palette, moon-silver on deep ink, built on the Mithril design system (Philosopher headings, Outfit body). The full design export is in [docs/design/](docs/design/); to open it in a browser, run `python3 -I -m http.server` in that folder and open any `.dc.html` file.

### Mobile

| Capture | Review | Ask | Import |
| --- | --- | --- | --- |
| ![Capture](docs/design/screenshots/main.png) | ![Review proposals](docs/design/screenshots/review.png) | ![Ask with sources](docs/design/screenshots/ask.png) | ![Import batch](docs/design/screenshots/import.png) |

### Desktop

![Desktop home](docs/design/screenshots/desktop-home.png)

![Desktop review](docs/design/screenshots/desktop-review.png)

### Admin

![Users and roles](docs/design/screenshots/admin-users.png)

![Model providers](docs/design/screenshots/admin-models.png)

![Realms](docs/design/screenshots/admin-graphs.png)

### Sign in

| Sign in | Mobile |
| --- | --- |
| ![Sign in](docs/design/screenshots/login.png) | ![Sign in on mobile](docs/design/screenshots/login-mobile.png) |

| Second step: code | Second step: security key |
| --- | --- |
| ![Sign in with a code](docs/design/screenshots/login-mfa.png) | ![Sign in with a security key](docs/design/screenshots/login-key.png) |

## Roadmap

1. **Notes + RAG baseline:** PWA capture, local embeddings, vector search, answers from the top-k notes.
2. **Hand-built graph:** Neo4j, the core ontology, and CSV/Excel import with column mapping.
3. **LLM extraction + review:** extraction against a JSON schema, a review screen, and Word import.
4. **Entity resolution + temporal edges:** candidate lookup, merging, aliases, and validity dates.
5. **Agentic querying:** chat with graph tools, cited answers, and provider settings.
6. **Enrichment + discovery:** Discogs, TMDB and MusicBrainz, plus common-neighbour suggestions and community detection.

A phase is done when it passes a fixed evaluation set of 30 questions with known answers and sources.

See the [project briefing](docs/briefing/ithildin-project-briefing.md) for the full scope, data model, roles and risks.
