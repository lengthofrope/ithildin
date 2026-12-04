<?php

use App\Models\User;
use App\Security\RecoveryCodes;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('shows 10 newly generated recovery codes once', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->post('/account/security/recovery-codes')->assertOk();

    $codes = $response->viewData('codes');
    expect($codes)->toHaveCount(10);
    $response->assertSee($codes[0]);

    $this->get('/account/security/recovery-codes')
        ->assertOk()
        ->assertViewMissing('codes')
        ->assertDontSee($codes[0])
        ->assertViewHas('remaining', 10);
});

it('invalidates the earlier recovery codes when a signed-in user regenerates them', function () {
    $user = User::factory()->create();
    $old = $this->actingAs($user)->post('/account/security/recovery-codes')->viewData('codes');

    $new = $this->post('/account/security/recovery-codes')->viewData('codes');

    expect(app(RecoveryCodes::class)->use($user, $old[0]))->toBeFalse()
        ->and(app(RecoveryCodes::class)->use($user, $new[0]))->toBeTrue();
});

it('sends a guest away from recovery codes without generating any', function () {
    $this->get('/account/security/recovery-codes')->assertRedirect('/login');
    $this->post('/account/security/recovery-codes')->assertRedirect('/login');

    $this->assertDatabaseCount('recovery_codes', 0);
});
