<?php

declare(strict_types=1);

use App\Enums\Gender;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('students') || ! Schema::hasColumn('students', 'gender')) {
            return;
        }

        DB::table('students')
            ->select(['id', 'gender'])
            ->whereNotNull('gender')
            ->orderBy('id')
            ->chunkById(500, function ($students): void {
                foreach ($students as $student) {
                    $normalized = Gender::tryFromInput($student->gender);

                    if ($normalized === null || $normalized->value === $student->gender) {
                        continue;
                    }

                    DB::table('students')
                        ->where('id', $student->id)
                        ->where('gender', $student->gender)
                        ->update(['gender' => $normalized->value]);
                }
            });
    }

    public function down(): void
    {
        // Intentional no-op: normalizing legacy casing/aliases to canonical Gender values is irreversible.
    }
};
