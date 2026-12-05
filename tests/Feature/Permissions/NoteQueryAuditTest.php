<?php

use App\Permissions\NoteQueryAudit;

it('finds no note query outside the permission filter and the known write paths in app', function () {
    expect((new NoteQueryAudit(app_path()))->violations())->toBe([]);
});

it('reports files that read notes outside the filter, in Eloquent and in Cypher', function () {
    $audit = new NoteQueryAudit(base_path('tests/Fixtures/NoteQueryAudit'), []);

    expect($audit->violations())->toBe([
        'CypherLeak.php',
        'Graph/GraphWriter.php',
        'Graph/NoteNodeReader.php',
        'InstanceReader.php',
        'LeakyReader.php',
    ]);
});

it('skips the permissions directory and allowlisted paths', function () {
    $audit = new NoteQueryAudit(base_path('tests/Fixtures/NoteQueryAudit'), [
        'LeakyReader.php',
        'CypherLeak.php',
        'InstanceReader.php',
        'Graph/',
    ]);

    expect($audit->violations())->toBe([]);
});

it('ignores note queries that only appear in comments', function () {
    $audit = new NoteQueryAudit(base_path('tests/Fixtures/NoteQueryAudit'), ['LeakyReader.php', 'CypherLeak.php', 'InstanceReader.php']);

    expect($audit->violations())->not->toContain('FilteredReader.php');
});

it('allows the graph writer by its own path but still reports a Note node read in another graph file', function () {
    $violations = (new NoteQueryAudit(base_path('tests/Fixtures/NoteQueryAudit')))->violations();

    expect($violations)->not->toContain('Graph/GraphWriter.php')
        ->and($violations)->toContain('Graph/NoteNodeReader.php');
});
