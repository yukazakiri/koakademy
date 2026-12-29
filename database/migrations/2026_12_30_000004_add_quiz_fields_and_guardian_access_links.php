<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('class_posts') && ! Schema::hasColumn('class_posts', 'quiz_questions')) {
            Schema::table('class_posts', function (Blueprint $table): void {
                $table->json('quiz_questions')->nullable()->after('rubric');
            });
        }

        if (Schema::hasTable('class_post_submissions') && ! Schema::hasColumn('class_post_submissions', 'quiz_answers')) {
            Schema::table('class_post_submissions', function (Blueprint $table): void {
                $table->json('quiz_answers')->nullable()->after('rubric_scores');
            });
        }

        if (! Schema::hasTable('guardian_access_links')) {
            Schema::create('guardian_access_links', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('school_id')->nullable()->index();
                $table->unsignedBigInteger('student_id')->index();
                $table->string('guardian_name', 120);
                $table->string('relationship', 60)->nullable();
                $table->string('token_hash', 64)->unique();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamp('expires_at')->nullable()->index();
                $table->timestamp('last_accessed_at')->nullable();
                $table->timestamp('revoked_at')->nullable()->index();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('guardian_access_links');

        if (Schema::hasTable('class_post_submissions') && Schema::hasColumn('class_post_submissions', 'quiz_answers')) {
            Schema::table('class_post_submissions', function (Blueprint $table): void {
                $table->dropColumn('quiz_answers');
            });
        }

        if (Schema::hasTable('class_posts') && Schema::hasColumn('class_posts', 'quiz_questions')) {
            Schema::table('class_posts', function (Blueprint $table): void {
                $table->dropColumn('quiz_questions');
            });
        }
    }
};
