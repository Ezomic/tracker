<?php

declare(strict_types=1);

namespace App\Providers;

use App\Database\SQLiteConnection;
use App\Jobs\SyncProjectDocsJob;
use App\Models\User;
use App\Support\Cast;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\DevCommands;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use PDO;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // The app is passwordless: turn off Fortify's password-confirmation gate
        // on the passkey routes. The EnsureEmailConfirmed middleware re-gates
        // them with an email-code re-auth instead.
        config(['fortify-options.passkeys.confirmPassword' => false]);

        $this->resolveAppName();

        Connection::resolverFor('sqlite', static fn (PDO|Closure $pdo, string $database, string $prefix, array $config): SQLiteConnection => new SQLiteConnection($pdo, $database, $prefix, $config));
    }

    /**
     * APP_NAME names the product, but an install that never set one (or still
     * carries the framework's stock "Laravel") is called Tracker. The mail
     * sender follows it unless MAIL_FROM_NAME was set to something of its own.
     */
    private function resolveAppName(): void
    {
        $name = $this->ownName(config('app.name')) ?? 'Tracker';

        config([
            'app.name' => $name,
            'mail.from.name' => $this->ownName(config('mail.from.name')) ?? $name,
        ]);
    }

    private function ownName(mixed $value): ?string
    {
        return is_string($value) && filled($value) && $value !== 'Laravel' ? $value : null;
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->configureRateLimiting();
        $this->configureDevCommands();
    }

    /**
     * Replaces the framework's `composer dev` worker, which only listens to the
     * default queue. Production runs a separate worker for the docs queue.
     */
    protected function configureDevCommands(): void
    {
        DevCommands::artisan('queue:listen --queue=default,'.SyncProjectDocsJob::QUEUE.' --tries=1 --timeout=0', 'queue');
    }

    /**
     * Reads and writes get separate budgets. A list-then-patch loop over a few
     * hundred issues, or an ingest burst from another app, would exhaust a
     * shared 60/minute in seconds on reads that cost almost nothing.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('api-read', fn (Request $request): Limit => Limit::perMinute(1200)->by($this->apiRateKey($request)));

        RateLimiter::for('api-write', fn (Request $request): Limit => Limit::perMinute(600)->by($this->apiRateKey($request)));

        // Each draft is a paid call to Claude.
        RateLimiter::for('issue-drafts', fn (Request $request): Limit => Limit::perHour(20)->by($this->apiRateKey($request)));

        // And each chat message, though a conversation sends many short ones.
        RateLimiter::for('issue-chat', fn (Request $request): Limit => Limit::perHour(60)->by($this->apiRateKey($request)));

        // So is each readiness check.
        RateLimiter::for('readiness-checks', fn (Request $request): Limit => Limit::perHour(30)->by($this->apiRateKey($request)));

        // The start dialog asks for a run context each time it opens; most answers come from the cache, so its own, roomier limit.
        RateLimiter::for('agent-context-drafts', fn (Request $request): Limit => Limit::perHour(60)->by($this->apiRateKey($request)));

        // The AI tab asks for a running build's progress every few seconds while it is open.
        RateLimiter::for('agent-progress', fn (Request $request): Limit => Limit::perMinute(30)->by($this->apiRateKey($request)));

        // The build status page and the board's badges each ask about every 30 seconds; GitHub is
        // read once for everyone (BuildStatusSnapshotAction), so this only stops a runaway tab.
        RateLimiter::for('build-status', fn (Request $request): Limit => Limit::perMinute(30)->by($this->apiRateKey($request)));
    }

    private function apiRateKey(Request $request): string
    {
        return $request->user()?->id !== null
            ? 'user:'.$request->user()->id
            : 'ip:'.Cast::string($request->ip());
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        // Surface N+1 lazy loads and silently discarded mass-assignments during
        // development and tests; stay lenient in prod. Missing-attribute strictness
        // is deliberately left off: the app legitimately selects partial columns.
        $strict = ! app()->isProduction();
        Model::preventLazyLoading($strict);
        Model::preventSilentlyDiscardingAttributes($strict);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        // The API docs (Scramble at /docs/api) are internal reference; any
        // signed-in user may view them, in every environment.
        Gate::define('viewApiDocs', fn (?User $user): bool => $user !== null);

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
