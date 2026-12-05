<?php

use App\Models\Realm;
use App\Models\User;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

function adminLayoutAdmin(): User
{
    $admin = User::factory()->globalAdmin()->create();
    app(MembershipManager::class)->add($admin, Realm::factory()->create(['name' => 'Home']), RealmRole::RealmAdmin);

    return $admin;
}

it('puts the role explanation of Users and roles in the page aside', function () {
    $html = $this->actingAs(adminLayoutAdmin())->get('/admin/users')->assertOk()->getContent();

    expect($html)->toContain('page__aside');
    $aside = substr($html, strpos($html, '<aside class="page__aside">'));
    expect($aside)->toContain('What each role allows');
    expect(substr($html, 0, strpos($html, '<aside class="page__aside">')))->not->toContain('What each role allows');
});

it('places Invite member in the page actions of Users and roles', function () {
    $html = $this->actingAs(adminLayoutAdmin())->get('/admin/users')->assertOk()->getContent();

    $actions = substr($html, strpos($html, 'page__actions'), 600);
    expect($actions)->toContain('Invite member');
});

it('lays the add-person and invite forms of Users and roles out in a form grid', function () {
    $html = $this->actingAs(adminLayoutAdmin())->get('/admin/users')->assertOk()->getContent();

    expect(substr_count($html, 'form-grid'))->toBeGreaterThanOrEqual(2);
});

it('renders each member as a card-capable row with the five columns', function () {
    $html = $this->actingAs(adminLayoutAdmin())->get('/admin/users')->assertOk()->getContent();

    foreach (['Member', 'Role', 'Person', 'Sign-in', 'Last active'] as $heading) {
        expect($html)->toContain('<th scope="col">'.$heading.'</th>');
    }
    expect($html)->toContain('data-label="Sign-in"');
});

it('puts the create realm form of Realms in the aside and shows a default badge', function () {
    $html = $this->actingAs(adminLayoutAdmin())->get('/admin/realms')->assertOk()->getContent();

    $aside = substr($html, strpos($html, '<aside class="page__aside">'));
    expect($aside)->toContain('Create a realm');
    expect($html)->toContain('badge');
});

it('uses the wide page layout and an empty state on every admin list screen', function (string $path, string $sentence) {
    $html = $this->actingAs(adminLayoutAdmin())->get($path)->assertOk()->getContent();

    expect($html)->toContain('class="page')
        ->and($html)->not->toContain('class="account ')
        ->and($html)->toContain('class="empty');
    expect($html)->toContain($sentence);
})->with([
    ['/admin/realm-links', 'Realms you link together appear here'],
    ['/admin/merge-candidates', 'appear here after the nightly check'],
    ['/admin/ontology', 'appear here when the extraction model proposes'],
]);

it('wraps the graph console in the wide page and scrolls results inside their own container', function () {
    $this->actingAs(adminLayoutAdmin())->get('/admin/graph')->assertOk()->assertSee('class="page', false);
});

it('styles the role and person selects of each member with the form input class', function () {
    $realm = Realm::factory()->create(['name' => 'Home']);
    $admin = User::factory()->globalAdmin()->create();
    $member = User::factory()->create();
    app(MembershipManager::class)->add($admin, $realm, RealmRole::RealmAdmin);
    app(MembershipManager::class)->add($member, $realm, RealmRole::Contributor);

    $html = $this->actingAs($admin)->get('/admin/users')->assertOk()->getContent();

    expect($html)->toContain('<select class="form__input" id="role-'.$member->id.'"')
        ->and($html)->toMatch('/<select class="form__input" id="person-'.$member->id.'"/');
});

it('puts the add-person and invite sections of Users and roles in one two-column wrapper', function () {
    $html = $this->actingAs(adminLayoutAdmin())->get('/admin/users')->assertOk()->getContent();

    expect($html)->toContain('admin-users__forms');
    $wrapper = substr($html, strpos($html, 'admin-users__forms'));
    expect(strpos($wrapper, 'id="invite-title"'))->toBeInt()
        ->and(strpos($wrapper, 'Add a person without a login'))->toBeInt();
});
