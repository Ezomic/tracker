<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DocsSyncError;
use App\Enums\DocsSyncStatus;
use Database\Factories\DocsSyncFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A project's settings for mirroring a repository folder into its notes, and the
 * outcome of the last run.
 *
 * @property int $id
 * @property int $project_id
 * @property bool $enabled
 * @property string $repository
 * @property string $folder
 * @property string|null $head_sha
 * @property DocsSyncStatus|null $status
 * @property DocsSyncError|null $error
 * @property array<string, string>|null $skipped
 * @property bool $folder_missing
 * @property int $imported_count
 * @property int $updated_count
 * @property int $archived_count
 * @property Carbon|null $requested_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $succeeded_at
 * @property-read Project $project
 */
#[Fillable(['project_id', 'enabled', 'repository', 'folder', 'head_sha', 'status', 'error', 'skipped', 'folder_missing', 'imported_count', 'updated_count', 'archived_count', 'requested_at', 'finished_at', 'succeeded_at'])]
class DocsSync extends Model
{
    /** @use HasFactory<DocsSyncFactory> */
    use HasFactory;

    public const string DEFAULT_FOLDER = 'docs/';

    /** How long a requested run counts as pending before it is presumed lost. */
    private const int PENDING_MINUTES = 10;

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function isPending(): bool
    {
        return $this->requested_at?->greaterThan(now()->subMinutes(self::PENDING_MINUTES)) ?? false;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'status' => DocsSyncStatus::class,
            'error' => DocsSyncError::class,
            'skipped' => 'array',
            'folder_missing' => 'boolean',
            'requested_at' => 'datetime',
            'finished_at' => 'datetime',
            'succeeded_at' => 'datetime',
        ];
    }
}
