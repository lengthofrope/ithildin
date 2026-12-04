# Ubiquitous Language

The canonical glossary for this project. Every role and every team member uses these terms with these meanings. When a term in code, conversation, or documentation diverges from this glossary, one of them is wrong.

**Last audited:** 2026-12-04
**Last audited commit:** 99a88e4

---

## How to use this file

- Maintained by the Lexicographer (`/anvil glossary [add|update|audit]`).
- The Inquisitor appends new terms here as a side effect of clarification rounds.
- Specifier, Architect, Builder, and Reviewer read this file as prompt context. Reviewer flags naming drift.
- Entries are sorted alphabetically by term.
- `[[slug]]` marks intra-glossary links. Unresolved links are fine; they mark terms worth defining later.

---

### Active realm

**Slug:** `active-realm`
**Aliases:** none
**Definition:** The realm a user currently works in, stored as `active_realm_id` so it survives a new session. It falls back to the default realm when it is empty or no longer allowed.
**Related:** [[realm]], [[default-realm]], [[realm-membership]]

### Backup timestamp

**Slug:** `backup-timestamp`
**Aliases:** none
**Definition:** The `YYYYMMDD-HHMMSS` prefix that names one backup: an encrypted PostgreSQL dump plus an encrypted Neo4j Cypher file. `ithildin:restore` takes it as its argument, and retention is judged by it.
**Related:** none

### Default realm

**Slug:** `default-realm`
**Aliases:** none
**Definition:** The one membership per user marked `is_default`. A user's first membership becomes the default, and setting another one unsets the previous one.
**Related:** [[realm-membership]], [[active-realm]]

### Driver

**Slug:** `driver`
**Aliases:** none
**Definition:** Code that talks to one kind of model API (`ollama`, `openai_compatible`, `anthropic`) and implements the role interfaces it supports. A new service with an existing API kind needs a provider record, not a new driver.
**Related:** [[provider]]

### Enrichment

**Slug:** `enrichment`
**Aliases:** none
**Definition:** A depth-1 lookup of entities related to a work or artist in Discogs, TMDB or MusicBrainz, sending only titles and external IDs. Its edges carry `origin` enrichment.
**Related:** [[origin]], [[provenance]]

### Eval set

**Slug:** `eval-set`
**Aliases:** evaluation set
**Definition:** The 30 questions across eight question types, each with an expected answer and expected source notes or nodes, stored in the repo and run with `php artisan ithildin:eval`. It is the yardstick for every change to prompts, ontology or retrieval.
**Related:** [[note]]

### Forced factor setup

**Slug:** `forced-factor-setup`
**Aliases:** forced setup
**Definition:** The screen a global admin without a confirmed second factor is sent to after the password step. Every other page redirects back to it until a TOTP secret or security key is confirmed, which completes the sign-in.
**Related:** [[global-admin]], [[second-factor]], [[sign-in-completion]]

### Global admin

**Slug:** `global-admin`
**Aliases:** admin
**Definition:** A user with `is_global_admin`, who can create and rename realms and switch to every realm. A global admin must have a confirmed second factor.
**Related:** [[forced-factor-setup]], [[realm]]

### Import batch

**Slug:** `import-batch`
**Aliases:** batch, ImportBatch
**Definition:** One run of an uploaded file into a realm, with its file, mapping preset, visibility, status and counts. Every node and edge it creates carries its `import_batch_id`, so the batch can be undone as a whole.
**Related:** [[mapping-preset]], [[review]]

### Mapping preset

**Slug:** `mapping-preset`
**Aliases:** preset, column mapping
**Definition:** A saved mapping from the columns of a CSV or Excel layout to ontology labels, properties and constant edges, reused for later uploads of the same layout (for example "Discogs collection").
**Related:** [[import-batch]], [[ontology]]

### Note

**Slug:** `note`
**Aliases:** raw note
**Definition:** Immutable raw text captured by a person or produced by an import, belonging to exactly one realm with an author and a visibility. Notes are the source of truth from which the graph can be rebuilt.
**Related:** [[realm]], [[visibility]], [[provenance]]

### Ontology

**Slug:** `ontology`
**Aliases:** core ontology
**Definition:** The fixed set of node labels, relationship types and synonyms, defined once in a version-controlled config file and read by extraction, import mapping, validation and review. New types are added only after admin approval.
**Related:** [[proposal]]

### Origin

**Slug:** `origin`
**Aliases:** none
**Definition:** The property on an edge that says where a fact came from: `user` (stated in a note or import) or `enrichment` (added from an external database).
**Related:** [[provenance]], [[enrichment]]

### Pending second step

**Slug:** `pending-second-step`
**Aliases:** none
**Definition:** The session state after a correct password for a user who still owes a second factor. The user stays signed out, and the state expires after 10 minutes or on logout.
**Related:** [[second-step]], [[sign-in-completion]]

### Permission filter

**Slug:** `permission-filter`
**Aliases:** none
**Definition:** The single query-layer component that restricts every read (screens, search, agent tools) to the caller's realms, role and visibility before any data reaches a screen or an LLM.
**Related:** [[realm]], [[visibility]]

### Proposal

**Slug:** `proposal`
**Aliases:** none
**Definition:** A node or edge suggested by extraction or by an import mapping, with status `proposed` and a confidence. A proposal is written to the graph only after review.
**Related:** [[review]], [[provenance]]

### Provenance

**Slug:** `provenance`
**Aliases:** none
**Definition:** The metadata on every edge that explains it: source note or import row, `valid_from` and `valid_to`, confidence, status, origin, visibility and `realm_id`.
**Related:** [[note]], [[origin]]

### Provider

**Slug:** `provider`
**Aliases:** model provider
**Definition:** An admin-managed record for a model service: name, driver, base URL, encrypted API key, enabled flag and data location, with its models and their capabilities. "Ollama local" is the seeded default.
**Related:** [[driver]]

### Realm

**Slug:** `realm`
**Aliases:** none
**Definition:** A separate partition of the graph, such as family, work or friends, with its own members and roles. Every note, node and edge carries its `realm_id`, and no edge crosses realms except reviewed `SAME_AS` edges between linked realms.
**Related:** [[permission-filter]], [[note]]

### Realm membership

**Slug:** `realm-membership`
**Aliases:** membership
**Definition:** A user's link to a realm, with a role (`realm_admin` or `member`) and an `is_default` flag. A user can switch only to realms they are a member of, unless they are a global admin.
**Related:** [[realm]], [[default-realm]], [[global-admin]]

### Recovery code

**Slug:** `recovery-code`
**Aliases:** none
**Definition:** One of 10 single-use codes shown once, stored only as hashes, that can replace the second factor. Regenerating them invalidates all previous codes.
**Related:** [[second-factor]], [[second-step]]

### Review

**Slug:** `review`
**Aliases:** none
**Definition:** The human step in which the note's author or an admin approves, edits, links, merges or rejects proposals before they reach the graph. Imports are reviewed per batch.
**Related:** [[proposal]], [[import-batch]]

### Second factor

**Slug:** `second-factor`
**Aliases:** MFA factor, factor
**Definition:** A confirmed TOTP secret or a registered security key on a user. Recovery codes are a fallback, not a second factor.
**Related:** [[security-key]], [[recovery-code]], [[second-step]]

### Second step

**Slug:** `second-step`
**Aliases:** verify step, MFA step
**Definition:** The sign-in screen after the password where the user proves a second factor, a recovery code or a trusted device. It runs only while a pending second step exists.
**Related:** [[pending-second-step]], [[second-factor]], [[trusted-device]]

### Security key

**Slug:** `security-key`
**Aliases:** WebAuthn credential, passkey
**Definition:** A named WebAuthn credential registered by a user and used as a second factor. A removed key or another user's key is rejected.
**Related:** [[second-factor]]

### Sign-in completion

**Slug:** `sign-in-completion`
**Aliases:** none
**Definition:** The single step that ends a sign-in: it logs the user in, clears the pending second step and, when asked, trusts the device.
**Related:** [[pending-second-step]], [[trusted-device]]

### Subject

**Slug:** `subject`
**Aliases:** none
**Definition:** The person a fact is about. A member's own data is the notes they authored plus the facts with them as subject.
**Related:** [[visibility]]

### Trusted device

**Slug:** `trusted-device`
**Aliases:** none
**Definition:** A browser that skips the second step for 30 days through a cookie whose token is stored hashed. Revoking trusted devices deletes all of a user's tokens.
**Related:** [[second-step]], [[sign-in-completion]]

### Visibility

**Slug:** `visibility`
**Aliases:** none
**Definition:** A note's access level: `shared` (default, visible within its realm) or `private` (visible only to its author and admins). Edges inherit the visibility of their source note.
**Related:** [[note]], [[permission-filter]]
