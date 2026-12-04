<?php

namespace Database\Factories;

use App\Models\Note;
use App\Models\Realm;
use App\Models\User;
use App\Notes\NoteOrigin;
use App\Notes\NoteVisibility;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Note>
 */
class NoteFactory extends Factory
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
            'author_id' => User::factory(),
            'text' => fake()->paragraph(),
            'visibility' => NoteVisibility::Shared,
            'origin' => NoteOrigin::Capture,
            'client_id' => null,
        ];
    }

    /**
     * Indicate that the note is private to its author.
     */
    public function private(): static
    {
        return $this->state(fn () => ['visibility' => NoteVisibility::Private]);
    }
}
