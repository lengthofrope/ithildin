<?php

use App\Graph\ManualEntry;
use App\Models\MergeCandidate;
use App\Models\Realm;
use App\Models\User;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

beforeEach(function () {
    $this->admin = User::factory()->globalAdmin()->create();
    $this->a = Realm::factory()->create(['name' => 'Family']);
    $this->b = Realm::factory()->create(['name' => 'Music']);

    foreach ([$this->a, $this->b] as $realm) {
        app(ManualEntry::class)->addPerson($this->admin, $realm, 'Jan');
        app(ManualEntry::class)->addPerson($this->admin, $realm, 'jan ');
    }
});

it('checks every realm and reports the new pairs per realm', function () {
    $this->artisan('ithildin:duplicate-check')
        ->expectsOutput('Family: 1 new merge candidates')
        ->expectsOutput('Music: 1 new merge candidates')
        ->assertSuccessful();

    expect(MergeCandidate::count())->toBe(2);
});

it('checks one realm when given its id', function () {
    $this->artisan("ithildin:duplicate-check {$this->b->id}")->assertSuccessful();

    expect(MergeCandidate::query()->sole()->realm_id)->toBe($this->b->id);
});

it('fails for an unknown or non numeric realm', function () {
    $this->artisan('ithildin:duplicate-check 999')->assertFailed();
    $this->artisan('ithildin:duplicate-check abc')->assertFailed();
});

it('is scheduled daily at 03:30', function () {
    $event = collect(app(Schedule::class)->events())
        ->first(fn (Event $event) => str_contains($event->command, 'ithildin:duplicate-check'));

    expect($event)->not->toBeNull()->and($event->expression)->toBe('30 3 * * *');
});
