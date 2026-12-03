<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('push_notification_templates', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('school_id')->nullable()->index();
            $table->string('slug', 120)->index();
            $table->string('name', 120);
            $table->string('category', 40)->default('announcement')->index();
            $table->string('title', 200);
            $table->text('body');
            $table->string('default_audience', 32)->default('all');
            $table->string('channel', 48)->default('ko_announcements');
            $table->boolean('is_urgent')->default(false);
            $table->boolean('is_system')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('push_notification_campaigns', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('school_id')->nullable()->index();
            $table->foreignId('template_id')->nullable()->constrained('push_notification_templates')->nullOnDelete();
            $table->string('category', 40)->default('announcement')->index();
            $table->string('title', 200);
            $table->text('body');
            $table->string('audience', 32)->default('all')->index();
            $table->string('channel', 48)->default('ko_announcements');
            $table->boolean('is_urgent')->default(false);
            $table->boolean('publish_announcement')->default(true);
            $table->unsignedBigInteger('announcement_id')->nullable()->index();
            $table->unsignedInteger('target_users_count')->default(0);
            $table->unsignedInteger('in_app_sent_count')->default(0);
            $table->unsignedInteger('push_devices_targeted')->default(0);
            $table->unsignedInteger('push_sent_count')->default(0);
            $table->unsignedInteger('push_failed_count')->default(0);
            $table->string('status', 32)->default('sent')->index();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sent_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_notification_campaigns');
        Schema::dropIfExists('push_notification_templates');
    }
};
