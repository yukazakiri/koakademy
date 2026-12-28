<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\File;
use LogicException;

final class DocumentationCatalog
{
    private const SECTIONS = [
        'guide' => [
            'user-guide' => 'Using KoAkademy',
            'enrollment-policies' => 'Enrollment Blueprints',
            'features' => 'School operations',
        ],
        'developer' => [
            'start-here' => 'Getting started',
            'system' => 'System internals',
            'maintainers' => 'Maintainers',
            'self-hosting' => 'Self-hosting',
            'development' => 'Development and extensions',
        ],
        'api' => [
            'api' => 'API Reference',
        ],
    ];

    private array $pages = [];

    public function __construct()
    {
        $navigation = json_decode(File::get(base_path('docs/navigation.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->collectPages($navigation);
    }

    public static function headings(string $body): array
    {
        $headings = [];
        $used = [];
        $fence = null;
        foreach (explode("\n", $body) as $lineNumber => $line) {
            if (preg_match('/^ {0,3}(\x60{3,}|~{3,})(.*)$/', $line, $marker)) {
                if ($fence === null) {
                    $fence = $marker[1];
                } elseif ($marker[1][0] === $fence[0] && mb_strlen($marker[1]) >= mb_strlen($fence) && mb_trim($marker[2]) === '') {
                    $fence = null;
                }

                continue;
            }
            if ($fence !== null || ! preg_match('/^(#{2,3})\s+(.+)$/', $line, $heading)) {
                continue;
            }

            $title = mb_trim($heading[2]);
            $plainTitle = preg_replace('/[^\p{L}\p{N}\p{M}_\-\s]/u', '', mb_strtolower($title)) ?? '';
            $base = str_replace(' ', '-', $plainTitle);
            $id = $base;
            for ($suffix = 1; isset($used[$id]); $suffix++) {
                $id = "{$base}-{$suffix}";
            }
            $used[$id] = true;
            $headings[] = [
                'id' => $id,
                'title' => $title,
                'level' => mb_strlen($heading[1]),
                'line' => $lineNumber,
            ];
        }

        return $headings;
    }

    public function resolve(string $slug): ?array
    {
        return $this->pages[$slug === 'docker' ? 'deployment' : $slug] ?? null;
    }

    public function navigation(string $area): array
    {
        $navigation = [];
        foreach (self::SECTIONS[$area] as $section => $title) {
            $children = [];
            foreach ($this->pages as $page) {
                if ($page['section'] === $section) {
                    $children[] = [
                        'id' => $page['id'],
                        'title' => $page['title'],
                        'type' => 'page',
                    ];
                }
            }
            if ($children !== []) {
                $navigation[] = [
                    'id' => $section === 'api' ? 'api-reference' : $section,
                    'title' => $title,
                    'type' => 'category',
                    'children' => $children,
                ];
            }
        }

        return $navigation;
    }

    public function canonicalLinks(): array
    {
        $links = ['/koakademy' => '/docs/v1/developer-introduction'];
        foreach ($this->pages as $page) {
            $links['/koakademy/'.$page['canonical']] = '/docs/v1/'.$page['id'];
        }

        return $links;
    }

    private function collectPages(array $items): void
    {
        foreach ($items as $item) {
            if (isset($item['items'])) {
                $this->collectPages($item['items']);

                continue;
            }

            $canonical = $item['slug'];
            $section = explode('/', $canonical)[0];
            $area = match ($section) {
                'api' => 'api',
                'user-guide', 'enrollment-policies', 'features' => 'guide',
                default => 'developer',
            };
            $slug = match ($canonical) {
                'start-here/introduction' => 'developer-introduction',
                'features' => 'features',
                default => basename($canonical),
            };
            $path = base_path('docs/src/content/docs/'.($canonical === 'features' ? 'features/index' : $canonical).'.mdx');
            if (isset($this->pages[$slug])) {
                throw new LogicException("Duplicate built-in documentation slug: {$slug}");
            }

            $this->pages[$slug] = [
                'id' => $slug,
                'canonical' => $canonical,
                'title' => $item['label'],
                'path' => $path,
                'area' => $area,
                'section' => $section,
            ];
        }
    }
}
