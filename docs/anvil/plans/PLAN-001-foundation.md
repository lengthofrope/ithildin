# PLAN-001: Foundation: stack, sign-in and realms

**Created:** 2026-12-04
**Status:** In Progress
**Author:** Bas de Kort
**PRDs:** PRD-001

## PRD References

| PRD | Title | Status |
|-----|-------|--------|
| [PRD-001](../prds/PRD-001-foundation.md) | Foundation: stack, sign-in and realms | Approved |

## Problem Statement

The repository holds no code. PRD-001 asks for the base every later phase builds on: a Docker Compose stack on the Fedora workstation, an installable PWA over HTTPS on the LAN, a sign-in with a mandatory-capable second factor, realms with a default and an active realm, encrypted backups, and a Pest suite that runs against throwaway databases.

## Acceptance Criteria

Derived one-to-one from PRD-001:

1. `docker compose up -d` on a clean checkout with a filled `.env` brings `app`, `postgres`, `redis`, `queue`, `scheduler`, `neo4j` and `ollama` to healthy (PRD 1).
2. `nvidia-smi` inside the `ollama` container lists the RTX A1000 (PRD 2).
3. The app answers over HTTPS on its LAN hostname with an mkcert certificate; HTTP redirects to HTTPS; only ports 80/443 are published, bound to `LAN_BIND_IP`; nothing else is published on a non-loopback interface (PRD 3).
4. Manifest and service worker pass Chrome's installability check; the installed app shell loads offline (PRD 4).
5. `/register` returns 404; `php artisan ithildin:create-admin` creates the first global admin and refuses when one exists unless `--force` (PRD 5).
6. Wrong password and unknown username give the same message; 5 failures per minute per IP or per username lock further attempts out for the lockout period (PRD 6).
7. TOTP second step: invalid or reused codes are rejected and the user stays signed out (PRD 7).
8. A named WebAuthn credential can be registered under Account › Security and used as second step; a removed credential no longer works (PRD 8).
9. 10 recovery codes shown once, stored hashed, single-use, remaining count shown on the second step, regeneration invalidates old codes (PRD 9).
10. "Trust this device for 30 days" skips the second step on that device only; revoking forces it again everywhere (PRD 10).
11. A global admin without TOTP or security key is forced to setup after the password step and can reach no other page (PRD 11).
12. Global admin creates and renames realms; a user has exactly one default realm among their memberships; the switcher sets the active realm, which survives a new session; switching to a realm without membership returns 403 (PRD 12).
13. Every realm-scoped PostgreSQL table has a non-null `realm_id` foreign key, enforced by a schema test (PRD 13).
14. A nightly job writes encrypted dumps of PostgreSQL and Neo4j; `php artisan ithildin:restore {backup}` restores both into empty databases; dumps are unreadable without `BACKUP_KEY`; the procedure is documented and executed once (PRD 14).
15. The documented test command runs Pest against throwaway databases and never touches development data (PRD 15).

## Technical Design

### Approach

A fresh Laravel app (current release, PHP 8.5) at the repository root, served by **FrankenPHP** (Caddy built in) in classic mode, so one container terminates TLS with mkcert certificates and redirects HTTP to HTTPS without a separate proxy. The same image runs the `queue` and `scheduler` services. Frontend is Blade with Vite, TypeScript and SCSS, no framework; styles import `docs/design/theme.css` tokens and the Mithril fonts rather than redefining them.

```mermaid
graph LR
  Phone & Desktop -->|HTTPS 443, LAN_BIND_IP| app[app: FrankenPHP + Laravel]
  app --> postgres[(PostgreSQL)]
  app --> redis[(Redis)]
  app -->|Bolt| neo4j[(Neo4j Community + APOC)]
  app --> ollama[Ollama, GPU]
  queue[queue: artisan queue:work] --> redis
  scheduler[scheduler: artisan schedule:work] -->|nightly backup| backups[(backups volume)]
  test[test profile: Pest] --> pgtest[(postgres: ithildin_test)]
  test --> neo4jtest[(neo4j-test, tmpfs)]
```

**Sign-in** is an own, small flow instead of Fortify: Fortify's two-factor challenge only knows TOTP and recovery codes, while PRD-001 needs three interchangeable second steps, trusted devices and a forced setup for admins. Libraries: `pragmarx/google2fa` for TOTP and `web-auth/webauthn-lib` behind an own `WebAuthnFactor` for security keys and passkeys, with a browser helper chosen in Phase 6 (decision 30, ADR-005 supersedes the original `laragear/webauthn` choice). The password step stores only a pending user id in the session; the user is logged in after a second step, a valid trusted-device cookie, or (for a non-admin without factors) directly.

**Realms**: `realms`, `realm_memberships` (`user_id`, `realm_id`, `role`, `is_default`, partial unique index on `user_id` where `is_default`), `users.active_realm_id`. A realm-scoped table is every table not on an explicit global allowlist (`users`, `realms`, `sessions`, cache, jobs, migrations, WebAuthn, recovery codes, trusted devices); the schema test inspects the live schema, so a new table is realm-scoped by default. A global admin may switch to every realm; other users only to realms they are members of.

**Backups**: PostgreSQL through `pg_dump` (client installed in the image), Neo4j through APOC's streamed `apoc.export.cypher.all` over Bolt, so Community does not have to be stopped. Both streams are encrypted with libsodium secretstream under `BACKUP_KEY` (separate from `APP_KEY`) into the `backups` volume; restore decrypts and refuses non-empty targets.

**Tests**: `docker compose --profile test run --rm test` runs Pest in the app image against database `ithildin_test` on the shared PostgreSQL server and a separate `neo4j-test` container on tmpfs (Community has one user database, so a second database in the dev instance is impossible).

These choices are recorded in [ADR-001](../adrs/ADR-001-frankenphp-with-mkcert.md), [ADR-002](../adrs/ADR-002-own-sign-in-flow-with-google2fa-and-webauthn.md), [ADR-003](../adrs/ADR-003-apoc-streamed-export-for-neo4j-backups.md) and [ADR-004](../adrs/ADR-004-separate-neo4j-test-container.md).

### Affected Components

| Component | Action | Description |
|-----------|--------|-------------|
| `compose.yaml`, `docker/` | Create | Services, healthchecks, GPU reservation, LAN binding, test profile, Caddyfile |
| `.env.example`, `bin/mkcert-lan.sh` | Create | Required settings; certificate generation for the LAN hostname |
| Laravel skeleton (`app/`, `config/`, `routes/`, `database/`, `tests/`) | Create | App, Pest, config `config/ithildin.php` |
| `app/Realms/` | Create | Realm creation, renaming, membership defaults, active realm switching |
| `app/Security/` | Create | Login throttling, pending second step, TOTP, recovery codes, WebAuthn, trusted devices |
| `app/Backups/` | Create | Encryption, PostgreSQL and Neo4j dump and restore |
| `app/Graph/Neo4jConnection.php` | Create | One laudis client binding used by health check, backups and later phases |
| `app/Console/Commands/` | Create | `ithildin:create-admin`, `ithildin:backup`, `ithildin:restore` |
| `resources/` | Create | Blade views, SCSS on the theme tokens, TypeScript, service worker, manifest |
| `docs/operations/` | Create | Setup, certificates, backup and restore runbook |
| `CLAUDE.md` | Modify | Replace "Project status" with the real commands |

### Data Flow

```mermaid
sequenceDiagram
  participant U as User
  participant A as App
  U->>A: POST /login (username, password)
  A->>A: throttle check (IP, username)
  alt bad credentials
    A-->>U: generic error, attempt counted
  else trusted-device cookie valid
    A-->>U: logged in
  else admin without factor
    A-->>U: pending session, redirect to factor setup
  else has factors
    A-->>U: pending session, redirect to /login/verify
    U->>A: TOTP, WebAuthn assertion or recovery code (+ trust device)
    A-->>U: logged in, optional trusted-device cookie
  end
```

### Edge Cases & Error Handling

- Unknown username and wrong password: same message, same rate-limit counting, comparable timing (hash a dummy password).
- Throttle counts per IP and per username separately; a valid login during lockout is still rejected.
- TOTP code reused within its window, or a code from an older time step than the last accepted one: rejected.
- TOTP setup confirmed only after one valid code; an unconfirmed secret does not count as a factor.
- Recovery code with surrounding spaces or lower case: normalised; used code rejected; regenerating invalidates all unused codes.
- WebAuthn credential of another user or a removed credential: assertion rejected.
- Removing the last factor of a global admin: refused (would violate AC 11).
- Trusted-device cookie from another user, expired, or revoked: ignored, second step required.
- Pending second step expires after 10 minutes; visiting app pages while pending redirects to the second step.
- Realm: switching to a non-member realm (non-admin) gives 403 and leaves the active realm unchanged; a stale `active_realm_id` (membership removed) falls back to the default realm; the first membership becomes default; making another membership default unsets the old one in one transaction; duplicate realm names are rejected.
- `create-admin` with an existing global admin and no `--force`: exits non-zero, creates nothing.
- Restore into a non-empty database: refused unless `--force`; wrong `BACKUP_KEY` or truncated file: fails with a clear error and writes nothing.
- Backup when Neo4j is down: job fails loudly and leaves no partial file.

## Implementation Phases

### Phase 1: Compose stack and app skeleton
- **Goal:** A healthy stack over HTTPS on the LAN, a Laravel skeleton with Pest, and the test command running against throwaway databases.
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** none
- **PRD criteria:** 1, 2, 3, 15
- **Specs:**
  - [x] Laravel (current release) on PHP 8.5 in a FrankenPHP image with `pdo_pgsql`, `redis`, `sodium` and `postgresql-client`; `composer.json` requires `laudis/neo4j-php-client`; Pest is installed and a first test passes.
  - [x] `compose.yaml` defines `app`, `queue`, `scheduler`, `postgres`, `redis`, `neo4j` (with APOC) and `ollama` with healthchecks; `docker compose up -d` reaches healthy for all (verified by running).
  - [x] `ollama` reserves the NVIDIA GPU; `docker compose exec ollama nvidia-smi` lists the RTX A1000 (verified by running).
  - [x] Only `app` publishes ports 80 and 443, bound to `${LAN_BIND_IP}`; Neo4j browser on `127.0.0.1` only; `bin/mkcert-lan.sh` generates the certificate; HTTP redirects to HTTPS (verified by curl).
  - [x] `GET /up` reports healthy only when PostgreSQL, Redis and Neo4j answer; a feature test covers the Neo4j-down case through a failing connection.
  - [x] `docker compose --profile test run --rm test` runs Pest against `ithildin_test` and `neo4j-test`; a test proves the test run cannot reach the development database name or the `neo4j` host.
  - [x] `CLAUDE.md` "Project status" is replaced by the real commands; `docs/operations/setup.md` covers `.env`, mkcert, trusting the CA on the phone and the NVIDIA Container Toolkit.
- **Files:** `compose.yaml`, `docker/`, `.env.example`, `bin/mkcert-lan.sh`, `composer.json`, `phpunit.xml`, `tests/Pest.php`, `tests/Feature/HealthTest.php`, `tests/Feature/TestIsolationTest.php`, `app/Graph/`, `routes/web.php`, `bootstrap/app.php`, `config/`, `docs/operations/setup.md`, `CLAUDE.md`

### Phase 2: Data model, realms and the first admin
- **Goal:** Users, realms and memberships with the default and active realm rules, the realm-column schema test and the `create-admin` command.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** Phase 1
- **PRD criteria:** 5, 12, 13
- **Specs:**
  - [x] Migrations for `users` (username unique, `is_global_admin`, `active_realm_id`, TOTP columns), `realms` (unique name), `realm_memberships` (`role`, `is_default`, unique user and realm, partial unique default per user).
  - [x] Schema test: every table outside the global allowlist in `config/ithildin.php` has a non-null `realm_id` with a foreign key to `realms`; a test table without it makes the check fail.
  - [x] A global admin can create a realm (becomes its member with role `realm_admin`) and rename it; a non-admin cannot; a duplicate name is rejected.
  - [x] The first membership of a user becomes the default; setting another default unsets the previous one; a user never has two defaults.
  - [x] Switching the active realm persists `active_realm_id`, so it survives a new session; switching to a realm without membership as a non-admin throws an authorization error and leaves the active realm unchanged; a global admin may switch to every realm.
  - [x] Resolving the active realm falls back to the default realm when `active_realm_id` is null or no longer allowed.
  - [x] `php artisan ithildin:create-admin` asks username and password (min 12 characters), creates a global admin; with an existing global admin it exits non-zero unless `--force`.
- **Files:** `database/migrations/`, `database/factories/`, `app/Models/`, `app/Realms/`, `app/Console/Commands/CreateAdminCommand.php`, `config/ithildin.php`, `tests/Feature/Realms/`, `tests/Feature/SchemaRealmColumnTest.php`, `tests/Feature/CreateAdminCommandTest.php`

### Phase 3: Password step, throttling and the second-step gate
- **Goal:** Sign-in up to the pending second step, no registration, throttling, and the forced factor setup for admins.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 2
- **PRD criteria:** 5, 6, 11
- **Specs:**
  - [x] `GET /register` and `POST /register` return 404.
  - [x] Wrong password and unknown username return the same validation message and both count as a failed attempt.
  - [x] After 5 failures within a minute for one IP, or for one username from different IPs, further attempts (also correct ones) are rejected until the lockout period in `config/ithildin.php` has passed.
  - [x] A correct password for a user with a confirmed factor leaves the user unauthenticated, stores a pending second step that expires after 10 minutes, and redirects to `/login/verify`.
  - [x] A correct password for a non-admin without factors logs in directly.
  - [x] A global admin without a confirmed factor is redirected to factor setup after the password step and every other route redirects back there until a factor is confirmed.
  - [x] Logout invalidates the session and the pending second step.
- **Files:** `app/Http/Controllers/Auth/`, `app/Http/Middleware/`, `app/Security/`, `routes/web.php`, `bootstrap/app.php`, `resources/views/auth/`, `tests/Feature/Auth/`

### Phase 4: Second factors and trusted devices
- **Goal:** TOTP, recovery codes, WebAuthn and trusted devices as the server-side second step and Account › Security endpoints.
- **Model:** opus
- **Ralph:** yes
- **Depends on:** Phase 3
- **PRD criteria:** 7, 8, 9, 10, 11
- **Specs:**
  - [x] TOTP setup stores an encrypted secret and becomes a factor only after a valid confirmation code; resetting TOTP requires a new confirmation.
  - [x] TOTP verification accepts a valid code, rejects an invalid one, and rejects a reused code or one from an older time step than the last accepted.
  - [x] Generating recovery codes returns 10 codes once and stores only hashes; each works once (case and whitespace normalised); the verify screen data reports the remaining count; regenerating invalidates all previous codes.
  - [x] WebAuthn registration stores a named credential for the signed-in user; assertion with that credential completes the second step; an assertion with a removed credential or another user's credential is rejected.
  - [x] Removing the last confirmed factor of a global admin is refused.
  - [x] Completing the second step with "trust this device" sets a cookie whose hashed token is stored with a 30-day expiry; with that cookie the next sign-in skips the second step; without it, with another user's or an expired token, it does not.
  - [x] Revoking trusted devices deletes all tokens of the user, so every device needs the second step again.
- **Files:** `app/Security/`, `app/Http/Controllers/Auth/`, `app/Http/Controllers/Account/`, `app/Models/`, `database/migrations/`, `config/webauthn.php`, `routes/web.php`, `tests/Feature/Auth/`, `tests/Feature/Account/`

### Phase 5: Design system and PWA shell
- **Goal:** The mobile-first app shell on the Ithildin theme, installable and available offline.
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** Phase 1
- **PRD criteria:** 4
- **Specs:**
  - [x] Vite builds TypeScript and SCSS; SCSS reuses `docs/design/theme.css` variables and the Mithril fonts, `rem`/`em` only, no inline styles or scripts.
  - [x] Layout with header, realm switcher slot and navigation, matching the Desktop-Home and Main artboards at mobile and desktop widths.
  - [x] `manifest.webmanifest` with name, icons, `display: standalone` and theme colours from the tokens; served with the right content type.
  - [x] Service worker served from `/sw.js` with root scope precaches the shell and an offline page; navigation offline shows the shell (verified in Chrome DevTools offline mode and Lighthouse installability).
  - [x] Make the full suite green after merging Phase 5: `Auth\LogoutTest` (forced factor setup ends on logout) and `Auth\PendingSecondStepTest` (expired and malformed pending entries) fail with `ViteManifestNotFoundException`, because `/` now renders `layouts.app` with `@vite` and the suite runs without a frontend build; the suite must pass without `public/build`.
- **Files:** `vite.config.js`, `package.json`, `package-lock.json`, `docker/app/Dockerfile`, `tsconfig.json`, `resources/scss/`, `resources/ts/`, `resources/views/layouts/`, `public/manifest.webmanifest`, `public/icons/`, `routes/web.php`

### Phase 6: Sign-in, Account › Security and realm screens
- **Goal:** The designed screens on top of phases 2 to 5.
- **Model:** sonnet
- **Ralph:** no
- **Depends on:** Phase 2, 3, 4, 5
- **PRD criteria:** 7, 8, 9, 10, 11, 12
- **Specs:**
  - [x] `Makefile` targets for installing and building the frontend assets (Phase 5 added `make npm` and `make assets`; add a dev server target only if needed), documented in a `CLAUDE.md` command-table row and in `docs/operations/setup.md`: `make assets` in the "4. Start" block after `make up` and before `make migrate`, with one sentence that `/`, `/offline` and `/sw.js` need it (without `public/build`, `/` fails on the missing Vite manifest and `/sw.js` returns 404); verified by following setup.md: `https://<APP_HOSTNAME>/` renders the shell (Phase 5 phase check, decision 53).
  - [x] Sign-in screens as in Login and Login-Mobile; the second step as in Login-MFA (TOTP, recovery code with remaining count, trust checkbox) and Login-Key (WebAuthn through the standard JSON options endpoints, with `@simplewebauthn/browser` or the native `PublicKeyCredential.parse*OptionsFromJSON`; decision 30).
  - [x] Factor setup screen for TOTP (QR code rendered server-side as SVG) and security key, used by the forced admin setup.
  - [x] Account › Security lists and removes security keys by name, sets up or resets TOTP, regenerates recovery codes (shown once) and revokes trusted devices.
  - [ ] Realm switcher in the app shell posts the switch and shows the active realm; a 403 shows an error without changing realm.
  - [ ] Realm admin as in Admin-Graphs: list, create and rename realms; set the own default realm.
  - [ ] End-to-end check on the phone: install the PWA, sign in with password and security key, under 15 seconds (manual).
- **Files:** `Makefile`, `CLAUDE.md`, `docs/operations/setup.md`, `resources/views/auth/`, `resources/views/account/`, `resources/views/realms/`, `resources/ts/`, `resources/scss/`, `app/Http/Controllers/`, `routes/web.php`, `tests/Feature/`

### Phase 7: Encrypted backups and restore
- **Goal:** Nightly encrypted dumps of PostgreSQL and Neo4j and a tested restore command.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** Phase 1, 2
- **PRD criteria:** 14
- **Specs:**
  - [x] Encryption round-trips a stream with `BACKUP_KEY`; decrypting with another key or a truncated file fails and yields no output.
  - [x] `ithildin:backup` writes `{timestamp}-postgres.dump.enc` and `{timestamp}-neo4j.cypher.enc` to the backups disk; when Neo4j is unreachable it fails and leaves no partial file.
  - [x] The backup is scheduled nightly at 03:00 and old backups beyond the retention in `config/ithildin.php` are removed.
  - [x] `ithildin:restore {timestamp}` restores both into empty databases; it refuses non-empty targets unless `--force`; a round-trip test (seed, backup, wipe, restore) yields the same row and node counts against the test databases.
  - [x] `Makefile` targets `backup` and `restore` (`TS=`), listed in `CLAUDE.md`.
  - [x] `docs/operations/backup-restore.md` documents key handling, the restore procedure and the restore drill log; the drill is executed once on the dev stack (manual).
  - [ ] `ithildin:restore` treats a Neo4j graph with no nodes but leftover user constraints or non-lookup indexes as not empty (the same schema set `--force` drops) and refuses it before PostgreSQL is touched; the round-trip and `--force` tests stay green; the backup-restore runbook drops the leftover-constraint example (decision 52).
- **Files:** `app/Backups/`, `app/Console/Commands/BackupCommand.php`, `app/Console/Commands/RestoreCommand.php`, `routes/console.php`, `config/ithildin.php`, `config/filesystems.php`, `tests/Feature/Backups/`, `docs/operations/backup-restore.md`, `Makefile`, `CLAUDE.md`

## Parallelization

**Strategy:** Parallel waves
**Execution method:** Subagents
**Ralph mode:** true

Phases 1 to 4 were built in order: realms and users before sign-in, the server-side flow before its screens. The remaining work runs in two waves: wave 1 is Phase 5 (needs only the stack) beside Phase 7 (needs the stack and the data model); wave 2 is Phase 6, which puts the screens on phases 2 to 5. Phases 5 and 7 share no files, contracts or migrations: Phase 7 owns the `Makefile` and `CLAUDE.md` in wave 1, and the asset-build targets for Phase 5 moved to the start of Phase 6. Each lane uses its own PostgreSQL database (`make test-lane`); `neo4j-test` stays shared, which is safe because Phase 5 does not touch Neo4j while Phase 7's round-trip test wipes and restores it.

## Review

**Review strategy:** per-phase

Security-sensitive work (sign-in, factors, backups) and a foundation every later plan builds on: mistakes compound, so every phase gets `/code-review`.

## Out of Scope

- Notes, embeddings and querying (PRD-002); inviting users, roles and the permission filter (PRD-003); linking realms (PRD-006); provider records (PRD-002, PRD-007).
- VPS deployment and VPN; email delivery.
- Offline note capture (PRD-002); the service worker here only caches the shell.

## Open Questions

- Lockout period: proposed 5 minutes, set in `config/ithildin.php`.
- Retention: proposed 14 nightly backups.

## Decisions during execution

| # | Phase | Question | Decision | Why; rejected alternative | Class | By | ADR |
|---|-------|----------|----------|---------------------------|-------|----|-----|
| 1 | 1 | How does the test run prove it cannot reach development data? | The `test` service uses its own PostgreSQL role `ithildin_test` (owner of `ithildin_test`, `CONNECT` on the development database revoked from `PUBLIC`) and its own `test` network with `neo4j-test` and `redis-test`; only `postgres` joins both networks. | Makes "cannot reach" true by construction instead of by configuration; rejected: same DB user with only a different database name, which can still connect to the development database. | detail | Session | |
| 2 | 1 | Where do the important commands live? | A root `Makefile` holds every important command and is kept current; CLAUDE.md and `docs/operations/` refer to `make` targets. | Requested by the user during the run; rejected: raw `docker compose` commands in the docs only. | detail | User | |
| 3 | 1 | How is `.env` filled with secrets? | `bin/init-env.sh` (`make init-env`) writes `.env` from `.env.example` with fresh secrets and refuses to overwrite without `--force`; `.env.example` keeps empty placeholders. | Secrets never pass through the assistant or the repository; rejected: hand-editing only. | detail | Session | |
| 4 | 2 | Which users columns does sign-in by username need? | `users` drops `name`, `email`, `email_verified_at` and the `password_reset_tokens` table (no registration, no e-mail flow); adds `username`, `is_global_admin`, `totp_secret` (encrypted text), `totp_confirmed_at`, `totp_last_used_step`. `active_realm_id` is added in the realms migration so its foreign key can exist. | Create-admin asks only username and password, so a required unique e-mail cannot exist; rejected: keeping a nullable e-mail. | detail | Builder | |
| 5 | 2 | Which role values does `realm_memberships.role` hold? | A plain string column; values `reader_own`, `reader_all`, `contributor`, `realm_admin` from the briefing's roles table, enforced by a PHP enum in a later spec. | Avoids a database check constraint that every new role would need a migration for. | detail | Builder | |
| 6 | 2 | Which tables does the global allowlist hold, and where does the check live? | `config/ithildin.php` `global_tables` lists the tables that exist now (`users`, `realms`, `sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `migrations`); `App\Realms\RealmColumnAudit` inspects the live schema. `realm_memberships` carries `realm_id` and passes without listing. WebAuthn, recovery-code and trusted-device tables are added to the list by the phase that creates them. | Avoids listing tables whose names are not yet fixed. | detail | Builder | |
| 7 | 2 | Where do realm creation and renaming live, and how is authorization expressed? | `App\Realms\RealmManager` with `create` and `rename`; a non-global-admin actor gets an `AuthorizationException`, a blank or duplicate name a `ValidationException`. `Realm`, `RealmMembership` and the `RealmRole` enum (decision 5) are added now because the spec needs them. | Keeps authorization in the domain class until routes exist in Phase 6; rejected: a policy with no caller yet. | detail | Builder | |
| 8 | 2 | Where do membership creation and default switching live? | `App\Realms\MembershipManager` with `add` (first membership becomes the default) and `setDefault` (one transaction, unsets the previous default, `ModelNotFoundException` without membership); `RealmManager::create` delegates to it. | One path for every membership (DRY); rejected: logic in a model observer. | detail | Builder | |
| 9 | 2 | Where does the "may this user be in this realm" rule live, and who switches? | `App\Realms\RealmAccess::allows` (global admin or membership) is the one rule; `App\Realms\ActiveRealmSwitcher::switch` uses it, throws `AuthorizationException` and persists `active_realm_id`. The next spec's active-realm resolution reuses `RealmAccess`. | One place for the rule (DRY); rejected: duplicating the check in the resolver. | detail | Builder | |
| 10 | 2 | Where does active-realm resolution live, and what does it return without any realm? | `App\Realms\ActiveRealmResolver::resolve(User): ?Realm` returns the active realm when `RealmAccess` still allows it, otherwise the default membership's realm, otherwise `null` (user without membership, also a global admin without active or default realm). It only reads and never rewrites `active_realm_id`; a deleted realm is nulled by the foreign key and falls back the same way. | Keeps resolution side-effect free; rejected: persisting the fallback or throwing for users without a realm. | detail | Builder | |
| 11 | 2 | How does create-admin validate and report? | Laravel `Validator` (username required, unique, max 255; password min 12, confirmed); errors are printed and the command exits `FAILURE`; the password is never echoed; `make create-admin` (`FORCE=1`) wraps it. | Reuses framework validation; rejected: re-prompting loops. | detail | Builder | |
| 12 | 3 | How is "no registration" enforced, and what happens to the password reset broker? | No registration route is defined, so the framework's 404 already holds; `tests/Feature/Auth/RegistrationTest.php` is a regression guard (verified to fail when a `/register` route is added). `config/auth.php` drops `defaults.passwords` and the `passwords` broker, which pointed at the dropped `password_reset_tokens` table (decision 4). | No code to write, only a guard; flagged by the Phase 2 review; rejected: keeping a broker for a table that does not exist. | detail | Builder | |
| 13 | 3 | How are the password step, the dummy hash and failed-attempt counting structured? | `GET /login` (named `login`) and `POST /login` under `guest` in `App\Http\Controllers\Auth\LoginController`; `App\Security\PasswordVerifier::verify` returns the user or `null` and checks unknown usernames against a dummy hash of a random secret, cached forever and remade when `Hash::needsRehash` says the hashing settings changed. Every mismatch throws one `ValidationException` on `username` with `auth.failed`. `App\Security\LoginThrottle` counts failures with Laravel's `RateLimiter` under separate keys `login:ip:{ip}` and `login:username:{lower(trim(username))}` in a 60-second window (`DECAY_SECONDS`), so spec 3 adds the lockout on top. Validation errors (empty fields) and correct passwords are not counted; a correct password logs in and redirects to `/` until specs 4 and 5 replace that. The view `auth/login` is unstyled until Phase 6. | Dummy hash follows the configured cost, so timing matches a real check; rejected: a hard-coded bcrypt hash (wrong cost when `BCRYPT_ROUNDS` differs) and `Hash::make` per request (twice the work of a real check). Case-insensitive username key blocks bypassing the per-username count with letter case. | detail | Builder | |
| 14 | 3 | How is the lockout stored, checked and reported? | `config/ithildin.php` `login_lockout_seconds` = 300. When `LoginThrottle::recordFailure` takes the IP or username counter to `MAX_FAILURES` (5), it sets a separate lockout key (`login-lockout:{counter key}`, a prefix no username can reach) that expires after the lockout period, so the lockout outlasts the 60-second counting window. `LoginController` checks `LoginThrottle::isLockedOut` after input validation and before `PasswordVerifier`, so a correct password is rejected too; the rejection is a `ValidationException` on `username` with `auth.throttle` and the remaining seconds. Rejected attempts during lockout are not counted and do not extend it. Counters are not cleared after a successful login (behaviour unchanged from spec 2). | The lockout key keeps the period independent of the counting window; rejected: relying on `RateLimiter::tooManyAttempts`, whose lock ends with the 60-second window. | detail | Builder | |
| 15 | 3 | Where do the factor check and the pending second step live, and what does `/login/verify` do for now? | `App\Security\SecondFactors::hasConfirmed(User)` is the one place that decides whether a second step is needed (confirmed TOTP only; Phase 4 adds security keys there). `App\Security\PendingSecondStep` stores `login.pending` = `user_id` + `expires_at` (Unix timestamp, `LIFETIME_MINUTES` = 10) in the session; `user()` returns the user or `null` and removes an expired entry; the step is valid up to and including the expiry second. `LoginController` regenerates the session after a correct password, then starts the pending step and redirects to `GET /login/verify` (named `login.verify`, under `guest`, `App\Http\Controllers\Auth\SecondStepController`) for a user with a confirmed factor, otherwise logs in as before until spec 5. `/login/verify` shows the unstyled `auth/verify` view, or redirects to `login` without an unexpired pending step. | Single factor check keeps Phase 4's extension in one place (DRY); session regeneration after the password step blocks session fixation; rejected: a lifetime config key (the plan fixes 10 minutes) and putting the check on the `User` model (factor rules belong to `app/Security`). | detail | Builder | |
| 16 | 3 | What does the direct login guarantee, and how is a leftover pending second step removed? | Without a confirmed factor `LoginController` calls the new `PendingSecondStep::clear()` (also used for an expired entry) before `Auth::login`, so a pending second step from an earlier password step in the same session cannot survive, and redirects with `redirect()->intended('/')`. The session is renewed by the explicit `regenerate()` and again by `Auth::login`; the test checks the session id changes. Global admins still take this path until spec 6. | One method owns removing the pending step, which logout (spec 7) can reuse; rejected: leaving the stale entry, which a later second step could complete for another user. | detail | Builder | |
| 17 | 3 | How is the forced factor setup stored and enforced, and how does it end? | `PendingSecondStep::start(User, bool $setupRequired = false)` stores a `setup_required` flag next to `user_id` and `expires_at`; `setupRequired()` reads it (false without an unexpired entry). After a correct password `LoginController` checks a confirmed factor first, then `is_global_admin`: an admin without a factor gets a pending step with the flag and a redirect to `GET /login/setup` (named `login.setup`, under `guest`, `App\Http\Controllers\Auth\FactorSetupController`, unstyled `auth/setup` view, redirects to `login` without an unexpired pending step). `App\Http\Middleware\RedirectPendingSignIn` wraps every route in `routes/web.php` (a route group, because `bootstrap/app.php` is outside the phase's files; new web routes belong inside that group): while the flag is set and `SecondFactors::hasConfirmed` is false it redirects everything except `login.setup` to setup; otherwise, with a pending step, everything except `login`, `login.store` (the `POST /login` route got this name) and `login.verify` goes to the second step, which also covers the plan's edge case for app pages. Setup ends as soon as a factor is confirmed: the same pending step then counts as a normal second step. `/up` is outside the group. Logout (spec 7) must be added to both allow-lists. | Reuses the one pending-step entry and the one factor check (DRY); the middleware is the only place that chooses between setup and second step; rejected: a sibling session class (two entries to keep consistent) and logging the admin in with a flag (the plan says the password step never authenticates). | detail | Builder | |
| 18 | 3 | Should `RedirectPendingSignIn` stay a route-group middleware or be registered on the web group? | Register it with `$middleware->web(append: [RedirectPendingSignIn::class])` in `bootstrap/app.php` and remove the route-group wrapper from `routes/web.php`; the class and its allow-lists stay unchanged; a regression test defines an extra `web` route and asserts a pending-setup admin is redirected from it. Replaces only the placement in decision 17. | AC 11 ("can reach no other page") outranks the phase file list, and the gate must hold by construction as Phases 4 to 6 add routes; rejected: keeping the route group, where one route outside it silently bypasses the gate. | scope | Oracle | |
| 19 | 3 | How is logout routed and what does it end? | `POST /logout` (named `logout`, `App\Http\Controllers\Auth\LogoutController::destroy`) sits outside the `guest` group and carries no `auth` middleware, so both an authenticated user and a visitor in a pending second step or forced setup can reach it; it logs out the `web` guard, calls `PendingSecondStep::clear()`, invalidates the session, regenerates the CSRF token and redirects to `login`. `logout` is in both allow-lists of `RedirectPendingSignIn`, as decision 17 required. | Logout is the only way out of a pending step before expiry, so it must not be gated by guest or auth; rejected: `auth` middleware (a pending visitor is a guest and could not leave) and a redirect to `/` (it would bounce through the gate for no reason). | detail | Builder | |
| 20 | 4 | Where do TOTP setup, confirmation and reset live, and how is the code checked? | `App\Security\TotpFactor` (`pragmarx/google2fa`, ADR-002): `setUp(User)` stores a new 32-character base32 secret (encrypted cast) and nulls `totp_confirmed_at` and `totp_last_used_step`, so a reset is the same call and needs a new confirmation; `confirm(User, code)` strips whitespace, requires six digits and a secret, checks with `verifyKeyNewer` (default window of 1 step) after `totp_last_used_step ?? 0`, then sets `totp_confirmed_at` and stores the accepted step, so the confirmation code cannot be reused as a second step; `unconfirmedSecret` and `provisioningUri` (otpauth link, issuer `app.name`, holder = username) feed the setup screens. `totp_secret` is added to the `User` hidden attributes and `totp_last_used_step` gets an integer cast. Spec 4.2 can reuse the step check; spec 4.5's last-factor rule belongs in `setUp` when it resets a confirmed secret. | One class for every TOTP state change (DRY); forgetting the step on reset lets a new secret be confirmed within the step of the last old code; rejected: keeping the old secret valid until the new one is confirmed (needs a second secret column). | detail | Builder | |
| 21 | 4 | Which endpoints set up TOTP, and what does confirming in forced setup do? | Account › Security under `auth`: `GET /account/security/totp` (`account.totp.show`), `POST /account/security/totp` (`account.totp.store`, set up or reset), `POST /account/security/totp/confirm` (`account.totp.confirm`), in `App\Http\Controllers\Account\TotpController`. Forced setup under `guest`: `POST /login/setup/totp` (`login.setup.totp`) and `POST /login/setup/totp/confirm` (`login.setup.totp.confirm`) in `App\Http\Controllers\Auth\TotpSetupController`, both added to the setup allow-list of `RedirectPendingSignIn`; they act only while the pending step requires setup and no factor is confirmed (otherwise redirect to `login`). A valid code there clears the pending step, regenerates the session and logs the admin in (`intended('/')`). An invalid code is a `ValidationException` on `code`. `/login/setup` now shows the unconfirmed secret; both screens share the unstyled partial `account/partials/totp-setup` until Phase 6. | The confirmed code proves the new factor right after the password step, so a second step would ask for the same proof twice; rejected: JSON endpoints (the forced setup is a browser form flow) and returning to `/login/verify` after confirming. | detail | Builder | |
| 22 | 4 | Which route handles the TOTP second step? | `POST /login/verify/totp` (`login.verify.totp`, `TotpVerificationController::store`), in the second-step allow-list of `RedirectPendingSignIn`. | Recovery codes (4.3) and WebAuthn (4.4) get their own sub-routes; rejected: one `POST /login/verify` that branches on input. | detail | Builder | |
| 23 | 4 | How are TOTP codes checked and replay prevented? | `TotpFactor::verify` requires a confirmed secret and shares the private `acceptableStep` check with `confirm`; both store the accepted step through the conditional `claimStep` update (`WHERE totp_last_used_step IS NULL OR < step`), so a time step is accepted at most once, also under concurrent requests. | Rejected: `forceFill()->save()`, which lets two parallel requests replay one code. | detail | Builder | |
| 24 | 4 | Where is completing the sign-in implemented? | `App\Security\SignInCompletion::complete(User)` (clear pending step, regenerate session, `Auth::login`) is used by the password step, forced setup and TOTP verification; recovery codes, WebAuthn and trusted devices reuse it. | DRY; rejected: a copy per controller. | detail | Builder | |
| 25 | 4 | Are failed second-step attempts throttled? | Yes: `TotpVerificationController::store` checks `LoginThrottle::isLockedOut(username, ip)` before `TotpFactor::verify` (`auth.throttle` on `code`, valid codes rejected during lockout and not counted) and calls `recordFailure` on an invalid, reused or older code. Shared counter and lockout with the password step; the pending step is kept; counters are not cleared on success (decision 14). Recovery codes (4.3) and WebAuthn assertions (4.4) use the same check-then-record pattern. | Without it anyone with the password can brute-force the code (AC 7); rejected: no throttle, and clearing the pending step after N failures (a second policy the shared lockout already covers). | scope | Oracle | |
| 26 | 4 | Where does the lockout check that decision 25 adds to the second step live? | `LoginThrottle::ensureNotLockedOut(username, ip, field)` throws the `auth.throttle` `ValidationException` on the given field; the password step (`username`) and TOTP verification (`code`) call it, and recovery codes (4.3) and WebAuthn (4.4) reuse it before `recordFailure`. | DRY; rejected: a private copy per controller. | detail | Builder | |
| 27 | 4 | How are recovery codes stored, formatted and checked? | Table `recovery_codes` (`user_id` foreign key with cascade delete, `code_hash`, timestamps; added to `global_tables`, like decision 6 foresaw) and model `App\Models\RecoveryCode`. `App\Security\RecoveryCodes`: `generate(User)` makes `COUNT` (10) distinct codes of 10 characters from lower case letters and digits without `0 o 1 l i` (about 49 bits), replaces all of the user's rows in one transaction and returns them once as `xxxxx-xxxxx`; `use(User, code)` lower-cases and strips whitespace and hyphens, checks the user's rows with `Hash::check` and deletes the matched row with a conditional delete, so a code works once also under concurrent requests; `remaining(User)` counts the rows. A used code is deleted rather than marked. | Framework password hashing (bcrypt at the configured cost) keeps a database leak from yielding codes and needs no new key; at most 10 checks per attempt, and attempts are throttled. Rejected: HMAC-SHA256 with `APP_KEY` (fast lookup, but codes break on key rotation) and encrypted plain text as Fortify does (not "stored hashed", AC 9). Hyphen stripping goes beyond the spec's case and whitespace, so the code can be typed without its display hyphen. | detail | Builder | |
| 28 | 4 | Which route handles the recovery code second step, and how is it throttled? | `POST /login/verify/recovery-code` (`login.verify.recovery-code`, `App\Http\Controllers\Auth\RecoveryCodeVerificationController::store`, field `recovery_code`), in the second-step allow-list of `RedirectPendingSignIn`; `LoginThrottle::ensureNotLockedOut` before `RecoveryCodes::use` and `recordFailure` on an unknown or used code (decisions 25 and 26), so a lockout also keeps a valid code unused; success goes through `SignInCompletion`. `GET /login/verify` passes `remainingRecoveryCodes` to the unstyled `auth/verify` view, which gains a second form. | Same pattern as TOTP (decision 22); rejected: one endpoint branching on input. | detail | Builder | |
| 29 | 4 | Where are recovery codes generated and shown once? | Account › Security under `auth`: `GET /account/security/recovery-codes` (`account.recovery-codes.show`, remaining count) and `POST /account/security/recovery-codes` (`account.recovery-codes.store`, generate or regenerate) in `App\Http\Controllers\Account\RecoveryCodeController`. The POST response renders the codes directly with `Cache-Control: no-store` instead of redirecting with flashed data, so plain codes never reach the session store; the unstyled view `account/recovery-codes` serves both. Password re-confirmation stays with BL-005. | Rejected: flash and redirect (codes would sit in the session store) and a JSON endpoint. | detail | Builder | |
| 30 | 4 | ADR-002 chose `laragear/webauthn`, which is now abandoned; which WebAuthn server library does spec 4.4 use? | `web-auth/webauthn-lib` ^5.3 behind an own `App\Security\WebAuthnFactor` (TotpFactor/RecoveryCodes pattern); no laragear. (1) Migration `webauthn_credentials` (`id`, `user_id` FK cascade, `name`, unique base64url `credential_id`, serialized credential source JSON, `sign_count`, `transports`, `aaguid`, `last_used_at`, timestamps), added to `global_tables`, model `WebAuthnCredential`. (2) `config/webauthn.php`: RP id and origin from the `APP_URL` host, RP name `app.name`, timeout, attestation `none`, user verification `preferred`. (3) Session challenges, single-use (pulled on verify), with expiry; the assertion challenge is bound to the `PendingSecondStep` user. (4) Registration options and verification under Account › Security (`auth`, `account.webauthn.*`), validated with the attestation validator from `CeremonyStepManagerFactory`, stored with the user-supplied name. (5) Second step `login.verify.webauthn.options` and `POST /login/verify/webauthn` (`login.verify.webauthn`), both on the `RedirectPendingSignIn` allow-list; `allowCredentials` only the pending user's credentials; look up by `credential_id` AND pending `user_id` before any crypto, so removed or foreign credentials are rejected; assertion validator; sign count saved with a conditional update; `LoginThrottle::ensureNotLockedOut` before and `recordFailure` on any rejection (decisions 25, 26); success via `SignInCompletion::complete` (24). (6) `SecondFactors::hasConfirmed` counts a registered credential (15). (7) Standard WebAuthn JSON options, so Phase 6 picks `@simplewebauthn/browser` or native `PublicKeyCredential.parse*OptionsFromJSON` instead of `@laragear/webpass`. (8) Tests without mocking own classes: a helper makes a P-256 key and builds real `none` attestation and signed assertion payloads; cases: happy path, removed credential, other user's credential, wrong or reused challenge, wrong origin, lockout. | No unmaintained security dependency in the sign-in path; ADR-002 already preferred an own flow with focused dependencies, and goal 1 asks for own code per layer while the library does the crypto and ceremony checks. Rejected: keep laragear (no more fixes); `laravel/passkeys` (pre-1.0, passwordless-first, fit as second step unproven, would be mostly overridden like Fortify). | deviation | Oracle | [ADR-005](../adrs/ADR-005-webauthn-on-web-auth-webauthn-lib.md) |
| 31 | 4 | Which endpoint shapes, ceremony parameters and storage details does spec 4.4 use within decision 30? | Every WebAuthn endpoint is `POST` (options create a session challenge, so they sit under CSRF too) and speaks JSON: `account.webauthn.options` (`/account/security/webauthn/options`), `account.webauthn.store` (`/account/security/webauthn`, `name` + `credential`, 201 with `id` and `name`), `account.webauthn.destroy` (`DELETE /account/security/webauthn/{credential}`, 204, 404 for another user's or an unknown id) in `Account\WebAuthnCredentialController`; `login.verify.webauthn.options` (`/login/verify/webauthn/options`) and `login.verify.webauthn` (`/login/verify/webauthn`, field `credential`) in `Auth\WebAuthnVerificationController` answer 401 with `{redirect: login}` without a pending step, 422 on `credential` on any rejection and `{redirect}` (intended URL) on success. `WebAuthnFactor` has `registrationOptions`, `register` (null on failure), `remove` (spec 4.5's last-factor rule belongs there), `assertionOptions` and `verify` (bool); malformed JSON is a rejection, not a 500. Challenges: 32 random bytes, stored with `user_id` and `expires_at` under `webauthn.registration` / `webauthn.assertion`, pulled on verify. User handle is the user id as a string; `excludeCredentials` lists the user's keys; `pubKeyCredParams` ES256 and RS256; resident key `discouraged` (second step, not passwordless). `config/webauthn.php` keys `relying_party.id`/`name`, `origin` (scheme, host and port of `APP_URL`), `timeout_seconds` (120, also the challenge lifetime), `attestation`, `user_verification`; no new env vars. The column holding the serialized `CredentialRecord` JSON is `credential_source`; `sign_count` is authoritative and copied into the record before each check. Tests use `tests/Support/FakeAuthenticator` (real P-256 key, CBOR `none` attestation, signed assertions). | Stays inside decision 30; JSON throughout because Phase 6 drives the ceremony from TypeScript; rejected: `GET` options (state change on a safe method) and redirects from the verify endpoints (a fetch call cannot follow them usefully). | detail | Builder | |
| 32 | 4 | How is the last-factor rule enforced for security keys and TOTP, and how is a refusal reported? | `SecondFactors::keepingOneForGlobalAdmin(User, field, Closure)` runs the change in a transaction that first locks the user's row (`lockForUpdate`), then checks with `hasConfirmed` before and after; when a global admin who had a confirmed factor would have none left it throws a `ValidationException` on the given field, which rolls the change back, and reloads the user model. `WebAuthnFactor::remove` (field `credential`, 422 on `account.webauthn.destroy`) and `TotpFactor::setUp` (field `totp`, redirect back with the error on `account.totp.store`) wrap their changes in it, as decisions 20 and 31 placed the rule. Forced setup is unaffected: an admin without a confirmed factor had none before. Recovery codes are not a factor in `hasConfirmed` (decision 15), so regenerating them is not guarded. | One rule for both factor types (DRY); the row lock serialises a concurrent key removal and TOTP reset that would otherwise each see the other factor and both succeed; throwing a `ValidationException` from the domain follows decision 7. Rejected: counting factors before the change in each caller (two copies of the rule, racy without a lock) and a 409 status (the other endpoints report refusals as 422 on a field). | detail | Builder | |
| 33 | 4 | How are trusted devices stored, set and checked? | Table `trusted_devices` (`user_id` FK cascade, unique `token_hash` (SHA-256 hex), `expires_at`, timestamps; added to `global_tables`, decision 6) and model `App\Models\TrustedDevice`. `App\Security\TrustedDevices`: `trust(User)` stores the hash of a 64-character random token with `expires_at` = now + `LIFETIME_DAYS` (30) and queues the cookie `trusted_device` (Laravel-encrypted, HttpOnly, 30-day lifetime, path, domain, `secure` and SameSite from the session config); `isTrusted(User, Request)` accepts the cookie only for a row of that user with `expires_at` after now. `SignInCompletion::complete(User, bool $trustDevice = false)` calls `trust` after logging in; the TOTP, recovery code and WebAuthn second steps pass the optional boolean `trust_device` input (WebAuthn in its JSON body). `LoginController` skips the second step only when the user has a confirmed factor and `isTrusted` holds, so a forced admin setup is never skipped. One cookie per device: trusting it for another user replaces the cookie, the older row stays until it expires or is revoked (spec 4.7). | A 256-bit random token needs no slow hash, and SHA-256 allows a direct indexed lookup; the user filter blocks another user's cookie; rejected: bcrypt (recovery-code style, needs a selector column for lookup) and a token per user in one cookie (more state for a single-user v1). | detail | Builder | |
| 34 | 4 | Which endpoint revokes trusted devices, and what does it delete? | `TrustedDevices::revokeAll(User)` deletes every `trusted_devices` row of the user and no other user's rows; `DELETE /account/security/trusted-devices` (`account.trusted-devices.destroy`, `App\Http\Controllers\Account\TrustedDeviceController::destroy`, under `auth`) calls it and redirects back with status `trusted-devices-revoked`, like the other Account › Security form endpoints (decisions 21, 29). The cookie on the current device is left in place: without its row it no longer skips the second step. The shared test helpers `userWithTotp` and `trustedDeviceToken` moved to `tests/Pest.php`. | One method owns the delete; a form endpoint fits the Phase 6 Account › Security screen; rejected: revoking single devices (the spec and PRD AC 10 revoke all) and also forgetting the current cookie (no effect on the check, extra state). | detail | Builder | |
| 35 | 5 | How does the suite pass without `public/build`? | `Tests\TestCase::setUp()` calls `withoutVite()` for every feature test. | One place covers every view that renders `@vite`; rejected: per-test `withoutVite()` calls, which each new screen test would have to remember. | detail | Builder | |
| 36 | 5 | How is the manifest served with the right content type? | A Laravel route serves the manifest as `application/manifest+json` instead of a static `public/manifest.webmanifest`. | Caddy's static file server did not reliably send that content type, and a route is testable; rejected: a static file. | detail | Builder | |
| 37 | 5 | How does the service worker stay at a stable root URL while Vite hashes assets? | A controller serves `public/build/sw.js` at `/sw.js` with `Service-Worker-Allowed: /`, `no-cache` and a build id (md5 of the Vite manifest) injected, so the worker bytes change per build. | Root scope with hashed precache entries; rejected: a hand-written `public/sw.js` that goes stale. | detail | Builder | |
| 38 | 5 | Which frontend toolchain stays? | Tailwind, `@tailwindcss/vite`, bunny fonts, `resources/css` and `resources/js` are removed; `sass` and `typescript` are added. | The design system is SCSS on the Ithildin tokens; rejected: keeping the Laravel skeleton defaults. | detail | Builder | |
| 39 | 5 | What renders at `/` and offline? | `/` renders `home` on `layouts.app` (`welcome.blade.php` deleted); `/offline` is a route the worker precaches. | The shell needs a home and an offline page; rejected: keeping the skeleton welcome page. | detail | Builder | |
| 40 | 5 | How does the navigation show sections that do not exist yet? | Review, Ask and Import render as disabled spans until their routes exist. | No dead links; rejected: hiding them, which hides the shape of the app. | detail | Builder | |
| 41 | 5 | How does Node get into the build? | Node 22 is copied into the app image (`docker/app/Dockerfile`), with `make npm` and `make assets`; the image needs `make build` after the merge. The lane added those `Makefile` targets although Phase 7 owns the `Makefile` in wave 1; Phase 6 spec 1 now only documents them. | One image builds PHP and assets; rejected: a separate node service. | detail | Builder | |
| 42 | 5 | How are the design tokens reused? | The token variables are copied into `resources/scss/_tokens.scss` with px converted to rem, and the fonts into `resources/fonts`, instead of importing `docs/design/theme.css`. | That file uses px and relative font paths, which conflict with the rem-only rule; rejected: importing it directly. The copy is kept in sync by hand. | detail | Builder | |
| 43 | 5 | Do the auth views use the shell? | Not yet: the Phase 3 and 4 views keep their bare HTML; Phase 6 makes them extend `layouts.app`. | Phase 6 owns the designed screens; rejected: restyling them in Phase 5. | detail | Builder | |
| 44 | 7 | A fresh `backups` named volume is root-owned, so `ithildin:backup` cannot write to it as uid 1000; may Phase 7 change `docker/app/Dockerfile` (outside its Files)? | Yes: `install -d -o ${UID} -g ${GID} /backups` joins the existing `RUN groupadd ... && chown` step before `USER ithildin`; nothing else in the Dockerfile changes. Existing installs get a one-time, non-destructive `docker compose run --rm --user root app chown 1000:1000 /backups`, documented in `docs/operations/backup-restore.md` and used on the dev stack before the drill. Phase 7 also corrects `docs/operations/setup.md`: the Backups tests wipe the shared `neo4j-test`, so Neo4j-touching tests must not run in parallel lanes. | Same pattern as `/config/caddy` and `/data/caddy`, and Docker seeds a new volume with the image directory's ownership, so the nightly job works on fresh installs; rejected: a root init container in compose (extra service and root execution), a runbook-only chown (fresh installs broken) and `docker volume rm` (irreversible if it ever holds backups). | scope | Oracle | |
| 45 | 7 | Which Neo4j export format does the backup use? | APOC `apoc.export.cypher.all(null, {stream: true, format: 'plain'})` with default UNWIND batching, replayed statement by statement on restore. | Handles nodes without unique ids via the UNIQUE IMPORT LABEL and fits ADR-003; verified against `neo4j-test`; rejected: a hand-written exporter. | detail | Builder | |
| 46 | 7 | Which PostgreSQL dump format? | `pg_dump` custom format with `--no-owner`; restore with `pg_restore --no-owner --exit-on-error`. | Portable across roles and fails loudly; rejected: plain SQL dumps. | detail | Builder | |
| 47 | 7 | What does `ithildin:restore --force` clear first? | PostgreSQL: `Schema::dropAllTables()`; Neo4j: delete all nodes, drop constraints and non-lookup indexes; then restore. | The result equals the backup; rejected: restoring on top of existing data. | detail | Builder | |
| 48 | 7 | In which order does restore work? | Both files are decrypted before any database is touched. | A wrong key or damaged file changes nothing; rejected: decrypting per database. | detail | Builder | |
| 49 | 7 | How is retention judged? | By the timestamp in the file name, only for files matching the backup name pattern; `BACKUP_RETENTION_DAYS` defaults to 14; pruning runs only after a successful backup. | Independent of file mtime and leaves other files alone; rejected: mtime-based pruning. | detail | Builder | |
| 50 | 7 | Which disk and config keys? | Filesystem disk `backups` (root `BACKUP_PATH`, default the backups volume mount) and `config('ithildin.backups')` with `disk`, `key` and `retention_days`. | Follows the existing `config/ithildin.php`; rejected: hard-coded paths. | detail | Builder | |
| 51 | 7 | How do the backup tests isolate themselves? | A temp dir as the backups disk, and `migrate:fresh` around the round-trip tests instead of `RefreshDatabase`, because `pg_dump` needs committed data. They wipe the shared `neo4j-test` (see decision 44). | A transaction-wrapped test cannot be dumped; rejected: `RefreshDatabase` for these tests. | detail | Builder | |
| 52 | 7 | The wave review found that an empty Neo4j with leftover constraints or indexes passes the emptiness check, so PostgreSQL is restored and the Neo4j replay then fails, leaving a half state that only `--force` recovers. Stricter check or docs only? | `Neo4jGraph::isEmpty` is true only with no nodes, no `SHOW CONSTRAINTS` rows and no non-lookup indexes, sharing the queries `wipe()` uses; a test proves a node-less graph with a leftover constraint is refused while PostgreSQL stays empty; the runbook keeps the non-transactional note and `FORCE=1` recovery. | PRD 14 restores into empty databases and the export recreates the schema; checking up front follows decision 48; rejected: docs only (a cheaply preventable half state) and restoring Neo4j first (moves the half state). | detail | Oracle | |
| 53 | 5 | The Phase 5 phase check asks to document the frontend build in setup.md and CLAUDE.md; append a Phase 5 fix spec as usual? | No: Phase 6 spec 1 already covers those docs and owns those files, so the check's specifics (placement in "4. Start", the sentence on what needs `public/build`, verification on a clean checkout) extend that spec instead. The check's manual items go to Finish. | One spec for one change, built next anyway; rejected: a duplicate Phase 5 spec touching the same files as Phase 6 spec 1. | detail | Session | |
| 54 | 6 | Which WebAuthn browser helper, and which layout do the sign-in screens use? | The native `PublicKeyCredential.parseRequestOptionsFromJSON` and `credential.toJSON()` in `resources/ts/auth/SecurityKeySignIn.ts`, no new dependency; the screens extend the new `layouts.guest` (split brand panel, as in Login and Login-Mobile) instead of `layouts.app`, which carries the signed-in navigation (departs from decision 43's wording). The TOTP field is one numeric input, and the recovery code form sits in a `<details>`, so the second step works without script; only the security key needs TypeScript. The designs' "Sign in with a passkey" and "Forgot password" are left out: decision 31 makes keys a second step only and there is no reset flow. `SecondStepController` passes `securityKeys` (id, name, created_at of the pending user's keys). | Native API is supported by current browsers and avoids a dependency; the guest layout matches the designs; rejected: `@simplewebauthn/browser` (extra dependency) and a passwordless button without an endpoint. | detail | Builder | |
| 55 | 6 | May spec 6.3 add a QR dependency for the server-side SVG, and guest routes so forced setup can register a security key? | Yes. `bacon/bacon-qr-code` (^3, SVG back end) behind `App\Security\QrCodeSvg::render()`, used by the shared `account/partials/totp-setup` partial with the `otpauth://` text fallback and no `style` attributes. New `Auth\WebAuthnSetupController` with `POST /login/setup/webauthn/options` (`login.setup.webauthn.options`) and `POST /login/setup/webauthn` (`login.setup.webauthn`) in the guest group, on `RedirectPendingSignIn::SETUP_ROUTES`, guarded by the same `userInSetup()` as `TotpSetupController`; decision 31's JSON shapes (401 `{redirect}` on a failed guard, 422 on a rejected credential), success calls `SignInCompletion::complete` and answers `{redirect}`; no `LoginThrottle` lockout; TypeScript reuses decision 54's native parsing. Tests: happy path, the three guard failures on both endpoints, a bad credential, other routes still blocked. | Spec 6.3 and PRD AC 11 put both factors on forced setup, and an admin without a factor cannot reach Account › Security; repeats decision 21's reviewed boundary; rejected: TOTP only on forced setup (drops half the spec) and a hand-written QR encoder (risky, no learning goal). | scope | Oracle | [ADR-006](../adrs/ADR-006-forced-setup-with-qr-svg-and-security-keys.md) |
| 56 | 6 | How are the setup screen's pieces structured? | `QrCodeSvg::render` returns the `<svg>` element without the XML declaration; the shared partial `account/partials/totp-setup` injects it, shows the QR in `.qr` with the secret as text fallback, and uses the guest form classes. `auth/setup` extends `layouts.guest` and adds the security key section (`data-security-key-setup`, name input, register button). TypeScript: abstract `SecurityKeyCeremony` (JSON post, support check, status line) shared by `SecurityKeySignIn` and the new `SecurityKeySetup`, which uses `parseCreationOptionsFromJSON`. | One place for the ceremony plumbing; rejected: copying the helpers into a second class. | detail | Builder | |
| 57 | 6 | How is Account › Security structured? | `GET /account/security` (`account.security.show`, `Account\SecurityController::show`, under `auth`) renders `account/security` on `layouts.app` with the user's keys (`User::webAuthnCredentials`), TOTP state, remaining recovery codes and a form `DELETE`ing trusted devices (decision 34). TOTP setup and recovery codes keep their pages (decisions 21, 29; codes still shown once, `no-store`), now on `layouts.app` with a back link. Keys are removed and added by TypeScript (`SecurityKeyRemoval`; `SecurityKeySetup` reloads the list when `data-reload-on-success` is set) against the existing JSON endpoints (decision 31); a refusal such as the last-factor rule shows the 422 message. `layouts.app` gains the `csrf-token` meta and the navigation a Security item. | Reuses the endpoints and ceremony plumbing as they are; rejected: a form for key removal (the endpoint answers 204 JSON) and a second page per factor. | detail | Builder | |

## Amendment Log

| Date | Phase | Change | Reason | ADR |
|------|-------|--------|--------|-----|
| 2026-12-04 | 5, 6, 7 | Strategy to parallel waves (5 beside 7, then 6); `Depends on` per phase; Phase 5 Files to `vite.config.js` plus `package-lock.json` and `docker/app/Dockerfile`; asset-build `Makefile` targets moved from Phase 5 to a new first spec of Phase 6; Phase 7 gets a `Makefile`/`CLAUDE.md` spec and owns those files in wave 1 | Phase 5 and 7 are independent; explicit file ownership keeps the overlap check truthful | |
