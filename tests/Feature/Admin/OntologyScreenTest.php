<?php

use App\Extraction\ExtractionItemStatus;
use App\Extraction\Extractor;
use App\Extraction\OntologyTypeProposalStatus;
use App\Graph\GraphSchema;
use App\Graph\OntologyAdditions;
use App\Models\Note;
use App\Models\OntologyTypeProposal;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    app(GraphSchema::class)->apply();
    $this->additionsPath = tempnam(sys_get_temp_dir(), 'additions');
    file_put_contents($this->additionsPath, json_encode(['labels' => new stdClass(), 'relationships' => new stdClass()]));
    app()->instance(OntologyAdditions::class, new OntologyAdditions($this->additionsPath));
    $this->realm = Realm::factory()->create();
    $this->author = User::factory()->create();
    app(MembershipManager::class)->add($this->author, $this->realm, RealmRole::Contributor);
});

afterEach(function () {
    @unlink($this->additionsPath);
});

/**
 * Extract a note that proposes the relationship type COLLECTS.
 */
function proposeCollects(NoteVisibility $visibility = NoteVisibility::Shared): OntologyTypeProposal
{
    $note = Note::factory()->create(['realm_id' => test()->realm->id, 'author_id' => test()->author->id, 'text' => 'I collect stamps', 'visibility' => $visibility]);
    test()->fakeModels()->replyWith(json_encode([
        'nodes' => [
            ['key' => 'me', 'id' => null, 'label' => 'Person', 'properties' => ['name' => 'Bas']],
            ['key' => 'stamps', 'id' => null, 'label' => 'Collection', 'properties' => ['name' => 'Stamps']],
        ],
        'edges' => [['from' => 'me', 'type' => 'COLLECTS', 'to' => 'stamps', 'valid_from' => null, 'confidence' => 0.7]],
        'new_types' => [['kind' => 'relationship', 'name' => 'COLLECTS', 'description' => 'A person collects things']],
    ]));
    app(Extractor::class)->extract($note);

    return OntologyTypeProposal::sole();
}

it('lists open proposals with the model description and an example note to a global admin', function () {
    proposeCollects();

    $this->actingAs(User::factory()->globalAdmin()->create())
        ->get('/admin/ontology')
        ->assertOk()
        ->assertSee('COLLECTS')
        ->assertSee('A person collects things')
        ->assertSee('I collect stamps');
});

it('does not show the text of a private note, only what was proposed from it', function () {
    proposeCollects(NoteVisibility::Private);

    $this->actingAs(User::factory()->globalAdmin()->create())
        ->get('/admin/ontology')
        ->assertOk()
        ->assertSee('COLLECTS')
        ->assertDontSee('I collect stamps')
        ->assertSee('Stamps');
});

it('does not list decided proposals', function () {
    $proposal = proposeCollects();
    $proposal->update(['status' => OntologyTypeProposalStatus::Rejected]);

    $this->actingAs(User::factory()->globalAdmin()->create())
        ->get('/admin/ontology')
        ->assertOk()
        ->assertDontSee('A person collects things');
});

it('refuses every other role, realm admins included', function (RealmRole $role) {
    $proposal = proposeCollects();
    $user = User::factory()->create();
    app(MembershipManager::class)->add($user, Realm::factory()->create(), $role);

    $this->actingAs($user)->get('/admin/ontology')->assertForbidden();
    $this->actingAs($user)->post("/admin/ontology/{$proposal->id}/approve", ['description' => 'x'])->assertForbidden();
    $this->actingAs($user)->post("/admin/ontology/{$proposal->id}/reject")->assertForbidden();
    expect($proposal->fresh()->status)->toBe(OntologyTypeProposalStatus::Proposed);
})->with(RealmRole::cases());

it('redirects guests to sign in', function () {
    $this->get('/admin/ontology')->assertRedirect();
});

it('approves a proposal with the description and endpoints the admin gives', function () {
    $proposal = proposeCollects();

    $this->actingAs(User::factory()->globalAdmin()->create())
        ->post("/admin/ontology/{$proposal->id}/approve", ['description' => 'Collecting things', 'from' => ['Person'], 'to' => ['Collection']])
        ->assertRedirect('/admin/ontology');

    expect($proposal->fresh()->status)->toBe(OntologyTypeProposalStatus::Approved)
        ->and(json_decode(file_get_contents($this->additionsPath), true)['relationships']['COLLECTS']['description'])->toBe('Collecting things')
        ->and($proposal->extraction->items()->where('key', 'me-COLLECTS->stamps')->sole()->status)->toBe(ExtractionItemStatus::Proposed);
});

it('shows the refusal and keeps the proposal open when approval is refused', function () {
    $proposal = proposeCollects();

    $this->actingAs(User::factory()->globalAdmin()->create())
        ->from('/admin/ontology')
        ->post("/admin/ontology/{$proposal->id}/approve", ['description' => 'x'])
        ->assertRedirect('/admin/ontology')
        ->assertSessionHasErrors('proposal');

    expect($proposal->fresh()->status)->toBe(OntologyTypeProposalStatus::Proposed);
});

it('requires a description to approve', function () {
    $proposal = proposeCollects();

    $this->actingAs(User::factory()->globalAdmin()->create())
        ->post("/admin/ontology/{$proposal->id}/approve", ['description' => ''])
        ->assertSessionHasErrors('description');
});

it('rejects a proposal and drops its waiting items', function () {
    $proposal = proposeCollects();

    $this->actingAs(User::factory()->globalAdmin()->create())
        ->post("/admin/ontology/{$proposal->id}/reject")
        ->assertRedirect('/admin/ontology');

    expect($proposal->fresh()->status)->toBe(OntologyTypeProposalStatus::Rejected)
        ->and($proposal->extraction->items()->where('key', 'me-COLLECTS->stamps')->sole()->status)->toBe(ExtractionItemStatus::Dropped);
});

it('answers 404 for a proposal that does not exist', function () {
    $this->actingAs(User::factory()->globalAdmin()->create())->post('/admin/ontology/999/reject')->assertNotFound();
});
