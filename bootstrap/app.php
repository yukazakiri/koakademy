<?php

declare(strict_types=1);

/**
 * Worktree-friendly App\ class fallback.
 *
 * When a git worktree shares a symlinked vendor/ directory with its parent
 * checkout, Composer's autoloader resolves App\* classes to the parent
 * checkout's absolute paths. Guard registration behind is_link() so normal
 * checkouts and production images keep Composer's authoritative classmap
 * untouched without per-class filesystem stat overhead.
 */
if (is_link(__DIR__.'/../vendor')) {
    spl_autoload_register(function (string $class): bool {
        if (str_starts_with($class, 'App\\')) {
            $sub = str_replace('\\', '/', mb_substr($class, 4));
            $file = __DIR__."/../app/{$sub}.php";
            if (is_file($file)) {
                require_once $file;

                return true;
            }
        }

        return false;
    }, true, true);
}

use App\Http\Middleware\AuditRequestOutcome;
use App\Http\Middleware\EnsureAdministrativePortalAccess;
use App\Http\Middleware\EnsureApiEnabled;
use App\Http\Middleware\EnsureMcpEnabled;
use App\Http\Middleware\EnsureMobileApiAbility;
use App\Http\Middleware\FacultyIdValidationMiddleware;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetApiTenantContext;
use App\Http\Middleware\SetTenantContext;
use App\Http\Middleware\TrustCloudflareProxy;
use App\Modules\Runtime\RuntimeExtensionBootstrapper;
use App\Support\HostingSecurity;
use App\Support\ObservabilityRuntimeOverrides;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Sentry\Laravel\Integration;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',

    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance']);

        $middleware->redirectUsersTo(static function (Illuminate\Http\Request $request): string {
            $user = $request->user();

            return $user instanceof App\Models\User ? $user->homeUrl() : '/dashboard';
        });

        $middleware->trustProxies(at: HostingSecurity::trustedProxies());
        $middleware->trustHosts(at: HostingSecurity::trustedHostPatterns());

        // Runs after TrustProxies so the immediate peer is already verified.
        $middleware->append(TrustCloudflareProxy::class);
        $middleware->append(AuditRequestOutcome::class);

        $middleware->web(append: [
            App\Http\Middleware\EnsureModuleEnabled::class,
            App\Http\Middleware\ResetFeatureAccessState::class,
            App\Http\Middleware\EnsureSystemIsSetup::class,
            App\Http\Middleware\EnsureUserAccountAccess::class,
            HandleInertiaRequests::class,
            App\Http\Middleware\OnlineUserTrackingMiddleware::class,
            SetTenantContext::class,
            App\Http\Middleware\UseConfiguredAdminPasskeyOrigin::class,
            App\Http\Middleware\RequireOwnPasskeyEnrollmentConfirmation::class,
            SecurityHeaders::class,
        ]);

        $middleware->api(prepend: [EnsureApiEnabled::class, App\Http\Middleware\EnsureModuleEnabled::class, App\Http\Middleware\ResetFeatureAccessState::class], append: [App\Http\Middleware\EnsureUserAccountAccess::class, SetApiTenantContext::class, App\Http\Middleware\TrackApiPresenceMiddleware::class, SecurityHeaders::class]);
        $middleware->throttleApi('api');

        $middleware->appendToPriorityList(
            Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            App\Http\Middleware\EnsureUserAccountAccess::class,
        );

        // Revalidate web tenant context before route model binding so cross-school
        // or tenantless authenticated requests fail closed instead of binding records.
        $middleware->prependToPriorityList(
            Illuminate\Routing\Middleware\SubstituteBindings::class,
            SetTenantContext::class,
        );

        // Tenant resolution must run after authentication so bearer-token
        // requests are scoped instead of falling back to every school.
        $middleware->appendToPriorityList(
            App\Http\Middleware\EnsureUserAccountAccess::class,
            SetApiTenantContext::class,
        );

        // Record API presence after authentication & tenant context so admin portal
        // and presence endpoints immediately reflect the caller's latest active version.
        $middleware->appendToPriorityList(
            SetApiTenantContext::class,
            App\Http\Middleware\TrackApiPresenceMiddleware::class,
        );

        $middleware->alias([
            'faculty.verified' => FacultyIdValidationMiddleware::class,
            'administrators.only' => EnsureAdministrativePortalAccess::class,
            'faculty.only' => App\Http\Middleware\EnsureFacultyAccess::class,
            'student.only' => App\Http\Middleware\EnsureStudentAccess::class,
            'ensure.feature' => App\Http\Middleware\EnsureFeatureEnabled::class,
            'ensure.capability' => App\Http\Middleware\EnsureCapabilityEnabled::class,
            'ensure.module' => App\Http\Middleware\EnsureModuleEnabled::class,
            'tenant.context' => SetTenantContext::class,
            'api.ability' => EnsureMobileApiAbility::class,
            'api.tenant' => SetApiTenantContext::class,
            'api.enabled' => EnsureApiEnabled::class,
            'api.etag' => App\Http\Middleware\SupportApiEtag::class,
            'mcp.enabled' => EnsureMcpEnabled::class,
            'auth.mcp' => App\Http\Middleware\AuthenticateMcp::class,
            'passkey.reauth' => App\Http\Middleware\EnsurePasskeyReauthenticated::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (Illuminate\Http\Exceptions\PostTooLargeException $e, $request) {
            if ($request->expectsJson() || $request->is('classes/*/posts')) {
                return response()->json([
                    'error' => true,
                    'message' => 'The uploaded file(s) are too large. Maximum size is 50MB per file, 200MB total.',
                    'code' => 'POST_TOO_LARGE',
                ], 413);
            }
        });

        $exceptions->render(function (Throwable $e, $request) {
            if ($request->is('classes/*/posts') || $request->is('api/*') || $request->is('mcp/*')) {
                $statusCode = 500;
                $code = 'SERVER_ERROR';
                $headers = [];

                if ($e instanceof Illuminate\Auth\AuthenticationException) {
                    $statusCode = 401;
                    $code = 'UNAUTHENTICATED';
                } elseif ($e instanceof Illuminate\Validation\ValidationException) {
                    $statusCode = 422;
                    $code = 'VALIDATION_ERROR';

                    return response()->json([
                        'error' => true,
                        'message' => $e->getMessage(),
                        'errors' => $e->errors(),
                        'code' => $code,
                    ], $statusCode);
                } elseif ($e instanceof Symfony\Component\HttpKernel\Exception\HttpExceptionInterface) {
                    $statusCode = $e->getStatusCode();
                    $headers = $e->getHeaders();
                    $code = $statusCode === 403 ? 'FORBIDDEN' : ($statusCode === 404 ? 'NOT_FOUND' : 'HTTP_ERROR');
                } elseif ($e instanceof Spatie\Permission\Exceptions\UnauthorizedException) {
                    $statusCode = 403;
                    $code = 'FORBIDDEN';
                } elseif ($e instanceof Illuminate\Http\Exceptions\PostTooLargeException) {
                    $statusCode = 413;
                    $code = 'POST_TOO_LARGE';
                }

                $message = $statusCode >= 500 && ! config('app.debug')
                    ? 'An internal server error occurred.'
                    : $e->getMessage();

                return response()->json([
                    'error' => true,
                    'message' => $message,
                    'code' => $code,
                ], $statusCode, $headers);
            }
        });
        // Sentry stays registered unconditionally. The integration is inert
        // without a DSN, and gating it here would break the admin panel's
        // error reporting: AppServiceProvider::applySentrySettings() pushes a
        // database-configured DSN into config on the app's booted callback,
        // which runs after this file. The DSN, not this registration, is what
        // decides whether anything is sent.
        Integration::handles($exceptions);
    })->create();

// Load admin-saved observability overrides and active runtime extensions right
// after LoadConfiguration so vendor providers see active state and runtime
// PSR-4 overrides are prepended before RegisterProviders runs.
$app->afterBootstrapping(
    LoadConfiguration::class,
    static function (Application $app): void {
        ObservabilityRuntimeOverrides::bootstrap($app);
        RuntimeExtensionBootstrapper::bootstrap($app);
    },
);

return $app;
