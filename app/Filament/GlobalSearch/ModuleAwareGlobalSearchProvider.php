<?php

declare(strict_types=1);

namespace App\Filament\GlobalSearch;

use App\Modules\ModuleAccessService;
use Filament\Facades\Filament;
use Filament\GlobalSearch\GlobalSearchResults;
use Filament\GlobalSearch\Providers\DefaultGlobalSearchProvider;
use Override;

/**
 * Excludes resources belonging to disabled modules from Filament global search
 * immediately at request time without requiring a worker restart.
 */
final class ModuleAwareGlobalSearchProvider extends DefaultGlobalSearchProvider
{
    #[Override]
    public function getResults(string $query): ?GlobalSearchResults
    {
        $builder = GlobalSearchResults::make();
        $access = app(ModuleAccessService::class);
        $resources = Filament::getResources();

        usort(
            $resources,
            static fn (string $firstResource, string $secondResource): int => ($firstResource::getGlobalSearchSort() ?? 0) <=> ($secondResource::getGlobalSearchSort() ?? 0),
        );

        foreach ($resources as $resource) {
            $owner = $access->owningClass($resource);
            if ($owner !== null && ! $access->isAvailable($owner->manifest->name)) {
                continue;
            }

            if (! $resource::canGloballySearch()) {
                continue;
            }

            $resourceResults = $resource::getGlobalSearchResults($query);

            if (! $resourceResults->count()) {
                continue;
            }

            $builder->category($resource::getPluralModelLabel(), $resourceResults);
        }

        return $builder;
    }
}
