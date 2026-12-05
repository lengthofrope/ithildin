<?php

use App\Graph\FactHiding;
use App\Graph\GraphAmendmentKind;
use App\Graph\GraphRebuilder;
use App\Graph\GraphWriteRefused;
use App\Graph\ManualEntry;
use App\Models\GraphAmendment;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Permissions\PermissionFilter;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->realm = Realm::factory()->create();
    $this->author = User::factory()->create();
    app(MembershipManager::class)->add($this->author, $this->realm, RealmRole::Contributor);
    app(ManualEntry::class)->addFact($this->author, $this->realm, ['label' => 'Person', 'name' => 'Bas'], 'LIVES_IN', ['label' => 'Place', 'name' => 'Utrecht']);
    app(ManualEntry::class)->addFact($this->author, $this->realm, ['label' => 'Person', 'name' => 'Eva'], 'LIVES_IN', ['label' => 'Place', 'name' => 'Leiden']);
    $this->bas = $this->graph()->run("MATCH (n {name: 'Bas'}) RETURN n.id AS id")->first()->get('id');
    $this->edgeId = $this->graph()->run("MATCH ({name: 'Bas'})-[r:LIVES_IN]->() RETURN r.id AS id")->first()->get('id');
    $this->evaEdgeId = $this->graph()->run("MATCH ({name: 'Eva'})-[r:LIVES_IN]->() RETURN r.id AS id")->first()->get('id');
    $this->member = memberLinkedTo($this->realm, $this->bas, RealmRole::ReaderAll);
});

/**
 * A new member of the realm with the role, linked to the person node.
 */
function memberLinkedTo(Realm $realm, ?string $personId, RealmRole $role): User
{
    $user = User::factory()->create();
    app(MembershipManager::class)->add($user, $realm, $role);

    if ($personId !== null) {
        RealmMembership::where('user_id', $user->id)->where('realm_id', $realm->id)->update(['person_node_id' => $personId]);
    }

    return $user;
}

/**
 * Whether the user sees the edge through the one permission filter.
 */
function seesEdge(User $user, Realm $realm, string $edgeId): bool
{
    $condition = app(PermissionFilter::class)->cypher($user, $realm, 'r');

    return ! test()->graph()->run("MATCH ()-[r {id: \$id}]->() WHERE {$condition->where} RETURN r.id", [...$condition->parameters, 'id' => $edgeId])->isEmpty();
}

/**
 * Hold the edge lock of graph amendments on a second database connection, as a concurrent hide or show of the edge does, while the callback runs with a short lock timeout.
 */
function whileEdgeLockHeld(string $edgeId, callable $callback): void
{
    config(['database.connections.concurrent' => config('database.connections.'.config('database.default'))]);
    $concurrent = DB::connection('concurrent');
    expect($concurrent->selectOne('SELECT pg_try_advisory_lock(hashtext(?)) AS locked', ["graph-amendment:{$edgeId}"])->locked)->toBeTrue();
    DB::statement("SET lock_timeout = '200ms'");

    try {
        $callback();
    } finally {
        $concurrent->select('SELECT pg_advisory_unlock_all()');
        DB::purge('concurrent');
    }
}

it('hides a fact about the member for everyone but that member and admins, for every role', function () {
    $amendment = app(FactHiding::class)->hide($this->member, $this->realm, $this->edgeId);

    expect($amendment->kind)->toBe(GraphAmendmentKind::Hide)
        ->and($amendment->edge_id)->toBe($this->edgeId)
        ->and($amendment->actor_id)->toBe($this->member->id);

    $globalAdmin = User::factory()->create(['is_global_admin' => true]);

    expect(seesEdge($this->member, $this->realm, $this->edgeId))->toBeTrue()
        ->and(seesEdge(memberLinkedTo($this->realm, null, RealmRole::RealmAdmin), $this->realm, $this->edgeId))->toBeTrue()
        ->and(seesEdge($globalAdmin, $this->realm, $this->edgeId))->toBeTrue()
        ->and(seesEdge($this->author, $this->realm, $this->edgeId))->toBeFalse()
        ->and(seesEdge(memberLinkedTo($this->realm, null, RealmRole::ReaderAll), $this->realm, $this->edgeId))->toBeFalse()
        ->and(seesEdge(memberLinkedTo($this->realm, null, RealmRole::ReaderOwn), $this->realm, $this->edgeId))->toBeFalse()
        ->and(seesEdge($this->author, $this->realm, $this->evaEdgeId))->toBeTrue();
});

it('shows a hidden fact again after unhide', function () {
    app(FactHiding::class)->hide($this->member, $this->realm, $this->edgeId);

    $amendment = app(FactHiding::class)->unhide($this->member, $this->realm, $this->edgeId);

    expect($amendment->kind)->toBe(GraphAmendmentKind::Unhide)
        ->and(seesEdge($this->author, $this->realm, $this->edgeId))->toBeTrue()
        ->and($this->graph()->run('MATCH ()-[r {id: $id}]->() RETURN r.hidden_for AS h, r.hidden_by_amendment AS a', ['id' => $this->edgeId])->first()->get('h'))->toBeNull();
});

it('refuses with 403 a fact whose ends are not the member\'s linked person, also for an admin', function () {
    $admin = memberLinkedTo($this->realm, null, RealmRole::RealmAdmin);
    $globalAdmin = User::factory()->create(['is_global_admin' => true]);

    expect(fn () => app(FactHiding::class)->hide($this->member, $this->realm, $this->evaEdgeId))->toThrow(AuthorizationException::class)
        ->and(fn () => app(FactHiding::class)->hide($admin, $this->realm, $this->edgeId))->toThrow(AuthorizationException::class)
        ->and(fn () => app(FactHiding::class)->hide($globalAdmin, $this->realm, $this->edgeId))->toThrow(AuthorizationException::class)
        ->and(fn () => app(FactHiding::class)->unhide($this->author, $this->realm, $this->edgeId))->toThrow(AuthorizationException::class);
});

it('refuses with 403 an edge of another realm and an unknown edge', function () {
    $other = Realm::factory()->create();
    app(MembershipManager::class)->add($this->member, $other, RealmRole::ReaderAll);
    RealmMembership::where('user_id', $this->member->id)->where('realm_id', $other->id)->update(['person_node_id' => $this->bas]);

    expect(fn () => app(FactHiding::class)->hide($this->member, $other, $this->edgeId))->toThrow(AuthorizationException::class)
        ->and(fn () => app(FactHiding::class)->hide($this->member, $this->realm, 'no-such-edge'))->toThrow(AuthorizationException::class);
});

it('refuses hiding a hidden fact and showing a visible one', function () {
    expect(fn () => app(FactHiding::class)->unhide($this->member, $this->realm, $this->edgeId))->toThrow(GraphWriteRefused::class);

    app(FactHiding::class)->hide($this->member, $this->realm, $this->edgeId);

    expect(fn () => app(FactHiding::class)->hide($this->member, $this->realm, $this->edgeId))->toThrow(GraphWriteRefused::class);
});

it('checks whether the fact is hidden only once a concurrent hide of the edge has finished, recording nothing meanwhile', function () {
    $this->graph()->run('MATCH ()-[r {id: $id}]->() SET r.hidden_for = $uid', ['id' => $this->edgeId, 'uid' => $this->member->id]);

    whileEdgeLockHeld($this->edgeId, fn () => expect(fn () => app(FactHiding::class)->hide($this->member, $this->realm, $this->edgeId))
        ->toThrow(QueryException::class, 'lock timeout'));

    expect(GraphAmendment::where('edge_id', $this->edgeId)->count())->toBe(0);
});

it('checks whether the fact is visible only once a concurrent show of the edge has finished, recording nothing meanwhile', function () {
    whileEdgeLockHeld($this->edgeId, fn () => expect(fn () => app(FactHiding::class)->unhide($this->member, $this->realm, $this->edgeId))
        ->toThrow(QueryException::class, 'lock timeout'));

    expect(GraphAmendment::where('edge_id', $this->edgeId)->count())->toBe(0);
});

it('still refuses with 403 a fact that is not about the member without waiting for the edge lock', function () {
    whileEdgeLockHeld($this->evaEdgeId, fn () => expect(fn () => app(FactHiding::class)->hide($this->member, $this->realm, $this->evaEdgeId))
        ->toThrow(AuthorizationException::class));
});

it('reproduces hiding and showing in a rebuild', function () {
    app(FactHiding::class)->hide($this->member, $this->realm, $this->edgeId);
    $evaMember = memberLinkedTo($this->realm, $this->graph()->run("MATCH (n {name: 'Eva'}) RETURN n.id AS id")->first()->get('id'), RealmRole::ReaderAll);
    app(FactHiding::class)->hide($evaMember, $this->realm, $this->evaEdgeId);
    app(FactHiding::class)->unhide($evaMember, $this->realm, $this->evaEdgeId);

    app(GraphRebuilder::class)->rebuild($this->realm);

    $hidden = fn (string $id) => $this->graph()->run('MATCH ()-[r {id: $id}]->() RETURN r.hidden_for AS h', ['id' => $id])->first()->get('h');

    expect($hidden($this->edgeId))->toBe($this->member->id)
        ->and($hidden($this->evaEdgeId))->toBeNull();
});

it('offers Hide on the person page for facts about the member and Show once hidden; others see neither', function () {
    $this->withoutVite();
    app(\App\Realms\ActiveRealmSwitcher::class)->switch($this->member, $this->realm);
    app(\App\Realms\ActiveRealmSwitcher::class)->switch($this->author, $this->realm);
    $hide = route('graph.facts.hide', $this->edgeId);

    $this->actingAs($this->member->refresh())->get("/graph/people/{$this->bas}")->assertOk()->assertSee($hide, false)->assertSeeText('Hide');
    $this->actingAs($this->author->refresh())->get("/graph/people/{$this->bas}")->assertOk()->assertDontSee($hide, false);

    $this->actingAs($this->member)->from("/graph/people/{$this->bas}")->post($hide)->assertRedirect("/graph/people/{$this->bas}");

    expect(seesEdge($this->author, $this->realm, $this->edgeId))->toBeFalse();
    $this->actingAs($this->member)->get("/graph/people/{$this->bas}")->assertSeeText('Show')->assertSeeText('Hidden');

    $this->actingAs($this->member)->from("/graph/people/{$this->bas}")->delete($hide)->assertRedirect("/graph/people/{$this->bas}");

    expect(seesEdge($this->author, $this->realm, $this->edgeId))->toBeTrue();
});

it('answers 403 to hiding a fact that is not about the member, and an error to hiding twice', function () {
    app(\App\Realms\ActiveRealmSwitcher::class)->switch($this->member, $this->realm);
    app(\App\Realms\ActiveRealmSwitcher::class)->switch($this->author, $this->realm);

    $this->actingAs($this->author->refresh())->post(route('graph.facts.hide', $this->edgeId))->assertForbidden();
    $this->actingAs($this->member->refresh())->post(route('graph.facts.hide', $this->evaEdgeId))->assertForbidden();

    $this->actingAs($this->member)->post(route('graph.facts.hide', $this->edgeId));
    $this->actingAs($this->member)->post(route('graph.facts.hide', $this->edgeId))->assertSessionHasErrors('fact');
});

it('refuses with 403 the MENTIONED_IN edge of the member\'s person, which is no fact', function () {
    $mention = $this->graph()->run('MATCH ({id: $id})-[r:MENTIONED_IN]->() RETURN r.id AS id', ['id' => $this->bas])->first()->get('id');

    expect($mention)->not->toBeNull()
        ->and(fn () => app(FactHiding::class)->hide($this->member, $this->realm, $mention))->toThrow(AuthorizationException::class);
});

it('keeps Show on the person page for a hidden fact that was closed meanwhile, without Correct or Hide', function () {
    $this->withoutVite();
    app(\App\Realms\ActiveRealmSwitcher::class)->switch($this->member, $this->realm);
    app(FactHiding::class)->hide($this->member, $this->realm, $this->edgeId);
    app(\App\Graph\GraphAmendments::class)->closeAll($this->author, $this->realm, [$this->edgeId], now()->addDay());

    $this->actingAs($this->member->refresh())->get("/graph/people/{$this->bas}")->assertOk()
        ->assertSee(route('graph.facts.hide', $this->edgeId), false)
        ->assertSeeText('Hidden')
        ->assertDontSee(route('graph.facts.correct', $this->edgeId), false);
});
