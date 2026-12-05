<?php

use App\Extraction\ExtractionItemKind;
use App\Extraction\ExtractionItemStatus;
use App\Extraction\ExtractionStatus;
use App\Extraction\ExtractNote;
use App\Graph\CorrectionKind;
use App\Graph\FactCorrections;
use App\Graph\GraphAmendments;
use App\Graph\GraphWriteRefused;
use App\Graph\ManualEntry;
use App\Models\Extraction;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Notes\NoteOrigin;
use App\Notes\NoteVisibility;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->realm = Realm::factory()->create();
    $this->author = User::factory()->create();
    app(MembershipManager::class)->add($this->author, $this->realm, RealmRole::Contributor);
    $this->travelTo(CarbonImmutable::parse('2025-01-01T12:00:00Z'));
    app(ManualEntry::class)->addFact($this->author, $this->realm, ['label' => 'Person', 'name' => 'Bas'], 'LIVES_IN', ['label' => 'Place', 'name' => 'Utrecht']);
    app(ManualEntry::class)->addFact($this->author, $this->realm, ['label' => 'Person', 'name' => 'Eva'], 'LIVES_IN', ['label' => 'Place', 'name' => 'Leiden']);
    $this->travelBack();
    $this->id = fn (string $name) => $this->graph()->run('MATCH (n {name: $name}) RETURN n.id AS id', ['name' => $name])->first()->get('id');
    $this->edge = fn (string $name) => $this->graph()->run('MATCH ({name: $name})-[r:LIVES_IN]->() RETURN r.id AS id', ['name' => $name])->first()->get('id');
    $this->member = correctingMember($this->realm, ($this->id)('Bas'), RealmRole::ReaderAll);
});

/**
 * A new member of the realm with the role, linked to the person node.
 */
function correctingMember(Realm $realm, ?string $personId, RealmRole $role): User
{
    $user = User::factory()->create();
    app(MembershipManager::class)->add($user, $realm, $role);

    if ($personId !== null) {
        RealmMembership::where('user_id', $user->id)->where('realm_id', $realm->id)->update(['person_node_id' => $personId]);
    }

    return $user;
}

it('turns an end correction into a note by the member and a proposed correction extraction with a closure item', function () {
    Queue::fake();

    $extraction = app(FactCorrections::class)->correct($this->member, $this->realm, ($this->edge)('Bas'), CorrectionKind::End, 'I moved out last spring.', CarbonImmutable::parse('2026-04-01'));

    $note = $extraction->note;
    expect($note->author_id)->toBe($this->member->id)
        ->and($note->origin)->toBe(NoteOrigin::Correction)
        ->and($note->visibility)->toBe(NoteVisibility::Shared)
        ->and($note->text)->toContain('I moved out last spring.')
        ->and($extraction->status)->toBe(ExtractionStatus::Proposed)
        ->and($extraction->realm_id)->toBe($this->realm->id);

    $items = $extraction->items()->orderBy('id')->get();
    expect($items)->toHaveCount(1)
        ->and($items[0]->kind)->toBe(ExtractionItemKind::Closure->value)
        ->and($items[0]->status)->toBe(ExtractionItemStatus::Proposed)
        ->and($items[0]->proposal['edge_id'])->toBe(($this->edge)('Bas'))
        ->and($items[0]->proposal['description'])->toContain('Utrecht')
        ->and(CarbonImmutable::parse($items[0]->proposal['valid_to'])->toDateString())->toBe('2026-04-01');

    Queue::assertNotPushed(ExtractNote::class);
});

it('closes at the time of the correction note when no date is given', function () {
    $extraction = app(FactCorrections::class)->correct($this->member, $this->realm, ($this->edge)('Bas'), CorrectionKind::End, 'Not true any more.');

    expect(CarbonImmutable::parse($extraction->items()->first()->proposal['valid_to'])->equalTo($extraction->note->created_at))->toBeTrue();
});

it('adds an edge item from the member\'s person to a picked node for a replace correction', function () {
    $extraction = app(FactCorrections::class)->correct($this->member, $this->realm, ($this->edge)('Bas'), CorrectionKind::Replace, 'I live in Leiden now.', target: ['id' => ($this->id)('Leiden')]);

    $edge = $extraction->items()->where('kind', ExtractionItemKind::Edge->value)->firstOrFail();
    expect($extraction->items()->where('kind', ExtractionItemKind::Closure->value)->count())->toBe(1)
        ->and($edge->proposal['type'])->toBe('LIVES_IN')
        ->and($edge->proposal['ends']['from'])->toMatchArray(['id' => ($this->id)('Bas'), 'label' => 'Person', 'new' => false])
        ->and($edge->proposal['ends']['to'])->toMatchArray(['id' => ($this->id)('Leiden'), 'label' => 'Place', 'name' => 'Leiden', 'new' => false]);
});

it('proposes a new node of the replaced end\'s label for a replace correction by name', function () {
    $extraction = app(FactCorrections::class)->correct($this->member, $this->realm, ($this->edge)('Bas'), CorrectionKind::Replace, 'Moved.', target: ['name' => 'Amsterdam']);

    $edge = $extraction->items()->where('kind', ExtractionItemKind::Edge->value)->firstOrFail();
    expect($edge->proposal['ends']['to'])->toMatchArray(['id' => null, 'label' => 'Place', 'name' => 'Amsterdam', 'new' => true]);
});

it('refuses a replace target that is not a visible node of the replaced end\'s label, or no target at all', function () {
    $correct = fn (array|null $target) => app(FactCorrections::class)->correct($this->member, $this->realm, ($this->edge)('Bas'), CorrectionKind::Replace, 'Moved.', target: $target);

    expect(fn () => $correct(['id' => ($this->id)('Eva')]))->toThrow(GraphWriteRefused::class)
        ->and(fn () => $correct(['id' => 'no-such-node']))->toThrow(GraphWriteRefused::class)
        ->and(fn () => $correct(['name' => '  ']))->toThrow(GraphWriteRefused::class)
        ->and(fn () => $correct(null))->toThrow(GraphWriteRefused::class)
        ->and(Extraction::count())->toBe(0);
});

it('gives the correction note the visibility of the corrected fact', function () {
    $contributor = correctingMember($this->realm, ($this->id)('Eva'), RealmRole::Contributor);
    app(ManualEntry::class)->addFact($contributor, $this->realm, ($this->id)('Eva'), 'LIKES', ['label' => 'Genre', 'name' => 'Trip-hop'], NoteVisibility::Private);
    $likes = $this->graph()->run('MATCH ()-[r:LIKES]->() RETURN r.id AS id')->first()->get('id');

    $extraction = app(FactCorrections::class)->correct($contributor, $this->realm, $likes, CorrectionKind::End, 'Not any more.');

    expect($extraction->note->visibility)->toBe(NoteVisibility::Private);
});

it('refuses a closed fact', function () {
    app(GraphAmendments::class)->close($this->author, $this->realm, ($this->edge)('Bas'), CarbonImmutable::now()->addMinute());
    $this->travelTo(CarbonImmutable::now()->addMinutes(2));

    expect(fn () => app(FactCorrections::class)->correct($this->member, $this->realm, ($this->edge)('Bas'), CorrectionKind::End, 'Gone.'))->toThrow(GraphWriteRefused::class)
        ->and(Extraction::count())->toBe(0);
});

it('refuses an end date at or before the start of the fact', function () {
    expect(fn () => app(FactCorrections::class)->correct($this->member, $this->realm, ($this->edge)('Bas'), CorrectionKind::End, 'Gone.', CarbonImmutable::parse('1990-01-01')))->toThrow(GraphWriteRefused::class);
});

it('refuses with 403 a fact not about the member, also for admins, and a member without a linked person', function () {
    $admin = correctingMember($this->realm, null, RealmRole::RealmAdmin);
    $globalAdmin = User::factory()->create(['is_global_admin' => true]);

    foreach ([[$this->member, ($this->edge)('Eva')], [$admin, ($this->edge)('Bas')], [$globalAdmin, ($this->edge)('Bas')], [$this->author, ($this->edge)('Bas')]] as [$user, $edgeId]) {
        expect(fn () => app(FactCorrections::class)->correct($user, $this->realm, $edgeId, CorrectionKind::End, 'No.'))->toThrow(AuthorizationException::class);
    }

    expect(Extraction::count())->toBe(0);
});
