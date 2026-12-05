<?php

use App\Extraction\ExtractionItemKind;
use App\Extraction\ExtractionItemStatus;
use App\Extraction\ExtractionStatus;
use App\Extraction\ExtractNote;
use App\Extraction\ExtractionReview;
use App\Extraction\ReviewDecisionRefused;
use App\Graph\CorrectionKind;
use App\Graph\FactCorrections;
use App\Graph\GraphAmendments;
use App\Graph\GraphRebuilder;
use App\Graph\GraphWriteRefused;
use App\Graph\ManualEntry;
use App\Models\Extraction;
use App\Models\GraphAmendment;
use App\Models\Note;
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

it('refuses a replace target that is the member\'s own person', function () {
    app(ManualEntry::class)->addFact($this->author, $this->realm, ($this->id)('Bas'), 'PARTNER_OF', ($this->id)('Eva'));
    $partner = $this->graph()->run('MATCH ()-[r:PARTNER_OF]->() RETURN r.id AS id')->first()->get('id');

    expect(fn () => app(FactCorrections::class)->correct($this->member, $this->realm, $partner, CorrectionKind::Replace, 'Wrong.', target: ['id' => ($this->id)('Bas')]))->toThrow(GraphWriteRefused::class)
        ->and(Extraction::count())->toBe(0);
});

it('refuses an end date in the future from the form', function () {
    app(\App\Realms\ActiveRealmSwitcher::class)->switch($this->member, $this->realm);

    $this->actingAs($this->member->refresh())
        ->post(route('graph.facts.correct.store', ($this->edge)('Bas')), ['kind' => 'end', 'valid_to' => now()->addDays(3)->toDateString(), 'text' => 'Moving soon.'])
        ->assertSessionHasErrors('valid_to');

    expect(Extraction::count())->toBe(0);
});

it('gives the correction note the visibility of the corrected fact', function () {
    $contributor = correctingMember($this->realm, ($this->id)('Eva'), RealmRole::Contributor);
    app(ManualEntry::class)->addFact($contributor, $this->realm, ($this->id)('Eva'), 'LIKES', ['label' => 'Genre', 'name' => 'Trip-hop'], NoteVisibility::Private);
    $likes = $this->graph()->run('MATCH ()-[r:LIKES]->() RETURN r.id AS id')->first()->get('id');

    $this->travel(1)->minutes();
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

it('refuses a future-dated fact corrected without a date and keeps no correction note or extraction', function () {
    $this->travelTo(CarbonImmutable::now()->addYears(2));
    app(ManualEntry::class)->addFact($this->author, $this->realm, ($this->id)('Bas'), 'LIKES', ['label' => 'Genre', 'name' => 'Trip-hop']);
    $this->travelBack();
    $likes = $this->graph()->run('MATCH ()-[r:LIKES]->() RETURN r.id AS id')->first()->get('id');

    expect(fn () => app(FactCorrections::class)->correct($this->member, $this->realm, $likes, CorrectionKind::End, 'Not yet.'))->toThrow(GraphWriteRefused::class)
        ->and(Note::where('origin', NoteOrigin::Correction)->count())->toBe(0)
        ->and(Extraction::count())->toBe(0);
});

it('refuses with 403 a fact not about the member, also for admins, and a member without a linked person', function () {
    $admin = correctingMember($this->realm, null, RealmRole::RealmAdmin);
    $globalAdmin = User::factory()->create(['is_global_admin' => true]);

    foreach ([[$this->member, ($this->edge)('Eva')], [$admin, ($this->edge)('Bas')], [$globalAdmin, ($this->edge)('Bas')], [$this->author, ($this->edge)('Bas')]] as [$user, $edgeId]) {
        expect(fn () => app(FactCorrections::class)->correct($user, $this->realm, $edgeId, CorrectionKind::End, 'No.'))->toThrow(AuthorizationException::class);
    }

    expect(Extraction::count())->toBe(0);
});

/**
 * The properties of the edge with the id, valid_from and valid_to as strings, or null when it is not in the graph.
 *
 * @return array<string, mixed>|null
 */
function correctedEdge(string $edgeId): ?array
{
    $rows = test()->graph()->run('MATCH ()-[r {id: $id}]->() RETURN properties(r) AS p, toString(r.valid_from) AS vf, toString(r.valid_to) AS vt', ['id' => $edgeId]);

    return $rows->isEmpty() ? null : [...$rows->first()->get('p')->toArray(), 'valid_from' => $rows->first()->get('vf'), 'valid_to' => $rows->first()->get('vt')];
}

it('lets only realm and global admins review a correction, never its contributing author', function () {
    $contributor = correctingMember($this->realm, ($this->id)('Eva'), RealmRole::Contributor);
    $extraction = app(FactCorrections::class)->correct($contributor, $this->realm, ($this->edge)('Eva'), CorrectionKind::End, 'Moved away.');
    $admin = correctingMember($this->realm, null, RealmRole::RealmAdmin);
    $globalAdmin = User::factory()->create(['is_global_admin' => true]);
    $policy = app(\App\Extraction\ExtractionPolicy::class);
    $queue = app(\App\Extraction\ReviewQueue::class);

    expect($policy->decide($contributor, $extraction))->toBeFalse()
        ->and($policy->view($contributor, $extraction))->toBeFalse()
        ->and($queue->count($contributor, $this->realm))->toBe(0)
        ->and($policy->decide($admin, $extraction))->toBeTrue()
        ->and($queue->count($admin, $this->realm))->toBe(1)
        ->and($policy->decide($globalAdmin, $extraction))->toBeTrue();
    expect(fn () => app(ExtractionReview::class)->approve($contributor, $extraction->items()->first()))->toThrow(AuthorizationException::class);
});

it('closes the corrected fact at its end when an admin approves the closure, with the note as source', function () {
    $extraction = app(FactCorrections::class)->correct($this->member, $this->realm, ($this->edge)('Bas'), CorrectionKind::End, 'Moved out.', CarbonImmutable::parse('2026-04-01'));
    $admin = correctingMember($this->realm, null, RealmRole::RealmAdmin);

    app(ExtractionReview::class)->approve($admin, $extraction->items()->first());

    $edge = correctedEdge(($this->edge)('Bas'));
    $amendment = GraphAmendment::query()->where('edge_id', ($this->edge)('Bas'))->sole();
    expect(CarbonImmutable::parse($edge['valid_to'])->toDateString())->toBe('2026-04-01')
        ->and($amendment->source_note_id)->toBe($extraction->note_id)
        ->and($amendment->kind)->toBe(\App\Graph\GraphAmendmentKind::Close)
        ->and($extraction->refresh()->status)->toBe(ExtractionStatus::Reviewed)
        ->and(\App\Models\NoteFact::where('note_id', $extraction->note_id)->count())->toBe(0);
});

it('replaces the fact: the old edge closes and the correction edge has the note as source, also after a rebuild', function () {
    $old = ($this->edge)('Bas');
    $extraction = app(FactCorrections::class)->correct($this->member, $this->realm, $old, CorrectionKind::Replace, 'I live in Amsterdam now.', CarbonImmutable::parse('2026-04-01'), ['name' => 'Amsterdam']);
    $admin = correctingMember($this->realm, null, RealmRole::RealmAdmin);
    $review = app(ExtractionReview::class);

    $review->approve($admin, $extraction->items()->where('key', 'c1')->sole());
    $review->approve($admin, $extraction->items()->where('key', 'e1')->sole());

    $check = function () use ($extraction, $old) {
        $new = $this->graph()->run("MATCH (p {id: \$bas})-[r:LIVES_IN]->(a:Place {name: 'Amsterdam'}) RETURN r.id AS id, r.source_note_id AS note, toString(r.valid_from) AS vf, r.valid_to AS vt, r.author_id AS author", ['bas' => ($this->id)('Bas')]);
        expect($new)->toHaveCount(1)
            ->and($new->first()->get('note'))->toBe($extraction->note_id)
            ->and($new->first()->get('author'))->toBe($this->member->id)
            ->and(CarbonImmutable::parse($new->first()->get('vf'))->toDateString())->toBe('2026-04-01')
            ->and($new->first()->get('vt'))->toBeNull()
            ->and(CarbonImmutable::parse(correctedEdge($old)['valid_to'])->toDateString())->toBe('2026-04-01')
            ->and($this->graph()->run("MATCH (n:Person {name: 'Bas'}) RETURN count(n) AS c")->first()->get('c'))->toBe(1);
    };

    $check();
    app(GraphRebuilder::class)->rebuild($this->realm);
    $check();
});

it('replaces with a picked node and refuses the edge before the closure is approved', function () {
    $old = ($this->edge)('Bas');
    $extraction = app(FactCorrections::class)->correct($this->member, $this->realm, $old, CorrectionKind::Replace, 'Leiden now.', target: ['id' => ($this->id)('Leiden')]);
    $admin = correctingMember($this->realm, null, RealmRole::RealmAdmin);
    $review = app(ExtractionReview::class);

    expect(fn () => $review->approve($admin, $extraction->items()->where('key', 'e1')->sole()))->toThrow(ReviewDecisionRefused::class);

    $review->approveAll($admin, $extraction);

    expect($this->graph()->run('MATCH ({id: $bas})-[r:LIVES_IN]->({id: $leiden}) WHERE r.valid_to IS NULL RETURN r', ['bas' => ($this->id)('Bas'), 'leiden' => ($this->id)('Leiden')]))->toHaveCount(1)
        ->and(correctedEdge($old)['valid_to'])->not->toBeNull()
        ->and($extraction->refresh()->status)->toBe(ExtractionStatus::Reviewed);
});

it('leaves the fact as it was when the closure is rejected, and rejects the replacing edge with it', function () {
    $extraction = app(FactCorrections::class)->correct($this->member, $this->realm, ($this->edge)('Bas'), CorrectionKind::Replace, 'Leiden now.', target: ['id' => ($this->id)('Leiden')]);
    $admin = correctingMember($this->realm, null, RealmRole::RealmAdmin);

    app(ExtractionReview::class)->reject($admin, $extraction->items()->where('key', 'c1')->sole());

    expect(correctedEdge(($this->edge)('Bas'))['valid_to'])->toBeNull()
        ->and($extraction->items()->where('key', 'e1')->sole()->status)->toBe(ExtractionItemStatus::Rejected)
        ->and($extraction->refresh()->status)->toBe(ExtractionStatus::Reviewed)
        ->and(GraphAmendment::count())->toBe(0);
});

it('refuses the approval when the fact was closed meanwhile and keeps the closure proposed', function () {
    $extraction = app(FactCorrections::class)->correct($this->member, $this->realm, ($this->edge)('Bas'), CorrectionKind::End, 'Gone.', CarbonImmutable::parse('2026-04-01'));
    $admin = correctingMember($this->realm, null, RealmRole::RealmAdmin);
    app(GraphAmendments::class)->close($admin, $this->realm, ($this->edge)('Bas'), CarbonImmutable::parse('2026-02-01'));

    expect(fn () => app(ExtractionReview::class)->approve($admin, $extraction->items()->first()))->toThrow(ReviewDecisionRefused::class)
        ->and($extraction->items()->first()->status)->toBe(ExtractionItemStatus::Proposed);
});

it('refuses to edit a correction item', function () {
    $extraction = app(FactCorrections::class)->correct($this->member, $this->realm, ($this->edge)('Bas'), CorrectionKind::Replace, 'Leiden now.', target: ['id' => ($this->id)('Leiden')]);
    $admin = correctingMember($this->realm, null, RealmRole::RealmAdmin);

    expect(fn () => app(ExtractionReview::class)->edit($admin, $extraction->items()->where('key', 'c1')->sole(), ['type' => 'LIKES']))->toThrow(ReviewDecisionRefused::class)
        ->and(fn () => app(ExtractionReview::class)->edit($admin, $extraction->items()->where('key', 'e1')->sole(), ['type' => 'LIKES']))->toThrow(ReviewDecisionRefused::class);
});

it('shows the closure and the replacing fact on the review screen without an edit form, and approves the closure there', function () {
    $this->withoutVite();
    $extraction = app(FactCorrections::class)->correct($this->member, $this->realm, ($this->edge)('Bas'), CorrectionKind::Replace, 'I live in Amsterdam now.', CarbonImmutable::parse('2026-04-01'), ['name' => 'Amsterdam']);
    $admin = correctingMember($this->realm, null, RealmRole::RealmAdmin);
    app(\App\Realms\ActiveRealmSwitcher::class)->switch($admin, $this->realm);
    $closure = $extraction->items()->where('key', 'c1')->sole();
    $edge = $extraction->items()->where('key', 'e1')->sole();

    $response = $this->actingAs($admin->refresh())->get(route('review.show', $extraction))->assertOk();
    $response->assertSeeText('Close Bas LIVES_IN Utrecht')
        ->assertSeeText('Bas LIVES_IN Amsterdam')
        ->assertSeeText('new Place')
        ->assertSee(route('review.items.approve', [$extraction, $closure]), false)
        ->assertDontSee(route('review.items.edit', [$extraction, $closure]), false)
        ->assertDontSee(route('review.items.edit', [$extraction, $edge]), false);

    $this->actingAs($admin)->post(route('review.items.approve', [$extraction, $closure]))->assertRedirect(route('review.show', $extraction));

    expect($closure->refresh()->status)->toBe(ExtractionItemStatus::Approved);
});

it('offers Correct on the person page and a correction form for facts about the member only', function () {
    $this->withoutVite();
    app(\App\Realms\ActiveRealmSwitcher::class)->switch($this->member, $this->realm);
    app(\App\Realms\ActiveRealmSwitcher::class)->switch($this->author, $this->realm);
    $form = route('graph.facts.correct', ($this->edge)('Bas'));

    $this->actingAs($this->member->refresh())->get('/graph/people/'.($this->id)('Bas'))->assertSee($form, false)->assertSeeText('Correct');
    $this->actingAs($this->author->refresh())->get('/graph/people/'.($this->id)('Bas'))->assertDontSee($form, false);

    $this->actingAs($this->member)->get($form)->assertOk()
        ->assertSeeText('Bas LIVES_IN Utrecht')
        ->assertSee('name="kind"', false)
        ->assertSee('name="valid_to"', false)
        ->assertSee('data-node-picker', false)
        ->assertSee('data-label="Place"', false)
        ->assertSee('name="target_name"', false)
        ->assertSee('name="text"', false);
    $this->actingAs($this->author)->get($form)->assertForbidden();
});

it('submits an end and a replace correction from the form', function () {
    app(\App\Realms\ActiveRealmSwitcher::class)->switch($this->member, $this->realm);
    $url = route('graph.facts.correct.store', ($this->edge)('Bas'));

    $this->actingAs($this->member->refresh())->post($url, ['kind' => 'end', 'valid_to' => '2026-04-01', 'text' => 'Moved out.'])
        ->assertRedirect('/graph/people/'.($this->id)('Bas'))->assertSessionHas('status');
    $this->actingAs($this->member)->post($url, ['kind' => 'replace', 'target_name' => 'Amsterdam', 'text' => 'I live in Amsterdam.'])->assertRedirect();

    expect(Extraction::count())->toBe(2)
        ->and(Extraction::latest('id')->first()->items()->where('key', 'e1')->sole()->proposal['ends']['to']['name'])->toBe('Amsterdam');
});

it('reports a missing explanation, kind or replace target as errors', function () {
    app(\App\Realms\ActiveRealmSwitcher::class)->switch($this->member, $this->realm);
    $url = route('graph.facts.correct.store', ($this->edge)('Bas'));

    $this->actingAs($this->member->refresh())->post($url, ['kind' => 'end'])->assertSessionHasErrors('text');
    $this->actingAs($this->member)->post($url, ['kind' => 'other', 'text' => 'x'])->assertSessionHasErrors('kind');
    $this->actingAs($this->member)->post($url, ['kind' => 'replace', 'text' => 'x'])->assertSessionHasErrors('target_name');
    $this->actingAs($this->author)->post($url, ['kind' => 'end', 'text' => 'x'])->assertForbidden();

    expect(Extraction::count())->toBe(0);
});

/**
 * Replace the member's partner Jan with the given partner through a reviewed closure, returning the correction extraction after the closure is approved.
 */
function replacePartner(string $type, string $newPartner): Extraction
{
    $test = test();
    $edge = $test->graph()->run("MATCH ({id: \$bas})-[r:`{$type}`]->({name: 'Jan'}) RETURN r.id AS id", ['bas' => ($test->id)('Bas')])->first()->get('id');
    $extraction = app(FactCorrections::class)->correct($test->member, $test->realm, $edge, CorrectionKind::Replace, 'Not Jan any more.', target: ['id' => ($test->id)($newPartner)]);
    app(ExtractionReview::class)->approve($test->admin, $extraction->items()->where('key', 'c1')->sole());

    return $extraction;
}

it('closes the new partner\'s own open partner fact when a replacing PARTNER_OF is approved, and lists it before approval', function () {
    $this->travelTo(CarbonImmutable::parse('2025-02-01T12:00:00Z'));
    app(ManualEntry::class)->addFact($this->author, $this->realm, ($this->id)('Bas'), 'PARTNER_OF', ['label' => 'Person', 'name' => 'Jan']);
    app(ManualEntry::class)->addFact($this->author, $this->realm, ($this->id)('Eva'), 'PARTNER_OF', ($this->id)('Jan'));
    $this->travelBack();
    $evaJan = $this->graph()->run('MATCH ({id: $eva})-[r:PARTNER_OF]->() RETURN r.id AS id', ['eva' => ($this->id)('Eva')])->first()->get('id');
    $this->admin = correctingMember($this->realm, null, RealmRole::RealmAdmin);

    $extraction = replacePartner('PARTNER_OF', 'Eva');
    $edge = $extraction->items()->where('key', 'e1')->sole();

    expect(array_column($edge->closes, 'id'))->toBe([$evaJan]);

    app(ExtractionReview::class)->approve($this->admin, $edge);

    $amendment = GraphAmendment::query()->where('edge_id', $evaJan)->sole();
    expect(correctedEdge($evaJan)['valid_to'])->not->toBeNull()
        ->and($amendment->source_note_id)->toBe($extraction->note_id)
        ->and($this->graph()->run('MATCH ({id: $bas})-[r:PARTNER_OF]-({id: $eva}) WHERE r.valid_to IS NULL RETURN r', ['bas' => ($this->id)('Bas'), 'eva' => ($this->id)('Eva')]))->toHaveCount(1);
});

it('closes nothing extra when the replaced fact is of a type that is not single', function () {
    $this->travelTo(CarbonImmutable::parse('2025-02-01T12:00:00Z'));
    app(ManualEntry::class)->addFact($this->author, $this->realm, ($this->id)('Bas'), 'SIBLING_OF', ['label' => 'Person', 'name' => 'Jan']);
    app(ManualEntry::class)->addFact($this->author, $this->realm, ($this->id)('Eva'), 'SIBLING_OF', ($this->id)('Jan'));
    $this->travelBack();
    $this->admin = correctingMember($this->realm, null, RealmRole::RealmAdmin);

    $extraction = replacePartner('SIBLING_OF', 'Eva');
    $edge = $extraction->items()->where('key', 'e1')->sole();
    app(ExtractionReview::class)->approve($this->admin, $edge);

    expect($edge->closes)->toBe([])
        ->and(GraphAmendment::count())->toBe(1)
        ->and($this->graph()->run('MATCH ({id: $eva})-[r:SIBLING_OF]->({id: $jan}) WHERE r.valid_to IS NULL RETURN r', ['eva' => ($this->id)('Eva'), 'jan' => ($this->id)('Jan')]))->toHaveCount(1);
});

it('does not close a partner fact the correcting member cannot see, even when the reviewing admin can', function () {
    $this->travelTo(CarbonImmutable::parse('2025-02-01T12:00:00Z'));
    app(ManualEntry::class)->addFact($this->author, $this->realm, ($this->id)('Bas'), 'PARTNER_OF', ['label' => 'Person', 'name' => 'Jan']);
    app(ManualEntry::class)->addFact($this->author, $this->realm, ($this->id)('Eva'), 'PARTNER_OF', ($this->id)('Jan'), NoteVisibility::Private);
    $this->travelBack();
    $evaJan = $this->graph()->run('MATCH ({id: $eva})-[r:PARTNER_OF]->() RETURN r.id AS id', ['eva' => ($this->id)('Eva')])->first()->get('id');
    $this->admin = correctingMember($this->realm, null, RealmRole::RealmAdmin);

    $extraction = replacePartner('PARTNER_OF', 'Eva');
    $edge = $extraction->items()->where('key', 'e1')->sole();
    app(ExtractionReview::class)->approve($this->admin, $edge);

    expect($edge->closes)->toBe([])
        ->and(correctedEdge($evaJan)['valid_to'])->toBeNull()
        ->and(GraphAmendment::query()->where('edge_id', $evaJan)->count())->toBe(0);
});
