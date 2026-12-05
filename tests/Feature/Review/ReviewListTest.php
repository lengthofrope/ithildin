<?php

use App\Extraction\ExtractionStatus;
use App\Models\Realm;
use App\Realms\RealmRole;
use App\Extraction\ExtractNote;
use App\Models\Extraction;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ReviewScreens;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    $this->realm = Realm::factory()->create();
});

it('requires a signed-in user', function () {
    $this->get('/review')->assertRedirect('/login');
});

it('lists the notes with open proposals newest first, only those the user may review', function () {
    $user = ReviewScreens::member($this->realm);
    $other = ReviewScreens::member($this->realm);
    $this->travel(-2)->hours();
    ReviewScreens::extraction($user, $this->realm, text: 'Older note');
    $this->travelBack();
    ReviewScreens::extraction($user, $this->realm, text: 'Newer note');
    ReviewScreens::extraction($other, $this->realm, text: 'Foreign note');
    ReviewScreens::extraction($user, $this->realm, ExtractionStatus::Reviewed, text: 'Reviewed note');

    $this->actingAs($user)->get('/review')
        ->assertOk()
        ->assertSeeInOrder(['Newer note', 'Older note'])
        ->assertDontSee('Foreign note')
        ->assertDontSee('Reviewed note');
});

it('lets a realm admin see the open proposals of every author', function () {
    $author = ReviewScreens::member($this->realm);
    $admin = ReviewScreens::member($this->realm, RealmRole::RealmAdmin);
    ReviewScreens::extraction($author, $this->realm, text: 'Authors note');

    $this->actingAs($admin)->get('/review')->assertOk()->assertSee('Authors note');
});

it('lists failed extractions with their reason and a re-queue button', function () {
    $user = ReviewScreens::member($this->realm);
    $failed = ReviewScreens::extraction($user, $this->realm, ExtractionStatus::Failed, 'Failing note', 'The model timed out');

    $this->actingAs($user)->get('/review')
        ->assertOk()
        ->assertSee('Failing note')
        ->assertSee('The model timed out')
        ->assertSee(route('review.requeue', $failed), false);
});

it('shows an empty state without proposals', function () {
    $this->actingAs(ReviewScreens::member($this->realm))->get('/review')->assertOk()->assertSee('Nothing to review');
});

it('re-queues a failed extraction: a new queued extraction, the failed one superseded and the job dispatched', function () {
    Queue::fake();
    $user = ReviewScreens::member($this->realm);
    $failed = ReviewScreens::extraction($user, $this->realm, ExtractionStatus::Failed, error: 'The model timed out');

    $this->actingAs($user)->post(route('review.requeue', $failed))->assertRedirect(route('review.index'));

    expect($failed->refresh()->status)->toBe(ExtractionStatus::Superseded);
    $new = Extraction::query()->where('note_id', $failed->note_id)->where('id', '!=', $failed->id)->sole();
    expect($new->status)->toBe(ExtractionStatus::Queued);
    Queue::assertPushed(ExtractNote::class, fn (ExtractNote $job) => $job->extractionId === $new->id);
});

it('keeps a re-queue whose dispatch fails listed as failed with the reason', function () {
    Exceptions::fake();
    $user = ReviewScreens::member($this->realm);
    $failed = ReviewScreens::extraction($user, $this->realm, ExtractionStatus::Failed, error: 'The model timed out');
    $this->mock(Dispatcher::class)->shouldReceive('dispatch')->andThrow(new RuntimeException('redis down'));

    $this->actingAs($user)->post(route('review.requeue', $failed))->assertRedirect(route('review.index'));

    $new = Extraction::query()->where('note_id', $failed->note_id)->where('id', '!=', $failed->id)->sole();
    expect($failed->refresh()->status)->toBe(ExtractionStatus::Superseded)
        ->and($new->status)->toBe(ExtractionStatus::Failed)
        ->and($new->error)->toBe('redis down');
    Exceptions::assertReported(RuntimeException::class);
});

it('keeps the failed extraction listed when the new extraction cannot be created', function () {
    Exceptions::fake();
    $user = ReviewScreens::member($this->realm);
    $failed = ReviewScreens::extraction($user, $this->realm, ExtractionStatus::Failed, error: 'The model timed out');
    Extraction::creating(fn () => throw new RuntimeException('database full'));

    $this->actingAs($user)->post(route('review.requeue', $failed));

    expect($failed->refresh()->status)->toBe(ExtractionStatus::Failed)
        ->and(Extraction::query()->where('note_id', $failed->note_id)->count())->toBe(1);
});

it('refuses to re-queue the failed extraction of another author or one that is not failed', function () {
    Queue::fake();
    $user = ReviewScreens::member($this->realm);
    $other = ReviewScreens::member($this->realm);
    $foreign = ReviewScreens::extraction($other, $this->realm, ExtractionStatus::Failed);
    $proposed = ReviewScreens::extraction($user, $this->realm);

    $this->actingAs($user)->post(route('review.requeue', $foreign))->assertForbidden();
    $this->actingAs($user)->post(route('review.requeue', $proposed))->assertSessionHasErrors('review');

    expect(Extraction::count())->toBe(2);
    Queue::assertNothingPushed();
});
