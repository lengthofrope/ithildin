# ADR-004: Separate neo4j-test container for the test suite

**Date:** 2026-12-04
**Status:** Accepted
**Tags:** infra
**Phase:** PLAN-001 Phase 1

## Context

Tests that touch Neo4j must run against a throwaway database and never touch development data (PRD-001 criterion 15). Neo4j Community has one user database, so a second database in the development instance is impossible, and wiping the development database between tests is not acceptable.

## Decision

`compose.yaml` has a `test` profile with a `neo4j-test` container on tmpfs and a `test` service that runs Pest in the app image. PostgreSQL tests use database `ithildin_test` on the shared PostgreSQL server. The test command is `docker compose --profile test run --rm test`. A test asserts that the run cannot reach the development database name or the `neo4j` host.

## PRD Reference

PRD-001 criterion 15.

## Consequences

### Positive
- Development data is physically out of reach of the suite.
- tmpfs keeps the test graph fast and disposable.

### Negative
- An extra Neo4j container uses memory while tests run.

### Code/Data Changes
- `phpunit.xml` and the `test` service point to `ithildin_test` and `neo4j-test`.

### Migration / Operational Impact
- None.
