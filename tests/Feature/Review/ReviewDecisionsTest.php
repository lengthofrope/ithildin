<?php

use App\Extraction\ExtractionItemStatus;
use App\Extraction\ExtractionStatus;
use App\Graph\GraphWrite;
use App\Graph\GraphWriter;
use App\Graph\NodeWrite;
use App\Graph\Provenance;
use App\Models\Note;
use App\Models\Realm;
use App\Notes\NoteVisibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;
use Tests\Support\ReviewScreens;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->withoutVite();
    $this->realm = Realm::factory()->create();
    $this->author = ReviewScreens::member($this->realm);
    $this->extraction = ReviewScreens::likes(ReviewScreens::extraction($this->author, $this->realm), ['id' => 'artist-1', 'label' => 'Artist', 'name' => 'Björk']);
    $this->item = fn (string $key) => $this->extraction->items()->where('key', $key)->firstOrFail();
});

it('approves an item and writes it to the graph', function () {
    $this->actingAs($this->author)->post(route('review.items.approve', [$this->extraction, ($this->item)('me')]))->assertRedirect(route('review.show', $this->extraction));

    expect(($this->item)('me')->status)->toBe(ExtractionItemStatus::Approved);
    $rows = $this->graph()->run('MATCH (n:Person {realm_id: $realm}) RETURN n.name AS name', ['realm' => $this->realm->id]);
    expect(collect($rows)->map(fn ($row) => $row->get('name'))->all())->toBe(['Bas']);
});

it('rejects an item without writing anything', function () {
    $this->actingAs($this->author)->post(route('review.items.reject', [$this->extraction, ($this->item)('bjork')]));

    expect(($this->item)('bjork')->status)->toBe(ExtractionItemStatus::Rejected);
    expect(collect($this->graph()->run('MATCH (n {realm_id: $realm}) RETURN n', ['realm' => $this->realm->id]))->count())->toBe(0);
});

it('edits an edge and approves the edited version next to the stored proposal', function () {
    $this->actingAs($this->author)->post(route('review.items.approve', [$this->extraction, ($this->item)('me')]));
    $this->actingAs($this->author)->post(route('review.items.approve', [$this->extraction, ($this->item)('bjork')]));
    $edge = ($this->item)('me-LIKES->bjork');

    $this->actingAs($this->author)->post(route('review.items.edit', [$this->extraction, $edge]), ['type' => 'LISTENS_TO', 'valid_from' => '2019-06']);

    $edge->refresh();
    expect($edge->status)->toBe(ExtractionItemStatus::Approved)
        ->and($edge->edited['type'])->toBe('LISTENS_TO')
        ->and($edge->edited['valid_from'])->toBe('2019-06')
        ->and($edge->proposal['type'])->toBe('LIKES');
});

it('edits a node label and properties', function () {
    $this->actingAs($this->author)->post(route('review.items.edit', [$this->extraction, ($this->item)('bjork')]), ['label' => 'Artist', 'properties' => ['name' => 'Björk G.', 'country' => '']]);

    $node = ($this->item)('bjork');
    expect($node->status)->toBe(ExtractionItemStatus::Approved)->and($node->edited['properties'])->toBe(['name' => 'Björk G.']);
});

it('links a node to its suggested match', function () {
    $earlier = Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $this->author->id]);
    app(GraphWriter::class)->write(new GraphWrite(
        realmId: $this->realm->id,
        provenance: new Provenance(authorId: $this->author->id, visibility: NoteVisibility::Shared, sourceNoteId: $earlier->id),
        nodes: [new NodeWrite('Artist', 'artist-1', ['name' => 'Björk'])],
    ));

    $this->actingAs($this->author)->post(route('review.items.link', [$this->extraction, ($this->item)('bjork')]));

    expect(($this->item)('bjork')->linked_node_id)->toBe('artist-1');
});

it('shows a refused decision next to the item and leaves it proposed', function () {
    $edge = ($this->item)('me-LIKES->bjork');

    $this->actingAs($this->author)->followingRedirects()->post(route('review.items.approve', [$this->extraction, $edge]))
        ->assertOk()
        ->assertSee('id="item-'.$edge->id.'"', false)
        ->assertSee('Approve or link node');

    expect($edge->refresh()->status)->toBe(ExtractionItemStatus::Proposed);
});

it('shows a refused edit next to the item', function () {
    $this->actingAs($this->author)->followingRedirects()->post(route('review.items.edit', [$this->extraction, ($this->item)('bjork')]), ['label' => 'Spaceship', 'properties' => ['name' => 'x']])
        ->assertOk()->assertSee('Unknown label');

    expect(($this->item)('bjork')->status)->toBe(ExtractionItemStatus::Proposed);
});

it('approves all items of the note and closes the extraction', function () {
    $this->actingAs($this->author)->post(route('review.approve-all', $this->extraction))->assertRedirect(route('review.show', $this->extraction));

    expect($this->extraction->items()->where('status', ExtractionItemStatus::Approved->value)->count())->toBe(3)
        ->and($this->extraction->refresh()->status)->toBe(ExtractionStatus::Reviewed);
});

it('gives 403 on every decision to a contributor on another author\'s note, and writes nothing', function (string $route, array $data) {
    $other = ReviewScreens::member($this->realm);
    $item = ($this->item)('me');

    $this->actingAs($other)->post(route($route, [$this->extraction, $item]), $data)->assertForbidden();

    expect($item->refresh()->status)->toBe(ExtractionItemStatus::Proposed);
})->with([
    'approve' => ['review.items.approve', []],
    'edit' => ['review.items.edit', ['label' => 'Person']],
    'link' => ['review.items.link', []],
    'reject' => ['review.items.reject', []],
]);

it('gives 403 on approve all to a contributor on another author\'s note', function () {
    $other = ReviewScreens::member($this->realm);

    $this->actingAs($other)->post(route('review.approve-all', $this->extraction))->assertForbidden();
});

it('does not resolve an item of another extraction', function () {
    $second = ReviewScreens::likes(ReviewScreens::extraction($this->author, $this->realm));

    $this->actingAs($this->author)->post(route('review.items.approve', [$this->extraction, $second->items()->first()]))->assertNotFound();
});

it('saves submitted alias inputs as a list of trimmed non-empty names in the edit and the graph', function () {
    $extraction = ReviewScreens::extraction($this->author, $this->realm);
    $item = $extraction->items()->create(['realm_id' => $this->realm->id, 'status' => ExtractionItemStatus::Proposed, 'kind' => 'node', 'key' => 'bjork', 'proposal' => ['label' => 'Artist', 'properties' => ['name' => 'Björk', 'aliases' => ['Bjork']]]]);

    $this->actingAs($this->author)->post(route('review.items.edit', [$extraction, $item]), ['label' => 'Artist', 'properties' => ['name' => 'Björk', 'aliases' => [' Bjork ', 'Björk G.', '', '  ']]]);

    expect($item->refresh()->edited['properties']['aliases'])->toBe(['Bjork', 'Björk G.']);
    $rows = $this->graph()->run('MATCH (n:Artist {realm_id: $realm}) RETURN n.aliases AS aliases', ['realm' => $this->realm->id]);
    expect(collect($rows)->first()->get('aliases')->toArray())->toBe(['Bjork', 'Björk G.']);
});

it('keeps an alias with a comma as one alias when only the label is edited', function () {
    $extraction = ReviewScreens::extraction($this->author, $this->realm);
    $item = $extraction->items()->create(['realm_id' => $this->realm->id, 'status' => ExtractionItemStatus::Proposed, 'kind' => 'node', 'key' => 'ewf', 'proposal' => ['label' => 'Artist', 'properties' => ['name' => 'EWF', 'aliases' => ['Earth, Wind & Fire']]]]);

    $this->actingAs($this->author)->post(route('review.items.edit', [$extraction, $item]), ['label' => 'Artist', 'properties' => ['name' => 'Earth Wind and Fire', 'aliases' => ['Earth, Wind & Fire', '']]]);

    expect($item->refresh()->edited['properties']['aliases'])->toBe(['Earth, Wind & Fire']);
});

it('adds an alias from the empty input and removes one that is blanked', function () {
    $extraction = ReviewScreens::extraction($this->author, $this->realm);
    $item = $extraction->items()->create(['realm_id' => $this->realm->id, 'status' => ExtractionItemStatus::Proposed, 'kind' => 'node', 'key' => 'ewf', 'proposal' => ['label' => 'Artist', 'properties' => ['name' => 'EWF', 'aliases' => ['One', 'Two']]]]);

    $this->actingAs($this->author)->post(route('review.items.edit', [$extraction, $item]), ['label' => 'Artist', 'properties' => ['name' => 'EWF', 'aliases' => ['One', '', 'Three']]]);

    expect($item->refresh()->edited['properties']['aliases'])->toBe(['One', 'Three']);
});

it('moves the old naming property value to the new label when the label changes', function () {
    $extraction = ReviewScreens::extraction($this->author, $this->realm);
    $item = $extraction->items()->create(['realm_id' => $this->realm->id, 'status' => ExtractionItemStatus::Proposed, 'kind' => 'node', 'key' => 'homogenic', 'proposal' => ['label' => 'Artist', 'properties' => ['name' => 'Homogenic']]]);

    $this->actingAs($this->author)->post(route('review.items.edit', [$extraction, $item]), ['label' => 'Work', 'properties' => ['name' => 'Homogenic', 'title' => '']]);

    expect($item->refresh()->status)->toBe(ExtractionItemStatus::Approved);
    expect($item->edited)->toBe(['label' => 'Work', 'properties' => ['title' => 'Homogenic']]);
    $rows = $this->graph()->run('MATCH (n:Work {realm_id: $realm}) RETURN n.title AS title', ['realm' => $this->realm->id]);
    expect(collect($rows)->map(fn ($row) => $row->get('title'))->all())->toBe(['Homogenic']);
});

it('keeps a submitted non-empty naming property of the new label instead of the old value', function () {
    $extraction = ReviewScreens::extraction($this->author, $this->realm);
    $item = $extraction->items()->create(['realm_id' => $this->realm->id, 'status' => ExtractionItemStatus::Proposed, 'kind' => 'node', 'key' => 'homogenic', 'proposal' => ['label' => 'Artist', 'properties' => ['name' => 'Homogenic']]]);

    $this->actingAs($this->author)->post(route('review.items.edit', [$extraction, $item]), ['label' => 'Work', 'properties' => ['name' => 'Homogenic', 'title' => 'Homogenic (album)']]);

    expect($item->refresh()->edited['properties'])->toBe(['title' => 'Homogenic (album)']);
});

it('refuses a property the new label still disallows next to the item', function () {
    $extraction = ReviewScreens::extraction($this->author, $this->realm);
    $item = $extraction->items()->create(['realm_id' => $this->realm->id, 'status' => ExtractionItemStatus::Proposed, 'kind' => 'node', 'key' => 'homogenic', 'proposal' => ['label' => 'Artist', 'properties' => ['name' => 'Homogenic']]]);

    $this->actingAs($this->author)->post(route('review.items.edit', [$extraction, $item]), ['label' => 'Work', 'properties' => ['name' => 'Homogenic', 'bogus' => 'x']])->assertSessionHasErrors('item_'.$item->id);

    expect($item->refresh()->status)->toBe(ExtractionItemStatus::Proposed);
});

it('keeps the reviewer input in the refused item, open, and leaves the other items alone', function () {
    $this->actingAs($this->author)->post(route('review.items.approve', [$this->extraction, ($this->item)('me')]));
    $this->actingAs($this->author)->post(route('review.items.approve', [$this->extraction, ($this->item)('bjork')]));
    $edge = ($this->item)('me-LIKES->bjork');

    $html = $this->actingAs($this->author)->followingRedirects()->post(route('review.items.edit', [$this->extraction, $edge]), ['type' => 'LISTENS_TO', 'valid_from' => '2019-13'])
        ->assertOk()->getContent();

    $item = substr($html, strpos($html, 'id="item-'.$edge->id.'"'));
    $item = substr($item, 0, strpos($item, '</article>'));

    expect($item)->toContain('role="alert"')
        ->and($item)->toContain('<details class="review__edit" open>')
        ->and($item)->toContain('value="2019-13"')
        ->and($item)->toMatch('/<option value="LISTENS_TO"\s+selected/');
});

it('does not fill other items with the input of a refused edit', function () {
    $this->actingAs($this->author)->followingRedirects()->post(route('review.items.edit', [$this->extraction, ($this->item)('bjork')]), ['label' => 'Spaceship', 'properties' => ['name' => 'Zed']])
        ->assertOk()->assertDontSee('value="Zed"', false);
});
