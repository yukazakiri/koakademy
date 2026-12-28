<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Services\ClassPostPayloadService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class ClassPostResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $payloads = app(ClassPostPayloadService::class);
        $serialized = $payloads->serialize(
            $this->resource,
            ! $request->user()?->isStudentRole(),
        );

        return [
            'id' => $this->id,
            'class_id' => $this->class_id,
            'topic_id' => $serialized['topic_id'],
            'topic_title' => $serialized['topic_title'],
            'title' => $this->title,
            'content' => $this->content,
            'instruction' => $serialized['instruction'],
            'type' => $this->type,
            'type_name' => $this->type?->name,
            'publication_status' => $serialized['publication_status'],
            'published_at' => $serialized['published_at'],
            'status' => $serialized['status'],
            'due_date' => $serialized['due_date'],
            'due_at' => $serialized['due_at'],
            'late_policy' => $serialized['late_policy'],
            'allow_unsubmit' => $serialized['allow_unsubmit'],
            'total_points' => $serialized['total_points'],
            'grading_category_id' => $serialized['grading_category_id'],
            'grading_category_label' => $serialized['grading_category_label'],
            'term_period_key' => $serialized['term_period_key'],
            'attachments' => $serialized['attachments'],

            // Relationships
            'class' => $this->when(
                $this->relationLoaded('class'),
                fn (): array => [
                    'id' => $this->class?->id,
                    'section' => $this->class?->section,
                    'subject_code' => $this->class?->subject_code,
                ]
            ),

            // Timestamps
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,

            // Conditional fields
            'created_at_formatted' => $this->when(
                $this->created_at,
                fn () => $this->created_at->format('Y-m-d H:i:s')
            ),
            'updated_at_formatted' => $this->when(
                $this->updated_at,
                fn () => $this->updated_at->format('Y-m-d H:i:s')
            ),
        ];
    }
}
