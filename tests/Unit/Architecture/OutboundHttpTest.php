<?php

/**
 * The PHP files under app/, keyed by their path relative to app/.
 *
 * @return array<string, string>
 */
function appSources(): array
{
    $root = dirname(__DIR__, 3).'/app';
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    $sources = [];

    foreach ($files as $file) {
        if ($file->getExtension() === 'php') {
            $sources[substr($file->getPathname(), strlen($root) + 1)] = (string) file_get_contents($file->getPathname());
        }
    }

    return $sources;
}

/**
 * Whether the source code sends HTTP through Laravel's client or Guzzle.
 */
function sendsHttp(string $code): bool
{
    return preg_match('/Illuminate\\\\Support\\\\Facades\\\\Http\b|Illuminate\\\\Http\\\\Client\\\\(Factory|PendingRequest)\b|GuzzleHttp\\\\|\bcurl_init\s*\(|\bfile_get_contents\s*\(\s*[\'"]https?:/', $code) === 1;
}

/**
 * Whether the source code names an enrichment source host or the source enum.
 */
function namesEnrichmentSource(string $code): bool
{
    return preg_match('/discogs\.com|themoviedb\.org|tmdb\.org|musicbrainz\.org|\bEnrichmentSource\b/i', $code) === 1;
}

it('lets only the source gateway send HTTP to Discogs, TMDB or MusicBrainz', function () {
    $offenders = array_keys(array_filter(
        appSources(),
        fn (string $code, string $path) => $path !== 'Enrichment/SourceGateway.php' && sendsHttp($code) && namesEnrichmentSource($code),
        ARRAY_FILTER_USE_BOTH,
    ));

    expect($offenders)->toBe([]);
});

it('recognises the source gateway itself, so the rule is not vacuous', function () {
    $gateway = appSources()['Enrichment/SourceGateway.php'];

    expect(sendsHttp($gateway))->toBeTrue()
        ->and(namesEnrichmentSource($gateway))->toBeTrue();
});

