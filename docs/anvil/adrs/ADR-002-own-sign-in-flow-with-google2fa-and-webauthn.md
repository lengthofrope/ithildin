# ADR-002: Own sign-in flow with google2fa and laragear/webauthn

**Date:** 2026-12-04
**Status:** Accepted (WebAuthn part superseded by [ADR-005](ADR-005-webauthn-on-web-auth-webauthn-lib.md))
**Tags:** auth
**Phase:** PLAN-001 Phases 3 and 4

## Context

PRD-001 needs a password step followed by one of three interchangeable second steps (TOTP, security key or passkey, recovery code), trusted devices for 30 days, and a forced factor setup for global admins. Laravel Fortify offers a two-factor challenge for TOTP and recovery codes only; adding WebAuthn, trusted devices and forced setup would mean overriding most of its actions and pipelines.

## Decision

Build a small own sign-in flow in `app/Security/` and `app/Http/Controllers/Auth/`. The password step stores only a pending user id (10 minutes) in the session. TOTP uses `pragmarx/google2fa` with the last accepted time step stored per user to block reuse. WebAuthn uses `laragear/webauthn` on the server and `@laragear/webpass` in the browser. Recovery codes and trusted-device tokens are hashed in their own tables.

## PRD Reference

PRD-001 criteria 6 to 11; the dependency "TOTP and WebAuthn libraries for Laravel".

## Consequences

### Positive
- The flow matches the design exactly and every branch is testable in our own code.
- Two focused dependencies instead of a framework package that would be mostly overridden.

### Negative
- More own code in a security-sensitive area; mitigated by opus builders, TDD and per-phase review.

### Code/Data Changes
- Tables for WebAuthn credentials, recovery codes and trusted devices; TOTP columns on `users` (secret encrypted).

### Migration / Operational Impact
- None beyond the migrations.
