<?php

declare(strict_types=1);

namespace App\Services\GitHub;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use ZipArchive;

/**
 * Starts the Claude workflow in a repository with the instance-wide agent
 * token. Callers pass an "owner/name" they have already checked against the
 * project's links.
 */
class GitHubActionsClient
{
    public const string WORKFLOW = 'claude-ticket.yml';

    /** The artifact the workflow's build job leaves its pull request text in. */
    public const string HANDOVER = 'handover';

    private const int TIMEOUT_SECONDS = 20;

    /** The artifact store's bucket, after the repository's name, for each artifact it keeps. */
    private const array STORE_BUCKETS = [self::HANDOVER => 'notes', 'screenshots' => 'screenshots'];

    /** The handover is a commit bundle and a short text; refuse anything far larger. */
    private const int ARTIFACT_MAX_BYTES = 50 * 1024 * 1024;

    public function configured(): bool
    {
        return $this->token() !== '';
    }

    /**
     * Start the workflow on the repository's default branch and return the
     * link to the run, or to the workflow's runs when GitHub gives none.
     *
     * @param  array<string, string>  $inputs
     *
     * @throws AgentRunFailed
     */
    public function dispatch(string $repository, array $inputs): DispatchedRun
    {
        $branch = $this->defaultBranch($repository);
        $response = $this->send(fn (PendingRequest $http): Response => $http->post(
            $this->url($repository, '/actions/workflows/'.self::WORKFLOW.'/dispatches'),
            ['ref' => $branch, 'inputs' => $inputs, 'return_run_details' => true],
        ));
        $this->guard($response);
        $run = $response->json('html_url');
        $id = $response->json('workflow_run_id');

        return new DispatchedRun(
            is_string($run) && $run !== '' ? $run : "https://github.com/{$repository}/actions/workflows/".self::WORKFLOW,
            is_int($id) ? $id : null,
        );
    }

    /**
     * One text file from an artifact of a run, at most $maxBytes of it, or null when the run left no
     * such artifact or file, or GitHub cannot be read. The caller decides
     * what to do without it.
     */
    public function artifactFile(string $repository, int $runId, string $artifact, string $file, int $maxBytes): ?string
    {
        $archive = $this->artifactArchive($repository, $runId, $artifact);

        return $archive === null ? null : $this->readFromZip($archive, $file, $maxBytes);
    }

    /**
     * The zip of an artifact of a run, from the CI artifact store when the
     * repository's owner keeps its artifacts there and it has this one,
     * otherwise from GitHub; null when neither has it, it is too large, or
     * neither can be read.
     */
    public function artifactArchive(string $repository, int $runId, string $artifact): ?string
    {
        return $this->storedArchive($repository, $runId, $artifact) ?? $this->gitHubArchive($repository, $runId, $artifact);
    }

    /**
     * The artifact from the CI artifact store, or null when the store is not
     * set up, does not keep this owner's or this artifact, has nothing for the
     * run, or cannot be read. Requests are signed with AWS Signature V4 by curl.
     */
    private function storedArchive(string $repository, int $runId, string $artifact): ?string
    {
        $store = config('services.artifact_store.url');
        $key = config('services.artifact_store.reader_key');
        $owner = config('services.artifact_store.owner');
        $bucket = self::STORE_BUCKETS[$artifact] ?? null;
        [$repositoryOwner, $name] = array_pad(explode('/', $repository, 2), 2, '');

        if (! is_string($store) || trim($store) === '' || ! is_string($key) || trim($key) === '' || ! is_string($owner)
            || $bucket === null || $name === '' || strcasecmp($repositoryOwner, $owner) !== 0 || ! defined('CURLOPT_AWS_SIGV4')) {
            return null;
        }

        $url = rtrim(trim($store), '/').'/'.rawurlencode(strtolower($name).'-'.$bucket).'/'.$runId.'/'.rawurlencode($artifact).'.zip';

        try {
            $response = Http::withOptions(['curl' => [CURLOPT_AWS_SIGV4 => 'aws:amz:garage:s3', CURLOPT_USERPWD => trim($key)]])
                ->withHeaders(['x-amz-content-sha256' => hash('sha256', '')])
                ->timeout(self::TIMEOUT_SECONDS)
                ->get($url);
        } catch (ConnectionException) {
            return null;
        }

        return $response->successful() && strlen($response->body()) <= self::ARTIFACT_MAX_BYTES ? $response->body() : null;
    }

    private function gitHubArchive(string $repository, int $runId, string $artifact): ?string
    {
        try {
            $list = $this->send(fn (PendingRequest $http): Response => $http->get(
                $this->url($repository, "/actions/runs/{$runId}/artifacts"),
                ['name' => $artifact],
            ));
            $download = $list->successful() ? $list->json('artifacts.0.archive_download_url') : null;
            $size = $list->json('artifacts.0.size_in_bytes');

            if (! is_string($download) || ! str_starts_with($download, 'https://api.github.com/') || (is_int($size) && $size > self::ARTIFACT_MAX_BYTES)) {
                return null;
            }

            // GitHub answers with a redirect to storage; the client drops the token on the way.
            $archive = $this->send(fn (PendingRequest $http): Response => $http->get($download));
        } catch (AgentRunFailed) {
            return null;
        }

        return $archive->successful() && strlen($archive->body()) <= self::ARTIFACT_MAX_BYTES ? $archive->body() : null;
    }

    /**
     * The workflow runs on a commit, or null when GitHub cannot be read.
     *
     * @return list<array{id: int, path: string, status: string, conclusion: string|null}>|null
     */
    public function runsForCommit(string $repository, string $sha): ?array
    {
        try {
            $response = $this->send(fn (PendingRequest $http): Response => $http->get(
                $this->url($repository, '/actions/runs'),
                ['head_sha' => $sha, 'per_page' => 50],
            ));
        } catch (AgentRunFailed) {
            return null;
        }

        $runs = $response->successful() ? $response->json('workflow_runs') : null;

        if (! is_array($runs)) {
            return null;
        }

        return array_values(array_map(fn (array $run): array => [
            'id' => is_int($run['id'] ?? null) ? $run['id'] : 0,
            'path' => self::text($run, 'path'),
            'status' => self::text($run, 'status'),
            'conclusion' => self::nullableText($run, 'conclusion'),
        ], array_filter($runs, is_array(...))));
    }

    /**
     * The newest successful run of a workflow on the default branch, or null.
     */
    public function latestSuccessfulRun(string $repository, string $workflowPath): ?int
    {
        try {
            $branch = $this->defaultBranch($repository);
            $response = $this->send(fn (PendingRequest $http): Response => $http->get(
                $this->url($repository, '/actions/workflows/'.rawurlencode(basename($workflowPath)).'/runs'),
                ['branch' => $branch, 'status' => 'success', 'per_page' => 1],
            ));
        } catch (AgentRunFailed) {
            return null;
        }

        $id = $response->successful() ? $response->json('workflow_runs.0.id') : null;

        return is_int($id) ? $id : null;
    }

    /**
     * The files a pull request changes, with their added and removed lines,
     * or null when GitHub cannot be read.
     *
     * @return list<array{filename: string, changes: int}>|null
     */
    public function pullRequestFiles(string $repository, int $number): ?array
    {
        $files = [];

        try {
            for ($page = 1; $page <= 3; $page++) {
                $response = $this->send(fn (PendingRequest $http): Response => $http->get(
                    $this->url($repository, "/pulls/{$number}/files"),
                    ['per_page' => 100, 'page' => $page],
                ));
                $rows = $response->successful() ? $response->json() : null;

                if (! is_array($rows)) {
                    return null;
                }

                foreach (array_filter($rows, is_array(...)) as $row) {
                    $files[] = ['filename' => self::text($row, 'filename'), 'changes' => is_int($row['changes'] ?? null) ? $row['changes'] : 0];
                }

                if (count($rows) < 100) {
                    break;
                }
            }
        } catch (AgentRunFailed) {
            return null;
        }

        return $files;
    }

    /**
     * Merge a pull request at the commit that was checked. Null when it is
     * merged, else why not, in GitHub's words.
     */
    public function merge(string $repository, int $number, string $sha): ?string
    {
        try {
            $response = $this->send(fn (PendingRequest $http): Response => $http->put(
                $this->url($repository, "/pulls/{$number}/merge"),
                ['sha' => $sha, 'merge_method' => 'merge'],
            ));
        } catch (AgentRunFailed) {
            return 'GitHub could not be reached.';
        }

        if ($response->successful()) {
            return null;
        }

        $message = $response->json('message');

        return is_string($message) && $message !== '' ? mb_substr($message, 0, 250) : "GitHub refused it ({$response->status()}).";
    }

    /**
     * The jobs of a run with their steps, in GitHub's order, or null when GitHub cannot be read.
     *
     * @return list<array{name: string, status: string, conclusion: string|null, steps: list<array{name: string, status: string, conclusion: string|null}>}>|null
     */
    public function jobs(string $repository, int $runId): ?array
    {
        try {
            $response = $this->send(fn (PendingRequest $http): Response => $http->get(
                $this->url($repository, "/actions/runs/{$runId}/jobs"),
                ['per_page' => 50],
            ));
        } catch (AgentRunFailed) {
            return null;
        }

        $jobs = $response->successful() ? $response->json('jobs') : null;

        if (! is_array($jobs)) {
            return null;
        }

        return array_values(array_map(fn (array $job): array => [
            'name' => self::text($job, 'name'),
            'status' => self::text($job, 'status'),
            'conclusion' => self::nullableText($job, 'conclusion'),
            'steps' => array_values(array_map(fn (mixed $step): array => [
                'name' => self::text($step, 'name'),
                'status' => self::text($step, 'status'),
                'conclusion' => self::nullableText($step, 'conclusion'),
            ], array_filter(is_array($job['steps'] ?? null) ? $job['steps'] : [], is_array(...)))),
        ], array_filter($jobs, is_array(...))));
    }

    private static function text(mixed $row, string $key): string
    {
        return is_array($row) && is_string($row[$key] ?? null) ? $row[$key] : '';
    }

    private static function nullableText(mixed $row, string $key): ?string
    {
        return is_array($row) && is_string($row[$key] ?? null) ? $row[$key] : null;
    }

    private function readFromZip(string $bytes, string $file, int $maxBytes): ?string
    {
        if (strlen($bytes) > self::ARTIFACT_MAX_BYTES) {
            return null;
        }

        $path = tempnam(sys_get_temp_dir(), 'artifact');

        if ($path === false) {
            return null;
        }

        try {
            file_put_contents($path, $bytes);
            $zip = new ZipArchive;

            if ($zip->open($path, ZipArchive::RDONLY) !== true) {
                return null;
            }

            // Cut at the limit; a character split there is replaced, not kept broken.
            $text = $zip->getFromName($file, $maxBytes);
            $zip->close();

            return is_string($text) ? mb_scrub($text, 'UTF-8') : null;
        } finally {
            @unlink($path);
        }
    }

    /**
     * The change on a branch against the repository's default branch, as a
     * unified diff cut to $maxBytes, or null when GitHub cannot give it.
     */
    public function diff(string $repository, string $branch, int $maxBytes): ?string
    {
        try {
            $default = $this->defaultBranch($repository);
            $response = $this->send(fn (PendingRequest $http): Response => $http
                ->accept('application/vnd.github.diff')
                ->get($this->url($repository, '/compare/'.self::ref($default).'...'.self::ref($branch))));
        } catch (AgentRunFailed) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $diff = mb_scrub(mb_strcut($response->body(), 0, $maxBytes), 'UTF-8');

        return trim($diff) === '' ? null : $diff;
    }

    /** A branch name in a path: each part encoded, its slashes kept. */
    private static function ref(string $branch): string
    {
        return implode('/', array_map(rawurlencode(...), explode('/', $branch)));
    }

    private function defaultBranch(string $repository): string
    {
        $response = $this->send(fn (PendingRequest $http): Response => $http->get($this->url($repository, '')));
        $this->guard($response);
        $branch = $response->json('default_branch');

        return is_string($branch) && $branch !== '' ? $branch : throw new AgentRunFailed('error');
    }

    /**
     * @param  callable(PendingRequest): Response  $request
     */
    private function send(callable $request): Response
    {
        try {
            return $request(Http::withToken($this->token())
                ->acceptJson()
                ->withHeaders(['X-GitHub-Api-Version' => '2022-11-28'])
                ->timeout(self::TIMEOUT_SECONDS));
        } catch (ConnectionException) {
            throw new AgentRunFailed('error');
        }
    }

    private function guard(Response $response): void
    {
        if ($response->successful()) {
            return;
        }

        throw new AgentRunFailed(match ($response->status()) {
            404, 422 => 'missing',
            401, 403 => 'forbidden',
            default => 'error',
        });
    }

    private function url(string $repository, string $path): string
    {
        $parts = array_map(rawurlencode(...), explode('/', $repository, 2));

        return 'https://api.github.com/repos/'.implode('/', $parts).$path;
    }

    private function token(): string
    {
        $token = config('services.github.agent_token');

        return is_string($token) ? trim($token) : '';
    }
}
