<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('library_book_holds') || ! Schema::hasIndex('library_book_holds', 'library_book_holds_status_index')) {
            return;
        }

        Schema::table('library_book_holds', function (Blueprint $table): void {
            $table->dropIndex('library_book_holds_status_index');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('library_book_holds') || Schema::hasIndex('library_book_holds', 'library_book_holds_status_index')) {
            return;
        }

        Schema::table('library_book_holds', function (Blueprint $table): void {
            $table->index(['status'], 'library_book_holds_status_index');
        });
    }
};
