<?php

use App\Graph\ManualEntry;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\RealmLinks\RealmLinker;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->admin = User::factory()->globalAdmin()->create();
    $this->a = Realm::factory()->create(['name' => 'Family']);
    $this->b = Realm::factory()->create(['name' => 'Music']);
    $entry = app(ManualEntry::class);
    $entry->addFact($this->admin, $this->a, ['label' => 'Person', 'name' => 'Bas'], 'PARTNER_OF', ['label' => 'Person', 'name' => 'Eva']);
    $this->bFact = $entry->addFact($this->admin, $this->b, ['label' => 'Person', 'name' => 'Bas'], 'SIBLING_OF', ['label' => 'Person', 'name' => 'Pim']);
    $this->basA = $this->graph()->run('MATCH (n {realm_id: $r, name: "Bas"}) RETURN n.id AS id', ['r' => $this->a->id])->first()->get('id');
    $this->pimB = $this->graph()->run('MATCH (n {realm_id: $r, name: "Pim"}) RETURN n.id AS id', ['r' => $this->b->id])->first()->get('id');
    $link = app(RealmLinker::class)->link($this->admin, $this->a, $this->b);
    app(RealmLinker::class)->approve($this->admin, $link->proposals()->sole());
});

/**
 * A member of the realms with Family as default, so the person page resolves in Family.
 *
 * @param list<Realm> $realms
 */
function pageMember(array $realms): User
{
    $user = User::factory()->create();

    foreach ($realms as $realm) {
        app(MembershipManager::class)->add($user, $realm, RealmRole::ReaderAll);
    }

    RealmMembership::where('user_id', $user->id)->update(['is_default' => false]);
    RealmMembership::where('user_id', $user->id)->where('realm_id', $realms[0]->id)->update(['is_default' => true]);

    return $user->refresh();
}

it('marks a fact of the linked realm and renders it without links into that realm', function () {
    $member = pageMember([$this->a, $this->b]);

    $page = $this->actingAs($member)->get("/graph/people/{$this->basA}")->assertOk();
    $html = $page->getContent();

    $page->assertSeeText('Pim')->assertSeeText('in Music');
    expect($html)->not->toContain("/graph/people/{$this->pimB}")
        ->and($html)->not->toContain("/notes/{$this->bFact->note_id}");

    preg_match_all('#href="[^"]*(/graph/people/[^"]+)"#', $html, $links);

    foreach (array_unique($links[1]) as $path) {
        $this->actingAs($member)->get($path)->assertOk();
    }

    expect($links[1])->not->toBeEmpty();
});

it('shows a member of A only neither the fact nor the name of the linked realm', function () {
    $member = pageMember([$this->a]);

    $this->actingAs($member)->get("/graph/people/{$this->basA}")
        ->assertOk()
        ->assertSeeText('Eva')
        ->assertDontSeeText('Pim')
        ->assertDontSeeText('Music');
});
