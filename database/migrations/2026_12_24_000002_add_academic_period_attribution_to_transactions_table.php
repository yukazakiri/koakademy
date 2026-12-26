<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('transactions')) {
            return;
        }

        Schema::table('transactions', function (Blueprint $table): void {
            if (! Schema::hasColumn('transactions', 'school_year')) {
                $table->string('school_year', 20)->nullable()->after('transaction_date');
            }
            if (! Schema::hasColumn('transactions', 'semester')) {
                $table->unsignedTinyInteger('semester')->nullable()->after('school_year');
            }
            if (! Schema::hasColumn('transactions', 'academic_period_source')) {
                $table->string('academic_period_source', 32)->nullable()->after('semester');
            }
            if (! Schema::hasColumn('transactions', 'period_reconciled_at')) {
                $table->timestamp('period_reconciled_at')->nullable()->after('academic_period_source');
            }
            if (! Schema::hasColumn('transactions', 'period_reconciled_by')) {
                $table->foreignId('period_reconciled_by')->nullable()->after('period_reconciled_at')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('transactions', 'period_reconciliation_note')) {
                $table->text('period_reconciliation_note')->nullable()->after('period_reconciled_by');
            }
        });

        Schema::table('transactions', function (Blueprint $table): void {
            $table->index(['school_year', 'semester'], 'transactions_school_year_semester_idx');
            $table->index(['academic_period_source'], 'transactions_academic_period_source_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('transactions')) {
            return;
        }

        Schema::table('transactions', function (Blueprint $table): void {
            $table->dropIndex('transactions_school_year_semester_idx');
            $table->dropIndex('transactions_academic_period_source_idx');

            if (Schema::hasColumn('transactions', 'period_reconciled_by')) {
                $table->dropConstrainedForeignId('period_reconciled_by');
            }

            $columns = array_values(array_filter([
                Schema::hasColumn('transactions', 'school_year') ? 'school_year' : null,
                Schema::hasColumn('transactions', 'semester') ? 'semester' : null,
                Schema::hasColumn('transactions', 'academic_period_source') ? 'academic_period_source' : null,
                Schema::hasColumn('transactions', 'period_reconciled_at') ? 'period_reconciled_at' : null,
                Schema::hasColumn('transactions', 'period_reconciliation_note') ? 'period_reconciliation_note' : null,
            ]));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
