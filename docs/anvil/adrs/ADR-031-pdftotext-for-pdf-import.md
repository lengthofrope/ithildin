# ADR-031: pdftotext for PDF import instead of a PHP parser

**Date:** 2026-12-06
**Status:** Accepted
**Tags:** stack
**Phase:** PLAN-012 Phase 4

## Context

PRD-012 lets the document import read text PDFs next to Word files, so their text can be reviewed and extracted like any other note. The text has to come in page by page in reading order, large PDFs must not exhaust PHP memory, and a damaged or hostile file must not block a PHP-FPM worker. The app image runs in Docker Compose, so a system package is available.

## Decision

- Read PDFs with `pdftotext` from poppler-utils (`pdftotext -enc UTF-8 -eol unix {path} -`), installed in the app image, and run it as a separate process through Laravel's `Process` facade with a 60-second timeout.
- The path is passed as an argument, never through a shell string. A timeout or a non-zero exit (not a PDF, damaged, encrypted) becomes a clear import error.
- Pages are split on form feeds in the output; the batch kind stays `word`, so existing batches, rows, notes, idempotency and undo are unchanged.

## Alternatives considered

- **smalot/pdfparser (pure PHP)**: no system package, but it is slower, holds the parsed object tree in memory (a large PDF can exhaust PHP's memory limit) and its text order on multi-column pages is weaker. It runs inside the request process, so a hang has no clean timeout. Rejected.
- **OCR (Tesseract)**: would read scans, but adds a heavy dependency and unreliable output for a first version. Out of scope in PRD-012; scans are refused with a message.

## Consequences

- The app image gains `poppler-utils`; `make rebuild` is needed once after upgrading, and `make assets` as usual (see [upgrades.md](../../operations/upgrades.md)).
- A PDF is read by a process that can be killed by its timeout, so a malicious file costs at most 60 seconds of one worker.
- Only text layers are read; a PDF without text is rejected with a message instead of an empty batch.

## PRD Reference

PRD-012, criteria 2, 3, 5, 6 and 9.
