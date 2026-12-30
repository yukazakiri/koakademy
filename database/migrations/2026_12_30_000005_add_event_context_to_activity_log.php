<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection(config('activitylog.database_connection'))->table(config('activitylog.table_name', 'activity_log'), function (Blueprint $table): void {
            // Deliberately no foreign key: historical evidence must survive record deletion.
            $table->unsignedBigInteger('school_id')->nullable();
            $table->json('audit_context')->nullable();
            $table->unsignedBigInteger('audit_class_id')->nullable();
            $table->string('audit_subject_key', 64)->nullable();
            $table->string('audit_request_id', 100)->nullable()->index();
            $table->string('audit_ip_address', 45)->nullable();
            $table->char('audit_integrity_hash', 64)->nullable();
            $table->index(['school_id', 'id'], 'activity_log_school_id_index');
            $table->index(['school_id', 'audit_class_id', 'id'], 'activity_log_school_class_index');
            $table->index(['school_id', 'subject_type', 'audit_subject_key'], 'activity_log_school_subject_key_index');
        });
    }

    public function down(): void
    {
        Schema::connection(config('activitylog.database_connection'))->table(config('activitylog.table_name', 'activity_log'), function (Blueprint $table): void {
            $table->dropIndex('activity_log_school_id_index');
            $table->dropIndex('activity_log_school_class_index');
            $table->dropIndex('activity_log_school_subject_key_index');
            $table->dropIndex(['audit_request_id']);
            $table->dropColumn(['school_id', 'audit_context', 'audit_class_id', 'audit_subject_key', 'audit_request_id', 'audit_ip_address', 'audit_integrity_hash']);
        });
    }
};
