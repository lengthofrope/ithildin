<?php

namespace Database\Factories;

use App\Models\Realm;
use App\Models\RealmMembership;
use App\Models\User;
use App\Realms\RealmRole;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RealmMembership>
 */
class RealmMembershipFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'realm_id' => Realm::factory(),
            'role' => RealmRole::ReaderOwn,
            'is_default' => false,
        ];
    }
}
