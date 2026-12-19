<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mcp_audit_logs') && ! Schema::hasColumn('mcp_audit_logs', 'module_name')) {
            Schema::table('mcp_audit_logs', function (Blueprint $table): void {
                $table->string('module_name', 100)->nullable()->index()->after('tool_name');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('mcp_audit_logs') && Schema::hasColumn('mcp_audit_logs', 'module_name')) {
            Schema::table('mcp_audit_logs', function (Blueprint $table): void {
                $table->dropIndex(['module_name']);
                $table->dropColumn('module_name');
            });
        }
    }
};
