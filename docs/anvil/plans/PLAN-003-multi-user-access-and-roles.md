# PLAN-003: Multi-user access and roles

**Created:** 2026-12-04
**Status:** In Progress
**Author:** Bas de Kort
**PRDs:** PRD-003

## PRD References

| PRD | Title | Status |
|-----|-------|--------|
| [PRD-003](../prds/PRD-003-multi-user-access-and-roles.md) | Multi-user access and roles | Approved |

## Problem Statement

Other adults in a realm should sign in, add their own notes and see what is stored about them, with access enforced per realm and per role in the query layer before anything reaches a screen or a model (PRD-003). The roles exist as an enum and a column, but the permission filter knows only "member or global admin", anyone in a realm can capture, and there is no way to invite, manage or remove members.

## Acceptance Criteria

1. PRD-003 #1: an invitation link creates a user with the invited role in the invited realm; it works once; an expired, revoked or unknown link shows an error and creates nothing.
2. PRD-003 #2: a global admin can invite to any realm, a realm admin only to their own realm, any other role gets 403.
3. PRD-003 #3: a realm admin cannot grant the global admin flag or a role in a realm they do not administer; attempts return 403 and change nothing.
4. PRD-003 #4: a member without a login appears in the members list, cannot sign in, and gets credentials only through a new invitation.
5. PRD-003 #5: a table-driven test over own shared, own private, others' shared, others' private and other-realm notes returns exactly what each role may see, in the notes list, vector search and Ask citations.
6. PRD-003 #6: a `private` note is visible only to its author, the realm admin and global admins.
7. PRD-003 #7: `reader_own` and `reader_all` get 403 on capture in that realm; `contributor` can capture. The write rule is one method that imports will reuse.
8. PRD-003 #8: every read path on notes uses `PermissionFilter`; an audit test fails when code under `app/` queries notes outside the filter and the known write paths.
9. PRD-003 #9: after removal from a realm, the user's next request in that realm returns 403 and the realm leaves their switcher; their notes stay.
10. PRD-003 #10: promoting a member to `realm_admin` forces second-factor setup at their next sign-in before any other page.
11. PRD-003 #11: the Users and roles screen shows the active realm's members, roles, sign-in method, note counts and last activity, lets an admin change a role, and every membership change is logged with actor and time.
12. PRD-003 constraints: notes, users and memberships from PLAN-001 and PLAN-002 survive the migrations unchanged.

## Technical Design

### Approach

Roles become part of the two existing single rules instead of new ones:

- **`RealmAccess`** (`app/Realms/RealmAccess.php`) stays the rule for *who may be in a realm* and gains `role(User, Realm): ?RealmRole`, `mayWrite(User, Realm)` (contributor, realm admin, global admin) and `mayManageMembers(User, Realm)` (realm admin, global admin). `NoteCapture` uses `mayWrite`; PRD-004 imports will use the same method.
- **`PermissionFilter`** keeps its two outputs (Eloquent scope and `CypherCondition`) and applies the role matrix from the briefing:

| Caller in the realm | Sees |
|---------------------|------|
| not a member, not global admin | nothing |
| `reader_own` | notes they authored (shared and private) |
| `reader_all`, `contributor` | shared notes plus notes they authored |
| `realm_admin`, global admin | every note in the realm |

"Own data" is authored notes only in this plan; the subject part arrives with graph edges in PRD-004 and extends the same filter.

**Subject-only members are user rows without credentials.** `users.username` and `users.password` become nullable and `users.name` is added (backfilled from `username`). A subject-only member has a name and a membership with a `relation`, but no username or password, so `PasswordVerifier` can never match them. One id space for people keeps "own data" and the later `subject` on graph edges pointing at `users.id`. A separate `people` table was rejected: it would need a second id for the same person once they get a login. A subject-only membership gets the role `reader_own` (least privilege; it is never used to sign in).

**Member administration** is one actor-aware service, `MemberAdministration` (`app/Realms/`), on top of `MembershipManager` (which stays the only writer of memberships and gains `changeRole` and `remove`). It authorises through `RealmAccess::mayManageMembers` and writes a `membership_events` row for each change (`MembershipAction`: `subject_added`, `invited`, `invitation_revoked`, `joined`, `role_changed`, `removed`; with actor, subject user, old and new role).

**Invitations** (`app/Invitations/`) store a SHA-256 hash of a 40-character random token, the realm, role, name, relation, inviter, `expires_at` (7 days), `accepted_at`, `revoked_at`, and optionally the subject-only user the invitation gives credentials to. The plain link is shown once, right after creating it. Accepting runs in a transaction with the invitation row locked, so the link works exactly once. A visitor sets a username and password; a signed-in user can accept for their existing account instead (one person, one account across realms).

**Second factor policy** moves into `SecondFactors::isRequired(User)`: global admins and anyone who is `realm_admin` in at least one realm. `LoginController` forces setup through the existing `PendingSecondStep` (`setupRequired: true`) for every required user, and `keepingOneForGlobalAdmin` becomes `keepingOneWhenRequired`. Other members without a factor see a one-time prompt after sign-in, which they can skip.

**Screens:** Users and roles (`/admin/users`, the active realm, design `docs/design/Admin-Users.dc.html`), the invitation pages (`/invitations/{token}`), and Account › Data (`/account/data`).

### Affected Components

| Component | Action | Description |
|-----------|--------|-------------|
| `database/migrations/` | Create | `users.name`, nullable `username`/`password`, `users.last_active_at`, `realm_memberships.relation`, `membership_events`, `invitations` |
| `app/Models/User.php`, `app/Models/RealmMembership.php` | Modify | New columns, casts, fillables |
| `app/Models/MembershipEvent.php`, `app/Models/Invitation.php` | Create | Log rows and invitations |
| `app/Realms/RealmAccess.php` | Modify | `role`, `mayWrite`, `mayManageMembers` |
| `app/Realms/MembershipManager.php` | Modify | `changeRole`, `remove` with default reassignment |
| `app/Realms/MemberAdministration.php`, `app/Realms/MembershipAction.php` | Create | Actor-aware member changes with authorisation and logging |
| `app/Permissions/PermissionFilter.php` | Modify | Role matrix in both the Eloquent scope and the Cypher condition |
| `app/Permissions/NoteQueryAudit.php` | Create | Source audit for note queries outside the filter |
| `app/Notes/NoteCapture.php` | Modify | Write guard through `mayWrite` |
| `app/Security/PasswordVerifier.php` | Modify | Never matches a user without credentials |
| `app/Security/SecondFactors.php`, `app/Http/Controllers/Auth/LoginController.php` | Modify | `isRequired`, forced setup for realm admins, skippable prompt |
| `app/Invitations/` | Create | Create, revoke, accept invitations |
| `app/Http/Controllers/InvitationController.php`, `resources/views/invitations/` | Create | Accept pages |
| `app/Http/Controllers/Admin/` (users, members, invitations) | Create | Users and roles screen actions |
| `app/Http/Middleware/TrackLastActive.php` | Create | Updates `users.last_active_at` at most every 5 minutes |
| `app/Http/Controllers/Account/DataController.php`, `resources/views/account/data.blade.php` | Create | Account › Data |
| `resources/views/home.blade.php` | Modify | No capture form for readers |
| `resources/views/layouts/partials/navigation.blade.php` | Modify | Users and roles, Account › Data links |
| `routes/web.php` | Modify | New routes |

### Data Flow

```mermaid
sequenceDiagram
    participant A as Realm admin
    participant S as Users and roles
    participant I as Invitations
    participant V as Invitee
    participant L as LoginController
    A->>S: Invite Sam as contributor
    S->>I: create(actor, realm, role, name, relation)
    I-->>S: plain link (shown once), event "invited"
    V->>I: GET /invitations/{token}
    V->>I: POST username + password
    I->>I: lock row, check unused/unexpired/unrevoked
    I-->>V: user + membership, event "joined", signed in
    Note over V,L: realm_admin role: forced factor setup first
    V->>L: later sign-ins
    L->>L: SecondFactors::isRequired → forced setup or skippable prompt
```

Every read stays: controller → `ActiveRealmResolver` → `PermissionFilter` (Eloquent or Cypher) → data. Every write of a note: `NoteCapture` → `RealmAccess::mayWrite` → note.

### Edge Cases & Error Handling

- Expired, revoked, already used and unknown tokens all show the same "this link is no longer valid" page; nothing is created, and the page does not reveal which case applies.
- Two concurrent accepts of one token: exactly one succeeds.
- Username already taken at accept: validation error, the invitation stays usable.
- A signed-in user accepting an invitation to a realm they are already a member of: refused, nothing changes, the invitation stays usable.
- An invitation for a subject-only member gives that same user row credentials and the invited role; a subject-only member has no other way to get credentials.
- A realm admin cannot change their own role or remove themselves (no lock-out by accident); a global admin can do either.
- A realm admin cannot change or remove the membership of a global admin.
- No route or form field sets `is_global_admin`; a posted `is_global_admin` is ignored.
- Removing the member's default realm makes their oldest remaining membership the default; with no memberships left, the active realm resolves to null as today.
- A removed member's queued offline notes get 403 on sync and become rejected notes (existing `NoteSync` behaviour).
- A demoted realm admin no longer needs a second factor, but keeps the ones they have.
- A promoted user with a session that is already open keeps it until the next sign-in (PRD: "at their next sign-in").
- Last active is updated at most every 5 minutes, so normal requests do not write to the database.

## Implementation Phases

### Phase 1: Roles in the data model and the access rules
- **Goal:** Roles decide what a member reads and whether they may write; the schema carries names, relations, subject-only members and the membership log.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** none
- **PRD criteria:** #5, #6, #7, #4 (cannot sign in), constraint on existing data
- **Specs:**
  - [x] A migration adds `users.name` (filled from `username` for existing users, then not null), makes `users.username` and `users.password` nullable, and adds `users.last_active_at` and `realm_memberships.relation` (nullable); existing users, memberships and notes are unchanged after it runs
  - [x] A migration creates `membership_events` (realm, actor, subject user, `MembershipAction` value, old role, new role, `created_at`) with a `MembershipEvent` model and a `MembershipAction` enum with `subject_added`, `invited`, `invitation_revoked`, `joined`, `role_changed`, `removed`
  - [x] `RealmAccess::role()` returns the user's role in a realm, or null without a membership
  - [x] `RealmAccess::mayWrite()` is true for `contributor`, `realm_admin` and global admins, false for `reader_own`, `reader_all` and non-members
  - [x] `RealmAccess::mayManageMembers()` is true for `realm_admin` of that realm and global admins, false for every other role and for a realm admin of another realm
  - [x] `PermissionFilter::notes()` returns exactly the allowed notes in a table-driven test: every role (`reader_own`, `reader_all`, `contributor`, `realm_admin`, global admin with and without membership, non-member) against own shared, own private, others' shared, others' private and other-realm notes
  - [x] `PermissionFilter::cypher()` matches exactly the same chunks as the Eloquent rule for the same table, run against the test Neo4j
  - [x] `NoteCapture` refuses `reader_own` and `reader_all` with an `AuthorizationException`; `POST /notes` answers 403 for them as JSON and as a form post, and creates no note; `contributor` still captures
  - [x] `PasswordVerifier` never returns a user without a username or password, whatever username and password are posted
- **Files:** `database/migrations/`, `database/factories/`, `app/Models/User.php`, `app/Models/RealmMembership.php`, `app/Models/MembershipEvent.php`, `app/Realms/RealmAccess.php`, `app/Realms/MembershipAction.php`, `app/Permissions/PermissionFilter.php`, `app/Notes/NoteCapture.php`, `app/Security/PasswordVerifier.php`, `tests/Feature/Permissions/PermissionFilterTest.php`, `tests/Feature/Permissions/PermissionFilterCypherTest.php`, `tests/Feature/Realms/RealmAccessTest.php`, `tests/Feature/Realms/RealmSchemaTest.php`, `tests/Feature/Notes/NoteCaptureTest.php`, `tests/Feature/Notes/NoteControllerTest.php`, `tests/Feature/Auth/PasswordVerifierTest.php`

### Phase 2: Role matrix on every read path and the one-filter audit
- **Goal:** Prove end to end that no read path leaks across roles, and make bypassing the filter fail the suite.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** Phase 1
- **PRD criteria:** #5, #6, #8
- **Specs:**
  - [x] A table-driven feature test signs in as each role and checks the notes list, the note page (404 for hidden notes), `NoteSearch` hits and the citations of a `RagAnswerer` answer (fake model client) against the five note kinds
  - [x] `NoteQueryAudit` lists every file under `app/` that queries `Note`, `NoteEmbedding`, the `notes` or `note_embeddings` tables, or `NoteChunk`/`Note` nodes in Cypher, outside `app/Permissions/` and an explicit allowlist of write paths (capture, embedding, graph writer, rebuild, re-embed, eval fixture loading, backups)
  - [x] The audit test passes on the current code and fails on a fixture file that reads notes with `Note::query()` outside the filter
- **Files:** `app/Permissions/NoteQueryAudit.php`, `tests/Feature/Permissions/RoleMatrixReadPathsTest.php`, `tests/Feature/Permissions/NoteQueryAuditTest.php`, `tests/Fixtures/NoteQueryAudit/`

### Phase 3: Member administration
- **Goal:** One service changes roles, removes members and adds subject-only members, with authorisation and a log entry for every change.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 1
- **PRD criteria:** #3, #4, #9, #11 (logging)
- **Specs:**
  - [x] `MembershipManager::changeRole()` changes a membership's role; `MembershipManager::remove()` deletes it and makes the user's oldest remaining membership the default when the removed one was the default
  - [x] `MemberAdministration::changeRole()` lets a global admin change a role in any realm and a realm admin in their own realm (granting `realm_admin` included), and logs `role_changed` with actor, old and new role
  - [x] `MemberAdministration` refuses with an `AuthorizationException`, changes nothing and logs nothing when: the actor is not realm admin or global admin; a realm admin acts in another realm; a realm admin changes their own role or removes themselves; a realm admin changes or removes a global admin's membership
  - [x] `MemberAdministration::remove()` removes the membership and logs `removed`; the user's notes in that realm stay
  - [x] After removal, the user's capture into that realm and a switch to it answer 403, the realm switcher no longer lists it, and the active realm falls back to the new default
  - [x] `MemberAdministration::addSubject()` creates a user with a name and no username or password, plus a `reader_own` membership with the given relation, and logs `subject_added`; that user cannot sign in
  - [x] `MembershipManager::changeRole()` and `remove()` return the previous `RealmRole`, read under the user lock inside their transaction; `MemberAdministration` logs that value as `old_role`, its `changeRole()` returns `void`, and it writes no `role_changed` event when the previous role equals the new role
- **Files:** `app/Realms/MembershipManager.php`, `app/Realms/MemberAdministration.php`, `tests/Feature/Realms/MembershipManagerTest.php`, `tests/Feature/Realms/MemberAdministrationTest.php`, `tests/Feature/Realms/MemberRemovalTest.php`

### Phase 4: Second factor policy for realm admins
- **Goal:** Realm admins must have a second factor like global admins; other members are prompted and can skip.
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** Phase 1
- **PRD criteria:** #10, PRD second factor policy
- **Specs:**
  - [x] `SecondFactors::isRequired()` is true for global admins and for users who are `realm_admin` in at least one realm, false otherwise
  - [x] A user promoted to `realm_admin` without a confirmed factor is sent to forced factor setup at sign-in, and every other page redirects there until a factor is confirmed
  - [x] `keepingOneWhenRequired` (renamed from `keepingOneForGlobalAdmin`) refuses removing the last factor of a realm admin as it does for a global admin, and allows it for other members
  - [x] A member who does not need a factor and has none is redirected once after sign-in to Account › Security with a prompt to set one up and a "Skip for now" link to the page they were going to; with a factor, or after skipping, no prompt until the next sign-in
- **Files:** `app/Security/SecondFactors.php`, `app/Http/Controllers/Auth/LoginController.php`, `app/Http/Controllers/Account/SecurityController.php`, `app/Http/Controllers/Account/TotpController.php`, `app/Http/Controllers/Account/WebAuthnCredentialController.php`, `resources/views/account/security.blade.php`, `resources/scss/_auth.scss`, `tests/Feature/Auth/FactorSetupGateTest.php`, `tests/Feature/Auth/LoginTest.php`, `tests/Feature/Account/LastFactorTest.php`, `tests/Feature/Account/FactorPromptTest.php`

### Phase 5: Account › Data
- **Goal:** A signed-in member sees the notes they authored in each of their realms.
- **Model:** haiku
- **Ralph:** no
- **Depends on:** Phase 1
- **PRD criteria:** PRD Account › Data
- **Specs:**
  - [x] `/account/data` lists, per realm the user is a member of, the notes they authored (shared and private, newest first), each linking to its note page; queries go through `PermissionFilter`
  - [x] A realm the user was removed from does not appear, even though their notes in it remain; a user with no notes sees an empty state per realm
  - [x] The account navigation links to Account › Data next to Account › Security
  - [x] On Account › Data, a note in the active realm keeps the plain `notes.show` link; a note in another member realm renders a POST form to `realm.switch` with `realm_id` and `note_id` (button styled as `.notes__link`, rem only); `RealmSwitchController::store` accepts an optional UUID `note_id` and then redirects to `notes.show` built from that id (never a posted URL), else `back()`; posting it opens the note with that realm active, and a `realm_id` the user is not a member of still answers 403 and switches nothing
  - [x] On Account › Data each realm `<section>` carries `.account-data__realm` (top margin at least `var(--space-6)` from the previous section) and its `<h2>` uses a heading class smaller than `.shell__title` (about 1.25rem, `--font-heading`, `--text-strong`, bottom margin `var(--space-3)`), in an SCSS partial with rem and design tokens only; a test pins that the realm `<h2>` no longer carries `shell__title` and the section carries the new class
- **Files:** `app/Http/Controllers/Account/DataController.php`, `resources/views/account/data.blade.php`, `resources/views/layouts/partials/navigation.blade.php`, `routes/web.php`, `tests/Feature/Account/DataScreenTest.php`

### Phase 6: Invitations
- **Goal:** Admins invite people to a realm with a role through a single-use link; invitees accept with a new or existing account.
- **Model:** opus
- **Ralph:** no
- **Depends on:** Phase 3, 4
- **PRD criteria:** #1, #2, #3, #4
- **Specs:**
  - [x] A migration creates `invitations` (realm, role, name, relation, optional subject user, inviter, token hash, `expires_at`, `accepted_at`, `revoked_at`, accepting user) with an `Invitation` model
  - [x] `Invitations::create()` lets a global admin invite to any realm and a realm admin to their own realm, returns the plain token once, stores only its SHA-256 hash, sets expiry to 7 days, and logs `invited`; any other actor gets an `AuthorizationException` and nothing is stored
  - [x] `Invitations::revoke()` follows the same authorisation, marks the invitation revoked and logs `invitation_revoked`
  - [x] `Invitations::accept()` with a username and password creates the user (name from the invitation) and the membership with the invited role and relation, marks the invitation accepted and logs `joined`, in one transaction with the invitation row locked
  - [x] Accepting an expired, revoked, already accepted or unknown token raises one `InvitationUnavailable` error and creates nothing; a second concurrent accept of the same token fails
  - [x] A taken username or a password that fails the project's password rule is a validation error and leaves the invitation usable
  - [x] An invitation for a subject-only member sets the username and password on that existing user and sets the membership to the invited role; no other path gives a subject-only member credentials
  - [x] A signed-in user can accept for their existing account, which adds the membership; when they are already a member of that realm it is refused and nothing changes
  - [x] `GET /invitations/{token}` shows the accept form (or "Join {realm}" for a signed-in user) and the same "no longer valid" page for every unusable token; the routes are throttled
  - [x] `POST /invitations/{token}` signs the new user in through `SignInCompletion`, or starts forced factor setup when `SecondFactors::isRequired()` holds for them (an invited `realm_admin`)
  - [x] On the signed-in branch of the invitation page, show "You are signed in as {username}." next to "This invitation is for {name}", plus a secondary form posting to `route('logout')` with "Not you? Sign out, then open the link again to accept with a new account."; a test in `InvitationPageTest` asserts the username, the invitee name and the logout form for a signed-in user, and neither for a visitor
- **Files:** `database/migrations/`, `app/Models/Invitation.php`, `app/Invitations/`, `app/Http/Controllers/InvitationController.php`, `resources/views/invitations/`, `routes/web.php`, `tests/Feature/Invitations/`

### Phase 7: Users and roles screen
- **Goal:** The Admin-Users design: members, invitations, roles and the role panel for the active realm.
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** Phase 3, 5, 6
- **PRD criteria:** #2, #3, #4, #11, #7 (capture hidden for readers)
- **Specs:**
  - [x] `/admin/users` is reachable for a global admin and for the realm admin of the active realm; every other role gets 403
  - [x] The members list shows each member of the active realm with name, relation, role, sign-in method (no login, password, password and authenticator app, security key), shared and private note counts (counted through `PermissionFilter`) and last active; subject-only members show "no login" and an "Invite to sign in" action
  - [x] `TrackLastActive` middleware sets `users.last_active_at` on an authenticated request when it is empty or older than 5 minutes, and leaves it alone otherwise
  - [x] Changing a role, removing a member and adding a subject-only member go through `MemberAdministration`, creating and revoking invitations through `Invitations`; every refusal answers 403 and changes nothing; a posted `is_global_admin` field changes nothing
  - [x] The invite form (name, relation, role) shows the invitation link once after creating it; pending invitations are listed with role, expiry and a revoke action
  - [x] The screen shows the "What each role allows" panel and the last 10 membership events of the realm (actor, action, member, time)
  - [x] The navigation shows Users and roles to global admins and realm admins of the active realm only
  - [x] The home screen shows no capture form to `reader_own` and `reader_all`, but a line saying their role in this realm is read-only
  - [x] `MemberAdministration::mayChange(actor, member, realm)` holds the whole change rule and `authorise()` uses it; `MemberRow` gains `changeable` filled by `MemberDirectory` through `mayChange()`; the view shows Change role, Remove and Invite to sign in only on changeable rows (role as plain text otherwise); a realm admin sees no controls on their own row or a global admin's row (decision 4.1)
  - [x] `Invitations::createForSubject(actor, subject, realm)` invites with the subject's current membership role; the hidden `role` input and the controller's `role` rule are removed; a `reader_own` subject stays `reader_own` after accepting and a posted `role=realm_admin` changes nothing (decision 4.2)
  - [x] `Invitation::scopePending()` counts a subject invitation only while that subject has no username and no password and still has a membership in the invitation's realm; it leaves the list after the subject is removed or accepted another invitation; plain invitations are unaffected (decision 4.3)
  - [x] `User::isSubjectOnly()` (username and password both null) is the one test for the "No login" label, `canBeInvited`, `Invitations::subjectMembership()` and the pending scope's subject condition (decision 4.4)
  - [x] Remove on the members table links to a confirmation page (route `admin.users.members.confirm-removal`, GET, authorised like the rest: 404 outside the active realm, 403 when `mayChange()` is false) showing the member's name, that their notes stay, a DELETE form to the existing destroy route and a Cancel link (decision 4.5)
  - [ ] The add-person and invite forms on the Users and roles screen use the existing form styles (`form`, `form__field`, `form__label`, `form__input`) for their inputs and role select; a test asserts `form__input` on `name` and `relation` in both forms
  - [ ] Every member and invitation action flashes a status shown as an `account__notice` with `role="status"`: "Role changed.", "Member removed.", "Person added.", "Invitation revoked."; a test per action asserts the notice after the redirect
  - [ ] The add-person and invite forms show server-side validation errors with their own error bags (`form__error` with `role="alert"`, `aria-invalid`/`aria-describedby`) and keep `name`/`relation`/`role` from `old()`; a test posts a 256-character name to each form and asserts the error and kept value, and no error on the other form
  - [ ] Row controls carry the person's name in their accessible names: the role select label reads "Role for {name}" and Change role, Remove, Invite to sign in and Revoke carry a visually hidden name suffix; a test asserts the names for two members
- **Files:** `app/Http/Controllers/Admin/UserController.php`, `app/Http/Controllers/Admin/MemberController.php`, `app/Http/Controllers/Admin/InvitationController.php`, `app/Realms/MemberDirectory.php`, `app/Http/Middleware/TrackLastActive.php`, `bootstrap/app.php`, `resources/views/admin/users/`, `resources/views/home.blade.php`, `resources/views/layouts/partials/navigation.blade.php`, `resources/scss/_admin.scss`, `resources/scss/app.scss`, `routes/web.php`, `tests/Feature/Admin/`

## Parallelization

**Strategy:** Parallel waves
**Execution method:** Subagents
**Ralph mode:** true

- **Wave 1:** Phase 1 (schema and the access rules everything builds on).
- **Wave 2:** Phases 2, 3, 4 and 5. They all depend only on Phase 1, and their files are disjoint: Phase 2 adds tests and the audit under `app/Permissions/`, Phase 3 touches `app/Realms/`, Phase 4 the security classes and `security.blade.php`, Phase 5 the only `routes/web.php` and navigation change in this wave. No migrations in this wave.
- **Wave 3:** Phase 6 (needs `MemberAdministration` logging from Phase 3 and `SecondFactors::isRequired` from Phase 4).
- **Wave 4:** Phase 7 (needs Phases 3 and 6, and shares `routes/web.php` and the navigation with Phase 5).

## Review

**Review strategy:** per-phase

Security-sensitive work where an early mistake compounds: the role matrix in Phase 1 is what every later phase relies on, and invitations and member administration are privilege boundaries. Every phase is reviewed.

## Out of Scope

- The subject part of "own data" (facts about a person) on graph edges: PRD-004 extends the same filter.
- Correcting or hiding facts about yourself (PRD-006), review rights on proposals (PRD-005), linking realms (PRD-006).
- Removing a person's data on request (BL-001).
- Email delivery of invitations, self-registration, SSO.
- Ending sessions that are already open when a role changes; the new role applies to every request at once, the second factor at the next sign-in.
- Renaming members or editing relations after creation (the design's "member details"); a later small admin change.

## Open Questions

None at approval; the Oracle settles questions during the build.

## Decisions during execution

| # | Phase | Question | Decision | Why; rejected alternative | Class | By | ADR |
|---|-------|----------|----------|---------------------------|-------|----|-----|
| 1 | 1 | `CreateAdminCommand` saves users without a name, which the not-null `users.name` rejects; how to keep it working without touching a file outside Phase 1? | `User` fills `name` from `username` on creating when no name is given | Same rule as the migration backfill, kept in one place inside the phase's files; rejected: editing `CreateAdminCommand` (outside `**Files:**`) | detail | Builder | |
| 2 | 1 | How to prove existing rows survive the migration? | The schema test runs the migration's `down()`, inserts users, memberships and a note, runs `up()` and compares every row | Exercises the real upgrade path inside the test transaction; rejected: a separate rollback/migrate command run | detail | Builder | |
| 3 | 1 | Migration file name | `2026_12_04_600000_add_member_details_to_users_and_memberships.php`; `down()` fails while subject-only members exist | Follows the existing date-block naming; restoring not-null on credentials cannot succeed with credential-less rows | detail | Builder | |
| 4 | 1 | Column names and delete behaviour of `membership_events` | `realm_id` (cascade on realm delete, like memberships), `actor_id` (nullable, null on delete, so the log survives a deleted actor), `subject_id` (the member whose membership changed, cascade on user delete), `action`, nullable `old_role`/`new_role`, `created_at` only (`UPDATED_AT = null`, as `ModelCall`), index on `realm_id, created_at` for the last-10 list | Log rows are append-only and the screen reads them per realm newest first; rejected: `subject_user_id` (longer, no other user column carries `_user`) | detail | Builder | |
| 5 | 1 | Migration file name | `2026_12_04_600001_create_membership_events_table.php`; model test in the new `tests/Feature/Realms/MembershipEventTest.php` | Follows the date-block naming after the member details migration | detail | Builder | |
| 6 | 1 | How to set up the role matrix test for spec 6 | One Pest dataset in `PermissionFilterTest.php`; the global admin "with membership" row holds `reader_own`, so a role check that wins over the global admin flag fails; the caller is `realm_admin` of the other realm and authors the other-realm note, so only the realm condition can hide it | Strongest cases for the realistic bugs; rejected: a separate test file | detail | Builder | |
| 7 | 1 | Spec 6 changes only the Eloquent rule; may `cypher()` lag behind until spec 7? | Yes; `cypher()` keeps the old shared-or-own rule until spec 7 aligns it with its own test against Neo4j | Keeps one behaviour per spec; the branch is not merged between specs | detail | Builder | |
| 8 | 1 | How to run the same role matrix against Neo4j for spec 7 without duplicating it | The `role matrix` dataset and a `roleMatrixScene()` / `roleMatrixKinds()` helper move to `tests/Datasets/RoleMatrix.php`, shared by both permission filter tests; the Cypher test asserts equality with the Eloquent ids and with the expected kinds; the older member/other/admin and non-member Cypher tests are dropped as covered by the matrix | One table for both outputs of the filter, so they cannot drift; rejected: a copied dataset in the Cypher test | detail | Builder | |
| 9 | 1 | Laravel's `Hash::check` already returns false for a null hash, so a user without a password cannot match; but a known username without a password skipped hashing and answered faster than a wrong password | `PasswordVerifier` looks up only users with a password (`whereNotNull('password')`), so a user without a password takes the unknown-username path and is checked against the dummy hash; the subject-only and no-password cases are pinned in `PasswordVerifierTest` | Same timing guarantee the verifier already gives unknown usernames, and the rule no longer relies on the framework's null guard; rejected: tests alone (leaves the timing gap) | detail | Builder | |
| 10 | 2 | Which files does `NoteQueryAudit` allow besides `app/Permissions/`? | Allowlist: `Retrieval/NoteSearch.php` (applies `PermissionFilter::cypher()`, which a token scan cannot see), `Eval/EvalRunner.php`, `Models/Note.php`, `Models/NoteEmbedding.php`, `Backups/` | Needed for the audit to pass on current code; rejected: proving the filter is applied by static analysis (too fragile) | detail | Builder | |
| 11 | 2 | How to avoid false positives in the audit | Token-based scan that ignores comments and the `'notes' =>` array key passed to views | Docblocks and view data are not queries; rejected: plain substring grep | detail | Builder | |
| 12 | 2 | Read-path matrix setup | Reuses the `roleMatrixScene` dataset from Phase 1; the non-member HTTP case skips the other-realm note, because their active realm falls back to the realm they administer, where it is legitimately visible | One table for every read path; not a leak | detail | Builder | |
| 13 | 4 | How is the one-time factor prompt carried to Account › Security? | `LoginController` flashes `factorPromptSkipUrl`; `SecurityController` reads it and shows the "Skip for now" link to the intended page | Shows exactly once without a middleware; rejected: a middleware with a persisted flag | detail | Builder | |
| 14 | 4 | Wording of the last-factor refusal | "Global admins and realm admins must keep at least one second factor." | Covers both roles that need a factor | detail | Builder | |
| 15 | 4 | Existing sign-in tests expected the intended page after sign-in | `LoginTest`, `LoginLockoutTest` and `PendingSecondStepTest` now expect the redirect to `/account/security` for members without a factor; skip link styled as `.account__skip` in `_auth.scss` | New behaviour of the one-time prompt; `_shell.scss` is outside the phase's files | detail | Builder | |
| 16 | 3 | Shape of the new `MembershipManager` methods | `changeRole(User, Realm, RealmRole): RealmMembership` and `remove(User, Realm): void`, throwing `ModelNotFoundException` without a membership and locking the user row like `add`/`setDefault`; "oldest remaining membership" orders by `created_at`, then `id` | Matches the existing methods; deterministic with equal timestamps | detail | Builder | |
| 17 | 3 | How the relation reaches a membership | `MembershipManager::add()` gains an optional `?string $relation = null`; Phase 6 accept passes the invited relation the same way | Keeps `MembershipManager` the only writer of memberships | detail | Builder | |
| 18 | 3 | Shape and authorisation order of `MemberAdministration` | Actor first: `changeRole(actor, member, realm, role)`, `remove(actor, member, realm)`, `addSubject(actor, realm, name, ?relation): User`; authorised before the transaction; a global admin may act on anyone including themselves, a realm admin never on themselves or a global admin | A refusal writes nothing; follows the plan's edge cases | detail | Builder | |
| 19 | 3 | What the log holds per action | `role_changed`: old and new role; `removed`: old role, new null; `subject_added`: old null, new `reader_own` | The log shows each change before and after | detail | Builder | |
| 20 | 5 | Which realms Account › Data lists | Only realms with a membership row, also for global admins | Matches "member of"; `AccessibleRealms` would list every realm for a global admin | detail | Builder | |
| 21 | 5 | Pagination of authored notes | None; all authored notes per realm, newest first | Spec is silent; revisit when a user has many notes | detail | Builder | |
| 22 | 5 | Navigation highlighting | `match` accepts an array; Security highlights on its own routes only, Data on `account.data.*` | The old `account.*` pattern would highlight Security on the Data page | detail | Builder | |
| 23 | 5 | Review: Account › Data links to notes in a non-active realm give 404 (`NoteShowController` reads the active realm only) | Link through the existing realm switch: a POST form to `realm.switch` with `realm_id` and `note_id`, which redirects to `notes.show` from the id; active-realm notes keep the plain link; `_rows.blade.php` gets an optional `switchRealm` | Keeps the one active-realm read rule and reuses the switcher's membership check; rejected: opening notes across realms in `NoteShowController` (breaks the rule, shell shows another realm), a GET switch (state change on GET), unlinked text (PRD requires a link) | scope | Oracle | |
| 24 | 3 | Review: `role_changed` logged on an unchanged role, and `old_role` read before the lock | `MembershipManager::changeRole()`/`remove()` return the previous role read under the lock; `MemberAdministration` logs it and skips an unchanged role; its `changeRole()` returns `void` | Logging correctness for PRD-003 #11 before Phase 7 builds on it; rejected: leaving it to Phase 7 | detail | Oracle | |
| 25 | 3 | How to verify that the previous role is read under the user lock | No concurrency test; the role is read from the membership row fetched after `lockMemberships()` inside the same transaction, and tests pin the returned value and the logged `old_role` | A deterministic race test needs two connections, which the transaction-wrapped Pest setup does not give; rejected: a flaky timing test | detail | Builder | |
| 26 | 5 | Spec 4 says `note_id` is an integer, but note ids are UUIDs | `note_id` validated `['nullable', 'uuid']` with `realm_id` (malformed answers 422, switches nothing); no existence or realm check in the switch controller (a foreign id switches, then 404s on `notes.show`); the Data controller passes the id from `ActiveRealmResolver::resolve($user)` as `activeRealmId`, so the Blade only compares two values | "integer" was a slip; the resolved realm is what `NoteShowController` treats as active; rejected: integer note ids (primary key change) | detail | Oracle | |
| 27 | 5 | How the Account › Data rows know which note is in another realm, and where the button reset lives | `notes._rows` takes optional `switchRealm` (bool) and `activeRealmId`; a note whose `realm_id` differs from `activeRealmId` renders the switch form, the rest the plain link; the Data controller passes `activeRealmId` from `ActiveRealmResolver`. The `button` reset (padding, border, background, font, cursor) is added to `&__link` in `resources/scss/_notes.scss`, and `RealmSwitchController` is edited as spec 4 names it; both are outside the phase's `**Files:**` list, which is not updated here | Keeps home and the notes list unchanged (no flag, plain links); the list is stale for these two files, so the Oracle answer in row 23 and this spec are the approval; rejected: a separate partial for the label (a new file outside the planned directories) | detail | Builder | |
| 28 | 5 | Phase check: realm headings on Account › Data reuse `.shell__title` and sit flush against the tables | Section class with spacing and a smaller `<h2>` heading class, pinned by a test | The page read as several page titles; rejected: leaving it to the responsive backlog item | detail | Oracle | |
| 29 | 5 | Spec 5 names an SCSS partial, but the phase's Files list has no stylesheet; where do the classes live and how is the partial loaded? | `resources/scss/_account-data.scss` (block `account-data`, classes `account-data__realm` and `account-data__heading`), registered with `@use 'account-data';` in `resources/scss/app.scss`; the Blade view is the only template change | The spec names the partial, so the file is required by the spec itself; `app.scss` is the only place that loads partials; rejected: inline or shell-owned styles in `_shell.scss` (outside the phase and against the spec) | detail | Builder | |
| 30 | 6 | Column names, delete behaviour and file names of `invitations` | `2026_12_05_600000_create_invitations_table.php`: `realm_id` (cascade), `role`, `name`, nullable `relation`, `subject_id` (nullable, cascade on user delete: the invitation is for that person only), `inviter_id` and `accepted_by_id` (nullable, null on delete, like `actor_id`), `token_hash` (64 chars, unique), `expires_at`, nullable `accepted_at`/`revoked_at`, timestamps, index on `realm_id, accepted_at, revoked_at` for the pending list; `token_hash` hidden on the model as on `TrustedDevice`; model test in `tests/Feature/Invitations/InvitationModelTest.php` | Matches `membership_events` and `trusted_devices`; rejected: `accepted_by_user_id` (no other user column carries `_user`) | detail | Builder | |
| 31 | 6 | `membership_events.subject_id` is not null, but a new invitee has no user row; how to log `invited`/`invitation_revoked`? | Forward migration `2026_12_05_600001_add_invitation_to_membership_events_table.php`: `subject_id` nullable, new nullable `invitation_id` FK (null on delete); invitation events carry the subject user or null, the invitation and the invited role as `new_role`; `joined` carries user and invitation; one writer `App\Realms\MembershipLog` used by `MemberAdministration` and `Invitations`; tested that a new-invitee event has a null subject and is written in the invitation's transaction | Truthful, complete log (PRD-003 #11); rejected: editing the Phase 1 migration (forces migrate:fresh), actor as subject (false log), skipping the event (incomplete) | deviation | Oracle | [ADR-011](../adrs/ADR-011-invitation-events-without-a-subject-user.md) |
| 32 | 6 | Shape of `Invitations::create()` and of the token | `create(actor, realm, role, name, ?relation): string` returns the plain token (`Str::random(40)`), authorises through `RealmAccess::mayManageMembers` before the transaction, and writes the invitation and its `invited` event in one transaction; no subject user parameter yet: spec 7 adds it together with the check that the subject is a subject-only member of that realm | An unchecked subject would let accepting set credentials on any existing user; rejected: returning the model (the spec asks for the token only) | detail | Builder | |
| 33 | 6 | How to prove the `invited` event is written in the invitation's transaction (row 31) | A `MembershipEvent::creating` listener throws in the test and no invitation may remain | Uses an Eloquent event instead of mocking an app class; rejected: binding a fake `MembershipLog` | detail | Builder | |
| 34 | 6 | Shape of `MembershipLog` | `record(realm, ?actor, action, ?subject, ?oldRole, ?newRole, ?invitation = null): MembershipEvent` in `app/Realms/`; `MemberAdministration` now calls it (edited outside the phase's Files as row 31 decides); `MembershipEvent` gains `invitation_id` in its fillables and an `invitation()` relation | One writer, as ADR-011 requires | detail | Builder | |
| 35 | 6 | Shape of `Invitations::revoke()` and what it logs | `revoke(actor, Invitation): void`, authorised on the invitation's realm through `RealmAccess::mayManageMembers` before the transaction; inside it the row is re-read with `lockForUpdate()`, `revoked_at` set and `invitation_revoked` logged with the invitation's subject (null for a new invitee), `old_role` null and the invited role as `new_role`, as ADR-011 sets | Same shape and order as `create()`; the lock keeps a revoke and an accept of the same row from interleaving | detail | Builder | |
| 36 | 6 | Revoking an invitation that is already accepted or revoked | Changes nothing and logs nothing (no error) | A double submit must not log twice or overwrite `revoked_at`, and an accepted invitation must not read as revoked; rejected: throwing (the screen would need to handle an error for a harmless repeat) | detail | Builder | |
| 37 | 6 | Shape of `Invitations::accept()` | `accept(token, username, password): User`; inside one transaction the invitation is found by token hash with `lockForUpdate()`, the user created (name from the invitation, password through the model's `hashed` cast), the membership added through `MembershipManager::add()` with the invited role and relation (row 17), `accepted_at`/`accepted_by_id` set and `joined` logged; an unknown token raises `ModelNotFoundException` until spec 5 replaces it with `InvitationUnavailable` | Same transaction-and-lock shape as `revoke()`; keeps `MembershipManager` the only writer of memberships; rejected: an actor parameter (the visitor has no account yet) | detail | Builder | |
| 38 | 6 | Who is the actor of a `joined` event | The joining user is both actor and subject; `old_role` null, `new_role` the invited role, `invitation_id` set (ADR-011) | The person accepting performs the change; the inviter is already on the `invited` event; rejected: the inviter as actor (false log) | detail | Builder | |
| 39 | 6 | How to verify spec 4's transaction and lock | A `MembershipEvent::creating` listener throws and no user, membership or acceptance may remain (as row 33); the lock itself is not race-tested here, spec 5 owns the concurrent-accept test | Deterministic proof of the one transaction; rejected: a timing test in this spec | detail | Builder | |
| 40 | 6 | Shape of `InvitationUnavailable` and of the usability rule | `App\Invitations\InvitationUnavailable extends RuntimeException` with the one message "This invitation is no longer valid." for every case; `Invitation::isUsable()` (not accepted, not revoked, `expires_at` still in the future, so an invitation is unusable from the moment it expires) is checked on the row read under `lockForUpdate()` | One rule for `accept()` now and the "no longer valid" page in spec 9; one message so a visitor cannot tell the cases apart; rejected: separate exceptions per case | detail | Builder | |
| 41 | 6 | How to race-test the concurrent accept despite the transaction-wrapped Pest setup (row 25) | `ConcurrentAcceptTest` runs on a second connection `committed` (a copy of `pgsql`, made the default for the test, `lock_timeout` 10s) so its rows are committed, and deletes them afterwards; a `pcntl_fork` child swaps in its own PDO (keeping the inherited ones open until it ends with `SIGKILL`, so the parent's connections stay intact), runs a real `accept()` and holds the row lock for 0.5s inside the `joined` log; the parent's accept must wait, then raise `InvitationUnavailable`, leaving one user, one membership and one `joined` event. Verified red with `lockForUpdate()` removed | Deterministic: the parent starts only after the child reports the lock; rejected: `DatabaseTruncation` (would wipe the seeded Ollama provider for later tests), a timing-only test without a held lock | detail | Builder | |
| 42 | 6 | What "the project's password rule" is and where `accept()` validates | The rules of `CreateAdminCommand`: username `required`, `string`, `max:255`, `unique:users,username`; password `required`, `string`, `min:12` (`Invitations::MIN_PASSWORD_LENGTH`). Validated in `accept()` through `Validator` (as `RealmManager`), inside the transaction after the usability check, so a `ValidationException` rolls back and the invitation stays usable; the form's password confirmation stays in the controller (spec 9/10) | An unusable token answers "no longer valid" before any username check, so nobody without a valid link can probe which usernames exist; rejected: a shared rule class (would edit `CreateAdminCommand`, outside the phase's files; extract when a third place needs it) | detail | Builder | |
| 43 | 6 | A username taken by a concurrent insert between the check and `User::create()` | The `UniqueConstraintViolationException` is turned into the same `username` validation error; tested with a `User::creating` listener that inserts the conflicting row first | Same pattern as `NoteCapture`; otherwise the visitor gets a 500 instead of a form error | detail | Builder | |
| 44 | 6 | How the subject user reaches an invitation (row 32 left it to spec 7) | A separate `createForSubject(actor, subject, realm, role): string` next to `create()`; name from the user, relation from their membership; both share a private `issue()`; a subject that has a username or password, or no membership in that realm, raises `AuthorizationException` and stores nothing | The name and relation come from the member, so callers cannot pass ones that differ; the refusal reads as 403 like every other refusal (Phase 7); rejected: an optional subject parameter on `create()` beside `name`/`relation` | detail | Builder | |
| 45 | 6 | What accept does for a subject invitation, and what `joined` logs | Inside the same transaction, after the usability check and before validation, the subject row is re-read with `lockForUpdate()`; when it has credentials by now or is no longer a member of the realm the accept raises `InvitationUnavailable`; otherwise `update()` sets username and password (a concurrent unique violation becomes the `username` validation error, as row 43), `MembershipManager::changeRole()` sets the invited role and keeps the relation, and `joined` logs the previous role as `old_role` | Two invitations for one person can never overwrite credentials once set, and an invitation does not bring back a removed member; the old role keeps the log truthful (row 19); the lock is not race-tested (row 25); "no other path": nothing else under `app/` writes `username` or `password` on an existing user (checked by grep; `CreateAdminCommand` only creates new users) | detail | Builder | |
| 46 | 6 | Shape of accepting for an existing account and how it is refused | `acceptForAccount(token, User): RealmMembership` shares the locked usability lookup with `accept()` (an unusable token raises `InvitationUnavailable` first); inside the transaction the user row is locked, the membership added through `MembershipManager::add()` with the invited role and relation, `accepted_at`/`accepted_by_id` set and `joined` logged with the user as actor and subject, `old_role` null (row 38); an existing membership of that realm raises the new `App\Invitations\InvitationRefused` ("You are already a member of this realm."), which writes nothing and leaves the invitation usable | A separate refusal because the invitation is still valid for someone else, unlike `InvitationUnavailable`; the signed-in user already knows their own memberships, so the specific message leaks nothing; rejected: a validation error (no form field is wrong) or changing the existing role (the plan says nothing changes) | detail | Builder | |
| 47 | 6 | A signed-in user accepting an invitation that gives a subject-only member credentials | Refused with `InvitationRefused` ("This invitation is for someone else."), nothing changes and the invitation stays usable for the subject | Accepting it for another account would add the wrong person and leave the subject without a login; merging a subject into an existing account is not in scope; rejected: treating it like a plain invitation | detail | Builder | |
| 48 | 6 | How the invitation page finds the invitation and answers an unusable token | `Invitations::findUsable(token)` reads by token hash without a lock and shares the usability check (`usable()`) with the locked lookup of `accept()`; `InvitationController::show` catches `InvitationUnavailable` and answers `invitations.unavailable` with the exception's one message and status 410 for every case; a test compares the pages of an unknown, expired, revoked and accepted token (CSRF meta stripped) and requires them identical and free of realm and invitee name | One rule and one message for "no longer valid"; the same status and body leave nothing to tell the cases apart; rejected: 404 (reads as a wrong URL rather than a dead link) | detail | Builder | |
| 49 | 6 | One view or two for a visitor and a signed-in user, and where the forms post | One `invitations/show.blade.php` on the guest layout, branching on `@auth`: a visitor gets username, password (`minlength="12"`) and `password_confirmation`; a signed-in user gets only a "Join {realm}" button; both forms post to the same URL (`route('invitations.show', $token)`), where spec 10 adds `POST`. The page does not pre-check "already a member" or a subject invitation for a signed-in user; `acceptForAccount()` refuses those at the post (row 46/47) | The app layout needs an active realm the invitee may not have yet; one URL for show and accept; rejected: a pre-check on `GET` (the spec asks only for the button, and the refusal lives in one place) | detail | Builder | |
| 50 | 6 | Throttle limit and key for the invitation routes | Laravel's `throttle:20,1` on an `invitations.` route group (per user when signed in, else per IP); spec 10 adds its `POST` route inside the same group | A 40-character token cannot be guessed, so the limit only stops hammering while leaving room for a few form errors; rejected: a named limiter (would edit `AppServiceProvider`, outside the phase's files) | detail | Builder | |
| 51 | 6 | Where a new invitee lands after `POST /invitations/{token}` | `InvitationController::store` branches on the signed-in user; a visitor's account comes from `accept()`; when `SecondFactors::isRequired()` holds the session is regenerated, `PendingSecondStep::start($user, setupRequired: true)` and a redirect to `login.setup` follow (signed out, as `LoginController`); otherwise `SignInCompletion::complete()` and the one-time factor prompt: a redirect to Account › Security with `factorPromptSkipUrl` set to home | Same sign-in outcomes as the password step (row 13), so an invitee is not exempt from the prompt every other member sees; rejected: straight to home (skips the PRD's one-time prompt) | detail | Builder | |
| 52 | 6 | Validation of the visitor form and the outcome of the signed-in join | The controller validates `username` and `password` as required strings and `password` as `confirmed` before `accept()` (row 42 keeps the rules in `accept()`), and trims the username like `LoginController`; a signed-in user's join goes through `acceptForAccount()`, then `ActiveRealmSwitcher` makes the joined realm active and redirects home; `InvitationRefused` goes back to the invitation page with its message as an `invitation` error, rendered above the Join button; `InvitationUnavailable` gives the same 410 page as `GET` on both branches | The joiner lands in the realm they just joined; one unusable-token answer for every route; rejected: keeping the previous active realm (the new membership would be invisible until a manual switch) | detail | Builder | |
| 53 | 6 | Phase check: on a shared device the Join button adds whichever account is signed in and uses up the link | Show which account will join and offer a sign-out form on the signed-in branch | Prevents joining as the wrong person; rejected: refusing signed-in posts (changes the one-URL design) | detail | Oracle | |
| 54 | 6 | Markup of the signed-in account line and the sign-out form (spec 11) | The lede reads "You are signed in as {username}. This invitation is for {name}." (replacing "Join with the account you are signed in with"); below the Join form a second `form alternatives` posts to `route('logout')` with the "Not you? ..." sentence as its `alternatives__title` and a plain secondary `button` "Sign out"; no new styles | Reuses the existing `.alternatives` and `.button` styles; a short button label reads better than the full sentence as a button; rejected: the whole sentence as the button text | detail | Builder | |
| 55 | 7 | Who reaches `/admin/users` when there is no active realm, and where is the check? | `UserController::index` resolves the active realm with `ActiveRealmResolver` and answers 403 without one or when `RealmAccess::mayManageMembers` is false; no new middleware | Reuses the one member-management rule (global admin or realm admin of that realm); a global admin without any realm has no realm to administer | detail | Builder | |
| 56 | 7 | Shape of the members list | `MemberDirectory::members(viewer, realm)` returns `MemberRow` value objects ordered by name; note counts come from one grouped query on `PermissionFilter::notes($viewer, $realm)`; `RealmRole::label()` gives the role in words; styles in `resources/scss/_admin.scss` (block `admin-users`), loaded from `app.scss` | One filter for every count; rejected: counting per member (N queries)| detail | Builder | |
| 57 | 7 | Sign-in method when a member has several factors, and the "Invite to sign in" action before its route exists | A security key outranks an authenticator app, which outranks a password alone; the action renders as a label on rows with no credentials, and spec 4 turns it into the form that posts to `Invitations::createForSubject()` | The four wordings of the spec each need one winner; rejected: a dead form posting to a missing route | detail | Builder | |
| 58 | 7 | Routes, validation and redirects of the member and invitation actions | Under `admin/users`: `PATCH members/{member}` (role), `DELETE members/{member}`, `POST members` (name, relation), `POST members/{member}/invitation` (role, for `createForSubject`), `POST invitations` (name, relation, role), `DELETE invitations/{invitation}`; the active realm is the only realm acted on (`ResolvesManagedRealm` trait, 403 without one); only validated fields are read, so a posted `is_global_admin` is never used; success redirects to `admin.users.index`, the plain invitation link is flashed once as `invitationLink` (spec 5 displays it); a member who is not in the active realm answers 404 from `MembershipManager`; the members table gets the role, remove, invite and add-person forms | The services already authorise and raise `AuthorizationException`, which renders 403; rejected: a realm id in the URL (lets an admin act outside the active realm) | detail | Builder | |
| 59 | 7 | Where the pending invitations list comes from | `Invitation::scopePending()` (not accepted, not revoked, not expired) and `UserController::index` filters it on the active realm, ordered by expiry; the view lists name, role and expiry date with a revoke form, and the invite form sits above it | One definition of pending next to `isUsable()`; rejected: a method on `Invitations` for a plain query | detail | Builder | |
| 60 | 7 | Where the role panel texts and action labels live | `RealmRole::description()` and `MembershipAction::label()` (both outside the phase Files, additive methods next to the existing `label()`); the events come from `MembershipEvent` in `UserController`, newest 10 of the active realm, invitee name taken from the invitation when there is no subject user | Same place as the role label, translated through `__()`; rejected: texts in the view (not reusable, not testable per role) | detail | Builder | |
| 61 | 7 | How does the navigation know the viewer may manage the active realm, without logic in Blade? | `App\View\Composers\NavigationComposer` (registered for `layouts.partials.navigation` in `AppServiceProvider`, as `RealmSwitcherComposer`) binds `mayManageMembers`: global admin, or `RealmAccess::mayManageMembers` on the `ActiveRealmResolver` realm; the item links to `admin.users.index` | One rule shared with the screen; `AppServiceProvider` is outside the phase's Files, but this mirrors the existing composer; rejected: role checks in the Blade | detail | Builder | |
| 62 | 7 | Review: controls on rows a realm admin may not change, subject invite silently as `reader_all`, stale subject invitations listed as pending, two "no login" tests, Remove without confirmation | Fix all five as specs: `MemberAdministration::mayChange()` read by the view; subject invite keeps the current role (`createForSubject()` loses its role parameter, row 44 superseded); pending scope excludes unusable subject invitations; `User::isSubjectOnly()`; a GET confirmation page before the DELETE. Touches `MemberAdministration`, `MemberRow`, `Invitations`, `Invitation` and `User` outside the phase's Files | One rule in one place each, least privilege (PRD-003 #4); rejected: revoking subject invitations in `remove()` (misses the accepted-elsewhere case, false actor in the log), a role select on the subject invite (escalation with one more click) | scope | Oracle | |
| 63 | 7 | Phase check: unstyled forms, no status after actions, no validation errors, row controls without the person's name | Four fix specs: existing form styles, flashed status notices, per-form error bags with kept values, accessible names with the person | Matches the Realms screen; rejected: leaving it to a later design pass | detail | Oracle | |
| 64 | 7 | Order of refusals and shape of the removal confirmation | `MemberController::confirmRemoval()` checks `mayChange()` first (403, so a non-admin cannot probe membership) and then answers 404 when the user has no membership in the active realm; the page is `admin/users/confirm-removal.blade.php`; Remove on the table becomes a link styled as a button | A 404 before the 403 would tell any user who is in a realm; rejected: a route-model binding scoped to the realm (404 before authorisation) | detail | Builder | |

## Amendment Log

| Date | Phase | Change | Reason | ADR |
|------|-------|--------|--------|-----|
