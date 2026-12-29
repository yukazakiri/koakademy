<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mobile_device_tokens')) {
            return;
        }

        Schema::table('mobile_device_tokens', function (Blueprint $table): void {
            if (! Schema::hasColumn('mobile_device_tokens', 'grades_notifications_enabled')) {
                $table->boolean('grades_notifications_enabled')->default(true)->after('reminder_minutes_before');
            }
            if (! Schema::hasColumn('mobile_device_tokens', 'announcements_notifications_enabled')) {
                $table->boolean('announcements_notifications_enabled')->default(true)->after('grades_notifications_enabled');
            }
            if (! Schema::hasColumn('mobile_device_tokens', 'dues_notifications_enabled')) {
                $table->boolean('dues_notifications_enabled')->default(true)->after('announcements_notifications_enabled');
            }
            if (! Schema::hasColumn('mobile_device_tokens', 'lms_notifications_enabled')) {
                $table->boolean('lms_notifications_enabled')->default(true)->after('dues_notifications_enabled');
            }
            if (! Schema::hasColumn('mobile_device_tokens', 'quiet_hours_start')) {
                $table->string('quiet_hours_start', 5)->nullable()->after('lms_notifications_enabled');
            }
            if (! Schema::hasColumn('mobile_device_tokens', 'quiet_hours_end')) {
                $table->string('quiet_hours_end', 5)->nullable()->after('quiet_hours_start');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('mobile_device_tokens')) {
            return;
        }

        Schema::table('mobile_device_tokens', function (Blueprint $table): void {
            $columns = array_values(array_filter([
                'grades_notifications_enabled',
                'announcements_notifications_enabled',
                'dues_notifications_enabled',
                'lms_notifications_enabled',
                'quiet_hours_start',
                'quiet_hours_end',
            ], static fn (string $column): bool => Schema::hasColumn('mobile_device_tokens', $column)));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
