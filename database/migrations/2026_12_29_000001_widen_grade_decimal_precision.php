<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var list<array{0: string, 1: string, 2: string}>
     */
    private const array CONSTRAINTS = [
        ['class_enrollments', 'class_enrollments_prelim_grade_check', 'prelim_grade'],
        ['class_enrollments', 'class_enrollments_midterm_grade_check', 'midterm_grade'],
        ['class_enrollments', 'class_enrollments_finals_grade_check', 'finals_grade'],
        ['class_enrollments', 'class_enrollments_total_average_check', 'total_average'],
        ['subject_enrollments', 'subject_enrollments_grade_check', 'grade'],
    ];

    public function up(): void
    {
        $driver = DB::getDriverName();

        $this->dropCheckConstraints($driver);

        Schema::table('class_enrollments', function (Blueprint $table): void {
            $table->decimal('prelim_grade', 10, 4)->nullable()->change();
            $table->decimal('midterm_grade', 10, 4)->nullable()->change();
            $table->decimal('finals_grade', 10, 4)->nullable()->change();
            $table->decimal('total_average', 10, 4)->nullable()->change();
        });

        Schema::table('subject_enrollments', function (Blueprint $table): void {
            $table->decimal('grade', 10, 4)->nullable()->change();
        });

        $this->addCheckConstraints($driver);
    }

    public function down(): void
    {
        $driver = DB::getDriverName();

        $this->dropCheckConstraints($driver);

        Schema::table('class_enrollments', function (Blueprint $table): void {
            $table->decimal('prelim_grade', 5, 2)->nullable()->change();
            $table->decimal('midterm_grade', 5, 2)->nullable()->change();
            $table->decimal('finals_grade', 5, 2)->nullable()->change();
            $table->decimal('total_average', 5, 2)->nullable()->change();
        });

        Schema::table('subject_enrollments', function (Blueprint $table): void {
            $table->decimal('grade', 5, 2)->nullable()->change();
        });

        $this->addCheckConstraints($driver);
    }

    private function dropCheckConstraints(string $driver): void
    {
        if ($driver === 'pgsql') {
            foreach (self::CONSTRAINTS as [$table, $name]) {
                DB::statement("ALTER TABLE {$table} DROP CONSTRAINT IF EXISTS {$name}");
            }
        } elseif (in_array($driver, ['mysql', 'mariadb'], true)) {
            $dropKeyword = $driver === 'mariadb' ? 'CONSTRAINT' : 'CHECK';
            foreach (self::CONSTRAINTS as [$table, $name]) {
                try {
                    DB::statement("ALTER TABLE {$table} DROP {$dropKeyword} {$name}");
                } catch (Throwable) {
                    // Constraint may not exist on older installations.
                }
            }
        }
    }

    private function addCheckConstraints(string $driver): void
    {
        if ($driver === 'pgsql' || in_array($driver, ['mysql', 'mariadb'], true)) {
            foreach (self::CONSTRAINTS as [$table, $name, $column]) {
                DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$column} IS NULL OR ({$column} BETWEEN 0 AND 200))");
            }
        }
    }
};
