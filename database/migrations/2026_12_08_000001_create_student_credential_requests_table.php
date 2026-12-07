<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('student_credential_requests')) {
            return;
        }

        Schema::create('student_credential_requests', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('school_id')->nullable();
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reference_number', 32)->unique();
            $table->string('credential_type', 64);
            $table->unsignedTinyInteger('copies')->default(1);
            $table->string('purpose', 255);
            $table->string('release_method', 32)->default('campus_pickup');
            $table->text('student_notes')->nullable();
            $table->string('status', 32)->default('pending')->index();
            $table->string('clearance_status_snapshot', 32)->default('cleared');
            $table->decimal('unpaid_balance_snapshot', 12, 2)->default(0);
            $table->unsignedSmallInteger('active_holds_snapshot')->default(0);
            $table->decimal('fee_amount', 12, 2)->nullable();
            $table->string('or_number', 100)->nullable();
            $table->foreignId('reviewed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('registrar_notes')->nullable();
            $table->text('pickup_instructions')->nullable();
            $table->date('expected_release_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->json('history')->nullable();
            $table->timestamps();

            $table->index(['school_id', 'status'], 'student_cred_req_school_status_idx');
            $table->index(['student_id', 'status'], 'student_cred_req_student_status_idx');
            $table->index(['credential_type', 'status'], 'student_cred_req_type_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_credential_requests');
    }
};
