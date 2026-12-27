<?php

declare(strict_types=1);

use App\Http\Controllers\EnrollmentPolicyContextController;
use App\Http\Controllers\EnrollmentRegistrationController;
use App\Settings\SiteSettings;
use App\Support\DocumentationCatalog;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Inertia\Inertia;

Route::get('/enrollment', [EnrollmentRegistrationController::class, 'create'])
    ->name('enrollment.create');

Route::get('/enrollment/status', [EnrollmentRegistrationController::class, 'statusPage'])
    ->name('enrollment.status');

Route::post('/enrollment/status', [EnrollmentRegistrationController::class, 'checkStatus'])
    ->middleware('throttle:public-enrollment-lookup')
    ->name('enrollment.status.check');

Route::post('/enrollment', [EnrollmentRegistrationController::class, 'store'])
    ->middleware('throttle:public-enrollment-submit')
    ->name('enrollment.store');

Route::post('/enrollment/identity-proof/request', [EnrollmentRegistrationController::class, 'requestIdentityProof'])
    ->middleware('throttle:public-enrollment-otp-request')
    ->name('enrollment.identity-proof.request');

Route::post('/enrollment/lookup', [EnrollmentRegistrationController::class, 'lookup'])
    ->middleware('throttle:public-enrollment-lookup')
    ->name('enrollment.lookup');

Route::post('/enrollment/subjects', [EnrollmentRegistrationController::class, 'subjectsFor'])
    ->middleware('throttle:public-enrollment-lookup')
    ->name('enrollment.subjects');

Route::get('/enrollment/policy-context', EnrollmentPolicyContextController::class)
    ->middleware('throttle:60,1')
    ->name('enrollment.policy-context.show');

Route::post('/enrollment/continuing', [EnrollmentRegistrationController::class, 'storeContinuing'])
    ->middleware('throttle:public-enrollment-submit')
    ->name('enrollment.continuing.store');

Route::get('/api-docs', fn () => redirect('/docs/v1/api-overview'))->name('api-docs');

Route::get('/docs', fn () => redirect('/docs/v1'))->name('docs');

Route::get('/docs/v1/{slug?}', function (?string $slug = null) {
    if (! $slug) {
        return redirect('/docs/v1/introduction');
    }

    $legacyGuideDirectory = base_path('docs/guide');
    $legacyApiDirectory = base_path('docs/api');
    $currentDocumentationDirectory = base_path('docs/src/content/docs');
    $usesLegacyDocumentation = ! File::exists(base_path('docs/navigation.json'))
        && File::isDirectory($legacyGuideDirectory) && File::isDirectory($legacyApiDirectory);
    $guideDirectory = $usesLegacyDocumentation ? $legacyGuideDirectory : $currentDocumentationDirectory;
    $apiDirectory = $usesLegacyDocumentation ? $legacyApiDirectory : "{$currentDocumentationDirectory}/api";

    abort_unless(File::isDirectory($guideDirectory) && File::isDirectory($apiDirectory), 404);

    $catalog = null;
    $path = null;

    if (! $usesLegacyDocumentation) {
        $catalog = new DocumentationCatalog;
        $document = $catalog->resolve($slug);
        abort_unless($document !== null || $slug === 'index', 404);
        $path = $document['path'] ?? null;
        $type = $document['area'] ?? 'guide';
        $slug = $document['id'] ?? $slug;
    } else {
        $type = Str::startsWith($slug, 'api-') || File::exists("{$apiDirectory}/{$slug}.mdx") ? 'api' : 'guide';
        if ($type === 'api') {
            foreach (['mdx', 'md'] as $extension) {
                if (File::exists("{$apiDirectory}/{$slug}.{$extension}")) {
                    $path = "{$apiDirectory}/{$slug}.{$extension}";
                    break;
                }
            }
        } else {
            foreach (File::allFiles($guideDirectory) as $file) {
                if ($file->getFilenameWithoutExtension() === $slug) {
                    $path = $file->getPathname();
                    break;
                }
            }
        }
    }

    if (! $path || ! File::exists($path)) {
        if ($slug === 'index') {
            return redirect('/docs/v1/introduction');
        }
        abort(404);
    }

    $rawContent = str_replace(["\r\n", "\r"], "\n", File::get($path));
    $frontmatter = [];
    $body = $rawContent;
    $tableOfContents = [];

    if (preg_match('/^---\n(.*?)\n---\n(.*)/s', $rawContent, $matches)) {
        $body = $matches[2];
        foreach (explode("\n", $matches[1]) as $line) {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $key = mb_trim($parts[0]);
                $value = mb_trim($parts[1]);
                $frontmatter[$key] = $value;
            }
        }
    }

    if (! $usesLegacyDocumentation) {
        $body = preg_replace('/^import\s+.+@astrojs\/starlight\/components[\'\"];\s*$/m', '', $body) ?? $body;
        $body = preg_replace('/^[\t ]*<Card\s+[^>]*title=[\'\"]([^\'\"]+)[\'\"][^>]*>/im', '### $1', $body) ?? $body;
        $body = preg_replace('/^[\t ]*<TabItem\s+[^>]*label=[\'\"]([^\'\"]+)[\'\"][^>]*>/im', '### $1', $body) ?? $body;
        $body = preg_replace('/<\/?(?:Card|CardGrid|Steps|Tabs|TabItem)(?:\s[^>]*)?>/i', '', $body) ?? $body;
        $body = preg_replace_callback(
            '/^:::(note|tip|caution|danger)(?:\[([^\]]+)\])?\s*\R(.*?)^:::\s*$/ms',
            static function (array $matches): string {
                $title = $matches[2] ?? Str::title($matches[1]);

                return "### {$title}\n\n".mb_trim($matches[3]);
            },
            $body,
        ) ?? $body;
        $body = preg_replace('/!\[([^\]]+)]\(([^)]+)\)/', '[$1]($2)', $body) ?? $body;
    }

    if ($usesLegacyDocumentation) {
        preg_match_all('/<!--\s*title-nav:\s*(.+?)\s*-->/', $body, $tocMatches);
        foreach ($tocMatches[1] ?? [] as $title) {
            $tableOfContents[] = [
                'id' => Str::slug(mb_trim($title)),
                'title' => mb_trim($title),
                'level' => 2,
            ];
        }
    } else {
        $tableOfContents = DocumentationCatalog::headings($body);
    }

    $navigation = [];

    if ($catalog !== null) {
        $navigation = $catalog->navigation($type);
    } elseif ($type !== 'api') {
        $documentationSections = collect(File::directories($guideDirectory))
            ->mapWithKeys(fn (string $directory): array => [basename($directory) => Str::title(str_replace('-', ' ', basename($directory)))])
            ->all();

        foreach ($documentationSections as $directoryName => $title) {
            $dir = "{$guideDirectory}/{$directoryName}";
            if (! File::isDirectory($dir)) {
                continue;
            }

            $files = File::files($dir);

            $children = [];

            foreach ($files as $file) {
                $fileContent = File::get($file->getPathname());
                $fileTitle = null;
                if (preg_match('/^title:\s*(.*)$/m', $fileContent, $m)) {
                    $fileTitle = mb_trim($m[1]);
                }

                $relativePath = Str::of($file->getPathname())
                    ->after($guideDirectory.DIRECTORY_SEPARATOR)
                    ->beforeLast('.')
                    ->replace(DIRECTORY_SEPARATOR, '/')
                    ->toString();
                $navigationSlug = match ($relativePath) {
                    'user-guide/introduction' => 'introduction',
                    'start-here/introduction' => 'developer-introduction',
                    default => $file->getFilenameWithoutExtension(),
                };

                $children[] = [
                    'id' => $navigationSlug,
                    'title' => $fileTitle ?? Str::title(str_replace('-', ' ', $file->getFilenameWithoutExtension())),
                    'type' => 'page',
                ];
            }

            if (! empty($children)) {
                $navigation[] = [
                    'id' => $directoryName,
                    'title' => $title,
                    'type' => 'category',
                    'children' => $children,
                ];
            }
        }
    } else {
        $files = File::files($apiDirectory);
        $children = [];
        foreach ($files as $file) {
            $fileContent = File::get($file->getPathname());
            $fileTitle = null;
            // Try title-nav first (for navigation), fallback to title
            if (preg_match('/^title-nav:\s*(.*)$/m', $fileContent, $m)) {
                $fileTitle = mb_trim($m[1]);
            } elseif (preg_match('/^title:\s*(.*)$/m', $fileContent, $m)) {
                $fileTitle = mb_trim($m[1]);
            }

            $children[] = [
                'id' => $file->getFilenameWithoutExtension(),
                'title' => $fileTitle ?? Str::title(str_replace('-', ' ', $file->getFilenameWithoutExtension())),
                'type' => 'page',
            ];
        }

        $navigation[] = [
            'id' => 'api-reference',
            'title' => 'API Reference',
            'type' => 'category',
            'children' => $children,
        ];
    }

    // SEO Configuration
    $siteSettings = app(SiteSettings::class);
    $pageTitle = $frontmatter['title'] ?? 'Documentation';
    $pageDescription = $frontmatter['description'] ?? '';
    $appName = $siteSettings->getAppName();
    $fullTitle = "{$pageTitle} - {$appName} Documentation";
    $currentUrl = URL::current();

    // Use site's OG image or a default one
    $ogImageUrl = $siteSettings->og_image
        ? Storage::url($siteSettings->og_image)
        : URL::to('/images/og-default.png');

    // SEO Meta Data
    $seo = [
        'title' => $fullTitle,
        'description' => $pageDescription ?: "Complete documentation for {$appName}. Learn how to integrate with our API and build amazing applications.",
        'keywords' => $frontmatter['keywords'] ?? 'API, Documentation, Developer, Integration, '.$appName,
        'canonical' => $currentUrl,
        'og' => [
            'title' => $fullTitle,
            'description' => $pageDescription ?: "Complete documentation for {$appName}",
            'type' => 'article',
            'url' => $currentUrl,
            'image' => $ogImageUrl,
            'site_name' => $appName,
            'locale' => str_replace('_', '-', config('app.locale', 'en')),
        ],
        'twitter' => [
            'card' => 'summary_large_image',
            'title' => $fullTitle,
            'description' => $pageDescription ?: "Complete documentation for {$appName}",
            'image' => $ogImageUrl,
        ],
        'structured_data' => [
            '@context' => 'https://schema.org',
            '@type' => 'TechArticle',
            'headline' => $pageTitle,
            'description' => $pageDescription,
            'url' => $currentUrl,
            'author' => [
                '@type' => 'Organization',
                'name' => $appName,
            ],
            'publisher' => [
                '@type' => 'Organization',
                'name' => $appName,
            ],
            'mainEntityOfPage' => [
                '@type' => 'WebPage',
                '@id' => $currentUrl,
            ],
        ],
    ];

    // Share page-specific data for Blade template SEO
    Inertia::share([
        'page_title' => $fullTitle,
        'page_description' => $pageDescription ?: "Complete documentation for {$appName}. Learn how to integrate with our API and build amazing applications.",
        'page_og_image' => $ogImageUrl,
    ]);

    return Inertia::render('docs/index', [
        'slug' => $slug,
        'type' => $type,
        'page' => [
            'title' => $pageTitle,
            'description' => $pageDescription,
            'content' => $body,
            'tableOfContents' => $tableOfContents,
        ],
        'navigation' => $navigation,
        'canonicalLinks' => $catalog?->canonicalLinks() ?? [],
        'seo' => $seo,
    ]);
})->name('docs.v1.slug');
