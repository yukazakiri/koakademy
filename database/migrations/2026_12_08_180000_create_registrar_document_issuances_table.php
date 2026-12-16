<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('registrar_document_issuances', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('school_id')->nullable()->constrained('schools')->nullOnDelete();
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
            $table->foreignId('student_enrollment_id')->nullable()->constrained('student_enrollment')->nullOnDelete();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('template', 40);
            $table->string('variant', 40);
            $table->string('document_number', 64)->unique();
            $table->string('verification_token_hash', 64)->unique();
            $table->string('integrity_signature', 128);
            $table->json('snapshot');
            $table->string('purpose', 255)->nullable();
            $table->timestamp('issued_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['school_id', 'student_id', 'template'], 'reg_doc_issuances_scope_idx');
            $table->index(['student_enrollment_id', 'template'], 'reg_doc_issuances_enr_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('registrar_document_issuances');
    }
};
