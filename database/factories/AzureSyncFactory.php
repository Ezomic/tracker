<?php

namespace Database\Factories;

use App\Models\AzureSync;
use App\Models\Project;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AzureSync>
 */
class AzureSyncFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'enabled' => true,
            'organization' => 'acme',
            'azure_project' => 'Product',
            'token' => 'azure-secret-token',
            'boards' => [['team' => 'Control center', 'area' => 'Product\\Control center']],
            'default_board' => 'Control center',
        ];
    }
}
