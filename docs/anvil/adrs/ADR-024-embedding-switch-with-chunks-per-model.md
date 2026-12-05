# ADR-024: Embedding switch with coexisting chunks per model

**Date:** 2026-12-05
**Status:** Accepted
**Tags:** data
**Phase:** PLAN-008 Phase 10

## Context

A realm's embeddings model can change through the admin settings. Vectors of different models are not comparable, so search must only compare a question with chunks of the model that embedded it.

Re-embedding all notes takes a while on local hardware. Replacing chunks in place would leave search with a mix of models, or with gaps, until the run finishes. A failure halfway would leave the realm half-migrated.

## Decision

- **Chunks per model.** Chunks of different models coexist in Neo4j. NoteChunk ids are `{note}:{model}:{position}`, and `NoteGraphWriter::write()` replaces only the chunks of the model it writes.
- **The switch record.** A change goes through an `embedding_switches` row: realm, from, to, status (queued, running, done or failed), counters, error and actor.
- **Starting a switch.** `EmbeddingSwitches::start()` creates the row. It refuses:
  - a model without embeddings;
  - the current model;
  - an external model for a local-only realm;
  - a second open switch (queued or running).
- **While a switch is open:**
  - The realm setting stays on the old model, so NoteSearch, CandidateLookup and EmbedEntityNames keep using complete vectors.
  - `ModelClientFactory::pendingEmbeddings(realm)` hands out the target.
  - `NoteEmbedder` embeds new captures with both models. A failure on the target is reported and left to the job.
- **The job.** The queued `SwitchRealmEmbeddings` job embeds every note that has no chunks of the target. When none is missing, it:
  - sets the realm setting to the target, removing the pin when the target is the default;
  - marks `note_embeddings` and the switch done;
  - deletes the realm's chunks of other models;
  - queues EmbedEntityNames.
- **Failure.** If a note fails, the switch is `failed`, the old model stays active and the new chunks stay. `retry()` queues it again to embed only the missing notes.
- **Without an open switch,** embedding a note removes that note's chunks of other models, so plain re-embeds clean up after themselves.

Rejected:
- Re-embedding in place: search gaps and mixed models.
- A second Neo4j database or a label per model: Community has one database, and it means more Cypher variants for no gain.
- Blocking search during the switch.

## PRD Reference

PRD-007 acceptance criterion 15 (an embedding switch re-embeds, and search uses the new vectors only when done).

## Consequences

- During a switch the realm holds two sets of chunks (twice the vector storage), and every capture costs two embedding calls.
- Search quality never drops mid-switch.
- A failed switch is safe and can be resumed, and it does not block a new switch to another model.
- Chunks written before this change are replaced on their next write.
