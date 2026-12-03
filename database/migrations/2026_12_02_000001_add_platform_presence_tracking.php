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
                if (! Schema::hasColumn('users', 'last_web_active_at')) {
                    $table->timestamp('last_web_active_at')->nullable()->index();
                }
                if (! Schema::hasColumn('users', 'last_mobile_active_at')) {
                    $table->timestamp('last_mobile_active_at')->nullable()->index();
                }
                if (! Schema::hasColumn('users', 'last_client_platform')) {
                    $table->string('last_client_platform', 24)->nullable();
                }
                if (! Schema::hasColumn('users', 'last_app_version')) {
                    $table->string('last_app_version', 32)->nullable();
                }
            });
        }

        if (! Schema::hasTable('user_platform_daily')) {
            Schema::create('user_platform_daily', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->date('activity_date')->index();
                $table->string('platform', 24)->index();
                $table->string('app_variant', 24)->default('web');
                $table->string('app_version', 32)->nullable();
                $table->unsignedInteger('hit_count')->default(1);
                $table->timestamp('last_seen_at')->nullable();
                $table->timestamps();

                $table->unique(['user_id', 'activity_date', 'platform'], 'upd_user_date_platform_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_platform_daily');

        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table): void {
                $cols = array_filter(
                    ['last_web_active_at', 'last_mobile_active_at', 'last_client_platform', 'last_app_version'],
                    static fn (string $c): bool => Schema::hasColumn('users', $c),
                );
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
