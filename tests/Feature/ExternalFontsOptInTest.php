<?php

declare(strict_types=1);

use App\Enums\UserRole;
use App\Models\GeneralSetting;
use App\Models\School;
use App\Models\User;
use App\Services\StudentConfigurationService;
use App\Services\TenantContext;
use Filament\Facades\Filament;
use Filament\FontProviders\LocalFontProvider;
use Illuminate\Testing\TestResponse;

/**
 * Assert that rendered markup or stylesheet content contains no references
 * to external third-party font CDNs.
 */
function assertNoExternalFontUrls(string $content, string $context): void
{
    $lower = mb_strtolower($content);

    expect($lower)
        ->not->toContain('fonts.googleapis.com', "Unexpected fonts.googleapis.com reference in {$context}")
        ->not->toContain('fonts.gstatic.com', "Unexpected fonts.gstatic.com reference in {$context}")
        ->not->toContain('fonts.bunny.net', "Unexpected fonts.bunny.net reference in {$context}");
}

/**
 * Assert that baseline CSP remains untouched when SecurityHeaders runs.
 */
function assertBaselineCsp(TestResponse $response): void
{
    $response->assertHeader('Content-Security-Policy', "frame-ancestors 'self'; base-uri 'self'; object-src 'none'");
}

it('defaults google fonts config and environment templates to disabled', function (): void {
    $configSource = (string) file_get_contents(config_path('fonts.php'));

    expect(config('fonts.google_fonts.enabled'))->toBeFalse()
        ->and($configSource)->toMatch("/env\(\s*'GOOGLE_FONTS_ENABLED'\s*,\s*false\s*\)/");

    foreach (['.env.example', '.env.production.example'] as $template) {
        $contents = (string) file_get_contents(base_path($template));

        expect($contents)->toMatch('/^GOOGLE_FONTS_ENABLED=false$/m', "{$template} must default GOOGLE_FONTS_ENABLED to false.");
    }
});

it('contains no external font urls in source css or standalone blade layouts', function (): void {
    $appCss = (string) file_get_contents(resource_path('css/app.css'));

    assertNoExternalFontUrls($appCss, 'resources/css/app.css');

    expect($appCss)
        ->toContain('ui-sans-serif, system-ui')
        ->toContain('ui-serif, Georgia')
        ->toContain('ui-monospace, SFMono-Regular')
        ->not->toContain('"Antic"')
        ->not->toContain('"Playfair Display"');

    foreach ([
        'resources/views/components/layouts/app.blade.php',
        'resources/views/mcp/authorize.blade.php',
    ] as $layoutPath) {
        assertNoExternalFontUrls((string) file_get_contents(base_path($layoutPath)), $layoutPath);
    }
});

it('contains no external font urls in compiled vite css assets', function (): void {
    $manifestPath = public_path('build/manifest.json');

    expect($manifestPath)->toBeFile('Expected public/build/manifest.json to exist. Run npm run build first.');

    /** @var array<string, array{file?: string, css?: list<string>}> $manifest */
    $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
    $appCssEntry = $manifest['resources/css/app.css']['file'] ?? null;

    expect($appCssEntry)->toBeString()->not->toBe('');

    $cssFiles = glob(public_path('build/assets/*.css')) ?: [];

    expect($cssFiles)->not->toBeEmpty()
        ->and($cssFiles)->toContain(public_path("build/{$appCssEntry}"));

    foreach ($cssFiles as $cssFile) {
        assertNoExternalFontUrls((string) file_get_contents($cssFile), $cssFile);
    }
});

it('omits external font links on public inertia routes by default', function (string $route): void {
    if ($route === '/enrollment') {
        app(StudentConfigurationService::class)->update(StudentConfigurationService::defaults(legacy: true));
        $school = School::factory()->create(['name' => 'KoAkademy']);
        app(StudentConfigurationService::class)->update(StudentConfigurationService::defaults(legacy: true), $school->id);
        app(TenantContext::class)->setCurrentSchool($school);
    }

    $response = $this->get($route);

    $response->assertOk();
    assertBaselineCsp($response);

    $html = (string) $response->getContent();
    assertNoExternalFontUrls($html, $route);
    expect($html)->not->toContain('rel="preconnect" href="https://fonts.');
})->with([
    'login' => ['/login'],
    'signup' => ['/signup'],
    'enrollment' => ['/enrollment'],
    'enrollment status' => ['/enrollment/status'],
    'privacy policy' => ['/privacy-policy'],
    'terms of service' => ['/terms-of-service'],
]);

it('omits external font links on authenticated inertia routes by default', function (string $route, string $role, bool $useAdminPortalHost): void {
    $attributes = ['role' => $role];

    if ($role === UserRole::Professor->value) {
        $attributes['faculty_id_number'] = 'FAC-0001';
    }

    $user = User::factory()->create($attributes);

    $url = $useAdminPortalHost ? portalUrlForAdministrators($route) : $route;
    $response = $this->actingAs($user)->get($url);

    $response->assertOk();
    assertBaselineCsp($response);

    $html = (string) $response->getContent();
    assertNoExternalFontUrls($html, $route);
    expect($html)->not->toContain('rel="preconnect" href="https://fonts.');
})->with([
    'student dashboard' => ['/student/dashboard', UserRole::Student->value, false],
    'student help' => ['/student/help', UserRole::Student->value, false],
    'faculty dashboard' => ['/faculty/dashboard', UserRole::Professor->value, false],
    'admin dashboard' => ['/administrators/dashboard/overview', UserRole::Admin->value, true],
]);

it('omits external font links on filament panel routes by default', function (string $route, ?string $guard): void {
    if ($guard === 'web') {
        GeneralSetting::factory()->create();
        $user = User::factory()->create([
            'role' => UserRole::Admin->value,
        ]);
        $this->actingAs($user, 'web');
    }

    $response = $this->get($route);

    $response->assertOk();
    assertBaselineCsp($response);

    $html = (string) $response->getContent();
    assertNoExternalFontUrls($html, $route);
    expect($html)->not->toContain('rel="preconnect" href="https://fonts.');
})->with([
    'admin login' => ['/admin/login', null],
    'admin panel' => ['/admin', 'web'],
    'portal login' => ['/portal/login', null],
]);

it('keeps filament admin and portal panels on LocalFontProvider without external font html', function (string $panelId): void {
    // Note: authenticated GET /portal currently throws a pre-existing TypeError in
    // Rupadana\ApiService\Policies\TokenPolicy::viewAny(User $user) when given Account;
    // assert the panel's font providers and generated font HTML directly alongside /portal/login.
    $panel = Filament::getPanel($panelId);

    expect($panel->getFontProvider())->toBe(LocalFontProvider::class)
        ->and($panel->getMonoFontProvider())->toBe(LocalFontProvider::class)
        ->and($panel->getSerifFontProvider())->toBe(LocalFontProvider::class);

    $fontMarkup = $panel->getFontPreloadHtml()->toHtml()
        .$panel->getFontHtml()->toHtml()
        .$panel->getMonoFontHtml()->toHtml()
        .$panel->getSerifFontHtml()->toHtml();

    assertNoExternalFontUrls($fontMarkup, "Filament panel {$panelId} font markup");
})->with(['admin', 'portal']);

it('renders google fonts preconnect and stylesheet links when explicitly opted in', function (mixed $value): void {
    config(['fonts.google_fonts.enabled' => $value]);

    $publicResponse = $this->get('/login');
    $publicResponse->assertOk();
    assertBaselineCsp($publicResponse);

    $publicHtml = (string) $publicResponse->getContent();
    expect($publicHtml)
        ->toContain('<link rel="preconnect" href="https://fonts.googleapis.com">')
        ->toContain('<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>')
        ->toContain('https://fonts.googleapis.com/css2?')
        ->toContain('family=Inter:')
        ->toContain('family=JetBrains+Mono:')
        ->toContain('family=Sorts+Mill+Goudy')
        ->toContain('rel="stylesheet"');

    $student = User::factory()->create([
        'role' => UserRole::Student->value,
    ]);

    $authResponse = $this->actingAs($student)->get('/student/help');
    $authResponse->assertOk();
    expect((string) $authResponse->getContent())
        ->toContain('<link rel="preconnect" href="https://fonts.googleapis.com">')
        ->toContain('<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>')
        ->toContain('https://fonts.googleapis.com/css2?');
})->with([
    'bool true' => [true],
    'int 1' => [1],
    'string 1' => ['1'],
    'string true' => ['true'],
    'string yes' => ['yes'],
    'string on' => ['on'],
]);

it('fails closed when google fonts config is disabled or invalid', function (mixed $value): void {
    config(['fonts.google_fonts.enabled' => $value]);

    $response = $this->get('/login');
    $response->assertOk();

    $html = (string) $response->getContent();
    assertNoExternalFontUrls($html, 'login with disabled/invalid fonts.google_fonts.enabled');
    expect($html)->not->toContain('rel="preconnect" href="https://fonts.');
})->with([
    'bool false' => [false],
    'null' => [null],
    'int 0' => [0],
    'string 0' => ['0'],
    'empty string' => [''],
    'whitespace' => ['   '],
    'string false' => ['false'],
    'uppercase FALSE' => ['FALSE'],
    'string off' => ['off'],
    'string no' => ['no'],
    'invalid string' => ['invalid'],
    'array' => [['false']],
]);
