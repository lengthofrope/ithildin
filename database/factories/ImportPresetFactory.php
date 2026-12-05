<?php

namespace Database\Factories;

use App\Models\ImportPreset;
use App\Models\Realm;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ImportPreset>
 */
class ImportPresetFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'realm_id' => Realm::factory(),
            'name' => fake()->unique()->words(2, true),
            'mapping' => [],
            'creator_id' => User::factory(),
        ];
    }
}
