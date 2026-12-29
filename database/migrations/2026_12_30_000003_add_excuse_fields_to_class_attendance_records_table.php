<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('class_attendance_records')) {
            return;
        }

        Schema::table('class_attendance_records', function (Blueprint $table): void {
            if (! Schema::hasColumn('class_attendance_records', 'excuse_status')) {
                $table->string('excuse_status', 20)->default('none')->after('remarks')->index();
            }
            if (! Schema::hasColumn('class_attendance_records', 'excuse_reason')) {
                $table->text('excuse_reason')->nullable()->after('excuse_status');
            }
            if (! Schema::hasColumn('class_attendance_records', 'excuse_attachment_path')) {
                $table->string('excuse_attachment_path', 512)->nullable()->after('excuse_reason');
            }
            if (! Schema::hasColumn('class_attendance_records', 'excuse_submitted_at')) {
                $table->timestamp('excuse_submitted_at')->nullable()->after('excuse_attachment_path');
            }
            if (! Schema::hasColumn('class_attendance_records', 'excuse_reviewed_at')) {
                $table->timestamp('excuse_reviewed_at')->nullable()->after('excuse_submitted_at');
            }
            if (! Schema::hasColumn('class_attendance_records', 'excuse_reviewed_by')) {
                $table->unsignedBigInteger('excuse_reviewed_by')->nullable()->after('excuse_reviewed_at');
            }
            if (! Schema::hasColumn('class_attendance_records', 'excuse_review_note')) {
                $table->string('excuse_review_note', 500)->nullable()->after('excuse_reviewed_by');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('class_attendance_records')) {
            return;
        }

        Schema::table('class_attendance_records', function (Blueprint $table): void {
            if (Schema::hasColumn('class_attendance_records', 'excuse_status')) {
                try {
                    $table->dropIndex(['excuse_status']);
                } catch (Throwable) {
                    // Index may already be absent on some schemas.
                }
            }

            $drop = array_values(array_filter([
                'excuse_review_note',
                'excuse_reviewed_by',
                'excuse_reviewed_at',
                'excuse_submitted_at',
                'excuse_attachment_path',
                'excuse_reason',
                'excuse_status',
            ], static fn (string $col): bool => Schema::hasColumn('class_attendance_records', $col)));

            if ($drop !== []) {
                $table->dropColumn($drop);
            }
        });
    }
};
