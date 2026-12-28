<?php

declare(strict_types=1);

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('class_posts', function (Blueprint $table): void {
            if (! Schema::hasColumn('class_posts', 'publication_status')) {
                $table->string('publication_status', 20)->default('published')->index()->after('type');
            }
            if (! Schema::hasColumn('class_posts', 'published_at')) {
                $table->timestamp('published_at')->nullable()->after('publication_status');
            }
            if (! Schema::hasColumn('class_posts', 'due_at')) {
                $table->timestamp('due_at')->nullable()->after('due_date');
            }
            if (! Schema::hasColumn('class_posts', 'late_policy')) {
                $table->string('late_policy', 20)->nullable()->after('due_at');
            }
        });

        Schema::table('class_post_submissions', function (Blueprint $table): void {
            if (! Schema::hasColumn('class_post_submissions', 'is_late')) {
                $table->boolean('is_late')->default(false)->after('status');
            }
        });

        $timezone = (string) config('app.timezone', 'UTC');

        DB::table('class_posts')
            ->select(['id', 'status', 'publication_status', 'due_date', 'due_at'])
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($timezone): void {
                foreach ($rows as $row) {
                    $updates = [];

                    if ($row->status === 'draft') {
                        if ($row->publication_status !== 'draft') {
                            $updates['publication_status'] = 'draft';
                        }
                        $updates['status'] = 'backlog';
                    } elseif ($row->status === 'published') {
                        if ($row->publication_status !== 'published') {
                            $updates['publication_status'] = 'published';
                        }
                        $updates['status'] = 'backlog';
                    } else {
                        if ($row->status === null || $row->status === '') {
                            $updates['status'] = 'backlog';
                        }
                        if ($row->publication_status === null || $row->publication_status === '') {
                            $updates['publication_status'] = 'published';
                        }
                    }

                    if ($row->due_date !== null && $row->due_date !== '' && $row->due_at === null) {
                        $updates['due_at'] = Carbon::parse((string) $row->due_date, $timezone)
                            ->endOfDay()
                            ->utc()
                            ->format('Y-m-d H:i:s');
                    }

                    if ($updates !== []) {
                        DB::table('class_posts')
                            ->where('id', $row->id)
                            ->update($updates);
                    }
                }
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('class_post_submissions', function (Blueprint $table): void {
            if (Schema::hasColumn('class_post_submissions', 'is_late')) {
                $table->dropColumn('is_late');
            }
        });

        Schema::table('class_posts', function (Blueprint $table): void {
            if (Schema::hasColumn('class_posts', 'publication_status')) {
                $table->dropIndex(['publication_status']);
            }

            $columns = array_values(array_filter([
                Schema::hasColumn('class_posts', 'publication_status') ? 'publication_status' : null,
                Schema::hasColumn('class_posts', 'published_at') ? 'published_at' : null,
                Schema::hasColumn('class_posts', 'due_at') ? 'due_at' : null,
                Schema::hasColumn('class_posts', 'late_policy') ? 'late_policy' : null,
            ]));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
