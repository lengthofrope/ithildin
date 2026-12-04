# ADR-005: WebAuthn on web-auth/webauthn-lib with an own wrapper

**Date:** 2026-12-04
**Status:** Accepted
**Tags:** auth
**Phase:** PLAN-001 Phase 4

## Context

ADR-002 chose `laragear/webauthn` (server) and `@laragear/webpass` (browser) for security keys and passkeys. When Phase 4 spec 4 started, Packagist reported `laragear/webauthn` as abandoned, with `laravel/passkeys` as its suggested successor. Three options were weighed: keep the abandoned package, switch to `laravel/passkeys` (v0.3.0, pre-1.0, built for passwordless passkey sign-in), or use `web-auth/webauthn-lib`, the maintained library under both, directly.

## Decision

Use `web-auth/webauthn-lib` (^5.3) with a small own wrapper in `app/Security/` (`WebAuthnFactor`), following the `TotpFactor` and `RecoveryCodes` pattern:

- Table `webauthn_credentials` (user, name, unique base64url credential id, serialized credential source, sign count, transports, AAGUID, last used), listed in `global_tables`, with model `WebAuthnCredential`.
- `config/webauthn.php`: RP id and allowed origin from the `APP_URL` host, RP name from `app.name`, ceremony timeout, attestation `none`, user verification `preferred`.
- Challenges live in the session, are single-use and expire; the assertion challenge is bound to the pending user.
- Registration under Account › Security (`account.webauthn.*`); the second step at `login.verify.webauthn.options` and `login.verify.webauthn`, both on the `RedirectPendingSignIn` allow-list. Credentials are looked up by credential id and pending user id before any cryptography, the library's ceremony validators check origin, RP id hash and challenge, the sign count is stored with a conditional update, and the attempt goes through `LoginThrottle` (check, then record a failure) and `SignInCompletion`.
- Endpoints exchange standard WebAuthn JSON, so Phase 6 can pick `@simplewebauthn/browser` or the native `PublicKeyCredential.parse*OptionsFromJSON` instead of `@laragear/webpass`.

The TOTP, recovery code and own-flow parts of ADR-002 stay in force.

## Deviation from Plan

PLAN-001 Technical Design ("Sign-in") and Phase 6 named `laragear/webauthn` and `@laragear/webpass`; both are replaced as above. Recorded as decision 30.

## PRD Reference

PRD-001 criteria on the security key or passkey second step; the dependency "TOTP and WebAuthn libraries for Laravel".

## Consequences

### Positive
- No unmaintained dependency in the sign-in path.
- The second step is shaped by our own flow, in line with goal 1 (build each layer in own code), while the maintained library does the cryptographic and ceremony checks.

### Negative
- More own code in a security-sensitive area (storage, challenges, flow); mitigated by an opus builder, tests with real signed P-256 payloads, and the phase review.
- Rejected `laravel/passkeys`: least code and first-party, but pre-1.0 and passwordless-first, so it would likely be mostly overridden, the reason ADR-002 rejected Fortify.

### Code/Data Changes
- New dependency `web-auth/webauthn-lib`; migration and model for `webauthn_credentials`; `config/webauthn.php`; `SecondFactors::hasConfirmed` counts a registered credential.

### Migration / Operational Impact
- One new migration. `APP_URL` must carry the host the browser uses, since it sets the RP id and origin.
