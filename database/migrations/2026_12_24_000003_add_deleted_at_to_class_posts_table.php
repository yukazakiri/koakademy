<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('class_posts') && ! Schema::hasColumn('class_posts', 'deleted_at')) {
            Schema::table('class_posts', function (Blueprint $table): void {
                $table->softDeletes();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('class_posts') && Schema::hasColumn('class_posts', 'deleted_at')) {
            Schema::table('class_posts', function (Blueprint $table): void {
                $table->dropSoftDeletes();
            });
        }
    }
};
