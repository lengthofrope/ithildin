# Architecture Decision Records

This directory contains ADRs for the project. Each ADR captures a significant architectural decision.

## Index

| # | Tag | Title | Phase | Status | Date |
|---|-----|-------|-------|--------|------|
| [ADR-001](ADR-001-frankenphp-with-mkcert.md) | infra | FrankenPHP with mkcert certificates for HTTPS on the LAN | PLAN-001 Phase 1 | Accepted | 2026-12-04 |
| [ADR-002](ADR-002-own-sign-in-flow-with-google2fa-and-webauthn.md) | auth | Own sign-in flow with google2fa and laragear/webauthn | PLAN-001 Phases 3 and 4 | Accepted (WebAuthn part superseded by ADR-005) | 2026-12-04 |
| [ADR-003](ADR-003-apoc-streamed-export-for-neo4j-backups.md) | data | APOC streamed Cypher export for Neo4j backups | PLAN-001 Phase 7 | Accepted | 2026-12-04 |
| [ADR-004](ADR-004-separate-neo4j-test-container.md) | infra | Separate neo4j-test container for the test suite | PLAN-001 Phase 1 | Accepted | 2026-12-04 |
| [ADR-005](ADR-005-webauthn-on-web-auth-webauthn-lib.md) | auth | WebAuthn on web-auth/webauthn-lib with an own wrapper | PLAN-001 Phase 4 | Accepted | 2026-12-04 |
| [ADR-006](ADR-006-forced-setup-with-qr-svg-and-security-keys.md) | auth | Forced factor setup with a server-side QR SVG and security keys | PLAN-001 Phase 6 | Accepted | 2026-12-04 |
| [ADR-007](ADR-007-vitest-with-fake-indexeddb-and-jsdom.md) | stack | Vitest with fake-indexeddb and jsdom for TypeScript unit tests | PLAN-002 Phase 3 | Accepted | 2026-12-04 |
| [ADR-008](ADR-008-rebuild-notes-by-re-embedding-then-pruning.md) | data | Rebuild the note graph by re-embedding first, then pruning | PLAN-002 Phase 4 | Accepted | 2026-12-04 |
| [ADR-009](ADR-009-exact-cosine-search-instead-of-a-vector-index.md) | data | Exact cosine search over permitted chunks instead of a vector index | PLAN-002 Phase 5 | Accepted | 2026-12-04 |
| [ADR-010](ADR-010-context-budget-for-rag-answers.md) | perf | A context budget for RAG answers | PLAN-002 Phase 5 | Accepted | 2026-12-04 |
| [ADR-011](ADR-011-invitation-events-without-a-subject-user.md) | data | Invitation events without a subject user | PLAN-003 Phase 6 | Accepted | 2026-12-05 |
| [ADR-012](ADR-012-read-only-cypher-console-instead-of-a-read-only-browser-user.md) | security | Read-only Cypher console instead of a read-only Browser user | PLAN-004 Phase 2 | Accepted (mechanism superseded by ADR-013) | 2026-12-05 |
| [ADR-013](ADR-013-read-only-cypher-by-plan-gate-and-rollback.md) | security | Read-only Cypher by a plan gate and a rolled-back transaction | PLAN-004 Phase 2 | Accepted | 2026-12-05 |
| [ADR-014](ADR-014-create-only-node-writes-for-picked-candidates.md) | data | Create-only node writes for picked import candidates | PLAN-004 Phase 11 | Accepted | 2026-12-05 |
| [ADR-015](ADR-015-approved-ontology-types-in-a-version-controlled-additions-file.md) | data | Approved ontology types in a version-controlled additions file | PLAN-005 Phase 5 | Proposed | 2026-12-05 |
| [ADR-016](ADR-016-dedicated-queue-connection-and-worker-for-extraction.md) | stack | Dedicated queue connection and worker for extraction | PLAN-005 Phase 2 | Accepted | 2026-12-05 |
| [ADR-017](ADR-017-re-extraction-skips-notes-with-open-work.md) | data | Re-extraction skips notes with open extraction work | PLAN-005 Phase 7 | Accepted | 2026-12-05 |
| [ADR-018](ADR-018-edge-ids-and-graph-amendments.md) | data | Edge ids and graph amendments | PLAN-006 Phase 1 | Accepted | 2026-12-05 |
| [ADR-019](ADR-019-exact-cosine-name-candidates.md) | perf | Exact-cosine name candidates without a vector index | PLAN-006 Phase 7 | Accepted | 2026-12-05 |
| [ADR-020](ADR-020-cross-realm-same-as-edges-outside-the-generic-filter.md) | security | Cross-realm SAME_AS edges outside the generic filter | PLAN-006 Phase 10 | Accepted | 2026-12-05 |
| [ADR-021](ADR-021-driver-role-interfaces-and-own-tool-call-format.md) | api | Driver role interfaces and an own tool-call message format | PLAN-008 Phase 1 | Accepted | 2026-12-05 |
| [ADR-022](ADR-022-hybrid-note-search-with-postgres-fulltext-and-rrf.md) | data | Hybrid note search with a PostgreSQL fulltext expression index and RRF | PLAN-008 Phase 6 | Accepted | 2026-12-05 |
| [ADR-023](ADR-023-own-agent-loop-with-answer-tool-and-fallback.md) | api | Own agent loop with a terminal answer tool and a fixed fallback | PLAN-008 Phase 7 | Accepted | 2026-12-05 |
| [ADR-024](ADR-024-embedding-switch-with-chunks-per-model.md) | data | Embedding switch with coexisting chunks per model | PLAN-008 Phase 10 | Accepted | 2026-12-05 |
| [ADR-025](ADR-025-record-labels-as-organizations-with-released.md) | data | Record labels as Organization with external ids and RELEASED | PLAN-009 Phase 1 | Accepted | 2026-12-05 |
| [ADR-026](ADR-026-enrichment-edges-visible-through-the-enriched-entity.md) | security | Enrichment edges visible through the enriched entity | PLAN-009 Phase 3 | Accepted | 2026-12-05 |
| [ADR-027](ADR-027-interest-clusters-in-plain-cypher-without-gds.md) | data | Interest clusters in plain Cypher without GDS | PLAN-009 Phase 14 | Accepted | 2026-12-05 |
| [ADR-028](ADR-028-id-only-gateway-and-stored-enrichment-results.md) | data | Id-only gateway per source and stored enrichment results replayed by the rebuild | PLAN-009 Phase 9 | Accepted | 2026-12-05 |
| [ADR-029](ADR-029-llm-suggested-mappings-for-structured-imports.md) | data | LLM-suggested mappings for structured imports | PLAN-010 Phase 6 | Accepted | 2026-12-06 |
| [ADR-030](ADR-030-cytoscape-for-the-graph-view.md) | frontend | Cytoscape.js for the graph view, filtering in the browser | PLAN-011 Phase 4 | Accepted | 2026-12-06 |
| [ADR-031](ADR-031-pdftotext-for-pdf-import.md) | stack | pdftotext for PDF import instead of a PHP parser | PLAN-012 Phase 4 | Accepted | 2026-12-06 |

## Tags

Use consistent tags to group related decisions:

- `api`: API contracts and endpoints
- `auth`: Authentication and authorization
- `data`: Database, migrations, data models
- `frontend`: UI/UX decisions
- `infra`: Infrastructure and deployment
- `perf`: Performance trade-offs
- `security`: Security boundaries and policies
- `stack`: Technology and dependency choices
