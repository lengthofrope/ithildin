# PRD-007: Agentic querying and model providers

**Created:** 2026-12-04
**Status:** Approved
**Author:** Bas de Kort
**Source:** docs/briefing/ithildin-project-briefing.md (Roadmap phase 5, Retrieval and querying, Model providers, Privacy and security, Access and roles: Enforcement); docs/design/ (Ask, Desktop-Home, Admin-Models)

## Problem Statement

Plain RAG cannot answer "which series do my partner and I both like?" or "how is my sister connected to the music I make?". A query model with a few graph tools can, if it chooses well between traversal and vector search, and if every answer cites the nodes and notes behind it. Local models are not always reliable at tool calling, so there must be a fixed fallback, and some realms may opt in to a stronger external model, which must be a setting with a clear privacy notice, not a code change.

## In Scope

- **Six agent tools**, read-only, each going through the permission filter before results reach the model:
  - `find_entity(name)`: fulltext and alias lookup, returns candidate nodes.
  - `get_neighbors(id, types?, depth?)`: neighbouring nodes and edges, depth 1 to 2.
  - `shortest_path(a, b)`: how two nodes are connected.
  - `common_neighbors(a, b, type?)`: shared likes, artists, genres.
  - `search_notes(query)`: hybrid vector and fulltext search over notes, merged with Reciprocal Rank Fusion.
  - `run_cypher(query)`: global admin only, read-only database user, row limit.
- **Agent loop**: own code that runs the query model with tool calling, executes tool calls, and stops at a maximum number of steps. The answer cites the nodes and notes it used; each citation shows whether a fact came from a person (`origin` user) or from enrichment.
- **Fallback pipeline**: when the query model has no tool-calling capability, or the agent fails or exceeds its step limit, a fixed pipeline (search plus 1-hop graph expansion) answers instead, and the answer says so.
- **Ask screen** with chat history per session and cited sources; **plain search**: a search box that runs `find_entity` and `search_notes` without an LLM and links results into the graph.
- **Drivers**: `openai_compatible` (OpenRouter EU at `https://eu.openrouter.ai/api/v1` and other OpenAI-compatible services) and `anthropic` (Claude), next to `ollama`. Each implements the role interfaces it supports: embeddings, structured chat, chat with tools.
- **Provider admin** (design: Admin-Models): add, edit, test (connection check plus a short sample call), enable and disable providers; API keys stored encrypted; data location per provider (local, EU, US). Models per provider with capabilities (embeddings with dimension, structured output, tool calling, context size).
- **Settings per role and realm**: defaults per role, overridden per realm. Only models with the right capability can be picked for a role. A realm can be set to "local models only", which blocks any external provider for that realm whatever the defaults say.
- **"Leaves this machine" notice** per role, derived from the provider's data location; for a router such as OpenRouter it also states that the request is forwarded to an upstream host whose policy applies.
- **In-use providers**: a provider in use cannot be deleted, only disabled; realms using it fall back to the defaults.
- **Embedding model switch**: changing a realm's embeddings model warns that its notes will be re-embedded and queues the re-embedding (PRD-002 command).
- **Recent calls**: the call log from PRD-002 shown in the admin (when, realm, role, provider, model, duration).
- **Measure tokens per second**: an admin action that times a fixed prompt on the local Ollama model, to size the later VPS.
- **Eval**: all eight question types run through the agent; the eval run records per question whether the agent used graph tools, vectors or the fallback.

## Out of Scope

- Enrichment and discovery (PRD-008).
- The `voyage` driver.
- Writing through agent tools; every tool is read-only.
- Fine-tuning or training models.

## User Roles

| Role | Goals | Key Interactions |
|------|-------|------------------|
| Any member with a login | Ask questions and get answers with sources they may see | Ask screen, plain search |
| Global admin | Choose models per role and realm, add providers, query with raw Cypher | Admin-Models, `run_cypher` |

## Acceptance Criteria

1. **Each tool behaves as specified**: per tool, a test on a fixture graph returns the expected nodes, edges or path; `get_neighbors` refuses a depth above 2.
2. **Tools respect permissions**: per tool, role-matrix tests show no nodes, edges or notes from other realms, private notes of others, or hidden facts; `common_neighbors` and `shortest_path` never route through an edge the caller cannot see.
3. **`run_cypher` guard**: a non-admin call is refused; a write query (`CREATE`, `MERGE`, `DELETE`, `SET`, procedure calls that write) fails because the database user is read-only; results are cut at the row limit and say so.
4. **Hybrid search with RRF**: for a fixture where vector and fulltext rank different notes first, `search_notes` returns the RRF-merged order; a note found by only one method is still returned.
5. **Citations**: every answer lists the cited nodes and notes; each is visible to the caller and was returned by a tool call in that answer; citations mark `origin` user or enrichment.
6. **Fallback**: with a query model without tool calling, or an agent that exceeds the step limit, the fixed pipeline answers and the answer states that the fallback was used.
7. **Plain search needs no LLM**: plain search returns entities and notes while the query client is faked to fail.
8. **Driver mapping**: `openai_compatible` and `anthropic` map embeddings (where supported), structured chat and tool calls to their APIs and back, tested against faked HTTP; error responses and timeouts become typed exceptions.
9. **Capability checks**: selecting a model without tool calling for the query role, or without embeddings for the embeddings role, is refused in the settings.
10. **Realm overrides and local-only**: a realm override wins over the default; a realm marked "local models only" cannot be set to an external provider, and the factory refuses to return an external client for it even if the database says otherwise.
11. **Leaves this machine**: the settings page shows per role whether data leaves the machine and where to; for OpenRouter it also names the upstream forwarding.
12. **Provider test**: "Test" on a provider runs a connection check and a sample call and shows the result; a wrong API key shows a clear error.
13. **Keys encrypted**: API keys are stored encrypted and never shown again in full after saving.
14. **Disable instead of delete**: deleting a provider in use is refused; disabling it makes the affected realms fall back to the defaults.
15. **Embedding switch re-embeds**: changing a realm's embeddings model queues re-embedding of that realm's notes, and search uses the new vectors only after it finishes.
16. **Eval**: an eval run over all eight question types records per question which tools were called, and compares with the previous runs.

## Constraints

- No agent or GraphRAG framework; the loop, tool schemas and prompt are own code.
- Permissions are applied inside the tools, never in the prompt.
- External providers are off by default; every model call is logged with provider and model.
- Drivers stay few: a new OpenAI-compatible service is a provider record, not code.

## Dependencies

| Dependency | Impact | Status |
|------------|--------|--------|
| PRD-006 Entity resolution and temporal edges | Tools query a graph full of duplicates and without validity | pending |
| A local query model with tool calling within 6 GB VRAM | Fallback pipeline only | pending |
| OpenRouter and Anthropic accounts (optional) | Only the local provider can be tested for real | pending |

## Success Metrics

| Metric | Target | How to Measure |
|--------|--------|----------------|
| Correct answers per question type | Better than the PRD-002 RAG baseline on Shared taste, Path and Collection | `ithildin:eval`, judged by hand |
| Learning goal | Can explain per eval question why the agent chose graph or vectors | Eval run notes |
| Fallback rate with the local model | Recorded per run | Eval run tool log |

## Changelog

| Date | Change | Reason |
|------|--------|--------|
| 2026-12-04 | Initial draft | n/a |
