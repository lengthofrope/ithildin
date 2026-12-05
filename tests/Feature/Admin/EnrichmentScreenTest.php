<?php

use App\Enrichment\EnrichEntity;
use App\Enrichment\EnrichmentSource;
use App\Enrichment\EnrichmentStatus;
use App\Graph\ManualEntry;
use App\Graph\Neo4jConnection;
use App\Models\Enrichment;
use App\Models\Realm;
use App\Models\User;
use App\Realms\ActiveRealmSwitcher;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->withoutVite();
    $this->global = User::factory()->globalAdmin()->create();
    $this->realm = Realm::factory()->create(['name' => 'Music']);
    $this->other = Realm::factory()->create(['name' => 'Family']);
    $this->realmAdmin = User::factory()->create();
    app(MembershipManager::class)->add($this->realmAdmin, $this->realm, RealmRole::RealmAdmin);
    app(ActiveRealmSwitcher::class)->switch($this->realmAdmin, $this->realm);
    $this->realmAdmin->refresh();
});

/**
 * Create an enrichment row for a node in the realm.
 *
 * @param array<string, mixed> $attributes
 */
function screenEnrichment(Realm $realm, string $nodeId, EnrichmentStatus $status, array $attributes = []): Enrichment
{
    return Enrichment::create([
        'realm_id' => $realm->id,
        'node_id' => $nodeId,
        'label' => 'Work',
        'source' => EnrichmentSource::Discogs,
        'external_id' => '1234',
        'status' => $status,
    ] + $attributes);
}

it('lists the enrichments of the active realm with counts, names, source, id, status and reason', function () {
    app(Neo4jConnection::class)->client()->run('CREATE (:Work {id: $id, realm_id: $realm, name: $name})', ['id' => 'w-1', 'realm' => $this->realm->id, 'name' => 'Mezzanine']);
    screenEnrichment($this->realm, 'w-1', EnrichmentStatus::Done);
    screenEnrichment($this->realm, 'w-2', EnrichmentStatus::Failed, ['external_id' => '99', 'reason' => 'Discogs timed out']);
    screenEnrichment($this->other, 'w-3', EnrichmentStatus::Done, ['external_id' => '777']);

    $this->actingAs($this->realmAdmin)->get('/admin/enrichment')
        ->assertOk()
        ->assertSeeText('Mezzanine')
        ->assertSeeText('Discogs')
        ->assertSeeText('1234')
        ->assertSeeText('Enrichment failed')
        ->assertSeeText('Discogs timed out')
        ->assertDontSeeText('777');
});

it('names a work by its title', function () {
    app(Neo4jConnection::class)->client()->run('CREATE (:Work {id: $id, realm_id: $realm, title: $title})', ['id' => 'w-title', 'realm' => $this->realm->id, 'title' => 'Dummy']);
    $enrichment = screenEnrichment($this->realm, 'w-title', EnrichmentStatus::Done);

    $this->actingAs($this->realmAdmin)->get('/admin/enrichment')->assertOk()->assertSeeText('Dummy');
    $this->actingAs($this->realmAdmin)->get("/admin/enrichment/{$enrichment->id}/remove")->assertOk()->assertSeeText('Remove the enrichment of Dummy?');
});

it('acts only on enrichments of the active realm, also for a global admin', function () {
    app(ActiveRealmSwitcher::class)->switch($this->global, $this->realm);
    $foreign = screenEnrichment($this->other, 'w-3', EnrichmentStatus::Failed);
    $global = $this->global->refresh();

    $this->actingAs($global)->post("/admin/enrichment/{$foreign->id}/retry")->assertForbidden();
    $this->actingAs($global)->get("/admin/enrichment/{$foreign->id}/remove")->assertForbidden();
    $this->actingAs($global)->delete("/admin/enrichment/{$foreign->id}")->assertForbidden();
    $this->actingAs($global)->post("/admin/enrichment/{$foreign->id}/reenrich")->assertForbidden();

    expect($foreign->refresh()->status)->toBe(EnrichmentStatus::Failed);
});

it('shows an empty state when nothing was enriched', function () {
    $this->actingAs($this->realmAdmin)->get('/admin/enrichment')
        ->assertOk()
        ->assertSeeText('Nothing was enriched yet');
});

it('lets a global admin open the screen for the active realm', function () {
    app(ActiveRealmSwitcher::class)->switch($this->global, $this->realm);
    screenEnrichment($this->realm, 'w-1', EnrichmentStatus::Done);

    $this->actingAs($this->global->refresh())->get('/admin/enrichment')->assertOk()->assertSeeText('1234');
});

it('refuses everyone who is not an admin of the realm', function (RealmRole $role) {
    $user = User::factory()->create();
    app(MembershipManager::class)->add($user, $this->realm, $role);
    app(ActiveRealmSwitcher::class)->switch($user, $this->realm);
    $enrichment = screenEnrichment($this->realm, 'w-1', EnrichmentStatus::Failed);

    $this->actingAs($user->refresh())->get('/admin/enrichment')->assertForbidden();
    $this->actingAs($user)->post("/admin/enrichment/{$enrichment->id}/retry")->assertForbidden();
    $this->actingAs($user)->get("/admin/enrichment/{$enrichment->id}/remove")->assertForbidden();
    $this->actingAs($user)->delete("/admin/enrichment/{$enrichment->id}")->assertForbidden();
    $this->actingAs($user)->post("/admin/enrichment/{$enrichment->id}/reenrich")->assertForbidden();

    expect($enrichment->refresh()->status)->toBe(EnrichmentStatus::Failed);
})->with([RealmRole::Contributor, RealmRole::ReaderAll, RealmRole::ReaderOwn]);

it('refuses a realm admin on the enrichments of another realm', function () {
    $foreign = screenEnrichment($this->other, 'w-3', EnrichmentStatus::Failed);

    $this->actingAs($this->realmAdmin)->post("/admin/enrichment/{$foreign->id}/retry")->assertForbidden();
    $this->actingAs($this->realmAdmin)->get("/admin/enrichment/{$foreign->id}/remove")->assertForbidden();
    $this->actingAs($this->realmAdmin)->delete("/admin/enrichment/{$foreign->id}")->assertForbidden();
    $this->actingAs($this->realmAdmin)->post("/admin/enrichment/{$foreign->id}/reenrich")->assertForbidden();

    expect($foreign->refresh()->status)->toBe(EnrichmentStatus::Failed);
});

it('queues a failed or skipped enrichment again on retry', function (EnrichmentStatus $status) {
    Queue::fake();
    $enrichment = screenEnrichment($this->realm, 'w-1', $status, ['reason' => 'timeout', 'attempts' => 3]);

    $this->actingAs($this->realmAdmin)->post("/admin/enrichment/{$enrichment->id}/retry")->assertRedirect('/admin/enrichment');

    expect($enrichment->refresh())->status->toBe(EnrichmentStatus::Queued)->attempts->toBe(0);
    Queue::assertPushed(EnrichEntity::class);
})->with([EnrichmentStatus::Failed, EnrichmentStatus::Skipped]);

it('queues a removed enrichment again on re-enrich', function () {
    Queue::fake();
    $enrichment = screenEnrichment($this->realm, 'w-1', EnrichmentStatus::Removed);

    $this->actingAs($this->realmAdmin)->post("/admin/enrichment/{$enrichment->id}/reenrich")->assertRedirect('/admin/enrichment');

    expect($enrichment->refresh()->status)->toBe(EnrichmentStatus::Queued);
    Queue::assertPushed(EnrichEntity::class);
});

it('reports a refused change instead of failing', function () {
    Queue::fake();
    $enrichment = screenEnrichment($this->realm, 'w-1', EnrichmentStatus::Done);

    $this->actingAs($this->realmAdmin)->post("/admin/enrichment/{$enrichment->id}/retry")
        ->assertRedirect()
        ->assertSessionHasErrors('enrichment');

    Queue::assertNothingPushed();
});

it('asks for confirmation before removing and removes on delete', function () {
    $enrichment = screenEnrichment($this->realm, 'w-1', EnrichmentStatus::Done);

    $this->actingAs($this->realmAdmin)->get("/admin/enrichment/{$enrichment->id}/remove")
        ->assertOk()
        ->assertSeeText('Remove the enrichment')
        ->assertSee('action="'.url("/admin/enrichment/{$enrichment->id}").'"', false);
    expect($enrichment->refresh()->status)->toBe(EnrichmentStatus::Done);

    $this->actingAs($this->realmAdmin)->delete("/admin/enrichment/{$enrichment->id}")->assertRedirect('/admin/enrichment');

    expect($enrichment->refresh()->status)->toBe(EnrichmentStatus::Removed);
});

it('shows the Enrichment navigation item to realm admins and global admins only', function () {
    $contributor = User::factory()->create();
    app(MembershipManager::class)->add($contributor, $this->realm, RealmRole::Contributor);
    app(ActiveRealmSwitcher::class)->switch($contributor, $this->realm);

    $this->actingAs($this->realmAdmin)->get('/admin/enrichment')->assertSee('href="'.route('admin.enrichment.index').'"', false);
    $this->actingAs($contributor->refresh())->get('/ask')->assertDontSee('href="'.route('admin.enrichment.index').'"', false);
});
