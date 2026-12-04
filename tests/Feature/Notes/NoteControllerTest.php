<?php

use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use App\Realms\ActiveRealmSwitcher;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

/**
 * A member with an active realm.
 *
 * @return array{0: User, 1: Realm}
 */
function memberInActiveRealm(): array
{
    $user = User::factory()->create();
    $realm = Realm::factory()->create();
    app(MembershipManager::class)->add($user, $realm, RealmRole::Contributor);
    app(ActiveRealmSwitcher::class)->switch($user, $realm);

    return [$user->refresh(), $realm];
}

it('requires authentication', function () {
    $this->postJson('/notes', ['text' => 'x'])->assertUnauthorized();
});

it('stores a form post in the active realm and redirects back with a status', function () {
    [$user, $realm] = memberInActiveRealm();

    $this->actingAs($user)->from('/')->post('/notes', ['text' => 'Hello'])
        ->assertRedirect('/')
        ->assertSessionHas('status');

    $note = Note::sole();
    expect($note->realm_id)->toBe($realm->id)->and($note->author_id)->toBe($user->id);
});

it('sends an invalid form post back with errors and creates nothing', function () {
    [$user] = memberInActiveRealm();

    $this->actingAs($user)->from('/')->post('/notes', ['text' => '   '])
        ->assertRedirect('/')
        ->assertSessionHasErrors('text');

    expect(Note::count())->toBe(0);
});

it('answers 201 for a new JSON note and 200 for a replay', function () {
    [$user, $realm] = memberInActiveRealm();
    $payload = ['client_id' => 'c-1', 'text' => 'Offline note', 'visibility' => 'private', 'realm_id' => $realm->id];

    $created = $this->actingAs($user)->postJson('/notes', $payload)->assertCreated();
    $replay = $this->actingAs($user)->postJson('/notes', [...$payload, 'text' => 'changed'])->assertOk();

    expect($replay->json('id'))->toBe($created->json('id'))
        ->and(Note::count())->toBe(1)
        ->and(Note::sole()->visibility)->toBe(NoteVisibility::Private);
});

it('answers 403 for a realm the user may not be in', function () {
    [$user] = memberInActiveRealm();
    $foreign = Realm::factory()->create();

    $this->actingAs($user)->postJson('/notes', ['text' => 'x', 'realm_id' => $foreign->id])->assertForbidden();

    expect(Note::count())->toBe(0);
});

it('answers 403 to a reader of the active realm and creates nothing', function (RealmRole $role, bool $json) {
    $reader = User::factory()->create();
    $realm = Realm::factory()->create();
    app(MembershipManager::class)->add($reader, $realm, $role);
    app(ActiveRealmSwitcher::class)->switch($reader, $realm);

    $response = $json
        ? $this->actingAs($reader->refresh())->postJson('/notes', ['text' => 'x', 'realm_id' => $realm->id])
        : $this->actingAs($reader->refresh())->from('/')->post('/notes', ['text' => 'x']);

    $response->assertForbidden();
    expect(Note::count())->toBe(0);
})->with([
    'reader_own' => [RealmRole::ReaderOwn],
    'reader_all' => [RealmRole::ReaderAll],
])->with([
    'JSON' => [true],
    'form post' => [false],
]);

it('answers 422 for invalid JSON input', function (array $payload) {
    [$user, $realm] = memberInActiveRealm();

    $this->actingAs($user)->postJson('/notes', ['realm_id' => $realm->id, ...$payload])->assertUnprocessable();

    expect(Note::count())->toBe(0);
})->with([
    'empty text' => [['text' => '']],
    'whitespace' => [['text' => "  \n"]],
    'unknown visibility' => [['text' => 'x', 'visibility' => 'public']],
    'unknown realm' => [['text' => 'x', 'realm_id' => 999999]],
]);

it('registers no update or delete route for notes', function () {
    $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($route) => str_starts_with($route->uri(), 'notes'));

    foreach ($routes as $route) {
        expect($route->methods())->not->toContain('PUT', 'PATCH', 'DELETE');
    }
    expect($routes)->not->toBeEmpty();
});
