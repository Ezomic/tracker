<?php

namespace Database\Factories;

use App\Models\DocsSync;
use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<DocsSync>
 */
class DocsSyncFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'enabled' => true,
            'repository' => 'acme/handbook',
            'folder' => DocsSync::DEFAULT_FOLDER,
        ];
    }
}
