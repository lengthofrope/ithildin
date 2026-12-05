<?php

use App\Models\Realm;
use App\Models\User;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('styles the name and relation inputs of the add-person and invite forms with the form classes', function (string $field) {
    $admin = User::factory()->create();
    app(MembershipManager::class)->add($admin, Realm::factory()->create(), RealmRole::RealmAdmin);

    $html = $this->actingAs($admin)->get('/admin/users')->assertOk()->getContent();

    foreach (['subject', 'invite'] as $form) {
        expect($html)->toMatch('/<input class="form__input" id="'.$form.'-'.$field.'" name="'.$field.'"/');
    }
    expect($html)->toContain('<select class="form__input" id="invite-role"')
        ->and($html)->toContain('<label class="form__label" for="invite-'.$field.'">');
})->with(['name', 'relation']);
