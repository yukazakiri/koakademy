<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('legal_notice_configurations')) {
            return;
        }

        Schema::create('legal_notice_configurations', function (Blueprint $table): void {
            $table->id();
            $table->string('scope', 64)->unique('legal_notice_cfg_scope_unique');
            $table->foreignId('school_id')->nullable()->constrained('schools')->restrictOnDelete();
            $table->json('configuration');
            $table->char('content_sha256', 64);
            $table->unsignedInteger('revision')->default(1);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('school_id', 'legal_notice_cfg_school_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('legal_notice_configurations')) {
            return;
        }

        Schema::table('legal_notice_configurations', function (Blueprint $table): void {
            $table->dropIndex('legal_notice_cfg_school_idx');
        });

        Schema::dropIfExists('legal_notice_configurations');
    }
};
