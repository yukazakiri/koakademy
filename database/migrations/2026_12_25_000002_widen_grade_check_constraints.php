<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::getDriverName();
        $constraints = [
            ['class_enrollments', 'class_enrollments_prelim_grade_check', 'prelim_grade'],
            ['class_enrollments', 'class_enrollments_midterm_grade_check', 'midterm_grade'],
            ['class_enrollments', 'class_enrollments_finals_grade_check', 'finals_grade'],
            ['class_enrollments', 'class_enrollments_total_average_check', 'total_average'],
            ['subject_enrollments', 'subject_enrollments_grade_check', 'grade'],
        ];

        if ($driver === 'pgsql') {
            foreach ($constraints as [$table, $name, $column]) {
                DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$name}");
                DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$column} IS NULL OR ({$column} BETWEEN 0 AND 200))");
            }
        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
            $dropKeyword = $driver === 'mariadb' ? 'CONSTRAINT' : 'CHECK';
            foreach ($constraints as [$table, $name, $column]) {
                try {
                    DB::statement("ALTER TABLE {$table} DROP {$dropKeyword} {$name}");
                } catch (Throwable) {
                    // Constraint may not exist on older installations.
                }
                DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$column} IS NULL OR ({$column} BETWEEN 0 AND 200))");
            }
        }
    }

    public function down(): void
    {
        $driver = DB::getDriverName();
        $constraints = [
            ['class_enrollments', 'class_enrollments_prelim_grade_check', 'prelim_grade'],
            ['class_enrollments', 'class_enrollments_midterm_grade_check', 'midterm_grade'],
            ['class_enrollments', 'class_enrollments_finals_grade_check', 'finals_grade'],
            ['class_enrollments', 'class_enrollments_total_average_check', 'total_average'],
            ['subject_enrollments', 'subject_enrollments_grade_check', 'grade'],
        ];

        if ($driver === 'pgsql') {
            foreach ($constraints as [$table, $name, $column]) {
                DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$name}");
                DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$column} IS NULL OR ({$column} BETWEEN 0 AND 100))");
            }
        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
            $dropKeyword = $driver === 'mariadb' ? 'CONSTRAINT' : 'CHECK';
            foreach ($constraints as [$table, $name, $column]) {
                try {
                    DB::statement("ALTER TABLE {$table} DROP {$dropKeyword} {$name}");
                } catch (Throwable) {
                    // Ignore missing constraint during rollback.
                }
                DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$column} IS NULL OR ({$column} BETWEEN 0 AND 100))");
            }
        }
    }
};
