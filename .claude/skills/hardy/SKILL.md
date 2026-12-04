---
name: hardy
description: |
  HARDY (Hammered Artifacts, Ralph-Driven Yield); a lightweight variant of ANVIL. A fast development lifecycle
  on ANVIL's document format: PRDs, plans, ADRs, ubiquitous language and architecture docs in docs/anvil/, and
  back-to-back TDD builds where phases marked for Ralph run as fresh subagents per spec (or Herdr terminals)
  and an Oracle settles open questions, recorded in the plan. Same files, numbering and statuses as ANVIL, so a
  project can switch between /hardy and /anvil at any point.
user-invocable: true
argument-hint: "[prd \"idea\" | plan [PRD-NNN ...] | build [PLAN-NNN] | adr \"title\" | glossary [add|update|audit] | map | status | commit | init]"
---

# HARDY; Hammered Artifacts, Ralph-Driven Yield

A hardy is the tool that sits in an anvil's hardy hole: small, and it does one cut fast. HARDY is a lightweight variant of ANVIL: it keeps ANVIL's documents and drops most of its orchestration. You do the planning yourself in this session; there are no role agents. The only other sessions are builders for Ralph phases, the Oracle, and `/code-review` after every phase.

Start every invocation with these two lines, then continue:

> **HARDY** · Hammered Artifacts, Ralph-Driven Yield · {mode} · {state}
> *A lightweight variant of ANVIL: same documents, less ceremony. Switch to `/anvil` at any point.*

## Paths and config

If `.anvil.json` exists, read it with the Read tool (no jq) and use its `paths`, `project.name`, `stack.test_command` and `git.commit_format_example`. Otherwise use ANVIL's defaults:

| Key | Default |
|-----|---------|
| plans | `docs/anvil/plans` |
| prds | `docs/anvil/prds` |
| adrs | `docs/anvil/adrs` |
| archive | `docs/anvil/plans/archive` |
| documents | `docs/anvil/.private` |
| handoff | `docs/anvil/.private/session-handoff.md` |
| backlog | `docs/anvil/BACKLOG.md` |
| glossary | `UBIQUITOUS_LANGUAGE.md` |
| architecture | `ARCHITECTURE.md` |

- **Author:** `author` from `.anvil.local.json`, else `git config user.name`. Never Claude, HARDY or any AI.
- **Templates:** `templates/` next to this file. They are ANVIL's templates verbatim; follow their structure exactly.
- **Commit format:** `git.commit_format_example`, else the project CLAUDE.md, else a plain imperative subject. Every commit HARDY or a builder makes starts with the branch prefix from `{check} commit-prefix`, followed by a space:

  | Branch | Prefix | Example subject |
  |--------|--------|-----------------|
  | `feature/PLAN-001-foundation`, `bugfix/PLAN-001-...` | `PLAN-001 \|` | `PLAN-001 \| Add realm switcher` |
  | `feature/ICE-704`, `hotfix/SD-923-...` (ticket key) | `ICE-704 \|` | `ICE-704 \| Add cron lock` |
  | `release/0.4.0` | `RELEASE 0.4.0 \|` | `RELEASE 0.4.0 \| Bump version` |
  | `hotfix/0.4.1` | `HOTFIX 0.4.1 \|` | `HOTFIX 0.4.1 \| Fix import undo` |
  | `support/0.3` | `SUPPORT 0.3 \|` | `SUPPORT 0.3 \| Backport fix` |
  | `develop`, `main`, other branches | none | `Add hardy branch rules` |

- **Small commits:** many small commits, never a few large ones. A builder commits every green TDD cycle; HARDY commits each status change, decision and review fix on its own.
- **Test command:** `stack.test_command`, else the project CLAUDE.md. If neither has one, ask once with AskUserQuestion (likely commands from the project as options) and store the answer in `.anvil.json` `stack.test_command`.

## State

Read only the status lines, in one command: `grep -i -m1 -E '^\*{0,2}status:' {prds}/PRD-*.md {plans}/PLAN-*.md` (not the archive). States as in ANVIL:

| State | Condition | Proposal |
|-------|-----------|----------|
| `UNINITIALIZED` | No plans directory | `init` |
| `EMPTY` | No PRDs or plans | `prd` or `plan` |
| `SPECIFIED` | A PRD is `Draft` | Review or approve it |
| `PRD_READY` | A PRD is `Approved` and no plan's `**PRDs:**` names it | `plan` |
| `PLANNING` | A plan is `Draft` | Review or approve it |
| `PLAN_READY` | A plan is `Approved` | `build` |
| `EXECUTING` | A plan is `In Progress` | Continue `build` from the first open spec |
| `COMPLETE` | Nothing open | New work |

If the handoff exists, show its saved time and next steps; when it contradicts the files, the files win.

## Modes

### Auto (`/hardy`)

1. Detect the state (and read the handoff if it exists).
2. Ask one AskUserQuestion: "What next?" The recommended action from the State table comes first, marked "(Recommended)", with the document it applies to in the label (for example "Build PLAN-003 (Recommended)"). Add up to three sensible alternatives: other open documents when there are several candidates, `status`, or starting new work with `prd`. In `PRD_READY` with several unplanned PRDs, add a combined option (for example "Plan PRD-002 + PRD-003 together") when they qualify as described under `plan`. When the working tree has uncommitted changes, `commit` is one of the alternatives.
3. Run the chosen mode right away, in this turn, as if the user had typed that subcommand. An answer through "Other" is handled the same way: map it to a mode and run it.
4. Never advance without an answer, and never ask twice for the same step.

### `init`

1. Create the plans, prds, adrs, archive and documents directories, and the `README.md` indexes from `plan-index.md`, `prd-index.md` and `adr-index.md`. Never overwrite an existing file.
2. Without `.anvil.json`, write a minimal one: `project.name` (directory name) and the `paths` object with ANVIL's full default set (`plans`, `prds`, `adrs`, `archive`, `research`, `documents`, `security_reports`, `glossary`, `architecture`, `architecture_topical`, `index`, `handoff`, `backlog`). ANVIL fills every other field from its own defaults.
3. Append ANVIL's `.gitignore` block if it is missing: `# ANVIL; local/generated files`, `.anvil.local.json`, `.claude/session-handoff.md`, `.claude/settings.local.json`, `docs/anvil/.private/`.
4. One multi-select AskUserQuestion: scaffold `{glossary}` and/or `{architecture}` from their templates, with today's date.
5. A project-root CLAUDE.md is required. If it is missing, ask with AskUserQuestion: "Run `/init` now" / "Stop".

### `prd "idea"`

1. Read the project CLAUDE.md, the glossary, the PRD and ADR indexes, and any product brief the CLAUDE.md points to. Search the codebase for similar functionality; report what exists.
2. Without an idea in the arguments, first ask for it with AskUserQuestion (backlog items and the brief's roadmap as options, "Other" for a new idea). Then ask one AskUserQuestion round (at most 4 questions) for real gaps only. Defer ideas outside the scope to the backlog.
3. Number: highest `PRD-{NNN}` across `{prds}/`, `{archive}/` (recursive) and `{prds}/README.md`, plus one, three digits. Never trust the index alone.
4. Write `{prds}/PRD-{NNN}-{kebab-title}.md` from `prd.md` with status `Draft`, and add a row to `{prds}/README.md`. Acceptance criteria are concrete and testable.
5. Present it. AskUserQuestion "Approve" / "Request changes". On approve, set `Approved` in the PRD and the index. Then propose new domain terms for the glossary in one multi-select AskUserQuestion (see Glossary).

### `plan [PRD-NNN ...]`

0. **One plan or one per PRD.** Without PRDs in the arguments, or with one while other `Approved` PRDs have no plan, check whether combining makes sense. Propose one plan for several PRDs only when each is small (roughly two phases or fewer on its own) and they touch the same components or one cannot ship usefully without the other; never combine PRDs that belong to different roadmap phases with their own eval gate. When they qualify, ask with AskUserQuestion: "One plan for PRD-00X + PRD-00Y" (recommended only when they qualify) / "Only PRD-00X". With several PRDs in the arguments, plan them together without asking. A combined plan lists every PRD in `**PRDs:**` and the PRD References table, and prefixes each derived criterion with its PRD.
1. Read the PRD (every PRD for a combined plan), the project CLAUDE.md, `{architecture}`, the glossary, and the ADR index plus the ADRs that constrain this work. Searching the codebase for reuse is mandatory; name what the plan reuses.
2. Number `PLAN-{NNN}` like PRDs, across `{plans}/`, `{archive}/` and `{plans}/README.md`. Write `{plans}/PLAN-{NNN}-{kebab-title}.md` from `plan.md`, status `Draft`, and add the index row.
3. Phases are small and shippable. Every spec is one testable behaviour that a fresh session can build alone: this is the unit of a Ralph iteration. `**Files:**` are concrete paths or directories ending in `/`.
4. `**Model:**` per phase: `haiku` for mechanical work (scaffolding, config, simple CRUD, code that follows an existing pattern), `sonnet` for standard features and business logic (the default), `opus` for novel architecture, security-sensitive code, complex algorithms. Never `fable` unless the user asks.
5. `**Ralph:**` per phase: `yes` when its specs can be built by fresh subagents without anyone watching (domain logic, services, drivers, imports), `no` when the phase needs eyes (UI, exploratory or design-heavy work). Parallelization: `**Strategy:** Sequential`, `**Execution method:** Subagents`, `**Ralph mode:** true` when any phase has `**Ralph:** yes`. `**Review strategy:** per-phase`: HARDY reviews every phase.
6. Self-check before presenting: every acceptance criterion of every PRD in the plan maps to at least one spec, and every edge case in the design becomes a spec. Fix gaps.
7. Present. AskUserQuestion "Approve" / "Request changes". On approve, set `Approved` in the plan and the index.

### `build [PLAN-NNN]`

Runs the whole plan back-to-back, without pausing, until every spec is checked off. `{check}` is `scripts/check.sh` next to this file; `{run}` is `{documents}/runs/{plan-slug}`.

**Dispatch.** If `$HC_TERMINAL_ID` is set and `hc get "$HC_TERMINAL_ID"` succeeds, builders and the Oracle run as Herdr terminals: read `dispatch/herdr.md` once and follow it. Otherwise they are Agent-tool subagents.

**Start**
1. `{check} preflight {plan}`. A dirty tree is the one question at the start: AskUserQuestion "Uncommitted changes in {files}. Commit or stash them yourself, then continue?" / "Stop". Never commit or stash the user's changes yourself.
2. `{check} branch {plan}`: the run moves to `feature/{plan file name}` (for example `feature/PLAN-001-foundation`; plan file names are English kebab-case). A new branch starts from git flow's develop branch; an existing one (a resumed run) is reused as it is. Never build on `develop`, `main` or a release branch.
3. Set the plan to `In Progress` (plan and index) and commit that on the feature branch. Remember this commit as the run's base.
4. `{check} init-run {plan} {run}`. Iteration budget: three times the open specs (`--max-iterations`), failures per spec: 2.

**Loop**, until `{check} next {plan}` exits 1:
1. `{check} next {plan}` gives phase, position, model, Ralph flag and spec text. `{check} snapshot {plan}` gives the baseline.
2. **Ralph phase (`yes`):** `{check} prompt {plan} {run}` renders the builder prompt. Dispatch it: Agent tool, `subagent_type: general-purpose`, `model` from the phase, the rendered prompt as the prompt (or a Herdr terminal). The builder's result is its last `HARDY_RESULT` line.
3. **Session phase (`no`):** build the spec yourself under the same standards: read `prompts/builder.md` once and follow sections 2 to 4 for this spec. Questions you cannot settle from the plan, PRD, ADRs or CLAUDE.md go to the Oracle too, not to the user.
4. `{check} verify {plan} {open} {head}`:
   - `done`: the result is `done`.
   - `dirty`: stop the run. Show `git status`, write the handoff, and report; leftovers need the user.
   - `no-progress` after a question: run the **Oracle** (below); the result is `question`.
   - `no-progress` otherwise: the result is `failed`.
5. `{check} record {run} {phase}.{position} "{text}" {model or session} {result} --max-iterations {budget}`:
   - `continue` or `retry`: next round. A retry is a fresh builder; it reads the new decision from the plan.
   - `takeover`: a Ralph spec failed twice. Build it yourself in this session, then continue.
   - `stop`: the budget is spent. Write the handoff and report what is open.
6. When the next spec is in a new phase, or none is open, the phase is built: run the **Phase review** (below), then rewrite the handoff.

**Phase review**

Remember the commit each phase starts on (its base). After the last spec of a phase:
1. Invoke the `code-review` skill with the Skill tool on the phase's changes (`{phase base}..HEAD`) with `--fix`, at the effort level the user last chose for `/code-review` (default `medium`).
2. Run the full test suite. Green: stage exactly the files the fixes touched and commit them as the phase's review commit. Red: stash the fixes (`git stash push --include-untracked -m "hardy: review fixes Phase {N}"`) and note the findings for the end of the run.
3. Findings that need a decision instead of a fix go to the Oracle like any other question, and land in the decisions table.
4. Add the review outcome to `{run}/summary.md`: findings, fixed, stashed. The run does not pause for a review.

**Oracle**
1. Save the builder's `ORACLE_QUERY` block to `{run}/oracle/query-{n}.md`. `{check} oracle-prompt {plan} {that file}` renders the Oracle prompt.
2. Dispatch it: Agent tool, `subagent_type: Plan` (read-only; fall back to `general-purpose`), `model: opus`, or a Herdr terminal. It answers with an `ORACLE_DECISION` block.
3. Test the decision against what you know of the run. If you disagree, send one counter-argument in a fresh Oracle dispatch and take its second answer.
4. `Escalate to user: true` is the only reason to stop for a question: ask the user with AskUserQuestion and use their answer, with `By` set to `User`.
5. Record the decision as a row in the plan's **Decisions during execution** table: number, phase, question, decision, why and rejected alternative, class, `By` (`Oracle` or `User`), ADR. A `deviation` also gets an ADR (see `adr`), linked in the row. Commit the plan and ADR, so the next builder starts on a clean tree with the decision on disk.

When no specs are open, go to Finish.

### Finish

Finish is the end of the back-to-back run: steps 1 to 6 run without asking; step 7 is the only question.

1. Run the full test suite.
2. Unless the plan has `**PRDs:** none`, verify every PRD acceptance criterion and show `# | PRD | Criterion | Method | Result`. Anything you cannot verify is "Manual verification needed".
3. Glossary: run a delta audit on the files changed since the run's base (see Glossary).
4. Show the run: `{run}/summary.md` with the phase reviews, every Oracle and User decision with its ADR, and the acceptance table.
5. Architecture: if modules were added or removed, or module dependencies changed, regenerate the affected auto-regions (see `map`).
6. Commit the docs.
7. One AskUserQuestion, multi-select: "Apply the stashed review fixes" (only when a phase review stashed any), "Apply the proposed glossary terms" (then set `**Last audited commit:**` to `HEAD`), "Complete and archive" (status `Complete`, move the plan to `{archive}/`, update the index, commit), "Merge into develop" (only together with "Complete and archive", or when the plan is already `Complete`, and only with a green test suite). Delete the handoff when no work is left.
8. On "Merge into develop": `{check} finish {plan}` with the plan's current path (the archive path after archiving). It merges the feature branch into develop with a merge commit (`PLAN-NNN | Merge feature/... into develop`) and deletes the branch. Exit 2 on a conflict: develop stays untouched and the session is back on the feature branch; report the conflict and leave it to the user. Never push.

### `commit`

Commits whatever is open, the right way, in small commits. No confirmation round: the command is the approval.

1. `git status --porcelain` and the diffs. Nothing open: say so and stop.
2. **Branch check.** On `main`: stop and ask with AskUserQuestion ("Create a feature branch for this" / "Stop"); never commit to `main`. On `develop` with changes outside HARDY's documents (`{prds}`, `{plans}`, `{adrs}`, `{glossary}`, `{architecture}`, `{backlog}`, CLAUDE.md, `.anvil.json`): ask "Create `feature/{short-english-kebab-name}` off develop (Recommended)" / "Commit on develop". On any other branch: commit there.
3. **Group** the changes into small logical commits: one per document set, per behaviour with its tests, per fix; never mix unrelated changes. Files that look like secrets (`.env`, keys, credentials, `*.local.json`) are never staged; name them in the report.
4. **Tests.** When code changed and a test command is known, run the full suite first. Red: commit nothing and report the failures.
5. **Commit** each group: stage the files by name, subject `{prefix} {imperative English description}` with the prefix from `{check} commit-prefix` (none on develop). No AI attribution, no Co-Authored-By, never `--no-verify`; a failing hook is fixed or reported, never bypassed. Never push.
6. Report the new commits (`git log --oneline {old HEAD}..HEAD`) and anything left uncommitted, with the reason.

### `adr "title"`

Number: highest `ADR-{NNN}` in `{adrs}/` (and subdirectories) plus one; derive it from the filesystem, never the index. Write `{adrs}/ADR-{NNN}-{kebab-title}.md` from `adr.md` with status `Accepted`, add the index row with a tag from the index's tag list, and link it from the plan when it belongs to one. When it supersedes an ADR, set the old one to `Superseded`. Write one when: the build deviates from the plan, a PRD criterion is reinterpreted, a contract or technology changes, a dependency is added, or a non-trivial trade-off is made. Rule of thumb: if someone might later ask "why is it like this?", write an ADR.

### `glossary [add|update|audit]`

`{glossary}` uses ANVIL's format exactly: entries sorted alphabetically, each one

```markdown
### {Term}

**Slug:** `{kebab-case-slug}`
**Aliases:** {comma-separated list, or "none"}
**Definition:** {one or two concrete sentences}
**Related:** [[{other-slug}]]
```

- **add / update:** gather the term, definition, aliases and related slugs with AskUserQuestion (propose a definition as an option; the user can refine it through "Other"). Check the term and aliases for overlap first; one term, one entry, synonyms become aliases.
- **audit:** grep the source for class, interface and type names and frequent domain identifiers (skip framework and standard-library names). Report **Missing** (3 or more distinct files, not in the glossary), **Stale** (term and aliases appear nowhere) and **Drift** to `{documents}/glossary-audit-{YYYY-MM-DD}.md`. Let the user pick what to apply in a multi-select AskUserQuestion (up to four items per question), then set `**Last audited:**` and `**Last audited commit:**`.
- **Delta audit** (Finish): the same, limited to the files the plan changed (`git diff {base}..HEAD`). Propose new terms, synonyms and removals as options in the end-of-run AskUserQuestion.
- Definitions are concrete: no "may" or "depending on context". Never delete an entry without confirmation. Builds use glossary terms for names.

### `map`

Regenerate the fenced auto-regions of `{architecture}` directly from the source; HARDY keeps no index. Scaffold the file from `architecture.md` if it is missing.

- Regions: `<!-- anvil:auto-start:{section} -->` up to `<!-- anvil:auto-end -->`. Everything outside the fences is manual and stays verbatim.
- `overview`: one paragraph on the framework, the dominant architecture pattern, and the number and shape of the modules.
- `modules`: table `Module | Responsibility | Exports`; one row per module (PHP: one per PSR-4 namespace subdirectory; otherwise one per direct child of the source directory), the responsibility in one concrete sentence, the number of public symbols.
- `dependencies`: Mermaid `graph LR` of direct module imports; above 30 modules, a textual adjacency list instead.
- Set `**Last regenerated:**` to today.

### `status`

Tables for plans (status, current phase, open/total specs), PRDs and ADRs, then the glossary (terms, last audit), the architecture doc (last regenerated), open backlog items, and the latest Ralph run summary.

## Handoff

Same file and template as ANVIL (`session-handoff.md`), so `/anvil resume` can read it. Rewrite it after every completed phase, after every status change, when a run stops, and when the session stops with work open. Record the run's base commit in it. Lifecycle State uses the state names above. Delete it when nothing is open.

## Backlog

When the user raises an idea outside the current PRD or plan, ask with AskUserQuestion: "Add to backlog" / "Leave it". Append it to `{backlog}` (created from `backlog.md`) as `BL-{NNN}` in the template's format.

## Switching with ANVIL

Both read and write the same paths, filenames, numbering, statuses, templates, decision classes, handoff, glossary and architecture formats. `/anvil` continues where HARDY stopped and the other way round, also with a plan `In Progress`. HARDY's plans add two things ANVIL ignores: a `**Ralph:**` field per phase and a `By` column in the decisions table. ANVIL will offer `/anvil upgrade` because HARDY's `.anvil.json` has no `anvil_version`; that is expected. HARDY does not maintain ANVIL's code-knowledge index (a cache that ANVIL rebuilds), research and Scout reports, hooks, or the changelog.

## Rules

- **Fast by design.** No role agents, no freshness checks, no index. Read status lines, not whole documents, to detect state.
- **Back-to-back.** A build never pauses for the user except for a dirty tree at the start, an Oracle escalation, leftovers after a builder, or a spent budget. The Oracle decides everything else, and every decision lands in the plan.
- **Deterministic checks.** Starting, verifying and stopping the loop go through `scripts/check.sh`, never through your own judgement of whether a builder finished.
- **Every question is an AskUserQuestion** with concrete options and the recommended one first; never a question in plain text. Subagents cannot ask: their questions go to the Oracle.
- **Missing arguments are a question, not an error.** `plan`, `build` or `adr` without a document or title: when exactly one candidate fits, use it; otherwise ask with AskUserQuestion, candidates as options.
- **Three confirmations:** PRD approval, plan approval, and the end of a run. Every other status change follows from the command the user gave.
- **Git:** never push (also denied in the project's `.claude/settings.json`), never `--no-verify`, never `git add -A` or `git add .`. No AI attribution or Co-Authored-By trailers. Plans are built on their own feature branch off develop; commits carry the branch prefix. HARDY merges a feature branch into develop only through `{check} finish`, after the user chose "Merge into develop" at the end of a run; it never merges into `main` and never pushes.
- **TDD for code with logic**, under the project CLAUDE.md. Specs the plan marks non-testable (pure config, styling, migrations) are verified by running them.

## Development

`scripts/` has its own tests: `tests/run.sh` (plain bash, no dependencies). Write a failing test first when changing `scripts/`.
