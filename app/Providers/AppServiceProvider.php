<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\AssessmentFormPdfRenderer;
use App\Contracts\GoogleIdTokenVerifier as GoogleIdTokenVerifierContract;
use App\Enums\UserRole;
use App\Filament\Handlers\ExportFailureHandler;
use App\Filament\Navigation\ModuleAwareNavigationManager;
use App\Filament\Plugins\Widgets\PennantFeatureAdoptionWidget;
use App\Http\Controllers\ApproveMcpAuthorizationController;
use App\Http\Controllers\McpAuthorizationController;
use App\Http\Middleware\EnsureMcpOAuthEnabled;
use App\Http\Middleware\RequireOwnPasskeyEnrollmentConfirmation;
use App\Mcp\McpOAuth;
use App\Mcp\OAuth\CoordinatedAuthCodeGrant;
use App\Mcp\OAuth\CoordinatedRefreshTokenGrant;
use App\Models\Passkey;
use App\Models\StudentTransaction;
use App\Models\User;
use App\Modules\CompatibilityChecker;
use App\Modules\InstalledModuleCatalog;
use App\Modules\ModuleManifestRepository;
use App\Modules\ModuleStateRepository;
use App\Modules\RegistryClient;
use App\Modules\Runtime\ExtensionInstallerService;
use App\Modules\Runtime\RuntimeExtensionAutoloader;
use App\Modules\Runtime\RuntimeExtensionStore;
use App\Modules\Runtime\SafeZipExtractor;
use App\Modules\VersionConstraint;
use App\Observers\StudentTransactionObserver;
use App\Scout\TermDatabaseEngine;
use App\Services\Audit\AuditJobContext;
use App\Services\ChangelogService;
use App\Services\GeneralSettingsService;
use App\Services\LaravelAssessmentFormPdfRenderer;
use App\Services\Newsletter\NewsletterSettingsService;
use App\Services\Newsletter\NewsletterSubscriptionService;
use App\Services\VersionService;
use App\Support\HostingSecurity;
use App\Support\Octane\DisconnectSqliteConnections;
use App\Support\RuntimeSecurity;
use DateInterval;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationManager;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Foundation\DevCommands;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\View\FileViewFinder;
use Laravel\Passkeys\Passkeys;
use Laravel\Passport\Bridge\AuthCodeRepository;
use Laravel\Passport\Bridge\RefreshTokenRepository;
use Laravel\Passport\Http\Controllers\ApproveAuthorizationController;
use Laravel\Passport\Http\Controllers\AuthorizationController;
use Laravel\Passport\Passport;
use Laravel\Pennant\Feature;
use Laravel\Scout\EngineManager;
use League\OAuth2\Server\AuthorizationServer;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use RuntimeException;
use STS\FilamentImpersonate\Events\EnterImpersonation;
use STS\FilamentImpersonate\Events\LeaveImpersonation;
use Throwable;

final class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(AuthorizationController::class, McpAuthorizationController::class);
        $this->app->bind(ApproveAuthorizationController::class, ApproveMcpAuthorizationController::class);
        $this->app->bind(GoogleIdTokenVerifierContract::class, \App\Services\Auth\GoogleIdTokenVerifier::class);
        $this->app->when(McpAuthorizationController::class)
            ->needs(StatefulGuard::class)
            ->give(fn () => Auth::guard(config('passport.guard', 'web')));

        $this->app->scoped(GeneralSettingsService::class);
        $this->app->scoped(AuditJobContext::class);
        $this->app->scoped(\App\Services\GradeReleaseService::class);
        $this->app->singleton(DisconnectSqliteConnections::class);
        $this->app->singleton(ExportFailureHandler::class);
        $this->app->singleton(InstalledModuleCatalog::class);
        $this->app->singleton(RuntimeExtensionStore::class);
        $this->app->singleton(RuntimeExtensionAutoloader::class);
        $this->app->singleton(SafeZipExtractor::class);
        $this->app->scoped(ExtensionInstallerService::class);
        $this->app->scoped(ModuleManifestRepository::class);
        $this->app->scoped(ModuleStateRepository::class);
        $this->app->scoped(NavigationManager::class, static fn (): NavigationManager => new ModuleAwareNavigationManager);
        $this->app->singleton(RegistryClient::class);
        $this->app->singleton(VersionConstraint::class);
        $this->app->scoped(CompatibilityChecker::class);
        $this->app->scoped(\App\Enterprise\CapabilityRegistry::class);
        $this->app->scoped(\App\Enterprise\CapabilityAccessService::class);
        $this->app->scoped(\App\Enterprise\EntitlementService::class);

        $this->registerInstalledModuleProviders();

        $this->app->resolving(Migrator::class, function (Migrator $migrator): void {
            $migrationPath = (string) config('modules.paths.generator.migration.path');

            foreach ($this->app->make(ModuleManifestRepository::class)->installed() as $module) {
                $path = $module->path.'/'.$migrationPath;

                if (is_dir($path)) {
                    $migrator->path($path);
                }
            }
        });

        // scoped = one instance per HTTP request, so Auth is always available when first used
        $this->app->scoped(NewsletterSettingsService::class);
        $this->app->scoped(NewsletterSubscriptionService::class);
        $this->app->scoped(\App\Services\Ai\AiEndpointGuard::class);
        $this->app->scoped(\App\Services\Ai\AiSettingsService::class);
        $this->app->scoped(\App\Services\Ai\AiModelFetchService::class);
        $this->app->scoped(\App\Services\SentrySettingsService::class);
        $this->app->scoped(\App\Services\ErrorReportingService::class);
        $this->app->scoped(\App\Services\ObservabilityToolsSettingsService::class);
        $this->app->scoped(\App\Services\TenantContext::class);
        $this->app->scoped(\App\Services\StudentConfigurationService::class);
        $this->app->scoped(\App\Services\FeatureAccessService::class);
        $this->app->scoped(\App\Services\Documents\DocumentTemplateSettingsService::class);
        $this->app->scoped(\App\Services\Documents\DocumentTemplateRegistry::class);
        $this->app->bind(AssessmentFormPdfRenderer::class, LaravelAssessmentFormPdfRenderer::class);

        $this->app->singleton(\Tighten\Ziggy\BladeRouteGenerator::class, function (): \Tighten\Ziggy\BladeRouteGenerator {
            return new class extends \Tighten\Ziggy\BladeRouteGenerator
            {
                public function generate(array|string|null $group = null, ?string $nonce = null, ?bool $json = false): string
                {
                    $ziggyManifestHash = is_file(config_path('ziggy.php')) ? (string) filemtime(config_path('ziggy.php')) : '';
                    $cacheKey = 'ziggy_blade_script_'.md5(serialize([$group, $nonce, $json, config('app.url'), config('app.version'), $ziggyManifestHash]));

                    return \Illuminate\Support\Facades\Cache::remember($cacheKey, 3600, function () use ($group, $nonce, $json): string {
                        return parent::generate($group, $nonce, $json);
                    });
                }
            };
        });
    }

    /**
     * Bootstrap application services, rate limiters, and route events.
     */
    public function boot(): void
    {
        $this->guardAgainstUnpatchedRuntime();

        \Spatie\Activitylog\Models\Activity::creating(
            static fn (\Spatie\Activitylog\Models\Activity $activity) => app(\App\Services\Audit\AuditEventContext::class)->capture($activity)
        );

        PasswordRule::defaults(function (): PasswordRule {
            return $this->app->isProduction()
                ? PasswordRule::min(12)->letters()->mixedCase()->numbers()->symbols()
                : PasswordRule::min(8)->letters()->numbers();
        });

        $this->resetPhpSpreadsheetValueBinderBetweenUnitsOfWork();

        // Global (command palette) search: every term of a multi-word query must
        // match, instead of the whole query being treated as one literal phrase.
        resolve(EngineManager::class)->extend('database', static fn (): TermDatabaseEngine => new TermDatabaseEngine);

        RateLimiter::for('global-search', function (Request $request): Limit {
            return Limit::perMinute(90)
                ->by($request->user()?->getAuthIdentifier() ?? $request->ip());
        });

        RateLimiter::for('api', function (Request $request): Limit {
            $limit = (int) config('api.rate_limit', 60);
            if ($request->user() !== null && $request->is('api/v1/desktop/*', 'api/v1/admin/*')) {
                $limit = max($limit, (int) config('api.admin_rate_limit', 300));
            }

            return Limit::perMinute($limit)
                ->by($request->user()?->getAuthIdentifier() ?? $request->ip());
        });

        RateLimiter::for('signup-email-lookup', function (Request $request): Limit {
            return Limit::perMinute(10)->by($request->ip());
        });

        RateLimiter::for('signup-send-otp', function (Request $request): array {
            $normalizedEmail = mb_strtolower(mb_trim((string) $request->input('email')));
            $limit = (int) config('api.otp_rate_limit', 5);

            return [
                Limit::perMinute($limit)->by('email:'.$normalizedEmail),
                Limit::perMinute($limit)->by('ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('signup-attempt', function (Request $request): array {
            $normalizedEmail = mb_strtolower(mb_trim((string) $request->input('email')));
            $limit = (int) config('api.login_rate_limit', 5);

            return [
                Limit::perMinute($limit)->by('email:'.$normalizedEmail),
                Limit::perMinute($limit)->by('ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('login', function (Request $request): array {
            $limit = (int) config('security.login_rate_limit', 5);
            $ipLimit = (int) config('security.login_ip_rate_limit', 30);
            $normalizedEmail = mb_strtolower(mb_trim((string) $request->input('email')));

            return [
                Limit::perMinute($limit)->by('email:'.$normalizedEmail),
                Limit::perMinute($ipLimit)->by('ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('two-factor', function (Request $request): Limit {
            $userId = $request->session()->get('auth.2fa.id');

            return Limit::perMinute((int) config('security.two_factor_rate_limit', 10))
                ->by($userId ? 'user:'.$userId : 'ip:'.$request->ip());
        });

        RateLimiter::for('two-factor-email', function (Request $request): Limit {
            $userId = $request->session()->get('auth.2fa.id');

            return Limit::perMinute((int) config('security.two_factor_email_rate_limit', 3))
                ->by($userId ? 'user:'.$userId : 'ip:'.$request->ip());
        });

        RateLimiter::for('passkey', function (Request $request): Limit {
            return Limit::perMinute((int) config('security.passkey_rate_limit', 10))
                ->by($request->ip());
        });

        RateLimiter::for('passkey-reauth', function (Request $request): Limit {
            $userId = $request->user()?->getAuthIdentifier();

            return Limit::perMinute(6)
                ->by($userId !== null ? 'user:'.$userId : 'ip:'.$request->ip());
        });

        RateLimiter::for('passkey-reauth-email', function (Request $request): Limit {
            $userId = $request->user()?->getAuthIdentifier();

            return Limit::perMinute((int) config('security.two_factor_email_rate_limit', 3))
                ->by($userId !== null ? 'user:'.$userId : 'ip:'.$request->ip());
        });

        RateLimiter::for('magic-link', function (Request $request): array {
            $limit = (int) config('security.magic_link_rate_limit', 5);
            $normalizedEmail = mb_strtolower(mb_trim((string) $request->input('email')));

            return [
                Limit::perMinute($limit)->by('email:'.$normalizedEmail),
                Limit::perMinute($limit)->by('ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('password-reset', function (Request $request): array {
            $limit = (int) config('security.password_reset_rate_limit', 5);
            $normalizedEmail = mb_strtolower(mb_trim((string) $request->input('email')));

            return [
                Limit::perMinute($limit)->by('email:'.$normalizedEmail),
                Limit::perMinute($limit)->by('ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('api-login', function (Request $request): Limit {
            return Limit::perMinute((int) config('api.login_rate_limit', 5))
                ->by(mb_strtolower((string) $request->input('email')).'|'.$request->ip());
        });

        RateLimiter::for('api-otp', function (Request $request): array {
            $limit = (int) config('api.otp_rate_limit', 5);

            return [
                Limit::perMinute($limit)->by('challenge:'.(string) $request->input('challenge_id')),
                Limit::perMinute($limit)->by('ip:'.$request->ip()),
            ];
        });

        RateLimiter::for('ai-chat', function (Request $request): Limit {
            return Limit::perMinute((int) config('api.ai_rate_limit', 30))
                ->by($request->user()?->getAuthIdentifier() ?? $request->ip());
        });

        RateLimiter::for('mcp', function (Request $request): Limit {
            return Limit::perMinute((int) config('api.mcp.rate_limit', 30))
                ->by($request->user()?->getAuthIdentifier() ?? $request->ip());
        });

        RateLimiter::for('mcp-registration', fn (Request $request): Limit => Limit::perMinute(10)->by($request->ip()));

        RateLimiter::for('mcp-token', fn (Request $request): Limit => Limit::perMinute(20)->by($request->ip()));

        RateLimiter::for('public-enrollment-otp-request', function (Request $request): array {
            $normalizedEmail = mb_strtolower(mb_trim((string) $request->input('email')));

            return [
                Limit::perMinute(5)->by('ip:'.$request->ip()),
                Limit::perMinute(3)->by('email:'.$normalizedEmail.'|ip:'.$request->ip()),
                Limit::perMinutes(10, 6)->by('email:'.$normalizedEmail),
            ];
        });

        RateLimiter::for('public-enrollment-lookup', function (Request $request): array {
            $normalizedEmail = mb_strtolower(mb_trim((string) $request->input('email')));

            return [
                Limit::perMinute(15)->by('ip:'.$request->ip()),
                Limit::perMinute(10)->by('email:'.$normalizedEmail),
            ];
        });

        RateLimiter::for('public-enrollment-submit', fn (Request $request): Limit => Limit::perMinute(10)->by($request->ip()));

        Passport::tokensCan([
            McpOAuth::READ => 'Read data available to your account through MCP.',
            McpOAuth::WRITE => 'Create, update, or delete data through available MCP tools, within your existing permissions.',
            McpOAuth::STUDENT_ACTION => 'Submit safe student self-service requests (pending advising plan, credential request, help ticket, campus event RSVP) on your own account only.',
        ]);
        Passport::defaultScopes([McpOAuth::READ]);
        Passport::tokensExpireIn(now()->addHour());
        Passport::refreshTokensExpireIn(now()->addDays(30));
        Passport::authorizationView('mcp.authorize');

        $this->app->booted(function (): void {
            $routes = $this->app->make('router')->getRoutes();

            foreach (['passport.authorizations.authorize', 'passport.authorizations.approve', 'passport.authorizations.deny'] as $routeName) {
                $route = $routes->getByName($routeName);
                if ($route !== null) {
                    $route->middleware([EnsureMcpOAuthEnabled::class]);
                }
            }

            $tokenRoute = $routes->getByName('passport.token');
            if ($tokenRoute !== null) {
                $tokenRoute->middleware([EnsureMcpOAuthEnabled::class, 'throttle:mcp-token']);
            }
        });

        // Validate and consume one-time credentials under the same database
        // row locks used by account-wide revocation, including across replicas.
        $this->app->afterResolving(AuthorizationServer::class, function (AuthorizationServer $server): void {
            $authCodeGrant = new CoordinatedAuthCodeGrant(
                $this->app->make(AuthCodeRepository::class),
                $this->app->make(RefreshTokenRepository::class),
                new DateInterval('PT10M'),
            );
            $authCodeGrant->setRefreshTokenTTL(Passport::refreshTokensExpireIn());
            $server->enableGrantType($authCodeGrant, Passport::tokensExpireIn());

            $refreshGrant = new CoordinatedRefreshTokenGrant($this->app->make(RefreshTokenRepository::class));
            $refreshGrant->setRefreshTokenTTL(Passport::refreshTokensExpireIn());
            $server->enableGrantType($refreshGrant, Passport::tokensExpireIn());
            $server->revokeRefreshTokens(Passport::$revokeRefreshTokenAfterUse);
        });

        $this->guardMassAssignment();
        StudentTransaction::observe(StudentTransactionObserver::class);

        Passkeys::useUserModel(User::class);
        Passkeys::usePasskeyModel(Passkey::class);

        Event::listen([EnterImpersonation::class, LeaveImpersonation::class], static function (): void {
            if (request()->hasSession()) {
                RequireOwnPasskeyEnrollmentConfirmation::clearStepUp(request()->session());
                app(\App\Services\TenantContext::class)->clear();

                return;
            }

            if (\Illuminate\Support\Facades\Session::isStarted()) {
                app(\App\Services\TenantContext::class)->clear();

                return;
            }

            app(\App\Services\TenantContext::class)->reset();
        });

        if (app()->environment('production') && HostingSecurity::usesHttps((string) config('app.url'))) {
            URL::forceScheme('https');
        }

        Gate::define('viewApiDocs', fn (User $user): bool => $user->hasRole('super_admin'));
        Gate::define('viewLaralyze', function (?User $user): bool {
            if (! $user instanceof User) {
                return false;
            }

            if (in_array($user->role, [UserRole::SuperAdmin, UserRole::Developer], true)) {
                return true;
            }

            return $user->hasAnyRole([UserRole::Developer->value, UserRole::SuperAdmin->value]);
        });

        Livewire::component(
            'daacreators.pennant-manager.widgets.feature-adoption-widget',
            PennantFeatureAdoptionWidget::class,
        );

        if ($this->app->runningInConsole()) {
            Event::listen(\Illuminate\Console\Events\CommandStarting::class, function (\Illuminate\Console\Events\CommandStarting $event): void {
                if ($event->command === 'wayfinder:generate') {
                    $current = ini_get('memory_limit');
                    if ($current !== '-1') {
                        ini_set('memory_limit', '512M');
                    }
                }
            });
        }

        $this->definePennantFeatures();

        // Dynamically populate the Filament Feature Showcase config from
        // GitHub releases (stable only) and version.json only when serving
        // a Filament panel, so non-Filament routes and CLI runs do not block
        // on showcase cache lookups or outbound GitHub fetches.
        Filament::serving(function (): void {
            $this->syncFeatureShowcaseConfig();
        });

        $this->configureDevCommands();

        $this->app->booted(function (): void {
            $this->removeMissingViewFinderPaths();
            $this->applySentrySettings();
            $this->applyAiSettings();
        });
    }

    /**
     * Keep Horizon out of the `php artisan dev` stack unless it is asked for.
     *
     * Horizon registers itself during its service provider's register() phase
     * and calls DevCommands::except('queue') at that point, which removes the
     * default queue listener so only Horizon drains the queues. With the
     * database queue driver this app ships with, Horizon has no Redis to
     * supervise, so it is dead weight in local development.
     *
     * DevCommands::except() replaces the excluded list wholesale rather than
     * appending to it, and every provider's register() has already run by the
     * time boot() executes, so overriding it here is safe: listing only
     * "horizon" drops Horizon and lets the default `queue:listen` worker come
     * back, giving the same process set as the composer "dev" script.
     */
    private function configureDevCommands(): void
    {
        if (! config('horizon.dev_command')) {
            DevCommands::except('horizon');
        }
    }

    /**
     * Keep Eloquent's mass-assignment protection switched on.
     *
     * `Model::unguard()` used to be called here, which turned every
     * `$fillable` array in the codebase into decoration: `isFillable()`
     * answered `true` for every attribute and `fillableFromArray()`
     * handed back the whole payload. Any handler that passed request data
     * to `fill()` could therefore write any column of the model, including
     * `password`, `role`, `user_id` and `school_id`.
     *
     * The allowlists on the models are now the only thing standing between
     * a request payload and a column, so they have to be honoured:
     *
     * - `preventSilentlyDiscardingAttributes()` makes a mass-assignment
     *   attempt against a non-fillable attribute raise instead of quietly
     *   dropping the value. That turns a silent data-loss bug into a loud
     *   failure, which is what we want everywhere the code is developed and
     *   tested. It stays off in production so that a stray extra key cannot
     *   turn a working request into a 500; the attribute is discarded either
     *   way, so the protection itself does not depend on this switch.
     *
     * Laravel 13 has no `preventSilentlyDroppingAttributes()` counterpart,
     * so there is nothing else to configure here.
     */
    private function guardMassAssignment(): void
    {
        Model::preventSilentlyDiscardingAttributes(! $this->app->environment('production'));
    }

    /**
     * Refuse to run on a PHP interpreter that predates the October 2026
     * security release.
     *
     * PHP 8.5.12 fixes CVE-2026-109618 and CVE-2026-109619, two critical
     * unauthenticated remote code execution flaws. The PHP project states
     * that upgrading is the only complete mitigation, so a production
     * deployment on an older patch release must stop serving traffic rather
     * than expose student data.
     *
     * Local and testing environments only warn. A developer workstation
     * running an unpatched interpreter is not internet reachable, and
     * hard failing there would block every contributor from running the test
     * suite on the machine they already have.
     */
    private function guardAgainstUnpatchedRuntime(): void
    {
        if (RuntimeSecurity::phpVersionIsSupported()) {
            return;
        }

        $message = RuntimeSecurity::phpVersionMessage();

        if ($this->app->environment('production')) {
            throw new RuntimeException($message);
        }

        Log::warning($message);
    }

    /**
     * Bootstrap any application services.
     */
    /**
     * Keep PhpSpreadsheet's global value binder from leaking between units of work.
     *
     * Maatwebsite installs the sheet or import currently being written as
     * PhpSpreadsheet's process-wide static value binder and never restores the
     * default. Exports in this application bind every value as text so that
     * identifiers keep their leading zeros, so a registrar export leaves a
     * force-to-text binder installed for the rest of the process. Every
     * spreadsheet built afterwards then has `setCellValue()` coerced to a
     * string, which silently turns formulas into literal text: a CHED Form B/C
     * report generated afterwards stored `=B25+C25` as that literal string, so
     * `getCalculatedValue()` returned the formula text and every total read
     * zero. In a queue worker that runs a registrar export and then a
     * regulatory report, that is a report filed with wrong numbers rather than
     * an error.
     *
     * Resetting at the request and job boundaries contains the leak without
     * having to trust Maatwebsite to restore it, and works on the write paths
     * that dispatch no events.
     */
    private function resetPhpSpreadsheetValueBinderBetweenUnitsOfWork(): void
    {
        $reset = static function (): void {
            Cell::setValueBinder(new DefaultValueBinder);
        };

        $this->app->terminating($reset);

        Event::listen([
            JobProcessing::class,
            JobProcessed::class,
            JobFailed::class,
            JobExceptionOccurred::class,
        ], $reset);

        $resetPennant = static function (): void {
            Feature::flushCache();
            if (app()->bound(\App\Services\FeatureAccessService::class)) {
                app(\App\Services\FeatureAccessService::class)->reset();
            }
        };

        $this->app->terminating($resetPennant);

        Event::listen(JobProcessing::class, $resetPennant);
    }

    private function definePennantFeatures(): void
    {
        foreach (\App\Services\FeatureToggleRegistry::allClasses() as $class) {
            Feature::define($class);
        }
    }

    /**
     * Dynamically sync the Filament Feature Showcase config with GitHub
     * releases (stable only) and the local version.json file.
     */
    private function syncFeatureShowcaseConfig(): void
    {
        try {
            $changelogService = app(ChangelogService::class);
            $versionService = app(VersionService::class);

            $versionData = $versionService->getVersionData();
            $showcaseChangelog = $changelogService->getShowcaseChangelog();

            // Prefer version.json version; fall back to latest GitHub stable release
            $currentVersion = ($versionData['version'] ?? null)
                ?? $changelogService->getLatestStableVersion()
                ?? config('filament-feature-showcase.current');

            config([
                'filament-feature-showcase.current' => $currentVersion,
            ]);

            // Only override changelog if GitHub returned data; otherwise keep config fallback
            if ($showcaseChangelog !== []) {
                config([
                    'filament-feature-showcase.changelog' => $showcaseChangelog,
                ]);
            }
        } catch (Throwable $e) {
            // Silently keep static config as fallback if dynamic fetch fails
            Log::warning('Failed to sync feature showcase config dynamically', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Apply admin-configured error reporting settings over the env-based defaults.
     * Best-effort: skipped during console setup/migration when the DB is unavailable.
     */
    private function applySentrySettings(): void
    {
        try {
            app(\App\Services\ErrorReportingService::class)->applyToConfig();
        } catch (Throwable $e) {
            Log::debug('Skipping error reporting settings sync', ['error' => $e->getMessage()]);
        }

        if (! \App\Support\ObservabilityRuntimeOverrides::isGeneratingConfigCache()) {
            try {
                app(\App\Services\ObservabilityToolsSettingsService::class)->applyToConfig();
            } catch (Throwable $e) {
                Log::debug('Skipping observability tools settings sync', ['error' => $e->getMessage()]);
            }
        }
    }

    /**
     * Apply admin-configured AI provider settings over the env-based defaults.
     */
    private function applyAiSettings(): void
    {
        try {
            app(\App\Services\Ai\AiSettingsService::class)->applyRuntimeConfig();
        } catch (Throwable $e) {
            Log::debug('Skipping AI settings sync', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Register all installed module service providers once at boot so toggling
     * module status in the database takes effect immediately with zero restart.
     * Runtime access is enforced by EnsureModuleEnabled, ModuleAvailabilityHook,
     * ModuleAwareNavigationManager, ModuleCallQueuedHandler, and ModuleMcpRegistry.
     */
    private function registerInstalledModuleProviders(): void
    {
        try {
            $manifests = $this->app->make(ModuleManifestRepository::class)->all();
        } catch (Throwable $exception) {
            Log::warning('Skipping installed module provider registration during bootstrap.', [
                'message' => $exception->getMessage(),
            ]);

            return;
        }

        foreach ($manifests as $manifest) {
            foreach ($manifest->providers as $providerClass) {
                if (
                    is_string($providerClass)
                    && class_exists($providerClass)
                    && is_subclass_of($providerClass, ServiceProvider::class)
                    && $this->app->getProvider($providerClass) === null
                ) {
                    $this->app->register($providerClass);
                }
            }
        }
    }

    private function removeMissingViewFinderPaths(): void
    {
        $finder = $this->app['view']->getFinder();

        if (! $finder instanceof FileViewFinder) {
            return;
        }

        $finder->setPaths($this->existingDirectories($finder->getPaths()));

        foreach ($finder->getHints() as $namespace => $hints) {
            $finder->replaceNamespace($namespace, $this->existingDirectories($hints));
        }

        $finder->flush();
    }

    /**
     * @param  array<int, string>  $paths
     * @return array<int, string>
     */
    private function existingDirectories(array $paths): array
    {
        return array_values(array_filter(
            $paths,
            is_dir(...),
        ));
    }
}
