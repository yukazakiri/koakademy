<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('enrollment_consent_records')) {
            return;
        }

        Schema::create('enrollment_consent_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('school_id')->nullable()->constrained('schools')->nullOnDelete();
            $table->foreignId('student_id')->nullable()->constrained('students')->nullOnDelete();
            $table->foreignId('student_enrollment_id')->nullable()->constrained('student_enrollment')->nullOnDelete();
            $table->string('flow', 40);
            $table->boolean('privacy_consented');
            $table->boolean('marketing_consented')->default(false);
            $table->timestamp('consented_at');
            $table->string('notice_scope', 64);
            $table->foreignId('notice_configuration_id')->nullable()->constrained('legal_notice_configurations')->nullOnDelete();
            $table->string('notice_mode', 24);
            $table->string('notice_version', 64);
            $table->date('notice_effective_date')->nullable();
            $table->string('notice_url', 2048)->nullable();
            $table->char('notice_content_sha256', 64);
            $table->json('notice_snapshot');
            $table->timestamps();

            $table->index(['school_id', 'student_id'], 'enr_consent_school_student_idx');
            $table->index(['student_id', 'flow'], 'enr_consent_student_flow_idx');
            $table->index('notice_content_sha256', 'enr_consent_notice_hash_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('enrollment_consent_records')) {
            return;
        }

        Schema::table('enrollment_consent_records', function (Blueprint $table): void {
            $table->dropIndex('enr_consent_school_student_idx');
            $table->dropIndex('enr_consent_student_flow_idx');
            $table->dropIndex('enr_consent_notice_hash_idx');
        });

        Schema::dropIfExists('enrollment_consent_records');
    }
};
