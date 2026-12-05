<?php

use App\Realms\RealmColumnAudit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('seeds one switched-off global setting and the three sources disabled without a key', function () {
    expect(DB::table('enrichment_settings')->get(['enabled'])->map(fn ($row) => (bool) $row->enabled)->all())->toBe([false])
        ->and(DB::table('enrichment_sources')->orderBy('source')->get(['source', 'enabled', 'api_key'])->map(fn ($row) => [
            $row->source, (bool) $row->enabled, $row->api_key,
        ])->all())->toBe([
            ['discogs', false, null],
            ['musicbrainz', false, null],
            ['tmdb', false, null],
        ]);
});

it('keeps both settings tables global and the realm column rule intact', function () {
    expect(config('ithildin.global_tables'))->toContain('enrichment_settings', 'enrichment_sources')
        ->and(app(RealmColumnAudit::class)->violations())->toBe([]);
});
