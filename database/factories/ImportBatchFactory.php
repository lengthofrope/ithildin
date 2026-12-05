<?php

namespace Database\Factories;

use App\Imports\ImportBatchStatus;
use App\Models\ImportBatch;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteVisibility;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ImportBatch>
 */
class ImportBatchFactory extends Factory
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
            'uploader_id' => User::factory(),
            'original_name' => 'export.csv',
            'stored_path' => 'imports/export.csv',
            'visibility' => NoteVisibility::Shared,
            'status' => ImportBatchStatus::Uploaded,
        ];
    }
}
