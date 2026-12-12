<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Classes;
use App\Models\GradeRelease;
use App\Models\SubjectEnrollment;

final class ClassGradeReleaseStatusService
{
    public function __construct(private readonly GradeReleaseService $gradeReleases) {}

    /** @return array<string, mixed> */
    public function summarize(Classes $class): array
    {
        $year = (string) $class->school_year;
        $semester = (int) $class->semester;
        // Use the same active enrollment statuses as class schedule notices.
        $roster = $class->class_enrollments()
            ->activeForNotices()
            ->where('class_enrollments.school_id', $class->school_id)
            ->whereHas('student', fn ($query) => $query->where('students.school_id', $class->school_id))
            ->whereNotNull('student_id')
            ->get(['student_id', 'is_grades_finalized', 'is_grades_verified'])
            ->groupBy('student_id');
        $studentIds = $roster->keys();
        $linked = $graded = $published = 0;

        if ($studentIds->isNotEmpty() && preg_match('/^\s*\d{4}\s*-\s*\d{4}\s*$/', $year) === 1 && $semester >= 1 && $semester <= 3) {
            $years = $this->gradeReleases->yearVariants($year);

            // Bind publication to the actual class, not merely the same subject in another section.
            $attempts = SubjectEnrollment::query()
                ->where('school_id', $class->school_id)
                ->where('class_id', $class->id)
                ->whereIn('student_id', $studentIds)
                ->whereIn('school_year', $years)
                ->where('semester', $semester)
                ->orderByDesc('id')
                ->get(['id', 'student_id', 'subject_id', 'grade', 'grade_symbol'])
                ->groupBy('student_id');

            $snapshots = $attempts->isEmpty() ? collect() : GradeRelease::query()
                ->whereIn('student_id', $attempts->keys())
                ->whereIn('school_year', $years)
                ->where('semester', $semester)
                ->orderBy('updated_at')
                ->orderBy('id')
                ->get(['student_id', 'snapshot', 'published_at'])
                ->keyBy('student_id');

            foreach ($attempts as $studentId => $rows) {
                $linked++;
                // The newest attempt for each subject wins; a multi-subject class is
                // fully graded or published only when every linked subject is ready.
                $latest = $rows->unique(static fn (SubjectEnrollment $row) => $row->subject_id ?? 'attempt:'.$row->id);
                if ($latest->every(static fn (SubjectEnrollment $row): bool => $row->grade !== null || $row->grade_symbol !== null)) {
                    $graded++;
                }

                $release = $snapshots->get($studentId);
                if ($release?->published_at !== null && $latest->every(static function (SubjectEnrollment $row) use ($release): bool {
                    $grade = $release->snapshot['subjects'][(string) $row->id] ?? null;

                    return is_array($grade) && (($grade['grade'] ?? null) !== null || ($grade['grade_symbol'] ?? null) !== null);
                })) {
                    $published++;
                }
            }
        }

        return [
            'id' => (string) $class->id,
            'school_year' => $class->school_year,
            'semester' => $class->semester !== null ? $semester : null,
            'enrolled_count' => $roster->count(),
            'linked_subject_count' => $linked,
            'graded_count' => $graded,
            'finalized_count' => $roster->filter(fn ($rows): bool => $rows->contains('is_grades_finalized', true))->count(),
            'verified_count' => $roster->filter(fn ($rows): bool => $rows->contains('is_grades_verified', true))->count(),
            'published_count' => $published,
            'is_published' => $roster->isNotEmpty() && $published === $roster->count(),
            'requires_publish' => $this->gradeReleases->requiresPublish(),
        ];
    }
}
