<?php

declare(strict_types=1);

namespace Tests\Fakes;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * An in-memory Azure DevOps project behind Http::fake: teams with their areas,
 * and work items that WIQL and the work items endpoint read from.
 */
final class FakeAzureBoards
{
    private const string HOST = 'https://dev.azure.com';

    /** @var array<string, list<string>> team => areas */
    public array $teams = [];

    /** @var list<string> teams whose board also shows the child areas */
    public array $withChildren = [];

    /** @var array<int, array{id: int, rev: int, type: string, title: string, state: string, area: string, description: string|null, parent: int|null, changed: string}> */
    public array $items = [];

    /** @var list<array{method: string, url: string}> */
    public array $requests = [];

    /** @var list<array{method: string, id: int|null, type: string|null, operations: list<array<string, mixed>>}> */
    public array $writes = [];

    /** Runs before a write is applied, as if someone changed the item in Azure meanwhile. */
    public ?\Closure $beforeWrite = null;

    private ?int $failWith = null;

    private ?int $failWritesWith = null;

    /** The next create is saved, but its answer never arrives. */
    public bool $loseNextCreate = false;

    public function __construct(
        public readonly string $organization = 'acme',
        public readonly string $project = 'Product',
        public readonly string $token = 'azure-secret-token',
    ) {
        $this->teams = [
            'Control center' => ["{$project}\\Control center"],
            'Website' => ["{$project}\\Website"],
            'Talent App' => ["{$project}\\Control center", "{$project}\\Website"],
        ];
    }

    public static function serve(self $azure): self
    {
        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => $azure->respond($request));

        return $azure;
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    public function add(int $id, string $title, array $fields = []): self
    {
        $this->items[$id] = [
            'id' => $id,
            'rev' => 1,
            'type' => 'Task',
            'title' => $title,
            'state' => 'To Do',
            'area' => "{$this->project}\\Control center",
            'description' => null,
            'parent' => null,
            'changed' => CarbonImmutable::now()->toIso8601ZuluString('millisecond'),
            ...$fields,
        ];

        return $this;
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    public function change(int $id, array $fields): self
    {
        $this->items[$id] = [
            ...$this->items[$id],
            ...$fields,
            'rev' => $this->items[$id]['rev'] + 1,
            'changed' => CarbonImmutable::now()->toIso8601ZuluString('millisecond'),
        ];

        return $this;
    }

    public function delete(int $id): self
    {
        unset($this->items[$id]);

        return $this;
    }

    public function fail(?int $status): self
    {
        $this->failWith = $status;

        return $this;
    }

    public function failWrites(?int $status): self
    {
        $this->failWritesWith = $status;

        return $this;
    }

    /**
     * The values writes set on a field, in order.
     *
     * @return list<mixed>
     */
    public function written(string $field): array
    {
        $values = [];

        foreach ($this->writes as $write) {
            foreach ($write['operations'] as $operation) {
                if (($operation['path'] ?? null) === "/fields/{$field}") {
                    $values[] = $operation['value'];
                }
            }
        }

        return $values;
    }

    /**
     * @return list<string>
     */
    public function methods(): array
    {
        return array_values(array_unique(array_column($this->requests, 'method')));
    }

    private function respond(Request $request): mixed
    {
        $this->requests[] = ['method' => $request->method(), 'url' => $request->url()];

        if ($this->failWith !== null) {
            return Http::response(['message' => 'failed'], $this->failWith);
        }

        if ($request->header('Authorization') !== ['Basic '.base64_encode(':'.$this->token)]) {
            return Http::response('', 401);
        }

        $org = self::HOST.'/'.rawurlencode($this->organization);
        $project = $org.'/'.rawurlencode($this->project);
        $path = (string) parse_url($request->url(), PHP_URL_PATH);
        $url = self::HOST.$path;

        return match (true) {
            $url === $org.'/_apis/projects/'.rawurlencode($this->project) => Http::response(['name' => $this->project]),
            $url === $org.'/_apis/projects/'.rawurlencode($this->project).'/teams' => Http::response([
                'value' => array_map(fn (string $team): array => ['name' => $team], array_keys($this->teams)),
            ]),
            str_ends_with($url, '/_apis/work/teamsettings/teamfieldvalues') => $this->teamFieldValues($url, $project),
            $url === $project.'/_apis/wit/wiql' => $this->wiql((string) $request['query']),
            $url === $project.'/_apis/wit/workitems' => $this->workItems($request),
            $request->method() === 'POST' && str_starts_with($url, $project.'/_apis/wit/workitems/$') => $this->create($request, rawurldecode(substr($url, strlen($project.'/_apis/wit/workitems/$')))),
            $request->method() === 'PATCH' && preg_match('#^'.preg_quote($project, '#').'/_apis/wit/workitems/(\d+)$#', $url, $id) === 1 => $this->update($request, (int) $id[1]),
            default => Http::response(['message' => 'Not Found'], 404),
        };
    }

    private function create(Request $request, string $type): mixed
    {
        /** @var list<array<string, mixed>> $operations */
        $operations = json_decode($request->body(), true);
        $this->writes[] = ['method' => 'POST', 'id' => null, 'type' => $type, 'operations' => $operations];

        if ($this->failWritesWith !== null) {
            return Http::response(['message' => 'failed'], $this->failWritesWith);
        }

        $id = max([0, ...array_keys($this->items)]) + 100;
        $this->add($id, 'untitled', ['type' => $type, 'rev' => 0, 'mine' => true]);
        $this->apply($id, $operations);

        if ($this->loseNextCreate) {
            $this->loseNextCreate = false;

            return Http::response(['message' => 'gateway timeout'], 504);
        }

        return Http::response($this->payload($this->items[$id]));
    }

    private function update(Request $request, int $id): mixed
    {
        /** @var list<array<string, mixed>> $operations */
        $operations = json_decode($request->body(), true);
        $this->writes[] = ['method' => 'PATCH', 'id' => $id, 'type' => null, 'operations' => $operations];

        if ($this->beforeWrite !== null) {
            $hook = $this->beforeWrite;
            $this->beforeWrite = null;
            $hook($this);
        }

        if ($this->failWritesWith !== null) {
            return Http::response(['message' => 'failed'], $this->failWritesWith);
        }

        if (! isset($this->items[$id])) {
            return Http::response(['message' => 'Not Found'], 404);
        }

        if ($operations[0]['op'] === 'test' && $operations[0]['value'] !== $this->items[$id]['rev']) {
            return Http::response(['message' => 'TF26071: This work item has been changed by someone else since you opened it.'], 412);
        }

        $this->apply($id, array_slice($operations, $operations[0]['op'] === 'test' ? 1 : 0));

        return Http::response($this->payload($this->items[$id]));
    }

    /**
     * @param  list<array<string, mixed>>  $operations
     */
    private function apply(int $id, array $operations): void
    {
        $fields = [];

        foreach ($operations as $operation) {
            $path = $operation['path'];

            if ($path === '/relations/-') {
                preg_match('#/workItems/(\d+)$#', $operation['value']['url'], $parent);
                $fields['parent'] = (int) $parent[1];
            } elseif (str_starts_with($path, '/relations/') && $operation['op'] === 'remove') {
                $fields['parent'] ??= null;
            } else {
                $key = match ($path) {
                    '/fields/System.Title' => 'title',
                    '/fields/System.Description' => 'description',
                    '/fields/System.State' => 'state',
                    '/fields/System.AreaPath' => 'area',
                    '/fields/System.WorkItemType' => 'type',
                };
                $fields[$key] = $key === 'description' && $operation['value'] === '' ? null : $operation['value'];
            }
        }

        $this->change($id, $fields);
    }

    private function teamFieldValues(string $url, string $project): mixed
    {
        $team = rawurldecode(substr($url, strlen($project) + 1, -strlen('/_apis/work/teamsettings/teamfieldvalues')));

        return isset($this->teams[$team])
            ? Http::response(['values' => array_map(fn (string $area): array => ['value' => $area, 'includeChildren' => in_array($team, $this->withChildren, true)], $this->teams[$team])])
            : Http::response(['message' => 'Not Found'], 404);
    }

    private function wiql(string $query): mixed
    {
        if (str_contains($query, '[System.CreatedBy] = @Me')) {
            preg_match("/\[System\.AreaPath\] = '((?:[^']|'')*)'/", $query, $area);
            preg_match("/\[System\.Title\] = '((?:[^']|'')*)'/", $query, $title);
            $mine = array_filter($this->items, fn (array $item): bool => ($item['mine'] ?? false)
                && $item['area'] === str_replace("''", "'", $area[1])
                && $item['title'] === str_replace("''", "'", $title[1]));

            return Http::response(['workItems' => array_values(array_map(fn (array $item): array => ['id' => $item['id']], $mine))]);
        }

        preg_match('/\[System\.AreaPath\] IN \((.*?)\)/', $query, $in);
        preg_match_all("/'((?:[^']|'')*)'/", $in[1] ?? '', $quoted);
        $areas = array_map(fn (string $area): string => str_replace("''", "'", $area), $quoted[1]);
        $since = preg_match("/\[System\.ChangedDate\] >= '([^']+)'/", $query, $date) === 1 ? CarbonImmutable::parse($date[1]) : null;

        $ids = [];

        foreach ($this->items as $item) {
            if (in_array($item['area'], $areas, true) && ($since === null || CarbonImmutable::parse($item['changed'])->greaterThanOrEqualTo($since))) {
                $ids[] = ['id' => $item['id'], 'url' => 'x'];
            }
        }

        return Http::response(['workItems' => $ids]);
    }

    private function workItems(Request $request): mixed
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $ids = array_map(intval(...), explode(',', (string) $query['ids']));

        return Http::response(['value' => array_map(fn (int $id): ?array => isset($this->items[$id]) ? $this->payload($this->items[$id]) : null, $ids)]);
    }

    /**
     * @param  array{id: int, rev: int, type: string, title: string, state: string, area: string, description: string|null, parent: int|null, changed: string}  $item
     * @return array<string, mixed>
     */
    private function payload(array $item): array
    {
        $fields = [
            'System.WorkItemType' => $item['type'],
            'System.Title' => $item['title'],
            'System.State' => $item['state'],
            'System.AreaPath' => $item['area'],
            'System.ChangedDate' => $item['changed'],
        ];

        if ($item['description'] !== null) {
            $fields['System.Description'] = $item['description'];
        }

        // Identity fields, as Azure sends them: an object, or a "Name <login>" string.
        foreach (['assigned_to' => 'System.AssignedTo', 'created_by' => 'System.CreatedBy'] as $key => $field) {
            if (isset($item[$key])) {
                $fields[$field] = $item[$key];
            }
        }

        $payload = ['id' => $item['id'], 'rev' => $item['rev'], 'fields' => $fields];

        if ($item['parent'] !== null) {
            $payload['relations'] = [[
                'rel' => 'System.LinkTypes.Hierarchy-Reverse',
                'url' => self::HOST."/{$this->organization}/_apis/wit/workItems/{$item['parent']}",
            ]];
        }

        return $payload;
    }
}
