<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_id_card_assets', function (Blueprint $table): void {
            $table->foreignId('school_id')->constrained('schools')->restrictOnDelete();
            $table->foreignId('student_id')->constrained('students')->cascadeOnDelete();
            $table->string('signature_path');
            $table->primary(['school_id', 'student_id']);
        });

        Schema::create('student_id_card_events', function (Blueprint $table): void {
            $table->id();
            // Retain historical numeric references upon removal of an account, student, or school.
            $table->unsignedBigInteger('school_id');
            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('actor_id');
            $table->uuid('operation_id');
            $table->string('event_type', 32);
            $table->char('request_fingerprint', 64)->nullable();
            $table->timestamp('occurred_at');
            $table->unique(['school_id', 'student_id', 'operation_id'], 'id_card_events_operation');
            $table->index(['school_id', 'student_id', 'id'], 'id_card_events_history');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_id_card_events');
        Schema::dropIfExists('student_id_card_assets');
    }
};
