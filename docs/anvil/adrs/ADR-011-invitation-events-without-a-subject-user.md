# ADR-011: Invitation events without a subject user

**Date:** 2026-12-05
**Status:** Accepted
**Tags:** data
**Phase:** PLAN-003 Phase 6

## Context

PLAN-003 Phase 1 created `membership_events` with a required `subject_id` (the member whose membership changed). Phase 6 must log `invited` and `invitation_revoked`, but a new invitee has no user row until they accept. Options were: a forward migration making `subject_id` nullable and adding `invitation_id`; editing the unreleased Phase 1 migration in place; logging the actor as subject; or skipping the event for new invitees.

## Decision

A forward migration `2026_12_05_600001_add_invitation_to_membership_events_table.php` makes `membership_events.subject_id` nullable (FK and cascade kept) and adds a nullable `invitation_id` FK to `invitations` (null on delete). `invited` and `invitation_revoked` carry `subject_id` = the invitation's subject user (null for a new invitee), `invitation_id`, `old_role` null and `new_role` the invited role. `joined` carries both the accepting user and the invitation. Every other action keeps a non-null `subject_id`. One class, `App\Realms\MembershipLog`, is the only writer of membership events, used by `MemberAdministration` and `Invitations`. The Users and roles screen names the member through the subject, or else through the invitation's name.

## Deviation from Plan

The Phase 1 design treats `subject_id` as always present; it is now optional for the two invitation actions, and the log write moves from `MemberAdministration` into `MembershipLog`.

## PRD Reference

PRD-003 #11: every membership change is logged with actor and time.

## Consequences

### Positive
- The log stays truthful and complete for invitations to people who have no account yet.
- One writer of membership events.

### Negative
- `subject_id` is nullable at the schema level although only two actions use that.

### Code/Data Changes
- New migration, `MembershipEvent::invitation()` relation, `MembershipLog` class.

### Migration / Operational Impact
- Run `make migrate`; no data changes for existing rows.
