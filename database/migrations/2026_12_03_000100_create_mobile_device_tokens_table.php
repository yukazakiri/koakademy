<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mobile_device_tokens')) {
            return;
        }

        Schema::create('mobile_device_tokens', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedBigInteger('school_id')->nullable()->index();
            $table->string('token_hash', 64)->unique();
            $table->text('token');
            $table->string('platform', 24)->default('android');
            $table->string('app_id', 160)->nullable();
            $table->string('device_name', 120)->nullable();
            $table->string('timezone', 64)->nullable();
            $table->boolean('class_reminders_enabled')->default(true);
            $table->unsignedSmallInteger('reminder_minutes_before')->default(15);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'platform']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_device_tokens');
    }
};
