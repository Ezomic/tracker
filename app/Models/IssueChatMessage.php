<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One message in a ticket's chat with Claude on the AI tab: a person's
 * question or Claude's reply. A reply may have changed the ticket; it keeps
 * the text before and after, so the change can be undone.
 *
 * @property int $id
 * @property int $issue_id
 * @property int|null $user_id
 * @property string $role
 * @property string $body
 * @property array<string, array{before: string|null, after: string}>|null $change
 * @property Carbon|null $undone_at
 * @property int|null $pull_request_id
 * @property-read PullRequest|null $pullRequest
 * @property Carbon $created_at
 * @property-read Issue $issue
 * @property-read User|null $user
 */
#[Fillable(['issue_id', 'user_id', 'role', 'body', 'change', 'pull_request_id'])]
class IssueChatMessage extends Model
{
    public const string PERSON = 'person';

    public const string CLAUDE = 'claude';

    /** The ticket fields a reply of Claude's may change. */
    public const array FIELDS = ['description', 'technical'];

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
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<PullRequest, $this>
     */
    public function pullRequest(): BelongsTo
    {
        return $this->belongsTo(PullRequest::class);
    }

    protected function casts(): array
    {
        return [
            'change' => 'array',
            'undone_at' => 'datetime',
        ];
    }
}
