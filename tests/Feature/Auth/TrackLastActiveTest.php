<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('sets last_active_at on an authenticated request when it is empty', function () {
    $this->travelTo(now()->startOfSecond());
    $user = User::factory()->create(['last_active_at' => null]);

    $this->actingAs($user)->get('/offline')->assertOk();

    expect($user->fresh()->last_active_at->equalTo(now()))->toBeTrue();
});

it('refreshes last_active_at when it is older than 5 minutes', function () {
    $this->travelTo(now()->startOfSecond());
    $user = User::factory()->create(['last_active_at' => now()->subMinutes(6)]);

    $this->actingAs($user)->get('/offline')->assertOk();

    expect($user->fresh()->last_active_at->equalTo(now()))->toBeTrue();
});

it('leaves last_active_at alone when it is within 5 minutes', function () {
    $this->travelTo(now()->startOfSecond());
    $recent = now()->subMinutes(4)->startOfSecond();
    $user = User::factory()->create(['last_active_at' => $recent]);

    $this->actingAs($user)->get('/offline')->assertOk();

    expect($user->fresh()->last_active_at->equalTo($recent))->toBeTrue();
});

it('does not fail a guest request', function () {
    $this->get('/offline')->assertOk();
});
