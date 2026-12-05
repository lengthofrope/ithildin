# PRD-009: Layout and spacing

**Created:** 2026-12-05
**Status:** Approved
**Author:** Bas de Kort
**Source:** browser walkthrough of every screen on 2026-12-05 (desktop 1440 wide, phone 400 wide) against docs/design/ (Desktop-Home, Desktop-Review, Admin-Users, Main, Review, Import, Ask) and docs/design/theme.css

## Problem Statement

Every screen works, but most do not look like the design. On desktop, most pages sit in one 40rem column with half the screen empty, forms are long stacks of full-width fields, and several screens have broken alignment (the import mapping grid, the owner block, the correction fieldset). Users and roles scrolls sideways inside its own column. On a phone, the bottom navigation holds twelve items in three rows, takes a third of the screen, and the page scrolls sideways. The result feels unfinished, and the admin screens are hard to scan. This PRD brings layout, spacing and navigation in line with the design and its tokens, without new features.

## In Scope

- **Shell and navigation**:
  - The desktop sidebar is grouped into "This realm" (Home, Review, Ask, Import, People and facts) and "Admin" (only items the user may see), with the realm switcher on top and the account (Security, Data, Sign out) at the bottom, as in Desktop-Home.
  - On a phone, the bottom bar has four tabs (Capture, Review, Ask, Import), as in Main. Every other item sits behind a "More" tab that opens a sheet with the remaining items. The page never scrolls sideways.
- **Content width**:
  - A page layout with a wide main column (up to about 75rem).
  - An optional aside column on desktop for help or summary panels (Admin-Users, Desktop-Home); it stacks under the main column on a phone.
  - The narrow 40rem column stays only for single forms (sign-in, correction, confirmation pages).
- **Home** (Desktop-Home, without the parts that belong to later PRDs):
  - The new note and recent notes on the left; counters (notes to review, extracting, merge candidates for admins) and Ask on the right.
  - A greeting with the realm name and counts.
- **Forms**:
  - Labels above fields, consistent vertical rhythm from spacing tokens.
  - Related fields side by side on desktop (for example the period filter, the add-a-relation form), stacked on a phone.
  - Buttons sized to their content, except the primary action of a single-form page.
  - A fieldset with a legend renders without the default border crossing the heading.
- **Screens with broken or cramped layouts**:
  - **Import mapping:** a column table with source column, target and external id source per row. Edge and fixed-node rows on one line on desktop with labels above, wrapping into a card per row on a phone. The owner block aligned with the rest. The "check new entities by hand" options in a compact multi-column group.
  - **Import index and batch page:** the upload card, the list of batches as a table or compact cards, and counters (new, matched, conflict) as in Import.
  - **Users and roles:** a full-width member table without horizontal scrolling on desktop, role and person changes in compact inline controls, and "What each role allows" in the aside. On a phone, each member is a card.
  - **People and facts:** the three add forms in a grid that does not stretch empty panels, and the people directory as a multi-column grid of cards.
  - **Person page:** the date filters in one row, and facts as a list with the actions inline on the right of each fact. Incoming facts read naturally ("Annelies Stolvoort, partner of Bas de Kort").
  - **Realms, Realm links, Merge candidates, Ontology, Graph console, Security, Data, Notes, Review, Ask:** use the wide layout. Realms becomes a compact list with inline rename and make-default actions.
  - **Empty states** (Review, Ontology, Merge candidates, Realm links, imports) get a short explanation and, where it exists, the next action.
- **Tokens only**: colours, radii, spacing and type sizes from docs/design/theme.css and the Mithril tokens; spacing in rem.

## Out of Scope

- New features shown in the design but owned by other PRDs:
  - Model providers admin (PRD-007).
  - Hidden connections and suggestions (PRD-008).
  - The global search box.
  - "About" person chips on the note form.
- A light theme.
- Changing routes, permissions or behaviour; every existing feature test keeps passing.
- Redesigning the sign-in screens beyond the shared shell fixes, since they already follow Login and Login-MFA.

## User Roles

| Role | Goals | Key Interactions |
|------|-------|------------------|
| Member (any role) | Capture, review and ask quickly on a phone and desktop | Bottom tabs, Home, Review, Ask, person page |
| Contributor | Import a collection without fighting the form | Import index, mapping, batch review |
| Realm or global admin | Scan members, realms, links and merge candidates at a glance | Users and roles, Realms, Realm links, Merge candidates |

## Acceptance Criteria

1. **Grouped sidebar**: on desktop the sidebar shows a "This realm" group and, for admins only, an "Admin" group. Security, Data and Sign out sit in an account area at the bottom. A member without admin rights sees no Admin group (feature test on the rendered navigation per role).
2. **Four tabs and More on a phone**: below 48rem the bottom bar holds exactly Capture, Review, Ask, Import and More. More opens a sheet listing every other item the user may see, and the sheet can be closed with Escape and its close button (Vitest for the sheet, feature test for the items).
3. **No sideways scroll**: at 360 CSS pixels wide, no page of the app is wider than the viewport. Checked in the browser on every GET route of the walkthrough list; manual verification is recorded in the phase check.
4. **Wide layout**: on a 1440 wide desktop, the content area of Home, Notes, Data, Review, Import, People and facts, Users and roles, Realms, Realm links, Merge candidates and Graph console uses at least 70% of the space next to the sidebar. Single-form pages stay narrow.
5. **Home in two columns**: on desktop, Home shows the note form and recent notes in the left column, and the counters and Ask in the right column. The counters link to Review and Merge candidates, and are shown only to users who may open them.
6. **Mapping as a table**: each source column is one row with its target and external id source. Edge and fixed-node rows show their labels above the controls and never wrap a control onto a line of its own on desktop. Existing mapping tests and ImportMappingRows tests keep passing.
7. **Users and roles fits**: on a 1440 wide desktop, the member table has no horizontal scrollbar with five members. Role and person changes still post to the existing routes. The role explanation sits in an aside.
8. **Person page reads well**: the valid-on and period filters sit in one row on desktop. Each fact is one line with Correct and Hide on the same line. An incoming fact reads "{other}, {relation} of {person}" (feature test on the text order).
9. **Fieldsets**: the correction form's "What is wrong?" group shows its legend as a heading without a border line through it.
10. **Empty states**: Review, Ontology, Merge candidates and Realm links show a sentence that explains when items appear, instead of a bare line.
11. **Tokens and rules**: no new colour values outside theme.css and the tokens, no px units in SCSS, no inline styles (stylelint or a grep check in the test suite).
12. **Nothing breaks**: the full Pest suite and Vitest suite pass; no route, permission or form field name changes.

## Constraints

- SCSS in rem/em only; no inline styles or scripts; tokens from docs/design/theme.css.
- Vanilla TypeScript for the More sheet, registered in resources/ts/app.ts like the other modules.
- Works without JavaScript except the More sheet, which falls back to a link to a plain navigation page.

## Dependencies

| Dependency | Impact | Status |
|------------|--------|--------|
| docs/design artboards and theme.css | Source for layout and tokens | resolved |
| PRD-007 adds Model providers to the Admin group | The nav structure must take one more admin item | pending (built after this PRD) |

## Success Metrics

| Metric | Target | How to Measure |
|--------|--------|----------------|
| Screens matching the design's layout | All screens in the walkthrough list | Phase checks with screenshots at 1440 and 400 wide |
| Sideways scroll on a phone | None | Browser check at 360 wide on every GET route |

## Changelog

| Date | Change | Reason |
|------|--------|--------|
| 2026-12-05 | Initial draft, approved on the user's request to run back-to-back | Browser walkthrough findings |
