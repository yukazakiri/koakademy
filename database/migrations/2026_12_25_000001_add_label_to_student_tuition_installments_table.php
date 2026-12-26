<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('student_tuition_installments')) {
            return;
        }

        if (! Schema::hasColumn('student_tuition_installments', 'label')) {
            Schema::table('student_tuition_installments', function (Blueprint $table): void {
                $table->string('label', 64)->nullable()->after('term');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('student_tuition_installments') && Schema::hasColumn('student_tuition_installments', 'label')) {
            Schema::table('student_tuition_installments', function (Blueprint $table): void {
                $table->dropColumn('label');
            });
        }
    }
};
