<?php

namespace App\Permissions;

use Symfony\Component\Finder\Finder;

/**
 * Source audit for the one-filter rule: lists the PHP files that query notes, note embeddings or note graph nodes
 * outside `Permissions/` and an explicit allowlist of write paths. Comments are ignored; strings (Cypher, table names) are not.
 */
class NoteQueryAudit
{
    /**
     * Paths relative to `app/` that may touch notes without the filter; a trailing slash allows a directory.
     * These are the write paths (capture, embedding, graph writing, rebuild and re-embed, eval fixture loading, backups) plus
     * `Retrieval/NoteSearch.php`, the one Cypher read that takes its condition from `PermissionFilter::cypher()`.
     * `Graph/GraphWriter.php` matches `Note` nodes only to write `MENTIONED_IN`, so it is a write path too.
     * `Graph/GraphRebuilder.php` reads note facts and their notes only to replay them through `GraphWriter`.
     * `Graph/GraphAmendments.php` checks only that an amendment's source note belongs to the realm before recording it.
     * `Querying/Tools/RunCypher.php` names the `Note` and `NoteChunk` labels only to keep them out of citations; the tool is global-admin only.
     * `Enrichment/Enricher.php` names the `Note` label only to refuse enriching a note node; it reads no note content.
     * `ModelProviders/ProviderUsage.php` only checks whether `note_embeddings` rows reference a provider or model, to refuse deleting it; it reads no note content.
     * `Imports/Word/WordImportUndo.php` withdraws the notes of an undone `word` batch: it is the only code that sets `withdrawn_at`.
     * The `Models/Note*.php` files, `Models/Extraction.php`, `Models/GraphAmendment.php` and `Models/Realm.php` only define relations to notes.
     */
    public const WRITE_PATHS = [
        'Notes/NoteCapture.php',
        'Notes/NoteEmbedder.php',
        'Notes/EmbedNote.php',
        'Notes/RealmEmbedder.php',
        'Graph/NoteGraphWriter.php',
        'Graph/GraphWriter.php',
        'Graph/GraphRebuilder.php',
        'Graph/GraphAmendments.php',
        'Imports/Word/WordImportUndo.php',
        'Retrieval/NoteSearch.php',
        'Querying/Tools/RunCypher.php',
        'ModelProviders/ProviderUsage.php',
        'Enrichment/Enricher.php',
        'Eval/EvalFixtureLoader.php',
        'Eval/EvalRunner.php',
        'Backups/',
        'Models/Note.php',
        'Models/NoteEmbedding.php',
        'Models/NoteFact.php',
        'Models/Extraction.php',
        'Models/GraphAmendment.php',
        'Models/Realm.php',
    ];

    private const PATTERN = '/\bNote::|\bNoteEmbedding::|\bnew\s+(Note|NoteEmbedding)\b|NoteChunk|:Note\b|[\'"`]notes[\'"`](?!\s*=>)|note_embeddings|\bfrom\s+notes\b|\bjoin\s+notes\b/i';

    /**
     * @param string $root the directory to scan
     * @param list<string>|null $allowlist paths relative to the root that may query notes; null takes the known write paths
     */
    public function __construct(private readonly string $root, private readonly ?array $allowlist = null)
    {
    }

    /**
     * The files that query notes outside the filter, relative to the root and sorted.
     *
     * @return list<string>
     */
    public function violations(): array
    {
        $allowed = $this->allowlist ?? self::WRITE_PATHS;
        $violations = [];

        foreach (Finder::create()->files()->name('*.php')->in($this->root) as $file) {
            $path = str_replace('\\', '/', $file->getRelativePathname());

            if ($this->isAllowed($path, $allowed) || ! $this->queriesNotes($file->getContents())) {
                continue;
            }

            $violations[] = $path;
        }

        sort($violations);

        return $violations;
    }

    /**
     * Whether the path sits under `Permissions/` or matches an allowlist entry.
     *
     * @param list<string> $allowed
     */
    private function isAllowed(string $path, array $allowed): bool
    {
        if (str_starts_with($path, 'Permissions/')) {
            return true;
        }

        foreach ($allowed as $entry) {
            if ($path === $entry || (str_ends_with($entry, '/') && str_starts_with($path, $entry))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the code, with comments removed, matches a note query pattern.
     */
    private function queriesNotes(string $source): bool
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }

        return preg_match(self::PATTERN, $code) === 1;
    }
}
