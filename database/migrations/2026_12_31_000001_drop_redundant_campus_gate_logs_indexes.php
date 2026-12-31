<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Single-column indexes on `campus_gate_logs` that duplicate the leading
     * columns of `campus_gate_logs_school_id_scanned_at_index` and
     * `campus_gate_logs_student_id_scanned_at_index`.
     *
     * @var array<string, list<string>>
     */
    private const REDUNDANT_INDEXES = [
        'campus_gate_logs_school_id_index' => ['school_id'],
        'campus_gate_logs_student_id_index' => ['student_id'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('campus_gate_logs')) {
            return;
        }

        foreach (array_keys(self::REDUNDANT_INDEXES) as $index) {
            if (! Schema::hasIndex('campus_gate_logs', $index)) {
                continue;
            }

            Schema::table('campus_gate_logs', function (Blueprint $table) use ($index): void {
                $table->dropIndex($index);
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('campus_gate_logs')) {
            return;
        }

        foreach (self::REDUNDANT_INDEXES as $index => $columns) {
            if (Schema::hasIndex('campus_gate_logs', $index)) {
                continue;
            }

            Schema::table('campus_gate_logs', function (Blueprint $table) use ($index, $columns): void {
                $table->index($columns, $index);
            });
        }
    }
};
