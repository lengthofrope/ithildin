<?php

use App\Extraction\ExtractionStatus;
use App\Extraction\ExtractNote;
use App\Graph\GraphSchema;
use App\ModelProviders\Exceptions\ModelHttpError;
use App\ModelProviders\Exceptions\ModelTimeout;
use App\Models\Extraction;
use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    app(GraphSchema::class)->apply();
    $this->realm = Realm::factory()->create();
    $this->author = User::factory()->create();
    app(MembershipManager::class)->add($this->author, $this->realm, RealmRole::Contributor);
});

/**
 * A queued extraction of a fresh note in the test realm.
 */
function queuedExtraction(string $text = 'Anna likes Björk'): Extraction
{
    $note = Note::factory()->create(['realm_id' => test()->realm->id, 'author_id' => test()->author->id, 'text' => $text]);

    return Extraction::create(['note_id' => $note->id, 'realm_id' => $note->realm_id, 'status' => ExtractionStatus::Queued]);
}

it('runs on the extraction queue with three tries and a growing backoff', function () {
    $job = new ExtractNote(1);

    expect($job->queue)->toBe('extraction')
        ->and($job->tries)->toBe(3)
        ->and($job->backoff())->toBe([30, 120, 300])
        ->and($job->middleware())->toBe([]);
});

it('runs on the dedicated extraction connection with the extraction timeout', function () {
    $job = new ExtractNote(1);

    expect($job->connection)->toBe('redis-extraction')
        ->and($job->queue)->toBe('extraction')
        ->and($job->timeout)->toBe(config('ithildin.extraction.timeout'))
        ->and(config('queue.connections.redis-extraction.queue'))->toBe('extraction');
});

it('defaults the extraction timeout to two model calls plus a margin', function () {
    expect(config('ithildin.extraction.timeout'))->toBe(2 * config('ithildin.ollama.timeout') + 30);
});

it('redelivers an extraction only after its timeout has passed', function () {
    expect(config('queue.connections.redis-extraction.retry_after'))
        ->toBeGreaterThan(config('ithildin.extraction.timeout'));
});

it('extracts the queued extraction when the job runs', function () {
    $extraction = queuedExtraction();
    $this->fakeModels()->replyWith('{"nodes": [], "edges": [], "new_types": []}');

    (new ExtractNote($extraction->id))->handle(app(App\Extraction\Extractor::class));

    expect($extraction->fresh()->status)->toBe(ExtractionStatus::Reviewed);
});

it('lets a timeout or HTTP error fail the attempt so the queue retries it', function (Throwable $failure) {
    $extraction = queuedExtraction();
    $this->fakeModels()->failWith($failure);

    expect(fn () => (new ExtractNote($extraction->id))->handle(app(App\Extraction\Extractor::class)))->toThrow($failure::class);
    expect($extraction->fresh()->status)->toBe(ExtractionStatus::Running);
})->with([
    'timeout' => [new ModelTimeout('slow')],
    'HTTP error' => [new ModelHttpError(503, 'unavailable')],
]);

it('marks the extraction failed with the reason after the last attempt', function () {
    $extraction = queuedExtraction();

    (new ExtractNote($extraction->id))->failed(new ModelTimeout('The model did not answer within 120 seconds.'));

    expect($extraction->fresh()->status)->toBe(ExtractionStatus::Failed)
        ->and($extraction->fresh()->error)->toBe('The model did not answer within 120 seconds.');
});

it('does nothing for an extraction that no longer exists', function () {
    (new ExtractNote(999))->handle(app(App\Extraction\Extractor::class));
    (new ExtractNote(999))->failed(new ModelTimeout('slow'));

    expect($this->fakeModels()->chatRequests())->toBe([]);
});

it('releases a timed-out note for a later retry and goes on with the next note in the queue', function () {
    config()->set('queue.connections.redis-extraction', config('queue.connections.database'));
    $slow = queuedExtraction('Anna likes Björk');
    $next = queuedExtraction('Cas likes Dune');
    $this->fakeModels()->replyWith(new ModelTimeout('slow'), '{"nodes": [], "edges": [], "new_types": []}');
    ExtractNote::dispatch($slow->id);
    ExtractNote::dispatch($next->id);

    $before = now()->timestamp;
    Artisan::call('queue:work', ['connection' => 'redis-extraction', '--queue' => 'extraction', '--stop-when-empty' => true]);

    expect($next->fresh()->status)->toBe(ExtractionStatus::Reviewed)
        ->and($slow->fresh()->status)->toBe(ExtractionStatus::Running)
        ->and(DB::table('jobs')->where('queue', 'extraction')->count())->toBe(1)
        ->and(DB::table('jobs')->where('queue', 'extraction')->value('available_at'))->toBeGreaterThanOrEqual($before + 30);
});

it('leaves an extraction that already finished alone when its job runs again or gives up late', function (ExtractionStatus $status) {
    $extraction = queuedExtraction();
    $extraction->update(['status' => $status]);

    (new ExtractNote($extraction->id))->handle(app(App\Extraction\Extractor::class));
    (new ExtractNote($extraction->id))->failed(new ModelTimeout('slow'));

    expect($this->fakeModels()->chatRequests())->toBe([])
        ->and($extraction->fresh()->status)->toBe($status)
        ->and($extraction->fresh()->error)->toBeNull()
        ->and($extraction->items()->count())->toBe(0);
})->with([ExtractionStatus::Proposed, ExtractionStatus::Reviewed, ExtractionStatus::Failed, ExtractionStatus::Superseded]);
