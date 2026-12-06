<?php

use App\Extraction\ExtractionStatus;
use App\Models\MergeCandidate;
use App\Models\Note;
use App\Models\Realm;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\ReviewScreens;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withoutVite();
    $this->realm = Realm::factory()->create(['name' => 'Music']);
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * The text of one counter on the home page, whitespace collapsed, or null when it is not rendered.
 */
function counterText(string $html, string $name): ?string
{
    if (! preg_match('/<a[^>]*data-counter="'.$name.'".*?<\/a>/s', $html, $match)) {
        return null;
    }

    return trim(preg_replace('/\s+/', ' ', strip_tags($match[0])));
}

test('the greeting follows the time of day in the app timezone', function (string $time, string $greeting) {
    Carbon::setTestNow(Carbon::parse($time, 'UTC'));
    $user = ReviewScreens::member($this->realm);

    $this->actingAs($user)->get('/')->assertOk()->assertSee($greeting.', '.$user->name);
})->with([
    ['2026-12-05 08:00:00', 'Good morning'],
    ['2026-12-05 14:00:00', 'Good afternoon'],
    ['2026-12-05 21:00:00', 'Good evening'],
]);

test('the lede names the realm with its note and member counts', function () {
    $user = ReviewScreens::member($this->realm);
    ReviewScreens::member($this->realm);
    Note::factory()->count(3)->create(['realm_id' => $this->realm->id, 'author_id' => $user->id]);

    $html = $this->actingAs($user)->get('/')->assertOk()->getContent();

    expect(preg_replace('/\s+/', ' ', strip_tags($html)))->toContain('Music · 3 notes · 2 members');
});

test('Ask and recent notes are in the main column and the counters and the note form in the aside', function () {
    $user = ReviewScreens::member($this->realm);
    Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $user->id, 'text' => 'Recent thing']);

    $html = $this->actingAs($user)->get('/')->assertOk()->getContent();
    [$main, $aside] = explode('<aside class="page__aside">', $html);

    expect($main)->toContain('action="'.route('ask.store').'"')->toContain('data-recent-notes')->toContain('Recent thing')
        ->and($aside)->toContain('data-counter="review"')->toContain('data-capture-form')
        ->and($main)->not->toContain('data-counter')->not->toContain('data-capture-form')
        ->and($aside)->not->toContain('action="'.route('ask.store').'"');
});

test('Ask comes before the recent notes in the main column', function () {
    $user = ReviewScreens::member($this->realm);

    $html = $this->actingAs($user)->get('/')->assertOk()->getContent();

    expect(strpos($html, 'id="home-ask-title"'))->toBeLessThan(strpos($html, 'id="recent-title"'));
});

test('a reader sees the read-only notice in the aside and Ask in the main column', function () {
    $user = ReviewScreens::member($this->realm, RealmRole::ReaderAll);

    $html = $this->actingAs($user)->get('/')->assertOk()->getContent();
    [$main, $aside] = explode('<aside class="page__aside">', $html);

    expect($main)->toContain('action="'.route('ask.store').'"')
        ->and($aside)->toContain('Your role in this realm is read-only.')
        ->and($html)->not->toContain('data-capture-form');
});

test('the counters count what the user may review, what is extracting and open merge candidates', function () {
    $admin = ReviewScreens::member($this->realm, RealmRole::RealmAdmin);
    ReviewScreens::extraction($admin, $this->realm, ExtractionStatus::Proposed);
    ReviewScreens::extraction($admin, $this->realm, ExtractionStatus::Proposed);
    ReviewScreens::extraction($admin, $this->realm, ExtractionStatus::Queued);
    ReviewScreens::extraction($admin, $this->realm, ExtractionStatus::Running);
    ReviewScreens::extraction(ReviewScreens::member($this->realm), $this->realm, ExtractionStatus::Running);
    foreach (['open', 'open', 'dismissed'] as $i => $status) {
        MergeCandidate::create(['realm_id' => $this->realm->id, 'node_a_id' => "a$i", 'node_b_id' => "b$i", 'label' => 'Person', 'name_a' => 'A', 'name_b' => 'B', 'reason' => 'name', 'status' => $status]);
    }

    $html = $this->actingAs($admin)->get('/')->assertOk()->getContent();

    expect(counterText($html, 'review'))->toBe('2 Notes to review')
        ->and(counterText($html, 'extracting'))->toBe('2 Extracting')
        ->and(counterText($html, 'merge'))->toBe('2 Merge candidates');
    expect($html)->toContain('href="'.route('review.index').'"')->toContain('href="'.route('admin.merge-candidates.index').'"');
});

test('a contributor sees no merge candidate counter', function () {
    $user = ReviewScreens::member($this->realm);

    $html = $this->actingAs($user)->get('/')->assertOk()->getContent();

    expect(counterText($html, 'review'))->toBe('0 Notes to review')
        ->and(counterText($html, 'merge'))->toBeNull();
});

test('recent notes carry a status badge from the extraction and embedding state', function () {
    $user = ReviewScreens::member($this->realm);
    ReviewScreens::extraction($user, $this->realm, ExtractionStatus::Queued, 'Queued note');
    ReviewScreens::extraction($user, $this->realm, ExtractionStatus::Proposed, 'Proposed note');
    ReviewScreens::extraction($user, $this->realm, ExtractionStatus::Reviewed, 'Reviewed note');
    Note::factory()->create(['realm_id' => $this->realm->id, 'author_id' => $user->id, 'text' => 'Plain note']);

    $html = $this->actingAs($user)->get('/')->assertOk()->getContent();

    expect($html)->toContain('data-note-status="extracting"')
        ->toContain('data-note-status="needs-review"')
        ->toContain('data-note-status="in-graph"')
        ->toContain('data-note-status="embedding"');
});
