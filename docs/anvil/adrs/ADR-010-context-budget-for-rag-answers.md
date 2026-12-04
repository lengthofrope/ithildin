# ADR-010: A context budget for RAG answers

**Date:** 2026-12-04
**Status:** Accepted
**Tags:** perf
**Phase:** PLAN-002 Phase 5

## Context

`RagAnswerer` puts the full text of the top-k retrieved notes in the prompt (decision 46). A note can be 20,000 characters long, so five long notes plus the instructions exceed the context of the default query model (32,768 tokens for `qwen3:4b`). Ollama truncates an oversized prompt without any error, and it only uses a larger context when the request asks for one (`num_ctx`); which can drop the instructions or notes and leave answers ungrounded or wrongly cited. The Phase 5 review flagged this and the Oracle ruled on it (PLAN-002 decision 49).

## Decision

`RagAnswerer` derives a character budget from the resolved query model's `context_size` (the provider model record, never the Ollama config). The budget is the context size times a conservative 3 characters per token, minus a reserve for the instructions, the question and the reply (25% of the context or 1,024 tokens, whichever is larger). Without a `context_size`, `ithildin.retrieval.fallback_context_size` (8,192) applies. Notes are added whole in retrieval order while they fit. The first note that does not fit is cut to the remaining budget, as a window centred on its best chunk, but only if at least that chunk fits; every later note is left out. The top-ranked note is always included. Notes left out of the prompt are also removed from the answer's hits and from the allowed citations. A cut note is labelled `[id] (excerpt)`, and the question's length is subtracted from the budget. The Ollama driver sends the model's `context_size` as `num_ctx`, so the server really runs at the size the budget assumes. The seeded default is 8,192 tokens: the KV cache for `qwen3:4b` is about 1.2 GB at 8k versus about 4.7 GB at 32k, next to about 2.6 GB of weights and the embeddings model on the 6 GB RTX A1000 (decision 52).

## Deviation from Plan

This amends decision 46 (full note text for every retrieved note): full text stays the rule for as long as it fits.

## PRD Reference

PRD-002 criterion 11: answers cite only notes that were retrieved and visible.

## Consequences

### Positive
- Prompts never overflow silently; short notes, the common case, are unchanged.
- An answer's hits are exactly what the model saw.

### Negative
- Long notes beyond the budget do not reach the model even though they were retrieved.
- The 3 characters per token ratio is an estimate, not a tokenizer.
