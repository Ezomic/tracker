<?php

namespace Database\Factories;

use App\Models\Note;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Note>
 */
class NoteFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'user_id' => User::factory(),
            'title' => $this->faker->sentence(3),
            'body' => $this->faker->paragraph(),
        ];
    }

    public function synced(?string $path = null): static
    {
        return $this->state(function () use ($path): array {
            $path ??= 'docs/'.$this->faker->unique()->slug(2).'.md';

            return [
                'user_id' => null,
                'source_repository' => 'acme/handbook',
                'source_path' => $path,
                'source_sha' => sha1($path),
            ];
        });
    }
}
