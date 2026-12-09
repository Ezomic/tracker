<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AzureSyncError;
use App\Enums\AzureSyncStatus;
use Database\Factories\AzureSyncFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A project's link to boards in one Azure DevOps project, and the outcome of
 * the last pull. A board is a team's board; its items are the ones in the
 * team's area.
 *
 * @property int $id
 * @property int $project_id
 * @property bool $enabled
 * @property bool $push_enabled
 * @property bool $push_status_only
 * @property string $organization
 * @property string $azure_project
 * @property string $token
 * @property list<array{team: string, area: string}>|null $boards
 * @property string|null $default_board
 * @property Carbon|null $watermark
 * @property AzureSyncStatus|null $status
 * @property AzureSyncError|null $error
 * @property int $imported_count
 * @property int $updated_count
 * @property int $archived_count
 * @property int $failure_count
 * @property Carbon|null $requested_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $succeeded_at
 * @property-read Project $project
 */
#[Fillable(['project_id', 'enabled', 'push_enabled', 'push_status_only', 'organization', 'azure_project', 'token', 'boards', 'default_board', 'watermark', 'status', 'error', 'imported_count', 'updated_count', 'archived_count', 'failure_count', 'requested_at', 'finished_at', 'succeeded_at'])]
#[Hidden(['token'])]
class AzureSync extends Model
{
    /** @use HasFactory<AzureSyncFactory> */
    use HasFactory;

    public const string SOURCE = 'azure_devops';

    /** How long a requested run counts as pending before it is presumed lost. */
    private const int PENDING_MINUTES = 10;

    /**
     * Whether the admin should hear about this failure: at once for one that
     * needs someone to act (a bad token, missing access), and only on the
     * second run in a row for one Azure usually clears up by itself.
     */
    public function needsAttention(): bool
    {
        if ($this->status !== AzureSyncStatus::Failed || $this->error === null) {
            return false;
        }

        return $this->failure_count >= ($this->error->isTransient() ? 2 : 1);
    }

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
     * @return array<string, string> area => team
     */
    public function teamsByArea(): array
    {
        $teams = [];

        foreach ($this->boards ?? [] as $board) {
            $teams[$board['area']] = $board['team'];
        }

        return $teams;
    }

    public function areaFor(?string $board): ?string
    {
        $area = array_search($board, $this->teamsByArea(), true);

        return is_string($area) ? $area : null;
    }

    /** The sync that sends this project's changes to Azure, if it does. */
    public static function pushingFor(int $projectId): ?self
    {
        return self::query()
            ->where('project_id', $projectId)
            ->where('enabled', true)
            ->where('push_enabled', true)
            ->first();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'push_enabled' => 'boolean',
            'push_status_only' => 'boolean',
            'token' => 'encrypted',
            'boards' => 'array',
            'watermark' => 'datetime',
            'status' => AzureSyncStatus::class,
            'error' => AzureSyncError::class,
            'requested_at' => 'datetime',
            'finished_at' => 'datetime',
            'succeeded_at' => 'datetime',
            'failure_count' => 'integer',
        ];
    }
}
