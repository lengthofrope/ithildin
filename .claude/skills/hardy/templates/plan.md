# PLAN-{{sequence}}: {{title}}

**Created:** {{date}}
**Status:** Draft
**Author:** {{CONFIG.author}}
**PRDs:** {{comma-separated list of PRD identifiers, e.g. "PRD-001, PRD-002", or "none"}}

## PRD References

{{Only include this section if PRDs exist for this plan.}}

| PRD | Title | Status |
|-----|-------|--------|
| [PRD-{{name}}](prds/PRD-{{name}}.md) | {{title}} | {{status}} |

## Problem Statement

{{1-3 sentences: what problem this solves and why it matters. If a PRD exists, reference it.}}

## Acceptance Criteria

{{Numbered list of concrete, testable criteria. If PRDs exist, derive from PRD criteria.}}

1. ...
2. ...

## Technical Design

### Approach

{{High-level solution. Mermaid diagrams if useful.}}

### Affected Components

| Component | Action | Description |
|-----------|--------|-------------|
| `path/to/file` | Create / Modify | {{what changes}} |

### Data Flow

{{How data moves through the system. Mermaid sequence or flowchart if useful.}}

### Edge Cases & Error Handling

{{Each edge case becomes a test case during TDD.}}

## Implementation Phases

{{Small, shippable phases. Each completable in one session. Every spec is one testable behaviour that a fresh builder can do alone. `**Ralph:** yes` when the phase's specs can be built by fresh subagents without anyone watching; `no` when the phase needs eyes (UI, exploratory work) and runs in the main session.}}

### Phase 1: {{name}}
- **Goal:** {{what this phase delivers}}
- **Model:** {{haiku | sonnet | opus}}
- **Ralph:** {{yes | no}}
- **PRD criteria:** {{which criteria this satisfies; omit if no PRDs}}
- **Specs:**
  - [ ] {{testable specification; becomes a test in TDD}}
  - [ ] {{testable specification}}
- **Files:** `{{path/to/file}}`, `{{path/to/other}}`, `{{path/to/directory/}}`
  {{Use specific file paths or directory paths ending with /. Never use vague descriptions. The adr-watch hook matches against these.}}

### Phase 2: {{name}}
- **Goal:** {{what this phase delivers}}
- **Model:** {{haiku | sonnet | opus}}
- **Ralph:** {{yes | no}}
- **PRD criteria:** {{which criteria this satisfies; omit if no PRDs}}
- **Specs:**
  - [ ] {{testable specification}}
  - [ ] {{testable specification}}
- **Files:** `{{path/to/file}}`, `{{path/to/other}}`, `{{path/to/directory/}}`

## Parallelization

**Strategy:** {{Sequential | Partial parallel | Full parallel}}
**Execution method:** {{Subagents | Team agents}}
**Ralph mode:** {{true | false}}

{{Assessment of which phases can run concurrently. Include justification for the chosen execution method.}}
{{Default to Subagents. Only use Team agents when phases require coordination during execution (shared mutable state, mandatory sync points, lead arbitration).}}
{{Hardy: Ralph mode is true when at least one phase has `**Ralph:** yes`; the per-phase field decides. ANVIL reads Ralph mode as a plan-level setting.}}

## Review

**Review strategy:** {{per-phase | end}}

{{Assessment of when code review should happen. Include justification.}}
{{Default to "end". Use "per-phase" when: phases build on each other and early mistakes compound, high-risk areas (security, data integrity), complex integrations where conventions matter per step, or >3 phases where late rework is expensive.}}

## Out of Scope

{{Explicitly list what this plan does NOT cover.}}

## Open Questions

{{Anything needing clarification before or during implementation.}}

## Decisions during execution

{{Filled during back-to-back runs. Class: detail, deviation (has an ADR), or scope. By: Builder, Oracle, or User.}}

| # | Phase | Question | Decision | Why; rejected alternative | Class | By | ADR |
|---|-------|----------|----------|---------------------------|-------|----|-----|

## Amendment Log

| Date | Phase | Change | Reason | ADR |
|------|-------|--------|--------|-----|
