# ADR-007: Vitest with fake-indexeddb and jsdom for TypeScript unit tests

**Date:** 2026-12-04
**Status:** Accepted
**Tags:** stack
**Phase:** PLAN-002 Phase 3

## Context

Offline capture puts real logic in the browser: the IndexedDB capture queue, the exactly-once sync rules and the service worker's home page fallback. The project had no way to test TypeScript. The test runner has to work with the existing Vite and ESM setup, run without a browser, and exercise IndexedDB and the DOM.

## Decision

TypeScript unit tests run on Vitest (`vitest`) in a jsdom environment (`jsdom`), with `fake-indexeddb/auto` loaded in `tests/js/setup.ts`. Tests live in `tests/js/`, run with `npm run test`, and with `make test-js` inside the `test` Compose service. `tests/js` and `vitest.config.ts` are included in `tsconfig`, so `npm run build` typechecks them.

## Consequences

### Positive
- One toolchain with Vite: same transforms and ESM handling, no separate config for the test runner.
- The queue, sync and worker logic is covered without a real browser.

### Negative
- Three new dev dependencies to keep up to date.
- jsdom and fake-indexeddb only approximate a browser; the capture screen still needs a manual check in a real browser.
- Rejected: Jest, which needs extra transforms for Vite and ESM.
