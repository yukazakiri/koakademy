<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('class_topics')) {
            Schema::create('class_topics', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('class_id')->constrained('classes')->cascadeOnDelete();
                $table->string('title', 120);
                $table->text('description')->nullable();
                $table->unsignedInteger('sort_order')->default(0);
                $table->boolean('is_collapsed')->default(false);
                $table->timestamps();
                $table->softDeletes();

                $table->index(['class_id', 'sort_order']);
            });
        }

        if (! Schema::hasTable('class_grading_configs')) {
            Schema::create('class_grading_configs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('class_id')->unique()->constrained('classes')->cascadeOnDelete();
                $table->string('preset_key', 50)->nullable();
                $table->string('score_entry_mode', 20)->default('raw_points');
                $table->boolean('transmutation_enabled')->default(false);
                $table->json('transmutation_table')->nullable();
                $table->boolean('drop_lowest_enabled')->default(false);
                $table->boolean('treat_missing_as_zero')->default(false);
                $table->boolean('allow_excused')->default(true);
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('class_grading_categories')) {
            Schema::create('class_grading_categories', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('class_id')->constrained('classes')->cascadeOnDelete();
                $table->string('key', 50);
                $table->string('label', 100);
                $table->decimal('weight', 6, 2);
                $table->unsignedInteger('drop_lowest_count')->default(0);
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();

                $table->unique(['class_id', 'key']);
            });
        }

        Schema::table('class_posts', function (Blueprint $table): void {
            if (! Schema::hasColumn('class_posts', 'topic_id')) {
                $table->foreignId('topic_id')
                    ->nullable()
                    ->after('class_id')
                    ->constrained('class_topics')
                    ->nullOnDelete();
            }

            if (! Schema::hasColumn('class_posts', 'grading_category_id')) {
                $table->foreignId('grading_category_id')
                    ->nullable()
                    ->after('total_points')
                    ->constrained('class_grading_categories')
                    ->nullOnDelete();
            }

            if (! Schema::hasColumn('class_posts', 'term_period_key')) {
                $table->string('term_period_key', 40)
                    ->nullable()
                    ->index()
                    ->after('grading_category_id');
            }

            if (! Schema::hasColumn('class_posts', 'allow_unsubmit')) {
                $table->boolean('allow_unsubmit')
                    ->default(true)
                    ->after('late_policy');
            }
        });

        Schema::table('class_post_submissions', function (Blueprint $table): void {
            $table->decimal('points', 8, 4)->nullable()->change();

            if (! Schema::hasColumn('class_post_submissions', 'attempt_number')) {
                $table->unsignedInteger('attempt_number')->default(1)->after('status');
            }

            if (! Schema::hasColumn('class_post_submissions', 'is_excused')) {
                $table->boolean('is_excused')->default(false)->after('is_late');
            }

            if (! Schema::hasColumn('class_post_submissions', 'rubric_scores')) {
                $table->json('rubric_scores')->nullable()->after('feedback');
            }

            if (! Schema::hasColumn('class_post_submissions', 'unsubmitted_at')) {
                $table->timestamp('unsubmitted_at')->nullable()->after('graded_at');
            }
        });

        if (! Schema::hasTable('class_post_submission_attempts')) {
            Schema::create('class_post_submission_attempts', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('submission_id')
                    ->constrained('class_post_submissions')
                    ->cascadeOnDelete();
                $table->unsignedInteger('attempt_number');
                $table->text('content')->nullable();
                $table->json('attachments')->nullable();
                $table->string('status', 20);
                $table->boolean('is_late')->default(false);
                $table->decimal('points', 8, 4)->nullable();
                $table->text('feedback')->nullable();
                $table->json('rubric_scores')->nullable();
                $table->timestamp('submitted_at')->nullable();
                $table->timestamp('unsubmitted_at')->nullable();
                $table->timestamp('graded_at')->nullable();
                $table->timestamps();

                $table->unique(['submission_id', 'attempt_number']);
            });
        }

        if (! Schema::hasTable('class_comments')) {
            Schema::create('class_comments', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('class_id')->constrained('classes')->cascadeOnDelete();
                $table->foreignId('class_post_id')->constrained('class_posts')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('student_id')->nullable()->constrained('students')->cascadeOnDelete();
                $table->string('visibility', 20)->default('class');
                $table->text('body');
                $table->timestamps();
                $table->softDeletes();

                $table->index(['class_post_id', 'visibility', 'student_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('class_comments');
        Schema::dropIfExists('class_post_submission_attempts');

        Schema::table('class_post_submissions', function (Blueprint $table): void {
            $columns = array_values(array_filter([
                Schema::hasColumn('class_post_submissions', 'attempt_number') ? 'attempt_number' : null,
                Schema::hasColumn('class_post_submissions', 'is_excused') ? 'is_excused' : null,
                Schema::hasColumn('class_post_submissions', 'rubric_scores') ? 'rubric_scores' : null,
                Schema::hasColumn('class_post_submissions', 'unsubmitted_at') ? 'unsubmitted_at' : null,
            ]));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }

            $table->unsignedInteger('points')->nullable()->change();
        });

        Schema::table('class_posts', function (Blueprint $table): void {
            if (Schema::hasColumn('class_posts', 'topic_id')) {
                $table->dropConstrainedForeignId('topic_id');
            }

            if (Schema::hasColumn('class_posts', 'grading_category_id')) {
                $table->dropConstrainedForeignId('grading_category_id');
            }

            if (Schema::hasColumn('class_posts', 'term_period_key')) {
                $table->dropIndex(['term_period_key']);
                $table->dropColumn('term_period_key');
            }

            if (Schema::hasColumn('class_posts', 'allow_unsubmit')) {
                $table->dropColumn('allow_unsubmit');
            }
        });

        Schema::dropIfExists('class_grading_categories');
        Schema::dropIfExists('class_grading_configs');
        Schema::dropIfExists('class_topics');
    }
};
