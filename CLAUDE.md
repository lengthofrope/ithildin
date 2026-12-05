# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project status

Ithildin is a self-hosted personal knowledge graph: free-text notes are captured, turned into a Neo4j graph through LLM extraction plus human review, and queried in natural language with cited sources.

Laravel 13 on PHP 8.5 at the repository root, run in Docker Compose (FrankenPHP serves HTTPS on the LAN). Setup from scratch: [docs/operations/setup.md](docs/operations/setup.md). Every command goes through the `Makefile` (`make help` lists them):

| Task | Command |
|------|---------|
| Start / stop the stack | `make up` / `make down`; health with `make ps` |
| Rebuild after image or migration changes | `make rebuild` (down if running, build, up until healthy, migrate) |
| Logs, shell | `make logs S=app`, `make shell` |
| Artisan, Composer, npm | `make artisan migrate:status`, `make composer require foo/bar`, `make npm install`; options after `--` (`make artisan -- migrate --seed`); anything with `=` only through `CMD="route:list --path=up"` |
| Migrations (also applies the Neo4j constraints and indexes via `ithildin:graph-schema`) | `make migrate` |
| Frontend assets (Vite; `/`, `/offline` and `/sw.js` need `public/build`) | `make assets` installs and builds; `make npm run build` for any other npm command |
| Full test suite (Pest, throwaway `ithildin_test` + `neo4j-test`) | `make test` (= `docker compose --profile test run --rm test`) |
| TypeScript unit tests (Vitest, `fake-indexeddb`) | `make test-js` |
| Single test or file | `make test-filter F="HealthTest"` |
| ANVIL lane tests (own database `ithildin_test_{SLOT}`, never recreates shared containers) | `make test-lane-dbs` once, then `make test-lane SLOT=1 F="HealthTest"` |
| Encrypted backup, restore | `make backup`, `make restore TS=20261204-030000` (`FORCE=1` replaces non-empty databases); see [docs/operations/backup-restore.md](docs/operations/backup-restore.md) |
| New `.env`, LAN certificate | `make init-env HOST=lpt-bdk.local IP=192.168.1.52`, `make certs` |
| GPU check | `make gpu` |
| Pull the models of the enabled Ollama providers | `make models` |
| Eval run (realm "Eval"), judge, compare | `make eval` (through the agent, with its tool log and fallback reason per answer; `BASELINE=1` marks it the baseline, `RAG=1` asks through plain RAG), `make artisan ithildin:eval-judge 4`, `make artisan ithildin:eval-report 4`; see [docs/operations/models-and-eval.md](docs/operations/models-and-eval.md) |
| Rebuild the note graph, re-embed after a model change | `make rebuild-notes` (`REALM=3` for one realm), `make reembed MODEL=nomic-embed-text` |
| Rebuild the ontology graph from note facts and approved import rows | `make rebuild-graph` (`REALM=3` for one realm) |
| Embed entity names and aliases for candidate lookup (also queued after every graph write) | `make embed-entities` (`REALM=3` for one realm); needed once after upgrading and after changing a realm's embeddings model |
| Look for duplicate nodes and rare relationship types (runs daily at 03:30) | `make duplicate-check` (`REALM=3` for one realm); results on Admin > Merge candidates |
| Queue a new extraction for every capture and import note of a realm | `make reextract REALM=3`; the `queue-extraction` worker (own Redis connection, `--queue=extraction`) runs them, see [docs/operations/models-and-eval.md](docs/operations/models-and-eval.md) |
| Queue the enrichment of every work and artist with an external id in a realm (after switching enrichment on; reviewed writes queue it automatically) | `make enrich REALM=3` (`RETRY=1` also re-queues failed and skipped ones); the `queue` worker (`--queue=default,enrichment`) runs them, see [docs/operations/enrichment-and-discovery.md](docs/operations/enrichment-and-discovery.md) |
| Recompute discovery suggestions and interest clusters of the realms (runs daily at 04:00) | `make discover` (`REALM=3` for one realm); a failing realm keeps its old rows, see [docs/operations/enrichment-and-discovery.md](docs/operations/enrichment-and-discovery.md) |

Never run Pest on the host: the suite only works inside the `test` profile, which cannot reach the development database or the `neo4j` host.

- [docs/briefing/ithildin-project-briefing.md](docs/briefing/ithildin-project-briefing.md) is the source of truth for scope, data model, roles and roadmap. Read the relevant section before designing anything.
- [docs/design/](docs/design/) is an exported design canvas (13 artboards: mobile Capture/Review/Ask/Import, desktop Home/Review, admin Users/Models/Realms, sign-in with MFA and security keys). View it with `python3 -I -m http.server` inside that folder and open a `.dc.html` file. `_runtime/` is the viewer, not design.
- Design system: [docs/design/theme.css](docs/design/theme.css) is the Ithildin night-only palette layered on the Mithril design system ([docs/design/ds/mithril/tokens.json](docs/design/ds/mithril/tokens.json), Philosopher headings, Outfit body). Reuse these tokens; do not invent new colours.

## Planned stack

Laravel on PHP 8.5, PostgreSQL for relational app data (users, realms, notes table, import batches, settings), PWA (manifest + service worker, offline capture, HTTPS also on the LAN), Redis queues, Neo4j Community (graph and vector index) via `laudis/neo4j-php-client`, PhpSpreadsheet / PhpWord for imports, Ollama for local embeddings, extraction and query LLMs. Everything runs in Docker Compose, first on a Fedora workstation (RTX A1000, 6 GB VRAM, so 3 to 8B quantized models), later on a VPN-only Ubuntu VPS with the same stack.

Goal 1 of the project is learning graph and RAG by hand: **no GraphRAG/agent frameworks** (Graphiti explicitly rejected). Build each layer in own code.

## Architecture invariants

These span multiple components and must hold everywhere:

- **One-way write path**: Capture → Extract (queued LLM job, JSON schema) → Review (human approve/edit/merge/reject) → Write to Neo4j → Enrich. Nothing reaches the graph without review (structured imports use a column mapping instead of the LLM, but are still reviewed per batch).
- **Notes are immutable** and the source of truth; the whole graph must be rebuildable from notes and import rows.
- **Provenance on every edge**: `source_note_id` (or import row), `valid_from`/`valid_to`, `confidence`, `status`, `origin` (`user` vs `enrichment`). Facts are closed with `valid_to`, never overwritten or deleted. Imported items carry `import_batch_id` so a batch can be undone; imports are idempotent (external ID or row hash).
- **Realms are partitions in one Neo4j database** (Community has no multi-db): every node and edge carries `realm_id`. No edges cross realms except reviewed `SAME_AS` links between admin-linked realms, and traversal never enters a realm the caller is not a member of.
- **Permissions live in the query layer, never in the prompt**: every agent tool and vector search filters on realm, role and note visibility (`shared`/`private`) before the LLM sees data. Edges inherit visibility from their source note. `run_cypher` is admin-only, read-only DB user, row-limited. v1 is single-user, but the data model carries author, subject, realm and visibility from day one.
- **Fixed core ontology** (node labels and relationship types in the briefing's Data model). Synonyms map to existing types; new types need approval and live in a version-controlled ontology config file.
- **Entity resolution happens before extraction**: fulltext + vector candidate lookup, candidates passed to the LLM with their ids.
- **One provider factory for every model call**, Ollama included (no special-casing local models). Code asks for a client by role (embeddings, extraction, query) and realm, never by vendor. Providers and their models (with capabilities) are database records managed in the admin; drivers are code and stay few. v1 ships three: `ollama`, `openai_compatible` (OpenRouter EU and similar) and `anthropic` (Claude); `voyage` is a possible later driver. Local Ollama is the seeded default; external providers are opt-in, keys encrypted, every call logs provider and model. Changing the embedding model requires re-embedding all notes.
- **Only enrichment talks to the outside** (TMDB, MusicBrainz, Discogs): titles and external IDs only, never note text; depth limited to 1 hop.
- **Agent tools**: `find_entity`, `get_neighbors`, `shortest_path`, `common_neighbors`, `search_notes` (hybrid vector + fulltext merged with RRF), `run_cypher`. Keep them few and simple; a fixed search + 1-hop pipeline is the fallback when local tool calling is unreliable.

## Testing and DRY

- **TDD with Pest for core components**: write the test first. Core means permission/realm filtering, the extraction pipeline, entity resolution, graph writes (provenance, `realm_id`, temporal closing), bulk import (mapping, idempotency, undo), the provider factory and drivers, the six agent tools and enrichment. The briefing's Engineering principles section has the full table.
- **No test required** for thin layers without their own logic (views, simple admin CRUD, config, wiring). When such a layer gains logic, move it into a tested class.
- **Quality over coverage**: no coverage target. Test behaviour, not implementation; prioritise unhappy paths (permission leaks across realms or private notes, malformed LLM JSON, unknown types, duplicate rows, provider timeouts). Fake only what is outside the app; don't mock the app's own classes. Every core bug gets a reproducing test before the fix. Delete tests that only restate the code.
- Unit tests never hit a real LLM or external API: fake HTTP for drivers, a fake client from the factory elsewhere. Neo4j and PostgreSQL tests use throwaway databases in the Compose stack. LLM quality belongs to the eval set, not unit tests.
- **DRY**: one provider factory, one permission filter for every tool/search/screen, one graph write path for notes, imports and enrichment, and the ontology defined once in its config file. Extract shared code when it is actually repeated, not in advance.

## Makefile

A `Makefile` at the repository root holds every important command (stack up/down, logs, shell, migrations, tests, a single test, certificates, env bootstrap, backup and restore, eval). Keep it current: whenever a command is added, renamed or removed, update the `Makefile` in the same change, and document commands in this file and `docs/operations/` through their `make` target.

## Workflow

Feature work runs through the global skill `/anvil` (`~/.claude/skills/anvil/`): PRDs, plans, ADRs, `UBIQUITOUS_LANGUAGE.md` and `ARCHITECTURE.md` under `docs/anvil/`. `/anvil build` runs a plan back-to-back: phases marked `**Ralph:** yes` are built by a fresh subagent per spec, an Oracle settles open questions (recorded in the plan's decisions table), and every phase ends with `/code-review`. An open plan (`**Status:** In Progress`) shows where work stands. `git push` is denied in [.claude/settings.json](.claude/settings.json).

## Branching and versioning

- **Git flow** (initialised with `git flow init`): `main` holds releases, `develop` is the integration branch, work happens on `feature/*` and `bugfix/*` off `develop`, releases go through `release/*`, urgent fixes on `hotfix/*` off `main`. The version tag prefix is empty, so tags are plain `0.4.1`, not `v0.4.1`.
- **Plans get their own feature branch** off `develop`, named after the plan file: `feature/PLAN-001-foundation` (English kebab-case). ANVIL creates or reuses it with `~/.claude/skills/anvil/scripts/check.sh branch {plan}` and, once the run is complete and you chose "Merge into develop", merges it back with `check.sh finish {plan}` (merge commit, branch deleted). `/anvil commit` commits open work in small, prefixed commits. Never push.
- **Commit prefix from the branch** (`check.sh commit-prefix` prints it): `feature/PLAN-001-...` and `bugfix/PLAN-001-...` give `PLAN-001 | Add realm switcher`; a ticket key works the same (`ICE-704 | ...`); `release/0.4.0` gives `RELEASE 0.4.0 | ...`, `hotfix/0.4.1` gives `HOTFIX 0.4.1 | ...`, `support/0.3` gives `SUPPORT 0.3 | ...`; `develop`, `main` and branches without a key get no prefix.
- **Many small commits** over a few large ones: one commit per green TDD cycle, status change or fix.
- **Semver, but pre-1.0 for as long as it takes**: until the project deliberately declares 1.0.0, versions stay `0.x.y` indefinitely (`0.9.0` is followed by `0.10.0`, never by an automatic `1.0.0`). Bump the minor for new features or breaking changes, the patch for fixes.
- **No backwards compatibility in 0.x**, with one exception: **database migrations**. Code, APIs, config and internal contracts may change freely, but an existing install must always upgrade by running the new migrations without data loss. Never edit or delete a migration that has been in a release; add a new forward migration instead.

## Roadmap and evaluation

Six phases, each must pass its eval questions before moving on: (1) notes + RAG baseline, (2) hand-built graph + CSV/Excel import (Discogs export first), (3) LLM extraction + review + Word import, (4) entity resolution + temporal edges, (5) agentic querying + provider settings, (6) enrichment (Discogs first) + discovery.

The eval set is 30 questions across the eight question types in the briefing, stored as a file in the repo and run by an artisan command; it is the yardstick for any change to prompts, ontology or retrieval.
