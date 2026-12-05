<?php

use App\Enrichment\EnrichmentCallLog;
use App\Enrichment\EnrichmentSource;
use App\Enrichment\Exceptions\SourceUnavailable;
use App\Models\EnrichmentCall;
use App\Models\Realm;
use App\Realms\RealmColumnAudit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

it('keeps the call log realm-scoped', function () {
    expect(Schema::hasColumn('enrichment_calls', 'realm_id'))->toBeTrue()
        ->and(config('ithildin.global_tables'))->not->toContain('enrichment_calls')
        ->and(app(RealmColumnAudit::class)->violations())->toBe([]);
});

it('writes one row for a succeeded call', function () {
    $realm = Realm::factory()->create();

    app(EnrichmentCallLog::class)->write($realm, EnrichmentSource::Discogs, 'release', '249504', 200, 42);

    $call = EnrichmentCall::query()->sole();

    expect($call->realm_id)->toBe($realm->id)
        ->and($call->source)->toBe(EnrichmentSource::Discogs)
        ->and($call->operation)->toBe('release')
        ->and($call->external_id)->toBe('249504')
        ->and($call->status_code)->toBe(200)
        ->and($call->duration_ms)->toBe(42)
        ->and($call->succeeded)->toBeTrue()
        ->and($call->error_class)->toBeNull()
        ->and($call->error_message)->toBeNull()
        ->and($call->created_at)->not->toBeNull();
});

it('writes a failed call with the error class and message', function () {
    $realm = Realm::factory()->create();

    app(EnrichmentCallLog::class)->write(
        $realm,
        EnrichmentSource::Tmdb,
        'movie',
        '550',
        null,
        10_000,
        new SourceUnavailable('TMDB did not answer in time.'),
    );

    $call = EnrichmentCall::query()->sole();

    expect($call->status_code)->toBeNull()
        ->and($call->succeeded)->toBeFalse()
        ->and($call->error_class)->toBe(SourceUnavailable::class)
        ->and($call->error_message)->toBe('TMDB did not answer in time.');
});

it('never throws when the row cannot be written, and keeps the surrounding transaction usable', function () {
    $realm = Realm::factory()->create();

    DB::transaction(function () use ($realm) {
        app(EnrichmentCallLog::class)->write($realm, EnrichmentSource::Discogs, 'release', str_repeat('9', 300), 200, 5);
        app(EnrichmentCallLog::class)->write($realm, EnrichmentSource::Discogs, 'release', '1', 200, 5);
    });

    expect(EnrichmentCall::query()->pluck('external_id')->all())->toBe(['1']);
});
