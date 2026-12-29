<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('campus_gate_logs')) {
            return;
        }

        Schema::create('campus_gate_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('school_id')->nullable()->index();
            $table->unsignedBigInteger('student_id')->nullable()->index();
            $table->string('student_number', 64)->nullable()->index();
            $table->string('student_name', 255)->nullable();
            $table->string('email', 255)->nullable();
            $table->string('direction', 16)->default('entry');
            $table->string('gate_label', 120)->default('Main Gate');
            $table->string('checkpoint_type', 40)->default('gate_entry');
            $table->string('status', 32)->default('verified');
            $table->text('note')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('scanned_at')->index();
            $table->timestamp('synced_at')->nullable();
            $table->string('client_scan_id', 128)->nullable()->unique();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['school_id', 'scanned_at']);
            $table->index(['student_id', 'scanned_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campus_gate_logs');
    }
};
