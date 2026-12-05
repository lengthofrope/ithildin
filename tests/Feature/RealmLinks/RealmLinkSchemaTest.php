<?php

use App\Models\Realm;
use App\Models\RealmLink;
use App\Models\SameAsProposal;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->admin = User::factory()->create(['is_global_admin' => true]);
    $this->a = Realm::factory()->create();
    $this->b = Realm::factory()->create();
});

it('stores a link between two realms with who linked them and when', function () {
    $link = RealmLink::create(['realm_a_id' => $this->a->id, 'realm_b_id' => $this->b->id, 'linked_by' => $this->admin->id, 'linked_at' => now()]);

    expect($link->refresh()->realmA->is($this->a))->toBeTrue()
        ->and($link->realmB->is($this->b))->toBeTrue()
        ->and($link->linkedBy->is($this->admin))->toBeTrue()
        ->and($link->isActive())->toBeTrue();
});

it('refuses a second active link between the same realms', function () {
    RealmLink::create(['realm_a_id' => $this->a->id, 'realm_b_id' => $this->b->id, 'linked_by' => $this->admin->id, 'linked_at' => now()]);

    RealmLink::create(['realm_a_id' => $this->a->id, 'realm_b_id' => $this->b->id, 'linked_by' => $this->admin->id, 'linked_at' => now()]);
})->throws(QueryException::class);

it('allows linking again after an unlink', function () {
    RealmLink::create(['realm_a_id' => $this->a->id, 'realm_b_id' => $this->b->id, 'linked_by' => $this->admin->id, 'linked_at' => now(), 'unlinked_by' => $this->admin->id, 'unlinked_at' => now()]);

    $again = RealmLink::create(['realm_a_id' => $this->a->id, 'realm_b_id' => $this->b->id, 'linked_by' => $this->admin->id, 'linked_at' => now()]);

    expect($again->isActive())->toBeTrue()->and(RealmLink::count())->toBe(2);
});

it('refuses a link whose realms are not in id order or the same realm', function (string $which) {
    [$first, $second] = $which === 'reversed' ? [$this->b->id, $this->a->id] : [$this->a->id, $this->a->id];

    RealmLink::create(['realm_a_id' => $first, 'realm_b_id' => $second, 'linked_by' => $this->admin->id, 'linked_at' => now()]);
})->with(['reversed', 'same'])->throws(QueryException::class);

it('stores one proposal per node pair of a link', function () {
    $link = RealmLink::create(['realm_a_id' => $this->a->id, 'realm_b_id' => $this->b->id, 'linked_by' => $this->admin->id, 'linked_at' => now()]);
    $attributes = ['realm_link_id' => $link->id, 'node_a_id' => 'p-a', 'node_b_id' => 'p-b', 'label' => 'Person', 'name_a' => 'Bas', 'name_b' => 'Bas'];

    $proposal = SameAsProposal::create($attributes);

    expect($proposal->refresh()->status)->toBe(SameAsProposal::OPEN)
        ->and($proposal->link->is($link))->toBeTrue()
        ->and($link->proposals)->toHaveCount(1);

    SameAsProposal::create($attributes);
})->throws(QueryException::class);
