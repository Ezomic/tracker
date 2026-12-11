<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PullRequestState;
use Database\Factories\PullRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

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
 * @property string|null $head_sha
 * @property string|null $body
 * @property string|null $checks
 * @property list<string>|null $risk
 * @property int|null $approved_by
 * @property Carbon|null $approved_at
 * @property Carbon|null $summarized_at
 * @property Carbon|null $screenshots_at
 * @property string|null $merge_error
 * @property-read User|null $approver
 * @property-read Issue $issue
 */
#[Fillable(['issue_id', 'repository', 'number', 'url', 'title', 'state', 'head_sha', 'body'])]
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
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** Open for review: not a draft, not closed or merged. */
    public function isOpen(): bool
    {
        return $this->state === PullRequestState::Open;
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
            'risk' => 'array',
            'approved_at' => 'datetime',
            'summarized_at' => 'datetime',
            'screenshots_at' => 'datetime',
        ];
    }
}
