<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table): void {
                if (! Schema::hasColumn('users', 'last_desktop_active_at')) {
                    $table->timestamp('last_desktop_active_at')->nullable()->index();
                }
                if (! Schema::hasColumn('users', 'last_desktop_version')) {
                    $table->string('last_desktop_version', 32)->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table): void {
                $cols = array_filter(
                    ['last_desktop_active_at', 'last_desktop_version'],
                    static fn (string $c): bool => Schema::hasColumn('users', $c),
                );
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
