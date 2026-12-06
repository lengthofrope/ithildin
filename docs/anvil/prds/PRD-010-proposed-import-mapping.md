# PRD-010: Proposed import mapping

**Created:** 2026-12-06
**Status:** Approved
**Author:** Bas de Kort
**Source:** direct input (after the first real Discogs import); docs/briefing/ithildin-project-briefing.md (Bulk import, Architecture step 2)

## Problem Statement

A structured import (CSV or XLSX) only becomes useful after the user has filled in the whole mapping form by hand: which column is which property of which kind, which column is an external id, which relationships connect the kinds, which fixed node every row belongs to and who owns the data. For a first file of a new sort this is slow and error-prone, and the form knows nothing about the file or the graph: it does not see that the file is a vinyl collection, that "release_id" is a Discogs id, or that the realm already has a "Vinyl Collection" node and a person linked to the uploader. Ithildin should recognise what kind of data a file holds and propose the mapping itself, using what already exists in the graph, while the user still decides.

## In Scope

- **Preset recognition**: after upload, a saved preset of the realm whose mapped headers all appear in the file is applied without a model call.
- **Mapping proposal**: otherwise a queued job asks the realm's extraction model, with the file's headers, a few sample rows, the ontology and candidates from the graph, for a structured proposal: what the data is, a target per column (property, external id with its source, or skip) with a short reason, the relationships between the mapped kinds, fixed nodes (an existing node by id or a new one by name) and the owner relation.
- **Graph candidates**: the uploader's linked person, the visible Collection nodes of the realm, and existing visible nodes that match sample values, so the proposal reuses nodes instead of inventing duplicates.
- **Validation**: the proposal goes through the same mapping validation as a typed mapping; invalid parts are dropped with a reason, with one retry that sends the validation errors back, like extraction.
- **Pre-filled form**: the mapping form opens with the proposal, a summary of what Ithildin thinks the data is and the reason per column; everything stays editable and nothing reaches the graph before the existing proposal and review steps.
- **Status and failure**: the batch page shows that a proposal is being made; a failed or refused model call leaves an empty form with the reason, and never blocks the import.
- **Propose again** on the batch page, and the preset name prefilled from the proposal's description.
- **Privacy**: only headers, at most 10 sample rows with each cell cut to 200 characters, and node names and ids leave the machine; a local-only realm uses its local model through the provider factory; the batch page shows whether data leaves the machine; every call is logged in the model calls.
- The briefing's import principle and the operations docs describe the proposal.

## Out of Scope

- An LLM per row: rows are still mapped deterministically; matching rows to existing nodes stays with the existing entity matcher.
- New node labels, properties or relationship types: a proposal may use only the ontology; anything else is dropped.
- Word imports, which already go through extraction.
- A separate "import" model role or admin setting: the extraction role is used.
- Recognising and proposing for several sheets at once: one sheet per batch, as today.

## User Roles

| Role | Goals | Key Interactions |
|------|-------|------------------|
| Contributor (uploader) | Import a file without working out the mapping by hand | Uploads a file, reads the proposal, adjusts it, starts the import, saves a preset |
| Realm or global admin | Control which model sees sample rows | Sets the realm's extraction model or local-only flag in Admin > Models |

## Acceptance Criteria

1. **Preset recognised**: uploading a file whose headers contain every header a realm preset maps applies that preset (the one mapping the most headers when several fit, then the newest), shows "Recognised as preset {name}", and makes no model call.
2. **Proposal queued**: uploading a file that matches no preset queues one mapping proposal job for the batch; the batch page shows that a proposal is being made and updates when it is done, without a page reload.
3. **What goes to the model**: the proposal request contains the headers, at most 10 sample rows with every cell cut to 200 characters, the ontology's labels with their properties and the relationship types with their allowed kinds, the external id sources, and the graph candidates; it contains no other rows and no note text.
4. **Graph candidates**: the request names the uploader's linked person in the realm, at most 20 visible Collection nodes of the realm, and for sample values the existing visible nodes they match (by external id, name or alias), each with id and label; nodes the uploader may not see and nodes in other realms are never named.
5. **Structured reply**: the reply is schema-constrained JSON with a description of the data, a target per header (label.property, label.external_ids with a source, or skip) and a reason, edges, fixed nodes (by existing id or by new name) and an owner relation; malformed or truncated JSON counts as invalid.
6. **Validated against the ontology**: unknown labels, properties and types, edges the ontology does not allow, a fixed node id that is not a visible node of that label in the realm, and an owner relation the ontology does not allow from Person are dropped from the proposal with a reason each; the rest is kept when it forms a valid mapping.
7. **One retry**: an invalid reply is sent back once with the validation errors; when the second reply is invalid too, the form opens empty with the message that no proposal could be made.
8. **Pre-filled form**: when the proposal is done, the mapping form shows its columns, external id sources, edges, fixed nodes and owner, the description as "Ithildin thinks this is: {description}" and the reason next to each mapped column; the user can change every field, and the batch is only proposed and reviewed through the existing steps.
9. **Reuses existing nodes**: a fixed node the model picks from the candidates is filled in by id, so the import links to the existing node; a new fixed node is filled in by name and shown as new.
10. **Stored once**: the proposal is stored on the batch; reopening the batch page shows it again without another model call. "Propose again" queues a new proposal and replaces the stored one.
11. **Failure never blocks**: no extraction model, a refused external call, a timeout or an HTTP error ends the proposal with the reason on the batch page and an empty, usable mapping form.
12. **Privacy notice and log**: the batch page says whether the proposal's data leaves the machine for the realm's extraction model; a local-only realm never sends sample rows to an external provider; every proposal call is a model call log entry with role extraction.
13. **Preset name**: saving the mapping as a preset prefills the name with the proposal's description.
14. **Permissions**: only a member who may import in the batch's realm can see, start or repeat a proposal for it; another member gets a 404 like the other import screens.
15. **Docs**: the briefing's Bulk import section and docs/operations describe the proposal, the data it sends and how to switch it off by using a local model.

## Constraints

- No GraphRAG or agent framework: own code, reusing the provider factory, the extraction role and the existing mapping validation.
- One mapping validation for typed and proposed mappings (DRY); the proposal never writes to the graph.
- Unit tests never call a real model: a fake client from the factory.
- No new migration may change a released one; new columns go in a new forward migration.

## Dependencies

| Dependency | Impact | Status |
|------------|--------|--------|
| PLAN-004 structured import (mapping, presets, entity matcher) | The proposal fills the existing form and flow | resolved |
| PLAN-005 extraction role with structured output | The proposal uses the extraction model and its JSON schema support | resolved |
| PLAN-008 provider factory, local-only realms, model call log | Routing, privacy and logging | resolved |

## Success Metrics

| Metric | Target | How to Measure |
|--------|--------|----------------|
| Fields the user changes after a proposal | Fewer than 3 for a Discogs collection export | Compare the stored proposal with the mapping the batch was proposed with |
| Proposals that end with a usable mapping | 9 out of 10 | Batches with a stored proposal versus an empty-form failure |

## Changelog

| Date | Change | Reason |
|------|--------|--------|
| 2026-12-06 | Initial draft, approved by the user's "PRD + plan + build at once" | n/a |
