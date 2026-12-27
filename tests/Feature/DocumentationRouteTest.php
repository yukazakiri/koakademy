<?php

declare(strict_types=1);

use App\Support\DocumentationCatalog;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;

it('uses the legacy introduction URL for the operator user guide', function () {
    $this->withoutMiddleware()
        ->get(portalUrlForAdministrators('/docs/v1/introduction'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('docs/index', false)
            ->where('slug', 'introduction')
            ->where('type', 'guide')
            ->where('page.title', 'Start using KoAkademy')
            ->where('page.content', fn (string $content): bool => str_contains($content, 'Find your workspace')
                && str_contains($content, 'enrollment blueprints')
                && ! str_contains($content, 'composer install'))
            ->where('page.tableOfContents.0.title', 'Find your workspace')
            ->where('navigation', fn (Collection $navigation): bool => $navigation->pluck('id')->all() === [
                'user-guide',
                'enrollment-policies',
                'features',
            ]),
        );
});

it('keeps setup and extension documentation in a separate developer area', function () {
    $this->withoutMiddleware()
        ->get(portalUrlForAdministrators('/docs/v1/developer-introduction'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('docs/index', false)
            ->where('slug', 'developer-introduction')
            ->where('type', 'developer')
            ->where('page.title', 'Get started with KoAkademy')
            ->where('page.content', fn (string $content): bool => str_contains($content, 'Start with a task'))
            ->where('navigation', fn (Collection $navigation): bool => $navigation->pluck('id')->all() === [
                'start-here',
                'system',
                'maintainers',
                'self-hosting',
                'development',
            ]),
        );
});

it('renders the legacy API documentation URL from the current API source', function () {
    $this->withoutMiddleware()
        ->get(portalUrlForAdministrators('/docs/v1/api-overview'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('docs/index', false)
            ->where('slug', 'api-overview')
            ->where('type', 'api')
            ->where('page.title', 'API Overview'),
        );
});

it('resolves every published navigation entry to the canonical source and area', function () {
    $catalog = new DocumentationCatalog;
    $links = $catalog->canonicalLinks();
    $expected = collect(['guide', 'developer', 'api'])->flatMap(
        fn (string $area) => collect($catalog->navigation($area))->flatMap(
            fn (array $section) => collect($section['children'])->map(function (array $entry) use ($catalog, $area) {
                $document = $catalog->resolve($entry['id']);
                expect($document)->not->toBeNull()
                    ->and($document['area'])->toBe($area)
                    ->and(File::exists($document['path']))->toBeTrue();

                return '/docs/v1/'.$entry['id'];
            }),
        ),
    );

    expect($expected->unique()->count())->toBe(count($links) - 1)
        ->and($expected->diff(array_values($links)))->toBeEmpty();
});

it('renders formerly unreachable developer, feature and API pages', function (string $slug, string $area) {
    $this->withoutMiddleware()
        ->get(portalUrlForAdministrators('/docs/v1/'.$slug))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('docs/index', false)
            ->where('slug', $slug)
            ->where('type', $area)
            ->where('canonicalLinks', fn (Collection $links): bool => $links->get('/koakademy/self-hosting/openship') === '/docs/v1/openship'),
        );
})->with([
    ['features', 'guide'],
    ['finance-cashiering', 'guide'],
    ['first-school', 'developer'],
    ['openship', 'developer'],
    ['backup-recovery', 'developer'],
    ['mcp-client-setup', 'api'],
]);

it('preserves legacy routes and rejects unknown documentation pages', function () {
    $this->withoutMiddleware()
        ->get(portalUrlForAdministrators('/docs/v1/docker'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('slug', 'deployment'));
    $this->get(portalUrlForAdministrators('/docs/v1/not-a-page'))->assertNotFound();
    $this->get(portalUrlForAdministrators('/api-docs'))->assertRedirect('/docs/v1/api-overview');
});

it('generates unique heading IDs while ignoring fenced examples', function () {
    $body = "## Auth & tokens\n~~~md\n## Not a heading\n~~~\n## Auth & tokens";
    expect(DocumentationCatalog::headings($body))->toBe([
        ['id' => 'auth--tokens', 'title' => 'Auth & tokens', 'level' => 2, 'line' => 0],
        ['id' => 'auth--tokens-1', 'title' => 'Auth & tokens', 'level' => 2, 'line' => 4],
    ]);
});
