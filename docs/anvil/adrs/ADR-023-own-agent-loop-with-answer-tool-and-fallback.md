# ADR-023: Own agent loop with a terminal answer tool and a fixed fallback

**Date:** 2026-12-05
**Status:** Accepted
**Tags:** api, security
**Phase:** PLAN-008 Phase 7

## Context

PRD-007 wants agentic querying without an agent or GraphRAG framework. Citations may come only from what the tools returned. There must be an answer even when the local model cannot call tools reliably.

## Decision

- **The loop.** An own loop, `AgentLoop`, sends:
  - a system prompt with the realm, the date and the ontology, and no permission rules (those live in the tools);
  - the last history turns;
  - the tool definitions from `AgentTools::for(context)` plus a terminal `answer` tool.
- **Running tools.** Each tool call runs in the caller's context. The loop ends only through `answer`.
- **Steps.** Every round is a step, up to `ithildin.agent.max_steps` (6).
  - A reply without tool calls gets a correction.
  - The loop stops on two malformed steps in a row, on the step limit, or on a failed model call.
  - A query model without tool calling never enters the loop.
- **Fallback.** In those cases `FallbackPipeline` answers. It runs `search_notes`, `find_entity` per word and `get_neighbors` for the top 3 entities, then makes one chat call fitted to the context budget. The answer carries the reason for the fallback.
- **Citations.** A `CitationLedger` per answer keeps only cited ids that a tool returned (in the fallback, only items sent to the model). Each citation carries its origin, user or enrichment.
- **`run_cypher`** is offered and runs only for global admins whose realm query model is local.

Rejected:
- Ending on a plain text reply: no structured citations.
- Free-form citations by the model: invented ids.
- A framework such as LangChain or Graphiti: goal 1 of the project is building each layer by hand.

## PRD Reference

PRD-007 acceptance criteria 5 (citations), 6 (fallback) and 3 (`run_cypher` guard).

## Consequences

- There is no framework to learn or upgrade.
- Behaviour is testable with a scripted fake driver.
- The fallback rate stays high until a local model calls tools reliably.
- The answer tool costs one extra model round.
