<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('module_installations')) {
            return;
        }

        Schema::table('module_installations', function (Blueprint $table): void {
            if (! Schema::hasColumn('module_installations', 'installation_source')) {
                $table->string('installation_source', 32)->nullable()->after('installed_version');
            }

            if (! Schema::hasColumn('module_installations', 'previous_version')) {
                $table->string('previous_version', 64)->nullable()->after('installation_source');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('module_installations')) {
            return;
        }

        Schema::table('module_installations', function (Blueprint $table): void {
            $columns = array_values(array_filter(
                ['installation_source', 'previous_version'],
                static fn (string $column): bool => Schema::hasColumn('module_installations', $column),
            ));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
