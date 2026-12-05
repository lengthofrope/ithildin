# ADR-021: Driver role interfaces and an own tool-call message format

**Date:** 2026-12-05
**Status:** Accepted
**Tags:** api, stack
**Phase:** PLAN-008 Phase 1

## Context

PRD-007 adds tool calling for the agent and two drivers next to Ollama: `openai_compatible` and `anthropic`. Until now `ModelDriver` required `embed()` and `chat()`, so every driver had to support both, but Anthropic has no embeddings API. The three APIs also describe tool calls differently: Ollama returns arguments as an object and gives no call ids, OpenAI-compatible APIs send arguments as a JSON string with a `tool_call_id`, and Anthropic uses `tool_use` and `tool_result` content blocks. CLAUDE.md rules out agent frameworks, so the message format and the loop are own code.

## Decision

- `ModelDriver` only holds `check(ModelProvider)`, the connection check. A driver also implements the role interfaces its API allows: `EmbeddingsDriver::embed()`, `ChatDriver::chat()` (optional JSON schema, messages stay `{role, content}` arrays) and `ToolChatDriver::chatWithTools(model, messages, tools): ToolChatReply`. `OllamaDriver` implements all three; `check()` calls `GET /api/tags`.
- Own, vendor-neutral value objects: `ChatMessage` (system, user, assistant with optional `toolCalls`, tool result with `toolCallId` and `toolName`), `ToolDefinition` (name, description, JSON schema), `ToolCall` (id, name, arguments object) and `ToolChatReply` (content and tool calls). Each driver maps them to its API and back. When the API sends no call id (Ollama), the driver generates one, so results can always answer to an id.
- A driver validates tool calls: arguments that are not an object, or a call without a function name, raise `ModelResponseInvalid`. Missing arguments read as an empty object.
- HTTP 401 and 403 raise `ModelAuthenticationFailed`, a `ModelHttpError`, in every driver path; timeouts stay `ModelTimeout`.
- `ChatClient` gains `chatWithTools()` (logged as operation `chat_tools`) and `supportsTools()` (model flagged `tool_calling` and driver implements `ToolChatDriver`). `chatWithTools()` on a client without tool support raises `ModelCapabilityMissing` before any request.
- The factory hands out a query client for a model without tool calling instead of refusing it, so the agent can switch to the fixed pipeline; extraction still requires structured output and the settings still require tool calling for the query role. The factory raises `ModelCapabilityMissing` when the provider's driver does not implement `EmbeddingsDriver` (for `embeddings()`) or `ChatDriver` (for `chat()`).

## PRD Reference

PRD-007 #6 and #8; CLAUDE.md "one provider factory" and "no agent frameworks".

## Consequences

### Positive
- A driver implements only what its API offers; Anthropic needs no fake `embed()`.
- The agent loop and fallback depend on one message format, not on vendors.
- A model without tool calling no longer breaks Ask; it degrades to the fallback.

### Negative
- Each driver carries its own mapping code for messages and tool calls, tested against faked HTTP.
- `chat()` and `chatWithTools()` use different message shapes (arrays versus `ChatMessage`); existing callers of `chat()` were left unchanged.

### Code/Data Changes
- `ModelDriver`, new `EmbeddingsDriver`, `ChatDriver`, `ToolChatDriver`, `ChatMessage`, `ToolDefinition`, `ToolCall`, `ToolChatReply`, `ModelAuthenticationFailed`; `ChatClient`, `ModelChatClient`, `ModelEmbeddingsClient`, `ModelClientFactory`, `OllamaDriver`; `tests/Support/FakeModelDriver` (`replyWithToolCalls()`, `toolChatRequests()`).
- `config/ithildin.php`: `providers.timeout` (`MODEL_PROVIDER_TIMEOUT`, 60) and `agent.max_steps`, `agent.history_turns`, `agent.max_tool_result_chars`.

### Migration / Operational Impact
- None; no schema change.

Index line for `docs/anvil/adrs/README.md`:

| [ADR-021](ADR-021-driver-role-interfaces-and-own-tool-call-format.md) | api | Driver role interfaces and an own tool-call message format | PLAN-008 Phase 1 | Accepted | 2026-12-05 |
