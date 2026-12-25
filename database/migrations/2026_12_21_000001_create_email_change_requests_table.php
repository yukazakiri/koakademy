<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_change_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('current_email');
            $table->string('new_email');
            $table->char('confirm_token_hash', 64)->unique();
            $table->char('cancel_token_hash', 64)->unique();
            $table->unsignedInteger('session_version')->default(0);
            $table->string('requested_ip', 45)->nullable();
            $table->string('requested_user_agent', 512)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'confirmed_at', 'cancelled_at', 'expires_at'], 'email_change_requests_user_active_idx');
            $table->index('new_email', 'email_change_requests_new_email_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_change_requests');
    }
};
