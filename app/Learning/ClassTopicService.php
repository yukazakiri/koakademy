<?php

declare(strict_types=1);

namespace App\Learning;

use App\Models\Classes;
use App\Models\ClassPost;
use App\Models\ClassTopic;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ClassTopicService
{
    /**
     * @return list<array<string, mixed>>
     */
    public function listForClass(Classes $class): array
    {
        return ClassTopic::query()
            ->where('class_id', $class->id)
            ->withCount('posts')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(static fn (ClassTopic $topic): array => [
                'id' => (int) $topic->id,
                'class_id' => (int) $topic->class_id,
                'title' => (string) $topic->title,
                'description' => $topic->description,
                'sort_order' => (int) $topic->sort_order,
                'is_collapsed' => (bool) $topic->is_collapsed,
                'posts_count' => (int) ($topic->posts_count ?? 0),
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(Classes $class, array $data): ClassTopic
    {
        $title = mb_trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            throw ValidationException::withMessages([
                'title' => 'Topic title is required.',
            ]);
        }

        $nextOrder = isset($data['sort_order']) && is_numeric($data['sort_order'])
            ? max(0, (int) $data['sort_order'])
            : (((int) ClassTopic::query()->where('class_id', $class->id)->max('sort_order')) + 1);

        return ClassTopic::query()->create([
            'class_id' => $class->id,
            'title' => $title,
            'description' => isset($data['description']) && mb_trim((string) $data['description']) !== ''
                ? mb_trim((string) $data['description'])
                : null,
            'sort_order' => $nextOrder,
            'is_collapsed' => (bool) ($data['is_collapsed'] ?? false),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Classes $class, ClassTopic $topic, array $data): ClassTopic
    {
        if ((int) $topic->class_id !== (int) $class->id) {
            abort(404);
        }

        $attributes = [];

        if (array_key_exists('title', $data)) {
            $title = mb_trim((string) ($data['title'] ?? ''));
            if ($title === '') {
                throw ValidationException::withMessages([
                    'title' => 'Topic title cannot be empty.',
                ]);
            }
            $attributes['title'] = $title;
        }

        if (array_key_exists('description', $data)) {
            $desc = $data['description'] !== null ? mb_trim((string) $data['description']) : '';
            $attributes['description'] = $desc !== '' ? $desc : null;
        }

        if (array_key_exists('sort_order', $data) && is_numeric($data['sort_order'])) {
            $attributes['sort_order'] = max(0, (int) $data['sort_order']);
        }

        if (array_key_exists('is_collapsed', $data)) {
            $attributes['is_collapsed'] = (bool) $data['is_collapsed'];
        }

        if ($attributes !== []) {
            $topic->update($attributes);
        }

        return $topic->fresh() ?? $topic;
    }

    public function delete(Classes $class, ClassTopic $topic): void
    {
        if ((int) $topic->class_id !== (int) $class->id) {
            abort(404);
        }

        DB::transaction(function () use ($class, $topic): void {
            ClassPost::query()
                ->where('class_id', $class->id)
                ->where('topic_id', $topic->id)
                ->get()->each(fn (ClassPost $post) => $post->update(['topic_id' => null]));

            $topic->delete();
        });
    }

    /**
     * @param  array<int, int|string>  $topicIds
     * @return list<array<string, mixed>>
     */
    public function reorder(Classes $class, array $topicIds): array
    {
        $normalizedIds = collect($topicIds)
            ->map(static fn (mixed $id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();

        $ownedTopicIds = ClassTopic::query()
            ->where('class_id', $class->id)
            ->pluck('id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        $invalid = array_diff($normalizedIds, $ownedTopicIds);
        if ($invalid !== []) {
            throw ValidationException::withMessages([
                'topic_ids' => 'One or more topics do not belong to this class.',
            ]);
        }

        DB::transaction(function () use ($class, $normalizedIds, $ownedTopicIds): void {
            $order = 0;
            foreach ($normalizedIds as $topicId) {
                ClassTopic::query()
                    ->where('class_id', $class->id)
                    ->where('id', $topicId)
                    ->firstOrFail()->update(['sort_order' => $order++]);
            }

            foreach (array_diff($ownedTopicIds, $normalizedIds) as $remainingId) {
                ClassTopic::query()
                    ->where('class_id', $class->id)
                    ->where('id', $remainingId)
                    ->firstOrFail()->update(['sort_order' => $order++]);
            }
        });

        return $this->listForClass($class);
    }
}
