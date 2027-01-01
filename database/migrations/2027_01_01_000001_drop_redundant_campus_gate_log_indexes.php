<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('campus_gate_logs')) {
            return;
        }

        foreach (['school_id', 'student_id'] as $column) {
            $name = 'campus_gate_logs_'.$column.'_index';

            // The wider index still serves lookups on the leading column.
            // Preserve the standalone index if an older/custom schema lacks the wider index.
            if (! Schema::hasIndex('campus_gate_logs', $name)
                || ! Schema::hasIndex('campus_gate_logs', [$column, 'scanned_at'])) {
                continue;
            }

            Schema::table('campus_gate_logs', function (Blueprint $table) use ($name): void {
                $table->dropIndex($name);
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('campus_gate_logs')) {
            return;
        }

        foreach (['school_id', 'student_id'] as $column) {
            $name = 'campus_gate_logs_'.$column.'_index';

            if (! Schema::hasColumn('campus_gate_logs', $column)
                || Schema::hasIndex('campus_gate_logs', $name)
                || ! Schema::hasIndex('campus_gate_logs', [$column, 'scanned_at'])) {
                continue;
            }

            Schema::table('campus_gate_logs', function (Blueprint $table) use ($column, $name): void {
                $table->index($column, $name);
            });
        }
    }
};
