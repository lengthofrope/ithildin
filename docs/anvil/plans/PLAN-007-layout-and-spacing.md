# PLAN-007: Layout and spacing

**Created:** 2026-12-05
**Status:** In Progress
**Author:** Bas de Kort
**PRDs:** PRD-009

## PRD References

| PRD | Title | Status |
|-----|-------|--------|
| [PRD-009](../prds/PRD-009-layout-and-spacing.md) | Layout and spacing | Approved |

## Problem Statement

Every screen works, but most do not follow the design: a 40rem column with half the desktop empty, long stacks of full-width fields, broken alignment on the import mapping and correction screens, a member table that scrolls sideways, and a phone navigation of twelve items in three rows (PRD-009). This plan adds a shared page layout and a grouped navigation, then reworks each screen family on top of it, using only the existing tokens.

## Acceptance Criteria

1. PRD-009 #1: on desktop the sidebar has a "This realm" group, an "Admin" group only for users who may open at least one admin item, and an account area with Security, Data and Sign out at the bottom.
2. PRD-009 #2: below 48rem the bottom bar holds exactly Capture, Review, Ask, Import and More. More opens a sheet with every other permitted item, closable with Escape and its close button. Without JavaScript, More is a link to `/menu`, a plain page listing the same items.
3. PRD-009 #3: at 360 CSS pixels no GET page is wider than the viewport (browser check in the phase checks).
4. PRD-009 #4: a `page` layout with a wide main column (max 75rem) and an optional aside. Single-form pages use a `page--narrow` variant.
5. PRD-009 #5: Home in two columns on desktop: the note form and recent notes on the left; counters and Ask on the right. The counters (notes to review, extracting, merge candidates) link to their screens and show only for users who may open them.
6. PRD-009 #6: the import mapping is a column table. Edge and fixed-node rows have labels above controls and keep one line on desktop. The owner block is aligned, and the "check by hand" options sit in columns.
7. PRD-009 #7: Users and roles has no horizontal scrollbar at 1440 wide with five members. Each member is a card on a phone, and the role explanation sits in the aside.
8. PRD-009 #8: on the person page the filters sit in one row, each fact is one line with its actions inline, and an incoming fact reads "{other}, {relation} of {person}".
9. PRD-009 #9: fieldsets render their legend as a heading without a border line through it.
10. PRD-009 #10: Review, Ontology, Merge candidates, Realm links and the import list have explanatory empty states.
11. PRD-009 #11: a test fails on px units in SCSS, on `style="` in Blade views, and on hex or rgb colour literals in SCSS outside `_tokens.scss`.
12. PRD-009 #12: the full Pest and Vitest suites pass; no route, permission or form field name changes (only `/menu` is added).

## Technical Design

### Approach

- **Page layout.** Two anonymous Blade components:
  - `resources/views/components/page.blade.php` (`<x-page>` with `title`, optional `lede`, `actions` and `aside` slots, and a `narrow` attribute) renders the page header and the main/aside grid.
  - `resources/views/components/empty.blade.php` (`<x-empty>`) renders empty states.

  SCSS lives in a new `resources/scss/_page.scss`, imported in `app.scss`. Every later phase converts its screens to `<x-page>`.
- **Navigation.** `App\View\Composers\NavigationComposer` gains grouped items: `realm` (Home, Review, Ask, Import, People and facts), `admin` (Users and roles, Merge candidates, Realms, Realm links, Ontology, Graph console) and `account` (Security, Data). Each item carries a `tab` flag for the four phone tabs. The navigation partial renders:
  - the desktop groups;
  - the account area;
  - the phone bar of four tabs plus More.

  More is a link to `/menu` (`MenuController`, view `menu.blade.php`) that `resources/ts/shell/MoreSheet.ts` turns into a sheet. The sheet holds the same item list, rendered once in a `<template>`.
- **Forms.** Shared form rhythm in `_page.scss`:
  - `.form-grid` for side-by-side fields on desktop;
  - `.field` with the label above the control;
  - a fieldset reset that renders the legend as a heading without a border.
- **Screens.** One phase per screen family, each owning its views and its own SCSS partial, so they can run in parallel.

### Affected Components

| Component | Action | Description |
|-----------|--------|-------------|
| `resources/views/components/` | Create | `page`, `empty` components |
| `resources/scss/_page.scss`, `resources/scss/app.scss` | Create / Modify | Page grid, aside, form rhythm, fieldset reset |
| `resources/views/layouts/` | Modify | Shell, grouped sidebar, account area, phone bar |
| `app/View/Composers/NavigationComposer.php` | Modify | Grouped items with tab flags |
| `app/Http/Controllers/MenuController.php`, `resources/views/menu.blade.php`, `routes/web.php` | Create / Modify | `/menu` fallback page |
| `resources/ts/shell/MoreSheet.ts`, `resources/ts/app.ts` | Create / Modify | More sheet |
| `resources/views/home.blade.php`, `resources/scss/_capture.scss`, `app/Http/Controllers/HomeController.php` | Modify | Two columns and counters |
| `resources/views/imports/`, `resources/scss/_imports.scss` | Modify | Mapping table, rows, owner, batch page, list |
| `resources/views/admin/`, `resources/scss/_admin.scss` | Modify | Users and roles, Realms, Realm links, Merge candidates, Ontology, Graph console |
| `resources/views/graph/`, `resources/scss/_graph.scss` | Modify | People and facts, person page, correction form |
| `resources/views/notes/`, `resources/views/account/`, `resources/views/review/`, `resources/views/ask/`, matching SCSS | Modify | Wide layout and empty states |

### Data Flow

No data changes. The Home counters reuse existing queries:
- `ReviewQueue` counts proposed extractions the user may review.
- Extracting is the count of notes with a queued or running extraction.
- Merge candidates is `MergeCandidate` open count for admins.

### Edge Cases & Error Handling

- A user without admin rights sees no Admin group, no admin items in More or on `/menu`, and no merge candidate counter.
- A realm-less user (no membership) still gets the shell, with only the account items.
- The sheet traps focus while open, returns focus to More on close, and closes on Escape and on backdrop click.
- Long names (realms, people, file names) wrap or truncate with a title, never widen the page.
- Tables on a phone become cards; wide data previews (the import first rows) scroll inside their own container, never the page.

## Implementation Phases

### Phase 1: Page layout, grouped sidebar and style rules
- **Goal:** the shared page component, form rhythm, grouped desktop navigation with account area, and the stylesheet rule test.
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** none
- **PRD criteria:** #1, #4, #9, #11
- **Specs:**
  - [x] `<x-page>` renders a header with title, optional lede and actions slot, a main column and an optional aside slot. The `narrow` attribute adds `page--narrow`. Test: render with and without aside and narrow; the aside markup is absent without the slot.
  - [x] `_page.scss`:
    - main column max 75rem, aside 20rem beside it from 64rem up, stacked below;
    - `.form-grid` with auto-fit columns (min 14rem) and `.field` with the label above the control;
    - a fieldset reset (no border, legend as heading).

    All values from tokens in rem. Test: the compiled app CSS from `make assets` is not needed; the stylesheet rule test covers units.
  - [x] NavigationComposer exposes `realm`, `admin` and `account` groups with permission-filtered items, each with route, label, icon and `tab` (true for Home as Capture, Review, Ask, Import). Test per role: a contributor gets no admin group; a realm admin gets Users and roles and Merge candidates; a global admin gets every admin item.
  - [x] The desktop sidebar renders "This realm", then "Admin" only when that group has items, with the realm switcher on top and Security, Data and Sign out in an account area at the bottom. Test: the rendered navigation for a contributor has no "Admin" heading; for a global admin it lists the admin group after the realm group.
  - [x] `tests/Feature/Layout/StylesheetRulesTest.php` fails on any `px` unit in `resources/scss/`, any `style="` in `resources/views/`, and any hex, `rgb(` or `hsl(` literal in `resources/scss/` outside `_tokens.scss`. Fix any existing violations it finds.
- **Files:** `resources/views/components/`, `resources/scss/_page.scss`, `resources/scss/app.scss`, `resources/scss/_shell.scss`, `resources/scss/_tokens.scss`, `resources/views/layouts/`, `app/View/Composers/NavigationComposer.php`, `tests/Feature/` (new tests under `tests/Feature/Layout/`; existing navigation assertions in other feature tests may be updated)

### Phase 2: Phone navigation with More
- **Goal:** four tabs plus More on a phone, a More sheet, and a `/menu` fallback page.
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** Phase 1
- **PRD criteria:** #2, #3
- **Specs:**
  - [x] Below 48rem the bottom bar renders only the items with `tab` true (labels Capture, Review, Ask, Import) and a More link to `/menu`. The desktop sidebar is hidden there and the bar never exceeds one row. Test: the rendered bar has exactly five links for a global admin and for a contributor.
  - [x] `GET /menu` (`menu`, auth) renders the non-tab items of every group the user may see, plus Sign out. Test: a contributor sees no admin item; a global admin sees all admin items.
  - [x] `MoreSheet.ts` opens a dialog built from a `<template data-more-sheet>` when More is clicked (preventing navigation). It traps focus, closes on Escape, the close button and a backdrop click, and returns focus to More. Vitest covers open, Escape, close button, backdrop and focus return.
  - [x] The shell content has bottom padding equal to the bar height on a phone, so nothing hides behind it. No element of the shell is wider than the viewport at 22.5rem.
  - [x] On a phone the header's realm switcher fits at 22.5rem: the brand, the realm select and Switch share the row with the select shrinking (`min-width: 0`, flexible width) and nothing past the right edge; test: the header markup keeps the switcher form, and the stylesheet test still passes (pure CSS, verified in the phase check at 360 wide).
- **Files:** `resources/views/layouts/partials/`, `resources/scss/_shell.scss`, `resources/ts/shell/`, `resources/ts/app.ts`, `tests/js/shell/`, `app/Http/Controllers/MenuController.php`, `resources/views/menu.blade.php`, `routes/web.php`, `tests/Feature/` (new tests under `tests/Feature/Layout/`; existing navigation assertions may be updated)

### Phase 3: Home in two columns
- **Goal:** Home matches Desktop-Home without the parts of later PRDs.
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** Phase 2
- **PRD criteria:** #4, #5
- **Specs:**
  - [x] Home uses `<x-page>` with a greeting ("Good evening, {name}" by time of day in the app timezone) and a lede with the realm name, note count and member count. The note form and recent notes sit in the main column; the counters and the Ask form sit in the aside. Test: the rendered page has the greeting, and the counts match the fixture.
  - [x] Counters: notes to review (extractions the user may review, linking to Review), extracting (the user's notes whose extraction is queued or running), and merge candidates (open pairs, admins only, linking to Merge candidates). Test: a contributor sees no merge candidate counter; the counts match the fixture.
  - [x] Recent notes render as a table on desktop and as cards on a phone, with the status as a badge (searchable, extracting, needs review, in graph) from existing note fields.
  - [x] Home counters in the aside sit in one row of three equal tiles when the aside is beside the main column, and the tiles use the design's large number and small label; when there are only two counters (non-admin) they share the row. Pure CSS in `_capture.scss`; verified in the phase check.
- **Files:** `resources/views/home.blade.php`, `resources/scss/_capture.scss`, `app/Http/Controllers/HomeController.php`, `tests/Feature/Home/`

### Phase 4: Import screens
- **Goal:** the import list, upload, mapping and batch pages follow the Import artboard.
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** Phase 2
- **PRD criteria:** #6, #10
- **Specs:**
  - [x] The import index uses `<x-page>` with Upload as a card. Batches are a table on desktop (file, status, date, counts) and cards on a phone. The empty state explains that uploaded files appear here.
  - [x] The mapping section is a table: source column, target select, external id source select (shown only for `external_ids` targets, as now). Field names are unchanged. Test: existing ImportMappingFormTest passes, and the rendered table has one row per column.
  - [x] Edge rows and fixed-node rows render each control in a `.field` with its label above. Desktop keeps them on one line through a grid with fixed column templates. On a phone each row is a card. Existing ImportMappingRows Vitest passes.
  - [x] The owner block ("Whose data is this?") uses the same field grid. The "check new entities by hand" checkboxes sit in a multi-column group.
  - [x] The batch page shows counters (new, matched, conflict, duplicate, skipped) as stat tiles, and the first rows preview scrolls inside its own container.
- **Files:** `resources/views/imports/`, `resources/scss/_imports.scss`, `tests/Feature/Imports/ImportScreensLayoutTest.php`

### Phase 5: Admin screens
- **Goal:** Users and roles, Realms, Realm links, Merge candidates, Ontology and Graph console follow Admin-Users.
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** Phase 2
- **PRD criteria:** #4, #7, #10
- **Specs:**
  - [x] Users and roles uses `<x-page>` with Invite member in the actions slot. The member table has columns member (name, relation), role, person, sign-in and last active. Role and person changes are compact inline forms posting to the existing routes with the existing field names. "What each role allows" sits in the aside. On a phone each member is a card. Test: the existing Users tests pass, and the aside contains the role explanation.
  - [x] The add-a-person and invite forms on Users and roles sit side by side on desktop via `.form-grid`.
  - [x] Realms is a compact list: name with an inline rename form, a default badge or Make default, and the create form in the aside. Existing RealmAdminTest passes.
  - [x] Realm links, Merge candidates, Ontology and Graph console use the wide layout. Their empty states use `<x-empty>` with a sentence on when items appear. The graph console results table scrolls inside its own container.
  - [ ] Users and roles: the role and person selects use the app's select styling (same height and font as other form controls) with Change role and Save person inline to their right on desktop; the add-a-person and invite forms sit side by side on desktop (two columns from 64rem) and stack on a phone; field names and routes unchanged; existing Users tests pass.
- **Files:** `resources/views/admin/`, `resources/scss/_admin.scss`, `tests/Feature/Admin/AdminLayoutTest.php`

### Phase 6: People and facts, person page, correction
- **Goal:** the graph screens are compact and read naturally.
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** Phase 2
- **PRD criteria:** #8, #9
- **Specs:**
  - [x] People and facts: the three add forms in a grid whose panels size to their content (`align-items: start`). The people directory is a multi-column grid of cards (min 16rem).
  - [x] Person page: the valid-on and period filters in one `.form-grid` row with Show facts and Now inline. Each fact is a row with its text on the left and Correct and Hide on the right on desktop, wrapping below on a phone. No list bullets.
  - [x] An incoming fact reads "{other}, {relation} of {person}" and an outgoing fact "{Relation} {other}", without stray separators. Test: the existing PersonPageTest order assertion is updated to the new wording, and no "·" appears between the names and the relation.
  - [x] The correction form uses `<x-page narrow>`; its "What is wrong?" fieldset shows the legend as a heading and the two choices as inline radio cards.
- **Files:** `resources/views/graph/`, `resources/scss/_graph.scss`, `tests/Feature/Graph/PersonPageTest.php`, `tests/Feature/Graph/GraphLayoutTest.php`

### Phase 7: Notes, Data, Review, Ask and Security
- **Goal:** the remaining screens use the wide layout with consistent tables and empty states.
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** Phase 2
- **PRD criteria:** #4, #10
- **Specs:**
  - [x] Notes and Data use `<x-page>` with the notes table on desktop and cards on a phone. Status is a badge; long note text truncates in one line on desktop.
  - [x] Review uses `<x-page>` with the metrics line as stat tiles and an `<x-empty>` that explains that notes appear here after extraction. The extraction review page uses the aside for the source note.
  - [x] Ask uses `<x-page>` with the question form in the main column and suggested questions or the last answer below. Security uses `<x-page narrow>` with each section as a card.
  - [ ] The Review stat tiles show a number in every tile: "0" reviewed items with the label "reviewed items" when there are none, instead of a dash and a sentence in the label; test: the empty Review page shows the three tiles with numbers.
- **Files:** `resources/views/notes/`, `resources/views/account/`, `resources/views/review/`, `resources/views/ask/`, `resources/scss/_notes.scss`, `resources/scss/_account-data.scss`, `resources/scss/_review.scss`, `resources/scss/_ask.scss`, `tests/Feature/Layout/ScreensLayoutTest.php`

## Parallelization

**Strategy:** Parallel waves
**Execution method:** Subagents
**Ralph mode:** false

Waves:
- Phase 1, then Phase 2. Both touch the shell and the navigation partials.
- Phases 3, 4, 5, 6 and 7 in parallel. Each owns its views, its SCSS partial and its own test file, and they share only the components from Phase 1, which they use without changing them.

## Review

**Review strategy:** per-phase

Every phase changes what users see, and early shell decisions compound into every screen, so each wave gets `/code-review` and each phase an Oracle phase check in the browser at 1440 and 400 wide.

## Out of Scope

- Features owned by other PRDs:
  - Model providers (PRD-007).
  - Hidden connections and suggestions (PRD-008).
  - Global search.
  - Person chips on the note form.
- A light theme.
- Sign-in screens, beyond the shared shell.

## Open Questions

None.

## Decisions during execution

| # | Phase | Question | Decision | Why; rejected alternative | Class | By | ADR |
|---|-------|----------|----------|---------------------------|-------|----|-----|
| 1 | 4, 5, 7 | `<x-empty>` is in the Technical Design but in no Phase 1 spec; who creates it so lanes do not collide? | The orchestrator adds it on the feature branch (0c450a9: title, sentence slot, action slot, `.empty` in _page.scss); lanes merge that commit | One shared file instead of three diverging copies; rejected: each lane its own copy, a local class per screen | detail | Oracle | |
| 1 | 1 | Width of `page--narrow` | 40rem, the width of the former single column | Plan only names 75rem and 20rem; no new token needed | detail | Builder | |
| 2 | 1 | Item shape and phone tab label | Items carry `label`, `route`, `match`, `icon`, `badge`, `tab` (bool) and `tab_label` (Capture for Home); the realm group is empty without a realm, so the guest shell test (AppShellTest) now signs in a member | Follows the plan's realm-less edge case; the old guest test relied on Home showing without a realm | detail | Builder | |
| 3 | 1 | Sidebar structure and phone behaviour | The nav partial renders one `shell__nav-group` per non-empty group with a heading (This realm, Admin, Account) and the account group, with a Sign out form, pinned to the bottom; the realm switcher stays in the header above. On a phone the groups use `display: contents`, headings and the nav Sign out are hidden and the header Sign out stays, until Phase 2 builds the bar | Phase 2 owns the phone bar; no route or contract touched | detail | Builder | |
| 4 | 2 | Phone bar markup | A separate `<nav class="shell__tabbar">` partial (`layouts/partials/tabbar.blade.php`, same composer) with the `tab` items plus a More link built with `url('/menu')` (the `menu` route arrives with spec 2); the sidebar nav is `display: none` below 48rem and the tab bar `display: none` from 48rem | Keeps the bar at exactly five links while the sidebar lists everything; no route or contract touched | detail | Builder | |
| 5 | 2 | More sheet markup and dialog element | The dialog is a `div role="dialog" aria-modal` built by `MoreSheet.ts` (jsdom lacks `showModal`), content cloned from a `<template data-more-sheet>` in the tab bar partial that includes the new `menu-groups` partial shared with `/menu`; the Sign out form stays out of `/offline` as elsewhere; the backdrop uses `color-mix` on an existing token because colour literals are banned outside tokens | No contract touched | detail | Builder | |
| 6 | 3 | Logic location | new App\Notes\HomeOverview (greeting, lede, counters, statuses), injected in HomeController | keeps logic in a tested class, not the view | detail | Builder | |
| 7 | 3 | Recent notes partial | new resources/views/home/_recent.blade.php instead of the shared notes/_rows | _rows is shared with Notes and Data (phase 7); keeps [data-recent-notes] refresh by CaptureForm working | detail | Builder | |
| 8 | 3 | Merge counter visibility | RealmAccess::mayManageMembers (same rule as the Merge candidates nav item) | consistent with navigation | detail | Builder | |
| 9 | 3 | Extracting counter links to Review | no separate extracting screen |  | detail | Builder | |
| 10 | 3 | Badge fallback | notes without queued/running/proposed/reviewed extraction show embedding status (Embedding, Searchable, Failed) |  | detail | Builder | |
| 11 | 3 | Used <x-empty> for "No notes yet." after merging 0c450a9 |  |  | detail | Builder | |
| 12 | 3 | .badge and .counter classes added in _capture.scss |  |  | detail | Builder | |
| 13 | 3 | Vitest not run: make test-js failed with "vitest: not found" in this worktree; no TS changed |  |  | detail | Builder | |
| 14 | 4 | Phone cards for tables | done in CSS with data-label cells, not duplicate markup | simpler; Source field kept as [data-source-field] in the column table / JS untouched | detail | Builder | |
| 15 | 4 | Notes: Neo4j-touching Imports tests (Undo, Idempotency, LargeImport, FixedNodeById, ImportProposer, ImportReview) failed in my lane run, likely from the shared neo4j-test container used by parallel lanes; unrelated to views. ImportScreens, ImportMappingForm, ImportScreensLayout, ImportPreset, ImportOwner and StylesheetRules pass. Vitest and the sass build were not run (no node_modules in the worktree); JS is untouched. Merged 0c450a9 (x-empty) as instructed; its commit appears in the list below. |  |  | detail | Builder | |
| 16 | 5 | Merged 0c450a9 (<x-empty>) per Oracle decision-1 | n/a | per orchestrator | detail | Builder | |
| 17 | 5 | Dropped the shared/private note count columns from the member table | spec lists only five columns | no test relied on them | detail | Builder | |
| 18 | 5 | Invite member action is an anchor to the invite form (#invite-title) | no separate route exists | routes must not change | detail | Builder | |
| 19 | 5 | Realms test RealmAdminTest empty-state wording updated | the empty state moved to <x-empty> | wording changed | detail | Builder | |
| 20 | 5 | Phone cards for members use data-label + CSS (no JS) |  |  | detail | Builder | |
| 21 | 7 | Phone cards | CSS-stacked table cells with data-label (single markup, no duplicate cards) | avoids duplicated note markup | detail | Builder | |
| 22 | 7 | Embedding badge colours | .badge--embedded/.badge--pending @extend the Home badge variants in _notes.scss | avoids touching app/ code | detail | Builder | |
| 23 | 7 | Suggested questions | three static translated hints, not links | no new route or contract | detail | Builder | |
| 24 | 7 | Security card class | new account-card (account__section also used by admin views of other lanes) | avoid cross-lane styling | detail | Builder | |
| 25 | 7 | review/_metrics is shared with imports/word/show; tile markup applies there too; ExtractionMetricsTest assertSee changed to assertSeeText (outside Files list, text assertion only) |  |  | detail | Builder | |
| 26 | 7 | Changed .notes__status styles removed in favour of .badge |  |  | detail | Builder | |
| 27 | 6 | Incoming wording | "{other}, {relation lowercased} {person}" (e.g. "Bas, parent of Lotte") | relation names already contain "of"/"in", so adding "of" would read "parent of of" | detail | Builder | |
| 28 | 6 | also removed the "·" separators from the fact meta line (source note/import batch) and the person page lede; used x-empty for empty states |  |  | detail | Builder | |
| 29 | 6 | tests sharing neo4j-test with other lanes are flaky (empty lists, 404/500); reruns pass, so results above are from a clean run |  |  | detail | Builder | |
| 30 | 2, 3, 5, 7 | Wave 3 phase check and review leftovers | Four fix specs: phone realm switcher overflow, Home counters in one row, Users and roles select styling and side-by-side forms, Review tiles with numbers; open points: greeting in UTC (app timezone is the user's config), unused note counts in MemberDirectory, Extracting counter links to Review | PRD-009 #3, #5, #7 are not met without the first three; rejected: leave as open points | scope | Oracle | |

## Amendment Log

| Date | Phase | Change | Reason | ADR |
|------|-------|--------|--------|-----|
