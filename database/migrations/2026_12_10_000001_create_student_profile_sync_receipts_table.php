<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_profile_sync_receipts', function (Blueprint $table): void {
            $table->unsignedBigInteger('student_id');
            $table->unsignedBigInteger('user_id');
            $table->uuid('operation_id');
            $table->char('request_hash', 64);
            $table->timestamp('created_at');
            $table->primary(['student_id', 'user_id', 'operation_id'], 'student_profile_sync_receipts_pk');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_profile_sync_receipts');
    }
};
