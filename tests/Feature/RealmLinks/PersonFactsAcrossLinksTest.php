<?php

use App\Graph\ManualEntry;
use App\Graph\PersonFacts;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Permissions\Validity;
use App\RealmLinks\RealmLinker;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * A user with the role in each given realm.
 *
 * @param array<int, RealmRole> $roles roles keyed by realm id
 */
function linkedMember(array $roles): User
{
    $user = User::factory()->create();

    foreach ($roles as $realmId => $role) {
        app(MembershipManager::class)->add($user, Realm::findOrFail($realmId), $role);
    }

    return $user->refresh();
}

/**
 * The facts of the person as "realm|type|other", sorted.
 *
 * @return list<string>
 */
function crossFacts(User $user, Realm $realm, string $nodeId, ?Validity $validity = null): array
{
    $page = app(PersonFacts::class)->for($user, $realm, $nodeId, $validity ?? Validity::now());

    return collect($page['facts'] ?? [])->map(fn (array $fact) => "{$fact['realm_id']}|{$fact['type']}|{$fact['other_name']}")->sort()->values()->all();
}

beforeEach(function () {
    $this->admin = User::factory()->create(['is_global_admin' => true]);
    $this->a = Realm::factory()->create(['name' => 'Family']);
    $this->b = Realm::factory()->create(['name' => 'Music']);
    $entry = app(ManualEntry::class);
    $entry->addFact($this->admin, $this->a, ['label' => 'Person', 'name' => 'Bas'], 'LIVES_IN', ['label' => 'Place', 'name' => 'Utrecht']);
    $entry->addFact($this->admin, $this->b, ['label' => 'Person', 'name' => 'Bas'], 'LIKES', ['label' => 'Genre', 'name' => 'Trip-hop']);
    $this->basA = $this->graph()->run('MATCH (n {realm_id: $r, name: "Bas"}) RETURN n.id AS id', ['r' => $this->a->id])->first()->get('id');
    $this->basB = $this->graph()->run('MATCH (n {realm_id: $r, name: "Bas"}) RETURN n.id AS id', ['r' => $this->b->id])->first()->get('id');
    $entry->addFact($this->admin, $this->b, $this->basB, 'LIKES', ['label' => 'Genre', 'name' => 'Secret jazz'], NoteVisibility::Private);
    $this->link = app(RealmLinker::class)->link($this->admin, $this->a, $this->b);
    app(RealmLinker::class)->approve($this->admin, $this->link->proposals()->sole());
});

it('shows a member of both realms the facts of the linked person in B with their role there', function () {
    $member = linkedMember([$this->a->id => RealmRole::Contributor, $this->b->id => RealmRole::ReaderAll]);

    $page = app(PersonFacts::class)->for($member, $this->a, $this->basA, Validity::now());
    $linked = collect($page['facts'])->firstWhere('realm_id', $this->b->id);

    expect(crossFacts($member, $this->a, $this->basA))->toBe(["{$this->a->id}|LIVES_IN|Utrecht", "{$this->b->id}|LIKES|Trip-hop"])
        ->and($linked['realm_name'])->toBe('Music')
        ->and($linked['source_note_id'])->not->toBeNull()
        ->and($linked['may_correct'])->toBeFalse();
});

it('reads B with the member\'s role in B, so a reader_own of B sees only own facts there', function () {
    $member = linkedMember([$this->a->id => RealmRole::RealmAdmin, $this->b->id => RealmRole::ReaderOwn]);

    expect(crossFacts($member, $this->a, $this->basA))->toBe(["{$this->a->id}|LIVES_IN|Utrecht"]);
});

it('shows a global admin every fact of the linked person, private ones included', function () {
    expect(crossFacts($this->admin, $this->a, $this->basA))->toBe([
        "{$this->a->id}|LIVES_IN|Utrecht",
        "{$this->b->id}|LIKES|Secret jazz",
        "{$this->b->id}|LIKES|Trip-hop",
    ]);
});

it('never shows a member of A only anything of B', function (RealmRole $role) {
    $member = linkedMember([$this->a->id => $role]);
    app(ManualEntry::class)->addFact($this->admin, $this->a, $this->basA, 'PARTNER_OF', ['label' => 'Person', 'name' => 'Eva']);

    $page = app(PersonFacts::class)->for($member, $this->a, $this->basA, Validity::now());
    $facts = $page['facts'] ?? [];

    expect(collect($facts)->pluck('realm_id')->unique()->diff([$this->a->id])->all())->toBe([])
        ->and(collect($facts)->pluck('other_id')->all())->not->toContain($this->basB)
        ->and(json_encode($page))->not->toContain('Trip-hop')
        ->and(json_encode($page))->not->toContain($this->basB);
})->with([
    'reader_own' => RealmRole::ReaderOwn,
    'reader_all' => RealmRole::ReaderAll,
    'contributor' => RealmRole::Contributor,
    'realm admin' => RealmRole::RealmAdmin,
]);

it('follows the SAME_AS from either end', function () {
    $member = linkedMember([$this->a->id => RealmRole::ReaderAll, $this->b->id => RealmRole::ReaderAll]);

    expect(crossFacts($member, $this->b, $this->basB))->toBe(["{$this->a->id}|LIVES_IN|Utrecht", "{$this->b->id}|LIKES|Trip-hop"]);
});

it('stops crossing at once after the unlink, also for a date before it', function () {
    $member = linkedMember([$this->a->id => RealmRole::ReaderAll, $this->b->id => RealmRole::ReaderAll]);
    $this->travel(1)->minutes();
    app(RealmLinker::class)->unlink($this->admin, $this->link);

    expect(crossFacts($member, $this->a, $this->basA))->toBe(["{$this->a->id}|LIVES_IN|Utrecht"])
        ->and(crossFacts($member, $this->a, $this->basA, Validity::at(CarbonImmutable::now()->subSeconds(30))))->toBe(["{$this->a->id}|LIVES_IN|Utrecht"]);
});

it('does not cross through a closed SAME_AS of a link that is active again', function () {
    $member = linkedMember([$this->a->id => RealmRole::ReaderAll, $this->b->id => RealmRole::ReaderAll]);
    $this->travel(1)->minutes();
    app(RealmLinker::class)->unlink($this->admin, $this->link);
    app(RealmLinker::class)->link($this->admin, $this->a, $this->b);

    expect(crossFacts($member, $this->a, $this->basA))->toBe(["{$this->a->id}|LIVES_IN|Utrecht"]);
});
