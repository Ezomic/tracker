<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * How far the poller has read one linked repository's pull requests for a
 * project. No row yet means the repository was never polled.
 *
 * @property int $id
 * @property int $project_id
 * @property string $repository
 * @property Carbon|null $polled_until
 * @property string|null $error
 * @property-read Project $project
 */
#[Fillable(['project_id', 'repository', 'polled_until', 'error'])]
class GithubPullRequestPoll extends Model
{
    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    protected function casts(): array
    {
        return [
            'polled_until' => 'datetime',
        ];
    }
}
