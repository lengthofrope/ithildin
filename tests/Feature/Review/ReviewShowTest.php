<?php

use App\Extraction\ExtractionItemStatus;
use App\Extraction\ExtractionStatus;
use App\Models\Realm;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ReviewScreens;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    $this->realm = Realm::factory()->create();
    $this->author = ReviewScreens::member($this->realm);
});

it('shows the note with its proposed nodes and edges, confidence and the suggested match', function () {
    $extraction = ReviewScreens::likes(ReviewScreens::extraction($this->author, $this->realm, text: 'Bas loves Björk'), ['id' => 'artist-1', 'label' => 'Artist', 'name' => 'Björk Guðmundsdóttir']);

    $this->actingAs($this->author)->get(route('review.show', $extraction))
        ->assertOk()
        ->assertSee('Bas loves Björk')
        ->assertSee('Person')
        ->assertSee('Björk')
        ->assertSee('LIKES')
        ->assertSee('0.80')
        ->assertSee('Björk Guðmundsdóttir')
        ->assertSee(route('review.items.link', [$extraction, $extraction->items()->where('key', 'bjork')->first()]), false)
        ->assertSee(route('review.approve-all', $extraction), false);
});

it('shows the edited version of an item and lists the dropped items of the report with their reason', function () {
    $extraction = ReviewScreens::likes(ReviewScreens::extraction($this->author, $this->realm));
    $extraction->items()->where('key', 'bjork')->update(['edited' => json_encode(['label' => 'Artist', 'properties' => ['name' => 'Björk G.']])]);
    $extraction->update(['report' => ['dropped' => [['kind' => 'edge', 'key' => 'x', 'reason' => 'Unknown relationship type "EATS"', 'item' => []]]]]);

    $this->actingAs($this->author)->get(route('review.show', $extraction))
        ->assertOk()
        ->assertSee('Björk G.')
        ->assertSee('Unknown relationship type');
});

it('shows a node waiting for a proposed label that is not in the ontology yet', function () {
    $extraction = ReviewScreens::likes(ReviewScreens::extraction($this->author, $this->realm));
    $extraction->items()->create(['realm_id' => $this->realm->id, 'status' => ExtractionItemStatus::WaitingType, 'kind' => 'node', 'key' => 'boat', 'proposal' => ['label' => 'Sailboat', 'properties' => ['name' => 'Albatros']]]);

    $this->actingAs($this->author)->get(route('review.show', $extraction))
        ->assertOk()
        ->assertSee('Sailboat')
        ->assertSee('Albatros')
        ->assertSee('Waiting for the proposed ontology type');
});

it('shows the decision of decided items without decision buttons', function () {
    $extraction = ReviewScreens::likes(ReviewScreens::extraction($this->author, $this->realm));
    $extraction->items()->where('key', 'me')->update(['status' => ExtractionItemStatus::Rejected]);

    $page = $this->actingAs($this->author)->get(route('review.show', $extraction))->assertOk();

    $page->assertSee('rejected');
    $page->assertDontSee(route('review.items.approve', [$extraction, $extraction->items()->where('key', 'me')->first()]), false);
});

it('gives a contributor 403 on the proposals of another author', function () {
    $other = ReviewScreens::member($this->realm);
    $extraction = ReviewScreens::likes(ReviewScreens::extraction($other, $this->realm));

    $this->actingAs($this->author)->get(route('review.show', $extraction))->assertForbidden();
});

it('lets the realm admin and a global admin open the proposals of another author', function () {
    $extraction = ReviewScreens::likes(ReviewScreens::extraction($this->author, $this->realm, text: 'Bas loves Björk'));
    $admin = ReviewScreens::member($this->realm, RealmRole::RealmAdmin);
    $global = ReviewScreens::member($this->realm);
    $global->forceFill(['is_global_admin' => true])->save();

    $this->actingAs($admin)->get(route('review.show', $extraction))->assertOk()->assertSee('Bas loves Björk');
    $this->actingAs($global)->get(route('review.show', $extraction))->assertOk();
});

it('gives 403 once the user lost write access to the realm', function () {
    $extraction = ReviewScreens::likes(ReviewScreens::extraction($this->author, $this->realm));
    app(App\Realms\MembershipManager::class)->changeRole($this->author, $this->realm, RealmRole::ReaderAll);

    $this->actingAs($this->author)->get(route('review.show', $extraction))->assertForbidden();
});

it('tells the reviewer when the extraction is no longer open', function () {
    $extraction = ReviewScreens::likes(ReviewScreens::extraction($this->author, $this->realm, ExtractionStatus::Reviewed));

    $this->actingAs($this->author)->get(route('review.show', $extraction))->assertOk()->assertSee('no longer open');
});

it('renders a list property such as aliases as one input per item plus an empty one', function () {
    $extraction = ReviewScreens::extraction($this->author, $this->realm);
    $extraction->items()->create(['realm_id' => $this->realm->id, 'status' => ExtractionItemStatus::Proposed, 'kind' => 'node', 'key' => 'bjork', 'proposal' => ['label' => 'Artist', 'properties' => ['name' => 'Björk', 'aliases' => ['Bjork', 'Earth, Wind & Fire']]]]);

    $html = $this->actingAs($this->author)->get(route('review.show', $extraction))->assertOk()->getContent();

    expect(substr_count($html, 'name="properties[aliases][]"'))->toBe(3)
        ->and($html)->toContain('type="text" value="Bjork"')
        ->and($html)->toContain('value="Earth, Wind &amp; Fire"')
        ->and($html)->toContain('type="text" value="">');
});

it('restores the list inputs of a refused edit with one empty input', function () {
    $extraction = ReviewScreens::extraction($this->author, $this->realm);
    $item = $extraction->items()->create(['realm_id' => $this->realm->id, 'status' => ExtractionItemStatus::Proposed, 'kind' => 'node', 'key' => 'bjork', 'proposal' => ['label' => 'Artist', 'properties' => ['name' => 'Björk', 'aliases' => ['Bjork']]]]);

    $html = $this->actingAs($this->author)->followingRedirects()
        ->post(route('review.items.edit', [$extraction, $item]), ['label' => 'Artist', 'properties' => ['name' => 'Björk', 'aliases' => ['Typed A', '', 'Typed B'], 'bogus' => 'x']])
        ->assertOk()->getContent();
    $html = substr($html, strpos($html, 'id="item-'.$item->id.'"'));

    expect(substr_count($html, 'name="properties[aliases][]"'))->toBe(3)
        ->and($html)->toContain('value="Typed A"')->and($html)->toContain('value="Typed B"')
        ->and($html)->not->toContain('value="Bjork"');
});
