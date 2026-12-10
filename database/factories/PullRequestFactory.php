<?php

namespace Database\Factories;

use App\Enums\PullRequestState;
use App\Models\Issue;
use App\Models\PullRequest;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PullRequest>
 */
class PullRequestFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $number = fake()->unique()->numberBetween(1, 99999);

        return [
            'issue_id' => Issue::factory(),
            'repository' => 'acme/app',
            'number' => $number,
            'url' => "https://github.com/acme/app/pull/{$number}",
            'title' => fake()->sentence(4),
            'state' => PullRequestState::Open,
        ];
    }
}
