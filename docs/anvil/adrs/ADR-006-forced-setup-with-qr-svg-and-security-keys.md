# ADR-006: Forced factor setup with a server-side QR SVG and security keys

**Date:** 2026-12-04
**Status:** Accepted
**Tags:** auth
**Phase:** PLAN-001 Phase 6

## Context

Phase 6 spec 3 asks for a factor setup screen for TOTP and a security key, with the TOTP QR code rendered on the server as SVG. That screen is also what a global admin without a confirmed factor gets forced into. The project had no QR library: `TotpFactor::provisioningUri` only produced the `otpauth://` link. The WebAuthn registration endpoints (`account.webauthn.*`) sit behind `auth`, but an admin in forced setup is not signed in yet; only the pending step holds the user, and `RedirectPendingSignIn::SETUP_ROUTES` allowed only the TOTP setup routes. So a security key could not be registered during forced setup.

Alternatives considered: TOTP only on the forced setup screen, and a hand-written QR encoder.

## Decision

- `bacon/bacon-qr-code` (^3, `SvgImageBackEnd`, pure PHP, no imagick) renders the QR code. It is wrapped in one class of our own, `App\Security\QrCodeSvg::render(string $data): string`, which the shared partial `account/partials/totp-setup` uses, so forced setup and Account › Security render it the same way. The `otpauth://` secret stays visible as a text fallback, and the SVG carries no `style` attributes.
- A new `Auth\WebAuthnSetupController` serves `POST /login/setup/webauthn/options` (`login.setup.webauthn.options`) and `POST /login/setup/webauthn` (`login.setup.webauthn`) in the guest group, next to the TOTP setup routes, and both are added to `RedirectPendingSignIn::SETUP_ROUTES`. They use the same `userInSetup()` guard as `TotpSetupController` (a pending user whose step requires setup and who has no confirmed factor) and the JSON contract of decision 31. A failed guard answers 401 with `{redirect}` to login. A rejected credential answers 422. A registered key completes the sign-in through `SignInCompletion::complete` and answers `{redirect}` with the intended URL.

## PRD Reference

PRD-001 acceptance criterion 11: a global admin without TOTP or a security key is forced to configure one before using the app. The screen therefore has to offer both factors.

## Consequences

### Positive
- An admin who wants only a security key can satisfy the forced setup.
- No new authentication boundary: the routes repeat the reviewed forced-setup pattern of decision 21 for the second factor type.
- The QR library sits behind one class and is easy to swap.

### Negative
- One more Composer dependency.
- Two more guest routes on the pending-step allow-list, which must stay guarded.

### Code/Data Changes
- `composer.json` / `composer.lock`: `bacon/bacon-qr-code`.
- `app/Security/QrCodeSvg.php`, `app/Http/Controllers/Auth/WebAuthnSetupController.php`, `routes/web.php`, `RedirectPendingSignIn::SETUP_ROUTES`, the setup views and TypeScript.

### Migration / Operational Impact
- None beyond `composer install`.
