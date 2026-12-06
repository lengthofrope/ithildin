# PRD-012: PDF import

**Created:** 2026-12-06
**Status:** Approved
**Author:** Bas de Kort
**Source:** direct input ("I would also like a PDF import function"; answer: text PDFs, like Word); docs/briefing/ithildin-project-briefing.md (Bulk import)

## Problem Statement

Old letters, reports, exported diaries and articles often exist only as PDF. Today they can only enter Ithildin by copying the text into notes by hand. The Word import already turns documents into notes that go through extraction and review; PDF files should take the same road.

## In Scope

- The document import accepts PDF files next to DOCX files, in the same upload (several files at once).
- The text of a PDF is read page by page, split into paragraphs and packed into note-sized chunks (at most the Word import's maximum length), so a page becomes one or more notes in reading order.
- Every chunk becomes a note in one reviewable, idempotent and undoable batch, exactly like a Word chunk: it is extracted, reviewed and only then written to the graph.
- A PDF without text (a scan or images only), an encrypted PDF or a file that is not a PDF is rejected by name with a clear reason; the other files of the upload are still imported.
- Importing the same PDF again adds nothing for chunks that are already imported.
- The screen and navigation say "Documents" (Word and PDF) instead of "Word".

## Out of Scope

- OCR of scanned PDFs.
- Tables or forms in a PDF as structured import rows.
- Images, annotations and attachments inside a PDF.
- Keeping the PDF's layout, fonts or headings.

## User Roles

| Role | Goals | Key Interactions |
|------|-------|------------------|
| Contributor | Get the text of PDFs into the graph without retyping | Uploads PDF and DOCX files, reviews the extractions, undoes a batch |

## Acceptance Criteria

1. **Upload**: the document import screen accepts `.pdf` and `.docx` files in one upload; the file input lists both, and the screen is titled "Document import".
2. **Text per page**: the text of a PDF with text is read in page order; paragraphs (separated by a blank line) stay together, and the lines of a paragraph are joined with spaces, with a word broken by a hyphen at a line end joined again.
3. **Chunks**: the paragraphs of a page are packed into chunks of at most `WORD_IMPORT_MAX_CHARS` characters, breaking on paragraph, then sentence, then character boundaries (the same packing as Word); a chunk never spans two pages.
4. **Notes and review**: every chunk becomes a note with the chosen visibility in one import batch, with a row per chunk, and goes through extraction and review like a Word chunk; nothing reaches the graph before review.
5. **No text**: a PDF without extractable text is rejected with "The PDF holds no text; scanned PDFs are not supported."; other files in the same upload are imported.
6. **Unreadable**: a file named `.pdf` that is not a readable PDF, or an encrypted PDF, is rejected with "The file is not a readable PDF."
7. **Idempotent**: uploading the same PDF again after its batch is done creates no new notes for its chunks, as for Word.
8. **Undo**: undoing a batch with PDF chunks works as for Word.
9. **Limits**: a PDF over the upload limit (20 MB) is rejected by name; reading one PDF stops after 60 seconds with "The PDF took too long to read."
10. **Docs**: the briefing's import table and the operations docs mention PDF import, what it does with scans, and the upgrade step (rebuilt image with `pdftotext`).

## Constraints

- One import path for documents: the Word import's batch, rows, note capture, idempotency and undo are reused, not copied.
- Text extraction runs locally in the app container; no PDF content leaves the machine.

## Dependencies

| Dependency | Impact | Status |
|------------|--------|--------|
| PLAN-005 Word import | Batch, rows, notes, idempotency and undo are reused | resolved |

## Success Metrics

| Metric | Target | How to Measure |
|--------|--------|----------------|
| Text PDFs that import without manual work | 9 out of 10 | Manual check on a set of real PDFs |

## Changelog

| Date | Change | Reason |
|------|--------|--------|
| 2026-12-06 | Initial draft, approved by the user's "start PDF import, PRD + plan, build it right away" | n/a |
