<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('campus_gate_logs', function (Blueprint $table): void {
            $table->dropIndex(['school_id']);
            $table->dropIndex(['student_id']);
        });
    }

    public function down(): void
    {
        Schema::table('campus_gate_logs', function (Blueprint $table): void {
            $table->index('school_id');
            $table->index('student_id');
        });
    }
};
