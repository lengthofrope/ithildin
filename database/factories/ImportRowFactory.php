<?php

namespace Database\Factories;

use App\Imports\ImportRowStatus;
use App\Models\ImportBatch;
use App\Models\ImportRow;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ImportRow>
 */
class ImportRowFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $data = ['Artist' => fake()->name(), 'Title' => fake()->words(2, true)];

        return [
            'realm_id' => fn (array $attributes) => ImportBatch::find($attributes['import_batch_id'])->realm_id,
            'import_batch_id' => ImportBatch::factory(),
            'row_number' => fake()->unique()->numberBetween(2, 100000),
            'row_hash' => hash('sha256', json_encode($data)),
            'data' => $data,
            'status' => ImportRowStatus::Pending,
        ];
    }
}
