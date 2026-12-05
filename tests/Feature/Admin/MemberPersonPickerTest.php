<?php

use App\Graph\ManualEntry;
use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Realms\MemberAdministration;
use App\Realms\MembershipManager;
use App\Realms\RealmRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\RefreshesGraph;

uses(RefreshDatabase::class, RefreshesGraph::class);

/**
 * A realm with its admin, a member and a person node named Bas.
 *
 * @return array{0: Realm, 1: User, 2: User, 3: string}
 */
function pickerFixture(): array
{
    $realm = Realm::factory()->create();
    $admin = User::factory()->create();
    $member = User::factory()->create(['name' => 'Bas M']);
    app(MembershipManager::class)->add($admin, $realm, RealmRole::RealmAdmin);
    app(MembershipManager::class)->add($member, $realm, RealmRole::Contributor);
    $node = app(ManualEntry::class)->addPerson($admin, $realm, 'Bas')->payload['nodes'][0]['id'];

    return [$realm, $admin, $member, $node];
}

/**
 * The person node the member is linked to.
 */
function pickerLink(User $member, Realm $realm): ?string
{
    return RealmMembership::where('user_id', $member->id)->where('realm_id', $realm->id)->value('person_node_id');
}

it('links, relinks to a new person and unlinks through the member update route', function () {
    [$realm, $admin, $member, $node] = pickerFixture();
    $url = "/admin/users/members/{$member->id}";

    $this->actingAs($admin)->patch($url, ['person' => $node])->assertRedirect('/admin/users');
    expect(pickerLink($member, $realm))->toBe($node);

    $this->actingAs($admin)->patch($url, ['person' => 'new'])->assertRedirect('/admin/users');
    expect(pickerLink($member, $realm))->not->toBeNull()->not->toBe($node);

    $this->actingAs($admin)->patch($url, ['person' => ''])->assertRedirect('/admin/users');
    expect(pickerLink($member, $realm))->toBeNull();
});

it('shows the linked person and the picker on the member row', function () {
    [$realm, $admin, $member, $node] = pickerFixture();
    app(MemberAdministration::class)->linkPerson($admin, RealmMembership::where('user_id', $member->id)->first(), $node);

    $html = $this->actingAs($admin)->get('/admin/users')->assertOk()->getContent();

    expect($html)->toContain('id="person-'.$member->id.'"')
        ->and($html)->toMatch('/<option value="'.$node.'" selected>Bas<\/option>/')
        ->and($html)->toContain(__('New person with this name'));
});

it('shows a link error on the row of that member only', function () {
    [$realm, $admin, $member, $node] = pickerFixture();
    $other = User::factory()->create();
    app(MembershipManager::class)->add($other, $realm, RealmRole::Contributor);
    app(MemberAdministration::class)->linkPerson($admin, RealmMembership::where('user_id', $other->id)->first(), $node);

    $html = $this->actingAs($admin)->from('/admin/users')->followingRedirects()
        ->patch("/admin/users/members/{$member->id}", ['person' => $node])->assertOk()->getContent();

    expect($html)->toContain('id="person-error-'.$member->id.'"')
        ->and(substr_count($html, 'class="form__error"'))->toBe(1);
    expect(pickerLink($member, $realm))->toBeNull();
});

it('refuses a member changing their own link', function () {
    [$realm, $admin, $member, $node] = pickerFixture();

    $this->actingAs($member)->patch("/admin/users/members/{$member->id}", ['person' => $node])->assertForbidden();
    expect(pickerLink($member, $realm))->toBeNull();
});
