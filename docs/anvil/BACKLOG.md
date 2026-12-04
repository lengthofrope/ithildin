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
