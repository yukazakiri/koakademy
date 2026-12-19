<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Makes the enrollment waitlist queue FIFO-safe under concurrent writes.
 *
 * Queue scope is (subject, school year, semester). Within a scope:
 * - only one entry may be waiting for a given subject enrollment;
 * - no two waiting entries may share a position;
 * - positions never decrease, so historical positions stay readable.
 *
 * Partial unique indexes enforce the first two rules on PostgreSQL and SQLite,
 * the only database drivers KoAkademy supports for production and local use.
 * Other drivers still get the application-level transaction and subject-row
 * lock, but cannot express partial unique indexes in this migration.
 */
return new class extends Migration
{
    private const string WAITING_ENROLLMENT_INDEX = 'waitlists_waiting_subject_enrollment_unique';

    private const string WAITING_POSITION_INDEX = 'waitlists_waiting_scope_position_unique';

    public function up(): void
    {
        if (! Schema::hasTable('enrollment_class_waitlists')) {
            return;
        }

        if (! Schema::hasColumn('enrollment_class_waitlists', 'fifo_override_reason')) {
            Schema::table('enrollment_class_waitlists', function (Blueprint $table): void {
                $table->text('fifo_override_reason')->nullable()->after('notes');
                $table->unsignedBigInteger('fifo_overridden_by')->nullable()->after('fifo_override_reason');
                $table->timestamp('fifo_overridden_at')->nullable()->after('fifo_overridden_by');
            });
        }

        $this->normalizeWaitingQueue();

        if (! Schema::hasIndex('enrollment_class_waitlists', 'waitlists_scope_position_idx')) {
            Schema::table('enrollment_class_waitlists', function (Blueprint $table): void {
                $table->index(
                    ['subject_id', 'school_year', 'semester', 'position'],
                    'waitlists_scope_position_idx',
                );
            });
        }

        $this->createPartialUniqueIndexes();
    }

    public function down(): void
    {
        if (! Schema::hasTable('enrollment_class_waitlists')) {
            return;
        }

        $this->dropWaitingIndexes();

        if (Schema::hasIndex('enrollment_class_waitlists', 'waitlists_scope_position_idx')) {
            Schema::table('enrollment_class_waitlists', function (Blueprint $table): void {
                $table->dropIndex('waitlists_scope_position_idx');
            });
        }

        if (Schema::hasColumn('enrollment_class_waitlists', 'fifo_override_reason')) {
            Schema::table('enrollment_class_waitlists', function (Blueprint $table): void {
                $table->dropColumn([
                    'fifo_override_reason',
                    'fifo_overridden_by',
                    'fifo_overridden_at',
                ]);
            });
        }
    }

    /**
     * Repair legacy rows before the unique indexes are created.
     *
     * Duplicate waiting rows for one subject enrollment are cancelled (their
     * historical position is kept). Remaining waiting rows are bumped only
     * when needed and never take a historical position. Prior FIFO order and
     * existing gaps are preserved wherever the legacy data permits.
     * Rolling back the schema cannot restore these legacy data changes.
     */
    private function normalizeWaitingQueue(): void
    {
        $rows = DB::table('enrollment_class_waitlists')
            ->where('status', 'waiting')
            ->orderBy('subject_id')
            ->orderBy('school_year')
            ->orderBy('semester')
            ->orderBy('position')
            ->orderBy('id')
            ->get([
                'id',
                'subject_enrollment_id',
                'subject_id',
                'school_year',
                'semester',
                'position',
                'notes',
            ]);

        $keptEnrollmentIds = [];
        $positionsByScope = [];

        foreach ($rows as $row) {
            $enrollmentKey = (string) $row->subject_enrollment_id;

            if (isset($keptEnrollmentIds[$enrollmentKey])) {
                $notes = mb_trim((string) ($row->notes ?? ''));
                $duplicateNote = 'Duplicate active waitlist entry cancelled during FIFO integrity migration.';

                DB::table('enrollment_class_waitlists')
                    ->where('id', $row->id)
                    ->update([
                        'status' => 'cancelled',
                        'notes' => $notes !== '' ? $notes.' '.$duplicateNote : $duplicateNote,
                        'updated_at' => now(),
                    ]);

                continue;
            }

            $keptEnrollmentIds[$enrollmentKey] = true;
            $scopeKey = implode('|', [
                (string) $row->subject_id,
                (string) $row->school_year,
                (string) $row->semester,
            ]);
            $positionsByScope[$scopeKey][] = $row;
        }

        foreach ($positionsByScope as $scopeRows) {
            $first = $scopeRows[0];
            $reserved = DB::table('enrollment_class_waitlists')
                ->where('subject_id', $first->subject_id)
                ->where('school_year', $first->school_year)
                ->where('semester', $first->semester)
                ->where('status', '!=', 'waiting')
                ->pluck('position')
                ->mapWithKeys(fn ($position): array => [(int) $position => true])
                ->all();
            $previousPosition = 0;

            foreach ($scopeRows as $row) {
                $position = (int) $row->position;

                if ($position <= $previousPosition || isset($reserved[$position])) {
                    $position = max($position, $previousPosition + 1);
                    while (isset($reserved[$position])) {
                        $position++;
                    }

                    DB::table('enrollment_class_waitlists')
                        ->where('id', $row->id)
                        ->update([
                            'position' => $position,
                            'updated_at' => now(),
                        ]);
                }

                $previousPosition = $position;
            }
        }
    }

    private function createPartialUniqueIndexes(): void
    {
        if (! in_array(DB::getDriverName(), ['pgsql', 'sqlite'], true)) {
            return;
        }

        DB::statement(sprintf(
            'CREATE UNIQUE INDEX IF NOT EXISTS "%s" ON "enrollment_class_waitlists" ("subject_enrollment_id") WHERE "status" = \'waiting\'',
            self::WAITING_ENROLLMENT_INDEX,
        ));

        DB::statement(sprintf(
            'CREATE UNIQUE INDEX IF NOT EXISTS "%s" ON "enrollment_class_waitlists" ("subject_id", "school_year", "semester", "position") WHERE "status" = \'waiting\'',
            self::WAITING_POSITION_INDEX,
        ));
    }

    private function dropWaitingIndexes(): void
    {
        if (! in_array(DB::getDriverName(), ['pgsql', 'sqlite'], true)) {
            return;
        }

        DB::statement(sprintf('DROP INDEX IF EXISTS "%s"', self::WAITING_ENROLLMENT_INDEX));
        DB::statement(sprintf('DROP INDEX IF EXISTS "%s"', self::WAITING_POSITION_INDEX));
    }
};
