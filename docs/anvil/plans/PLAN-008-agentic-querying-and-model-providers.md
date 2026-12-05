# PLAN-008: Agentic querying and model providers

**Created:** 2026-12-05
**Status:** In Progress
**Author:** Bas de Kort
**PRDs:** PRD-007

## PRD References

| PRD | Title | Status |
|-----|-------|--------|
| [PRD-007](../prds/PRD-007-agentic-querying-and-model-providers.md) | Agentic querying and model providers | Approved |

## Problem Statement

Plain RAG cannot answer shared-taste or path questions; a query model with a few permission-filtered graph tools can, if every answer cites the nodes, facts and notes behind it and a fixed pipeline takes over when local tool calling fails (PRD-007). Today the app has one driver (`ollama`), no tool calling, no hybrid note search, no admin for providers or per-role settings, and a factory that cannot keep an external model out of a realm. This plan adds tool calling to the driver contract, the `openai_compatible` and `anthropic` drivers, six read-only agent tools, an own agent loop with citations and a fallback, the Ask chat and plain search, provider administration with encrypted keys, settings per role and realm with "local models only", a safe embedding switch, the recent calls log and an eval run through the agent.

## Acceptance Criteria

1. PRD-007 #1: per tool, a test on a fixture graph returns the expected nodes, edges or path; `get_neighbors` refuses a depth above 2.
2. PRD-007 #2: per tool, role-matrix tests show no nodes, edges or notes from other realms, private notes of others or hidden facts; `common_neighbors` and `shortest_path` never route through an edge the caller cannot see.
3. PRD-007 #3: a non-admin `run_cypher` call is refused; a write query (`CREATE`, `MERGE`, `DELETE`, `SET`, writing procedure calls) fails; results are cut at the row limit and say so.
4. PRD-007 #4: for a fixture where vector and fulltext rank different notes first, `search_notes` returns the RRF-merged order; a note found by only one method is still returned.
5. PRD-007 #5: every answer lists the cited nodes, facts and notes; each is visible to the caller and was returned by a tool call in that answer; each citation marks `origin` user or enrichment.
6. PRD-007 #6: with a query model without tool calling, or an agent that exceeds the step limit, the fixed pipeline answers and the answer states that the fallback was used.
7. PRD-007 #7: plain search returns entities and notes while the query client is faked to fail.
8. PRD-007 #8: `openai_compatible` and `anthropic` map embeddings (where supported), structured chat and tool calls to their APIs and back against faked HTTP; error responses and timeouts become typed exceptions.
9. PRD-007 #9: selecting a model without tool calling for the query role, or without embeddings for the embeddings role, is refused in the settings.
10. PRD-007 #10: a realm override wins over the default; a realm marked "local models only" cannot be set to an external provider, and the factory refuses to return an external client for it even if the database says otherwise.
11. PRD-007 #11: the settings page shows per role whether data leaves the machine and where to; for OpenRouter it also names the upstream forwarding.
12. PRD-007 #12: "Test" on a provider runs a connection check and a sample call and shows the result; a wrong API key shows a clear error.
13. PRD-007 #13: API keys are stored encrypted and never shown again in full after saving.
14. PRD-007 #14: deleting a provider in use is refused; disabling it makes the affected realms fall back to the defaults.
15. PRD-007 #15: changing a realm's embeddings model queues re-embedding of that realm's notes, and search uses the new vectors only after it finishes.
16. PRD-007 #16: an eval run over all eight question types records per question which tools were called, and compares with the previous runs.
17. Constraints: no agent or GraphRAG framework (loop, tool schemas and prompt are own code); permissions inside the tools, never in the prompt; external providers off by default; every model call logged with provider and model; a new OpenAI-compatible service is a provider record, not code; existing installs upgrade by running the new migrations.

## Technical Design

### Approach

**What already exists (reuse, do not rebuild)**

- `app/ModelProviders/`: `ModelClientFactory` (role and realm to model, realm override before default, disabled provider falls back), `DriverRegistry` (bound in `AppServiceProvider` with `ollama`), `OllamaDriver` (embed, chat with JSON schema), `ModelCallLog` (one `model_calls` row per call), `ModelChatClient`, `ModelEmbeddingsClient`, `ModelRole` (with `requiredCapability()`), `ModelCapability`, `DataLocation` (local, eu, us) and typed exceptions (`ModelCallFailed`, `ModelHttpError`, `ModelTimeout`, `ModelResponseInvalid`, `ModelNotConfigured`, `ModelCapabilityMissing`).
- Tables from PRD-002 (`2026_12_04_200000_create_model_provider_tables.php`): `model_providers` (name, driver, base_url, encrypted `api_key` cast and hidden, enabled, data_location), `provider_models` (capability flags, dimensions, context_size, prefixes), `model_role_defaults`, `realm_model_settings`, `model_calls`; "Ollama local" is seeded as default for every role.
- `app/Retrieval/NoteSearch` (exact cosine over permitted `NoteChunk`s of the realm's current embeddings model, ADR-009), `RagAnswerer`, `ContextBudget` (ADR-010), `Answer`, `NoteHit`, `CouldNotAnswer`.
- `app/Graph/NodeSearch` (fulltext `entity_names` index through `PermissionFilter::visibleNode`), `ReadOnlyCypher` with `CypherResult` and `CypherRefused` (plan gate plus rolled-back READ transaction, ADR-013), `GraphConsoleController` (global admin check), `Ontology`.
- `app/Permissions/PermissionFilter` (`notes()`, `cypher()` for edges and chunks, `visibleNode()`, `Validity`), `NoteQueryAudit` (every `Note` query goes through the filter).
- `app/Extraction/CandidateLookup` already merges fulltext and cosine rankings by RRF inline (`RRF_K`); the second use in `search_notes` is the moment to extract it.
- `app/Notes/NoteEmbedder`, `RealmEmbedder`, `app/Graph/NoteGraphWriter`, `ReembedCommand` (`make reembed`), `EmbedEntityNames`.
- `app/Eval/EvalRunner`, `EvalReport`, `EvalRunSummary`, `evals/questions.json` (30 questions, all eight types present), `EvalReportCommand` (compares with the baseline or a given run).
- `AskController`, `resources/views/ask/show.blade.php`, `resources/ts/ask/AskForm.ts`.
- Tests: `tests/Support/FakeModelDriver.php` (scripted chat, token-hash embeddings), `tests/Datasets/RoleMatrix.php`, `tests/Support/RefreshesGraph.php`.
- From PLAN-007 (must be merged first): `<x-page>` (`resources/views/components/page.blade.php`), `<x-empty>`, `_page.scss` form rhythm, and the grouped `NavigationComposer` (groups `realm`, `admin`, `account`). New admin screens use `<x-page>` and add their item to the `admin` group.

**Driver contract with tool calling** (Phase 1, ADR-021)

- `ModelDriver` keeps `check(ModelProvider)` (connection check) and is split into role interfaces a driver implements as far as its API allows: `EmbeddingsDriver::embed()`, `ChatDriver::chat()` (JSON schema optional) and `ToolChatDriver::chatWithTools(model, messages, tools): ToolChatReply`. `OllamaDriver` implements all three; `anthropic` has no embeddings.
- Own, vendor-neutral value objects: `ChatMessage` (system, user, assistant with optional `toolCalls`, tool result with `toolCallId`), `ToolDefinition` (name, description, JSON schema), `ToolCall` (id, name, arguments array) and `ToolChatReply` (content, tool calls). Each driver maps them to its API and back. Ollama has no call ids, so the driver generates them.
- `ChatClient` gains `chatWithTools()` and `supportsTools()`, logged as operation `chat_tools`. The factory no longer refuses a query model without tool calling at runtime (the agent then uses the fallback); selection in the settings still requires it (`ModelRole::requiredCapability()` unchanged). A model flagged for embeddings on a driver without `EmbeddingsDriver` raises `ModelCapabilityMissing`.
- New typed exception `ModelAuthenticationFailed` (HTTP 401 and 403) extends `ModelHttpError`; timeouts stay `ModelTimeout`.

**Drivers** (Phases 3 and 4)

- `openai_compatible`: `GET {base}/models` for the check, `POST {base}/embeddings`, `POST {base}/chat/completions` with `response_format` `json_schema` for structured chat and `tools`/`tool_calls` (arguments as a JSON string) for tool chat; tool results as role `tool` with `tool_call_id`; `Authorization: Bearer`. OpenRouter EU is a provider record with base URL `https://eu.openrouter.ai/api/v1`.
- `anthropic`: `GET /v1/models` for the check, `POST /v1/messages` with `x-api-key` and `anthropic-version`; the system message goes in `system`; tool calls are `tool_use` content blocks and results `tool_result` blocks in a user message; structured chat is a forced single tool (`tool_choice`) whose `input_schema` is the requested JSON schema. No embeddings.
- Timeout from `ithildin.providers.timeout`; both drivers are registered in `AppServiceProvider` in Phase 8.

**Agent tools** (Phases 2, 5, 6; module `app/Querying/`)

- `AgentTool` interface: `name()`, `description()`, `parameters()` (JSON schema array), `run(ToolContext, array $arguments): ToolResult`. `ToolContext` carries user and realm. `ToolArguments` validates arguments against the schema (required, types, bounds) and returns an error result instead of throwing.
- `ToolResult` holds the payload for the model (compact JSON, cut at `ithildin.agent.max_tool_result_chars` with a "truncated" note) plus the citable items it returned: nodes `{id, label, name, origin}`, edges `{id, type, from, to, origin, source_note_id, valid_from, valid_to}` and notes `{id, excerpt, created_at}`.
- `find_entity(name)`: `NodeSearch::anyLabel()` (new method, all entity labels, prefix query, visible nodes only), with aliases.
- `get_neighbors(id, types?, depth?)`: depth 1 (default) or 2, more is refused; the start node must pass `visibleNode`; every relationship on the path passes `PermissionFilter::cypher()` (`ALL(r IN relationships(p) WHERE …)`), optional type filter through the ontology; result cap per call.
- `shortest_path(a, b)`: `shortestPath` up to `ShortestPath::MAX_HOPS` (4) with the same all-relationships filter, so it never routes through an invisible edge; no path is an empty result, not an error.
- `common_neighbors(a, b, type?)`: nodes `c` with `(a)-[r1]-(c)-[r2]-(b)`, both edges passing the filter, optional type on both.
- `search_notes(query)`: hybrid (Phase 6, ADR-022): the vector ranking from `NoteSearch` and a PostgreSQL fulltext ranking (`to_tsvector('simple', text) @@ websearch_to_tsquery('simple', ?)`, ordered by `ts_rank`, through `PermissionFilter::notes()` and a GIN expression index; the immutable `notes` table gets no new column), merged by `ReciprocalRankFusion` (extracted from `CandidateLookup`, which then uses it). When embeddings fail, the fulltext ranking alone is returned.
- `run_cypher(query)`: global admins only; offered in the tool list only to them and refused at execution for anyone else; runs through `ReadOnlyCypher` with `RunCypher::ROW_LIMIT` (100) and reports "cut at 100 rows" when truncated. Node and relationship values of the current realm in the rows are citable.
- Unknown or invisible ids give the same "not found" result, so a tool never confirms that something exists in another realm.

**Agent loop and fallback** (Phase 7, ADR-023)

- `AgentAnswerer::ask(user, realm, question, history): QueryAnswer`. When the query client `supportsTools()`, `AgentLoop` sends a system prompt (role, realm name, today's date, the ontology labels and relationship types from `Ontology`, guidance to choose graph tools for people and relations and `search_notes` for fuzzy recall), the last turns of the session and the tool definitions of `AgentTools::for(user)`, executes each tool call, appends the results and repeats up to `ithildin.agent.max_steps` (6).
- The loop ends only through a terminal `answer` tool (`answer`, `cited_node_ids`, `cited_edge_ids`, `cited_note_ids`), which is not one of the six data tools. A reply without tool calls gets one corrective message; an unknown tool or invalid arguments returns an error result to the model and counts as a step.
- `CitationLedger` collects every node, edge and note returned by tool calls in this answer; citations outside the ledger are dropped; every kept citation carries its `origin` (notes: user; edges and nodes: their `origin` property, default user).
- `FallbackPipeline` (reasons: `no_tool_calling`, `step_limit`, `malformed`, `model_failed`): `search_notes` on the question, `find_entity` on its words, `get_neighbors` depth 1 for the top 3 entities, then one chat call (JSON schema when the model has structured output) with the results fitted by `ContextBudget`; citations go through the same ledger. `QueryAnswer` carries text, citations, `mode` (`agent` or `fallback`), the fallback reason and the tool call log (name, arguments, item counts, error). When the fallback chat fails as well, `CouldNotAnswer`.
- `PlainSearch::search(user, realm, text)`: `find_entity` and `search_notes` without any chat client.
- `RagAnswerer` stays for the RAG baseline in the eval.

**Providers, local-only realms and settings** (Phases 8, 11, 13)

- Migrations: `model_providers.forwards_upstream` (bool, router notice), `realms.local_models_only` (bool, default false), a global `provider_checks` table (provider, model, kind `test` or `tokens_per_second`, succeeded, message, duration_ms, tokens_per_second, created_at; added to `ithildin.global_tables`) for calls without a realm, and disabled records "OpenRouter EU" (eu, forwards upstream) and "Anthropic" (us) without key or models.
- Factory guard: for a realm with `local_models_only`, an override on a non-local provider is skipped and an external default raises `ExternalModelRefused`; it never returns a client whose provider is not `local`, whatever the tables say.
- `LeavesThisMachine::forRole(?realm, role)`: "Nothing." for local, else what goes where per role (embeddings: note text and questions; extraction: note text and candidate names; query: questions, facts and note excerpts from tools) and the provider's location; with `forwards_upstream` it adds that the request is forwarded to an upstream model host whose data policy applies.
- `ProviderAdministration`: create and update (blank key keeps the stored key, "remove key" clears it), models with capabilities (embeddings needs dimensions and a driver with `EmbeddingsDriver`), enable and disable (disabling a provider that holds a role default is refused), delete only when not in use (`ProviderUsage`: role default, realm setting, open embedding switch, or history in `model_calls`, `note_embeddings`, `eval_runs`). `ModelProvider::maskedKey()` shows at most the last four characters.
- `ProviderTester`: `check()` plus a short sample call (chat "Reply with OK" on the first chat model, else one embedding), recorded in `provider_checks`; a `ModelAuthenticationFailed` reads "The provider refused the API key (HTTP 401)".
- `TokensPerSecond`: times a fixed prompt on the local Ollama chat model from `eval_count` and `eval_duration` of `/api/chat` (`OllamaDriver::measure()`), recorded in `provider_checks`.
- `ModelSettings`: `setDefault(role, model)`, `setForRealm(realm, role, ?model)` (null means use the default) and `setLocalOnly(realm, bool)`; refuses a model without the role's capability, a disabled provider, and an external model for a local-only realm; switching on local-only for a realm with external overrides is refused until they are cleared. Embeddings changes go through `EmbeddingSwitches`.

**Embedding switch** (Phase 10, ADR-024)

- `embedding_switches` (realm, from model, to model, status `queued`/`running`/`done`/`failed`, total, embedded, failed, actor, timestamps). `EmbeddingSwitches::start(actor, realm, model)` refuses a model without embeddings, the current model and a second open switch for the realm, then queues `SwitchRealmEmbeddings`.
- While a switch is open the realm's embeddings setting stays on the old model, so `NoteSearch`, `CandidateLookup` and `EmbedEntityNames` keep using complete vectors. The job embeds every note with the target model through `ModelClientFactory::pendingEmbeddings(realm)`; `NoteGraphWriter` replaces only the chunks of the model it writes (chunk id `{note}:{model}:{position}`), so old and new chunks coexist. `NoteEmbedder` embeds new captures with both models while a switch is open.
- When every note is embedded the job sets the realm setting to the target (or removes the pin when the target is the default), marks the switch `done`, deletes the realm's chunks of other models, updates `note_embeddings` and queues `EmbedEntityNames` for the realm. With failures the switch is `failed`, the old model stays active and the admin can retry.
- Changing the embeddings default pins the old model as an override on every realm that inherits it and starts a switch per realm; a local-only realm keeps its local pin when the new default is external.

**Screens** (Phases 9, 14, 15)

- Ask (design Ask): chat history per realm in the session (`AskHistory`, last 10 turns, clear action), answer card with "How Ithildin knows" (tools used, counts of notes and facts, facts from enrichment marked), sources, the fallback notice and the realm chip with the query model's location; a plain search box (`GET /search`) above the chat.
- Admin, global admins only: Model providers settings page (design Admin-Models: Defaults and one tab per realm, a card per role with provider and capable models, the "leaves this machine" notice, the embedding switch warning and progress, local-only toggle per realm, Ollama card with "Measure tokens per second", recent calls) and a providers page (list, add, edit, test, enable, disable, delete, models). One `admin` group item "Model providers".

### Affected Components

| Component | Action | Description |
|-----------|--------|-------------|
| `app/ModelProviders/ModelDriver.php`, `EmbeddingsDriver.php`, `ChatDriver.php`, `ToolChatDriver.php`, `ChatMessage.php`, `ToolDefinition.php`, `ToolCall.php`, `ToolChatReply.php`, `ChatClient.php`, `ModelChatClient.php`, `ModelClientFactory.php`, `Exceptions/` | Modify / Create | Role interfaces, tool calling, typed errors, local-only guard, pending embeddings client |
| `app/ModelProviders/Drivers/OllamaDriver.php`, `OpenAiCompatibleDriver.php`, `AnthropicDriver.php` | Modify / Create | Three drivers |
| `app/ModelProviders/LeavesThisMachine.php`, `ProviderUsage.php`, `ProviderAdministration.php`, `ProviderTester.php`, `TokensPerSecond.php`, `ModelSettings.php`, `EmbeddingSwitches.php`, `SwitchRealmEmbeddings.php` | Create | Provider admin and settings domain |
| `app/Querying/` | Create | Tool contract, six tools, ledger, agent loop, fallback, plain search, Ask history |
| `app/Graph/NodeSearch.php`, `app/Graph/NoteGraphWriter.php` | Modify | Any-label search; chunks per model |
| `app/Retrieval/NoteFulltextSearch.php`, `ReciprocalRankFusion.php`, `app/Extraction/CandidateLookup.php` | Create / Modify | Hybrid search, shared RRF |
| `app/Notes/NoteEmbedder.php` | Modify | Dual embedding during a switch |
| `app/Eval/`, `app/Console/Commands/EvalCommand.php`, `EvalReportCommand.php` | Modify | Agent mode, tool log, comparison |
| `app/Http/Controllers/AskController.php`, `SearchController.php`, `Admin/ProviderController.php`, `Admin/ProviderModelController.php`, `Admin/ModelSettingsController.php` | Modify / Create | Screens |
| `app/View/Composers/NavigationComposer.php`, `routes/web.php` | Modify | Admin item, routes |
| `app/Providers/AppServiceProvider.php`, `config/ithildin.php` | Modify | Driver registration, agent and provider config |
| `database/migrations/` | Create | Forward migrations from `2026_12_05_902000` |
| `resources/views/ask/`, `resources/views/admin/providers/`, `resources/views/admin/models/`, `resources/scss/_ask.scss`, `resources/scss/_admin.scss`, `resources/ts/ask/` | Modify / Create | Views, styles, TS |

### Data Flow

```mermaid
flowchart LR
  Q[Question + session history] --> A{query model supports tools?}
  A -->|yes| L[AgentLoop]
  A -->|no| F[FallbackPipeline]
  L -->|tool call| T[AgentTools: find_entity, get_neighbors, shortest_path, common_neighbors, search_notes, run_cypher]
  T -->|PermissionFilter inside| G[(Neo4j)]
  T -->|PermissionFilter::notes| P[(PostgreSQL)]
  T --> C[CitationLedger]
  L -->|answer tool| R[QueryAnswer: text, citations, mode, tool log]
  L -->|step limit, malformed, model failed| F
  F --> T
  F --> R
  C --> R
  L & F --> M[ModelClientFactory: role + realm, local-only guard] --> D[Driver: ollama, openai_compatible, anthropic] --> Log[model_calls]
```

```mermaid
sequenceDiagram
  participant Admin
  participant Settings as ModelSettings
  participant Sw as EmbeddingSwitches
  participant Job as SwitchRealmEmbeddings
  participant Search as NoteSearch
  Admin->>Settings: set realm embeddings to model B
  Settings->>Sw: start(realm, B)
  Sw->>Job: queue
  Search->>Search: still searches model A chunks
  Job->>Job: embed every note with B (A chunks kept)
  Job->>Settings: realm setting = B, delete A chunks, queue EmbedEntityNames
  Search->>Search: searches model B chunks
```

### Edge Cases & Error Handling

- Wrong API key: drivers raise `ModelAuthenticationFailed`; the provider test shows "The provider refused the API key (HTTP 401)"; an agent call with it falls back and then reports could not answer.
- Timeouts: drivers raise `ModelTimeout`; a timeout inside the agent loop switches to the fallback with reason `model_failed`.
- Malformed tool calls: arguments that are not an object or not valid JSON raise `ModelResponseInvalid` in the driver; an unknown tool name or invalid arguments return an error result and count as a step; two malformed steps in a row switch to the fallback with reason `malformed`.
- Step limit: after `max_steps` tool steps without an `answer` call the fallback answers with reason `step_limit`.
- Model without capability: a query model without tool calling goes straight to the fallback; the settings refuse such a pick; an embeddings flag on a driver without embeddings is a validation error and a factory error.
- Local-only realm: the settings refuse an external model; the factory refuses one written straight into the database.
- Provider in use: delete refused with the reason; disabling one that holds a role default refused; disabling one used by realm overrides makes those realms use the defaults.
- Embedding switch mid-flight: search keeps the old model until the switch is done; captures during the switch get both models' chunks; a second switch for the same realm is refused; a failed switch leaves the old model active.
- Row limit: `run_cypher` returns at most 100 rows and says "cut at 100 rows".
- `get_neighbors` with depth 3 is refused with a message the model can act on.
- An id of another realm, an invisible node or a non-existent node gives the same "not found".
- A citation the model invents (not in the ledger) is dropped silently; an answer whose citations are all dropped is shown without sources and marked "no cited sources".
- Plain search works with a failing query client; with failing embeddings it shows the fulltext notes and entities.

## Implementation Phases

### Phase 1: Driver role interfaces and tool calling on Ollama
- **Goal:** a vendor-neutral tool-calling contract in the factory and clients, implemented by the Ollama driver, plus the agent and provider config.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** none
- **PRD criteria:** #8 (contract and Ollama), #6 (runtime capability), constraints
- **Specs:**
  - [x] `ModelDriver` (with `check(ModelProvider)`) and the role interfaces `EmbeddingsDriver`, `ChatDriver`, `ToolChatDriver`; `ChatMessage`, `ToolDefinition`, `ToolCall`, `ToolChatReply` value objects; `OllamaDriver` implements all three and `check()` calls `GET /api/tags`.
  - [x] `OllamaDriver::chatWithTools()` sends `tools` in Ollama's function format and maps `message.tool_calls` to `ToolCall`s with generated ids; assistant messages with tool calls and tool result messages are mapped back into the request. Test with `Http::fake` for a reply with two tool calls and a reply with only content.
  - [x] Tool call arguments that are not an object, or a tool call without a function name, raise `ModelResponseInvalid`.
  - [x] HTTP 401 and 403 raise `ModelAuthenticationFailed` (a `ModelHttpError`) in every driver path; timeouts stay `ModelTimeout`.
  - [x] `ChatClient::chatWithTools()` and `supportsTools()`; `ModelChatClient` logs tool calls as operation `chat_tools` in `model_calls`; `chatWithTools()` on a model without tool calling raises `ModelCapabilityMissing` without a request.
  - [x] `ModelClientFactory::chat(Query)` returns a client for a query model without tool calling (`supportsTools()` false) instead of throwing; extraction still requires structured output; `embeddings()` raises `ModelCapabilityMissing` when the provider's driver does not implement `EmbeddingsDriver`.
  - [x] `FakeModelDriver` implements the new interfaces and scripts tool-call replies (`replyWithToolCalls()`), recording the tools and messages it received; existing tests stay green.
  - [x] `config/ithildin.php` gains `providers.timeout` (env `MODEL_PROVIDER_TIMEOUT`, 60), `agent.max_steps` (6), `agent.history_turns` (10) and `agent.max_tool_result_chars` (6000).
  - [x] ADR-021 (driver role interfaces and an own tool-call message format) and its line in the ADR index.
- **Files:** `app/ModelProviders/ModelDriver.php`, `app/ModelProviders/EmbeddingsDriver.php`, `app/ModelProviders/ChatDriver.php`, `app/ModelProviders/ToolChatDriver.php`, `app/ModelProviders/ChatMessage.php`, `app/ModelProviders/ToolDefinition.php`, `app/ModelProviders/ToolCall.php`, `app/ModelProviders/ToolChatReply.php`, `app/ModelProviders/ChatClient.php`, `app/ModelProviders/ModelChatClient.php`, `app/ModelProviders/ModelEmbeddingsClient.php`, `app/ModelProviders/ModelClientFactory.php`, `app/ModelProviders/Exceptions/ModelAuthenticationFailed.php`, `app/ModelProviders/Drivers/OllamaDriver.php`, `tests/Support/FakeModelDriver.php`, `tests/Feature/ModelProviders/OllamaDriverToolsTest.php`, `tests/Feature/ModelProviders/ModelClientFactoryTest.php`, `tests/Feature/ModelProviders/FakeModelDriverTest.php`, `config/ithildin.php`, `docs/anvil/adrs/ADR-021-driver-role-interfaces-and-own-tool-call-format.md`, `docs/anvil/adrs/README.md`

### Phase 2: Agent tool contract and run_cypher
- **Goal:** the tool interface, argument validation, results with citable items, and the admin-only `run_cypher` tool.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** none
- **PRD criteria:** #1 (run_cypher), #2 (run_cypher), #3
- **Specs:**
  - [x] `AgentTool` (`name`, `description`, `parameters` JSON schema, `run(ToolContext, array)`), `ToolContext` (user, realm), `ToolResult` (payload, nodes, edges, notes, error flag, truncated flag) and `ToolArguments::validate(schema, arguments)` covering required keys, types, enums and integer bounds; invalid arguments give an error result naming the field.
  - [x] `ToolResult` payloads are compact JSON cut at `ithildin.agent.max_tool_result_chars` with a truncation note (read with a default of 6000 so this phase does not need Phase 1's config).
  - [x] `RunCypher` runs through `ReadOnlyCypher` with a row limit of 100; a truncated result says "cut at 100 rows". Test: 150 matching nodes return 100 rows and the note.
  - [x] `RunCypher` refuses a caller who is not a global admin (realm admin, contributor, reader) with an error result and runs no query.
  - [x] `CREATE`, `MERGE`, `DELETE`, `SET` and a writing APOC procedure each return an error result, and the graph is unchanged afterwards.
  - [x] Node and relationship values of the context realm in the rows become citable items; values of other realms do not.
- **Files:** `app/Querying/AgentTool.php`, `app/Querying/ToolContext.php`, `app/Querying/ToolResult.php`, `app/Querying/ToolArguments.php`, `app/Querying/Tools/RunCypher.php`, `tests/Feature/Querying/ToolArgumentsTest.php`, `tests/Feature/Querying/RunCypherToolTest.php`

### Phase 3: openai_compatible driver
- **Goal:** OpenRouter EU and other OpenAI-compatible services work as provider records.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** Phase 1
- **PRD criteria:** #8
- **Specs:**
  - [x] `check()` calls `GET {base}/models` with `Authorization: Bearer {key}`.
  - [x] `embed()` posts `{model, input}` to `/embeddings` with the model's prefixes and validates count and dimension like `OllamaDriver`.
  - [x] `chat()` posts to `/chat/completions`; with a format it sends `response_format` `{type: json_schema, json_schema: {name, schema, strict: true}}` and returns `choices[0].message.content`.
  - [x] `chatWithTools()` maps `ToolDefinition`s to `tools` of type `function`, parses `tool_calls` (arguments as a JSON string) into `ToolCall`s, and maps assistant tool calls and tool results (role `tool`, `tool_call_id`) back; invalid argument JSON raises `ModelResponseInvalid`.
  - [x] 401 raises `ModelAuthenticationFailed`, 429 and 5xx raise `ModelHttpError` with the status, a cURL timeout raises `ModelTimeout`, a body without `choices` raises `ModelResponseInvalid`; all against `Http::fake`.
  - [x] No request ever sends the key in the URL or a request body.
  - [x] `OpenAiCompatibleDriver` sends `response_format` with `json_schema` and `strict: false`, because the extraction schema is not strict-compliant (optional properties, no `additionalProperties: false`) and strict providers reject it with a 400; the reply is still validated by the parser; test: the faked request body has `strict` false and the schema unchanged.
- **Files:** `app/ModelProviders/Drivers/OpenAiCompatibleDriver.php`, `tests/Feature/ModelProviders/OpenAiCompatibleDriverTest.php`

### Phase 4: anthropic driver
- **Goal:** Claude works for extraction and querying through its own API.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** Phase 1
- **PRD criteria:** #8
- **Specs:**
  - [x] `check()` calls `GET /v1/models`; every request sends `x-api-key` and `anthropic-version`.
  - [x] `chat()` posts to `/v1/messages`, moves system messages into `system`, sends `max_tokens`, and returns the text blocks; with a format it forces one tool (`tool_choice` of type `tool`) whose `input_schema` is the format and returns that tool's `input` as JSON.
  - [x] `chatWithTools()` maps tools to `{name, description, input_schema}`, parses `tool_use` blocks into `ToolCall`s, and maps assistant tool calls back as `tool_use` blocks and tool results as `tool_result` blocks in a user message.
  - [x] The driver does not implement `EmbeddingsDriver`; the factory refuses an embeddings model on it (test through the factory with a provider record).
  - [x] 401 raises `ModelAuthenticationFailed`, 429, 529 and 5xx raise `ModelHttpError`, a timeout raises `ModelTimeout`, a reply without content blocks raises `ModelResponseInvalid`.
  - [x] Revise decision 40: an Anthropic reply with `content: []` and `stop_reason: end_turn` is a final reply with empty text and no tool calls (Claude may answer that after tool results), not a malformed reply; `content: []` with any other stop reason, or a missing `content`, stays `ModelResponseInvalid`; update the existing 'an empty content list' test accordingly.
- **Files:** `app/ModelProviders/Drivers/AnthropicDriver.php`, `tests/Feature/ModelProviders/AnthropicDriverTest.php`

### Phase 5: Graph tools
- **Goal:** `find_entity`, `get_neighbors`, `shortest_path` and `common_neighbors`, each filtered by the one permission filter.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 2
- **PRD criteria:** #1, #2
- **Specs:**
  - [x] `NodeSearch::anyLabel(user, realm, typed)` searches every entity label of the ontology with the same prefix query and visibility rule; `FindEntity` returns `{id, label, name, aliases}` per node and matches on an alias.
  - [x] `GetNeighbors` returns neighbour nodes and edges (id, type, direction, origin, source_note_id, validity) at depth 1 by default and 2 when asked, with an optional list of relationship types checked against the ontology (an unknown type is an error result); depth 3 or 0 is refused.
  - [x] `ShortestPath` returns the nodes and edges of one shortest path up to 4 hops, an empty result when there is none, and refuses equal ids.
  - [x] `CommonNeighbors` returns the nodes linked to both, with both edges per node and an optional type on both edges.
  - [x] Role-matrix test per tool on a fixture graph whose edges come from own shared, own private, others' shared, others' private notes, a hidden fact and another realm: each role sees exactly the edges and nodes it may.
  - [x] `ShortestPath` and `CommonNeighbors` never use an invisible edge: with the only short route through another member's private note, a reader gets the longer visible path or nothing; a closed edge (`valid_to` in the past) is not used.
  - [x] An id of another realm, an invisible node and an unknown id each give the same "not found" result; a cross-realm `SAME_AS` edge is never followed.
- **Files:** `app/Graph/NodeSearch.php`, `app/Querying/Tools/FindEntity.php`, `app/Querying/Tools/GetNeighbors.php`, `app/Querying/Tools/ShortestPath.php`, `app/Querying/Tools/CommonNeighbors.php`, `tests/Feature/Querying/GraphToolsTest.php`, `tests/Feature/Querying/GraphToolsPermissionTest.php`, `tests/Fixtures/querying/`

### Phase 6: Hybrid search_notes
- **Goal:** note search merging exact-cosine and PostgreSQL fulltext rankings by RRF.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 2
- **PRD criteria:** #1 (search_notes), #2 (search_notes), #4
- **Specs:**
  - [x] Migration `2026_12_05_902000_add_fulltext_index_to_notes.php` creates a GIN index on `to_tsvector('simple', text)` without altering the notes columns; down drops it.
  - [x] `NoteFulltextSearch::search(user, realm, text, k)` ranks visible notes by `ts_rank` with `websearch_to_tsquery('simple', …)`, only through `PermissionFilter::notes()`; `NoteQueryAuditTest` stays green.
  - [x] `ReciprocalRankFusion::merge(list of rankings, k = 60)` returns ids by summed `1 / (k + rank)`, ties by id; `CandidateLookup` uses it instead of its inline loop with unchanged results (its tests stay green).
  - [x] `SearchNotes` returns the RRF order for a fixture where vector and fulltext rank different notes first, includes a note found by only one method, and returns note id, excerpt (best chunk or the start) and date.
  - [x] Role-matrix test: `search_notes` never returns other realms' notes, others' private notes for non-admins or withdrawn notes.
  - [x] When the embeddings call fails, `SearchNotes` returns the fulltext ranking alone and says so in the payload.
  - [x] ADR-022 (hybrid note search with a PostgreSQL fulltext expression index and RRF) and its line in the ADR index.
  - [x] `SearchNotes` drops stale vector hits (chunks of withdrawn notes or notes no longer visible) before the merged ranking is cut at top_k, so it returns top_k notes whenever that many visible notes match; revise decision 67; test: with the best vector hit on a withdrawn note and top_k 3, three visible notes are returned.
- **Files:** `database/migrations/2026_12_05_902000_add_fulltext_index_to_notes.php`, `app/Retrieval/NoteFulltextSearch.php`, `app/Retrieval/ReciprocalRankFusion.php`, `app/Extraction/CandidateLookup.php`, `app/Querying/Tools/SearchNotes.php`, `tests/Feature/Retrieval/NoteFulltextSearchTest.php`, `tests/Feature/Retrieval/ReciprocalRankFusionTest.php`, `tests/Feature/Querying/SearchNotesToolTest.php`, `docs/anvil/adrs/ADR-022-hybrid-note-search-with-postgres-fulltext-and-rrf.md`, `docs/anvil/adrs/README.md`

### Phase 7: Agent loop, citations, fallback and plain search
- **Goal:** own agent loop with a step limit, citations from tool results only, the fixed fallback pipeline and LLM-free plain search.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 1, 5, 6
- **PRD criteria:** #5, #6, #7, constraints
- **Specs:**
  - [x] `AgentTools::for(user)` returns the five filtered tools for everyone and adds `run_cypher` only for global admins; `AgentLoop` sends their `ToolDefinition`s plus the terminal `answer` tool.
  - [x] The system prompt names the realm, today's date and the ontology labels and relationship types (from `Ontology`), and contains no permission rules; the last `agent.history_turns` turns are sent as user and assistant messages.
  - [x] With scripted replies (find_entity, then common_neighbors, then answer) the loop executes both tools with the caller's context, returns the answer text, mode `agent` and a tool log with names, arguments and item counts.
  - [x] `CitationLedger`: cited ids not returned by a tool in this answer are dropped; each citation has kind (node, edge, note), label and origin; an edge with `origin` enrichment is marked enrichment.
  - [x] A tool call naming an unknown tool, or `run_cypher` from a non-admin, gets an error result and counts as a step; a reply without tool calls gets one corrective message; two malformed steps in a row end in the fallback with reason `malformed`.
  - [x] After `agent.max_steps` tool steps without `answer`, the fallback answers with reason `step_limit`.
  - [x] A query model without tool calling never gets a tool request; the fallback answers with reason `no_tool_calling`.
  - [x] A `ModelCallFailed` (timeout, HTTP error, wrong key) in the loop switches to the fallback with reason `model_failed`; when the fallback's chat fails too, `CouldNotAnswer` is thrown.
  - [x] `FallbackPipeline` runs `search_notes`, `find_entity` on the question's words and `get_neighbors` depth 1 for the top 3 entities, fits them with `ContextBudget`, asks one chat call (JSON schema when the model has structured output, parsed leniently otherwise) and cites only ledger items.
  - [x] `PlainSearch::search(user, realm, text)` returns entities and notes while the factory's query client is faked to fail (no chat call is made).
  - [x] ADR-023 (own agent loop with a terminal answer tool and a fixed fallback) and its line in the ADR index.
  - [x] `run_cypher` reaches the model only when the realm's query provider keeps data on this machine (data location local): the agent leaves it out of the offered tools otherwise, and `RunCypher::run()` itself returns an error result without running a query when the context's query provider is external (defence in depth, since its rows are not realm-filtered); tests: a global admin in a realm whose query model is on an external provider is not offered run_cypher and a direct call is refused, with a local provider it is offered.
- **Files:** `app/Querying/AgentTools.php`, `app/Querying/AgentLoop.php`, `app/Querying/AgentPrompt.php`, `app/Querying/AgentAnswerer.php`, `app/Querying/CitationLedger.php`, `app/Querying/Citation.php`, `app/Querying/QueryAnswer.php`, `app/Querying/FallbackReason.php`, `app/Querying/FallbackPipeline.php`, `app/Querying/PlainSearch.php`, `tests/Feature/Querying/AgentLoopTest.php`, `tests/Feature/Querying/CitationLedgerTest.php`, `tests/Feature/Querying/FallbackPipelineTest.php`, `tests/Feature/Querying/PlainSearchTest.php`, `docs/anvil/adrs/ADR-023-own-agent-loop-with-answer-tool-and-fallback.md`, `docs/anvil/adrs/README.md`

### Phase 8: Provider records, local-only realms and the factory guard
- **Goal:** the schema for routers, local-only realms and provider checks, the seeded external records, driver registration and a factory that never hands an external client to a local-only realm.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 3, 4
- **PRD criteria:** #10, #11 (notice domain), #14 (fallback to defaults)
- **Specs:**
  - [x] Migration `2026_12_05_902100_add_forwards_upstream_and_local_models_only.php`: `model_providers.forwards_upstream` and `realms.local_models_only`, both boolean default false; existing rows keep working.
  - [x] Migration `2026_12_05_902200_create_provider_checks_table.php` (global, cascade on provider delete) with `ProviderCheck` model; `provider_checks` is added to `ithildin.global_tables` and `SchemaRealmColumnTest` stays green.
  - [x] Migration `2026_12_05_902300_seed_external_provider_records.php` inserts disabled "OpenRouter EU" (`openai_compatible`, `https://eu.openrouter.ai/api/v1`, eu, forwards upstream) and "Anthropic" (`anthropic`, `https://api.anthropic.com`, us) unless a provider of that name exists; no keys, no models, no defaults change.
  - [x] `AppServiceProvider` registers `openai_compatible` and `anthropic` with the provider timeout; `DriverRegistry::names()` lists all three.
  - [x] Realm override wins over the default; a disabled provider's override falls back to the default (existing behaviour, test kept for AC #14).
  - [x] For a realm with `local_models_only`, an override on an eu or us provider is skipped and an external default raises `ExternalModelRefused`, also when the rows were written straight into the database; a local override still wins.
  - [x] `LeavesThisMachine::forRole(?realm, role)` returns "Nothing." for a local model, otherwise what data goes to which provider and location for that role, plus the upstream-forwarding sentence when `forwards_upstream` is set.
- **Files:** `database/migrations/2026_12_05_902100_add_forwards_upstream_and_local_models_only.php`, `database/migrations/2026_12_05_902200_create_provider_checks_table.php`, `database/migrations/2026_12_05_902300_seed_external_provider_records.php`, `app/Models/ModelProvider.php`, `app/Models/Realm.php`, `app/Models/ProviderCheck.php`, `app/ModelProviders/ModelClientFactory.php`, `app/ModelProviders/Exceptions/ExternalModelRefused.php`, `app/ModelProviders/LeavesThisMachine.php`, `app/Providers/AppServiceProvider.php`, `config/ithildin.php`, `tests/Feature/ModelProviders/LocalOnlyRealmTest.php`, `tests/Feature/ModelProviders/LeavesThisMachineTest.php`, `tests/Feature/ModelProviders/ProviderSchemaTest.php`, `tests/Feature/ModelProviders/SeedExternalProvidersTest.php`

### Phase 9: Ask with the agent, chat history and plain search
- **Goal:** the Ask screen answers through the agent with session history, citations with origin and the fallback notice, plus a plain search box.
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** Phase 7
- **PRD criteria:** #5, #6, #7 (screens)
- **Specs:**
  - [x] `AskHistory` keeps the last `agent.history_turns` turns per realm in the session (question, answer text, citations, mode, fallback reason); switching realm shows that realm's history; a clear action empties it. Test: two questions show both turns in order; another realm shows none.
  - [x] `AskController::store` uses `AgentAnswerer` with the history; the page uses `<x-page>` and shows per answer the cited nodes, facts and notes (notes link to `/notes/{id}`, people to the person page), with enrichment facts marked, and "How Ithildin knows" listing the tools used and counts.
  - [x] A fallback answer shows "Answered by the fixed search pipeline" with the reason; `CouldNotAnswer` shows the existing could-not-answer message and stores no uncited answer.
  - [x] `GET /search?q=` (`search`, auth) renders `PlainSearch` results (entities linking into the graph, notes linking to the note) in the active realm; a test with a failing query client still shows results.
  - [x] `AskForm.ts` keeps working with the history list (busy state, scroll to the newest answer); its Vitest is updated.
- **Files:** `app/Querying/AskHistory.php`, `app/Http/Controllers/AskController.php`, `app/Http/Controllers/SearchController.php`, `routes/web.php`, `resources/views/ask/`, `resources/views/search/`, `resources/scss/_ask.scss`, `resources/ts/ask/`, `tests/js/AskForm.test.ts`, `tests/Feature/Ask/`

### Phase 10: Embedding switch
- **Goal:** changing a realm's embeddings model re-embeds its notes in the background while search keeps using the complete old vectors.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 8
- **PRD criteria:** #15
- **Specs:**
  - [x] Migration `2026_12_05_902400_create_embedding_switches_table.php` (realm-scoped) and `EmbeddingSwitch` model with status `queued`, `running`, `done`, `failed` and counters.
  - [x] `EmbeddingSwitches::start(actor, realm, model)` refuses a model without embeddings, the realm's current model, an external model for a local-only realm and a second open switch for the realm; otherwise it creates the row and queues `SwitchRealmEmbeddings`.
  - [x] `NoteGraphWriter::write()` replaces only the chunks of the model it writes; chunk ids include the model id; `prune()` is unchanged in behaviour.
  - [x] `ModelClientFactory::pendingEmbeddings(realm)` returns the client for the open switch's target, null without one; `embeddings(realm)` keeps returning the old model during the switch.
  - [x] During an open switch `NoteSearch` returns results from the old model's chunks only; a note captured during the switch is embedded with both models.
  - [x] When the job has embedded every note it sets the realm setting to the target (removing the pin when the target equals the default), marks the switch `done`, deletes the realm's chunks of other models, updates `note_embeddings` and queues `EmbedEntityNames`; afterwards `NoteSearch` uses the new chunks.
  - [x] A note that fails leaves the switch `failed` with the old model active and the new chunks in place; `retry` re-queues only the missing notes.
  - [x] ADR-024 (embedding switch with coexisting chunks per model) and its line in the ADR index.
- **Files:** `database/migrations/2026_12_05_902400_create_embedding_switches_table.php`, `app/Models/EmbeddingSwitch.php`, `app/ModelProviders/EmbeddingSwitches.php`, `app/ModelProviders/EmbeddingSwitchStatus.php`, `app/ModelProviders/SwitchRealmEmbeddings.php`, `app/ModelProviders/ModelClientFactory.php`, `app/Graph/NoteGraphWriter.php`, `app/Notes/NoteEmbedder.php`, `tests/Feature/Embedding/EmbeddingSwitchTest.php`, `tests/Feature/Embedding/NoteGraphWriterChunksPerModelTest.php`, `docs/anvil/adrs/ADR-024-embedding-switch-with-chunks-per-model.md`, `docs/anvil/adrs/README.md`

### Phase 11: Provider administration domain
- **Goal:** create, edit, test, enable, disable and delete providers and models with encrypted keys, plus the tokens-per-second measurement.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 8
- **PRD criteria:** #12, #13, #14
- **Specs:**
  - [x] `ProviderAdministration::create/update` validates name (unique), registered driver, base URL and data location; a blank key on update keeps the stored key, "remove key" clears it; only global admins may call it (others get `AuthorizationException`).
  - [x] The stored `api_key` column never holds the plain key (raw select differs and decrypts to it); `ModelProvider::maskedKey()` returns at most the last four characters; `toArray()` never contains the key.
  - [x] Models: add, update and delete with capability flags; embeddings requires dimensions and a driver implementing `EmbeddingsDriver`; a model in use (default, realm setting, open switch, history) cannot be deleted.
  - [x] `ProviderUsage::reasons(provider)` lists role defaults, realm settings, open embedding switches and history in `model_calls`, `note_embeddings` and `eval_runs`; `delete` with any reason is refused with them; an unused provider is deleted with its models and checks.
  - [x] `disable` is refused while the provider holds a role default; disabling one used only by realm overrides succeeds and those realms then resolve to the defaults.
  - [x] `ProviderTester::test(provider)` runs `check()` and a sample call (chat "Reply with OK" on the first chat model, else one embedding) and records a `provider_checks` row; with `Http::fake` returning 401 the result reads "The provider refused the API key (HTTP 401)"; a provider without models reports the connection result and "no model to try".
  - [x] `TokensPerSecond::measure()` times a fixed prompt on the local Ollama query model through `OllamaDriver::measure()` (`eval_count` / `eval_duration`), records it in `provider_checks`, and is refused for non-local providers.
- **Files:** `app/ModelProviders/ProviderAdministration.php`, `app/ModelProviders/ProviderUsage.php`, `app/ModelProviders/ProviderTester.php`, `app/ModelProviders/ProviderTestResult.php`, `app/ModelProviders/TokensPerSecond.php`, `app/ModelProviders/Drivers/OllamaDriver.php`, `app/Models/ProviderModel.php`, `tests/Feature/ModelProviders/ProviderAdministrationTest.php`, `tests/Feature/ModelProviders/ProviderKeyTest.php`, `tests/Feature/ModelProviders/ProviderUsageTest.php`, `tests/Feature/ModelProviders/ProviderTesterTest.php`, `tests/Feature/ModelProviders/TokensPerSecondTest.php`

### Phase 12: Eval through the agent
- **Goal:** the eval runs all eight question types through the agent, records per question which tools were called and compares with previous runs.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** Phase 7
- **PRD criteria:** #16
- **Specs:**
  - [x] Migration `2026_12_05_902500_add_agent_columns_to_eval_tables.php`: `eval_runs.mode` (`agent` or `rag`, existing rows `rag`), `eval_answers.mode_used` (`agent`, `fallback`, `rag`), `fallback_reason` and `tool_calls` JSON (nullable for old rows).
  - [x] `EvalRunner` asks through `AgentAnswerer` by default and through `RagAnswerer` with `--rag`; for agent answers `retrieved_note_ids` are the notes returned by `search_notes` calls, so recall@k still works.
  - [x] Each answer stores the tool log (names, arguments, item counts) and whether the fallback answered and why. Test with a scripted fake model over the fixture: a shared-taste question logs `find_entity` and `common_neighbors`.
  - [x] `ithildin:eval-report` prints per question the tools used and per question type the count of answers that used graph tools, `search_notes` and the fallback, next to the compared run (baseline or given run); a RAG run shows "rag" in those columns.
  - [x] `EvalSetFilesTest` asserts all eight question types are present.
  - [x] `make eval RAG=1` runs the RAG mode; the CLAUDE.md eval row and `docs/operations/models-and-eval.md` describe agent mode, the tool log and the fallback rate.
- **Files:** `database/migrations/2026_12_05_902500_add_agent_columns_to_eval_tables.php`, `app/Eval/EvalRunner.php`, `app/Eval/EvalRunSummary.php`, `app/Eval/EvalReport.php`, `app/Models/EvalRun.php`, `app/Models/EvalAnswer.php`, `app/Console/Commands/EvalCommand.php`, `app/Console/Commands/EvalReportCommand.php`, `tests/Feature/Eval/`, `Makefile`, `CLAUDE.md`, `docs/operations/models-and-eval.md`

### Phase 13: Model settings domain
- **Goal:** defaults per role and overrides per realm with capability, enabled and local-only checks, routing embeddings changes through the switch.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 10, 11
- **PRD criteria:** #9, #10, #15
- **Specs:**
  - [x] `ModelSettings::setDefault(actor, role, model)` and `setForRealm(actor, realm, role, ?model)` (null clears the override) are global-admin only and refuse a model without the role's capability (tool calling for query, embeddings for embeddings, structured output for extraction) and a model of a disabled provider.
  - [x] `setForRealm` refuses an eu or us model for a local-only realm; `setLocalOnly(actor, realm, true)` is refused while the realm has external overrides or resolves to an external default for any role, naming the roles.
  - [x] An embeddings change for a realm starts an `EmbeddingSwitches` switch instead of writing the setting; the query and extraction roles write at once.
  - [x] Changing the embeddings default pins the old model on every realm that inherits it and starts one switch per realm; a local-only realm keeps its local pin and gets no switch when the new default is external.
  - [x] `ModelSettings::overview()` returns per scope (defaults, each realm) and role the resolved model, whether it is inherited, the selectable models (capability and enabled filter, local only for local-only realms), the `LeavesThisMachine` notice and any open switch with progress.
  - [x] `ProviderUsage::reasons()` also names an open embedding switch (status queued or running, the model as source or target, per realm) as a reason a model or its provider is in use, so neither can be deleted while a switch runs; test: a queued switch to a model blocks deleting that model and its provider, a finished switch does not.
- **Files:** `app/ModelProviders/ModelSettings.php`, `app/ModelProviders/ModelSettingsOverview.php`, `tests/Feature/ModelProviders/ModelSettingsTest.php`, `tests/Feature/ModelProviders/EmbeddingDefaultSwitchTest.php`, `app/ModelProviders/ProviderUsage.php`, `tests/Feature/ModelProviders/ProviderUsageTest.php`

### Phase 14: Provider admin screens
- **Goal:** global admins manage providers and models on screens that use `<x-page>`, reached from the admin navigation group.
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** Phase 9, 11
- **PRD criteria:** #12, #13, #14 (screens)
- **Specs:**
  - [x] Routes under `admin/providers` (index, create, store, edit, update, destroy, enable, disable, test, model store, update and destroy), all 403 for non-global admins (realm admin test).
  - [x] NavigationComposer adds "Model providers" to the `admin` group for global admins only. Test: a realm admin does not see it; a global admin does.
  - [x] The provider list shows name, driver, data location, enabled, models with capability badges and the last check; the form shows the key field empty with "Key saved, ends in ••••abcd" and a remove-key checkbox. Test: the edit page HTML never contains the full key.
  - [x] "Test" shows the connection and sample-call result on the page; a 401 shows the wrong-key message.
  - [x] Deleting a provider in use shows the usage reasons and keeps it; "Disable" is offered instead.
- **Files:** `app/Http/Controllers/Admin/ProviderController.php`, `app/Http/Controllers/Admin/ProviderModelController.php`, `routes/web.php`, `app/View/Composers/NavigationComposer.php`, `resources/views/admin/providers/`, `resources/scss/_admin.scss`, `tests/Feature/Admin/ProviderScreensTest.php`

### Phase 15: Model settings screen and recent calls
- **Goal:** the Admin-Models screen: defaults and realm tabs, role cards with the notice, local-only toggle, embedding switch progress, tokens per second and recent calls.
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** Phase 13, 14
- **PRD criteria:** #9, #10, #11, #15 (screens), recent calls and tokens per second from In Scope
- **Specs:**
  - [x] Routes under `admin/models` (show with `?scope=defaults|{realm}`, update role, local-only toggle, measure tokens per second, retry switch), global admins only; the "Model providers" navigation item points here and the providers page is linked from the page actions.
  - [x] The page uses `<x-page>` with tabs Defaults and one per realm; per role a card with the model select (only capable, enabled models; only local ones for a local-only realm), "Use defaults" in realm tabs, and the "Leaves this machine" notice (OpenRouter shows the upstream sentence). Test: the notice text per role for a local and an OpenRouter model.
  - [x] Choosing a model without the role's capability (forged request) shows the refusal; choosing an external model for a local-only realm shows the refusal.
  - [x] The embeddings card warns that switching re-embeds the realm's notes and shows an open switch's progress and a retry button for a failed one.
  - [x] The Ollama card shows the base URL and "Measure tokens per second" with the last result.
  - [x] Recent calls: the last 50 `model_calls` (when, realm, role, provider, model, duration, failed marked) as a table on desktop and cards on a phone, with an empty state.
  - [x] `docs/operations/models-and-eval.md` gains adding a provider, settings per role and realm, local-only realms and the embedding switch.
- **Files:** `app/Http/Controllers/Admin/ModelSettingsController.php`, `routes/web.php`, `app/View/Composers/NavigationComposer.php`, `resources/views/admin/models/`, `resources/scss/_admin.scss`, `tests/Feature/Admin/ModelSettingsScreenTest.php`, `docs/operations/models-and-eval.md`

## Parallelization

**Strategy:** Parallel waves
**Execution method:** Subagents
**Ralph mode:** true

- Wave 1: Phases 1 and 2. Driver contract (`app/ModelProviders/`, `config/ithildin.php`, the only ADR of the wave) and the tool contract (`app/Querying/`, no config) touch disjoint files.
- Wave 2: Phases 3, 4, 5 and 6. Two driver files, the graph tools with `NodeSearch`, and hybrid search with its own migration and `CandidateLookup`; only Phase 6 writes an ADR.
- Wave 3: Phases 7 and 8. The agent loop lives in `app/Querying/`; Phase 8 owns the factory, `AppServiceProvider`, `config/ithildin.php` and three migrations; only Phase 7 writes an ADR.
- Wave 4: Phases 9, 10, 11 and 12. Ask owns `routes/web.php` in this wave; the switch owns the factory, `NoteGraphWriter`, `NoteEmbedder` and its migration (the only ADR); provider administration owns `OllamaDriver`; the eval owns `app/Eval/`, its migration, `Makefile`, `CLAUDE.md` and `docs/operations/models-and-eval.md`.
- Wave 5: Phase 13.
- Wave 6: Phase 14 (routes and navigation).
- Wave 7: Phase 15 (routes, navigation and the operations doc again, so after 14 and 12).

Migrations get distinct, ascending prefixes after `2026_12_05_901000`, one file per phase, so no two phases edit the same migration. Phases that share `routes/web.php`, `NavigationComposer`, `ModelClientFactory`, `config/ithildin.php`, `OllamaDriver` or the ADR index never share a wave.

## Review

**Review strategy:** per-phase

Permission filtering inside the tools, `run_cypher`, API keys and the local-only guard are security boundaries, and the embedding switch is a data-integrity change; the driver and tool contracts of wave 1 are built upon by every later phase, so mistakes there compound.

## Out of Scope

- Enrichment and discovery, the enrichment card of the Admin-Models design and enrichment rows in recent calls (PRD-008).
- The `voyage` driver.
- Writing through agent tools; every tool is read-only.
- Fine-tuning or training models.
- The VRAM bar of the design's Ollama card (needs GPU telemetry from the container; `make gpu` covers it for now).
- Streaming answers; a Neo4j vector index (ADR-009 and ADR-019 stand).
- Layout and navigation groups themselves (PLAN-007, must be merged into develop before this plan's branch is cut).

## Open Questions

All questions below were settled at planning on 2026-12-05 by the orchestrator on the user's request to run back-to-back; they are recorded here and in the decisions table.


- PRD-007 #3 asks for a read-only database user. Neo4j Community has no role-based access control, so `run_cypher` keeps ADR-013 (plan gate plus a rolled-back READ transaction); the acceptance test checks that writes fail and the graph is unchanged, not which user ran them.
- PRD-007 #6 and #9 pull in different directions: the settings refuse a query model without tool calling, yet the fallback must handle one. The plan keeps the refusal in the settings and lets the factory hand out such a model at runtime (a capability edited later, or a row written directly), which is when the fallback applies.
- Provider tests and the tokens-per-second measurement have no realm, while `model_calls.realm_id` must stay non-null (`RealmColumnAudit`); they are logged in the global `provider_checks` table instead. Decided at planning: recent calls show realm calls; provider checks are listed per provider.
- "In use" includes call history (`model_calls`, `note_embeddings`, `eval_runs` reference providers and models through foreign keys), so a provider that ever answered can only be disabled. Decided at planning: deleting is possible only for providers that were never used; others are disabled.
- Seeding disabled "OpenRouter EU" and "Anthropic" records follows the briefing's three v1 providers; decided at planning: seed both, disabled, so enabling one is a key and a toggle.
- A local query model with reliable tool calling within 6 GB VRAM is still pending (PRD dependency); until then the fallback rate in the eval is expected to be high.

- Open point (wave 1 review): a payload cut at `max_tool_result_chars` keeps items past the cut citable and may leave invalid JSON; the factory no longer checks capabilities for the Query role, so Phase 13 must enforce it in settings and RagAnswerer must not send a JSON-schema format to a model without structured output.

## Decisions during execution

| # | Phase | Question | Decision | Why; rejected alternative | Class | By | ADR |
|---|-------|----------|----------|---------------------------|-------|----|-----|
| 1 | 2, 8, 11, 15 | Open questions at planning (read-only user, provider checks without realm, delete vs disable, seeding external providers) | Keep ADR-013 for run_cypher; global `provider_checks` table; providers with call history are disable-only; seed OpenRouter EU and Anthropic disabled | Community edition has no RBAC; `model_calls.realm_id` stays non-null; foreign keys keep history intact; seeding matches the briefing's three v1 providers | scope | Oracle | |
| 2 | 1 | Message shape of `chat()` | `ChatDriver::chat()` keeps `list<array{role, content}>`; only `chatWithTools()` takes `ChatMessage` objects | existing callers (Extractor, RagAnswerer, eval) stay untouched and outside this phase's files | detail | Builder | |
| 3 | 1 | Tool result name | `ChatMessage::toolResult(id, toolName, content)` carries the tool name; Ollama sends it as `tool_name` | Ollama matches results by name since it has no call ids; other drivers may ignore it | detail | Builder | |
| 4 | 1 | Message roles | string constants `ChatMessage::SYSTEM/USER/ASSISTANT/TOOL` with named constructors, no separate enum file | smallest surface | detail | Builder | |
| 5 | 1 | Ollama call ids | keep a non-empty `id` the model sends, else generate `call_` + 12 hex chars | newer Ollama versions may send ids | detail | Builder | |
| 6 | 1 | Missing tool arguments | a tool call without `arguments` (or `{}`, which PHP decodes as `[]`) reads as an empty argument object; a non-empty list, string or number raises `ModelResponseInvalid`; tool_calls that are not a list also raise it | `{}` and `[]` are indistinguishable after Laravel's JSON decoding | detail | Builder | |
| 7 | 1 | Empty arguments in the request | an assistant tool call with empty arguments is sent as `{}` (stdClass), and `tools` is omitted when the list is empty | Ollama expects an object | detail | Builder | |
| 8 | 1 | Ollama request options for tool chat | `stream: false`, `think: false`, `num_ctx` from the model's context size, same as `chat()` | consistent with the existing chat path | detail | Builder | |
| 9 | 1 | `supportsTools()` | true only when the model has `tool_calling` AND the driver implements `ToolChatDriver` | a capability flag on a driver without tool calling must not cause a failing request | detail | Builder | |
| 10 | 1 | Factory driver checks | `chat()` also raises `ModelCapabilityMissing` when the driver does not implement `ChatDriver` (message "Model "x" runs on the "y" driver, which cannot do chat/embeddings."), built with `new ModelCapabilityMissing(...)` inside the factory | symmetric with the embeddings check; `ModelCapabilityMissing.php` is not in the phase's files, so no new named constructor was added | detail | Builder | |
| 11 | 1 | Existing factory test | "throws ModelCapabilityMissing naming role, model and capability" now uses the extraction role (structured_output) instead of the query role | the query role no longer throws for a missing tool_calling flag (spec) | detail | Builder | |
| 12 | 1 | FakeModelDriver queue | tool-call replies share the reply queue with `replyWith()`; a queued string answers tool chat as plain content; a plain `chat()` meeting a queued tool-call reply throws LogicException; `failWith()` covers tool chat too; `check()` always passes | one ordered script per test is easiest to read | detail | Builder | |
| 13 | 1 | `ModelAuthenticationFailed` | subclass of `ModelHttpError` with a static `covers(int $status)` for 401/403, used by OllamaDriver; later drivers can reuse it | one place for the status rule | detail | Builder | |
| 14 | 1 | Config docs | `MODEL_PROVIDER_TIMEOUT` is not added to `.env.example` (not in the phase's files); the default of 60 applies | Phase 8 registers the drivers with it and may add the env line | detail | Builder | |
| 15 | 1 | Ollama timeout | OllamaDriver keeps `ithildin.ollama.timeout`; `providers.timeout` is meant for the external drivers | local models on 6 GB VRAM need the longer timeout | detail | Builder | |
| 16 | 2 | ToolArguments API | static `ToolArguments::validate(array $schema, array $arguments): ?ToolResult`, null when valid, else an error result naming the first bad field | the plan names it as a static call and wants an error result instead of an exception | detail | Builder | |
| 17 | 2 | ToolArguments coverage | also checks `number`, `boolean`, `array` (list only, with `items` type), `object`, and refuses unknown keys only when the schema sets `additionalProperties: false` | the tools need these; unknown keys get a message listing the allowed ones so the model can correct itself | detail | Builder | |
| 18 | 2 | ToolResult constructors | `ToolResult::data(array $data, nodes, edges, notes)` and `ToolResult::error(string)`; error payload is `{"error": "..."}` and cites nothing | one place for encoding and truncation | detail | Builder | |
| 19 | 2 | Truncation format | payload cut to the first N characters (mb-safe) plus "\n[truncated: the result was cut at N characters; ask for less]"; the cut payload is no longer valid JSON | the model reads text, the flag marks it for code | detail | Builder | |
| 20 | 2 | Citable item shapes | arrays as in the plan's Technical Design; edge `from`/`to` are nullable | ReadOnlyCypher's plain relationship values carry no start/end node ids and ReadOnlyCypher is outside this phase's files; Phase 5 tools can fill them | detail | Builder | |
| 21 | 2 | run_cypher citations | node = plain value with `labels` and `properties` whose `realm_id` equals the context realm and that has an `id`; relationship = plain value with `type` and `properties` (also the unbound relationships inside paths); found recursively in lists, maps and paths, deduplicated by id; `Note` and `NoteChunk` nodes are not cited (not entities; note citations need excerpt and date from PostgreSQL); `origin` defaults to `user`; node name is `name`, else `title` | matches the plan's ledger rules (origin default user) | detail | Builder | |
| 22 | 2 | run_cypher order of checks | global admin check first, then argument validation, then the query | proves no query runs for non-admins (tested with invalid Cypher that would otherwise give a server error) | detail | Builder | |
| 23 | 2 | run_cypher row note position | the `note: "cut at 100 rows"` key comes first in the payload | survives the character cut (tested) | detail | Builder | |
| 24 | 2 | Extra test file | `tests/Feature/Querying/ToolResultTest.php` for payload encoding and truncation | planned directory; keeps ToolArgumentsTest about validation | detail | Builder | |
| 25 | 2 | Code style | followed the existing project style (`! $x`, multi-line empty constructor bodies); `vendor/bin/pint` default rules disagree with the whole codebase (ReadOnlyCypher fails too), so pint was not applied | no pint.json in the project | detail | Builder | |
| 26 | 2, 7 | Wave 1 review: run_cypher rows are not realm-filtered, so with an external query model other realms' and private notes could leave the machine | run_cypher only with a local query provider: left out of the offered tools and refused in the tool otherwise (fix spec in Phase 7) | Raw Cypher is an admin learning tool; data leaving the machine must never depend on the query an admin types; rejected: realm-filtering arbitrary Cypher rows (not reliable for paths and aggregates) | scope | Oracle | |
| 27 | 3 | Embedding order | restore input order by each item's "index" | OpenAI-compatible APIs may return data out of order | detail | Builder | |
| 28 | 3 | Empty tool call arguments | sent as the JSON string "{}"; an empty or missing arguments string reads as {} | mirrors Ollama decisions 6 and 7 | detail | Builder | |
| 29 | 3 | Response format name | json_schema name is the fixed string "response" | the API requires a name; the plan gives none | detail | Builder | |
| 30 | 3 | Tool call ids | keep the id the service sends, else generate call_ + 12 hex | same as Ollama decision 5 | detail | Builder | |
| 31 | 3 | Driver construction | constructor (HttpFactory, int $timeoutSeconds) like OllamaDriver; registration and the providers.timeout binding are Phase 8 | per plan | detail | Builder | |
| 32 | 3 | Tool result name | ChatMessage tool name is not sent (OpenAI matches by tool_call_id) | API has no field for it | detail | Builder | |
| 33 | 3 | Test setup | tests build their own openai_compatible provider and model records, not seeded ones | seeded records are Ollama only | detail | Builder | |
| 34 | 4 | Forced tool name | structured chat uses a tool named "respond" | any fixed name works; one constant | detail | Builder | |
| 35 | 4 | Max tokens | public const AnthropicDriver::MAX_TOKENS = 4096 | the API requires max_tokens; no config key in this phase's files | detail | Builder | |
| 36 | 4 | Multiple system messages | joined with a blank line into one system string | the API takes a single system field | detail | Builder | |
| 37 | 4 | Consecutive tool results | merged into one user message with several tool_result blocks | the API wants all results of one assistant turn together | detail | Builder | |
| 38 | 4 | Empty tool input | sent as {} (stdClass) | same as Ollama | detail | Builder | |
| 39 | 4 | Malformed tool_use (no id/name, input not an object) | ModelResponseInvalid | consistent with the Ollama driver | detail | Builder | |
| 40 | 4 | Reply content | missing, non-list or empty content raises ModelResponseInvalid, except empty content with stop_reason end_turn, which is a final reply with empty text (revised by 69); a reply with only tool_use blocks gives empty text | tool-only replies are valid | detail | Builder | |
| 41 | 4 | Constructor | (HttpFactory, int timeoutSeconds) like OllamaDriver; Phase 8 must bind $timeoutSeconds to ithildin.providers.timeout and register 'anthropic' in AppServiceProvider |  | detail | Builder | |
| 42 | 4 | Test location of the factory check | in AnthropicDriverTest.php with a DriverRegistry built in the test (files list has no factory test) |  | detail | Builder | |
| 43 | 5 | Shared code of the three traversal tools | new class `app/Querying/Tools/GraphTraversal.php` (visible start node, edge and node conditions, followed relationship types, node and edge Cypher maps, plain-array rows, the one "not found" error) | get_neighbors, shortest_path and common_neighbors repeat all of it; new file in the planned `app/Querying/Tools/` directory | detail | Builder | |
| 44 | 5 | Which edges the graph tools follow | every ontology relationship type except `MENTIONED_IN` and `SAME_AS`; `Note` nodes are never on a path or returned; asking for either type is an error result like an unknown type | notes are not entities (they are cited through search_notes with excerpt and date from PostgreSQL) and `SAME_AS` only exists as a cross-realm link; without this, paths would hop through shared notes | detail | Builder | |
| 45 | 5 | Node conditions on a path | every node on a path is in the context realm, not a `Note`, and valid now; every edge passes `PermissionFilter::cypher()`; start and end nodes must pass `PermissionFilter::visibleNode()` | edges carry visibility, so a node reached through a visible edge is visible; one `Validity` instance per call is shared by all conditions so the bound `validity_at` is the same everywhere | detail | Builder | |
| 46 | 5 | Argument names | find_entity `{name}`, get_neighbors `{id, types?, depth?}` (depth integer 1..2, so 0 and 3 are refused by ToolArguments naming "depth"), shortest_path `{a, b}`, common_neighbors `{a, b, type?}`; all `additionalProperties: false` | short and as named in the plan's signatures | detail | Builder | |
| 47 | 5 | Synonyms in type filters | resolved through `Ontology::canonicalRelationship()` (e.g. "loves" follows LIKES) | the ontology already maps synonyms; the model may use them | detail | Builder | |
| 48 | 5 | Edge direction in get_neighbors | `direction` is `out` or `in` seen from the endpoint nearer the start node (`out` when both are at the same depth); edges keep `from`/`to` too; citations use the plain edge shape without direction | at depth 2 an edge can lie between two depth-1 nodes; `from`/`to` stay unambiguous | detail | Builder | |
| 49 | 5 | Payload shapes | find_entity `{entities: [{id,label,name,aliases}]}`; get_neighbors `{node, neighbours: [{id,label,name,depth}], edges}`; shortest_path `{hops, nodes, edges}` in path order, and `{hops: null, nodes: [], edges: [], note: "not connected within 4 hops"}` when none; common_neighbors `{a, b, neighbours: [{id,label,name,edges_a,edges_b}]}` ordered by name | nodes in payloads omit `origin`, edges include it; citations carry origin (default `user`) | detail | Builder | |
| 50 | 5 | Caps | get_neighbors at most 100 paths (`GetNeighbors::PATH_LIMIT`, shortest first) and common_neighbors at most 50 nodes (`CommonNeighbors::LIMIT`), each with a `note` when cut; find_entity keeps `NodeSearch::LIMIT` (20) | the plan asks for a result cap per call without a number | detail | Builder | |
| 51 | 5 | Citations | every returned node (including the start node and both ends) and every returned edge is citable; `valid_from`/`valid_to` are strings (`toString` of the Neo4j datetime) or null | matches the ToolResult item shapes of Phase 2 | detail | Builder | |
| 52 | 5 | Equal ids in common_neighbors | refused like in shortest_path | the result would just be the neighbours of one node, which get_neighbors covers | detail | Builder | |
| 53 | 5 | Not found message | `Node "{id}" not found; use find_entity to look up ids.` for unknown, invisible and other-realm ids, citing nothing | the same text apart from the id, tested per tool | detail | Builder | |
| 54 | 5 | `NodeSearch::anyLabel` return shape | `{id, label, name, aliases, origin}`, label = first ontology label of the node | FindEntity needs aliases for the payload and origin for the citation | detail | Builder | |
| 55 | 5 | Fixture helpers | `tests/Fixtures/querying/graph.php` (write facts through `GraphWriter`, raw Cypher, payload decoding), loaded with `require_once` from both test files | the planned fixtures directory; Pest does not autoload it | detail | Builder | |
| 56 | 5 | Test isolation note | the shared `neo4j-test` container was wiped and re-indexed by another lane during my runs (missing `entity_names` index, deadlocks, `EquivalentSchemaRuleAlreadyExists`); I ran my tests against a private throwaway `neo4j:5-community` container on the `ithildin_test` network (same image, APOC plugins volume, `NEO4J_URI` override via `docker compose run -e`), removed afterwards | lanes share one Neo4j test database, so concurrent graph tests are flaky; worth a per-slot Neo4j in `make test-lane` later (not changed, outside this phase's files) | detail | Builder | |
| 57 | 6 | Index name | `notes_text_fulltext_index`, created and dropped with raw `DB::statement` | Laravel's schema builder has no expression GIN index; the name is used by the migration test | detail | Builder | |
| 58 | 6 | NoteFulltextSearch return type | `list<string>` note ids, best `ts_rank` first, ties by note id; k defaults to `ithildin.retrieval.top_k` | callers only need the order; same default as NoteSearch | detail | Builder | |
| 59 | 6 | ts_rank normalisation | default (0, no length normalisation) | simplest; ranking quality belongs to the eval | detail | Builder | |
| 60 | 6 | Text without words | `websearch_to_tsquery` yields an empty query that matches nothing, so the result is `[]` without special-casing | Postgres handles it | detail | Builder | |
| 61 | 6 | ReciprocalRankFusion API | static `merge(list<list<string>> $rankings, int $k = ReciprocalRankFusion::K): list<array{id: string, score: float}>`, rank counted from 1, ties by id as strings; ids are prefixed internally so numeric ids stay strings | CandidateLookup needs the fused scores, so ids alone would not do; PHP turns numeric string keys into ints | detail | Builder | |
| 62 | 6 | search_notes arguments | only `query` (string, required, `additionalProperties: false`); the number of notes is `ithildin.retrieval.top_k` for both rankings and the merged list | keep the tool simple; no new config key | detail | Builder | |
| 63 | 6 | search_notes excerpt | the vector hit's best chunk, else the start of the text, cut at `SearchNotes::EXCERPT_CHARS` (300) multibyte characters with "…" appended | keeps 5 notes well under the 6000-character payload limit (chunks are up to 1500 characters) | detail | Builder | |
| 64 | 6 | search_notes date | `created_at` as ISO 8601 (`toIso8601String()`) | same string in payload and citation | detail | Builder | |
| 65 | 6 | search_notes payload | `{"notes": [{id, excerpt, created_at}]}`; with failed embeddings `{"note": "Vector search was unavailable; these are fulltext matches only.", "notes": [...]}` with the note first so it survives truncation (as RunCypher's row note); the citable notes are exactly the returned notes | matches ToolResult's citable note shape | detail | Builder | |
| 66 | 6 | search_notes embeddings failure | `ModelCallFailed`, `ModelNotConfigured` and `ModelCapabilityMissing` from the vector search all fall back to fulltext only | a realm without a usable embeddings model should still find notes by words | detail | Builder | |
| 67 | 6 | search_notes permission defence in depth | all merged ids are loaded through `PermissionFilter::notes()` and ids it does not return are dropped before the ranking is cut at top_k (revised by decision 69), so a stale vector chunk of a withdrawn note (chunk without `withdrawn_at`) never surfaces and never costs a slot | tested in the role-matrix test with a withdrawn note whose chunk is still in Neo4j, and with a withdrawn note as the best vector hit at top_k 3 | detail | Builder | |
| 68 | 6 | Test helpers | the role-matrix tests sort the dataset's expected kinds before comparing, since `roleMatrixKinds()` returns sorted kinds and the dataset lists are not sorted | dataset left untouched | detail | Builder | |
| 69 | 3, 4, 6 | Wave 2 review decisions (strict json_schema, Anthropic empty content after tools, stale hits after the top-k cut) | Three fix specs: strict false; empty content with end_turn is an empty final reply (decision 40 revised); filter stale hits before the cut (decision 67 revised) | Extraction must work on OpenRouter models; Claude legitimately returns empty content after tools; top_k should mean top_k visible notes; rejected: making ExtractionSchema strict-compliant (changes the extraction contract for every driver) | scope | Oracle | |
| 70 | 7 | AgentTools signature | `AgentTools::for(ToolContext)` instead of `for(user)` | the run_cypher rule (decision 26) also needs the realm's query provider | detail | Builder | |
| 71 | 7 | Local query model check | new `app/Querying/QueryDataStaysLocal::forRealm(realm)` resolves the query model through `ModelClientFactory::chat(Query, realm)->model()` and compares the provider's data_location with local; any RuntimeException (not configured, capability missing, Phase 8's refusal) reads as not local (fail closed) | one rule shared by AgentTools and RunCypher; ModelClientFactory is Phase 8's file this wave, so no new factory method | detail | Builder | |
| 72 | 7 | RunCypher edit outside the Files list | constructor gains `QueryDataStaysLocal`; order of checks is global admin, then local query model, then arguments; error "run_cypher is only available when the query model of this realm runs locally." | required by the phase's own last spec (Oracle decision 26); test added to RunCypherToolTest | detail | Builder | |
| 73 | 7 | GraphTraversal edit outside the Files list | `GraphTraversal::NOT_FOLLOWED` made public so AgentPrompt lists the same relationship types the tools follow | DRY; one-word visibility change, no other wave-3 lane touches it | detail | Builder | |
| 74 | 7 | System prompt content | lists ontology labels without `Note` and relationship types without `MENTIONED_IN` and `SAME_AS` (the ones the graph tools never follow, decision 44); today's date as Y-m-d from `CarbonImmutable::now()` | listing types the tools refuse would only produce error steps | detail | Builder | |
| 75 | 7 | History shape | `list<array{question: string, answer: string}>`, oldest first; the last `agent.history_turns` pairs are sent as user + assistant messages; 0 sends none | Phase 9's AskHistory can store exactly this | detail | Builder | |
| 76 | 7 | Answer tool | `answer` (required, non-blank string), `cited_node_ids`, `cited_edge_ids`, `cited_note_ids` (optional string arrays), `additionalProperties: false`; a blank answer or invalid arguments give an error result and count as malformed | models often omit empty lists | detail | Builder | |
| 77 | 7 | Step and malformed definition | every model round counts as a step against `agent.max_steps`; a step is malformed when the reply has no tool calls, when the driver raises `ModelResponseInvalid` (unreadable tool calls), or when every call in it is an unknown tool, has invalid arguments or is an invalid answer call; a well formed data call resets the count; the second malformed step in a row throws to the fallback with reason malformed | matches the edge case "two malformed steps in a row"; ModelResponseInvalid is treated as malformed rather than model_failed because the model, not the service, failed | detail | Builder | |
| 78 | 7 | Corrective message | every reply without tool calls is appended as an assistant message followed by the user message `AgentPrompt::CORRECTION`; the second such reply in a row ends the loop, so in practice one correction | simplest rule that satisfies "one corrective message" | detail | Builder | |
| 79 | 7 | Tools the loop runs | only offered tools by name; run_cypher for a non-admin is therefore "There is no tool "run_cypher"" (and RunCypher refuses on its own too); arguments are checked with `ToolArguments::validate` in the loop before the tool runs, so invalid arguments are known to be malformed | the error flag of ToolResult cannot tell "not found" from "invalid" | detail | Builder | |
| 80 | 7 | Answer in a reply with other calls | calls run in order; a valid answer call returns at once, citing items from earlier steps and earlier calls of the same reply / |  | detail | Builder | |
| 81 | 7 | Loop stop | new `app/Querying/AgentStopped` exception (reason, tool log so far, previous failure); `AgentAnswerer` catches it and runs the fallback | keeps AgentLoop's return type a QueryAnswer | detail | Builder | |
| 82 | 7 | Tool log | new `app/Querying/ToolCallLog`: entries `{name, arguments, nodes, edges, notes, error}` (counts, error message from the payload or null); the fallback continues the agent's log, so QueryAnswer::toolLog holds the agent's calls followed by the fallback's | the eval (Phase 12) wants every call of the answer | detail | Builder | |
| 83 | 7 | QueryAnswer | `text, citations, mode ('agent'/'fallback' constants), ?FallbackReason, toolLog`, plus `usedFallback()` and `hasNoCitedSources()` / |  | detail | Builder | |
| 84 | 7 | FallbackReason | string enum `no_tool_calling, step_limit, malformed, model_failed` with `description()` for the notice | Phase 9 shows the notice | detail | Builder | |
| 85 | 7 | Citation | `kind` (constants `KIND_NODE/KIND_EDGE/KIND_NOTE`, values node/edge/note), `id`, `label`, `origin`, `fromEnrichment()`; label = node name (else its label), edge "FromName TYPE ToName" when the ledger holds both end nodes, else the type, note = excerpt; note origin is always user; empty origin defaults to user | constant names avoid `::NOTE`, which the NoteQueryAudit pattern `:Note\b` flags | detail | Builder | |
| 86 | 7 | Ledger matching | ids are trimmed and must match exactly; non-scalar ids are ignored; each item cited once, nodes then edges then notes in cited order / |  | detail | Builder | |
| 87 | 7 | AgentAnswerer without a query model | any RuntimeException from `ModelClientFactory::chat(Query)` becomes `CouldNotAnswer::callFailed` | also covers Phase 8's ExternalModelRefused whatever its parent class is, as long as it is a RuntimeException | detail | Builder | |
| 88 | 7 | Fallback words | lowercased letter/digit words of at least 3 characters, distinct, at most 8 (`FallbackPipeline::MAX_WORDS`), one find_entity call per word (NodeSearch requires every typed word as a prefix, so the whole question finds nothing); top 3 entities by number of words that matched them, first found first on a tie | no stopword list needed: short and unmatched words cost one cheap call | detail | Builder | |
| 89 | 7 | Fallback context | lines `[note id] Y-m-d: excerpt`, then `[edge id] From (from-id) TYPE To (to-id)`, then `[node id] Label: name` for nodes no fact names; added in that order until the first line that does not fit `ContextBudget::forContextSize(context_size or retrieval.fallback_context_size)->withoutQuestion(question)->characters`; only items on lines that were sent go into the ledger | ContextBudget::fit works on NoteHits only, so its character budget is used directly; citing something the model never saw would be wrong | detail | Builder | |
| 90 | 7 | Fallback with nothing found | `FallbackPipeline::NOTHING_FOUND` ("No matching notes or entities found.") without a chat call, no citations | same idea as RagAnswerer's no matching notes | detail | Builder | |
| 91 | 7 | Fallback reply parsing | JSON object, else the first `{...}` in the text, else the whole trimmed text as an answer without citations; a JSON object without a non-blank answer or a blank reply is `CouldNotAnswer::malformedReply`; the chat failing is `CouldNotAnswer::callFailed`; the JSON schema (all four keys required) is sent only when the model has structured_output | "parsed leniently otherwise" | detail | Builder | |
| 92 | 7 | PlainSearch return shape | `array{entities: list<{id,label,name,origin}>, notes: list<{id,excerpt,created_at}>}` from the citable items of find_entity and search_notes | the same item shapes as citations; no value object until Phase 9 needs one | detail | Builder | |
| 93 | 7 | Test isolation | the shared neo4j-test was wiped and re-indexed by the parallel lane during my runs again (missing entity_names index); I ran my tests against a private throwaway `neo4j:5-community` container `ithildin-neo4j-lane7` on the `ithildin_test` network (APOC plugins volume, `-e NEO4J_URI=bolt://neo4j-lane7:7687`), removed afterwards | same as decision 56; a per-slot Neo4j in `make test-lane` would fix it | detail | Builder | |
| 94 | 7 | Verification | Querying, ModelProviders, Retrieval, Graph, Extraction and NoteQueryAudit suites: 1091 tests green on the lane after the audit fix / |  | detail | Builder | |
| 95 | 8 | ExternalModelRefused base class | extends ModelNotConfigured, named constructor for(realm, role, model), message 'Realm "X" only allows local models, but the {role} role resolves to "{model}" ({location}).' | callers that already fall back on a missing model (search_notes, plain search, extraction) keep working without new catch blocks; nothing is sent either way | detail | Builder | |
| 96 | 8 | Local-only flag source in the factory | the realm object's flag OR a fresh read of realms.local_models_only from the database | a stale Realm instance must never let an external model through ("even if the database says otherwise") | detail | Builder | |
| 97 | 8 | Factory API for the notice | new public ModelClientFactory::model(ModelRole, ?Realm): ProviderModel (override, local-only guard, default; no capability check; null realm = default only); private resolve() now calls it and adds the capability check | LeavesThisMachine and the later settings page must describe exactly the model the factory hands out (DRY); one resolution path | detail | Builder | |
| 98 | 8 | LeavesThisMachine texts | "{data} go to {provider name} in the {EU/US}." with data per role: embeddings "Note text and questions", extraction "Note text and candidate names", query "Questions, facts and note excerpts from tools"; upstream: " {provider} forwards each request to an upstream model host, whose data policy applies." | wording from the plan's Technical Design; the per-role data lives in LeavesThisMachine (ModelRole is outside the phase files) | detail | Builder | |
| 99 | 8 | LeavesThisMachine when nothing would be handed out | ModelNotConfigured (incl. ExternalModelRefused) gives "Nothing." | the factory refuses, so no data leaves | detail | Builder | |
| 100 | 8 | provider_checks columns | id, model_provider_id (cascade), provider_model_id nullable (cascade), kind string, succeeded bool, message text nullable, duration_ms unsigned int, tokens_per_second float nullable, created_at (no updated_at), index (model_provider_id, created_at); ProviderCheck::KIND_TEST and KIND_TOKENS_PER_SECOND constants | the plan's column list; a connection-only test has no model | detail | Builder | |
| 101 | 8 | Realm::local_models_only fillability | cast to boolean, not added to Realm's Fillable | only ModelSettings::setLocalOnly (Phase 13) should change it; it can use forceFill or add it then | detail | Builder | |
| 102 | 8 | Driver timeout binding | one contextual binding for [OpenAiCompatibleDriver, AnthropicDriver] to ithildin.providers.timeout; Ollama keeps ithildin.ollama.timeout (decision 15) | per plan | detail | Builder | |
| 103 | 8 | Test for driver registration | new tests/Feature/ModelProviders/DriverRegistrationTest.php re-runs AppServiceProvider::register() (the suite fakes the registry) and checks names and timeouts via reflection | no registration test file in the phase list | detail | Builder | |
| 104 | 8 | Existing tests touched | SeedOllamaLocalTest counts and looks up providers by name 'Ollama local'; AnthropicDriverTest, OpenAiCompatibleDriverTest and ProviderSchemaTest renamed their own providers ('Anthropic test', 'OpenRouter EU test', 'Encrypted router') | model_providers.name is unique and the new seed now creates 'Anthropic' and 'OpenRouter EU' in every test database | detail | Builder | |
| 105 | 8 | .env.example MODEL_PROVIDER_TIMEOUT | not added (file outside the phase list); config default 60 applies | decision 14 left it optional | detail | Builder | |
| 106 | 8 | Note for the orchestrator | between commits 47ab9e1 and 414afe3 AnthropicDriverTest and OpenAiCompatibleDriverTest fail on the unique provider name; the lane head is green |  | detail | Builder | |
| 107 | 8 | Test run note | the shared neo4j-test was being written by another lane, so graph tests failed with foreign-node errors; I ran the whole suite against a private throwaway neo4j:5-community container on ithildin_test (NEO4J_URI override, removed afterwards): 2388 passed, 1 failed = TestIsolationTest's expected neo4j-test URI check (caused by the override only) |  | detail | Builder | |
| 108 | 11, 13 | `maskedKey()` lives on ModelProvider (outside Phase 11 Files); open embedding switches as an in-use reason while `embedding_switches` is built in the same wave | `maskedKey()` on `app/Models/ModelProvider.php` as the spec says (no other wave 4 lane edits it); the open-switch reason moves to a Phase 13 spec once Phase 10 is merged | No guessed column names or dead table guards; rejected: masking in ProviderAdministration, a Schema::hasTable guard | detail | Oracle | |
| 109 | 9 | Citation node type | added optional `type` to Citation, set by CitationLedger for nodes | needed to link only Person citations to the person page; other nodes have no page (edited Citation.php, CitationLedger.php, CitationLedgerTest outside the listed Files) | detail | Builder | |
| 110 | 9 | Clear route | DELETE /ask named ask.clear, redirect to ask.show | spec says "a clear action" | detail | Builder | |
| 111 | 9 | Note citations | shown by excerpt label only, no date | Citation carries no date | detail | Builder | |
| 112 | 9 | Non-Person entities | shown as plain text, not linked | no entity page exists | detail | Builder | |
| 113 | 9 | History kept at min 1 turn | max(1, history_turns) | newest answer must always show | detail | Builder | |
| 114 | 9 | Search query max length 500 | validation | detail | detail | Builder | |
| 115 | 9 | Test infra: `make test-js` recreated the shared postgres container (it recovered); I ran Vitest with `docker compose --profile test run --rm --no-deps test` instead. The shared neo4j-test gives intermittent DeadlockDetected failures when lanes run in parallel; "Ask/Search" passed fully in 2 of 5 runs, failures were Neo4j deadlocks. |  |  | detail | Builder | |
| 116 | 10 | embedding_switches columns | id, realm_id (cascade), from_provider_model_id nullable (nullOnDelete), to_provider_model_id (cascade), status string default queued, total/embedded/failed unsigned int default 0, error text nullable, actor_id nullable users (nullOnDelete), started_at, finished_at, timestamps, index (realm_id, status) | the plan's column list; `error` added so the admin screen (Phase 15) can show why a switch failed | detail | Builder | |
| 117 | 10 | Open switch | queued and running are open (`EmbeddingSwitchStatus::isOpen()`, `EmbeddingSwitch::open()` scope); failed is closed, so a failed switch does not block a new start with another model | otherwise one failure would lock the realm onto a target the admin may want to abandon | detail | Builder | |
| 118 | 10 | Refusal type | new `App\ModelProviders\Exceptions\EmbeddingSwitchRefused` (RuntimeException) with named constructors noEmbeddings, alreadyCurrent, external, alreadySwitching, notFailed, superseded | one exception for the settings and screen to catch; new file in the planned `Exceptions/` directory | detail | Builder | |
| 119 | 10 | Race on start | start() locks the realm row (lockForUpdate) inside the transaction before checking for an open switch; the job is dispatched afterCommit | two admins starting at once cannot both open a switch | detail | Builder | |
| 120 | 10 | Current model in start() | `ModelClientFactory::model(Embeddings, realm)`; a realm whose model does not resolve (not configured, ExternalModelRefused) has `from_provider_model_id` null and may start a switch | the switch is how such a realm gets a working model again | detail | Builder | |
| 121 | 10 | pendingEmbeddings guards | uses the newest open switch; for a local-only realm (flag read fresh from the database) a non-local target raises ExternalModelRefused even when the row was written straight into the database; checks the embeddings flag and the driver like embeddings(); does not check `enabled` | same fail-closed rule as Phase 8's factory guard; the driver/client construction is shared with embeddings() through a private embeddingsClient() | detail | Builder | |
| 122 | 10 | Dual embedding failure | NoteEmbedder embeds with the current model first (status recorded with the current model), then with the pending target; a failure of the target (or of resolving it) is reported with report() and swallowed | the capture's search embedding already succeeded, and the switch job's final check finds the note without target chunks and fails the switch, so retry picks it up; letting it throw would make EmbedNote retry and finally mark a correctly embedded note failed | detail | Builder | |
| 123 | 10 | Stale chunks without a switch | when no switch is open, NoteEmbedder::embed() removes the note's chunks of other models after writing (new NoteGraphWriter::deleteNoteChunksExcept(noteId, modelId)) | keeps `make reembed` and `make rebuild-notes` behaving as before (ReembedCommandTest "moves every realm on the default to a new default model" relied on write() wiping other models' chunks); write() itself only replaces its own model's chunks, as the spec says | detail | Builder | |
| 124 | 10 | Legacy chunk ids | write() deletes old chunks by `embedding_model_id`, not by id, so chunks written before this change (`{note}:{position}`) are replaced on the next write of the same model | existing installs upgrade without a rebuild | detail | Builder | |
| 125 | 10 | Note queries stay in allowlisted files | the job never queries notes itself: NoteEmbedder gained notesWithout(realm, modelId), countNotes(realm), adopt(realm, modelId) and embedWith(note, client); NoteGraphWriter gained noteIdsWithChunksOf(realmId, modelId), deleteChunksExcept(realmId, modelId) and deleteNoteChunksExcept(noteId, modelId) | NoteQueryAudit's allowlist (outside the phase files) already covers NoteEmbedder and NoteGraphWriter; SwitchRealmEmbeddings is not on it | detail | Builder | |
| 126 | 10 | Missing notes | "missing" = notes of the realm that are not withdrawn and have no NoteChunk of the target model in Neo4j; the job embeds those, then recomputes; any failure or remaining missing note fails the switch | retry then naturally embeds only the missing notes, including captures whose target embed failed | detail | Builder | |
| 127 | 10 | Counters | total = non-withdrawn notes at job start, embedded starts at total minus missing and is incremented per note, failed counts this run's failures (reset on retry) | gives the progress bar of Phase 15 meaningful numbers on retry too | detail | Builder | |
| 128 | 10 | Finish order | realm setting, note_embeddings (adopt) and switch `done` in one PostgreSQL transaction; then deleteChunksExcept and EmbedEntityNames::dispatch | if the chunk delete fails after commit, leftover old chunks are harmless (NoteSearch filters on the model id) while the realm is already consistent | detail | Builder | |
| 129 | 10 | Pin removal | target equal to `model_role_defaults` embeddings model id deletes the realm's embeddings row; otherwise updateOrCreate | per spec | detail | Builder | |
| 130 | 10 | Job settings | tries 1, timeout 3600, afterCommit; failed() marks an open switch failed with the exception message | per-note failures are handled inside; an unexpected error (e.g. ExternalModelRefused for the target) must close the switch instead of leaving it open forever | detail | Builder | |
| 131 | 10 | retry() | only a `failed` switch, only when no newer switch exists for the realm (id greater), refuses an external target when the realm became local-only; resets failed, error and finished_at, sets queued and dispatches | a retried old switch must never overwrite a newer decision | detail | Builder | |
| 132 | 10 | Known race (accepted) | a capture whose NoteEmbedder resolved the clients just before a switch finished can write old-model chunks after the cleanup and record the old model in note_embeddings | harmless for search (filtered by model id); the next embed of that note cleans it up; not worth a lock across the model call | detail | Builder | |
| 133 | 10 | Test support | new tests/Support/MarkerFailingEmbeddingsDriver.php (embeddings-only driver that fails inputs containing "unembeddable", otherwise delegates to the shared FakeModelDriver), registered per test under the driver name `marker_failing` | FakeModelDriver can only fail every model at once; this simulates one failing target or one failing note without touching the shared fake | detail | Builder | |
| 134 | 10 | Existing tests touched | NoteGraphWriterTest: removed "replaces the chunks of a note and leaves other notes alone" (asserted the old wipe-all-models behaviour; replaced by NoteGraphWriterChunksPerModelTest) and the prune test now expects `{note}:1:0` chunk ids | behaviour change required by the spec | detail | Builder | |
| 135 | 10 | Test run note | the shared neo4j-test was being written by other lanes (random foreign-node failures), so I ran against a private throwaway neo4j:5-community container on the test network (NEO4J_URI override, removed afterwards). Full suite: 2453 passed, 10 failed = TestIsolationTest's neo4j-test URI check (caused by the override) and the 9 Backup/Restore tests (the private container has no APOC); the Backup/Restore tests pass on the shared neo4j-test (29 passed) / |  | detail | Builder | |
| 136 | 11 | Refusals for delete/disable | new `App\ModelProviders\ProviderChangeRefused` (RuntimeException, message = action plus reasons) | matches the project's `*Refused` domain exceptions; field errors stay `ValidationException` so screens can show them per field | detail | Builder | |
| 137 | 11 | New providers via create are disabled | `enabled` false on create; separate `enable()`/`disable()` | external providers are off by default; enabling is an explicit admin act after a test | detail | Builder | |
| 138 | 11 | maskedKey threshold | `••••` plus last four characters only when the key is longer than 8 characters, only `••••` otherwise, null without a key | "at most the last four" must not reveal most of a short key | detail | Builder | |
| 139 | 11 | ProviderUsage API | `reasons(provider)`, `modelReasons(model)`, `defaultReasons(provider)`; reasons are readable sentences ("Default model for the query role.", "Model for the extraction role in realm \"Music\".", "2 logged model calls.", "1 note embedded with its models.", "1 eval run.") | one class serves delete, model delete and disable; sentences can be shown as-is on Phase 14 screens | detail | Builder | |
| 140 | 11 | Model validation | name unique per provider; `dimensions` required when embeddings is accepted (1..65535); embeddings on a driver without `EmbeddingsDriver` is a validation error on `embeddings` ("The \"anthropic\" driver cannot embed text.") | spec plus field-level errors for the screens | detail | Builder | |
| 141 | 11 | ProviderTester has no actor parameter | `test(provider)` as in the spec; authorization stays with the Phase 14 admin controllers | the tester changes nothing but a check row; ProviderAdministration does enforce global admin | detail | Builder | |
| 142 | 11 | Sample model choice | first model by id with `embeddings` false, else the first model; chat on a non-embeddings model of a ChatDriver, else one Query-purpose embedding | spec wording "first chat model, else one embedding" | detail | Builder | |
| 143 | 11 | Test result messages | "Connected. Model \"x\" replied: OK", "Connected. Model \"x\" returned a vector of N numbers.", "Connected. There is no model to try.", "Connected. Model \"x\" failed: ...", refused key "The provider refused the API key (HTTP 401)." (also for 403 with its status) | readable as one line on the providers page | detail | Builder | |
| 144 | 11 | Provider test works on disabled providers and writes no model_calls row | drivers are called directly, not through ModelClientFactory | a provider must be testable before enabling; provider_checks holds realm-less calls (decision 1) | detail | Builder | |
| 145 | 11 | TokensPerSecond target | the default query model from `ModelClientFactory::model(Query, null)`; refused with new `TokensPerSecondRefused` when its provider is not `local` or not on the Ollama driver; a failing call is recorded as a failed check (tokens_per_second null) and returned, not thrown | the settings page can show the last result either way | detail | Builder | |
| 146 | 11 | TokensPerSecond prompt and rounding | `TokensPerSecond::PROMPT` = "Write three short sentences about moonlight on a river."; rate stored rounded to 0.1; message "30.0 tokens per second on \"model\"." | fixed prompt keeps measurements comparable | detail | Builder | |
| 147 | 11 | `OllamaDriver::measure(model, prompt): float` | POST /api/chat (stream false, think false, num_ctx), `eval_count / (eval_duration / 1e9)`; missing or non-integer timing raises `ModelResponseInvalid` | plan's `/api/chat` timing source | detail | Builder | |
| 148 | 12 | Tool log needs note ids | added note_ids to every ToolCallLog entry (Phase 7 files ToolCallLog, QueryAnswer, FallbackPipeline, AgentStopped docblocks, AgentLoopTest expectation updated) | retrieved notes cannot be derived from counts | detail | Builder | |
| 149 | 12 | Existing EvalCommandTest | now runs with --rag | agent is the default mode | detail | Builder | |
| 150 | 12 | Report layout | separate tool tables (per type, per question) instead of extra columns in the recall table | keeps existing report tests and columns intact | detail | Builder | |
| 151 | 12 | Agent CouldNotAnswer | stored with empty retrieved ids | no hits are known | detail | Builder | |
| 152 | 12 | EvalSummary files EvalRunSummary/EvalReport: EvalReport unchanged |  |  | detail | Builder | |
| 153 | 13 | Refusal type | new App\ModelProviders\Exceptions\ModelSettingRefused (RuntimeException) with missingCapability, disabledProvider, external, externalRoles; authorization stays AuthorizationException; EmbeddingSwitchRefused from EmbeddingSwitches::start passes through unchanged | one exception for the Phase 15 screen to catch next to the switch's own refusal; new file in the planned Exceptions/ directory | detail | Builder | |
| 154 | 13 | setForRealm return type | ?EmbeddingSwitch: the started switch for an embeddings change, null when the setting was written at once | the screen can show the switch it just started | detail | Builder | |
| 155 | 13 | Clearing an embeddings override (null) | starts a switch back to the role default when the realm currently resolves to another model (the job removes the pin when it finishes, decision 129); when the realm already resolves to the default (pin on the default, or pin on a disabled provider) the row is deleted at once | "null clears the override" must not make search jump to a model without chunks | detail | Builder | |
| 156 | 13 | Order of checks in setForRealm | capability, enabled provider, local-only (flag read fresh from the database) before any switch; so an external embeddings model for a local-only realm is a ModelSettingRefused, not an EmbeddingSwitchRefused | one refusal type for settings rules | detail | Builder | |
| 157 | 13 | setLocalOnly(true) external check | per role: an override row on a non-local provider counts even when that provider is disabled (it would serve again once re-enabled); otherwise the factory's resolved model (ExternalModelRefused also counts); roles named in ModelRole::cases() order (embeddings, query, extraction); setLocalOnly(false) is always allowed; written with forceFill (decision 101) | avoids a hidden external override coming back after re-enabling a provider | detail | Builder | |
| 158 | 13 | "Follows the default" | a realm follows the default for a role when it has no override, or the factory would skip its override (disabled provider, or external override on a local-only realm); used for pinning and for overview's inherited flag | same rule as ModelClientFactory::model() | detail | Builder | |
| 159 | 13 | Embeddings default change | in one transaction: pin the old default on every following realm, write the new default, then start a switch per pinned realm; skipped (pin kept) for a local-only realm when the new model is external and for a realm that already has an open switch (its running switch decides; no exception); setting the current default again changes nothing; when there was no old default the default is written directly | a realm already switching would otherwise make setDefault fail halfway | detail | Builder | |
| 160 | 13 | Overview shape | ModelSettingsOverview (readonly) with public realms (ordered by name) and for(?Realm, ModelRole) returning array{model, inherited, selectable, leaves, switch}; model is null when nothing resolves (not configured or ExternalModelRefused); inherited is false for the defaults scope; selectable ordered by provider name then model name | one planned file, arrays the Blade view can read directly | detail | Builder | |
| 161 | 13 | Overview switch | the realm's newest switch when it is open or failed (failed so Phase 15 can show the retry button); a done switch or an older failed one under a newer switch is not shown | Phase 15 spec needs a retry button for a failed switch; EmbeddingSwitches::retry refuses superseded switches anyway | detail | Builder | |
| 162 | 13 | Open switch usage reason | sentence "Open embedding switch in realm \"Music\"." once per realm (distinct), ordered by realm name, placed after realm settings and before history counts | same style as the existing reasons | detail | Builder | |
| 163 | 13 | Open point (not built, outside the spec): setDefault for the query or extraction role to an external model does not pin anything on local-only realms that inherit the default, so those realms then get ExternalModelRefused from the factory until an admin sets a local override; the Oracle may want the same pin-the-old-local-model rule as for embeddings, or a refusal |  |  | detail | Builder | |
| 164 | 14 | Test result display | POST test redirects to the list, where the recorded last check shows the message | no new storage needed, the tester already records a ProviderCheck | detail | Builder | |
| 165 | 14 | Refusals (ProviderChangeRefused) | redirect to the list with a `provider` error (`model` error on the edit page) | reuses the error bag, same as the ontology screen | detail | Builder | |
| 166 | 14 | Guard | new trait RequiresGlobalAdmin for the index/create/edit/test actions; mutating actions rely on ProviderAdministration's own authorization | DRY with the existing admin controllers' pattern | detail | Builder | |
| 167 | 14 | Model forms | inline on the edit page, no separate model routes for create/edit views | plan lists only store/update/destroy for models | detail | Builder | |
| 168 | 14 | Test provider deletion asserts on the specific record, since migrations seed providers |  |  | detail | Builder | |
| 169 | 15 | Route names | admin.models.show, update-role, local-only, measure, retry-switch | spec only lists the actions | detail | Builder | |
| 170 | 15 | Retry route takes a numeric id and finds the switch after the admin guard | avoids model binding returning 404 before the 403 for non-admins |  | detail | Builder | |
| 171 | 15 | Defaults scope without a model | InvalidArgumentException turned into a "model" error | ModelSettings has no clear-default; select has no blank option there anyway | detail | Builder | |
| 172 | 15 | Tokens per second refusal shown under error key tokens_per_second; local-only refusal under local_only; others under model | per-field display |  | detail | Builder | |
| 173 | 15 | Navigation item "Model providers" points to admin.models.show and stays current on admin.models.* and admin.providers.* | spec |  | detail | Builder | |
| 174 | 15 | Recent calls realm names come from a Realm pluck, no relation added to ModelCall | ModelCall is outside the phase files |  | detail | Builder | |

## Amendment Log

| Date | Phase | Change | Reason | ADR |
|------|-------|--------|--------|-----|
