<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Portal\IdPortalClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config()->set('services.thijssensoftware', [
        'base_url' => 'https://id.example.test',
        'client_id' => 'client-id',
        'client_secret' => 'client-secret',
        'slug' => 'tracker',
        'portal_cache_ttl' => 300,
    ]);

    Cache::flush();
});

function fakeIdResponses(array $applications, array $categories = []): void
{
    Http::fake([
        'id.example.test/oauth/token' => Http::response([
            'access_token' => 'token-123',
            'expires_in' => 900,
        ]),
        'id.example.test/api/portal/apps' => Http::response([
            'applications' => $applications,
            'categories' => $categories,
        ]),
    ]);
}

it('returns the apps for a user and marks the current one', function () {
    fakeIdResponses([
        ['slug' => 'billr', 'name' => 'Billr', 'initials' => 'B', 'accent' => '#111', 'launch_url' => 'https://billr.test'],
        ['slug' => 'tracker', 'name' => 'Tracker', 'initials' => 'T', 'accent' => '#222', 'launch_url' => 'https://tracker.test'],
    ]);

    $user = User::factory()->create();

    $result = app(IdPortalClient::class)->appsFor($user);

    expect($result['apps'])->toHaveCount(2)
        ->and($result['categories'])->toBe([])
        ->and($result['apps'][0]['slug'])->toBe('billr')
        ->and($result['apps'][0]['current'])->toBeFalse()
        ->and($result['apps'][1]['slug'])->toBe('tracker')
        ->and($result['apps'][1]['current'])->toBeTrue();
});

it('returns categorized apps as their own groups', function () {
    fakeIdResponses(
        [
            ['slug' => 'billr', 'name' => 'Billr', 'initials' => 'B', 'accent' => '#111', 'launch_url' => 'https://billr.test'],
        ],
        [
            [
                'category' => 'Games',
                'apps' => [
                    ['slug' => 'chess', 'name' => 'Chess', 'initials' => 'C', 'accent' => null, 'launch_url' => 'https://chess.test'],
                ],
            ],
        ],
    );

    $user = User::factory()->create();

    $result = app(IdPortalClient::class)->appsFor($user);

    expect($result['apps'])->toHaveCount(1)
        ->and($result['categories'])->toHaveCount(1)
        ->and($result['categories'][0]['category'])->toBe('Games')
        ->and($result['categories'][0]['apps'])->toHaveCount(1)
        ->and($result['categories'][0]['apps'][0]['slug'])->toBe('chess')
        ->and($result['categories'][0]['apps'][0]['current'])->toBeFalse();
});

it('returns an empty result when ID is unreachable', function () {
    Http::fake(fn () => Http::response(null, 500));

    $user = User::factory()->create();

    expect(app(IdPortalClient::class)->appsFor($user))->toBe(['apps' => [], 'categories' => []]);
});

it('returns an empty result when the client is not configured', function () {
    config()->set('services.thijssensoftware.client_id', null);

    $user = User::factory()->create();

    expect(app(IdPortalClient::class)->appsFor($user))->toBe(['apps' => [], 'categories' => []]);

    Http::assertNothingSent();
});

it('caches the result for a user', function () {
    fakeIdResponses([
        ['slug' => 'zero', 'name' => 'Zero', 'initials' => 'Z', 'accent' => null, 'launch_url' => 'https://zero.test'],
    ]);

    $user = User::factory()->create();
    $client = app(IdPortalClient::class);

    $client->appsFor($user);
    $client->appsFor($user);

    // One token call + one apps call, reused from cache on the second invocation.
    Http::assertSentCount(2);
});

it('gives up on ID after two seconds', function () {
    $timeouts = [];

    Http::fake(function ($request, array $options) use (&$timeouts) {
        $timeouts[] = [$options['timeout'] ?? null, $options['connect_timeout'] ?? null];

        return str_ends_with($request->url(), '/oauth/token')
            ? Http::response(['access_token' => 'token-123', 'expires_in' => 900])
            : Http::response(['applications' => [], 'categories' => []]);
    });

    app(IdPortalClient::class)->appsFor(User::factory()->create());

    expect($timeouts)->toBe([[2, 2], [2, 2]]);
});

it('returns an empty result when ID times out', function () {
    Http::fake(fn () => throw new ConnectionException('Operation timed out'));

    $user = User::factory()->create();

    expect(app(IdPortalClient::class)->appsFor($user))->toBe(['apps' => [], 'categories' => []]);
});

it('sends the client credentials and the user email to ID', function () {
    fakeIdResponses([]);

    $user = User::factory()->create(['email' => 'ada@example.test']);

    app(IdPortalClient::class)->appsFor($user);

    Http::assertSent(fn ($request) => $request->url() === 'https://id.example.test/oauth/token'
        && $request['grant_type'] === 'client_credentials'
        && $request['client_id'] === 'client-id'
        && $request['client_secret'] === 'client-secret');
    Http::assertSent(fn ($request) => $request->url() === 'https://id.example.test/api/portal/apps'
        && $request['email'] === 'ada@example.test');
});

it('ignores a trailing slash on the ID url', function () {
    config()->set('services.thijssensoftware.base_url', 'https://id.example.test/');
    fakeIdResponses([
        ['slug' => 'zero', 'name' => 'Zero', 'initials' => 'Z', 'accent' => null, 'launch_url' => 'https://zero.test'],
    ]);

    expect(app(IdPortalClient::class)->appsFor(User::factory()->create())['apps'])->toHaveCount(1);
});

it('keeps the apps under the user for five minutes by default', function () {
    config()->set('services.thijssensoftware', collect(config('services.thijssensoftware'))->except('portal_cache_ttl')->all());
    fakeIdResponses([]);
    $this->freezeTime();

    $user = User::factory()->create();
    $key = 'portal-apps:v2:'.sha1($user->email);

    app(IdPortalClient::class)->appsFor($user);

    $this->travel(299)->seconds();
    expect(Cache::has($key))->toBeTrue();

    $this->travel(1)->seconds();
    expect(Cache::has($key))->toBeFalse();
});

it('does not cache a failed apps response', function () {
    Http::fake([
        'id.example.test/oauth/token' => Http::response(['access_token' => 'token-123', 'expires_in' => 900]),
        'id.example.test/api/portal/apps' => Http::response(['applications' => []], 500),
    ]);

    $user = User::factory()->create();

    expect(app(IdPortalClient::class)->appsFor($user))->toBe(['apps' => [], 'categories' => []])
        ->and(Cache::has('portal-apps:v2:'.sha1($user->email)))->toBeFalse();
});

it('does not ask for apps when ID refuses a token', function () {
    Http::fake(['id.example.test/oauth/token' => Http::response(['access_token' => 'token-123'], 401)]);

    expect(app(IdPortalClient::class)->appsFor(User::factory()->create()))->toBe(['apps' => [], 'categories' => []]);

    Http::assertSentCount(1);
});

it('keeps the token until thirty seconds before it expires', function (mixed $expiresIn, int $seconds) {
    Http::fake([
        'id.example.test/oauth/token' => Http::response(['access_token' => 'token-123', 'expires_in' => $expiresIn]),
        'id.example.test/api/portal/apps' => Http::response(['applications' => [], 'categories' => []]),
    ]);
    $this->freezeTime();

    app(IdPortalClient::class)->appsFor(User::factory()->create());

    $this->travel($seconds - 1)->seconds();
    expect(Cache::get('portal-client-token'))->toBe('token-123');

    $this->travel(1)->seconds();
    expect(Cache::has('portal-client-token'))->toBeFalse();
})->with([
    'from expires_in' => [900, 870],
    'as a numeric string' => ['900', 870],
    'ten minutes when missing' => [null, 570],
    'at least a minute' => [10, 60],
]);
