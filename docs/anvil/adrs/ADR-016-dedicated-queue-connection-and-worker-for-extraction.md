# ADR-016: Dedicated queue connection and worker for extraction

**Date:** 2026-12-05
**Status:** Accepted
**Tags:** stack
**Phase:** PLAN-005 Phase 2

## Context

An extraction makes up to two local LLM calls of up to `OLLAMA_TIMEOUT` (120 s) each. The single queue worker used the default 60 s job timeout and the Redis connection's `retry_after` of 90 s, so a slow extraction was killed, or redelivered to a second worker while still running. Laravel requires a job's timeout to stay below its connection's `retry_after`, and `retry_after` is set per connection.

## Decision

Extraction gets its own Redis connection `redis-extraction` (queue `extraction`, `retry_after` = extraction timeout + 60) and its own worker service `queue-extraction` with `--timeout` equal to `ithildin.extraction.timeout` (default 2 × `OLLAMA_TIMEOUT` + 30). `ExtractNote` sets `$timeout` from that config and dispatches on that connection. The default worker serves only the `default` queue with its existing timings. No `ShouldBeUnique`: the status guard in `ExtractNote` already covers late redelivery, and a unique lock would clash with re-queue and re-extraction.

## Deviation from Plan

PLAN-005's design ran `ExtractNote` on the shared worker; it now has a dedicated connection and worker.

## PRD Reference

PRD-005 #14 (timeouts retried with backoff without blocking other notes); briefing: jobs may run overnight on a 6 GB GPU.

## Consequences

### Positive
- Slow extractions finish instead of being killed or run twice.
- Crashed default jobs (embeddings, imports) are still redelivered after 90 s.

### Negative
- One more container to run and watch.
- `EmbedNote` on the default worker still has a 120 s Ollama timeout against a 60 s worker timeout (follow-up).

### Code/Data Changes
- `config/queue.php` `redis-extraction`, `config/ithildin.php` `extraction.timeout`, `ExtractNote`, `compose.yaml` `queue-extraction`.

### Migration / Operational Impact
- `make rebuild` starts the new worker.
