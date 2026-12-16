<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mcp_audit_logs')) {
            Schema::create('mcp_audit_logs', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('school_id')->nullable()->index();
                $table->unsignedBigInteger('user_id')->nullable()->index();
                $table->string('user_role', 64)->nullable();
                $table->string('auth_guard', 32)->nullable();
                $table->string('token_or_client_id', 128)->nullable();
                $table->string('rpc_method', 128)->nullable()->index();
                $table->string('tool_name', 128)->nullable()->index();
                $table->json('arguments_redacted')->nullable();
                $table->string('status', 32)->default('ok')->index();
                $table->unsignedSmallInteger('http_status')->default(200);
                $table->unsignedInteger('duration_ms')->default(0);
                $table->string('ip_address', 64)->nullable();
                $table->timestamp('created_at')->useCurrent()->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_audit_logs');
    }
};
