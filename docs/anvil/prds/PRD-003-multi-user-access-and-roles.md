# PRD-003: Multi-user access and roles

**Created:** 2026-12-04
**Status:** Approved
**Author:** Bas de Kort
**Source:** docs/briefing/ithildin-project-briefing.md (Access and roles, Realms, Privacy and security); docs/design/Admin-Users.dc.html

## Problem Statement

The realms describe a household, a group of friends and colleagues, and the adults in them should be able to sign in, add their own notes and see what is stored about them. That only works if access is enforced in code, per realm and per role, before any data reaches a screen or a model. The briefing first planned this for a later version; it is now part of v1, built right after the notes baseline so the single permission filter grows with roles before any graph data exists.

## In Scope

- **Roles per realm**: `reader_own`, `reader_all`, `contributor`, `realm_admin`, plus the global admin flag on the user. A user has at most one role per realm.
- **Invitations**: a global admin or a realm admin invites a person to a realm with a role. The app shows a single-use invitation link that expires after 7 days (no email delivery). The invitee sets a username and password and is asked to set up a second factor.
- **Members without a login**: a realm member can exist as a subject only (for example a child), with a name and relation but no credentials, so "own data" can point to them later.
- **Users and roles screen** (design: Admin-Users): members of the active realm with relation, role, sign-in method, note counts (shared and private), last active, pending invitations; change a role, revoke an invitation, remove a member from a realm. A "What each role allows" panel.
- **"Own data"**: notes a person authored, plus facts with that person as subject (the subject part is enforced on graph edges from PRD-004 on).
- **Permission filter with roles**: the filter from PRD-002 extended so that `reader_own` sees only own data, `reader_all` and `contributor` see own plus shared data, `realm_admin` sees everything in the realm including private notes, and the global admin sees all realms. The same filter is used by every screen, search and model call.
- **Write permissions**: only `contributor`, `realm_admin` and global admins can capture notes or start imports in a realm.
- **Second factor policy**: global admins and realm admins must have a second factor (as in PRD-001); other members are prompted to set one up and can skip.
- **Account › Data**: a signed-in member sees the notes they authored in each of their realms.

## Out of Scope

- Correcting or hiding facts about yourself that others entered (PRD-006, needs graph edges with `valid_to`).
- Review rights on extraction proposals (PRD-005).
- Linking realms and cross-realm traversal (PRD-006).
- Removing a person's data on request; it conflicts with immutable notes and needs its own decision (backlog).
- Email invitations, self-registration, SSO.

## User Roles

| Role | Goals | Key Interactions |
|------|-------|------------------|
| Global admin | Invite people, assign roles, keep data safe | Users and roles screen, invitations |
| Realm admin | Manage members of their realm | Users and roles screen for that realm |
| Contributor | Add own notes and imports, read shared data | Capture, notes list, Ask |
| Reader (all) | Read own and shared data | Notes list, Ask |
| Reader (own) | See what is stored about them | Account › Data, Ask restricted to own data |
| Subject-only member | Nothing; is described in the graph | none |

## Acceptance Criteria

1. **Invitation flow**: an invitation link creates a user with the invited role in the invited realm; the link works once, and an expired or revoked link shows an error and creates nothing.
2. **Who may invite**: a global admin can invite to any realm; a realm admin only to their own realm; any other role gets 403.
3. **No privilege escalation**: a realm admin cannot grant the global admin flag or a role in a realm they do not administer; attempts return 403 and change nothing.
4. **Subject-only members**: a member without login appears in the members list, cannot sign in, and cannot be given credentials without a new invitation.
5. **Role matrix on notes**: for each role, a table-driven test over a fixed set of notes (own shared, own private, others' shared, others' private, other realm) returns exactly the notes the role matrix in the briefing allows, in the notes list, vector search and Ask citations.
6. **Private notes stay private**: a `private` note is visible only to its author, the realm admin and global admins; no role combination exposes it to others.
7. **Write guard**: `reader_own` and `reader_all` cannot capture notes or start imports in that realm (403); `contributor` can.
8. **One filter**: every read path (notes list, vector search, Ask, eval) uses the same permission filter class; an architecture test fails when a query on notes bypasses it.
9. **Removing a member**: after removal from a realm, the user's next request in that realm returns 403 and the realm disappears from their switcher; notes they authored stay in the realm.
10. **Admin second factor**: promoting a member to `realm_admin` forces second-factor setup at their next sign-in before any other page.
11. **Users and roles screen**: shows the active realm's members, roles, sign-in method, note counts and last activity, and lets an admin change a role; changes are logged with who made them and when.

## Constraints

- Permissions are enforced in the query layer, never in prompts.
- Table-driven tests cover every role against every visibility case; leaks across realms or private notes are the highest-priority test cases.
- Existing data must survive the migration: notes created in PRD-002 keep their author, realm and visibility.

## Dependencies

| Dependency | Impact | Status |
|------------|--------|--------|
| PRD-001 Foundation (sign-in, realms, memberships) | No users or realms to assign roles in | pending |
| PRD-002 Notes and RAG baseline (notes, permission filter) | Nothing to filter, filter does not exist yet | pending |

## Success Metrics

| Metric | Target | How to Measure |
|--------|--------|----------------|
| Permission leaks | Zero | Role-matrix tests, plus a manual check signed in as a `reader_own` member |
| Adults in a realm with their own login | At least one other person signed in | Users and roles screen |

## Changelog

| Date | Change | Reason |
|------|--------|--------|
| 2026-12-04 | Initial draft | n/a |
