# ADR-029: LLM-suggested mappings for structured imports

**Date:** 2026-12-06
**Status:** Accepted
**Tags:** data
**Phase:** PLAN-010 Phase 6

## Context

The briefing said structured imports (CSV, XLSX) skip the LLM and use a column mapping instead. In practice the user filled in the whole mapping form by hand for every new sort of file, and the form knew nothing about the file or the graph: not that a file is a vinyl collection, that `release_id` is a Discogs id, or that the realm already has a "Vinyl Collection" node and a person linked to the uploader (PRD-010).

## Decision

- A saved preset of the realm is recognised by its headers (every mapped header present; most mapped headers, then newest) and applied without a model call.
- Otherwise the realm's extraction model gets the headers, at most 10 sample rows with cells cut to 200 characters, the ontology, the external id sources and permission-filtered graph candidates (the uploader's linked person, up to 20 visible collections, visible nodes matching sample values), and returns a schema-constrained mapping suggestion.
- The suggestion is validated against the ontology and by the one mapping validation (`ImportMapping::fromArray()`); invalid parts are dropped with a reason. It is stored on the batch and only pre-fills the mapping form.
- Rows stay deterministic: they are mapped by the (edited) mapping, matched by the entity matcher and reviewed per batch. Nothing reaches the graph without review.
- In code it is a "mapping suggestion", to keep it apart from the existing row proposal.

## PRD Reference

PRD-010, all acceptance criteria; the briefing's Architecture step 2 and Bulk import section.

## Consequences

- The mapping step of a structured import now sends a small sample of the file to a model; the realm's extraction model, its local-only rule and the model call log apply to it.
- The extraction role carries a second kind of call; a slow local extraction model also makes suggestions slow, and suggestions wait behind extractions on queue `extraction`.
- A suggestion can be wrong; the user corrects it in the same form, and a saved preset makes the next export of that kind skip the model.
