<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('is subject-only only while the user has neither a username nor a password', function (?string $username, ?string $password, bool $expected) {
    $user = User::factory()->create(['username' => $username, 'password' => $password]);

    expect($user->isSubjectOnly())->toBe($expected);
})->with([
    'no credentials' => [null, null, true],
    'username only' => ['subject-only-test', null, false],
    'password only' => [null, 'a-long-password-1', false],
    'both' => ['subject-only-test', 'a-long-password-1', false],
]);

it('selects subject-only users through the same condition', function () {
    $subject = User::factory()->create(['username' => null, 'password' => null]);
    User::factory()->create(['username' => 'subject-only-test', 'password' => null]);
    User::factory()->create(['username' => null, 'password' => 'a-long-password-1']);

    expect(User::subjectOnly()->pluck('id')->all())->toBe([$subject->id]);
});
