<?php

declare(strict_types=1);

namespace App\Services\AzureDevOps;

use App\Enums\AzureSyncError;
use App\Models\AzureSync;
use App\Support\Cast;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Access to one Azure DevOps project's boards with a project's own token. The
 * host is fixed; organization and project names only fill path segments. It
 * creates and updates work items, and never deletes one.
 */
class AzureBoardsClient
{
    public const string NAME_PATTERN = '/\A[A-Za-z0-9][A-Za-z0-9 ._-]{0,63}\z/';

    public const string ATTACHMENT_ID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    private const string HOST = 'https://dev.azure.com';

    private const string API_VERSION = '7.1';

    private const int TIMEOUT_SECONDS = 20;

    /** The work items endpoint takes at most this many ids per call. */
    private const int BATCH = 200;

    private const string PARENT_LINK = 'System.LinkTypes.Hierarchy-Reverse';

    public function __construct(
        private readonly string $organization,
        private readonly string $project,
        private readonly string $token,
    ) {}

    public static function for(AzureSync $sync): self
    {
        return new self($sync->organization, $sync->azure_project, $sync->token);
    }

    /** Throws when the token cannot see the project. */
    public function verify(): void
    {
        $this->guard($this->get($this->orgUrl('/_apis/projects/'.$this->segment($this->project))), AzureSyncError::ProjectNotFound);
    }

    /**
     * The boards an item can belong to: teams whose board shows exactly one
     * area, without its child areas. A team spanning several areas, or one
     * area and its children, shows other boards' items.
     *
     * @return list<array{team: string, area: string}>
     */
    public function boards(): array
    {
        $response = $this->get($this->orgUrl('/_apis/projects/'.$this->segment($this->project).'/teams'), ['$top' => 1000]);
        $this->guard($response, AzureSyncError::ProjectNotFound);

        $boards = [];

        foreach ($this->list($response, 'value') as $team) {
            $name = $this->text($team['name'] ?? null);
            $areas = $this->list($this->teamFieldValues($name), 'values');

            if (count($areas) === 1 && ($areas[0]['includeChildren'] ?? false) !== true) {
                $boards[] = ['team' => $name, 'area' => $this->text($areas[0]['value'] ?? null)];
            }
        }

        usort($boards, fn (array $a, array $b): int => strcasecmp($a['team'], $b['team']));

        return $boards;
    }

    /**
     * Ids of the items in these areas, optionally only those changed at or
     * after a moment.
     *
     * @param  list<string>  $areas
     * @return list<int>
     */
    public function idsInAreas(array $areas, ?DateTimeInterface $changedSince = null): array
    {
        if ($areas === []) {
            return [];
        }

        $quoted = implode(', ', array_map(fn (string $area): string => $this->literal($area), $areas));
        $query = "SELECT [System.Id] FROM WorkItems WHERE [System.TeamProject] = @project AND [System.AreaPath] IN ({$quoted})";

        if ($changedSince !== null) {
            $moment = CarbonImmutable::instance($changedSince)->utc()->format('Y-m-d\TH:i:s.v\Z');
            $query .= " AND [System.ChangedDate] >= '{$moment}'";
        }

        $response = $this->post($this->projectUrl('/_apis/wit/wiql'), ['timePrecision' => 'true'], ['query' => $query.' ORDER BY [System.Id]']);
        $this->guard($response);

        return array_map(fn (array $item): int => $this->id($item['id'] ?? null), $this->list($response, 'workItems'));
    }

    /**
     * Deleted items, and items the token may no longer see, are left out.
     *
     * @param  list<int>  $ids
     * @return array<int, AzureWorkItem>
     */
    public function workItems(array $ids): array
    {
        $items = [];

        foreach (array_chunk(array_values(array_unique($ids)), self::BATCH) as $chunk) {
            $response = $this->get($this->projectUrl('/_apis/wit/workitems'), [
                'ids' => implode(',', $chunk),
                '$expand' => 'relations',
                'errorPolicy' => 'omit',
            ]);
            $this->guard($response);
            $values = $response->json('value');

            if (! is_array($values)) {
                $this->unreadable();
            }

            foreach ($values as $value) {
                if (is_array($value)) {
                    $item = $this->toWorkItem($value);
                    $items[$item->id] = $item;
                }
            }
        }

        return $items;
    }

    /**
     * Items with this title in this area that the token's own user created
     * at or after a moment.
     *
     * @return list<int>
     */
    public function idsCreatedByMe(string $title, string $area, DateTimeInterface $since): array
    {
        $moment = CarbonImmutable::instance($since)->utc()->subMinute()->format('Y-m-d\TH:i:s.v\Z');
        $query = 'SELECT [System.Id] FROM WorkItems WHERE [System.TeamProject] = @project'
            ." AND [System.AreaPath] = {$this->literal($area)}"
            ." AND [System.Title] = {$this->literal($title)}"
            ." AND [System.CreatedBy] = @Me AND [System.CreatedDate] >= '{$moment}' ORDER BY [System.Id]";

        $response = $this->post($this->projectUrl('/_apis/wit/wiql'), ['timePrecision' => 'true'], ['query' => $query]);
        $this->guard($response);

        return array_map(fn (array $item): int => $this->id($item['id'] ?? null), $this->list($response, 'workItems'));
    }

    public function workItem(int $id): ?AzureWorkItem
    {
        return $this->workItems([$id])[$id] ?? null;
    }

    /**
     * @param  list<array<string, mixed>>  $operations  JSON Patch operations
     */
    public function create(string $type, array $operations): AzureWorkItem
    {
        return $this->toWorkItem($this->write('post', $this->createUrl($type), $operations));
    }

    /**
     * Has Azure check a create without saving anything.
     *
     * @param  list<array<string, mixed>>  $operations  JSON Patch operations
     */
    public function validateCreate(string $type, array $operations): void
    {
        $this->write('post', $this->createUrl($type), $operations, ['validateOnly' => 'true']);
    }

    /**
     * Fails with Changed when the item is no longer at this revision.
     *
     * @param  list<array<string, mixed>>  $operations  JSON Patch operations
     */
    public function update(int $id, int $rev, array $operations): AzureWorkItem
    {
        return $this->toWorkItem($this->write('patch', $this->projectUrl('/_apis/wit/workitems/'.$id), [
            ['op' => 'test', 'path' => '/rev', 'value' => $rev],
            ...$operations,
        ]));
    }

    /** @return array<string, mixed> */
    public function parentLink(int $parentId): array
    {
        return [
            'rel' => self::PARENT_LINK,
            'url' => self::HOST.'/'.$this->segment($this->organization).'/_apis/wit/workItems/'.$parentId,
        ];
    }

    /**
     * @param  'post'|'patch'  $method
     * @param  list<array<string, mixed>>  $operations
     * @param  array<string, string>  $query
     * @return array<mixed>
     */
    private function write(string $method, string $url, array $operations, array $query = []): array
    {
        $target = $url.'?'.http_build_query($this->withVersion($query + ['$expand' => 'relations']));

        $response = $this->send(fn (PendingRequest $request): Response => $request
            ->withBody(json_encode($operations, JSON_THROW_ON_ERROR), 'application/json-patch+json')
            ->{$method}($target));

        // A failed revision test; which of the two Azure sends is not documented.
        if (in_array($response->status(), [409, 412], true)) {
            throw new AzureSyncFailed(AzureSyncError::Changed);
        }

        $this->guard($response);
        $value = $response->json();

        return is_array($value) ? $value : $this->unreadable();
    }

    private function createUrl(string $type): string
    {
        return $this->projectUrl('/_apis/wit/workitems/$'.$this->segment($type));
    }

    private function teamFieldValues(string $team): Response
    {
        $url = self::HOST.'/'.$this->segment($this->organization).'/'.$this->segment($this->project).'/'.$this->segment($team).'/_apis/work/teamsettings/teamfieldvalues';
        $response = $this->get($url);
        $this->guard($response);

        return $response;
    }

    /**
     * @param  array<mixed>  $value
     */
    private function toWorkItem(array $value): AzureWorkItem
    {
        $fields = $value['fields'] ?? null;

        if (! is_array($fields)) {
            $this->unreadable();
        }

        $description = $fields['System.Description'] ?? null;
        [$parentId, $parentRelation] = $this->parent($value['relations'] ?? null);

        return new AzureWorkItem(
            id: $this->id($value['id'] ?? null),
            rev: $this->id($value['rev'] ?? null),
            type: $this->text($fields['System.WorkItemType'] ?? null),
            title: $this->text($fields['System.Title'] ?? null),
            state: $this->text($fields['System.State'] ?? null),
            area: $this->text($fields['System.AreaPath'] ?? null),
            description: is_string($description) && trim($description) !== '' ? $description : null,
            parentId: $parentId,
            changedAt: $this->moment($fields['System.ChangedDate'] ?? null),
            parentRelation: $parentRelation,
            assignedTo: $this->person($fields['System.AssignedTo'] ?? null, 'displayName'),
            assignedToLogin: $this->person($fields['System.AssignedTo'] ?? null, 'uniqueName'),
            createdBy: $this->person($fields['System.CreatedBy'] ?? null, 'displayName'),
        );
    }

    /**
     * One part of an identity field. Azure sends an object, or on older API
     * versions a "Name <login>" string; a missing or odd value is just no one.
     */
    private function person(mixed $value, string $part): ?string
    {
        if (is_string($value) && preg_match('/^(.*?)\s*<([^>]+)>$/', $value, $match) === 1) {
            $value = ['displayName' => $match[1], 'uniqueName' => $match[2]];
        }

        $text = is_array($value) ? ($value[$part] ?? null) : ($part === 'displayName' ? $value : null);

        return is_string($text) && trim($text) !== '' ? mb_substr(trim($text), 0, 255) : null;
    }

    /**
     * @return array{0: int|null, 1: int|null} the parent's id and the link's position
     */
    private function parent(mixed $relations): array
    {
        if (! is_array($relations)) {
            return [null, null];
        }

        foreach (array_values($relations) as $index => $relation) {
            if (is_array($relation) && ($relation['rel'] ?? null) === self::PARENT_LINK) {
                $url = Cast::string($relation['url'] ?? null);

                return preg_match('#/workItems/(\d+)\z#i', $url, $match) === 1 ? [(int) $match[1], $index] : $this->unreadable();
            }
        }

        return [null, null];
    }

    /**
     * The bytes of one work item attachment, or null when Azure does not hand
     * it over. Only the id comes from outside: the address is built here.
     */
    public function attachment(string $id, int $maxBytes): ?string
    {
        if (preg_match(self::ATTACHMENT_ID, $id) !== 1) {
            return null;
        }

        try {
            $response = Http::withBasicAuth('', $this->token)
                ->accept('*/*')
                ->withUserAgent('tracker-azure-sync')
                ->withoutRedirecting()
                ->timeout(self::TIMEOUT_SECONDS)
                ->get($this->orgUrl('/_apis/wit/attachments/'.$id), $this->withVersion([]));
        } catch (ConnectionException) {
            return null;
        }

        $body = $response->body();

        return $response->status() === 200 && $body !== '' && strlen($body) <= $maxBytes ? $body : null;
    }

    /**
     * @param  array<string, string|int>  $query
     */
    private function get(string $url, array $query = []): Response
    {
        return $this->send(fn (PendingRequest $request): Response => $request->get($url, $this->withVersion($query)));
    }

    /**
     * @param  array<string, string>  $query
     * @param  array<string, string>  $body
     */
    private function post(string $url, array $query, array $body): Response
    {
        $target = $url.'?'.http_build_query($this->withVersion($query));

        return $this->send(fn (PendingRequest $request): Response => $request->post($target, $body));
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     */
    private function send(callable $call): Response
    {
        $request = Http::withBasicAuth('', $this->token)
            ->acceptJson()
            ->withUserAgent('tracker-azure-sync')
            ->withoutRedirecting()
            ->timeout(self::TIMEOUT_SECONDS);

        try {
            return $call($request);
        } catch (ConnectionException) {
            throw new AzureSyncFailed(AzureSyncError::Unreachable);
        }
    }

    /**
     * @param  array<string, string|int>  $query
     * @return array<string, string|int>
     */
    private function withVersion(array $query): array
    {
        return $query + ['api-version' => self::API_VERSION];
    }

    /**
     * A rejected token can also come back as 203 with a sign-in page, or as a
     * redirect to one.
     */
    private function guard(Response $response, AzureSyncError $notFound = AzureSyncError::AzureError): void
    {
        if ($response->status() === 200) {
            return;
        }

        throw new AzureSyncFailed(match (true) {
            $response->status() === 429 => AzureSyncError::RateLimited,
            $response->status() === 401, $response->status() === 203, $response->redirect() => AzureSyncError::TokenRejected,
            $response->status() === 403 => AzureSyncError::Forbidden,
            $response->status() === 404 => $notFound,
            default => AzureSyncError::AzureError,
        });
    }

    /**
     * @return list<array<mixed>>
     */
    private function list(Response $response, string $key): array
    {
        $values = $response->json($key);

        if (! is_array($values)) {
            $this->unreadable();
        }

        $rows = [];

        foreach ($values as $value) {
            $rows[] = is_array($value) ? $value : $this->unreadable();
        }

        return $rows;
    }

    private function orgUrl(string $path): string
    {
        return self::HOST.'/'.$this->segment($this->organization).$path;
    }

    private function projectUrl(string $path): string
    {
        return $this->orgUrl('/'.$this->segment($this->project).$path);
    }

    private function segment(string $name): string
    {
        return rawurlencode($name);
    }

    private function literal(string $value): string
    {
        return "'".str_replace("'", "''", $value)."'";
    }

    private function id(mixed $value): int
    {
        return is_int($value) && $value > 0 ? $value : $this->unreadable();
    }

    private function text(mixed $value): string
    {
        return is_string($value) && $value !== '' ? $value : $this->unreadable();
    }

    private function moment(mixed $value): CarbonImmutable
    {
        try {
            return CarbonImmutable::parse($this->text($value));
        } catch (AzureSyncFailed $failed) {
            throw $failed;
        } catch (Throwable) {
            $this->unreadable();
        }
    }

    private function unreadable(): never
    {
        throw new AzureSyncFailed(AzureSyncError::UnexpectedResponse);
    }
}
