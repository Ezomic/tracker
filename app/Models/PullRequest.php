<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PullRequestState;
use Database\Factories\PullRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A GitHub pull request for a ticket, kept up to date by the webhook. A ticket
 * built in several repositories has one per repository.
 *
 * @property int $id
 * @property int $issue_id
 * @property string $repository
 * @property int $number
 * @property string $url
 * @property string|null $title
 * @property PullRequestState|null $state
 * @property-read Issue $issue
 */
#[Fillable(['issue_id', 'repository', 'number', 'url', 'title', 'state'])]
class PullRequest extends Model
{
    /** @use HasFactory<PullRequestFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Issue, $this>
     */
    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class);
    }

    /**
     * @return array{repository: string, number: int, url: string, title: string|null, state: string|null}
     */
    public function toPayload(): array
    {
        return [
            'repository' => $this->repository,
            'number' => $this->number,
            'url' => $this->url,
            'title' => $this->title,
            'state' => $this->state?->value,
        ];
    }

    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'state' => PullRequestState::class,
        ];
    }
}
