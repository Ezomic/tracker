<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One call to the Claude API, with what it cost when it was made.
 *
 * @property int $id
 * @property int|null $organization_id
 * @property int|null $project_id
 * @property string $feature
 * @property string $model
 * @property int $input_tokens
 * @property int $output_tokens
 * @property int $cost_nanos
 * @property Carbon $created_at
 */
#[Fillable(['organization_id', 'project_id', 'feature', 'model', 'input_tokens', 'output_tokens', 'cost_nanos'])]
class ClaudeUsage extends Model
{
    public const null UPDATED_AT = null;

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
