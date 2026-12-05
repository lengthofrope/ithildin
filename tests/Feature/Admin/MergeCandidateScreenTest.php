<?php

use App\Graph\DuplicateCheck;
use App\Graph\ManualEntry;
use App\Models\MergeCandidate;
use App\Models\NodeRedirect;
use App\Models\Realm;
use App\Models\User;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->withoutVite();
    $this->global = User::factory()->globalAdmin()->create();
    $this->realm = Realm::factory()->create(['name' => 'Family']);
    $this->other = Realm::factory()->create(['name' => 'Music']);
    $this->realmAdmin = User::factory()->create();
    app(MembershipManager::class)->add($this->realmAdmin, $this->realm, RealmRole::RealmAdmin);

    foreach ([$this->realm, $this->other] as $realm) {
        app(ManualEntry::class)->addPerson($this->global, $realm, 'Jan');
        app(ManualEntry::class)->addPerson($this->global, $realm, 'jan ');
        app(DuplicateCheck::class)->run($realm);
    }

    $this->candidate = MergeCandidate::query()->where('realm_id', $this->realm->id)->sole();
    $this->foreign = MergeCandidate::query()->where('realm_id', $this->other->id)->sole();
});

it('shows a realm admin the open pairs of their realm only, without rare types', function () {
    $this->actingAs($this->realmAdmin)->get('/admin/merge-candidates')
        ->assertOk()
        ->assertSeeText('Jan')
        ->assertSeeText('Equal names')
        ->assertSeeText('Merge')
        ->assertSeeText('Dismiss')
        ->assertDontSeeText('Music')
        ->assertDontSeeText('Rare relationship types');
});

it('shows a global admin every realm and the rare types', function () {
    app(ManualEntry::class)->addFact($this->global, $this->realm, ['label' => 'Person', 'name' => 'Eva'], 'LIKES', ['label' => 'Genre', 'name' => 'Jazz']);

    $this->actingAs($this->global)->get('/admin/merge-candidates')
        ->assertOk()
        ->assertSeeText('Family')
        ->assertSeeText('Music')
        ->assertSeeText('Rare relationship types')
        ->assertSeeText('LIKES');
});

it('refuses everyone who is not an admin', function (RealmRole $role) {
    $user = User::factory()->create();
    app(MembershipManager::class)->add($user, $this->realm, $role);

    $this->actingAs($user)->get('/admin/merge-candidates')->assertForbidden();
    $this->actingAs($user)->post("/admin/merge-candidates/{$this->candidate->id}/merge")->assertForbidden();
    $this->actingAs($user)->post("/admin/merge-candidates/{$this->candidate->id}/dismiss")->assertForbidden();

    expect($this->candidate->refresh()->status)->toBe(MergeCandidate::OPEN);
})->with([RealmRole::Contributor, RealmRole::ReaderAll, RealmRole::ReaderOwn]);

it('refuses a realm admin on the candidates of another realm', function () {
    $this->actingAs($this->realmAdmin)->post("/admin/merge-candidates/{$this->foreign->id}/merge")->assertForbidden();
    $this->actingAs($this->realmAdmin)->post("/admin/merge-candidates/{$this->foreign->id}/dismiss")->assertForbidden();

    expect($this->foreign->refresh()->status)->toBe(MergeCandidate::OPEN);
});

it('merges the second node into the first and marks the pair merged', function () {
    $this->actingAs($this->realmAdmin)->post("/admin/merge-candidates/{$this->candidate->id}/merge")
        ->assertRedirect('/admin/merge-candidates')
        ->assertSessionHas('status', 'merged');

    $candidate = $this->candidate->refresh();
    expect($candidate->status)->toBe(MergeCandidate::MERGED)
        ->and($candidate->decided_by)->toBe($this->realmAdmin->id)
        ->and(NodeRedirect::query()->where('from_id', $candidate->node_b_id)->where('to_id', $candidate->node_a_id)->exists())->toBeTrue();
    $this->actingAs($this->realmAdmin)->get('/admin/merge-candidates')->assertDontSeeText('Equal names');
});

it('shows the refusal when the merge is refused and keeps the pair open', function () {
    $this->graph()->run('MATCH (n {id: $id}) DETACH DELETE n', ['id' => $this->candidate->node_b_id]);

    $this->actingAs($this->realmAdmin)->from('/admin/merge-candidates')->post("/admin/merge-candidates/{$this->candidate->id}/merge")
        ->assertRedirect('/admin/merge-candidates')
        ->assertSessionHasErrors('candidate');

    expect($this->candidate->refresh()->status)->toBe(MergeCandidate::OPEN);
});

it('dismisses a pair without touching the nodes', function () {
    $this->actingAs($this->realmAdmin)->post("/admin/merge-candidates/{$this->candidate->id}/dismiss")
        ->assertRedirect('/admin/merge-candidates')
        ->assertSessionHas('status', 'dismissed');

    expect($this->candidate->refresh()->status)->toBe(MergeCandidate::DISMISSED)
        ->and($this->candidate->decided_by)->toBe($this->realmAdmin->id)
        ->and(NodeRedirect::count())->toBe(0);
});

it('does not decide a pair twice', function () {
    $this->candidate->update(['status' => MergeCandidate::DISMISSED]);

    $this->actingAs($this->realmAdmin)->from('/admin/merge-candidates')->post("/admin/merge-candidates/{$this->candidate->id}/merge")
        ->assertSessionHasErrors('candidate');

    expect(NodeRedirect::count())->toBe(0);
});

it('lists the screen in the navigation for admins only', function () {
    $this->actingAs($this->realmAdmin)->get('/admin/merge-candidates')->assertSee('href="'.route('admin.merge-candidates.index').'"', false);

    $reader = User::factory()->create();
    app(MembershipManager::class)->add($reader, $this->realm, RealmRole::ReaderAll);
    $this->actingAs($reader)->get('/account/data')->assertDontSee('href="'.route('admin.merge-candidates.index').'"', false);
});
