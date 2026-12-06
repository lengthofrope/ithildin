# PLAN-012: PDF import

**Created:** 2026-12-06
**Status:** In Progress
**Author:** Bas de Kort
**PRDs:** PRD-012

## PRD References

| PRD | Title | Status |
|-----|-------|--------|
| [PRD-012](../prds/PRD-012-pdf-import.md) | PDF import | Approved |

## Problem Statement

Text in PDF files can only enter Ithildin by retyping (PRD-012). This plan lets the existing Word import read PDF files too: `pdftotext` (poppler-utils, in the app image) reads the text page by page, a new `PdfSplitter` turns pages into note-sized chunks with the same packing as `DocxSplitter`, and `WordImport` picks the splitter by extension. Batches, rows, notes, idempotency, review and undo stay exactly as they are.

## Acceptance Criteria

1. PRD-012 #1: the document import screen accepts `.pdf` and `.docx` in one upload and is titled "Document import".
2. PRD-012 #2: PDF text in page order, paragraphs on blank lines, lines joined with spaces, a hyphen-broken word at a line end joined.
3. PRD-012 #3: chunks of at most `WORD_IMPORT_MAX_CHARS`, packed like Word, never across pages.
4. PRD-012 #4: one batch with a row and a note per chunk, extracted and reviewed like Word.
5. PRD-012 #5: a PDF without text is rejected with "The PDF holds no text; scanned PDFs are not supported."; other files are imported.
6. PRD-012 #6: an unreadable or encrypted PDF is rejected with "The file is not a readable PDF."
7. PRD-012 #7: the same PDF again creates no new notes.
8. PRD-012 #8: undo works for PDF chunks.
9. PRD-012 #9: over 20 MB rejected by name; reading stops after 60 seconds with "The PDF took too long to read."
10. PRD-012 #10: briefing and operations docs describe PDF import and the upgrade step.

## Technical Design

### Approach

**What already exists (reuse, do not rebuild)**

- `app/Imports/Word/WordImport` (`import(user, realm, files, visibility)`: per file extension and size check, `DocxSplitter::split()`, a row hash of file content hash plus chunk position, known hashes of done batches, one transaction for batch, rows and notes through `NoteCapture`), `WordImportResult`, `WordImportUndo`.
- `app/Imports/Word/DocxSplitter`: `split()` returns `list<DocxChunk>`; private `pack(list<string> $paragraphs)` breaks on paragraph, then sentence, then character boundaries at `ithildin.word_import.max_chars`.
- `DocxChunk(position, heading, text)`, `InvalidDocxFile`.
- `app/Http/Controllers/Imports/WordImportController` and `resources/views/imports/word/` (index, show, undo), the "Word imports" button in `resources/views/imports/index.blade.php`.
- Laravel's `Process` facade (fakeable) for running `pdftotext`.

**Renames (Phase 1)**

`DocxChunk` becomes `DocumentChunk` and `InvalidDocxFile` becomes `InvalidDocumentFile` (0.x, no compatibility kept); the packing moves from `DocxSplitter::pack()` to `app/Imports/Word/ChunkPacker` (`pack(list<string> $paragraphs): list<string>`, max length from the same config), used by both splitters. The batch kind stays `word` (`WordImport::KIND`), so existing batches, their pages and undo keep working; the UI calls them documents.

**Reading PDFs (Phase 2)**

- `docker/app/Dockerfile` installs `poppler-utils` (`pdftotext`, `pdfinfo`); the test service uses the same image.
- `app/Imports/Word/PdfSplitter::split(string $path): list<DocumentChunk>`:
  - Runs `pdftotext -enc UTF-8 -eol unix {path} -` through `Process` with a 60-second timeout; a timeout throws `InvalidDocumentFile('The PDF took too long to read.')`, a non-zero exit (not a PDF, damaged, encrypted) throws `InvalidDocumentFile('The file is not a readable PDF.')`.
  - Splits the output on form feeds (`\f`) into pages, each page on blank lines into paragraphs; inside a paragraph, a line ending in a letter and `-` followed by a line starting with a lowercase letter is joined without the hyphen, other lines with one space; whitespace is collapsed and empty paragraphs dropped.
  - Packs each page's paragraphs with `ChunkPacker`; chunks are numbered from 1 across the document, `heading` null.
  - No chunk at all throws `InvalidDocumentFile('The PDF holds no text; scanned PDFs are not supported.')`.
- Test fixtures in `tests/Fixtures/imports/`: a two-page text PDF with a hyphenated line break, an image-only (no text) PDF and an encrypted PDF, written once by a small generator or by hand as minimal valid PDFs and committed.

**Import (Phase 3)**

- `WordImport::readFiles()` accepts `docx` and `pdf` and calls the splitter for the extension (`DocxSplitter` or `PdfSplitter`); other extensions are rejected with "Upload a .docx or .pdf file.".
- The views say "Document import" / "Upload documents" / "DOCX or PDF files", the file input has `accept=".docx,.pdf"`, the button on the imports index says "Document imports".

### Data Model

No migrations.

## Implementation Phases

### Phase 1: Shared chunk packing and neutral names
- **Goal:** the packing and the chunk and error types are not tied to Word.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** none
- **PRD criteria:** #3
- **Specs:**
  - [x] `ChunkPacker::pack()` holds the packing that `DocxSplitter` had (paragraph, sentence, character boundaries, max length from `ithildin.word_import.max_chars`) with its own unit tests for each boundary; `DocxSplitter` uses it and its tests stay green unchanged in behaviour.
  - [x] `DocxChunk` is renamed `DocumentChunk` and `InvalidDocxFile` `InvalidDocumentFile` everywhere (app and tests); the full suite stays green.
- **Files:** `app/Imports/Word/`, `tests/Feature/Imports/Word/`, `tests/Unit/Imports/`

### Phase 2: PdfSplitter with pdftotext
- **Goal:** a PDF becomes page-bounded, note-sized chunks, and every way it can fail has its own message.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** Phase 1
- **PRD criteria:** #2, #3, #5, #6, #9
- **Specs:**
  - [x] `docker/app/Dockerfile` installs `poppler-utils`; `make rebuild` gives `pdftotext` in the app and test containers (verify with `docker compose --profile test run --rm --no-deps test pdftotext -v`).
  - [x] `PdfSplitter::split()` on the two-page fixture returns chunks in page order, paragraphs kept together, lines joined with spaces and the hyphen-broken word joined; no chunk spans both pages.
  - [x] A page longer than the maximum length is packed into several chunks through `ChunkPacker`, numbered across the document.
  - [x] The image-only fixture throws `InvalidDocumentFile` "The PDF holds no text; scanned PDFs are not supported."; the encrypted fixture and a text file named `.pdf` throw "The file is not a readable PDF."
  - [x] A `pdftotext` run that times out (faked through `Process::fake()`) throws "The PDF took too long to read."
- **Files:** `docker/app/Dockerfile`, `app/Imports/Word/PdfSplitter.php`, `tests/Feature/Imports/Word/PdfSplitterTest.php`, `tests/Fixtures/imports/`

### Phase 3: PDF files in the document import
- **Goal:** PDF and DOCX files go through one upload into one reviewable, idempotent, undoable batch.
- **Model:** sonnet
- **Ralph:** yes
- **Depends on:** Phase 2
- **PRD criteria:** #1, #4, #5, #6, #7, #8, #9
- **Specs:**
  - [x] `WordImport` imports a PDF and a DOCX in one upload into one batch with a row and a note per chunk in file order, notes with the chosen visibility and an extraction queued per note, as for Word.
  - [x] An image-only PDF, an unreadable `.pdf` and a file over 20 MB are rejected by name with their reasons while the other files of the upload are imported; another extension is rejected with "Upload a .docx or .pdf file.".
  - [x] Uploading the same PDF again after its batch is done creates no new notes; undoing a batch with PDF chunks withdraws its notes like a Word batch.
  - [x] The screens say "Document import", "Upload documents" and "DOCX or PDF files", the file input accepts `.docx,.pdf`, and the imports index button says "Document imports"; feature tests check the labels and the accept attribute.
  - [x] Review fix: `WordImport` reads the files of one upload within a total budget of 220 seconds (so a last PDF's 60 seconds still fits in PHP's 300-second request limit; amended from 240 at review); once it is spent, every file not read yet is rejected by name with "Not read: the upload took too long. Import this file on its own." and the files read so far are imported (test with an injectable clock or budget, no real waiting).
- **Files:** `app/Imports/Word/WordImport.php`, `app/Http/Controllers/Imports/WordImportController.php`, `resources/views/imports/word/`, `resources/views/imports/index.blade.php`, `tests/Feature/Imports/Word/`, `tests/Feature/Imports/ImportScreensTest.php`

### Phase 4: Docs and ADR
- **Goal:** PDF import and its system dependency are documented.
- **Model:** haiku
- **Ralph:** yes
- **Depends on:** none
- **PRD criteria:** #10
- **Specs:**
  - [x] The briefing's Bulk import table gets a PDF row (text PDFs split per page and paragraph into notes, then extraction; scans are refused, no OCR), and `docs/operations/upgrades.md` gets a "PDF import (PLAN-012)" section with `make rebuild` (the image now installs poppler-utils) and `make assets`.
  - [x] ADR-031 (pdftotext for PDF import) with its row in the ADR index: why poppler's `pdftotext` (fast, accurate reading order, low PHP memory, separate process with a timeout) over a pure-PHP parser such as smalot/pdfparser (slower, memory-hungry on large files, weaker text order), and that the batch kind stays `word`.
- **Files:** `docs/briefing/ithildin-project-briefing.md`, `docs/operations/upgrades.md`, `docs/anvil/adrs/ADR-031-pdftotext-for-pdf-import.md`, `docs/anvil/adrs/README.md`

## Parallelization

**Strategy:** Parallel waves
**Execution method:** Subagents
**Ralph mode:** true

- Wave 1: Phases 1 and 4.
- Wave 2: Phase 2.
- Wave 3: Phase 3.

## Review

**Review strategy:** per-phase

Phase 2 runs an external program on uploaded files: the path must be passed as an argument (never through a shell string), with a timeout.

## Out of Scope

- OCR, tables as structured rows, images and attachments, layout (PRD-012 Out of Scope).

## Open Questions

Settled at planning (defaults chosen on the user's behalf, back-to-back run):
- `pdftotext` from poppler-utils over a PHP parser (see ADR-031).
- Chunks never span pages, so a note can be traced to its page.
- The batch kind stays `word`; only the UI says "documents".

## Decisions during execution

| # | Phase | Question | Decision | Why; rejected alternative | Class | By | ADR |
|---|-------|----------|----------|---------------------------|-------|----|-----|
| 1 | Planning | Open questions at planning | Defaults in Open Questions accepted on the user's behalf (back-to-back run) | User asked for PRD, plan and build at once | planning | Orchestrator | ADR-031 |
| 2 | 1 | DocxSplitter constructor | now takes a ChunkPacker (container-injected) instead of int maxChars | packer owns the config; DocxSplitterTest constructions updated to new DocxSplitter(new ChunkPacker(n)), behaviour unchanged | detail | Builder | |
| 3 | 4 | Briefing Unstructured route (Word) got one extra sentence on the shared DOCX/PDF upload, chunking per page and the refusal of PDFs without a text layer | docs describe the built behaviour | the phase only named the table row | detail | Builder | |
| 4 | 4 | ADR-031 tag "stack", index phase "PLAN-012 Phase 4", date 2026-12-06 | fits the other ADRs of this run | none | detail | Builder | |
| 5 | 4 | No Pest or Vitest run; the phase changed only Markdown, so the lane skipped the setup command and tests | nothing executable changed | none | detail | Builder | |
| 6 | 2 | Fixtures | generated with tests/Fixtures/imports/generate-pdfs.py (reportlab + pypdf), PDFs committed | reproducible; encrypted one uses user password "secret" | detail | Builder | |
| 7 | 2 | Hyphen joining | poppler already dehyphenates the real fixture, so a Process::fake test exercises the splitter's own hyphen rule | otherwise the rule would be untested | detail | Builder | |
| 8 | 2 | Also added a test that the command is an argument array with timeout 60 | review note asks for no shell string |  | detail | Builder | |
| 9 | 2 | Does 'an encrypted PDF is rejected' cover owner-password-only PDFs (print or copy restrictions, empty user password)? | No: such a PDF opens without a password, so its text is imported; only a PDF that needs a password to open is rejected as unreadable | The user can read it, so importing it serves the goal; rejected: refusing every PDF with an Encrypted flag via pdfinfo | detail | Orchestrator | |
| 10 | 3 | Constructor | WordImport takes DocxSplitter and PdfSplitter separately ($docx, $pdf) | simplest dispatch on extension | detail | Builder | |
| 11 | 3 | Batch name | multi-file batch name is now "N documents" instead of "N Word documents" | files may be PDFs | detail | Builder | |
| 12 | 3 | Extra copy | "No document imports in :realm yet." and "All document imports" on show page | consistent naming | detail | Builder | |
| 13 | 3 | Tests | PDF tests in new PdfImportTest.php; label tests were added after the view change, not red first | trivial copy | detail | Builder | |
| 14 | 3 | Several slow PDFs in one upload can pass PHP's 300-second request limit (60 s per PDF) | Fix spec: a total reading budget of 220 s per upload (240 s first; lowered so the last PDF's 60 s fits), remaining files rejected by name | A fatal 500 loses the whole upload and its rejected list; rejected: a fixed file count (does not bound time) | scope | Orchestrator | |
| 15 | 3 | The duplicate check uses file hash plus chunk position, not chunk text | Keep it; the docs now say so and tell to undo the old batch before re-importing after a chunk size change | Changing the fingerprint would re-import every earlier document on its next upload | detail | Orchestrator | |
| 16 | 3 | Budget clock | `WordImport::READ_BUDGET_SECONDS` (240) measured with `Carbon::now()`; the test advances `Carbon::setTestNow` from a DocxSplitter subclass, no constructor change | simplest injectable clock; the budget is checked before each file, so a file in progress is never cut off | detail | Builder | |

## Amendment Log

| Date | Change | Reason |
|------|--------|--------|
| 2026-12-06 | Initial plan | n/a |
