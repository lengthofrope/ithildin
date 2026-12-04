# PRD-001: Foundation: stack, sign-in and realms

**Created:** 2026-12-04
**Status:** Approved
**Author:** Bas de Kort
**Source:** docs/briefing/ithildin-project-briefing.md (Architecture, Realms, Privacy and security); docs/design/ (Login, Login-Mobile, Login-MFA, Login-Key, Admin-Graphs)

## Problem Statement

Ithildin will hold facts about real people, including children, and every later phase needs a running, reachable and locked-down app to build on. Today the repository has no code. Before notes, graph or querying can exist, there must be a Docker Compose stack that runs on the Fedora workstation, an installable PWA served over HTTPS on the home network, a sign-in that is strong enough for personal data (second factor, security keys), and realms, because every note, node and edge carries a `realm_id` from day one.

## In Scope

- Docker Compose stack: Laravel on PHP 8.5, PostgreSQL, Redis with a queue worker, Neo4j Community, and Ollama with GPU access. One `docker compose up` starts everything; each service has a healthcheck. Neo4j is in the stack from the start (earlier than roadmap phase 2) because phase 1 stores note embeddings in its vector index.
- HTTPS on the home network (mkcert or Tailscale certificates); plain HTTP redirects to HTTPS. Nothing is exposed to the internet.
- PWA shell: web manifest, service worker, installable on a phone, app shell available offline. Mobile-first layout using the Ithildin night palette (`docs/design/theme.css`) on the Mithril design system tokens and fonts.
- Sign-in as designed: username and password, then a second step with a TOTP code, a security key or passkey (WebAuthn), or a single-use recovery code. "Trust this device for 30 days". An Account › Security page to add and remove security keys, set up or reset TOTP, regenerate recovery codes and revoke trusted devices.
- No self-registration. The first global admin is created with an artisan command.
- Realms: create and rename a realm (global admin), realm membership per user, a default realm per user, and a realm switcher in the app shell that sets the active realm.
- Relational base model: users, realms, realm memberships (with a role column, used by PRD-003), trusted devices, WebAuthn credentials, recovery codes.
- Encrypted nightly backup of PostgreSQL and Neo4j, with an artisan restore command; restore tested once and documented.
- Test setup: Pest, running against throwaway PostgreSQL and Neo4j databases in the Compose stack; the test command recorded in CLAUDE.md.

## Out of Scope

- Notes, embeddings and querying (PRD-002).
- Inviting other users, roles and the permission filter (PRD-003).
- Linking realms (PRD-006).
- Model provider records and the provider factory (PRD-002 seeds them; PRD-007 adds the admin).
- Deploying to the VPS and VPN setup; the stack must stay deployable there unchanged, but the move is a later deploy.
- Email delivery of any kind.

## User Roles

| Role | Goals | Key Interactions |
|------|-------|------------------|
| Global admin (v1: Bas) | Run the stack, sign in securely from desktop and phone, organise data into realms | Artisan commands, sign-in flow, Account › Security, realm admin, realm switcher |

## Acceptance Criteria

1. **Stack starts**: `docker compose up -d` on a clean checkout (with a filled `.env`) brings app, PostgreSQL, Redis, queue worker, Neo4j and Ollama to a healthy state; `docker compose ps` shows every service healthy.
2. **GPU available to Ollama**: inside the Ollama container `nvidia-smi` lists the RTX A1000.
3. **HTTPS only**: the app answers on its LAN hostname over HTTPS with a certificate the phone trusts; a request over HTTP gets a redirect to HTTPS. No container port is bound to a public interface.
4. **Installable PWA**: the manifest and service worker pass Chrome's installability check; after installing on the phone and going offline, the app shell loads.
5. **No registration**: there is no registration route (a request to `/register` returns 404); `php artisan ithildin:create-admin` creates the first global admin and refuses to run when a global admin already exists, unless `--force` is given.
6. **Password step**: a wrong password or unknown username gives the same error message; after 5 failed attempts within a minute from one IP or for one username, further attempts are rejected for a lockout period.
7. **TOTP second step**: after a correct password, a user with TOTP enabled must enter a valid 6-digit code; an invalid or reused code is rejected and the user is not signed in.
8. **Security key**: a user can register a WebAuthn credential under Account › Security, give it a name, and use it as the second step; a removed credential can no longer sign in.
9. **Recovery codes**: 10 codes are generated and shown exactly once, stored hashed; each code works once; the second step screen shows how many are left; regenerating invalidates all old codes.
10. **Trusted device**: ticking "Trust this device for 30 days" skips the second step on that device for 30 days and not on any other device; revoking trusted devices forces the second step again everywhere.
11. **Admins need a second factor**: a global admin without TOTP or a security key is sent to setup after the password step and cannot reach any other page until one is configured.
12. **Realms**: a global admin can create and rename realms; a user has exactly one default realm among their memberships; the realm switcher changes the active realm and the choice survives a new session; switching to a realm the user is not a member of returns 403.
13. **Realm column everywhere**: every realm-scoped PostgreSQL table has a non-null `realm_id` foreign key; a schema test fails when a realm-scoped table lacks it.
14. **Backups**: a scheduled job writes an encrypted dump of PostgreSQL and Neo4j every night; `php artisan ithildin:restore {backup}` restores both into empty databases; a dump cannot be read without the backup key. The restore procedure is documented and has been executed once.
15. **Tests run in Compose**: the documented test command runs the Pest suite against throwaway databases and never touches the development data.

## Constraints

- PHP 8.5, Laravel, PostgreSQL, Redis, Neo4j Community, Ollama; all in Docker Compose on Fedora with an NVIDIA RTX A1000 (6 GB VRAM).
- No public exposure: only reachable on the home network now, later only via VPN.
- No inline styles, no inline JavaScript, no `<script>` blocks in templates, `rem`/`em` units only, existing design tokens only.
- Secrets (app key, backup key, TOTP secrets) never in the repository; TOTP secrets encrypted at rest.

## Dependencies

| Dependency | Impact | Status |
|------------|--------|--------|
| NVIDIA Container Toolkit on Fedora | Ollama falls back to CPU, far too slow for extraction and query | pending |
| Local CA (mkcert) or Tailscale certificates | No HTTPS, so no service worker, no WebAuthn and no PWA install | pending |
| TOTP and WebAuthn libraries for Laravel | Choice recorded as an ADR in the plan | pending |
| Mithril design system and Ithildin theme (`docs/design/`) | UI has no tokens | resolved |

## Success Metrics

| Metric | Target | How to Measure |
|--------|--------|----------------|
| Phone sign-in with second step | Under 15 seconds from opening the PWA | Manual timing |
| Restore drill | Completed once without data loss | Restore into empty databases and compare row and node counts |
| Cold start | Stack healthy within 3 minutes | `docker compose up` timing |

## Changelog

| Date | Change | Reason |
|------|--------|--------|
| 2026-12-04 | Initial draft | n/a |
