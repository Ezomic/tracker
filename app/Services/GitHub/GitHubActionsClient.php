<?php

declare(strict_types=1);

namespace App\Services\GitHub;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Starts the Claude workflow in a repository with the instance-wide agent
 * token. Callers pass an "owner/name" they have already checked against the
 * project's links.
 */
class GitHubActionsClient
{
    public const string WORKFLOW = 'claude-ticket.yml';

    private const int TIMEOUT_SECONDS = 20;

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
    public function dispatch(string $repository, array $inputs): string
    {
        $branch = $this->defaultBranch($repository);
        $response = $this->send(fn (PendingRequest $http): Response => $http->post(
            $this->url($repository, '/actions/workflows/'.self::WORKFLOW.'/dispatches'),
            ['ref' => $branch, 'inputs' => $inputs],
        ));
        $this->guard($response);
        $run = $response->json('html_url');

        return is_string($run) && $run !== ''
            ? $run
            : "https://github.com/{$repository}/actions/workflows/".self::WORKFLOW;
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
