<?php

declare(strict_types=1);

use App\Support\Currency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\LaravelSettings\Exceptions\SettingAlreadyExists;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $existingGlobalCurrency = null;

        if (Schema::hasTable('general_settings') && Schema::hasColumn('general_settings', 'currency')) {
            $query = DB::table('general_settings');
            if (Schema::hasColumn('general_settings', 'deleted_at')) {
                $query->whereNull('deleted_at');
            }
            $rawGlobal = $query->orderBy('id')->value('currency');
            if (is_string($rawGlobal) && Currency::isSupported($rawGlobal)) {
                $existingGlobalCurrency = Currency::normalize($rawGlobal);
            }
        }

        if ($existingGlobalCurrency === null) {
            return;
        }

        if ($this->migrator->exists('site.currency')) {
            // Preserve an explicit non-default site currency if already configured;
            // only backfill when site.currency is unset or still at its default PHP.
            $this->migrator->update('site.currency', static function (mixed $currentSite) use ($existingGlobalCurrency): mixed {
                $normalizedSite = is_string($currentSite) && mb_trim($currentSite) !== ''
                    ? mb_strtoupper(mb_trim($currentSite))
                    : null;

                return ($normalizedSite === null || $normalizedSite === Currency::DEFAULT_CODE)
                    ? $existingGlobalCurrency
                    : $currentSite;
            });

            return;
        }

        try {
            $this->migrator->add('site.currency', $existingGlobalCurrency);
        } catch (SettingAlreadyExists) {
            // Already present from schema dump or earlier run.
        }
    }
};
