<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('mcp_servers', 'read_only_tools')) {
            Schema::table('mcp_servers', function (Blueprint $table): void {
                $table->json('read_only_tools')->nullable()->after('enabled_tools');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('mcp_servers', 'read_only_tools')) {
            Schema::table('mcp_servers', function (Blueprint $table): void {
                $table->dropColumn('read_only_tools');
            });
        }
    }
};
