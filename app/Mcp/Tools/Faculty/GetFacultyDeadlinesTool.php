<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Faculty;

use App\Mcp\Concerns\AuthorizesMcpRequests;
use App\Models\Classes;
use App\Models\FacultyDeadline;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Description('List active faculty deadlines (grading cutoffs, syllabus submissions, institutional tasks) applicable to the authenticated faculty member and their assigned classes.')]
#[IsReadOnly]
final class GetFacultyDeadlinesTool extends Tool
{
    use AuthorizesMcpRequests;

    public function shouldRegister(): bool
    {
        return $this->canRegisterForFaculty();
    }

    public function handle(Request $request): ResponseFactory
    {
        ['faculty' => $faculty] = $this->requireFaculty($request);
        $school = $this->school();

        $validated = $request->validate([
            'include_past' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $ownedClassIds = Classes::query()
            ->withoutSchoolScope()
            ->where('school_id', $school->id)
            ->where('faculty_id', (string) $faculty->id)
            ->pluck('id')
            ->all();

        $query = FacultyDeadline::query()
            ->where('is_active', true)
            ->where(function ($q) use ($faculty, $ownedClassIds): void {
                $q->where('faculty_id', (string) $faculty->id)
                    ->orWhere(function ($global): void {
                        $global->whereNull('faculty_id')->whereNull('class_id');
                    });

                if ($ownedClassIds !== []) {
                    $q->orWhereIn('class_id', $ownedClassIds);
                }
            })
            ->with('relatedClass:id,subject_code,section');

        if (! (bool) ($validated['include_past'] ?? false)) {
            $query->where('due_date', '>=', now()->startOfDay());
        }

        $deadlines = $query
            ->orderBy('due_date')
            ->limit((int) ($validated['limit'] ?? 25))
            ->get()
            ->map(fn (FacultyDeadline $d): array => [
                'id' => $d->id,
                'title' => $d->title,
                'description' => $d->description,
                'type' => $d->type,
                'priority' => $d->priority,
                'due_date' => $d->due_date?->toIso8601String(),
                'class_id' => $d->class_id,
                'class_label' => $d->relatedClass ? "{$d->relatedClass->subject_code} ({$d->relatedClass->section})" : null,
            ])
            ->values()
            ->all();

        return Response::structured([
            'faculty_id' => $faculty->id,
            'count' => count($deadlines),
            'deadlines' => $deadlines,
        ]);
    }

    /** @return array<string, Type> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'include_past' => $schema->boolean()->description('Include past deadlines. Defaults to false.'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Max deadlines to return. Defaults to 25.'),
        ];
    }
}
