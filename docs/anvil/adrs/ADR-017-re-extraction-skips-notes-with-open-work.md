# ADR-017: Re-extraction skips notes with open extraction work

**Date:** 2026-12-05
**Status:** Accepted
**Tags:** data
**Phase:** PLAN-005 Phase 7

## Context

PLAN-005 says `ithildin:reextract` queues a new extraction for every capture and import note, and decision 95 left earlier extractions untouched. A note that already had a queued, running or proposed extraction then got a second open one; approving both wrote the same facts twice.

## Decision

Re-extraction skips a note that has a queued, running or proposed extraction and reports it as skipped. When it does queue a note, it supersedes that note's failed extractions, like a manual re-queue. In-progress review work is never superseded.

## Deviation from Plan

Amends PLAN-005's re-extraction design ("every not withdrawn capture and import note") and decision 95.

## PRD Reference

PRD-005 scope "Rebuild with extraction"; CLAUDE.md "nothing reaches the graph without review", provenance without duplicates.

## Consequences

### Positive
- No duplicate facts from two open extractions of one note.
- A reviewer's partial decisions are never discarded.

### Negative
- A note with stale open work is not re-extracted until that work is finished or re-queued.

### Code/Data Changes
- `Reextraction::queue()` returns queued, skipped and failed counts; `ReextractCommand` prints them.

### Migration / Operational Impact
- None.
