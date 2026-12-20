<?php

declare(strict_types=1);

namespace App\Modules\Runtime;

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Bootstraps active runtime-installed extensions immediately after
 * LoadConfiguration and before RegisterProviders so:
 *  1. Runtime PSR-4 autoloading is prepended ahead of Composer's classmap.
 *  2. nwidart/laravel-modules discovers active runtime extensions last so
 *     runtime updates supersede bundled vendor/ copies cleanly.
 */
final class RuntimeExtensionBootstrapper
{
    public static function bootstrap(Application $app): void
    {
        if (! self::isEnabled($app)) {
            return;
        }

        try {
            $store = $app->bound(RuntimeExtensionStore::class)
                ? $app->make(RuntimeExtensionStore::class)
                : new RuntimeExtensionStore;

            $app->instance(RuntimeExtensionStore::class, $store);

            $autoloader = $app->bound(RuntimeExtensionAutoloader::class)
                ? $app->make(RuntimeExtensionAutoloader::class)
                : new RuntimeExtensionAutoloader;

            $app->instance(RuntimeExtensionAutoloader::class, $autoloader);

            $activeDirectories = $store->activeDirectories();
            if ($activeDirectories === []) {
                return;
            }

            $autoloader->syncDirectories($activeDirectories);
            self::registerNwidartScanPath($app, $store->activeRoot());
        } catch (Throwable $exception) {
            Log::warning('Failed to bootstrap runtime extensions; continuing with bundled modules only.', [
                'message' => $exception->getMessage(),
            ]);
        }
    }

    public static function isEnabled(Application $app): bool
    {
        $config = $app['config'];

        return (bool) $config->get('modules-marketplace.enabled', false)
            && (bool) $config->get('modules-marketplace.runtime_install.enabled', true);
    }

    public static function registerNwidartScanPath(Application $app, string $activeRoot): void
    {
        $config = $app['config'];
        $scanPaths = $config->get('modules.scan.paths', []);

        if (! is_array($scanPaths)) {
            $scanPaths = [];
        }

        $normalizedRoot = mb_rtrim($activeRoot, '\\/');

        foreach ($scanPaths as $existing) {
            if (is_string($existing) && mb_rtrim($existing, '\\/') === $normalizedRoot) {
                return;
            }
        }

        $scanPaths[] = $normalizedRoot;
        $config->set('modules.scan.paths', $scanPaths);
    }
}
