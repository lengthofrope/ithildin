<?php

use App\Discovery\CommonNeighbourSuggestions;
use App\Discovery\InterestClusters;
use App\Models\DiscoverySuggestion;
use App\Models\InterestCluster;
use App\Models\Realm;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

require_once __DIR__.'/../../Fixtures/discovery/suggestions.php';

it('computes suggestions and clusters for every realm', function () {
    $scene = discoveryRealm();
    discoveryAlexAndSam($scene['note']);
    $other = Realm::factory()->create(['name' => 'Empty']);

    $this->artisan('ithildin:discover')
        ->expectsOutputToContain("{$scene['realm']->name}: 1 suggestions")
        ->expectsOutputToContain('Empty: 0 suggestions, 0 clusters')
        ->assertSuccessful();

    expect(DiscoverySuggestion::query()->where('realm_id', $scene['realm']->id)->count())->toBe(1)
        ->and($other->id)->not->toBe($scene['realm']->id);
});

it('runs one realm when given --realm and fails for an unknown or non numeric one', function () {
    $scene = discoveryRealm();
    discoveryAlexAndSam($scene['note']);
    $other = Realm::factory()->create();

    $this->artisan("ithildin:discover --realm={$other->id}")->assertSuccessful();
    expect(DiscoverySuggestion::count())->toBe(0);

    $this->artisan("ithildin:discover --realm={$scene['realm']->id}")->assertSuccessful();
    expect(DiscoverySuggestion::count())->toBe(1);

    $this->artisan('ithildin:discover --realm=999')->assertFailed();
    $this->artisan('ithildin:discover --realm=abc')->assertFailed();
});

it('keeps the old rows of a failing realm and still runs the other realms', function () {
    $scene = discoveryRealm();
    discoveryAlexAndSam($scene['note']);
    $failing = Realm::factory()->create(['name' => 'Broken']);
    DiscoverySuggestion::query()->create([
        'realm_id' => $failing->id, 'for_person_id' => 'old', 'via_person_id' => 'old', 'item_node_id' => 'old',
        'score' => 3, 'basis_edge_ids' => [], 'computed_at' => now()->subDay(),
    ]);
    $real = app(InterestClusters::class);
    $this->app->instance(InterestClusters::class, new class($real, $failing->id) extends InterestClusters {
        public function __construct(private InterestClusters $real, private int $failingRealm)
        {
        }

        public function compute(Realm $realm): \Illuminate\Support\Collection
        {
            if ($realm->id === $this->failingRealm) {
                throw new RuntimeException('Neo4j went away');
            }

            return $this->real->compute($realm);
        }
    });

    $this->artisan('ithildin:discover')
        ->expectsOutputToContain('Broken: Neo4j went away')
        ->assertFailed();

    expect(DiscoverySuggestion::query()->where('realm_id', $failing->id)->pluck('for_person_id')->all())->toBe(['old'])
        ->and(DiscoverySuggestion::query()->where('realm_id', $scene['realm']->id)->count())->toBe(1)
        ->and(InterestCluster::query()->where('realm_id', $failing->id)->count())->toBe(0);
});

it('is scheduled daily at 04:00', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn (Event $event) => str_contains($event->command, 'ithildin:discover'));

    expect($event)->not->toBeNull()->and($event->expression)->toBe('0 4 * * *');
});
