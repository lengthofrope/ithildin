<?php

use App\Enrichment\EnrichmentSource;
use App\Enrichment\EnrichmentStatus;
use App\Models\Enrichment;
use App\Models\Realm;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('stores one enrichment per realm, node, source and external id', function () {
    $realm = Realm::factory()->create();
    $attributes = ['realm_id' => $realm->id, 'node_id' => 'w-1', 'label' => 'Work', 'source' => EnrichmentSource::Discogs, 'external_id' => '249504'];

    $enrichment = Enrichment::create($attributes);

    expect($enrichment->fresh()->status)->toBe(EnrichmentStatus::Queued)
        ->and($enrichment->fresh()->source)->toBe(EnrichmentSource::Discogs)
        ->and(Enrichment::create([...$attributes, 'realm_id' => Realm::factory()->create()->id])->exists)->toBeTrue()
        ->and(Enrichment::create([...$attributes, 'external_id' => '249505'])->exists)->toBeTrue();

    Enrichment::create($attributes);
})->throws(UniqueConstraintViolationException::class);

it('knows every enrichment status', function () {
    expect(array_map(fn (EnrichmentStatus $status) => $status->value, EnrichmentStatus::cases()))
        ->toBe(['queued', 'running', 'done', 'failed', 'not_found', 'skipped', 'removed']);
});
