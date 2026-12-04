# Backlog

Ideas that came up during development but are not part of a plan yet. Promote an item with `/anvil backlog promote`; close it with `/anvil backlog drop`.

<!-- Entries, newest first. Format:

### BL-{NNN}: {title}

**Status:** Open | Promoted | Dropped
**Added:** {YYYY-MM-DD}
**Source:** {conversation | clarifications}; during PLAN-{NNN} or PRD-{NNN} when relevant
**Idea:** {one to three sentences: what and why}
**Promoted to:** {PRD or plan path, only when promoted}
**Dropped:** {reason, only when dropped}
-->

### BL-010: Responsive design pass for the PLAN-002 screens

**Status:** Open
**Added:** 2026-12-04
**Source:** conversation; after PLAN-002
**Idea:** The capture screen, Ask, the notes lists and the note page do not match the design yet, especially on phones at different resolutions. Check them against the Main, Ask and Desktop-Home artboards in `docs/design/` at common phone widths and on desktop, and fix spacing, the Sources card, the status colours and the notes table at narrow widths (no horizontal overflow of the page body). Include the open manual checks from PLAN-002's phase checks.

### BL-009: Asynchronous Ask

**Status:** Open
**Added:** 2026-12-04
**Source:** conversation; after PLAN-002
**Idea:** Run Ask as a queued job: `POST /ask` stores the question and redirects to a result page that shows "Searching your notes…" and polls until the answer is stored. No web request waits on a model, so PHP's time limit no longer matters, a reload never asks again, and long answers on the 6 GB GPU stay usable. Replaces the raised web time limit from `bugfix/ask-timeout`.

### BL-008: Thinking as a per-model setting

**Status:** Open
**Added:** 2026-12-04
**Source:** build; during PLAN-002
**Idea:** Make "thinking" a capability and setting on provider models (default off) that `OllamaDriver` reads instead of always sending `think: false` (PLAN-002 decision 72). Build it with the PRD-007 model settings, so a stronger model can think where answer time allows it.

### BL-007: Enforce note immutability in PostgreSQL

**Status:** Open
**Added:** 2026-12-04
**Source:** review; during PLAN-002
**Idea:** A forward migration with a trigger that rejects UPDATE and DELETE on `notes`, so query-builder bulk writes and raw SQL cannot change notes either. Decide first how it interacts with realm deletion cascades and `make restore FORCE=1`.

### BL-006: Warn before disabling a provider that serves embeddings

**Status:** Open
**Added:** 2026-12-04
**Source:** review; during PLAN-002
**Idea:** Disabling a provider that a realm uses for embeddings silently moves that realm to the default embedding model, and search ignores the old chunks until `ithildin:reembed`. The PRD-007 provider admin must warn and offer the re-embed, and the "local models only" realm setting from PRD-007 must block an external default as fallback.

### BL-005: Re-confirm the password for sensitive security actions

**Status:** Open
**Added:** 2026-12-04
**Source:** conversation; during PLAN-001
**Idea:** Ask for the password again (Laravel's `password.confirm` middleware) before setting up or resetting TOTP, adding or removing security keys, regenerating recovery codes and revoking trusted devices under Account › Security. Without it, anyone at an unlocked signed-in device can replace the second factor without knowing the password.

### BL-004: Voyage embeddings driver

**Status:** Open
**Added:** 2026-12-04
**Source:** conversation; during PRD-007
**Idea:** Add a `voyage` driver so an external embeddings provider can be used when local embeddings fall short. Switching a realm to it re-embeds all its notes.

### BL-003: Move to the private VPS

**Status:** Open
**Added:** 2026-12-04
**Source:** conversation; during PRD-001
**Idea:** Deploy the same Docker Compose stack, Ollama included, to a shielded Ubuntu VPS that is only reachable via VPN (Tailscale or WireGuard), with SSH by key only. Size RAM, CPU or GPU from the tokens-per-second measurement in PRD-007 first.

### BL-002: Auto-approve high-confidence edges

**Status:** Open
**Added:** 2026-12-04
**Source:** conversation; during PRD-005
**Idea:** Approve extracted edges above a confidence threshold between already-known nodes without manual review, to reduce review fatigue. Only after the extraction metrics show the threshold is safe.

### BL-001: Remove a person's data on request

**Status:** Open
**Added:** 2026-12-04
**Source:** conversation; during PRD-003
**Idea:** Let adults in a realm see and remove their part of the stored data (consent). This conflicts with immutable notes and a rebuildable graph, so it needs a decision on how removal works (for example tombstoned notes excluded from rebuilds) before it can be planned.
