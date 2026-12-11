<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A ticket's description as it was just before a change, so it can be restored.
 *
 * @property int $id
 * @property int $issue_id
 * @property int|null $user_id
 * @property string|null $description
 * @property string|null $reason
 * @property Carbon $created_at
 * @property-read User|null $user
 */
#[Fillable(['issue_id', 'user_id', 'description', 'reason'])]
class IssueDescriptionRevision extends Model
{
    public const null UPDATED_AT = null;

    /** Kept before Claude's rewrite replaces the text. */
    public const string BEFORE_IMPROVE = 'before_improve';

    /** Kept before an older version is restored. */
    public const string BEFORE_RESTORE = 'before_restore';

    /** Kept before accepted answers to the readiness questions are added. */
    public const string BEFORE_ANSWERS = 'before_answers';

    /** Kept before a reply in the AI tab's chat changes the text. */
    public const string BEFORE_CHAT = 'before_chat';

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
}
