<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(config('activitylog.table_name', 'activity_log'), function (Blueprint $table): void {
            // Deliberately no foreign key: historical evidence must survive record deletion.
            $table->unsignedBigInteger('school_id')->nullable();
            $table->json('audit_context')->nullable();
            $table->unsignedBigInteger('audit_class_id')->nullable();
            $table->index(['school_id', 'id'], 'activity_log_school_id_index');
            $table->index(['school_id', 'audit_class_id', 'id'], 'activity_log_school_class_index');
        });
    }

    public function down(): void
    {
        Schema::table(config('activitylog.table_name', 'activity_log'), function (Blueprint $table): void {
            $table->dropIndex('activity_log_school_id_index');
            $table->dropIndex('activity_log_school_class_index');
            $table->dropColumn(['school_id', 'audit_context', 'audit_class_id']);
        });
    }
};
