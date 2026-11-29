<?php

declare(strict_types=1);

use App\Enums\OrganizationRole;
use App\Enums\ProjectLevel;
use App\Mail\LoginCodeMail;
use App\Mail\OrganizationInvitationMail;
use App\Models\Invitation;
use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;

function submitRegistration(string $email, string $name = 'Ada Lovelace'): TestResponse
{
    return test()->post('/register', ['name' => $name, 'email' => $email]);
}

/**
 * The error shown for each of a run of wrong codes, as the visitor sees it.
 *
 * @return list<string>
 */
function wrongCodeErrors(int $attempts): array
{
    $errors = [];

    for ($i = 0; $i < $attempts; $i++) {
        test()->from('/login/code/verify')
            ->post('/login/code/verify', ['code' => '000000'])
            ->assertRedirect('/login/code/verify');

        $errors[] = test()->get('/login/code/verify')->inertiaProps('errors.code');
    }

    return $errors;
}

beforeEach(fn () => Mail::fake());

it('creates an account for an address with an open invitation', function () {
    openInvitation('ada@example.com');

    submitRegistration('ada@example.com')->assertRedirect(route('login.code.verify'));

    $user = User::query()->where('email', 'ada@example.com')->sole();
    expect($user->organizations()->count())->toBe(1)
        ->and($user->organizations()->sole()->roleFor($user))->toBe(OrganizationRole::Owner);
    Mail::assertQueued(LoginCodeMail::class, fn ($mail) => $mail->hasTo('ada@example.com'));
});

it('matches the invitation regardless of case and surrounding whitespace', function (string $submitted) {
    openInvitation('ada@example.com');

    submitRegistration($submitted)->assertRedirect(route('login.code.verify'));

    expect(User::query()->sole()->email)->toBe('ada@example.com')
        ->and(session('login-code-email'))->toBe('ada@example.com');
    Mail::assertQueued(LoginCodeMail::class, fn ($mail) => $mail->hasTo('ada@example.com'));
})->with([
    'upper case' => ['ADA@EXAMPLE.COM'],
    'mixed case' => ['Ada@Example.com'],
    'spaces' => ['  ada@example.com  '],
    'tabs and newlines' => ["\tAda@example.com\r\n"],
    'non-breaking space' => ["\u{00A0}ada@example.com\u{00A0}"],
]);

it('creates nothing for an address without an open invitation', function (string $invited, string $submitted, array $attributes) {
    openInvitation($invited, $attributes);
    $organizations = Organization::query()->count();

    submitRegistration($submitted)
        ->assertRedirect(route('login.code.verify'))
        ->assertSessionHasNoErrors();

    expect(User::query()->count())->toBe(0)
        ->and(Organization::query()->count())->toBe($organizations);
    Mail::assertNothingOutgoing();
})->with([
    'another address' => ['grace@example.com', 'ada@example.com', []],
    'expired' => ['ada@example.com', 'ada@example.com', fn () => ['expires_at' => now()->subSecond()]],
    'expiring this instant' => ['ada@example.com', 'ada@example.com', function () {
        $this->freezeSecond();

        return ['expires_at' => now()];
    }],
    'accepted' => ['ada@example.com', 'ada@example.com', fn () => ['accepted_at' => now()]],
    'plus address of an invited one' => ['ada@example.com', 'ada+spam@example.com', []],
    'base of an invited plus address' => ['ada+work@example.com', 'ada@example.com', []],
    'dotted variant' => ['ada@example.com', 'a.da@example.com', []],
    'cyrillic lookalike' => ['ada@example.com', "\u{0430}da@example.com", []],
    'accented lookalike' => ['ada@example.com', "\u{00E1}da@example.com", []],
    'dotted capital i' => ['ivy@example.com', "\u{0130}vy@example.com", []],
    'like wildcard underscore' => ['ada@example.com', 'a_a@example.com', []],
    'like wildcard percent' => ['ada@example.com', 'a%@example.com', []],
    'lookalike domain' => ['ada@example.com', 'ada@example.com.evil.test', []],
]);

it('creates nothing once an invitation has been revoked', function () {
    [$organization, $owner] = organizationWith(OrganizationRole::Owner);
    $invitation = openInvitation('ada@example.com', ['organization_id' => $organization->id]);

    $this->actingAs($owner)
        ->delete("/settings/invitations/{$invitation->id}")
        ->assertRedirect();
    $this->app['auth']->logout();

    submitRegistration('ada@example.com')->assertRedirect(route('login.code.verify'));

    expect(User::query()->where('email', 'ada@example.com')->exists())->toBeFalse();
    Mail::assertNothingOutgoing();
});

it('answers invited, uninvited and registered addresses identically', function () {
    openInvitation('invited@example.com');
    User::factory()->create(['email' => 'registered@example.com']);

    $answers = collect(['invited@example.com', 'registered@example.com', 'stranger@example.com'])
        ->map(function (string $email) {
            $this->flushSession();
            $response = $this->from('/register')->post('/register', ['name' => 'Ada', 'email' => $email]);

            expect(session('login-code-email'))->toBe($email);

            return [
                'status' => $response->getStatusCode(),
                'location' => $response->headers->get('Location'),
                'content' => $response->getContent(),
                'session' => collect(array_keys(session()->all()))->sort()->values()->all(),
            ];
        });

    expect($answers->unique()->count())->toBe(1);
});

it('keeps mailing a code to an existing account without an invitation', function (string $path) {
    $user = User::factory()->create(['email' => 'taken@example.com', 'name' => 'Original']);

    $this->post($path, ['name' => 'Impersonator', 'email' => 'Taken@Example.com'])
        ->assertRedirect(route('login.code.verify'));

    expect(User::query()->count())->toBe(1)
        ->and($user->fresh()->name)->toBe('Original')
        ->and(Organization::query()->count())->toBe(0);
    Mail::assertQueued(LoginCodeMail::class, fn ($mail) => $mail->hasTo('taken@example.com'));
})->with(['/register', '/login/code']);

it('creates nothing when a login code is requested for an unknown address', function (bool $invited) {
    if ($invited) {
        openInvitation('ada@example.com');
    }
    $organizations = Organization::query()->count();

    $this->post('/login/code', ['email' => 'ada@example.com'])
        ->assertRedirect(route('login.code.verify'));

    expect(User::query()->count())->toBe(0)
        ->and(Organization::query()->count())->toBe($organizations);
    Mail::assertNothingOutgoing();
})->with(['uninvited' => [false], 'invited' => [true]]);

it('answers wrong codes for an unknown address like those for a real one', function (string $path) {
    User::factory()->create(['email' => 'real@example.com']);

    $errors = collect(['real@example.com', 'stranger@example.com'])
        ->map(function (string $email) use ($path) {
            $this->flushSession();
            $this->post($path, ['name' => 'Ada', 'email' => $email]);

            return wrongCodeErrors(7);
        });

    expect($errors[1])->toBe($errors[0])
        ->and($errors[1][0])->toBe('That code is incorrect.')
        ->and($errors[1][6])->toBe('This code has expired. Request a new one.');
    $this->assertGuest();
})->with(['/register', '/login/code']);

it('expires the code for an unknown address when a real one would', function (string $path) {
    $this->post($path, ['name' => 'Ada', 'email' => 'stranger@example.com']);

    $this->travel(9)->minutes();
    expect(wrongCodeErrors(1))->toBe(['That code is incorrect.']);

    $this->travel(11)->minutes();
    expect(wrongCodeErrors(1))->toBe(['This code has expired. Request a new one.']);
})->with(['/register', '/login/code']);

it('answers a wrong code for a service account like one for an unknown address', function () {
    User::factory()->create(['email' => 'bot@service.invalid', 'is_service' => true]);

    $this->post('/login/code', ['email' => 'bot@service.invalid']);

    expect(wrongCodeErrors(1))->toBe(['That code is incorrect.']);
    Mail::assertNothingOutgoing();
});

it('rejects over-long values whether or not the address is invited', function () {
    $long = str_repeat('a', 250).'@example.com';
    openInvitation($long);

    submitRegistration($long)->assertSessionHasErrors('email');
    $this->flushSession();
    submitRegistration('ada@example.com', str_repeat('a', 256))->assertSessionHasErrors('name');
    $this->flushSession();
    $this->post('/login/code', ['email' => str_repeat('a', 100000).'@example.com'])
        ->assertSessionHasErrors('email');

    expect(User::query()->count())->toBe(0);
    Mail::assertNothingOutgoing();
});

it('still throttles registration', function () {
    for ($i = 0; $i < 3; $i++) {
        submitRegistration('stranger@example.com')->assertRedirect();
    }

    submitRegistration('Stranger@example.com')->assertTooManyRequests();
});

it('still throttles code verification for an unknown address', function () {
    submitRegistration('stranger@example.com');

    for ($i = 0; $i < 10; $i++) {
        $this->withCookie(config('session.cookie'), session()->getId())
            ->post('/login/code/verify', ['code' => '000000'])
            ->assertRedirect();
    }

    $this->withCookie(config('session.cookie'), session()->getId())
        ->post('/login/code/verify', ['code' => '000000'])
        ->assertTooManyRequests();
});

it('offers a guest no other way to create an account', function (string $path) {
    $this->postJson($path, ['name' => 'Ada', 'email' => 'ada@example.com'])
        ->assertClientError();

    expect(User::query()->count())->toBe(0);
})->with([
    '/user/passkeys',
    '/passkeys/login',
    '/api/register',
    '/api/user',
    '/api/members',
    '/login',
]);

it('takes an invited newcomer from the invitation link to membership', function () {
    [$organization, $owner] = organizationWith(OrganizationRole::Owner);
    $project = Project::factory()->create(['key' => 'THI', 'organization_id' => $organization->id]);

    $this->actingAs($owner)->post('/settings/invitations', [
        'email' => 'New.Person@Example.com',
        'role' => 'guest',
        'project_id' => $project->id,
        'level' => 'write',
    ])->assertRedirect();
    $this->app['auth']->logout();
    $this->flushSession();

    $link = '';
    Mail::assertQueued(OrganizationInvitationMail::class, function (OrganizationInvitationMail $mail) use (&$link) {
        $link = $mail->acceptUrl;

        return true;
    });

    $this->get($link)->assertInertia(fn ($page) => $page
        ->where('state', 'guest')
        ->where('hasAccount', false));

    submitRegistration('new.person@example.com', 'New Person')
        ->assertRedirect(route('login.code.verify'));

    $code = '';
    Mail::assertQueued(LoginCodeMail::class, function (LoginCodeMail $mail) use (&$code) {
        $code = $mail->code;

        return true;
    });

    $this->post('/login/code/verify', ['code' => $code])->assertRedirect($link);

    $this->get($link)->assertRedirect(route('projects.board', 'THI'));

    $user = User::query()->where('email', 'new.person@example.com')->sole();
    expect($organization->roleFor($user))->toBe(OrganizationRole::Guest)
        ->and($project->grantFor($user))->toBe(ProjectLevel::Write)
        ->and($user->organizations()->count())->toBe(2)
        ->and(Invitation::query()->sole()->accepted_at)->not->toBeNull();
});
