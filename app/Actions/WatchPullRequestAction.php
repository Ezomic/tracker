<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Attachment;
use App\Models\Issue;
use App\Models\IssueChatMessage;
use App\Models\PullRequest;
use App\Services\GitHub\GitHubActionsClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

class WatchPullRequestAction
{
    /** The artifact ci leaves its page screenshots in. */
    public const string SCREENSHOTS = 'screenshots';

    /** At most this many changed pages are shown in the chat. */
    public const int MAX_SCREENSHOTS = 8;

    /** Workflows that are not checks of the change itself. */
    private const string AGENT_WORKFLOW = '.github/workflows/'.GitHubActionsClient::WORKFLOW;

    public function __construct(private readonly GitHubActionsClient $github) {}

    /**
     * Follow an open pull request: the state of the checks on its last
     * commit, the screenshots of the pages it changes once ci is done, and
     * the merge once its checks pass, when the owner approved it or the
     * project merges small, plain pull requests by itself.
     */
    public function handle(PullRequest $pullRequest): void
    {
        if (! $pullRequest->isOpen() || $pullRequest->head_sha === null) {
            return;
        }

        $runs = $this->github->runsForCommit($pullRequest->repository, $pullRequest->head_sha);

        if ($runs === null) {
            return;
        }

        $checks = array_values(array_filter($runs, fn (array $run): bool => $run['path'] !== self::AGENT_WORKFLOW));
        $pullRequest->forceFill(['checks' => $this->state($checks)])->save();

        if ($pullRequest->checks !== 'pending' && $pullRequest->screenshots_at === null) {
            $this->screenshots($pullRequest, $checks);
        }

        $this->mergeIfAllowed($pullRequest);
    }

    /**
     * @param  list<array{id: int, path: string, status: string, conclusion: string|null}>  $runs
     */
    private function state(array $runs): string
    {
        if ($runs === [] || array_filter($runs, fn (array $run): bool => $run['status'] !== 'completed') !== []) {
            return 'pending';
        }

        $passed = array_filter($runs, fn (array $run): bool => in_array($run['conclusion'], ['success', 'skipped', 'neutral'], true));

        return count($passed) === count($runs) ? 'success' : 'failure';
    }

    private function mergeIfAllowed(PullRequest $pullRequest): void
    {
        $issue = $pullRequest->issue;
        $allowed = $pullRequest->approved_at !== null
            || ($issue->project->auto_merge_low_risk && $pullRequest->risk === []);

        if (! $allowed || $pullRequest->merge_error !== null || $pullRequest->head_sha === null) {
            return;
        }

        if ($pullRequest->checks === 'failure') {
            $pullRequest->forceFill(['merge_error' => 'checks_failed'])->save();
            $this->say($issue, $pullRequest, __('The checks of pull request #:number failed, so it is not merged. Claude or a developer has to fix it first.', ['number' => $pullRequest->number]));

            return;
        }

        if ($pullRequest->checks !== 'success') {
            return;
        }

        $error = $this->github->merge($pullRequest->repository, $pullRequest->number, $pullRequest->head_sha);

        if ($error !== null) {
            $pullRequest->forceFill(['merge_error' => $error])->save();
            $this->say($issue, $pullRequest, __('Pull request #:number could not be merged: :reason', ['number' => $pullRequest->number, 'reason' => $error]));

            return;
        }

        $this->say($issue, $pullRequest, $pullRequest->approved_at !== null
            ? __('Merged pull request #:number: its checks passed.', ['number' => $pullRequest->number])
            : __('Merged pull request #:number by itself: it is small and plain, and its checks passed.', ['number' => $pullRequest->number]));
    }

    /**
     * The pages whose screenshot differs from the one on the main branch, as
     * attachments of the ticket and a message in its chat.
     *
     * @param  list<array{id: int, path: string, status: string, conclusion: string|null}>  $runs
     */
    private function screenshots(PullRequest $pullRequest, array $runs): void
    {
        $pullRequest->forceFill(['screenshots_at' => now()])->save();

        $ci = array_values(array_filter($runs, fn (array $run): bool => str_ends_with($run['path'], '/ci.yml')))[0] ?? null;
        $archive = $ci === null ? null : $this->github->artifactArchive($pullRequest->repository, $ci['id'], self::SCREENSHOTS);

        if ($ci === null || $archive === null) {
            return;
        }

        $images = $this->images($archive);
        $before = $this->mainHashes($pullRequest->repository, $ci['path']);
        $changed = array_filter($images, fn (string $bytes, string $name): bool => ($before[$name] ?? null) !== sha1($bytes), ARRAY_FILTER_USE_BOTH);

        if ($changed === []) {
            return;
        }

        ksort($changed);
        $issue = $pullRequest->issue;
        $lines = [];

        foreach (array_slice($changed, 0, self::MAX_SCREENSHOTS, true) as $name => $bytes) {
            $attachment = $this->store($issue, "screenshot-{$pullRequest->number}-".basename($name), $bytes);
            $lines[] = '!['.basename($name).']('.route('issues.attachments.show', ['issue' => $issue->identifier, 'attachment' => $attachment->id], false).')';
        }

        $this->say($issue, $pullRequest, __('Screenshots of the pages pull request #:number changes (:shown of :total):', [
            'number' => $pullRequest->number,
            'shown' => min(count($changed), self::MAX_SCREENSHOTS),
            'total' => count($changed),
        ])."\n\n".implode("\n\n", $lines));
    }

    /**
     * The hash of each screenshot on the main branch's latest passing ci run,
     * kept a day per run: every pull request of the day compares with it.
     *
     * @return array<string, string>
     */
    private function mainHashes(string $repository, string $workflow): array
    {
        $run = $this->github->latestSuccessfulRun($repository, $workflow);

        if ($run === null) {
            return [];
        }

        return Cache::remember("screenshot-hashes:{$repository}:{$run}", now()->addDay(), function () use ($repository, $run): array {
            $archive = $this->github->artifactArchive($repository, $run, self::SCREENSHOTS);

            return $archive === null ? [] : array_map(sha1(...), $this->images($archive));
        });
    }

    /**
     * The PNG files in a zip, by their path in it.
     *
     * @return array<string, string>
     */
    private function images(string $archive): array
    {
        $file = tempnam(sys_get_temp_dir(), 'screenshots');
        $images = [];

        if ($file === false) {
            return [];
        }

        try {
            file_put_contents($file, $archive);
            $zip = new ZipArchive;

            if ($zip->open($file) !== true) {
                return [];
            }

            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = $zip->getNameIndex($index);
                $stat = $zip->statIndex($index);

                if (is_string($name) && str_ends_with(strtolower($name), '.png') && is_array($stat) && $stat['size'] <= 5 * 1024 * 1024) {
                    $bytes = $zip->getFromIndex($index);

                    if (is_string($bytes)) {
                        $images[$name] = $bytes;
                    }
                }
            }

            $zip->close();
        } finally {
            @unlink($file);
        }

        return $images;
    }

    private function store(Issue $issue, string $name, string $bytes): Attachment
    {
        $path = "attachments/{$issue->id}/".Str::uuid().'.png';
        Storage::disk(Attachment::DISK)->put($path, $bytes);

        return $issue->attachments()->create([
            'user_id' => null,
            'name' => mb_substr($name, 0, 255),
            'path' => $path,
            'mime_type' => 'image/png',
            'size' => strlen($bytes),
        ]);
    }

    private function say(Issue $issue, PullRequest $pullRequest, string $body): void
    {
        $issue->chatMessages()->create(['role' => IssueChatMessage::CLAUDE, 'body' => $body, 'pull_request_id' => $pullRequest->id]);
    }
}
