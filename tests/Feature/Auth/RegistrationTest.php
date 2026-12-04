<?php

use App\Models\User;

test('the registration page does not exist', function () {
    $this->get('/register')->assertNotFound();
});

test('posting a registration returns 404 and creates no user', function () {
    $this->post('/register', [
        'username' => 'intruder',
        'password' => 'correct horse battery staple',
        'password_confirmation' => 'correct horse battery staple',
    ])->assertNotFound();

    expect(User::query()->where('username', 'intruder')->exists())->toBeFalse();
});
