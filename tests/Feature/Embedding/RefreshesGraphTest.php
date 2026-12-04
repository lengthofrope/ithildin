<?php

use Tests\Support\RefreshesGraph;

uses(RefreshesGraph::class);

it('starts every test with an empty graph', function () {
    expect($this->graph()->run('MATCH (n) RETURN count(n) AS c')->first()->get('c'))->toBe(0);

    $this->graph()->run("CREATE (:Note {id: 'left-behind'})-[:CHUNK_OF]->(:NoteChunk {id: 'chunk'})");
});

it('does not see what the previous test left behind', function () {
    expect($this->graph()->run('MATCH (n) RETURN count(n) AS c')->first()->get('c'))->toBe(0);
});
